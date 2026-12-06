<?php
/**
 * MinIo Provisioning - client area AJAX endpoint.
 *
 * Guards on every call: logged-in client, POST only, X-Requested-With,
 * same-host Origin/Referer, per-session CSRF token, service ownership,
 * Active status, per-action rate limit. Secrets never reach the logs.
 */

require dirname(__DIR__, 3) . '/init.php';
require_once __DIR__ . '/lib/MinioAdmin.php';
require_once __DIR__ . '/lib/PolicyBuilder.php';
require_once __DIR__ . '/lib/Provisioner.php';
require_once __DIR__ . '/lib/FileBrowser.php';

use WHMCS\Database\Capsule;
use ZenexCloud\MinioProvisioning\Provisioner;
use ZenexCloud\MinioProvisioning\FileBrowser;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function mzp_out($ok, $data = [], $code = 200)
{
    http_response_code($code);
    echo json_encode($ok ? ['success' => true] + $data : ['success' => false, 'error' => is_string($data) ? $data : 'Request failed.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    mzp_out(false, 'Method not allowed.', 405);
}
if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    mzp_out(false, 'Bad request.', 400);
}
$sysHost = parse_url(\WHMCS\Config\Setting::getValue('SystemURL'), PHP_URL_HOST);
$src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if (!$src || strcasecmp((string)parse_url($src, PHP_URL_HOST), (string)$sysHost) !== 0) {
    mzp_out(false, 'Cross-origin request blocked.', 403);
}

$currentUser = new \WHMCS\Authentication\CurrentUser();
$client = $currentUser->client();
if (!$currentUser->isAuthenticatedUser() || !$client) {
    mzp_out(false, 'Your session has expired. Please log in again.', 401);
}
$csrf = (string)($_POST['csrf'] ?? '');
if (empty($_SESSION['mzp_csrf']) || !hash_equals($_SESSION['mzp_csrf'], $csrf)) {
    mzp_out(false, 'Security token expired. Please reload the page.', 403);
}

$serviceId = (int)($_POST['serviceid'] ?? 0);
$hosting = Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', $client->id)->first();
if (!$hosting) {
    mzp_out(false, 'Service not found.', 404);
}

$server = new \WHMCS\Module\Server();
if (!$server->loadByServiceID($serviceId) || $server->getLoadedModule() !== 'minio_provisioning') {
    mzp_out(false, 'Service not found.', 404);
}
$params = $server->buildParams();

// WHMCS HTML-escapes every request variable in init.php; undo it for our own fields.
$in = function ($k, $default = '') {
    if (!isset($_POST[$k]) || is_array($_POST[$k])) {
        return $default;
    }
    return \WHMCS\Input\Sanitize::decode((string)$_POST[$k]);
};

$action = (string)($_POST['action'] ?? '');
$readOnly = ['usage', 'fbList', 'ready'];
if ($hosting->domainstatus !== 'Active' && !in_array($action, $readOnly, true)) {
    mzp_out(false, 'This action is only available while the service is active.', 403);
}

// per-session, per-service, per-action rate limit (seconds, fractional allowed)
$limits = [
    'ready' => 5, 'showPassword' => 2, 'usage' => 5, 'changePassword' => 10, 'applyPolicy' => 5, 'publicRead' => 5,
    'createKey' => 5, 'toggleKey' => 2, 'deleteKey' => 2,
    'fbList' => 0.25, 'fbUpload' => 0.1, 'fbDownload' => 0.3, 'fbPreview' => 0.3,
    'fbMkdir' => 1, 'fbDelete' => 1, 'fbShare' => 1, 'fbRename' => 1,
];
if (!isset($limits[$action])) {
    mzp_out(false, 'Unknown action.', 400);
}
$rlKey = 'mzp_rl_' . $serviceId . '_' . $action;
$now = microtime(true);
if (!empty($_SESSION[$rlKey]) && ($now - (float)$_SESSION[$rlKey]) < $limits[$action]) {
    mzp_out(false, 'Please wait a moment before trying again.', 429);
}
$_SESSION[$rlKey] = $now;

$uid = (int)$client->id;
$tag = ' - Service ID: ' . $serviceId;

try {
    switch ($action) {
        case 'ready':
            // polled by the "setting up" screen; reload the page once provisioned
            mzp_out(true, ['ready' => (bool)Provisioner::row($serviceId), 'status' => (string)$hosting->domainstatus]);

        case 'showPassword':
            $pw = Provisioner::storedPassword($serviceId);
            if ($pw === '') {
                mzp_out(false, 'Password is not available. Please set a new one.');
            }
            Provisioner::activity('Client viewed bucket password' . $tag, $uid);
            mzp_out(true, ['password' => $pw]);

        case 'usage':
            $row = Provisioner::refreshUsage($params, $in('force') !== '' && $in('force') !== '0');
            mzp_out(true, [
                'usage' => (int)$row->usage_bytes,
                'objects' => (int)$row->usage_objects,
                'quota' => Provisioner::quotaBytes($params),
                'updated' => $row->usage_updated,
                'source' => $row->usage_source,
            ]);

        case 'changePassword':
            $mode = $in('mode', 'random');
            if ($mode === 'custom') {
                $pw = $in('password', '');
                if (!hash_equals($pw, $in('password2', ''))) {
                    mzp_out(false, 'The two passwords do not match.');
                }
            } else {
                $pw = Provisioner::generatePassword($serviceId);
            }
            Provisioner::setPassword($params, $pw);
            Provisioner::activity('Client changed bucket password' . $tag, $uid);
            mzp_out(true, ['password' => $pw]);

        case 'applyPolicy':
            $preset = $in('preset', '');
            $policy = Provisioner::applyPolicy($params, $preset, $in('policy', ''));
            Provisioner::activity('Client updated bucket policy to "' . $preset . '"' . $tag, $uid);
            mzp_out(true, ['preset' => $preset, 'policy' => json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]);

        case 'publicRead':
            $public = $in('public') !== '' && $in('public') !== '0';
            Provisioner::setPublicRead($params, $public);
            Provisioner::activity('Client set bucket public read ' . ($public ? 'ON' : 'OFF') . $tag, $uid);
            mzp_out(true, ['public' => $public]);

        case 'createKey':
            $k = Provisioner::createKey($params, $in('name', ''), $in('preset', 'inherit'), (int)$in('expires', '0'));
            Provisioner::activity('Client created API key ' . $k['accessKey'] . $tag, $uid);
            mzp_out(true, $k);

        case 'toggleKey':
            $en = $in('enabled') !== '' && $in('enabled') !== '0';
            Provisioner::toggleKey($params, $in('accessKey', ''), $en);
            Provisioner::activity('Client ' . ($en ? 'enabled' : 'disabled') . ' API key ' . substr($in('accessKey'), 0, 32) . $tag, $uid);
            mzp_out(true, ['enabled' => $en]);

        /* ---------------- file browser ---------------- */
        case 'fbList':
            mzp_out(true, FileBrowser::listing($params, $in('prefix'), $in('search'), $in('token')));

        case 'fbUpload':
            mzp_out(true, FileBrowser::uploadForm($params, $in('prefix'), $in('name'), (int)$in('size', '0'), $in('type')));

        case 'fbDownload':
            mzp_out(true, FileBrowser::signedGet($params, $in('key'), 'attachment', FileBrowser::URL_TTL));

        case 'fbPreview':
            mzp_out(true, FileBrowser::signedGet($params, $in('key'), 'inline', FileBrowser::URL_TTL));

        case 'fbShare':
            $ttl = (int)$in('ttl', '3600');
            if (!in_array($ttl, [3600, 86400, 259200, 604800], true)) {
                mzp_out(false, 'Choose a valid link lifetime.');
            }
            $forceDl = $in('download') === '1';
            $r = FileBrowser::signedGet($params, $in('key'), $forceDl ? 'attachment' : 'inline', $ttl);
            Provisioner::activity('Client created a ' . round($ttl / 3600) . 'h ' . ($forceDl ? 'download' : 'view') . ' share link for "' . substr($in('key'), 0, 200) . '"' . $tag, $uid);
            mzp_out(true, $r);

        case 'fbMkdir':
            mzp_out(true, ['key' => FileBrowser::mkdir($params, $in('prefix'), $in('name'))]);

        case 'fbDelete':
            $keys = json_decode($in('keys', '[]'), true);
            if (!is_array($keys) || !$keys) {
                mzp_out(false, 'Nothing selected.');
            }
            $r = FileBrowser::delete($params, array_values(array_filter($keys, 'is_string')));
            Provisioner::activity('Client deleted ' . $r['deleted'] . ' object(s) (' . substr(implode(', ', array_slice($keys, 0, 5)), 0, 300) . (count($keys) > 5 ? ', ...' : '') . ')' . $tag, $uid);
            mzp_out(true, $r);

        case 'fbRename':
            $nk = FileBrowser::rename($params, $in('key'), $in('name'));
            Provisioner::activity('Client renamed "' . substr($in('key'), 0, 200) . '" to "' . substr($nk, 0, 200) . '"' . $tag, $uid);
            mzp_out(true, ['key' => $nk]);

        case 'deleteKey':
            Provisioner::deleteKey($params, $in('accessKey', ''));
            Provisioner::activity('Client deleted API key ' . substr($in('accessKey'), 0, 32) . $tag, $uid);
            mzp_out(true);
    }
} catch (\InvalidArgumentException $e) {
    mzp_out(false, $e->getMessage());
} catch (\Throwable $e) {
    Provisioner::log('Client:' . $action, ['serviceid' => $serviceId], $e->getMessage());
    mzp_out(false, 'The storage server could not complete this request. Please try again or contact support.');
}
