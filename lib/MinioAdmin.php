<?php
/**
 * MinIo Provisioning - MinIO admin + S3 API client (pure PHP, no mc / exec).
 *
 * Admin API requests are SigV4 signed (service "s3"). Bodies that MinIO expects
 * encrypted (add-user, add-service-accounts, update-service-account) use the
 * madmin EncryptData format with the PBKDF2 + AES-256-GCM variant (id 0x02),
 * which the server always accepts. Argon2id (id 0x00/0x01) responses cannot be
 * decrypted in PHP (libsodium has no 4-lane argon2), so we never depend on
 * encrypted responses: we generate keys ourselves and track them locally.
 */

namespace ZenexCloud\MinioProvisioning;

use Aws\Credentials\Credentials;
use Aws\S3\S3Client;
use Aws\Signature\SignatureV4;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Psr7\Request;

class MinioException extends \Exception
{
    public $httpCode;
    public $apiCode;

    public function __construct($message, $httpCode = 0, $apiCode = '')
    {
        parent::__construct($message);
        $this->httpCode = $httpCode;
        $this->apiCode = $apiCode;
    }
}

class MinioAdmin
{
    const SIO_BUF = 16384;
    const PBKDF2_COST = 8192;

    private $endpoint;
    private $accessKey;
    private $secretKey;
    private $region;
    private $verifyTls;
    private $http;
    private $s3;
    public $lastLog = [];

    public function __construct($endpoint, $accessKey, $secretKey, $region = 'us-east-1', $verifyTls = true)
    {
        $endpoint = trim($endpoint);
        if (!preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }
        $this->endpoint = rtrim($endpoint, '/');
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->region = $region ?: 'us-east-1';
        $this->verifyTls = $verifyTls;
        $this->http = new HttpClient(['timeout' => 25, 'connect_timeout' => 8, 'http_errors' => false, 'verify' => $verifyTls]);
    }

    public function endpoint()
    {
        return $this->endpoint;
    }

    public function region()
    {
        return $this->region;
    }

    /* ------------------------------------------------------------------ */
    /* madmin payload crypto                                               */
    /* ------------------------------------------------------------------ */

    public static function encryptData($password, $plaintext)
    {
        $salt = random_bytes(32);
        $nonce8 = random_bytes(8);
        $key = hash_pbkdf2('sha256', $password, $salt, self::PBKDF2_COST, 32, true);

        $nonceFor = function ($counter) use ($nonce8) {
            return $nonce8 . pack('V', $counter); // little endian uint32
        };
        // associatedData = flag || Seal(nil, nonce(counter 0), nil, userAD=nil)
        $tag0 = '';
        $r = openssl_encrypt('', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonceFor(0), $tag0, '', 16);
        if ($r === false || strlen($tag0) !== 16) {
            throw new MinioException('Encryption init failed (openssl)');
        }

        $out = $salt . chr(0x02) . $nonce8;
        $len = strlen($plaintext);
        $seq = 1;
        $offset = 0;
        // full fragments are emitted only while more data follows them
        while ($len - $offset > self::SIO_BUF) {
            $tag = '';
            $ct = openssl_encrypt(substr($plaintext, $offset, self::SIO_BUF), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonceFor($seq), $tag, chr(0x00) . $tag0, 16);
            $out .= $ct . $tag;
            $offset += self::SIO_BUF;
            $seq++;
        }
        $tag = '';
        $ct = openssl_encrypt((string)substr($plaintext, $offset), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonceFor($seq), $tag, chr(0x80) . $tag0, 16);
        $out .= $ct . $tag;
        return $out;
    }

    /** Only the PBKDF2 (0x02) variant can be decrypted in PHP. */
    public static function decryptData($password, $data)
    {
        if (strlen($data) < 41 + 16) {
            throw new MinioException('Encrypted payload too short');
        }
        $salt = substr($data, 0, 32);
        $id = ord($data[32]);
        $nonce8 = substr($data, 33, 8);
        if ($id !== 0x02) {
            throw new MinioException('Encrypted response uses argon2id (id ' . $id . '), not decryptable in PHP');
        }
        $key = hash_pbkdf2('sha256', $password, $salt, self::PBKDF2_COST, 32, true);
        $tag0 = '';
        openssl_encrypt('', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce8 . pack('V', 0), $tag0, '', 16);
        $body = substr($data, 41);
        $chunks = str_split($body, self::SIO_BUF + 16);
        $plain = '';
        $n = count($chunks);
        foreach ($chunks as $i => $chunk) {
            $final = ($i === $n - 1);
            $ct = substr($chunk, 0, -16);
            $tag = substr($chunk, -16);
            $p = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce8 . pack('V', $i + 1), $tag, chr($final ? 0x80 : 0x00) . $tag0);
            if ($p === false) {
                throw new MinioException('Decryption failed (not authentic)');
            }
            $plain .= $p;
        }
        return $plain;
    }

    /* ------------------------------------------------------------------ */
    /* Low level signed admin request                                      */
    /* ------------------------------------------------------------------ */

    public function adminRequest($method, $op, array $query = [], $body = null, $encrypt = false)
    {
        $url = $this->endpoint . '/minio/admin/v3/' . $op;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $payload = '';
        $headers = [];
        if ($body !== null) {
            $payload = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
            if ($encrypt) {
                $payload = self::encryptData($this->secretKey, $payload);
                $headers['Content-Type'] = 'application/octet-stream';
            } else {
                $headers['Content-Type'] = 'application/json';
            }
        }
        // MinIO admin API rejects (AccessDenied) requests without a signed payload hash;
        // the generic SignatureV4 (unlike S3SignatureV4) does not add it by itself.
        $headers['X-Amz-Content-Sha256'] = hash('sha256', $payload);
        $req = new Request($method, $url, $headers, $payload);
        $signer = new SignatureV4('s3', $this->region);
        $req = $signer->signRequest($req, new Credentials($this->accessKey, $this->secretKey));

        try {
            $res = $this->http->send($req);
        } catch (\Throwable $e) {
            throw new MinioException('Connection to MinIO failed: ' . $e->getMessage());
        }
        $code = $res->getStatusCode();
        $raw = (string)$res->getBody();
        $this->lastLog = ['method' => $method, 'op' => $op, 'query' => $query, 'http' => $code];
        if ($code < 200 || $code >= 300) {
            $err = json_decode($raw, true);
            $msg = is_array($err) ? (($err['Code'] ?? '') . ': ' . ($err['Message'] ?? '')) : ('HTTP ' . $code);
            if (!is_array($err) && preg_match('#<Code>(.*?)</Code>.*?<Message>(.*?)</Message>#s', $raw, $m)) {
                $msg = $m[1] . ': ' . $m[2];
                $err = ['Code' => $m[1]];
            }
            throw new MinioException('MinIO ' . $op . ' failed - ' . trim($msg), $code, is_array($err) ? ($err['Code'] ?? '') : '');
        }
        return $raw;
    }

    private function json($raw)
    {
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    /* ------------------------------------------------------------------ */
    /* Admin operations                                                    */
    /* ------------------------------------------------------------------ */

    public function serverInfo()
    {
        return $this->json($this->adminRequest('GET', 'info'));
    }

    /** Create user or change its password (same call). */
    public function addUser($accessKey, $secretKey, $status = 'enabled')
    {
        $this->adminRequest('PUT', 'add-user', ['accessKey' => $accessKey], ['secretKey' => $secretKey, 'status' => $status], true);
        return true;
    }

    public function userInfo($accessKey)
    {
        return $this->json($this->adminRequest('GET', 'user-info', ['accessKey' => $accessKey]));
    }

    public function userExists($accessKey)
    {
        try {
            $this->userInfo($accessKey);
            return true;
        } catch (MinioException $e) {
            if ($e->httpCode == 404 || stripos($e->apiCode, 'NoSuchUser') !== false || stripos($e->getMessage(), 'does not exist') !== false) {
                return false;
            }
            throw $e;
        }
    }

    public function setUserStatus($accessKey, $enabled)
    {
        $this->adminRequest('PUT', 'set-user-status', ['accessKey' => $accessKey, 'status' => $enabled ? 'enabled' : 'disabled']);
        return true;
    }

    public function removeUser($accessKey)
    {
        $this->adminRequest('DELETE', 'remove-user', ['accessKey' => $accessKey]);
        return true;
    }

    public function addCannedPolicy($name, array $policy)
    {
        $this->adminRequest('PUT', 'add-canned-policy', ['name' => $name], json_encode($policy, JSON_UNESCAPED_SLASHES));
        return true;
    }

    public function removeCannedPolicy($name)
    {
        $this->adminRequest('DELETE', 'remove-canned-policy', ['name' => $name]);
        return true;
    }

    public function attachUserPolicy($user, $policyName)
    {
        $this->adminRequest('PUT', 'set-user-or-group-policy', ['policyName' => $policyName, 'userOrGroup' => $user, 'isGroup' => 'false']);
        return true;
    }

    public function addServiceAccount($targetUser, $accessKey, $secretKey, $name = '', $description = '', array $policy = null, $expiration = null)
    {
        $body = ['targetUser' => $targetUser, 'accessKey' => $accessKey, 'secretKey' => $secretKey];
        if ($policy) {
            $body['policy'] = $policy; // json.RawMessage on the server side
        }
        if ($name !== '') {
            $body['name'] = $name;
        }
        if ($description !== '') {
            $body['description'] = $description;
        }
        if ($expiration) {
            $body['expiration'] = gmdate('Y-m-d\TH:i:s\Z', $expiration);
        }
        $this->adminRequest('PUT', 'add-service-account', [], $body, true);
        return true;
    }

    public function updateServiceAccount($accessKey, array $changes)
    {
        $this->adminRequest('POST', 'update-service-account', ['accessKey' => $accessKey], $changes, true);
        return true;
    }

    public function deleteServiceAccount($accessKey)
    {
        $this->adminRequest('DELETE', 'delete-service-account', ['accessKey' => $accessKey]);
        return true;
    }

    public function setBucketQuota($bucket, $bytes)
    {
        $this->adminRequest('PUT', 'set-bucket-quota', ['bucket' => $bucket], ['quota' => (int)$bytes, 'quotatype' => 'hard']);
        return true;
    }

    public function getBucketQuota($bucket)
    {
        return $this->json($this->adminRequest('GET', 'get-bucket-quota', ['bucket' => $bucket]));
    }

    public function dataUsageInfo()
    {
        return $this->json($this->adminRequest('GET', 'datausageinfo'));
    }

    /* ------------------------------------------------------------------ */
    /* S3 operations                                                       */
    /* ------------------------------------------------------------------ */

    public function s3($accessKey = null, $secretKey = null)
    {
        if ($accessKey === null && $this->s3) {
            return $this->s3;
        }
        $client = new S3Client([
            'version' => '2006-03-01',
            'region' => $this->region,
            'endpoint' => $this->endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $accessKey ?? $this->accessKey, 'secret' => $secretKey ?? $this->secretKey],
            'http' => ['verify' => $this->verifyTls, 'connect_timeout' => 8, 'timeout' => 60],
        ]);
        if ($accessKey === null) {
            $this->s3 = $client;
        }
        return $client;
    }

    public function bucketExists($bucket)
    {
        try {
            $this->s3()->headBucket(['Bucket' => $bucket]);
            return true;
        } catch (\Aws\S3\Exception\S3Exception $e) {
            if ($e->getStatusCode() == 404) {
                return false;
            }
            throw new MinioException('headBucket failed: ' . $e->getAwsErrorCode(), $e->getStatusCode(), (string)$e->getAwsErrorCode());
        }
    }

    public function createBucket($bucket)
    {
        try {
            $this->s3()->createBucket(['Bucket' => $bucket]);
        } catch (\Aws\S3\Exception\S3Exception $e) {
            $c = (string)$e->getAwsErrorCode();
            if ($c === 'BucketAlreadyOwnedByYou') {
                return true;
            }
            throw new MinioException('createBucket failed: ' . $c . ' ' . $e->getAwsErrorMessage(), $e->getStatusCode(), $c);
        }
        return true;
    }

    /** Count + size by listing (exact, used for small buckets / manual refresh). */
    public function bucketStatsByListing($bucket, $maxKeys = 200000)
    {
        $size = 0;
        $count = 0;
        $token = null;
        do {
            $args = ['Bucket' => $bucket, 'MaxKeys' => 1000];
            if ($token) {
                $args['ContinuationToken'] = $token;
            }
            $r = $this->s3()->listObjectsV2($args);
            foreach ((array)$r['Contents'] as $o) {
                $size += (int)$o['Size'];
                $count++;
            }
            $token = $r['IsTruncated'] ? $r['NextContinuationToken'] : null;
        } while ($token && $count < $maxKeys);
        return ['size' => $size, 'objects' => $count, 'complete' => $token === null];
    }

    /** Delete all object versions + delete markers, then the bucket. */
    public function deleteBucketForce($bucket)
    {
        $s3 = $this->s3();
        if (!$this->bucketExists($bucket)) {
            return true;
        }
        $keyMarker = null;
        $verMarker = null;
        do {
            $args = ['Bucket' => $bucket, 'MaxKeys' => 1000];
            if ($keyMarker !== null) {
                $args['KeyMarker'] = $keyMarker;
                $args['VersionIdMarker'] = $verMarker;
            }
            $r = $s3->listObjectVersions($args);
            $objs = [];
            foreach (array_merge((array)$r['Versions'], (array)$r['DeleteMarkers']) as $v) {
                $objs[] = ['Key' => $v['Key'], 'VersionId' => $v['VersionId']];
            }
            foreach (array_chunk($objs, 1000) as $chunk) {
                $s3->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => $chunk, 'Quiet' => true]]);
            }
            $more = !empty($r['IsTruncated']);
            $keyMarker = $more ? $r['NextKeyMarker'] : null;
            $verMarker = $more ? $r['NextVersionIdMarker'] : null;
        } while ($more);
        // abort pending multipart uploads
        try {
            $mp = $s3->listMultipartUploads(['Bucket' => $bucket]);
            foreach ((array)$mp['Uploads'] as $u) {
                $s3->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $u['Key'], 'UploadId' => $u['UploadId']]);
            }
        } catch (\Throwable $e) {
        }
        $s3->deleteBucket(['Bucket' => $bucket]);
        return true;
    }
}
