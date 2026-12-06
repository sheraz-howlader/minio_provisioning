<?php
/**
 * MinIo Provisioning - service level logic shared by the module functions,
 * the admin buttons and the client-area AJAX endpoint.
 */

namespace ZenexCloud\MinioProvisioning;

use WHMCS\Database\Capsule;

class Provisioner
{
    const T_SERVICE = 'mod_minio_provisioning';
    const T_KEYS = 'mod_minio_provisioning_keys';
    const T_UNLINKED = 'mod_minio_provisioning_unlinked';
    const MODULE = 'minio_provisioning';
    const USAGE_TTL = 600; // seconds

    private static $schemaChecked = false;

    /* ------------------------------------------------------------------ */
    /* Schema                                                              */
    /* ------------------------------------------------------------------ */

    public static function ensureSchema()
    {
        if (self::$schemaChecked) {
            return;
        }
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::T_SERVICE)) {
            $schema->create(self::T_SERVICE, function ($t) {
                $t->unsignedInteger('service_id')->primary();
                $t->unsignedInteger('server_id')->default(0);
                $t->string('username', 64);
                $t->string('bucket', 64);
                $t->string('policy_name', 96);
                $t->string('policy_preset', 16)->default('readwrite');
                $t->mediumText('policy_custom')->nullable();
                $t->boolean('public_read')->default(false);
                $t->char('pw_hash', 64)->nullable();
                $t->unsignedBigInteger('quota_bytes')->default(0);
                $t->unsignedBigInteger('usage_bytes')->default(0);
                $t->unsignedBigInteger('usage_objects')->default(0);
                $t->timestamp('usage_updated')->nullable();
                $t->string('usage_source', 16)->nullable();
                $t->timestamps();
                $t->unique('pw_hash');
                $t->index('username');
            });
        }
        if (!$schema->hasTable(self::T_KEYS)) {
            $schema->create(self::T_KEYS, function ($t) {
                $t->increments('id');
                $t->unsignedInteger('service_id');
                $t->string('access_key', 32)->unique();
                $t->string('name', 64)->default('');
                $t->string('preset', 16)->default('inherit');
                $t->boolean('enabled')->default(true);
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
                $t->index('service_id');
            });
        }
        if (!$schema->hasTable(self::T_UNLINKED)) {
            $schema->create(self::T_UNLINKED, function ($t) {
                $t->increments('id');
                $t->string('username', 64)->unique();
                $t->string('bucket', 64);
                $t->unsignedInteger('server_id')->default(0);
                $t->text('password_enc')->nullable();
                $t->mediumText('keys_json')->nullable();
                $t->unsignedInteger('from_service')->default(0);
                $t->unsignedInteger('from_client')->default(0);
                $t->timestamp('unlinked_at')->nullable();
            });
        }
        self::$schemaChecked = true;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    public static function client(array $params)
    {
        $host = trim((string)($params['serverhostname'] ?: $params['serverip']));
        if ($host === '') {
            throw new MinioException('No MinIO server is assigned to this service.');
        }
        $scheme = (!empty($params['serversecure']) && $params['serversecure'] !== 'off') ? 'https' : 'http';
        $portNum = (int)($params['serverport'] ?? 0);
        $port = ($portNum && !($scheme === 'https' && $portNum === 443) && !($scheme === 'http' && $portNum === 80)) ? ':' . $portNum : '';
        if (preg_match('#^https?://#i', $host)) {
            $endpoint = $host;
        } else {
            $endpoint = $scheme . '://' . $host . (strpos($host, ':') === false ? $port : '');
        }
        $region = trim((string)($params['configoption2'] ?? '')) ?: 'us-east-1';
        return new MinioAdmin($endpoint, $params['serverusername'], $params['serverpassword'], $region, true);
    }

    public static function row($serviceId)
    {
        self::ensureSchema();
        return Capsule::table(self::T_SERVICE)->where('service_id', (int)$serviceId)->first();
    }

    public static function saveRow($serviceId, array $data)
    {
        self::ensureSchema();
        $data['updated_at'] = date('Y-m-d H:i:s');
        if (self::row($serviceId)) {
            Capsule::table(self::T_SERVICE)->where('service_id', (int)$serviceId)->update($data);
        } else {
            $data['service_id'] = (int)$serviceId;
            $data['created_at'] = $data['updated_at'];
            Capsule::table(self::T_SERVICE)->insert($data);
        }
    }

    /** GB from a configurable option (Quota / Storage / Disk) or product option 1. */
    public static function quotaBytes(array $params)
    {
        $gb = null;
        foreach ((array)($params['configoptions'] ?? []) as $name => $val) {
            if (preg_match('/quota|storage|disk|space/i', (string)$name) && is_numeric($val) && $val > 0) {
                $gb = (float)$val;
                break;
            }
        }
        if ($gb === null) {
            $gb = (float)($params['configoption1'] ?? 0);
        }
        return $gb > 0 ? (int)round($gb * 1073741824) : 0;
    }

    public static function maxKeys(array $params)
    {
        $n = (int)($params['configoption3'] ?? 5);
        return $n > 0 ? min($n, 50) : 5;
    }

    public static function deleteDataOnTerminate(array $params)
    {
        $v = $params['configoption4'] ?? 'on';
        return $v === 'on' || $v === '1' || $v === 1 || $v === true || $v === 'yes';
    }

    public static function slug($s)
    {
        $s = (string)$s;
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = $t;
            }
        }
        $s = strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $s));
        return substr($s, 0, 20);
    }

    /** name-userid-serviceid (also a valid bucket name). */
    public static function buildUsername(array $params)
    {
        $first = $params['clientsdetails']['firstname'] ?? '';
        $name = self::slug($first);
        if (strlen($name) < 2) {
            $name = self::slug($params['clientsdetails']['lastname'] ?? '') ?: 'user';
        }
        return $name . '-' . (int)$params['userid'] . '-' . (int)$params['serviceid'];
    }

    public static function pwHash($password)
    {
        global $cc_encryption_hash;
        $key = (string)($cc_encryption_hash ?? 'mzp');
        return hash_hmac('sha256', $password, 'mzp|' . $key);
    }

    /** 8 chars, mixed case + digit, no look-alikes, unique across services. */
    public static function generatePassword($excludeServiceId = 0)
    {
        self::ensureSchema();
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digit = '23456789';
        $all = $lower . $upper . $digit;
        for ($try = 0; $try < 50; $try++) {
            $chars = [
                $lower[random_int(0, strlen($lower) - 1)],
                $upper[random_int(0, strlen($upper) - 1)],
                $digit[random_int(0, strlen($digit) - 1)],
            ];
            while (count($chars) < 8) {
                $chars[] = $all[random_int(0, strlen($all) - 1)];
            }
            for ($i = count($chars) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
            }
            $pw = implode('', $chars);
            if (self::passwordIsUnique($pw, $excludeServiceId)) {
                return $pw;
            }
        }
        throw new MinioException('Could not generate a unique password.');
    }

    public static function passwordIsUnique($password, $excludeServiceId = 0)
    {
        self::ensureSchema();
        return !Capsule::table(self::T_SERVICE)
            ->where('pw_hash', self::pwHash($password))
            ->where('service_id', '!=', (int)$excludeServiceId)
            ->exists();
    }

    /** Client supplied password rules. Returns error string or null. */
    public static function passwordRuleError($pw)
    {
        if (!is_string($pw) || strlen($pw) < 8 || strlen($pw) > 40) {
            return 'Password must be 8 to 40 characters long.';
        }
        if (!preg_match('/^[A-Za-z0-9!@#%^*_+\-=.,:~]+$/', $pw)) {
            return 'Password may contain letters, digits and ! @ # % ^ * _ + - = . , : ~ only.';
        }
        if (!preg_match('/[a-z]/', $pw) || !preg_match('/[A-Z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
            return 'Password needs at least one lowercase letter, one uppercase letter and one digit.';
        }
        return null;
    }

    public static function storedPassword($serviceId)
    {
        $enc = Capsule::table('tblhosting')->where('id', (int)$serviceId)->value('password');
        if (!$enc) {
            return '';
        }
        $r = localAPI('DecryptPassword', ['password2' => $enc]);
        return (string)($r['password'] ?? '');
    }

    public static function log($action, $request, $response, array $secrets = [])
    {
        $secrets = array_values(array_filter($secrets, function ($s) {
            return is_string($s) && $s !== '';
        }));
        logModuleCall(self::MODULE, $action, $request, $response, null, $secrets);
    }

    public static function activity($text, $userId)
    {
        logActivity('MinIO Provisioning: ' . $text, (int)$userId);
    }

    /* ------------------------------------------------------------------ */
    /* Lifecycle                                                           */
    /* ------------------------------------------------------------------ */

    public static function create(array $params)
    {
        self::ensureSchema();
        $sid = (int)$params['serviceid'];
        $api = self::client($params);
        $row = self::row($sid);

        $username = $row ? $row->username : self::buildUsername($params);
        $bucket = $row ? $row->bucket : $username;
        $policyName = $row ? $row->policy_name : 'zc-' . $username;
        $preset = $row ? $row->policy_preset : 'readwrite';
        $password = self::generatePassword($sid);
        $quota = self::quotaBytes($params);

        $api->addUser($username, $password, 'enabled');
        $api->createBucket($bucket);
        $policy = self::currentPolicy($row, $bucket, $preset);
        $api->addCannedPolicy($policyName, PolicyBuilder::withGuard($policy, $bucket));
        $api->attachUserPolicy($username, $policyName);
        if ($quota > 0) {
            $api->setBucketQuota($bucket, $quota);
        }

        self::saveRow($sid, [
            'server_id' => (int)$params['serverid'],
            'username' => $username,
            'bucket' => $bucket,
            'policy_name' => $policyName,
            'policy_preset' => $preset,
            'pw_hash' => self::pwHash($password),
            'quota_bytes' => $quota,
        ]);
        Capsule::table('tblhosting')->where('id', $sid)->update([
            'username' => $username,
            'password' => encrypt($password),
            'domain' => $bucket,
        ]);
        self::log('CreateAccount', ['username' => $username, 'bucket' => $bucket, 'quota' => $quota, 'endpoint' => $api->endpoint()], 'success', [$password]);
        return 'success';
    }

    private static function currentPolicy($row, $bucket, $preset)
    {
        if ($row && $preset === 'custom' && $row->policy_custom) {
            $p = json_decode($row->policy_custom, true);
            if (is_array($p) && !empty($p['Statement'])) {
                return $p;
            }
        }
        return PolicyBuilder::preset($preset === 'custom' ? 'readwrite' : $preset, $bucket);
    }

    /**
     * Detach the bucket from this service WITHOUT touching MinIO (user, bucket,
     * data, password and API keys stay). The password and key list are kept in
     * an encrypted "unlinked" register so a later Import can restore them.
     */
    public static function unlink(array $params)
    {
        $row = self::requireRow($params);
        $sid = (int)$row->service_id;
        $keys = [];
        foreach (self::keys($sid) as $k) {
            $keys[] = ['access_key' => $k->access_key, 'name' => $k->name, 'preset' => $k->preset,
                       'enabled' => (int)$k->enabled, 'expires_at' => $k->expires_at, 'created_at' => $k->created_at];
        }
        $pw = self::storedPassword($sid);
        Capsule::table(self::T_UNLINKED)->where('username', $row->username)->delete();
        Capsule::table(self::T_UNLINKED)->insert([
            'username' => $row->username,
            'bucket' => $row->bucket,
            'server_id' => (int)$row->server_id,
            'password_enc' => $pw !== '' ? encrypt($pw) : null,
            'keys_json' => json_encode($keys),
            'from_service' => $sid,
            'from_client' => (int)$params['userid'],
            'unlinked_at' => date('Y-m-d H:i:s'),
        ]);
        Capsule::table(self::T_KEYS)->where('service_id', $sid)->delete();
        Capsule::table(self::T_SERVICE)->where('service_id', $sid)->delete();
        Capsule::table('tblhosting')->where('id', $sid)->update(['username' => '', 'password' => '', 'domain' => '',
            'diskusage' => 0, 'disklimit' => 0]);
        self::log('Unlink', ['username' => $row->username, 'bucket' => $row->bucket, 'keys' => count($keys)], 'success (MinIO untouched)', [$pw]);
        self::activity('Admin unlinked bucket "' . $row->bucket . '" (user ' . $row->username . ') from the service; data kept on MinIO - Service ID: ' . $sid, $params['userid']);
        return 'success';
    }

    public static function unlinkedList($limit = 15)
    {
        self::ensureSchema();
        return Capsule::table(self::T_UNLINKED)->orderBy('unlinked_at', 'desc')->limit($limit)->get();
    }

    /**
     * Adopt an EXISTING MinIO user + bucket into this service (no data is
     * moved or deleted). Admin fills the service's Username (MinIO user),
     * Password (current secret, or empty to set a new one) and Domain
     * (bucket name), then runs the "Import Existing Bucket" button.
     */
    public static function import(array $params)
    {
        self::ensureSchema();
        $sid = (int)$params['serviceid'];
        if (self::row($sid)) {
            throw new \InvalidArgumentException('This service is already linked to MinIO. Nothing to import.');
        }
        $h = Capsule::table('tblhosting')->where('id', $sid)->first();
        $username = trim((string)$h->username);
        $bucket = strtolower(trim((string)$h->domain));
        $password = (string)self::storedPassword($sid);

        if ($username === '' || $bucket === '') {
            throw new \InvalidArgumentException('Fill the service "Username" (existing MinIO user) and "Domain" (existing bucket name) first, save, then click Import.');
        }
        if (!preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $bucket)) {
            throw new \InvalidArgumentException('"' . $bucket . '" is not a valid bucket name.');
        }
        $dup = Capsule::table(self::T_SERVICE)->where('username', $username)->orWhere('bucket', $bucket)->value('service_id');
        if ($dup) {
            throw new \InvalidArgumentException('User or bucket is already linked to service #' . $dup . '.');
        }

        $api = self::client($params);
        if (!$api->userExists($username)) {
            throw new \InvalidArgumentException('MinIO user "' . $username . '" does not exist on ' . $api->endpoint() . '.');
        }
        if (!$api->bucketExists($bucket)) {
            throw new \InvalidArgumentException('Bucket "' . $bucket . '" does not exist on ' . $api->endpoint() . '.');
        }

        // Was this bucket unlinked from another service? (password + keys remembered)
        $reg = Capsule::table(self::T_UNLINKED)->where('username', $username)->first();
        $sameClient = $reg && (int)$reg->from_client === (int)$params['userid'];
        $regPw = '';
        if ($reg && $reg->password_enc) {
            $regPw = (string)(localAPI('DecryptPassword', ['password2' => $reg->password_enc])['password'] ?? '');
        }
        $restoredPw = false;
        if ($password === '' && $sameClient && $regPw !== '') {
            $password = $regPw;           // same owner: keep the old password
            $restoredPw = true;
        }

        // Keep the client's current password when it is known and correct.
        $passwordSet = false;
        if ($password !== '') {
            try {
                $api->s3($username, $password)->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1]);
            } catch (\Aws\S3\Exception\S3Exception $e) {
                $code = (string)$e->getAwsErrorCode();
                if (in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch'], true)) {
                    throw new \InvalidArgumentException('The password in WHMCS does not match MinIO user "' . $username . '". Enter the correct current password, or clear the Password field to set a new one.');
                }
                // AccessDenied = credentials valid but the old policy can't list; acceptable.
            }
        } else {
            $password = self::generatePassword($sid);
            $api->addUser($username, $password, 'enabled');
            $passwordSet = true;
        }

        $policyName = 'zc-' . $username;
        $policy = PolicyBuilder::preset('readwrite', $bucket);
        $api->addCannedPolicy($policyName, PolicyBuilder::withGuard($policy, $bucket));
        $api->attachUserPolicy($username, $policyName);
        $quota = self::quotaBytes($params);
        if ($quota > 0) {
            $api->setBucketQuota($bucket, $quota);
        }

        // Keep the bucket's real anonymous-access state (an existing public-read bucket policy).
        $isPublic = false;
        try {
            $bp = (string)$api->s3()->getBucketPolicy(['Bucket' => $bucket])['Policy'];
            $isPublic = (bool)preg_match('/"Principal"\s*:\s*(\{\s*"AWS"\s*:\s*\[?\s*)?"\*"/', $bp) && stripos($bp, 's3:GetObject') !== false;
        } catch (\Throwable $e) {
        }

        $hash = self::pwHash($password);
        self::saveRow($sid, [
            'public_read' => $isPublic ? 1 : 0,
            'server_id' => (int)$params['serverid'],
            'username' => $username,
            'bucket' => $bucket,
            'policy_name' => $policyName,
            'policy_preset' => 'readwrite',
            'pw_hash' => self::passwordIsUnique($password, $sid) ? $hash : null,
            'quota_bytes' => $quota,
        ]);
        // API keys from the register: restore for the same client, revoke for a new owner.
        $keyNote = '';
        if ($reg) {
            $oldKeys = json_decode((string)$reg->keys_json, true) ?: [];
            if ($sameClient) {
                foreach ($oldKeys as $k) {
                    if (!Capsule::table(self::T_KEYS)->where('access_key', $k['access_key'])->exists()) {
                        Capsule::table(self::T_KEYS)->insert(['service_id' => $sid, 'access_key' => $k['access_key'], 'name' => (string)$k['name'],
                            'preset' => (string)$k['preset'], 'enabled' => (int)$k['enabled'], 'expires_at' => $k['expires_at'] ?: null,
                            'created_at' => $k['created_at'] ?: date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
                    }
                }
                $keyNote = count($oldKeys) . ' API key(s) restored';
            } else {
                $n = 0;
                foreach ($oldKeys as $k) {
                    try {
                        $api->deleteServiceAccount($k['access_key']);
                        $n++;
                    } catch (\Throwable $e) {
                    }
                }
                $keyNote = $n . ' old API key(s) revoked (new owner)';
            }
            Capsule::table(self::T_UNLINKED)->where('id', $reg->id)->delete();
        }

        $upd = ['domain' => $bucket];
        if ($passwordSet || $restoredPw) {
            $upd['password'] = encrypt($password);
        }
        if ($h->domainstatus === 'Pending') {
            $upd['domainstatus'] = 'Active';
        }
        Capsule::table('tblhosting')->where('id', $sid)->update($upd);
        try {
            self::refreshUsage($params, true);
        } catch (\Throwable $e) {
        }
        $how = $passwordSet ? 'new password' : ($restoredPw ? 'password restored' : 'password kept');
        self::log('ImportExisting', ['username' => $username, 'bucket' => $bucket, 'quota' => $quota, 'password' => $how, 'keys' => $keyNote, 'fromService' => $reg->from_service ?? null], 'success', [$password]);
        self::activity('Admin imported existing bucket "' . $bucket . '" (user ' . $username . '; ' . $how . ($keyNote ? '; ' . $keyNote : '') . ')'
            . ($reg ? ' from service #' . (int)$reg->from_service : '') . ' - Service ID: ' . $sid, $params['userid']);
        return 'success';
    }

    public static function requireRow(array $params)
    {
        $row = self::row($params['serviceid']);
        if (!$row) {
            throw new MinioException('This service has not been provisioned on MinIO yet.');
        }
        return $row;
    }

    public static function suspend(array $params, $enabled)
    {
        $row = self::row($params['serviceid']);
        if (!$row) {
            self::log($enabled ? 'UnsuspendAccount' : 'SuspendAccount', ['serviceid' => $params['serviceid']], 'not linked to a bucket - nothing to do');
            return 'success';
        }
        $api = self::client($params);
        $api->setUserStatus($row->username, $enabled);
        // service accounts follow the parent user status, but disable them explicitly too
        foreach (Capsule::table(self::T_KEYS)->where('service_id', $row->service_id)->get() as $k) {
            try {
                $api->updateServiceAccount($k->access_key, self::keyUpdateBody($row, $k, $enabled && $k->enabled));
            } catch (\Throwable $e) {
            }
        }
        self::log($enabled ? 'UnsuspendAccount' : 'SuspendAccount', ['username' => $row->username], 'success');
        return 'success';
    }

    public static function terminate(array $params)
    {
        $row = self::row($params['serviceid']);
        if (!$row) {
            // Unlinked / never provisioned: there is no bucket owned by this service, so nothing is deleted.
            self::log('TerminateAccount', ['serviceid' => $params['serviceid']], 'not linked to a bucket - nothing deleted');
            return 'success';
        }
        $api = self::client($params);
        $notes = [];
        foreach (Capsule::table(self::T_KEYS)->where('service_id', $row->service_id)->get() as $k) {
            try {
                $api->deleteServiceAccount($k->access_key);
            } catch (\Throwable $e) {
                $notes[] = 'key ' . $k->access_key . ': ' . $e->getMessage();
            }
        }
        if (self::deleteDataOnTerminate($params)) {
            $api->deleteBucketForce($row->bucket);
        }
        try {
            $api->removeUser($row->username);
        } catch (MinioException $e) {
            if ($e->httpCode != 404) {
                throw $e;
            }
        }
        try {
            $api->removeCannedPolicy($row->policy_name);
        } catch (\Throwable $e) {
            $notes[] = 'policy: ' . $e->getMessage();
        }
        Capsule::table(self::T_KEYS)->where('service_id', $row->service_id)->delete();
        Capsule::table(self::T_SERVICE)->where('service_id', $row->service_id)->delete();
        self::log('TerminateAccount', ['username' => $row->username, 'bucket' => $row->bucket, 'deleteData' => self::deleteDataOnTerminate($params)], $notes ? implode("\n", $notes) : 'success');
        return 'success';
    }

    public static function changePackage(array $params)
    {
        $row = self::requireRow($params);
        $api = self::client($params);
        $quota = self::quotaBytes($params);
        $api->setBucketQuota($row->bucket, $quota);
        self::saveRow($row->service_id, ['quota_bytes' => $quota]);
        self::log('ChangePackage', ['bucket' => $row->bucket, 'quota' => $quota], 'success');
        return 'success';
    }

    /** Sets a password on MinIO first, then stores it in WHMCS. */
    public static function setPassword(array $params, $password)
    {
        $row = self::requireRow($params);
        $err = self::passwordRuleError($password);
        if ($err) {
            throw new \InvalidArgumentException($err);
        }
        if (!self::passwordIsUnique($password, $row->service_id)) {
            throw new \InvalidArgumentException('This password is already in use. Please choose a different one.');
        }
        $api = self::client($params);
        $status = (($params['status'] ?? 'Active') === 'Suspended') ? 'disabled' : 'enabled';
        $api->addUser($row->username, $password, $status);
        Capsule::table('tblhosting')->where('id', $row->service_id)->update(['password' => encrypt($password)]);
        self::saveRow($row->service_id, ['pw_hash' => self::pwHash($password)]);
        self::log('ChangePassword', ['username' => $row->username], 'success', [$password]);
        return true;
    }

    public static function applyPolicy(array $params, $preset, $customJson = null)
    {
        $row = self::requireRow($params);
        $presets = PolicyBuilder::presets();
        if (!isset($presets[$preset])) {
            throw new \InvalidArgumentException('Unknown policy preset.');
        }
        if ($preset === 'custom') {
            $policy = PolicyBuilder::validateCustom($customJson, $row->bucket);
        } else {
            $policy = PolicyBuilder::preset($preset, $row->bucket);
        }
        $api = self::client($params);
        try {
            $api->addCannedPolicy($row->policy_name, PolicyBuilder::withGuard($policy, $row->bucket));
        } catch (MinioException $e) {
            if (stripos($e->apiCode, 'MalformedIAMPolicy') !== false || stripos($e->apiCode, 'MalformedPolicy') !== false) {
                $m = preg_replace('/^.*?-\s*[A-Za-z]+:\s*/', '', $e->getMessage());
                throw new \InvalidArgumentException('Policy rejected by the storage server: ' . $m);
            }
            throw $e;
        }
        $api->attachUserPolicy($row->username, $row->policy_name);
        self::saveRow($row->service_id, [
            'policy_preset' => $preset,
            'policy_custom' => $preset === 'custom' ? json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) : null,
        ]);
        self::log('ApplyPolicy', ['username' => $row->username, 'preset' => $preset, 'policy' => $policy], 'success');
        return $policy;
    }

    public static function setPublicRead(array $params, $public)
    {
        $row = self::requireRow($params);
        $api = self::client($params);
        $s3 = $api->s3();
        if ($public) {
            $s3->putBucketPolicy(['Bucket' => $row->bucket, 'Policy' => json_encode(PolicyBuilder::publicReadBucketPolicy($row->bucket), JSON_UNESCAPED_SLASHES)]);
        } else {
            try {
                $s3->deleteBucketPolicy(['Bucket' => $row->bucket]);
            } catch (\Aws\S3\Exception\S3Exception $e) {
                if ($e->getAwsErrorCode() !== 'NoSuchBucketPolicy') {
                    throw $e;
                }
            }
        }
        self::saveRow($row->service_id, ['public_read' => $public ? 1 : 0]);
        self::log('SetPublicRead', ['bucket' => $row->bucket, 'public' => (bool)$public], 'success');
        return true;
    }

    /** Re-apply user, policy, quota and public flag from the local record. */
    public static function resync(array $params)
    {
        $row = self::requireRow($params);
        $api = self::client($params);
        $pw = self::storedPassword($row->service_id);
        if ($pw !== '') {
            $api->addUser($row->username, $pw, (($params['status'] ?? 'Active') === 'Suspended') ? 'disabled' : 'enabled');
        }
        if (!$api->bucketExists($row->bucket)) {
            $api->createBucket($row->bucket);
        }
        $policy = self::currentPolicy($row, $row->bucket, $row->policy_preset);
        $api->addCannedPolicy($row->policy_name, PolicyBuilder::withGuard($policy, $row->bucket));
        $api->attachUserPolicy($row->username, $row->policy_name);
        $quota = self::quotaBytes($params);
        if ($quota > 0) {
            $api->setBucketQuota($row->bucket, $quota);
        }
        self::saveRow($row->service_id, ['quota_bytes' => $quota]);
        self::log('Resync', ['username' => $row->username, 'bucket' => $row->bucket, 'quota' => $quota], 'success', [$pw]);
        return 'success';
    }

    /* ------------------------------------------------------------------ */
    /* Usage                                                               */
    /* ------------------------------------------------------------------ */

    public static function refreshUsage(array $params, $force = false)
    {
        $row = self::requireRow($params);
        if (!$force && $row->usage_updated && (time() - strtotime($row->usage_updated)) < self::USAGE_TTL) {
            return $row;
        }
        $api = self::client($params);
        $size = null;
        $objects = null;
        $source = 'scanner';
        try {
            $du = $api->dataUsageInfo();
            if (isset($du['bucketsUsageInfo'][$row->bucket])) {
                $size = (int)($du['bucketsUsageInfo'][$row->bucket]['size'] ?? 0);
                $objects = (int)($du['bucketsUsageInfo'][$row->bucket]['objectsCount'] ?? 0);
            }
        } catch (\Throwable $e) {
        }
        if ($size === null || $force) {
            // exact listing for fresh buckets / explicit refresh (bounded)
            try {
                $st = $api->bucketStatsByListing($row->bucket, 100000);
                if ($st['complete'] || $size === null) {
                    $size = $st['size'];
                    $objects = $st['objects'];
                    $source = $st['complete'] ? 'live' : 'partial';
                }
            } catch (\Throwable $e) {
                if ($size === null) {
                    throw new MinioException('Could not read bucket usage right now.');
                }
            }
        }
        self::saveRow($row->service_id, [
            'usage_bytes' => (int)$size,
            'usage_objects' => (int)$objects,
            'usage_updated' => date('Y-m-d H:i:s'),
            'usage_source' => $source,
        ]);
        Capsule::table('tblhosting')->where('id', $row->service_id)->update([
            'diskusage' => (int)round($size / 1048576),
            'disklimit' => (int)round(self::quotaBytes($params) / 1048576),
            'lastupdate' => date('Y-m-d H:i:s'),
        ]);
        return self::row($row->service_id);
    }

    /** Daily cron (ServerUsageUpdate): one datausageinfo call per server. */
    public static function usageUpdateForServer(array $params)
    {
        self::ensureSchema();
        $api = self::client($params);
        $du = $api->dataUsageInfo();
        $sizes = (array)($du['bucketsUsageInfo'] ?? []);
        $rows = Capsule::table(self::T_SERVICE)->where('server_id', (int)$params['serverid'])->get();
        foreach ($rows as $r) {
            $u = $sizes[$r->bucket] ?? null;
            $size = (int)($u['size'] ?? 0);
            $obj = (int)($u['objectsCount'] ?? 0);
            Capsule::table(self::T_SERVICE)->where('service_id', $r->service_id)->update([
                'usage_bytes' => $size, 'usage_objects' => $obj,
                'usage_updated' => date('Y-m-d H:i:s'), 'usage_source' => 'scanner',
            ]);
            Capsule::table('tblhosting')->where('id', $r->service_id)->update([
                'diskusage' => (int)round($size / 1048576),
                'disklimit' => (int)round($r->quota_bytes / 1048576),
                'lastupdate' => date('Y-m-d H:i:s'),
            ]);
        }
        return 'success';
    }

    /* ------------------------------------------------------------------ */
    /* API keys (service accounts)                                         */
    /* ------------------------------------------------------------------ */

    public static function keys($serviceId)
    {
        self::ensureSchema();
        return Capsule::table(self::T_KEYS)->where('service_id', (int)$serviceId)->orderBy('id')->get();
    }

    public static function createKey(array $params, $name, $preset = 'inherit', $expiresDays = 0)
    {
        $row = self::requireRow($params);
        if (Capsule::table(self::T_KEYS)->where('service_id', $row->service_id)->count() >= self::maxKeys($params)) {
            throw new \InvalidArgumentException('API key limit reached (' . self::maxKeys($params) . '). Delete an old key first.');
        }
        $name = trim(preg_replace('/[^A-Za-z0-9 _.\-]/', '', (string)$name));
        $name = substr($name !== '' ? $name : 'api-key', 0, 32);
        if (!in_array($preset, ['inherit', 'readwrite', 'readonly', 'writeonly'], true)) {
            throw new \InvalidArgumentException('Unknown key permission.');
        }
        $expiresDays = (int)$expiresDays;
        $expires = $expiresDays > 0 ? time() + min($expiresDays, 3650) * 86400 : null;

        $alnum = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $ak = 'ZC';
            for ($i = 0; $i < 18; $i++) {
                $ak .= $alnum[random_int(0, strlen($alnum) - 1)];
            }
        } while (Capsule::table(self::T_KEYS)->where('access_key', $ak)->exists());
        $sk = substr(strtr(base64_encode(random_bytes(40)), '+/=', 'xyz'), 0, 40);

        $policy = null;
        if ($preset !== 'inherit') {
            $policy = PolicyBuilder::withGuard(PolicyBuilder::preset($preset, $row->bucket), $row->bucket);
        }
        $api = self::client($params);
        $api->addServiceAccount($row->username, $ak, $sk, $name, 'WHMCS service #' . $row->service_id, $policy, $expires);
        Capsule::table(self::T_KEYS)->insert([
            'service_id' => $row->service_id,
            'access_key' => $ak,
            'name' => $name,
            'preset' => $preset,
            'enabled' => 1,
            'expires_at' => $expires ? date('Y-m-d H:i:s', $expires) : null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::log('CreateApiKey', ['username' => $row->username, 'accessKey' => $ak, 'preset' => $preset, 'expires' => $expires], 'success', [$sk]);
        return ['accessKey' => $ak, 'secretKey' => $sk, 'name' => $name];
    }

    /**
     * Body for update-service-account. MinIO 2023-07 drops a key's embedded
     * policy on a status-only update, so always resend it for preset keys.
     */
    public static function keyUpdateBody($row, $key, $enabled)
    {
        $body = ['newStatus' => $enabled ? 'on' : 'off'];
        if ($key->preset !== 'inherit') {
            $body['newPolicy'] = PolicyBuilder::withGuard(PolicyBuilder::preset($key->preset, $row->bucket), $row->bucket);
        }
        return $body;
    }

    private static function ownedKey($serviceId, $accessKey)
    {
        $k = Capsule::table(self::T_KEYS)->where('service_id', (int)$serviceId)->where('access_key', (string)$accessKey)->first();
        if (!$k) {
            throw new \InvalidArgumentException('API key not found.');
        }
        return $k;
    }

    public static function toggleKey(array $params, $accessKey, $enabled)
    {
        $row = self::requireRow($params);
        $k = self::ownedKey($row->service_id, $accessKey);
        self::client($params)->updateServiceAccount($k->access_key, self::keyUpdateBody($row, $k, $enabled));
        Capsule::table(self::T_KEYS)->where('id', $k->id)->update(['enabled' => $enabled ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')]);
        self::log('ToggleApiKey', ['accessKey' => $k->access_key, 'enabled' => (bool)$enabled], 'success');
        return true;
    }

    public static function deleteKey(array $params, $accessKey)
    {
        $row = self::requireRow($params);
        $k = self::ownedKey($row->service_id, $accessKey);
        try {
            self::client($params)->deleteServiceAccount($k->access_key);
        } catch (MinioException $e) {
            if ($e->httpCode != 404) {
                throw $e;
            }
        }
        Capsule::table(self::T_KEYS)->where('id', $k->id)->delete();
        self::log('DeleteApiKey', ['accessKey' => $k->access_key], 'success');
        return true;
    }
}
