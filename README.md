# MinIo Provisioning – WHMCS Server Module

ZenexCloud's own WHMCS server module for MinIO (S3) object storage.
**One WHMCS service = one MinIO user + one bucket + one scoped policy.**
Clients manage everything from the WHMCS client area (usage, password, access policy,
API keys, file browser, share links), so they never need the MinIO console.

- Location: `modules/servers/minio_provisioning/` on `clients.zenexcloud.com` (server: sigma)
- WHMCS 8.13, PHP 8.2, Lagom2 theme
- Talks to MinIO only over HTTPS (S3 API + MinIO Admin API v3). No `mc` binary and no `exec` are needed.

---

## Contents

1. [How it fits together](#1-how-it-fits-together)
2. [Database tables](#2-database-tables)
3. [Lifecycle actions: Create, Suspend, Unsuspend, Terminate, Change Package, Password](#3-lifecycle-actions)
4. [Import an existing bucket (step by step)](#4-import-an-existing-bucket)
5. [Unlink a bucket and assign it to another service (step by step)](#5-unlink-a-bucket-and-assign-it-to-another-service)
6. [Add a new MinIO panel/server and import its buckets (step by step)](#6-add-a-new-minio-panel-and-import-its-buckets)
7. [Admin buttons reference](#7-admin-buttons-reference)
8. [Client area features](#8-client-area-features)
9. [Logs and troubleshooting](#9-logs-and-troubleshooting)
10. [File layout](#10-file-layout)

---

## 1. How it fits together

```
WHMCS product (Module = MinIo Provisioning, Server Group)
   └─ WHMCS server (Hostname = S3 API host, Username/Password = MinIO provisioner key)
        └─ WHMCS service  ──1:1──  MinIO user  +  bucket  +  canned policy "zc-<user>"
```

| Item | Value |
|------|-------|
| MinIO username | `<firstname>-<clientid>-<serviceid>`, e.g. `sheraz-883-938` (firstname slug: lowercase a-z0-9) |
| Bucket name | same as the username |
| Password (secret key) | 8 chars, mixed case + digit, unique across all services, stored **encrypted** in `tblhosting.password` |
| Policy | canned policy `zc-<username>`, scoped to that one bucket + a guard Deny (no DeleteBucket / PutBucketPolicy / replication / object-lock changes) |
| Quota | hard bucket quota from the product option "Bucket Quota (GB)". A configurable option whose name contains Quota/Storage/Disk/Space overrides it. |

**Product module settings (configoption1–4)**

| # | Option | Default | Meaning |
|---|--------|---------|---------|
| 1 | Bucket Quota (GB) | 10 | Hard quota set on the bucket |
| 2 | Region | us-east-1 | Shown to the client, used for request signing |
| 3 | Max API Keys | 5 | Max service accounts a client can create |
| 4 | Delete Data On Terminate | on | **on** = Terminate deletes every object and the bucket |

---

## 2. Database tables

The module creates its tables automatically on first use.

### `mod_minio_provisioning` (one row per linked service)

| Column | Meaning |
|--------|---------|
| `service_id` (PK) | `tblhosting.id` |
| `server_id` | `tblservers.id` of the MinIO server |
| `username` | MinIO user (access key) |
| `bucket` | bucket name |
| `policy_name` | `zc-<username>` |
| `policy_preset` | `readwrite` / `readonly` / `writeonly` / `custom` |
| `policy_custom` | client's custom JSON policy (only when preset = custom) |
| `public_read` | 1 = anonymous download allowed (bucket policy) |
| `pw_hash` (UNIQUE) | HMAC of the password, used only for the uniqueness check (NULL if not unique, e.g. an imported password) |
| `quota_bytes` | quota applied to the bucket |
| `usage_bytes`, `usage_objects`, `usage_updated`, `usage_source` | cached usage (`scanner` = MinIO data-usage, `live` = exact listing) |
| `created_at`, `updated_at` | timestamps |

> **A service is "linked" only when it has a row here.** Without a row, the client sees the
> "setting up / pending / ..." screen, and Suspend/Terminate do nothing on MinIO.

### `mod_minio_provisioning_keys` (API keys = MinIO service accounts)

| Column | Meaning |
|--------|---------|
| `id` | PK |
| `service_id` | owner service |
| `access_key` (UNIQUE) | service account access key (`ZC…`) |
| `name` | label set by the client |
| `preset` | `inherit` / `readwrite` / `readonly` / `writeonly` |
| `enabled` | 1/0 |
| `expires_at` | NULL = never |
| `created_at`, `updated_at` | timestamps |

The **secret key is never stored**. The client sees it once, when the key is created.

### `mod_minio_provisioning_unlinked` (register of unlinked buckets)

| Column | Meaning |
|--------|---------|
| `id` | PK |
| `username` (UNIQUE) | MinIO user that was unlinked |
| `bucket` | bucket name |
| `server_id` | MinIO server |
| `password_enc` | last known password (WHMCS-encrypted) |
| `keys_json` | API keys that belonged to the service (access key, name, preset, enabled, expiry) |
| `from_service` | service it was unlinked from |
| `from_client` | client that owned it |
| `unlinked_at` | timestamp |

### WHMCS core tables the module writes to

| Table.column | Written by |
|--------------|-----------|
| `tblhosting.username` | Create (generated username), Unlink (cleared) |
| `tblhosting.password` | Create, Change/Reset Password, Import (new or restored password), Unlink (cleared) |
| `tblhosting.domain` | bucket name: Create, Import (cleared by Unlink) |
| `tblhosting.domainstatus` | Import changes `Pending` → `Active` (everything else is WHMCS itself) |
| `tblhosting.diskusage`, `disklimit`, `lastupdate` | usage refresh + daily cron (MB) |
| `tblactivitylog` | client actions (view password, change password, policy, keys, share links, deletes, renames) and admin import/unlink |
| `tblmodulelog` | every module call (secrets are masked). Only visible when Module Logging is ON. |
| `tblconfiguration.ModuleHooks` | must contain `minio_provisioning`, otherwise the sidebar tabs don't show (see §6) |

---

## 3. Lifecycle actions

All actions are idempotent where possible. "MinIO" = what happens on the storage server,
"DB" = what is written in WHMCS.

### Create (order accepted with auto-setup, or the admin "Create" button)

1. Username = existing row's username, or generate `<firstname>-<clientid>-<serviceid>`.
2. Generate a unique 8-char password.
3. **MinIO:** create/update the user with the password (status enabled).
4. **MinIO:** create the bucket (already owned = OK).
5. **MinIO:** create canned policy `zc-<username>` (Read & Write + guard) and attach it to the user.
6. **MinIO:** set the hard bucket quota (if > 0).
7. **DB:** insert/update `mod_minio_provisioning` (server_id, username, bucket, policy_name, preset, pw_hash, quota_bytes).
8. **DB:** `tblhosting.username`, `password` (encrypted), `domain` = bucket.

> ⚠️ Never click **Create** on a service that should get an **existing** bucket. It makes a
> **new** user/bucket. Use **Import Existing Bucket** instead (§4).

### Suspend

- Not linked (no row) → returns success, nothing changes.
- **MinIO:** user status → `disabled` (password logins fail with InvalidAccessKeyId).
- **MinIO:** every API key → `off`. The key's own policy is re-sent too, because MinIO 2023-07 drops it on a status-only update.
- **DB:** nothing in module tables. WHMCS sets `tblhosting.domainstatus = Suspended`.
- Client area: browse only. Password, keys, upload, download and share are blocked.

### Unsuspend

- Same as Suspend in reverse: user `enabled`, keys back `on` (only keys the client had enabled).

### Terminate

- Not linked (no row) → returns success and **deletes nothing** (safe for unlinked services).
- **MinIO:** delete all API keys (service accounts) of the service.
- **MinIO:** if "Delete Data On Terminate" = on → delete every object version, delete marker,
  pending multipart upload, then the bucket.
- **MinIO:** remove the user, remove policy `zc-<username>`.
- **DB:** delete the rows in `mod_minio_provisioning_keys` and `mod_minio_provisioning`.
  WHMCS sets `domainstatus = Terminated`. `tblhosting.username/domain` stay as history.

### Change Package (upgrade/downgrade)

- **MinIO:** set the new hard quota on the bucket.
- **DB:** `mod_minio_provisioning.quota_bytes`.

### Change Password (admin edits the Password field + "Change Password")

- Rules: 8–40 chars, at least one lowercase, one uppercase and one digit, unique.
- **MinIO:** set the new secret (keeps the enabled/disabled status).
- **DB:** `tblhosting.password`, `mod_minio_provisioning.pw_hash`.
- API keys are not affected.

### Daily cron (WHMCS server usage stats update)

- One `datausageinfo` call per MinIO server → updates `usage_*` columns and
  `tblhosting.diskusage/disklimit/lastupdate` for every linked service on that server.

---

## 4. Import an existing bucket

Use this to attach a bucket that **already exists on MinIO** (created by the old PUQ module,
by hand, or unlinked from another service) to a WHMCS service. **No data is moved or deleted.**

### Before you start

- You need: the MinIO **username** that owns the bucket, the **bucket name**, and ideally its
  **current password**.
- The service's product must use **Module = MinIo Provisioning**, and the service's
  **Server** must be the MinIO server where the bucket lives.

### Steps

1. **Client:** open the client in WHMCS admin → **Products/Services**. Use an existing service,
   or add a new order for a MinIo Provisioning product.
   - If you create an order, accept it with **"Run Module Create" unticked** (no auto-setup),
     otherwise the module creates a new, empty bucket.
2. On the service page fill:
   - **Server** → the MinIO server that holds the bucket
   - **Username** → existing MinIO user (e.g. `karim`)
   - **Password** → the user's current password, **or leave it empty** to generate a new one
   - **Domain** → bucket name (e.g. `karim`)
3. Click **Save Changes**.
4. Under **Module Commands** click **Import Existing Bucket**.
5. Open the client area (Login as Client) and check the dashboard: bucket, usage, credentials.

### What the import checks (it stops with a clear error if any fails)

| Check | Error example |
|-------|---------------|
| Service is not already linked | "This service is already linked to MinIO." |
| Username/bucket not linked to another service | "User or bucket is already linked to service #935." |
| MinIO user exists | "MinIO user "x" does not exist on https://api…" |
| Bucket exists | "Bucket "x" does not exist on …" |
| A typed password really works (S3 login test) | "The password in WHMCS does not match MinIO user …" |

### What changes

**MinIO**

| Situation | Effect |
|-----------|--------|
| Password typed and correct | password **kept** (client apps keep working) |
| Password empty, bucket was unlinked from a service of the **same client** | old password **restored** from the register |
| Password empty, otherwise | **new** 8-char password set on MinIO (tell the client) |
| Always | policy `zc-<user>` created and attached (Read & Write + guard). The old policy (e.g. PUQ's policy named after the user) is **detached, not deleted**. |
| Always | product quota set on the bucket |
| Bucket came from the unlinked register and the new owner is a **different client** | the old API keys are **deleted** on MinIO (the previous owner loses access) |

**Database**

| Table | Change |
|-------|--------|
| `mod_minio_provisioning` | **new row**: server_id, username, bucket, policy_name `zc-<user>`, preset `readwrite`, `public_read` (detected from the bucket's existing anonymous policy), pw_hash (only if unique), quota_bytes, usage |
| `mod_minio_provisioning_keys` | same client: the old key rows are **restored** to this service. Different client: nothing. |
| `mod_minio_provisioning_unlinked` | the register entry for this username is **deleted** (consumed) |
| `tblhosting` | `domain` = bucket. `password` = new/restored password (when it changed). `domainstatus` Pending → **Active**. `diskusage/disklimit` updated. |
| `tblactivitylog` | "Admin imported existing bucket "…" (user …; password kept/restored/new password; N API key(s) restored/revoked) from service #… " |

---

## 5. Unlink a bucket and assign it to another service

Use this to **move a bucket** from one service (or client) to another, for example a plan change,
an account merge, or a sale to a different client.

### Step A – Unlink from the old service

1. Open the **old service** in WHMCS admin.
2. **Module Commands** → **Unlink Bucket (keep data)**.

**What happens**

| Where | Change |
|-------|--------|
| MinIO | **nothing**. User, bucket, objects, password, policy and API keys stay as they are and keep working. |
| `mod_minio_provisioning_unlinked` | **new row**: username, bucket, server_id, `password_enc` (encrypted current password), `keys_json` (the service's API keys), from_service, from_client, unlinked_at. An older entry for the same username is replaced. |
| `mod_minio_provisioning_keys` | rows of the old service **deleted** (they are kept in `keys_json`) |
| `mod_minio_provisioning` | row of the old service **deleted** → the service is no longer linked |
| `tblhosting` (old service) | `username`, `password`, `domain` **cleared**, `diskusage/disklimit` = 0. Status is not changed. |
| `tblactivitylog` | "Admin unlinked bucket "…" … data kept on MinIO" |

After unlinking:

- The old service's client area shows the "Setting up your storage" screen. Its sidebar tabs
  (Access Policy / API Access / File Browser) disappear.
- **Terminate / Suspend / Unsuspend on the old service do nothing on MinIO.** Terminating it is
  safe and never deletes the bucket.
- Every unlinked service shows a table **"Unlinked buckets waiting to be assigned"** in its
  admin tab (username, bucket, from service, client, date).

### Step B – Assign to the new service

1. Open the **new service** (same or different client), product = MinIo Provisioning,
   Server = the same MinIO server.
2. Fill **Username** = the unlinked username, **Domain** = bucket name.
   - **Password:** leave **empty** (recommended).
3. **Save Changes** → **Module Commands** → **Import Existing Bucket**.

**Result depends on the client**

| New service belongs to | Password | API keys |
|------------------------|----------|----------|
| **Same client** as before | old password **restored** | old keys **re-attached** and still working |
| **Different client**, Password empty | **new password** generated, old one stops working | old keys **revoked** on MinIO |
| **Different client**, Password typed | typed password **kept** | old keys **revoked** on MinIO |

Everything else is as in §4 (register entry consumed, new row in `mod_minio_provisioning`, etc.).

---

## 6. Add a new MinIO panel and import its buckets

Example: adding another MinIO server (e.g. `console.zenex.cloud` / S3 API `s3.zenex.cloud`, or a
brand-new node) so its existing buckets can be managed by this module.

### Step 1 – Check the MinIO server

1. Find the **S3 API URL**. This is not the console URL. Example: vault → console
   `vault.zenexcloud.com`, API `api.zenexcloud.com`.
   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' https://API-HOST/minio/health/live   # expect 200
   ```
2. The API must be on **HTTPS** with a valid certificate.
3. **CORS** must allow the WHMCS origin (MinIO allows `*` by default). The browser upload,
   download and preview features need it:
   ```bash
   curl -si -X OPTIONS https://API-HOST/any-bucket/x \
     -H 'Origin: https://clients.zenexcloud.com' -H 'Access-Control-Request-Method: POST' | grep -i access-control
   ```
4. If nginx sits in front of MinIO: `client_max_body_size 0;` (uploads up to 1 GB), and proxy to
   the API port (default 9000).

### Step 2 – Create a least-privilege provisioner user on that MinIO

Do **not** put the MinIO root key into WHMCS. Create a dedicated user `whmcs-provisioner`.

Save this policy as `whmcs-provisioner.json`:

```json
{"Version":"2012-10-17","Statement":[
 {"Effect":"Allow","Action":[
  "admin:ServerInfo","admin:DataUsageInfo",
  "admin:CreateUser","admin:DeleteUser","admin:ListUsers","admin:EnableUser","admin:DisableUser","admin:GetUser",
  "admin:CreatePolicy","admin:DeletePolicy","admin:GetPolicy","admin:ListUserPolicies","admin:AttachUserOrGroupPolicy",
  "admin:CreateServiceAccount","admin:UpdateServiceAccount","admin:RemoveServiceAccount","admin:ListServiceAccounts",
  "admin:SetBucketQuota","admin:GetBucketQuota"],"Resource":["arn:aws:s3:::*"]},
 {"Effect":"Allow","Action":["s3:*"],"Resource":["arn:aws:s3:::*"]}
]}
```

With `mc` (on any machine that has the root key):

```bash
mc alias set newpanel https://API-HOST ROOT_USER ROOT_PASSWORD
SECRET=$(head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 40)

# MinIO 2023-03 and newer
mc admin policy create newpanel whmcs-provisioner whmcs-provisioner.json
mc admin user add newpanel whmcs-provisioner "$SECRET"
mc admin policy attach newpanel whmcs-provisioner --user whmcs-provisioner
# (older MinIO: 'mc admin policy add ...' and 'mc admin policy set newpanel whmcs-provisioner user=whmcs-provisioner')

echo "$SECRET"   # goes into WHMCS in step 3. Do not paste it into chat/tickets.
```

No `mc` on the box? The skill script `vault_create_provisioner.sh` does the same with
`curl --aws-sigv4` + python3 on the MinIO host itself. The root key never leaves the server.

### Step 3 – Add the server in WHMCS

**Setup → Products/Services → Servers → Add New Server**

| Field | Value |
|-------|-------|
| Name | e.g. `s3.zenex.cloud (MinIo Provisioning)` |
| Hostname | S3 API host **without** `https://`, e.g. `s3.zenex.cloud` |
| IP Address | optional |
| Module | **MinIo Provisioning** |
| Username | `whmcs-provisioner` |
| Password | the provisioner secret |
| Secure | ✔ (Use SSL) |
| Port | leave empty (443) |

Click **Test Connection** → must say successful. Then **Save**.

### Step 4 – Server group and product

1. **Servers → Create New Group** → add the new server.
2. Edit (or create) the product → **Module Settings**:
   Module = **MinIo Provisioning**, Server Group = the new group, set Quota / Region /
   Max API Keys / Delete Data On Terminate → **Save**.
3. Saving the product in admin registers the module hooks. If the product was created by API or
   script, check that `tblconfiguration.ModuleHooks` contains `minio_provisioning`.
   Without it, the Access Policy / API Access / File Browser sidebar items don't appear.

### Step 5 – List the existing buckets on the new panel

```bash
mc ls newpanel                    # buckets
mc admin user list newpanel       # users (bucket owner is usually the user with the same name)
mc admin policy entities newpanel --user USERNAME   # which policy a user has (newer mc)
```

Old PUQ services usually already have the username in `tblhosting.username` and the secret in
`tblhosting.password`. Check them on the service page.

### Step 6 – Import each bucket

For every client service that should get one of these buckets:

1. Service page → **Server** = the new server (and product = a MinIo Provisioning product).
2. **Username** = MinIO user, **Password** = current password (or empty for a new one),
   **Domain** = bucket name → **Save Changes**.
3. **Module Commands** → **Import Existing Bucket**.
4. Login as Client → check usage, credentials and the File Browser.

Repeat for each bucket. Do one or two first, check them, then do the rest.

### Step 7 – After the migration

- Decide per product whether **Delete Data On Terminate** should stay on for migrated clients.
- Rotate any keys that were shared in chat or tickets.
- Old PUQ policies (named after the user) are only detached. Remove them later if you want.

---

## 7. Admin buttons reference

| Button | When to use | Touches MinIO? |
|--------|-------------|----------------|
| Create | New, empty bucket for this service | yes: new user/bucket/policy |
| Suspend / Unsuspend | Billing | yes: user + keys disabled/enabled |
| Terminate | End of service | yes: keys, (data + bucket if option on), user, policy |
| Change Package | Upgrade/downgrade | yes: quota |
| Change Password | Set the password typed in the Password field | yes |
| **Import Existing Bucket** | Link an existing MinIO user/bucket (§4) | policy/quota, maybe password and keys |
| **Unlink Bucket (keep data)** | Detach before moving to another service (§5) | **no** |
| Reset Password (random) | Generate and set a new 8-char password | yes |
| Resync User/Policy/Quota | Re-apply user password, bucket, policy and quota from WHMCS | yes |
| Refresh Usage | Exact usage now | read only |

---

## 8. Client area features

Sidebar under **Overview** (the extra items only appear once the service is linked):

- **Information**: hero, KPIs, storage ring, security summary, credentials (show/hide/copy
  password, Copy as .env), billing.
- **Access Policy**: Read & Write / Read Only / Write Only / Custom JSON (validated: own bucket
  only, `s3:*` actions only) + Public read toggle.
- **API Access**: create (permission + expiry), enable/disable and delete API keys + Quick Connect
  snippets (AWS CLI, rclone, s3cmd).
- **File Browser**: browse folders, search, sort, upload (drag & drop, max **1 GB** per file,
  limited by remaining quota), download, preview (image/video/audio/PDF/text), rename,
  new folder, bulk delete, share links (1 h / 1 d / 3 d / 7 d, open in browser or force download).
  File data goes **browser ↔ MinIO directly** through signed URLs. It never passes through WHMCS.

Not-linked states have their own screens: Pending (with Pay Invoice), Setting up (auto-refreshes
when ready), Suspended, Terminated, Cancelled, Error.

Security on every client request: logged-in owner only, POST + X-Requested-With, same-origin
check, CSRF token, Active status (except read-only actions), rate limits, Activity Log.

---

## 9. Logs and troubleshooting

| Where | What |
|-------|------|
| Utilities → Logs → **Activity Log** | client/admin actions (search "MinIO Provisioning") |
| Utilities → Logs → **Module Log** | raw module calls with secrets masked (turn module logging ON first) |
| Service page → module tab | endpoint, user/bucket, policy, usage, API keys, or the unlinked-bucket table |

| Problem | Fix |
|---------|-----|
| Test Connection: `AccessDenied` | the WHMCS server user lacks admin rights. Use the provisioner policy from §6 (a plain service-account key is not enough). |
| `XMinioMalformedIAMPolicy: unsupported action` | the MinIO version doesn't know an action (e.g. 2023-07 has no `s3:PutBucketCors`) |
| Sidebar tabs missing | the service is not linked yet, or `ModuleHooks` doesn't contain `minio_provisioning` |
| Upload fails in the browser | check CORS and nginx `client_max_body_size` on the MinIO side (§6 step 1) |
| Code change not visible | PHP OPcache on sigma refreshes every ~60 s, so wait a minute |
| Import says password mismatch | type the correct current password, or clear the field to generate a new one |

---

## 10. File layout

```
minio_provisioning/
├── minio_provisioning.php   WHMCS entry: config options, lifecycle, admin buttons, ClientArea
├── client.php               client-area AJAX endpoint (all guards live here)
├── hooks.php                sidebar items (Access Policy / API Access / File Browser)
├── whmcs.json               module metadata
├── lib/
│   ├── MinioAdmin.php       signed S3 + MinIO Admin API client, madmin payload encryption
│   ├── PolicyBuilder.php    policy presets, guard statement, custom-policy validator
│   ├── Provisioner.php      create/suspend/terminate/import/unlink/usage/keys + tables
│   └── FileBrowser.php      listing, signed upload (POST policy), signed GET, delete, rename
└── templates/
    ├── overview.tpl         client area (dashboard, tabs, not-ready screens, modals)
    └── assets/app.css, app.js
```

> Updating this module from git overwrites local hot-fixes. Keep changes in the repository.
