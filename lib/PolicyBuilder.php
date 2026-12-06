<?php
/**
 * MinIo Provisioning - policy presets and custom-policy validator.
 *
 * Every policy given to a client user is scoped to that client's single bucket.
 * A guard Deny statement is always appended so that even "s3:*" cannot delete
 * the bucket, change its bucket policy, or touch replication / object lock.
 */

namespace ZenexCloud\MinioProvisioning;

class PolicyBuilder
{
    const MAX_CUSTOM_BYTES = 20480;

    public static function presets()
    {
        return [
            'readwrite' => ['label' => 'Read & Write', 'desc' => 'Full object access: upload, download, list and delete files.'],
            'readonly' => ['label' => 'Read Only', 'desc' => 'List and download files. Uploads and deletes are blocked.'],
            'writeonly' => ['label' => 'Write Only', 'desc' => 'Upload files only (backups / log shipping). No listing or download.'],
            'custom' => ['label' => 'Custom JSON', 'desc' => 'Your own IAM policy, limited to this bucket.'],
        ];
    }

    public static function guardStatement($bucket)
    {
        return [
            'Sid' => 'ZenexCloudGuard',
            'Effect' => 'Deny',
            'Action' => [
                's3:CreateBucket', 's3:DeleteBucket', 's3:PutBucketPolicy', 's3:DeleteBucketPolicy',
                's3:PutReplicationConfiguration', 's3:PutBucketObjectLockConfiguration',
            ],
            'Resource' => ['arn:aws:s3:::' . $bucket, 'arn:aws:s3:::' . $bucket . '/*'],
        ];
    }

    /** Returns policy array for a preset (without guard). */
    public static function preset($preset, $bucket)
    {
        $b = 'arn:aws:s3:::' . $bucket;
        switch ($preset) {
            case 'readonly':
                $st = [
                    ['Effect' => 'Allow', 'Action' => ['s3:GetBucketLocation', 's3:ListBucket', 's3:ListBucketVersions'], 'Resource' => [$b]],
                    ['Effect' => 'Allow', 'Action' => ['s3:GetObject', 's3:GetObjectVersion', 's3:GetObjectTagging', 's3:GetObjectRetention', 's3:GetObjectLegalHold'], 'Resource' => [$b . '/*']],
                ];
                break;
            case 'writeonly':
                $st = [
                    ['Effect' => 'Allow', 'Action' => ['s3:GetBucketLocation', 's3:ListBucketMultipartUploads'], 'Resource' => [$b]],
                    ['Effect' => 'Allow', 'Action' => ['s3:PutObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts'], 'Resource' => [$b . '/*']],
                ];
                break;
            case 'readwrite':
            default:
                $st = [
                    ['Effect' => 'Allow', 'Action' => [
                        's3:GetBucketLocation', 's3:ListBucket', 's3:ListBucketVersions', 's3:ListBucketMultipartUploads',
                        's3:GetBucketVersioning', 's3:PutBucketVersioning',
                        's3:GetLifecycleConfiguration', 's3:PutLifecycleConfiguration', 's3:GetBucketTagging', 's3:PutBucketTagging',
                        's3:GetBucketNotification', 's3:GetBucketPolicy', 's3:GetBucketObjectLockConfiguration', 's3:GetEncryptionConfiguration',
                    ], 'Resource' => [$b]],
                    ['Effect' => 'Allow', 'Action' => ['s3:*'], 'Resource' => [$b . '/*']],
                ];
        }
        return ['Version' => '2012-10-17', 'Statement' => $st];
    }

    public static function withGuard(array $policy, $bucket)
    {
        $st = [];
        foreach ($policy['Statement'] as $s) {
            if (($s['Sid'] ?? '') !== 'ZenexCloudGuard') {
                $st[] = $s;
            }
        }
        $st[] = self::guardStatement($bucket);
        return ['Version' => '2012-10-17', 'Statement' => $st];
    }

    /**
     * Validate a client supplied policy. Returns the normalised policy array
     * (guard NOT included) or throws \InvalidArgumentException with a
     * client-safe message.
     */
    public static function validateCustom($json, $bucket)
    {
        if (!is_string($json) || trim($json) === '') {
            throw new \InvalidArgumentException('Policy JSON is empty.');
        }
        if (strlen($json) > self::MAX_CUSTOM_BYTES) {
            throw new \InvalidArgumentException('Policy is too large (max 20 KB).');
        }
        $p = json_decode($json, true);
        if (!is_array($p) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException('Invalid JSON: ' . json_last_error_msg());
        }
        $allowedTop = ['Version', 'Statement', 'Id'];
        foreach (array_keys($p) as $k) {
            if (!in_array($k, $allowedTop, true)) {
                throw new \InvalidArgumentException('Unsupported top-level key "' . $k . '".');
            }
        }
        if (isset($p['Version']) && $p['Version'] !== '2012-10-17') {
            throw new \InvalidArgumentException('Version must be "2012-10-17".');
        }
        $stmts = $p['Statement'] ?? null;
        if (is_array($stmts) && isset($stmts['Effect'])) {
            $stmts = [$stmts];
        }
        if (!is_array($stmts) || !$stmts) {
            throw new \InvalidArgumentException('Policy needs at least one Statement.');
        }
        if (count($stmts) > 30) {
            throw new \InvalidArgumentException('Too many statements (max 30).');
        }
        $bArn = 'arn:aws:s3:::' . $bucket;
        $out = [];
        foreach (array_values($stmts) as $i => $s) {
            $n = $i + 1;
            if (!is_array($s)) {
                throw new \InvalidArgumentException("Statement #$n is not an object.");
            }
            foreach (array_keys($s) as $k) {
                if (!in_array($k, ['Sid', 'Effect', 'Action', 'Resource', 'Condition'], true)) {
                    throw new \InvalidArgumentException("Statement #$n: \"$k\" is not allowed (allowed: Sid, Effect, Action, Resource, Condition).");
                }
            }
            if (($s['Sid'] ?? '') === 'ZenexCloudGuard') {
                continue; // re-added server side
            }
            if (!in_array($s['Effect'] ?? '', ['Allow', 'Deny'], true)) {
                throw new \InvalidArgumentException("Statement #$n: Effect must be Allow or Deny.");
            }
            $actions = (array)($s['Action'] ?? []);
            if (!$actions) {
                throw new \InvalidArgumentException("Statement #$n: Action is required.");
            }
            foreach ($actions as $a) {
                if (!is_string($a) || !preg_match('/^s3:[A-Za-z*?]+$/', $a)) {
                    throw new \InvalidArgumentException("Statement #$n: action \"" . (is_string($a) ? $a : '?') . '" is not allowed. Only s3:* actions can be used.');
                }
            }
            $res = (array)($s['Resource'] ?? []);
            if (!$res) {
                throw new \InvalidArgumentException("Statement #$n: Resource is required.");
            }
            foreach ($res as $r) {
                if (!is_string($r) || !($r === $bArn || strpos($r, $bArn . '/') === 0)) {
                    throw new \InvalidArgumentException("Statement #$n: resource \"" . (is_string($r) ? $r : '?') . "\" is outside your bucket. Use $bArn or $bArn/...");
                }
            }
            if (isset($s['Condition']) && !is_array($s['Condition'])) {
                throw new \InvalidArgumentException("Statement #$n: Condition must be an object.");
            }
            $clean = ['Effect' => $s['Effect'], 'Action' => array_values($actions), 'Resource' => array_values($res)];
            if (!empty($s['Sid']) && is_string($s['Sid'])) {
                $clean['Sid'] = preg_replace('/[^A-Za-z0-9]/', '', $s['Sid']);
            }
            if (!empty($s['Condition'])) {
                $clean['Condition'] = $s['Condition'];
            }
            $out[] = $clean;
        }
        if (!$out) {
            throw new \InvalidArgumentException('Policy needs at least one Statement.');
        }
        return ['Version' => '2012-10-17', 'Statement' => $out];
    }

    /** Anonymous public-read bucket policy (download only, no listing). */
    public static function publicReadBucketPolicy($bucket)
    {
        return [
            'Version' => '2012-10-17',
            'Statement' => [[
                'Sid' => 'ZenexCloudPublicRead',
                'Effect' => 'Allow',
                'Principal' => ['AWS' => ['*']],
                'Action' => ['s3:GetObject'],
                'Resource' => ['arn:aws:s3:::' . $bucket . '/*'],
            ]],
        ];
    }
}
