<?php
/**
 * MinIo Provisioning - client file browser.
 *
 * File data never passes through WHMCS: the server only issues short-lived
 * signed URLs (presigned GET) and signed POST policies (browser -> MinIO
 * direct upload). The POST policy pins the exact key and a
 * content-length-range, so MinIO itself enforces the 1 GB / quota limit.
 * Every call is scoped to the service's own bucket.
 */

namespace ZenexCloud\MinioProvisioning;

use Aws\S3\PostObjectV4;

class FileBrowser
{
    const MAX_UPLOAD = 1073741824;      // 1 GB per file
    const MAX_SHARE = 604800;           // 7 days (SigV4 presign limit)
    const URL_TTL = 900;                // 15 min for download / preview / upload
    const PAGE = 200;
    const DELETE_BATCH = 5000;

    /** Normalise a folder prefix: "", or "a/b/" (no leading slash). */
    public static function cleanPrefix($p)
    {
        $p = (string)$p;
        $p = ltrim(str_replace('\\', '/', $p), '/');
        $p = preg_replace('#/+#', '/', $p);
        if ($p !== '' && substr($p, -1) !== '/') {
            $p .= '/';
        }
        self::assertKey($p === '' ? 'x' : $p);
        return $p;
    }

    public static function assertKey($k)
    {
        if (!is_string($k) || $k === '' || strlen($k) > 1024) {
            throw new \InvalidArgumentException('Invalid file name.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $k)) {
            throw new \InvalidArgumentException('File names cannot contain control characters.');
        }
        if ($k[0] === '/') {
            throw new \InvalidArgumentException('Invalid file name.');
        }
        foreach (explode('/', rtrim($k, '/')) as $seg) {
            if ($seg === '.' || $seg === '..') {
                throw new \InvalidArgumentException('Invalid path segment.');
            }
        }
        return $k;
    }

    public static function cleanName($n)
    {
        $n = trim((string)$n);
        if ($n === '' || strpos($n, '/') !== false || $n === '.' || $n === '..' || strlen($n) > 255) {
            throw new \InvalidArgumentException('Please enter a valid name (no "/").');
        }
        self::assertKey($n);
        return $n;
    }

    private static function ctx(array $params)
    {
        $row = Provisioner::requireRow($params);
        return [$row, Provisioner::client($params)];
    }

    /* ------------------------------------------------------------------ */

    public static function listing(array $params, $prefix, $search = '', $token = '')
    {
        [$row, $api] = self::ctx($params);
        $prefix = self::cleanPrefix($prefix);
        $search = (string)$search;
        if ($search !== '' && (strpos($search, '/') !== false || strlen($search) > 255)) {
            throw new \InvalidArgumentException('Search cannot contain "/".');
        }
        $args = ['Bucket' => $row->bucket, 'Prefix' => $prefix . $search, 'Delimiter' => '/', 'MaxKeys' => self::PAGE];
        if ($token !== '') {
            $args['ContinuationToken'] = (string)$token;
        }
        $r = $api->s3()->listObjectsV2($args);
        $folders = [];
        foreach ((array)$r['CommonPrefixes'] as $cp) {
            $p = $cp['Prefix'];
            $folders[] = ['key' => $p, 'name' => rtrim(substr($p, strlen($prefix)), '/')];
        }
        $files = [];
        foreach ((array)$r['Contents'] as $o) {
            if ($o['Key'] === $prefix || substr($o['Key'], -1) === '/') {
                continue; // folder placeholder
            }
            $files[] = [
                'key' => $o['Key'],
                'name' => substr($o['Key'], strlen($prefix)),
                'size' => (int)$o['Size'],
                'modified' => $o['LastModified'] ? $o['LastModified']->format('c') : null,
            ];
        }
        return [
            'prefix' => $prefix,
            'folders' => $folders,
            'files' => $files,
            'next' => !empty($r['IsTruncated']) ? (string)$r['NextContinuationToken'] : '',
        ];
    }

    /** Signed POST policy for one file (browser uploads straight to MinIO). */
    public static function uploadForm(array $params, $prefix, $name, $size, $contentType)
    {
        [$row, $api] = self::ctx($params);
        $prefix = self::cleanPrefix($prefix);
        $name = self::cleanName($name);
        $key = self::assertKey($prefix . $name);
        $size = (int)$size;
        if ($size < 0) {
            throw new \InvalidArgumentException('Invalid file size.');
        }
        if ($size > self::MAX_UPLOAD) {
            throw new \InvalidArgumentException('"' . $name . '" is larger than the 1 GB upload limit.');
        }
        $quota = Provisioner::quotaBytes($params);
        $max = self::MAX_UPLOAD;
        if ($quota > 0) {
            $free = $quota - (int)$row->usage_bytes;
            if ($size > $free) {
                throw new \InvalidArgumentException('Not enough space for "' . $name . '" (' . self::human(max(0, $free)) . ' free). Delete files or upgrade your plan.');
            }
            $max = min($max, max(0, $free));
        }
        $contentType = preg_match('#^[\w.+-]+/[\w.+-]+$#', (string)$contentType) ? (string)$contentType : 'application/octet-stream';

        $form = new PostObjectV4(
            $api->s3(),
            $row->bucket,
            ['key' => $key, 'Content-Type' => $contentType],
            [
                ['bucket' => $row->bucket],
                ['eq', '$key', $key],
                ['eq', '$Content-Type', $contentType],
                ['content-length-range', 0, $max],
            ],
            '+' . self::URL_TTL . ' seconds'
        );
        // reserve the space so parallel uploads can't overshoot the quota (corrected by the next usage refresh)
        Provisioner::saveRow($row->service_id, ['usage_bytes' => (int)$row->usage_bytes + $size]);
        $attrs = $form->getFormAttributes();
        return ['url' => $attrs['action'], 'fields' => $form->getFormInputs(), 'key' => $key];
    }

    public static function signedGet(array $params, $key, $disposition, $ttl)
    {
        [$row, $api] = self::ctx($params);
        $key = self::assertKey((string)$key);
        if (substr($key, -1) === '/') {
            throw new \InvalidArgumentException('Folders cannot be downloaded directly.');
        }
        $s3 = $api->s3();
        try {
            $head = $s3->headObject(['Bucket' => $row->bucket, 'Key' => $key]);
        } catch (\Aws\S3\Exception\S3Exception $e) {
            throw new \InvalidArgumentException('File not found.');
        }
        $name = basename($key);
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
        $args = [
            'Bucket' => $row->bucket,
            'Key' => $key,
            'ResponseContentDisposition' => $disposition . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
        ];
        if ($disposition === 'inline') {
            $args['ResponseContentType'] = self::inlineType($name, (string)$head['ContentType']);
        }
        $cmd = $s3->getCommand('GetObject', $args);
        $ttl = max(60, min((int)$ttl, self::MAX_SHARE));
        $url = (string)$s3->createPresignedRequest($cmd, '+' . $ttl . ' seconds')->getUri();
        return [
            'url' => $url,
            'name' => $name,
            'size' => (int)$head['ContentLength'],
            'type' => (string)$head['ContentType'],
            'expires' => gmdate('c', time() + $ttl),
        ];
    }

    /**
     * Content-Type for inline viewing. Guesses from the extension when the
     * stored type is generic, and serves active content (HTML/SVG/XML/JS) as
     * plain text so a shared file can never run as a page on our domain.
     */
    public static function inlineType($name, $stored)
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $danger = ['html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'swf'];
        $stored = strtolower(trim(explode(';', $stored)[0]));
        if (in_array($ext, $danger, true) || preg_match('#(html|svg|xml|javascript|ecmascript|flash)#', $stored)) {
            return 'text/plain; charset=utf-8';
        }
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            'bmp' => 'image/bmp', 'avif' => 'image/avif', 'ico' => 'image/x-icon',
            'pdf' => 'application/pdf',
            'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mov' => 'video/quicktime',
            'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'flac' => 'audio/flac', 'aac' => 'audio/aac',
            'txt' => 'text/plain; charset=utf-8', 'log' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
            'csv' => 'text/plain; charset=utf-8', 'json' => 'application/json', 'yml' => 'text/plain; charset=utf-8',
            'yaml' => 'text/plain; charset=utf-8', 'ini' => 'text/plain; charset=utf-8', 'conf' => 'text/plain; charset=utf-8',
            'sh' => 'text/plain; charset=utf-8', 'py' => 'text/plain; charset=utf-8', 'php' => 'text/plain; charset=utf-8',
            'css' => 'text/plain; charset=utf-8', 'sql' => 'text/plain; charset=utf-8',
        ];
        if (isset($map[$ext])) {
            return $map[$ext];
        }
        if ($stored !== '' && $stored !== 'application/octet-stream' && $stored !== 'binary/octet-stream') {
            return $stored;
        }
        return 'application/octet-stream';
    }

    public static function mkdir(array $params, $prefix, $name)
    {
        [$row, $api] = self::ctx($params);
        $key = self::assertKey(self::cleanPrefix($prefix) . self::cleanName($name) . '/');
        $api->s3()->putObject(['Bucket' => $row->bucket, 'Key' => $key, 'Body' => '']);
        return $key;
    }

    /**
     * Delete files and folders (recursive). Bounded per call; returns
     * ['deleted' => n, 'more' => bool] so the client can repeat.
     */
    public static function delete(array $params, array $keys)
    {
        [$row, $api] = self::ctx($params);
        $s3 = $api->s3();
        $budget = self::DELETE_BATCH;
        $deleted = 0;
        $more = false;
        $batch = [];
        $flush = function () use (&$batch, &$deleted, $s3, $row) {
            if (!$batch) {
                return;
            }
            $s3->deleteObjects(['Bucket' => $row->bucket, 'Delete' => ['Objects' => array_map(function ($k) {
                return ['Key' => $k];
            }, $batch), 'Quiet' => true]]);
            $deleted += count($batch);
            $batch = [];
        };
        foreach (array_slice($keys, 0, 500) as $k) {
            $k = self::assertKey((string)$k);
            if (substr($k, -1) !== '/') {
                $batch[] = $k;
                if (count($batch) >= 1000) {
                    $flush();
                }
                $budget--;
                continue;
            }
            $token = null;
            do {
                $args = ['Bucket' => $row->bucket, 'Prefix' => $k, 'MaxKeys' => 1000];
                if ($token) {
                    $args['ContinuationToken'] = $token;
                }
                $r = $s3->listObjectsV2($args);
                foreach ((array)$r['Contents'] as $o) {
                    if ($budget <= 0) {
                        $more = true;
                        break 2;
                    }
                    $batch[] = $o['Key'];
                    $budget--;
                    if (count($batch) >= 1000) {
                        $flush();
                    }
                }
                $token = !empty($r['IsTruncated']) ? $r['NextContinuationToken'] : null;
            } while ($token);
            if ($budget <= 0) {
                $more = true;
                break;
            }
        }
        $flush();
        return ['deleted' => $deleted, 'more' => $more];
    }

    public static function rename(array $params, $key, $newName)
    {
        [$row, $api] = self::ctx($params);
        $key = self::assertKey((string)$key);
        if (substr($key, -1) === '/') {
            throw new \InvalidArgumentException('Only files can be renamed.');
        }
        $newName = self::cleanName($newName);
        $dir = strpos($key, '/') !== false ? substr($key, 0, strrpos($key, '/') + 1) : '';
        $newKey = self::assertKey($dir . $newName);
        if ($newKey === $key) {
            return $key;
        }
        $s3 = $api->s3();
        try {
            $s3->headObject(['Bucket' => $row->bucket, 'Key' => $newKey]);
            throw new \InvalidArgumentException('A file named "' . $newName . '" already exists here.');
        } catch (\Aws\S3\Exception\S3Exception $e) {
            if ($e->getStatusCode() != 404) {
                throw $e;
            }
        }
        $s3->copyObject([
            'Bucket' => $row->bucket,
            'Key' => $newKey,
            'CopySource' => $row->bucket . '/' . str_replace('%2F', '/', rawurlencode($key)),
            'MetadataDirective' => 'COPY',
        ]);
        $s3->deleteObject(['Bucket' => $row->bucket, 'Key' => $key]);
        return $newKey;
    }

    public static function human($b)
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < 4) {
            $b /= 1024;
            $i++;
        }
        return round($b, $i ? 2 : 0) . ' ' . $u[$i];
    }
}
