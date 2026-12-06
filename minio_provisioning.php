<?php
/**
 * MinIo Provisioning - WHMCS server module (ZenexCloud).
 *
 * One service = one MinIO user + one bucket + one scoped policy.
 * The client area lets the customer manage everything (usage, password,
 * policy, API keys) without opening the MinIO console.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/MinioAdmin.php';
require_once __DIR__ . '/lib/PolicyBuilder.php';
require_once __DIR__ . '/lib/Provisioner.php';

use ZenexCloud\MinioProvisioning\MinioAdmin;
use ZenexCloud\MinioProvisioning\PolicyBuilder;
use ZenexCloud\MinioProvisioning\Provisioner;

function minio_provisioning_MetaData()
{
    return [
        'DisplayName' => 'MinIo Provisioning',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => false,
        'AdminSingleSignOnLabel' => false,
    ];
}

function minio_provisioning_ConfigOptions()
{
    return [
        'Bucket Quota (GB)' => [
            'Type' => 'text', 'Size' => '8', 'Default' => '10',
            'Description' => 'Hard quota for the bucket. A configurable option named "Quota"/"Storage"/"Disk" overrides this.',
        ],
        'Region' => [
            'Type' => 'text', 'Size' => '16', 'Default' => 'us-east-1',
            'Description' => 'S3 region shown to the client and used for signing.',
        ],
        'Max API Keys' => [
            'Type' => 'text', 'Size' => '4', 'Default' => '5',
            'Description' => 'How many access keys the client may create.',
        ],
        'Delete Data On Terminate' => [
            'Type' => 'yesno', 'Default' => 'on',
            'Description' => 'Delete all objects and the bucket when the service is terminated.',
        ],
    ];
}

/** Run a lifecycle call and turn exceptions into WHMCS error strings. */
function minio_provisioning_run($action, array $params, callable $fn)
{
    try {
        return $fn();
    } catch (\Throwable $e) {
        Provisioner::log($action, ['serviceid' => $params['serviceid'] ?? null], $e->getMessage());
        return $e->getMessage();
    }
}

function minio_provisioning_CreateAccount(array $params)
{
    return minio_provisioning_run('CreateAccount', $params, function () use ($params) {
        return Provisioner::create($params);
    });
}

function minio_provisioning_SuspendAccount(array $params)
{
    return minio_provisioning_run('SuspendAccount', $params, function () use ($params) {
        return Provisioner::suspend($params, false);
    });
}

function minio_provisioning_UnsuspendAccount(array $params)
{
    return minio_provisioning_run('UnsuspendAccount', $params, function () use ($params) {
        return Provisioner::suspend($params, true);
    });
}

function minio_provisioning_TerminateAccount(array $params)
{
    return minio_provisioning_run('TerminateAccount', $params, function () use ($params) {
        return Provisioner::terminate($params);
    });
}

function minio_provisioning_ChangePackage(array $params)
{
    return minio_provisioning_run('ChangePackage', $params, function () use ($params) {
        return Provisioner::changePackage($params);
    });
}

/** Admin "Change Password" (uses the password typed in the service page). */
function minio_provisioning_ChangePassword(array $params)
{
    return minio_provisioning_run('ChangePassword', $params, function () use ($params) {
        Provisioner::setPassword($params, (string)$params['password']);
        return 'success';
    });
}

function minio_provisioning_TestConnection(array $params)
{
    try {
        Provisioner::client($params)->serverInfo();
        return ['success' => true, 'error' => ''];
    } catch (\ZenexCloud\MinioProvisioning\MinioException $e) {
        $hints = [
            'SignatureDoesNotMatch' => 'The access key (Username) exists on this MinIO, but the Password (secret key) is wrong. Re-check or reset the secret.',
            'InvalidAccessKeyId' => 'This access key (Username) does not exist on this MinIO. Check the Username and that Hostname points to the right server.',
            'AccessDenied' => 'Login works, but this user has no admin rights. Attach the whmcs-provisioner policy (see README section 6).',
            'InvalidArgument' => 'Hostname looks like the MinIO console. Use the S3 API host instead (the console URL does not accept API calls).',
            'XMinioAdminVersionMismatch' => 'The MinIO admin API version is not supported by this server.',
        ];
        $hint = $hints[$e->apiCode] ?? '';
        return ['success' => false, 'error' => ($hint !== '' ? $hint . ' ' : '') . '[' . $e->getMessage() . ']'];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function minio_provisioning_UsageUpdate(array $params)
{
    try {
        return Provisioner::usageUpdateForServer($params);
    } catch (\Throwable $e) {
        Provisioner::log('UsageUpdate', ['serverid' => $params['serverid'] ?? null], $e->getMessage());
        return $e->getMessage();
    }
}

/* ---------------------------------------------------------------------- */
/* Admin area                                                              */
/* ---------------------------------------------------------------------- */

function minio_provisioning_AdminCustomButtonArray()
{
    return [
        'Import Existing Bucket' => 'adminImport',
        'Unlink Bucket (keep data)' => 'adminUnlink',
        'Reset Password (random)' => 'adminResetPassword',
        'Resync User/Policy/Quota' => 'adminResync',
        'Refresh Usage' => 'adminRefreshUsage',
    ];
}

function minio_provisioning_adminResetPassword(array $params)
{
    return minio_provisioning_run('AdminResetPassword', $params, function () use ($params) {
        $pw = Provisioner::generatePassword((int)$params['serviceid']);
        Provisioner::setPassword($params, $pw);
        Provisioner::activity('Admin reset bucket password - Service ID: ' . (int)$params['serviceid'], $params['userid']);
        return 'success';
    });
}

function minio_provisioning_adminImport(array $params)
{
    return minio_provisioning_run('AdminImport', $params, function () use ($params) {
        return Provisioner::import($params);
    });
}

function minio_provisioning_adminUnlink(array $params)
{
    return minio_provisioning_run('AdminUnlink', $params, function () use ($params) {
        return Provisioner::unlink($params);
    });
}

function minio_provisioning_adminResync(array $params)
{
    return minio_provisioning_run('AdminResync', $params, function () use ($params) {
        return Provisioner::resync($params);
    });
}

function minio_provisioning_adminRefreshUsage(array $params)
{
    return minio_provisioning_run('AdminRefreshUsage', $params, function () use ($params) {
        Provisioner::refreshUsage($params, true);
        return 'success';
    });
}

/** Recently unlinked buckets, shown on unlinked services so the admin knows what can be imported. */
function minio_provisioning_unlinked_html()
{
    try {
        $list = Provisioner::unlinkedList();
    } catch (\Throwable $e) {
        return '';
    }
    if (!count($list)) {
        return '';
    }
    $h = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    };
    $out = '<br><br><b>Unlinked buckets waiting to be assigned:</b><br><table class="table table-condensed" style="max-width:720px;margin-top:6px">'
        . '<tr><th>Username</th><th>Bucket</th><th>From service</th><th>Client</th><th>Unlinked</th></tr>';
    foreach ($list as $u) {
        $out .= '<tr><td><code>' . $h($u->username) . '</code></td><td><code>' . $h($u->bucket) . '</code></td>'
            . '<td><a href="clientsservices.php?id=' . (int)$u->from_service . '">#' . (int)$u->from_service . '</a></td>'
            . '<td><a href="clientssummary.php?userid=' . (int)$u->from_client . '">#' . (int)$u->from_client . '</a></td>'
            . '<td>' . $h($u->unlinked_at) . '</td></tr>';
    }
    return $out . '</table><small>Importing for the same client restores its password and API keys. For a different client, leave Password empty: a new password is set and the old API keys are revoked.</small>';
}

function minio_provisioning_AdminServicesTabFields(array $params)
{
    try {
        $row = Provisioner::row($params['serviceid']);
        if (!$row) {
            return ['MinIO' => '<em>Not linked to MinIO yet.</em><br>'
                . '&bull; New bucket: click <b>Create</b>.<br>'
                . '&bull; Existing bucket: set <b>Username</b> = existing MinIO user, <b>Password</b> = its current password '
                . '(leave empty to generate a new one), <b>Domain</b> = bucket name, click <b>Save Changes</b>, then click <b>Import Existing Bucket</b>. '
                . 'No data is moved or deleted.'
                . minio_provisioning_unlinked_html()];
        }
        $h = function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };
        $api = Provisioner::client($params);
        $gb = function ($b) {
            return number_format($b / 1073741824, 2) . ' GB';
        };
        $keys = Provisioner::keys($row->service_id);
        $keyList = [];
        foreach ($keys as $k) {
            $keyList[] = $h($k->access_key) . ' (' . $h($k->name) . ', ' . ($k->enabled ? 'on' : 'off') . ($k->expires_at ? ', exp ' . $h($k->expires_at) : '') . ')';
        }
        return [
            'MinIO Endpoint' => $h($api->endpoint()) . ' &nbsp; region ' . $h($api->region()),
            'MinIO User / Bucket' => $h($row->username) . ' / ' . $h($row->bucket),
            'Policy' => $h($row->policy_name) . ' (' . $h($row->policy_preset) . ')' . ($row->public_read ? ' + public-read' : ''),
            'Usage' => $gb($row->usage_bytes) . ' of ' . ($row->quota_bytes ? $gb($row->quota_bytes) : 'unlimited') . ', ' . number_format($row->usage_objects) . ' objects' . ($row->usage_updated ? ' (updated ' . $h($row->usage_updated) . ')' : ''),
            'API Keys' => $keyList ? implode('<br>', $keyList) : 'none',
        ];
    } catch (\Throwable $e) {
        return ['MinIO' => 'Error: ' . htmlspecialchars($e->getMessage())];
    }
}

/* ---------------------------------------------------------------------- */
/* Client area                                                             */
/* ---------------------------------------------------------------------- */

function minio_provisioning_ClientArea(array $params)
{
    if (!isset($_SESSION['mzp_csrf']) || strlen($_SESSION['mzp_csrf']) !== 64) {
        $_SESSION['mzp_csrf'] = bin2hex(random_bytes(32));
    }
    $status = (string)($params['status'] ?? '');
    $vars = [
        'mzp_ready' => false,
        'mzp_error' => '',
        'mzp_state' => 'provisioning',
        'mzp_status' => $status,
        'mzp_serviceid' => (int)$params['serviceid'],
        'mzp_pid' => (int)($params['pid'] ?? 0),
        'mzp_invoice_id' => 0,
        'mzp_invoice_total' => '',
        'mzp_csrf' => $_SESSION['mzp_csrf'],
        'mzp_ajax' => rtrim(\WHMCS\Config\Setting::getValue('SystemURL'), '/') . '/modules/servers/minio_provisioning/client.php',
        'mzp_asset_v' => '16',
        'mzp_quota_gb' => round(Provisioner::quotaBytes($params) / 1073741824, 2),
        'mzp_region_cfg' => trim((string)($params['configoption2'] ?? '')) ?: 'us-east-1',
    ];
    try {
        $row = Provisioner::row($params['serviceid']);
        if (!$row) {
            // Pick the right "not ready" screen for the service status.
            $map = ['Pending' => 'pending', 'Active' => 'provisioning', 'Suspended' => 'suspended',
                    'Terminated' => 'terminated', 'Cancelled' => 'cancelled', 'Fraud' => 'cancelled', 'Completed' => 'terminated'];
            $vars['mzp_state'] = $map[$status] ?? 'provisioning';
            if (in_array($vars['mzp_state'], ['pending', 'suspended'], true)) {
                $inv = \WHMCS\Database\Capsule::table('tblinvoiceitems as ii')
                    ->join('tblinvoices as i', 'i.id', '=', 'ii.invoiceid')
                    ->where('ii.type', 'Hosting')->where('ii.relid', (int)$params['serviceid'])
                    ->where('i.status', 'Unpaid')->where('i.userid', (int)$params['userid'])
                    ->orderBy('i.id', 'desc')->select('i.id', 'i.total')->first();
                if ($inv) {
                    $vars['mzp_invoice_id'] = (int)$inv->id;
                    $cur = getCurrency((int)$params['userid']);
                    $vars['mzp_invoice_total'] = (string)formatCurrency($inv->total, $cur['id'] ?? null);
                }
            }
        } else {
            $api = Provisioner::client($params);
            $quota = Provisioner::quotaBytes($params);
            $keys = [];
            foreach (Provisioner::keys($row->service_id) as $k) {
                $keys[] = [
                    'access_key' => $k->access_key,
                    'name' => $k->name,
                    'preset' => $k->preset,
                    'enabled' => (bool)$k->enabled,
                    'expires_at' => $k->expires_at ? date('Y-m-d', strtotime($k->expires_at)) : '',
                    'expired' => $k->expires_at && strtotime($k->expires_at) < time(),
                    'created_at' => date('Y-m-d', strtotime($k->created_at)),
                ];
            }
            $vars = array_merge($vars, [
                'mzp_ready' => true,
                'mzp_endpoint' => $api->endpoint(),
                'mzp_host' => parse_url($api->endpoint(), PHP_URL_HOST),
                'mzp_region' => $api->region(),
                'mzp_username' => $row->username,
                'mzp_bucket' => $row->bucket,
                'mzp_quota' => $quota,
                'mzp_usage' => (int)$row->usage_bytes,
                'mzp_objects' => (int)$row->usage_objects,
                'mzp_usage_updated' => $row->usage_updated ?: '',
                'mzp_preset' => $row->policy_preset,
                'mzp_policy_json' => $row->policy_preset === 'custom' && $row->policy_custom
                    ? $row->policy_custom
                    : json_encode(PolicyBuilder::preset($row->policy_preset === 'custom' ? 'readwrite' : $row->policy_preset, $row->bucket), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                'mzp_presets' => PolicyBuilder::presets(),
                'mzp_preset_label' => PolicyBuilder::presets()[$row->policy_preset]['label'] ?? ucfirst($row->policy_preset),
                'mzp_keys_total' => count($keys),
                'mzp_keys_active' => count(array_filter($keys, function ($k) {
                    return $k['enabled'] && !$k['expired'];
                })),
                'mzp_tls' => stripos($api->endpoint(), 'https://') === 0,
                'mzp_public' => (bool)$row->public_read,
                'mzp_keys' => $keys,
                'mzp_max_keys' => Provisioner::maxKeys($params),
                'mzp_csrf' => $_SESSION['mzp_csrf'],
                'mzp_ajax' => rtrim(\WHMCS\Config\Setting::getValue('SystemURL'), '/') . '/modules/servers/minio_provisioning/client.php',
                'mzp_asset_v' => '16',
            ]);
        }
    } catch (\Throwable $e) {
        $vars['mzp_ready'] = false;
        $vars['mzp_state'] = 'error';
        $vars['mzp_error'] = 'Storage details are temporarily unavailable. Please try again later.';
        Provisioner::log('ClientArea', ['serviceid' => $params['serviceid']], $e->getMessage());
    }
    return [
        'tabOverviewReplacementTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}
