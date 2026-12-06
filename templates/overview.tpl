<link href="{$WEB_ROOT}/modules/servers/minio_provisioning/templates/assets/app.css?v={$mzp_asset_v|default:'1'}" rel="stylesheet">

<div class="mzp" id="mzp-root"
     data-ajax="{$mzp_ajax|escape:'html'}"
     data-csrf="{$mzp_csrf|escape:'html'}"
     data-service="{$mzp_serviceid}"
     data-status="{$mzp_status|escape:'html'}"
     data-bucket="{$mzp_bucket|escape:'html'}"
     data-username="{$mzp_username|escape:'html'}"
     data-region="{$mzp_region|escape:'html'}"
     data-endpoint="{$mzp_endpoint|escape:'html'}"
     data-max-keys="{$mzp_max_keys}"
     data-ready="{if $mzp_ready}1{else}0{/if}"
     data-state="{$mzp_state|default:'ready'|escape:'html'}">

{if !$mzp_ready}
{* ================= NOT READY STATES (pending / provisioning / suspended / terminated / cancelled / error) ================= *}
{assign var=st value=$mzp_state}
{if $st == 'pending'}
    {assign var=headline value='Awaiting activation'}
    {if $mzp_invoice_id}{assign var=sub value="Complete the payment for invoice #`$mzp_invoice_id` to activate your storage. Setup starts automatically right after payment."}{else}{assign var=sub value='Your order is being reviewed. Setup starts automatically as soon as it is approved.'}{/if}
{elseif $st == 'provisioning'}
    {assign var=headline value='Setting up your storage'}
    {assign var=sub value='We are creating your bucket, access credentials and security policy. This usually takes less than a minute.'}
{elseif $st == 'suspended'}
    {assign var=headline value='Storage suspended'}
    {assign var=sub value='Access to this storage is paused. Settle any outstanding invoice or contact our team to restore it.'}
{elseif $st == 'terminated'}
    {assign var=headline value='Storage terminated'}
    {assign var=sub value='This service has ended and its bucket has been removed. You can order a new storage plan at any time.'}
{elseif $st == 'cancelled'}
    {assign var=headline value='Order cancelled'}
    {assign var=sub value='This order was cancelled before the storage was created. No bucket was provisioned.'}
{else}
    {assign var=headline value='Temporarily unavailable'}
    {assign var=sub value='We could not load your storage details right now. Your data is safe. Please try again in a moment.'}
{/if}

<div class="mzp-wait mzp-wait-{$st|escape:'html'}">
    <div class="mzp-hero mzp-wait-hero">
        <div class="mzp-hero-glow" aria-hidden="true"></div>
        <div class="mzp-hero-main">
            <div class="mzp-wait-icon" aria-hidden="true">
                {if $st == 'provisioning'}<span class="mzp-wait-spin"></span>{/if}
                {if $st == 'pending'}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                {elseif $st == 'provisioning'}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
                {elseif $st == 'suspended'}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M10 15V9M14 15V9"/></svg>
                {elseif $st == 'terminated' || $st == 'cancelled'}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="5" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M10 12h4"/></svg>
                {else}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>
                {/if}
            </div>
            <div class="mzp-hero-text">
                <div class="mzp-hero-label">Object Storage &middot; S3 Compatible</div>
                <h2 class="mzp-hero-title">{$headline}</h2>
                <p class="mzp-wait-sub">{$sub|escape:'html'}</p>
                <div class="mzp-hero-meta">
                    <span class="mzp-pill mzp-pill-{$mzp_status|lower|escape:'html'}"><span class="mzp-dot"></span>{$mzp_status|escape:'html'}</span>
                    <span class="mzp-chip">{$product|escape:'html'}</span>
                    {if $mzp_quota_gb > 0}<span class="mzp-chip">{$mzp_quota_gb} GB</span>{/if}
                </div>
            </div>
        </div>
    </div>

    <div class="mzp-wait-grid">
        {if $st == 'pending' || $st == 'provisioning'}
        <div class="mzp-card">
            <div class="mzp-card-head"><h3>Activation progress</h3>{if $st == 'provisioning'}<span class="mzp-live"><span class="mzp-dot"></span>Live</span>{/if}</div>
            <ol class="mzp-steps">
                <li class="is-done"><span class="mzp-step-dot"></span><div><b>Order placed</b><small>{if $regdate}{$regdate}{else}Received{/if}</small></div></li>
                <li class="{if $st == 'pending'}is-current{else}is-done{/if}"><span class="mzp-step-dot"></span><div><b>{if $mzp_invoice_id}Payment{else}Order approval{/if}</b><small>{if $st == 'pending'}{if $mzp_invoice_id}Waiting for payment of {$mzp_invoice_total}{else}Waiting for approval{/if}{else}Confirmed{/if}</small></div></li>
                <li class="{if $st == 'provisioning'}is-current{/if}"><span class="mzp-step-dot"></span><div><b>Creating bucket &amp; credentials</b><small>{if $st == 'provisioning'}In progress&hellip;{else}Starts automatically{/if}</small></div></li>
                <li><span class="mzp-step-dot"></span><div><b>Ready to use</b><small>Dashboard, File Browser &amp; API keys unlock</small></div></li>
            </ol>
            {if $st == 'provisioning'}<p class="mzp-wait-check" id="mzp-wait-check">Checking status automatically&hellip;</p>{/if}
        </div>
        {/if}

        <div class="mzp-card{if $st != 'pending' && $st != 'provisioning'} mzp-span-2{/if}">
            <div class="mzp-card-head"><h3>{if $st == 'terminated' || $st == 'cancelled'}What a new plan includes{else}What you get{/if}</h3></div>
            <ul class="mzp-feats">
                <li><span class="mzp-feat-ico mzp-tone-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg></span><div><b>{if $mzp_quota_gb > 0}{$mzp_quota_gb} GB S3 bucket{else}S3 bucket{/if}</b><small>Region {$mzp_region_cfg|escape:'html'}, works with any S3 tool</small></div></li>
                <li><span class="mzp-feat-ico mzp-tone-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.7-.9l-.8-1.2A2 2 0 0 0 7.9 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/></svg></span><div><b>File Browser</b><small>Upload, preview and share files from your browser</small></div></li>
                <li><span class="mzp-feat-ico mzp-tone-violet"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg></span><div><b>API keys</b><small>Separate keys for apps and backup tools</small></div></li>
                <li><span class="mzp-feat-ico mzp-tone-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span><div><b>Private by default</b><small>TLS encryption and per-bucket access policies</small></div></li>
            </ul>
        </div>
    </div>

    <div class="mzp-card mzp-wait-actions">
        <div class="mzp-wait-help">
            <b>{if $st == 'error'}Still not working?{else}Need a hand?{/if}</b>
            <small>Our team can help with activation, billing and S3 setup.</small>
        </div>
        <div class="mzp-wait-btns">
            <a class="mzp-btn mzp-btn-ghost" href="{$WEB_ROOT}/submitticket.php">Contact Support</a>
            {if ($st == 'pending' || $st == 'suspended') && $mzp_invoice_id}
                <a class="mzp-btn mzp-btn-primary" href="{$WEB_ROOT}/viewinvoice.php?id={$mzp_invoice_id}">Pay Invoice #{$mzp_invoice_id}</a>
            {elseif $st == 'provisioning' || $st == 'error'}
                <a class="mzp-btn mzp-btn-primary" href="{$WEB_ROOT}/clientarea.php?action=productdetails&amp;id={$mzp_serviceid}">{if $st == 'error'}Try Again{else}Refresh Now{/if}</a>
            {elseif ($st == 'terminated' || $st == 'cancelled') && $mzp_pid}
                <a class="mzp-btn mzp-btn-primary" href="{$WEB_ROOT}/cart.php?a=add&amp;pid={$mzp_pid}">Order New Storage</a>
            {elseif $st == 'pending'}
                <a class="mzp-btn mzp-btn-primary" href="{$WEB_ROOT}/clientarea.php?action=invoices">View Invoices</a>
            {/if}
        </div>
    </div>
</div>
{else}

    {* ================= INFORMATION TAB (premium) ================= *}
    <div class="mzp-hero">
        <div class="mzp-hero-glow" aria-hidden="true"></div>
        <div class="mzp-hero-main">
            <div class="mzp-hero-icon" aria-hidden="true"><i class="mzp-i" data-i="database"></i></div>
            <div class="mzp-hero-text">
                <div class="mzp-hero-label">Object Storage &middot; S3 Compatible</div>
                <h2 class="mzp-hero-title">{$mzp_bucket|escape:'html'}</h2>
                <div class="mzp-hero-meta">
                    <span class="mzp-pill mzp-pill-{$mzp_status|lower|escape:'html'}"><span class="mzp-dot"></span>{$mzp_status|escape:'html'}</span>
                    <span class="mzp-chip"><i class="mzp-i" data-i="globe"></i>{$mzp_host|escape:'html'}</span>
                    <span class="mzp-chip"><i class="mzp-i" data-i="pin"></i>{$mzp_region|escape:'html'}</span>
                    {if $mzp_public}<span class="mzp-chip mzp-chip-warn"><i class="mzp-i" data-i="eye"></i>Public read</span>{/if}
                </div>
            </div>
        </div>
    </div>

    {* ---------- KPI tiles ---------- *}
    <div class="mzp-kpis">
        <div class="mzp-kpi">
            <div class="mzp-kpi-icon mzp-tone-blue"><i class="mzp-i" data-i="gauge"></i></div>
            <div class="mzp-kpi-body"><div class="mzp-kpi-label">Storage Used</div><div class="mzp-kpi-value" id="mzp-kpi-used">&ndash;</div><div class="mzp-kpi-sub" id="mzp-kpi-pct">&nbsp;</div></div>
        </div>
        <div class="mzp-kpi">
            <div class="mzp-kpi-icon mzp-tone-violet"><i class="mzp-i" data-i="drive"></i></div>
            <div class="mzp-kpi-body"><div class="mzp-kpi-label">Quota</div><div class="mzp-kpi-value" id="mzp-kpi-quota">&ndash;</div><div class="mzp-kpi-sub" id="mzp-kpi-free">&nbsp;</div></div>
        </div>
        <div class="mzp-kpi">
            <div class="mzp-kpi-icon mzp-tone-green"><i class="mzp-i" data-i="layers"></i></div>
            <div class="mzp-kpi-body"><div class="mzp-kpi-label">Objects</div><div class="mzp-kpi-value" id="mzp-kpi-objects">{$mzp_objects}</div><div class="mzp-kpi-sub">files stored</div></div>
        </div>
        <div class="mzp-kpi">
            <div class="mzp-kpi-icon mzp-tone-amber"><i class="mzp-i" data-i="shield"></i></div>
            <div class="mzp-kpi-body"><div class="mzp-kpi-label">Access</div><div class="mzp-kpi-value mzp-kpi-value-sm">{$mzp_preset_label|escape:'html'}</div><div class="mzp-kpi-sub">{$mzp_keys_active} of {$mzp_max_keys} API keys active</div></div>
        </div>
    </div>

    <div class="mzp-grid mzp-grid-info">
        <div class="mzp-col">
            {* ---------- Storage ---------- *}
            <div class="mzp-card mzp-card-storage" id="mzp-usage"
                 data-usage="{$mzp_usage}" data-quota="{$mzp_quota}" data-objects="{$mzp_objects}" data-updated="{$mzp_usage_updated|escape:'html'}">
                <div class="mzp-card-head">
                    <h3><i class="mzp-i mzp-h-icon" data-i="gauge"></i>Storage</h3>
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-mzp="refresh-usage"><i class="mzp-i" data-i="refresh"></i>Refresh</button>
                </div>
                <div class="mzp-storage">
                    <div class="mzp-ring">
                        <svg viewBox="0 0 120 120" aria-hidden="true">
                            <defs><linearGradient id="mzpRingGrad" x1="0" y1="0" x2="1" y2="1"><stop class="mzp-stop-a" offset="0%"/><stop class="mzp-stop-b" offset="100%"/></linearGradient></defs>
                            <circle class="mzp-ring-track" cx="60" cy="60" r="50"/>
                            <circle class="mzp-ring-fill" id="mzp-ring" cx="60" cy="60" r="50" stroke-dasharray="314.16" stroke-dashoffset="314.16"/>
                        </svg>
                        <div class="mzp-ring-center"><b id="mzp-pct">0%</b><small>used</small></div>
                    </div>
                    <div class="mzp-legend">
                        <div class="mzp-legend-row"><span class="mzp-ldot mzp-ldot-used"></span><span>Used</span><b id="mzp-used">&ndash;</b></div>
                        <div class="mzp-legend-row"><span class="mzp-ldot mzp-ldot-free"></span><span>Available</span><b id="mzp-free">&ndash;</b></div>
                        <div class="mzp-legend-row"><span class="mzp-ldot mzp-ldot-quota"></span><span>Quota</span><b id="mzp-quota">&ndash;</b></div>
                        <div class="mzp-legend-row"><span class="mzp-ldot mzp-ldot-obj"></span><span>Objects</span><b id="mzp-objects">{$mzp_objects}</b></div>
                    </div>
                </div>
                <div class="mzp-card-foot">
                    <span class="mzp-health" id="mzp-health"><span class="mzp-dot"></span><span id="mzp-health-text">Healthy</span></span>
                    <span class="mzp-muted" id="mzp-updated"></span>
                </div>
            </div>

            {* ---------- Security summary ---------- *}
            <div class="mzp-card mzp-card-security">
                <div class="mzp-card-head"><h3><i class="mzp-i mzp-h-icon" data-i="shield"></i>Security &amp; Access</h3></div>
                <div class="mzp-srows">
                    <button type="button" class="mzp-srow" data-mzp-goto="mzpAccessPolicy">
                        <span class="mzp-srow-icon mzp-tone-blue"><i class="mzp-i" data-i="shield"></i></span>
                        <span class="mzp-srow-text"><b>Access policy</b><small>Rules for your username and inherited keys</small></span>
                        <span class="mzp-tag">{$mzp_preset_label|escape:'html'}</span><i class="mzp-i mzp-chev" data-i="chev"></i>
                    </button>
                    <button type="button" class="mzp-srow" data-mzp-goto="mzpAccessPolicy">
                        <span class="mzp-srow-icon {if $mzp_public}mzp-tone-amber{else}mzp-tone-green{/if}"><i class="mzp-i" data-i="{if $mzp_public}eye{else}lock{/if}"></i></span>
                        <span class="mzp-srow-text"><b>Anonymous access</b><small>{if $mzp_public}Anyone with a file URL can download{else}Only signed requests can read files{/if}</small></span>
                        <span class="mzp-tag {if $mzp_public}mzp-tag-warn{else}mzp-tag-ok{/if}">{if $mzp_public}Public read{else}Private{/if}</span><i class="mzp-i mzp-chev" data-i="chev"></i>
                    </button>
                    <button type="button" class="mzp-srow" data-mzp-goto="mzpApiAccess">
                        <span class="mzp-srow-icon mzp-tone-violet"><i class="mzp-i" data-i="key"></i></span>
                        <span class="mzp-srow-text"><b>API keys</b><small>Separate credentials for apps and backups</small></span>
                        <span class="mzp-tag">{$mzp_keys_active} / {$mzp_max_keys}</span><i class="mzp-i mzp-chev" data-i="chev"></i>
                    </button>
                    <div class="mzp-srow mzp-srow-static">
                        <span class="mzp-srow-icon mzp-tone-green"><i class="mzp-i" data-i="lock"></i></span>
                        <span class="mzp-srow-text"><b>Encryption in transit</b><small>{if $mzp_tls}All traffic is protected with TLS{else}Endpoint is not using HTTPS{/if}</small></span>
                        <span class="mzp-tag {if $mzp_tls}mzp-tag-ok{else}mzp-tag-warn{/if}">{if $mzp_tls}HTTPS{else}HTTP{/if}</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="mzp-col">
            {* ---------- Credentials ---------- *}
            <div class="mzp-card mzp-card-creds">
                <div class="mzp-card-head">
                    <h3><i class="mzp-i mzp-h-icon" data-i="key"></i>Access Credentials</h3>
                    <button type="button" class="mzp-btn mzp-btn-primary mzp-btn-sm" data-mzp="open-password"><i class="mzp-i" data-i="lock"></i>Change Password</button>
                </div>
                <div class="mzp-creds">
                    <div class="mzp-cred">
                        <label>S3 Endpoint</label>
                        <div class="mzp-input-like"><span class="mzp-mono">{$mzp_endpoint|escape:'html'}</span><button type="button" class="mzp-icon-btn" data-copy="{$mzp_endpoint|escape:'html'}" title="Copy"><i class="mzp-i" data-i="copy"></i></button></div>
                    </div>
                    <div class="mzp-cred-pair">
                        <div class="mzp-cred">
                            <label>Region</label>
                            <div class="mzp-input-like"><span class="mzp-mono">{$mzp_region|escape:'html'}</span><button type="button" class="mzp-icon-btn" data-copy="{$mzp_region|escape:'html'}" title="Copy"><i class="mzp-i" data-i="copy"></i></button></div>
                        </div>
                        <div class="mzp-cred">
                            <label>Bucket</label>
                            <div class="mzp-input-like"><span class="mzp-mono">{$mzp_bucket|escape:'html'}</span><button type="button" class="mzp-icon-btn" data-copy="{$mzp_bucket|escape:'html'}" title="Copy"><i class="mzp-i" data-i="copy"></i></button></div>
                        </div>
                    </div>
                    <div class="mzp-cred">
                        <label>Username / Access Key</label>
                        <div class="mzp-input-like"><span class="mzp-mono">{$mzp_username|escape:'html'}</span><button type="button" class="mzp-icon-btn" data-copy="{$mzp_username|escape:'html'}" title="Copy"><i class="mzp-i" data-i="copy"></i></button></div>
                    </div>
                    <div class="mzp-cred">
                        <label>Password / Secret Key</label>
                        <div class="mzp-input-like mzp-input-secret">
                            <span class="mzp-mono" id="mzp-pw" data-shown="0">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</span>
                            <button type="button" class="mzp-icon-btn" data-mzp="toggle-password" title="Show / hide" id="mzp-pw-eye"><i class="mzp-i" data-i="eye"></i></button>
                            <button type="button" class="mzp-icon-btn" data-mzp="copy-password" title="Copy"><i class="mzp-i" data-i="copy"></i></button>
                        </div>
                    </div>
                </div>
                <div class="mzp-creds-actions">
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-mzp="copy-env"><i class="mzp-i" data-i="terminal"></i>Copy as .env</button>
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-mzp-goto="mzpApiAccess"><i class="mzp-i" data-i="key"></i>Create API key</button>
                </div>
                <div class="mzp-note">
                    <i class="mzp-i" data-i="info"></i>
                    <span>Use path-style addressing: <span class="mzp-mono">{$mzp_host|escape:'html'}/{$mzp_bucket|escape:'html'}</span>. Works with AWS CLI, rclone, s3cmd, Cyberduck, restic, Veeam and any S3 SDK.</span>
                </div>
            </div>
        </div>
    </div>

    {* ---------- Billing strip ---------- *}
    <div class="mzp-card mzp-billing2">
        <div class="mzp-card-head"><h3><i class="mzp-i mzp-h-icon" data-i="card"></i>Billing</h3></div>
        <div class="mzp-bill-items">
            <div class="mzp-bill"><span class="mzp-bill-icon"><i class="mzp-i" data-i="package"></i></span><div><label>Product</label><b>{$product|escape:'html'}</b><small>{$groupname|escape:'html'}</small></div></div>
            <div class="mzp-bill"><span class="mzp-bill-icon"><i class="mzp-i" data-i="dollar"></i></span><div><label>Recurring</label><b>{$recurringamount}</b><small>{$billingcycle}</small></div></div>
            <div class="mzp-bill mzp-bill-hl"><span class="mzp-bill-icon"><i class="mzp-i" data-i="clock"></i></span><div><label>Next Due</label><b>{if $nextduedate && $nextduedate != '-'}{$nextduedate}{else}No renewal needed{/if}</b><small>Registered {$regdate}</small></div></div>
            <div class="mzp-bill"><span class="mzp-bill-icon"><i class="mzp-i" data-i="card"></i></span><div><label>Payment Method</label><b>{$paymentmethod}</b><small>&nbsp;</small></div></div>
        </div>
    </div>

    {* ---------------- ACCESS POLICY (own sidebar tab: #tabMzpPolicy -> #MzpPolicy) ---------------- *}
    <div class="tab-pane mzp-tabpane" id="MzpPolicy">
      <div class="mzp mzp-pane">
        <div class="mzp-card" id="mzp-policy" data-preset="{$mzp_preset|escape:'html'}">
            <div class="mzp-card-head">
                <h3>Access Policy</h3>
                <span class="mzp-muted">Applies to your username/password and keys set to "Inherit"</span>
            </div>
            <div class="mzp-presets">
                {foreach from=$mzp_presets key=pk item=pv}
                    <label class="mzp-preset{if $pk == $mzp_preset} is-active{/if}">
                        <input type="radio" name="mzp-preset" value="{$pk|escape:'html'}"{if $pk == $mzp_preset} checked{/if}>
                        <span class="mzp-preset-title">{$pv.label|escape:'html'}</span>
                        <span class="mzp-preset-desc">{$pv.desc|escape:'html'}</span>
                    </label>
                {/foreach}
            </div>
            <div class="mzp-policy-editor{if $mzp_preset != 'custom'} is-hidden{/if}" id="mzp-policy-editor">
                <label for="mzp-policy-json">Policy JSON <span class="mzp-muted">&mdash; resources must be <code>arn:aws:s3:::{$mzp_bucket|escape:'html'}</code> or <code>arn:aws:s3:::{$mzp_bucket|escape:'html'}/*</code></span></label>
                <textarea id="mzp-policy-json" spellcheck="false" rows="14">{$mzp_policy_json|escape:'html'}</textarea>
            </div>
            <div class="mzp-row-between">
                <label class="mzp-switch">
                    <input type="checkbox" id="mzp-public"{if $mzp_public} checked{/if}>
                    <span class="mzp-switch-ui"></span>
                    <span>Public read <span class="mzp-muted">(anyone with a file URL can download it; listing stays private)</span></span>
                </label>
                <button type="button" class="mzp-btn mzp-btn-primary" data-mzp="apply-policy">Save Policy</button>
            </div>
        </div>

      </div>
    </div>

    {* ---------------- API ACCESS (sidebar tab: #tabMzpApi -> #MzpApi) ---------------- *}
    <div class="tab-pane mzp-tabpane" id="MzpApi">
      <div class="mzp mzp-pane">
        {* ---------------- API KEYS ---------------- *}
        <div class="mzp-card" id="mzp-keys">
            <div class="mzp-card-head">
                <h3>API Keys <span class="mzp-muted" id="mzp-keycount">({$mzp_keys|@count}/{$mzp_max_keys})</span></h3>
                <button type="button" class="mzp-btn mzp-btn-primary mzp-btn-sm" data-mzp="open-key"{if $mzp_keys|@count >= $mzp_max_keys} disabled{/if}>+ Create API Key</button>
            </div>
            <p class="mzp-hint">Separate access keys for apps and backup tools. Revoke one without changing your main password. The secret is shown only once.</p>
            <div class="mzp-table-wrap">
                <table class="mzp-table">
                    <thead><tr><th>Name</th><th>Access Key</th><th>Permission</th><th>Expires</th><th>Status</th><th></th></tr></thead>
                    <tbody id="mzp-keys-body">
                    {foreach from=$mzp_keys item=k}
                        <tr data-key="{$k.access_key|escape:'html'}">
                            <td>{$k.name|escape:'html'}<div class="mzp-muted mzp-small">created {$k.created_at}</div></td>
                            <td><code>{$k.access_key|escape:'html'}</code> <button type="button" class="mzp-icon-btn" data-copy="{$k.access_key|escape:'html'}" title="Copy"><svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M16 1H6a2 2 0 0 0-2 2v12h2V3h10V1zm3 4H10a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h9a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16h-9V7h9v14z"/></svg></button></td>
                            <td>{$k.preset|escape:'html'}</td>
                            <td>{if $k.expires_at}{$k.expires_at}{if $k.expired} <span class="mzp-badge mzp-badge-terminated">expired</span>{/if}{else}<span class="mzp-muted">never</span>{/if}</td>
                            <td>
                                <label class="mzp-switch mzp-switch-sm">
                                    <input type="checkbox" data-mzp="toggle-key"{if $k.enabled} checked{/if}>
                                    <span class="mzp-switch-ui"></span>
                                </label>
                            </td>
                            <td class="mzp-right"><button type="button" class="mzp-btn mzp-btn-danger mzp-btn-sm" data-mzp="delete-key">Delete</button></td>
                        </tr>
                    {foreachelse}
                        <tr class="mzp-empty"><td colspan="6">No API keys yet.</td></tr>
                    {/foreach}
                    </tbody>
                </table>
            </div>
        </div>

        {* ---------------- QUICK CONNECT ---------------- *}
        <div class="mzp-card">
            <div class="mzp-card-head">
                <h3>Quick Connect</h3>
                <div class="mzp-tabs" role="tablist">
                    <button type="button" class="mzp-tab is-active" data-tab="awscli">AWS CLI</button>
                    <button type="button" class="mzp-tab" data-tab="rclone">rclone</button>
                    <button type="button" class="mzp-tab" data-tab="s3cmd">s3cmd</button>
                </div>
            </div>
<pre class="mzp-code" data-pane="awscli">aws configure set aws_access_key_id {$mzp_username|escape:'html'}
aws configure set aws_secret_access_key &lt;YOUR_PASSWORD&gt;
aws configure set region {$mzp_region|escape:'html'}

aws --endpoint-url {$mzp_endpoint|escape:'html'} s3 ls s3://{$mzp_bucket|escape:'html'}
aws --endpoint-url {$mzp_endpoint|escape:'html'} s3 cp ./file.zip s3://{$mzp_bucket|escape:'html'}/</pre>
<pre class="mzp-code is-hidden" data-pane="rclone">[zenex]
type = s3
provider = Minio
access_key_id = {$mzp_username|escape:'html'}
secret_access_key = &lt;YOUR_PASSWORD&gt;
endpoint = {$mzp_endpoint|escape:'html'}
region = {$mzp_region|escape:'html'}

# rclone ls zenex:{$mzp_bucket|escape:'html'}</pre>
<pre class="mzp-code is-hidden" data-pane="s3cmd">host_base = {$mzp_host|escape:'html'}
host_bucket = {$mzp_host|escape:'html'}
access_key = {$mzp_username|escape:'html'}
secret_key = &lt;YOUR_PASSWORD&gt;
use_https = True

# s3cmd ls s3://{$mzp_bucket|escape:'html'}</pre>
        </div>

      </div>
    </div>

    {* ---------------- FILE BROWSER (sidebar tab: #tabMzpFiles -> #MzpFiles) ---------------- *}
    <div class="tab-pane mzp-tabpane" id="MzpFiles">
      <div class="mzp mzp-pane">
        <div class="mzp-card mzp-fb" id="mzp-fb" data-max-upload="1073741824">
            <div class="mzp-fb-top">
                <div class="mzp-fb-title">
                    <h3><i class="mzp-i mzp-h-icon" data-i="folder"></i>File Browser</h3>
                    <nav class="mzp-crumbs" id="mzp-crumbs" aria-label="Path"></nav>
                </div>
                <div class="mzp-fb-tools">
                    <div class="mzp-search"><i class="mzp-i" data-i="search"></i><input type="search" id="mzp-fb-search" placeholder="Search in this folder" autocomplete="off" maxlength="200"></div>
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-fb="refresh" title="Refresh"><i class="mzp-i" data-i="refresh"></i></button>
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm mzp-fb-act" data-fb="mkdir"><i class="mzp-i" data-i="folderplus"></i>New Folder</button>
                    <button type="button" class="mzp-btn mzp-btn-primary mzp-btn-sm mzp-fb-act" data-fb="upload"><i class="mzp-i" data-i="upload"></i>Upload</button>
                    <input type="file" id="mzp-fb-file" multiple hidden>
                </div>
            </div>

            <div class="mzp-fb-selbar" id="mzp-fb-selbar" hidden>
                <span><b id="mzp-fb-selcount">0</b> selected</span>
                <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-fb="clear-sel">Clear</button>
                <button type="button" class="mzp-btn mzp-btn-danger mzp-btn-sm mzp-fb-act" data-fb="delete-sel"><i class="mzp-i" data-i="trash"></i>Delete</button>
            </div>

            <div class="mzp-fb-drop" id="mzp-fb-drop">
                <div class="mzp-fb-table-wrap">
                    <table class="mzp-fb-table">
                        <thead>
                            <tr>
                                <th class="mzp-fb-chk"><input type="checkbox" id="mzp-fb-all" aria-label="Select all"></th>
                                <th><button type="button" class="mzp-fb-sort" data-sort="name">Name <span></span></button></th>
                                <th class="mzp-fb-size"><button type="button" class="mzp-fb-sort" data-sort="size">Size <span></span></button></th>
                                <th class="mzp-fb-date"><button type="button" class="mzp-fb-sort" data-sort="modified">Last Modified <span></span></button></th>
                                <th class="mzp-fb-acts"></th>
                            </tr>
                        </thead>
                        <tbody id="mzp-fb-body"><tr class="mzp-fb-msg"><td colspan="5">Loading&hellip;</td></tr></tbody>
                    </table>
                </div>
                <div class="mzp-fb-more" id="mzp-fb-more" hidden><button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-fb="more">Load more</button></div>
                <div class="mzp-fb-overlay"><i class="mzp-i" data-i="upload"></i><b>Drop files to upload</b><small>Max 1 GB per file</small></div>
            </div>
            <div class="mzp-fb-foot"><span id="mzp-fb-stats"></span><span class="mzp-muted">Drag &amp; drop files here &middot; max 1 GB per file &middot; links are signed and expire automatically</span></div>
        </div>
      </div>
    </div>

    <div class="mzp-uploads" id="mzp-uploads" hidden>
        <div class="mzp-uploads-head"><b id="mzp-uploads-title">Uploads</b><button type="button" class="mzp-icon-btn" data-fb="close-uploads" title="Close"><i class="mzp-i" data-i="x"></i></button></div>
        <div class="mzp-uploads-list" id="mzp-uploads-list"></div>
    </div>

    <div class="mzp-modal" id="mzp-modal-share" hidden>
        <div class="mzp-modal-box">
            <h3>Share link</h3>
            <p class="mzp-muted" id="mzp-share-name"></p>
            <label class="mzp-label">Link expires after</label>
            <div class="mzp-seg" id="mzp-share-ttl">
                <button type="button" data-ttl="3600" class="is-active">1 hour</button>
                <button type="button" data-ttl="86400">1 day</button>
                <button type="button" data-ttl="259200">3 days</button>
                <button type="button" data-ttl="604800">7 days</button>
            </div>
            <label class="mzp-switch mzp-share-dl">
                <input type="checkbox" id="mzp-share-download">
                <span class="mzp-switch-ui"></span>
                <span>Force download <span class="mzp-muted">(off = opens in the browser when possible)</span></span>
            </label>
            <div class="mzp-share-out" id="mzp-share-out" hidden>
                <label class="mzp-label">Link</label>
                <div class="mzp-input-like"><span class="mzp-mono mzp-share-url" id="mzp-share-url"></span><button type="button" class="mzp-icon-btn" data-copy-from="mzp-share-url" title="Copy"><i class="mzp-i" data-i="copy"></i></button></div>
                <p class="mzp-muted mzp-small" id="mzp-share-exp"></p>
            </div>
            <div class="mzp-modal-msg" id="mzp-share-msg"></div>
            <div class="mzp-modal-actions">
                <button type="button" class="mzp-btn mzp-btn-ghost" data-mzp="close-modal">Close</button>
                <button type="button" class="mzp-btn mzp-btn-primary" data-fb="share-create">Create Link</button>
            </div>
        </div>
    </div>

    <div class="mzp-modal" id="mzp-modal-prompt" hidden>
        <div class="mzp-modal-box">
            <h3 id="mzp-prompt-title"></h3>
            <input type="text" id="mzp-prompt-input" class="mzp-input" maxlength="255" autocomplete="off">
            <div class="mzp-modal-msg" id="mzp-prompt-msg"></div>
            <div class="mzp-modal-actions">
                <button type="button" class="mzp-btn mzp-btn-ghost" data-mzp="close-modal">Cancel</button>
                <button type="button" class="mzp-btn mzp-btn-primary" data-fb="prompt-ok" id="mzp-prompt-ok">Save</button>
            </div>
        </div>
    </div>

    <div class="mzp-modal mzp-modal-preview" id="mzp-modal-preview" hidden>
        <div class="mzp-modal-box mzp-preview-box">
            <div class="mzp-preview-head">
                <b id="mzp-preview-name"></b>
                <div>
                    <button type="button" class="mzp-btn mzp-btn-ghost mzp-btn-sm" data-fb="preview-download"><i class="mzp-i" data-i="download"></i>Download</button>
                    <button type="button" class="mzp-icon-btn" data-mzp="close-modal" title="Close"><i class="mzp-i" data-i="x"></i></button>
                </div>
            </div>
            <div class="mzp-preview-body" id="mzp-preview-body"></div>
        </div>
    </div>

    {* ---------------- MODALS ---------------- *}
    <div class="mzp-modal" id="mzp-modal-password" hidden>
        <div class="mzp-modal-box">
            <h3>Change Password</h3>
            <p class="mzp-muted">Apps using the old password will stop working until updated. API keys are not affected.</p>
            <div class="mzp-radio-row">
                <label><input type="radio" name="mzp-pwmode" value="random" checked> Generate a random password</label>
                <label><input type="radio" name="mzp-pwmode" value="custom"> Set my own password</label>
            </div>
            <div class="mzp-custom-pw is-hidden">
                <input type="password" id="mzp-newpw" class="mzp-input" placeholder="New password (min 8, Aa1)" autocomplete="new-password" maxlength="40">
                <input type="password" id="mzp-newpw2" class="mzp-input" placeholder="Repeat password" autocomplete="new-password" maxlength="40">
            </div>
            <div class="mzp-modal-msg" id="mzp-pw-msg"></div>
            <div class="mzp-modal-actions">
                <button type="button" class="mzp-btn mzp-btn-ghost" data-mzp="close-modal">Cancel</button>
                <button type="button" class="mzp-btn mzp-btn-primary" data-mzp="save-password">Change Password</button>
            </div>
        </div>
    </div>

    <div class="mzp-modal" id="mzp-modal-key" hidden>
        <div class="mzp-modal-box">
            <h3>Create API Key</h3>
            <label class="mzp-label">Name</label>
            <input type="text" id="mzp-key-name" class="mzp-input" placeholder="e.g. backup-server" maxlength="32">
            <label class="mzp-label">Permission</label>
            <select id="mzp-key-preset" class="mzp-input">
                <option value="inherit">Inherit bucket policy</option>
                <option value="readwrite">Read &amp; Write</option>
                <option value="readonly">Read Only</option>
                <option value="writeonly">Write Only</option>
            </select>
            <label class="mzp-label">Expiry</label>
            <select id="mzp-key-expires" class="mzp-input">
                <option value="0">Never</option>
                <option value="7">7 days</option>
                <option value="30">30 days</option>
                <option value="90">90 days</option>
                <option value="365">1 year</option>
            </select>
            <div class="mzp-modal-msg" id="mzp-key-msg"></div>
            <div class="mzp-modal-actions">
                <button type="button" class="mzp-btn mzp-btn-ghost" data-mzp="close-modal">Cancel</button>
                <button type="button" class="mzp-btn mzp-btn-primary" data-mzp="save-key">Create Key</button>
            </div>
        </div>
    </div>

    <div class="mzp-modal" id="mzp-modal-secret" hidden>
        <div class="mzp-modal-box">
            <h3 id="mzp-secret-title">Save your credentials</h3>
            <p class="mzp-warn-text" id="mzp-secret-note">This secret is shown only once. Copy it now and keep it safe.</p>
            <div class="mzp-field"><label>Access Key</label><div class="mzp-value"><code id="mzp-secret-ak"></code><button type="button" class="mzp-icon-btn" data-copy-from="mzp-secret-ak"><svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M16 1H6a2 2 0 0 0-2 2v12h2V3h10V1zm3 4H10a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h9a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16h-9V7h9v14z"/></svg></button></div></div>
            <div class="mzp-field"><label>Secret Key</label><div class="mzp-value"><code id="mzp-secret-sk"></code><button type="button" class="mzp-icon-btn" data-copy-from="mzp-secret-sk"><svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path fill="currentColor" d="M16 1H6a2 2 0 0 0-2 2v12h2V3h10V1zm3 4H10a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h9a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16h-9V7h9v14z"/></svg></button></div></div>
            <div class="mzp-modal-actions">
                <button type="button" class="mzp-btn mzp-btn-primary" data-mzp="close-reload">I have saved it</button>
            </div>
        </div>
    </div>

    <div class="mzp-toast" id="mzp-toast" role="status" aria-live="polite"></div>
{/if}
</div>

<script src="{$WEB_ROOT}/modules/servers/minio_provisioning/templates/assets/app.js?v={$mzp_asset_v|default:'1'}"></script>
