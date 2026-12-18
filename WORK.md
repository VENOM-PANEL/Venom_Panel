# Venom — Work Log

**Last updated:** 2026-12-16  
**Panel root:** `/var/www/venom`  
**Panel URL:** `http://32.236.84.125`  
**Stack:** Laravel 12.64 · PHP 8.3 · React/TypeScript · Wings 1.13.6  
**Node agent:** `agent.py` 1.3.0  
**VPS helper:** `scripts/venom-vpsd.py` 2.0.2  
**Admin:** `admin` / `admin@venom.local`  
**Credentials:** `/root/venom-credentials.txt`

This log records every production fix, how it was verified, and the remaining
operational limits.

---

## 1. Current state

| Item | Value |
| --- | --- |
| Panel | Restored and serving at `http://32.236.84.125` (HTTP 200) |
| Local node | id 1, `Local Node`, `32.236.84.125`, Wings active |
| Remote nodes | none after the last full wipe; add with `agent.py` |
| VPS helper | `venom-vpsd` 2.0.2 active on loopback `:8787` |
| VPS console | Linux serial via xterm.js; Windows via noVNC |
| Queue worker | `venom-queue` active |
| Game server eggs | 14 original Pterodactyl eggs in 4 nests |
| VPS catalogue | 3 default plans, 14 OS images |
| Frontend | Production bundle in `public/assets` (zip-restored, includes avatar/FormData fixes) |

Live database after recovery:

- users: 1
- nodes: 1 (`Local Node`)
- VPS rows: 1 (`Vgg`, UUID `c77139d8-dc8c-4e04-8088-01b9dd7341ef`, node 1)
- eggs/nests: 14 / 4
- plans/images: 3 / 14

> The directory `/var/www/venom` was accidentally deleted after the last full
> wipe. It was restored from `/home/ubuntu/venom_latest_v2.0.zip` (2026-12-14
> 05:38), then every later fix was re-applied by hand. The old `.git` history
> and unpushed commits were lost. The database was never deleted, so all live
> rows survived. The pre-wipe backup remains at
> `/root/venom-full-wipe-backup-20261215163252`.

---

## 2. Fixes and additions

### 2.1 Dashboard and VPS list visibility

**Cause:** `/api/client/vps?scope=own` enumerated every node, including a dead
remote node, with a long connect timeout. The dashboard waited for that slow
response before rendering VPS cards.

**Changes:**

- `RealVpsService::remoteCall()` uses a 2 s connect timeout and a 60 s negative
  cache for unreachable nodes.
- Remote capabilities and instance lists use short 3 s request timeouts.
- `UserVpsService::instances()` only probes nodes that own visible rows for a
  user-scoped request.
- `VpsDeployController` passes only those node ids for `scope=own`; the deploy
  page still sees the full catalogue.
- Capabilities are cached 15 s, remote instance lists 8 s.

**Verified:** own-scope API 77 ms cold / 60 ms cached; dashboard VPS card
visible ~2.5 s after login with no browser console errors.

### 2.2 Profile avatar upload

**Cause:** the shared Axios client forced `Content-Type: application/json` on
`FormData`, so Laravel saw no avatar field.

**Changes:**

- Removed the forced JSON header from `resources/scripts/api/http.ts`.
- `AccountOverviewContainer.tsx` downscales large gallery/camera photos to
  512 px max edge and re-encodes them before upload.

**Verified:** a 12 MB gallery JPEG uploaded as ~79 KB and appeared in the
profile; the test avatar was removed afterwards.

### 2.3 Eggs and server menu cleanup

- Database cleaned to the 14 original Pterodactyl eggs in 4 nests.
- Backup retained at `/root/venom-eggs-backup.sql`.
- `venom:eggs:sync` removed from `setup.sh`.
- VPS Access removed from the game-server sidebar and routes.

**Verified:** `Egg::count() = 14`, `Nest::count() = 4`; no VPS Access entry in
the server UI.

### 2.4 Local node one-click Wings deploy

- Admin → Nodes one-click action creates/repairs the local node and installs
  Wings through the root deploy helper.
- Status cache invalidation added so the Nodes page shows the node online
  immediately after deployment.

**Verified:** local node showed `1/2` then `1/1` online without a reload.

### 2.5 Out-of-stock fallback

**Cause:** a fresh node could answer before its first capability scan, making
the deploy page report false “OUT OF STOCK”.

**Fix:** when helper metrics are missing, the catalogue falls back to the
configured node limits. `out_of_stock` is only true when the helper is actually
online and reports no capacity.

**Verified:** local node shown as `available` with real free RAM/disk; dead
remote nodes shown as `offline`, not as empty stock.

### 2.6 Game console

- Wings console WebSocket lifecycle fixed in `WebsocketHandler.tsx`.
- No “trouble connecting” banner on live servers.

**Verified:** WebSocket `101`, `auth success`, status/stats frames, no browser
error banner.

### 2.7 All-in-one default and dry-run safety

- `setup.sh` defaults to all-in-one (`WITH_WINGS=1`); `--no-wings` remains
  panel-only.
- `agent.py install --dry-run --create-node` returned before `gather_config()`,
  so it no longer contacts the panel or creates a node.

**Verified:** default dry-run queues `venom:wings:auto-setup --wait`; fake-key
`--dry-run --create-node` exits 0 and node count stays unchanged.

### 2.8 One public port (8080) for game servers and VPS

- Wings moves to `127.0.0.1:8081`.
- nginx owns the public daemon port and proxies:
  - `/api/vps/*` and `/health` → `127.0.0.1:8787` (VPS helper)
  - everything else, including WebSocket upgrades → `127.0.0.1:8081` (Wings)
- `venom-vpsd.py` accepts `VENOM_API_HOST`; shipped unit binds loopback.
- `agent.py` registers remote nodes with `vps_api_port = daemon_listen`
  (normally 8080).
- Node model and Application API accept/validate `vps_api_port` and
  `vps_api_scheme`.

**Verified:** through nginx on `:8080`, VPS capabilities/health returned 200
and a game console WebSocket returned `101` with `auth success`. The local
panel host still calls its own helper directly on loopback `:8787`.

### 2.9 Fresh-install APP_KEY fix

Composer post-autoload scripts boot Laravel before `artisan key:generate`, so a
brand-new `.env` with empty `APP_KEY` crashed. `setup.sh` now writes a random
key immediately after creating `.env`.

**Verified:** full clean `setup.sh` run completed with exit 0.

### 2.10 True panel-only `--no-wings`

`--no-wings` now skips every node-side component: Wings, Wings deploy helper,
host metrics helper, VPS helper and node firewall ports. The final message no
longer claims a node was installed.

**Verified:** `setup.sh --dry-run --no-wings` exits 0 and queues no node-side
steps.

### 2.11 Full wipe history

A true full wipe was performed at the user’s request: DB, `.env`, caches,
Wings config/volumes, VPS data, tokens and all node systemd units were removed,
then the panel was reinstalled. A complete backup was written to
`/root/venom-full-wipe-backup-20261215163252`.

After the accidental directory deletion, recovery used the older zip plus the
live DB, and all fixes above were re-applied. The live DB contains the node and
`Vgg` VM created during manual testing.

---

## 3. Verification summary

| Check | Result |
| --- | --- |
| `python3 -m py_compile agent.py scripts/venom-vpsd.py` | pass |
| `php -l` on changed PHP files | pass |
| `bash -n setup.sh` | pass |
| Panel HTTP | 200 |
| Login page | 200, CSRF token present |
| `agent.py` version / unified port | 1.3.0, `configure_unified_port` present |
| `venom-vpsd` version / host bind | 2.0.2, `VENOM_API_HOST` present |
| Node API port fields | present in model, request and agent payload |
| `setup.sh --dry-run --no-wings` | exit 0, no node-side steps |
| Avatar upload code | FormData fix + downscale present |
| Dashboard VPS scope code | node-scoped probes present |
| Eggs | 14 eggs / 4 nests |

---

## 4. Operations

```bash
cd /var/www/venom
php artisan optimize:clear
systemctl restart php8.3-fpm nginx venom-queue
```

Check node health:

```bash
systemctl status wings venom-vpsd --no-pager
curl -s -H "Authorization: Bearer $(cat /etc/venom/vps-api.token)" \
  http://127.0.0.1:8787/health
```

Check data:

```bash
cd /var/www/venom
php artisan tinker --execute='
echo "users=".Pterodactyl\Models\User::count()
  ." nodes=".Pterodactyl\Models\Node::count()
  ." vms=".Pterodactyl\Models\VpsInstance::count()
  ." eggs=".Pterodactyl\Models\Egg::count()."\n";'
```

---

## 5. Known limits

- The recovered `public/assets` bundle is from the Dec 14 zip. Frontend source
  already contains the avatar/FormData fixes; rebuild with
  `yarn build:production` if a newer bundle is wanted.
- `.git` history and unpushed commits were lost with the deleted directory.
  There is currently no local git repository in `/var/www/venom`.
- This host has no `/dev/kvm`; guests run under TCG and are slow.
- Remote node 4 (`15.134.223.131`) was removed during the full wipe and is not
  present in the current DB.
- Public guest SSH/RDP is intentionally not exposed by QEMU; use tunnels.
- Free public tunnels expire after roughly 60 minutes.
- Push still needs the user's remote URL/token.

**Git:** repository re-initialised in `/var/www/venom` on 2026-12-16. Local
commit contains the full restored tree with every fix above. No remote is
configured; wait for the user's push command/URL.

---

## 6. Important files

| File | Purpose |
| --- | --- |
| `app/Services/Vps/RealVpsService.php` | local/remote VPS transport, timeouts, negative cache |
| `app/Services/Vps/UserVpsService.php` | user scope, catalogue, capacity |
| `app/Http/Controllers/Api/Client/VpsDeployController.php` | node-scoped dashboard probes |
| `app/Models/Node.php` | `daemon_token`, `vps_api_port`, `vps_api_scheme` |
| `app/Http/Requests/Api/Application/Nodes/StoreNodeRequest.php` | accepts VPS API port fields |
| `agent.py` | one-file node installer, 8080 unified proxy |
| `scripts/venom-vpsd.py` | real QEMU VPS helper and node API |
| `scripts/venom-vpsd.service` | loopback helper service |
| `setup.sh` | panel installer, all-in-one default, true panel-only mode |
| `README.md` | installation and remote-node documentation |

---

## 7. Fresh-install + remote-node bug hunt (2026-12-16)

A full wipe was performed and the panel was reinstalled by hand from
`/home/ubuntu/venom_latest_v3.zip`. Each bug below was found during that
manual run and fixed in source so a future fresh install does not repeat it.

### 7.1 Missing Laravel runtime directories

Symptom: `Please provide a valid cache path` during Composer post-autoload
scripts. Cause: `storage/framework/{cache/data,sessions,views,testing}` were
never tracked (`.gitignore` had `storage/framework/*`). Fix: placeholders are
now tracked, and `setup.sh` creates all runtime directories before Composer.

### 7.2 nginx reload on a stopped service

Symptom: setup aborted at `Web server` with `nginx.service is not active,
cannot reload`, so the queue worker and credentials file were never created.
Fix: `setup.sh` uses `systemctl enable --now nginx` instead of `reload`.

### 7.3 Stale generated bootstrap cache

Symptom: panel returned HTTP 500 with `Class Clockwork\Support\Laravel\
ClockworkServiceProvider not found`. Cause: committed `bootstrap/cache/
packages.php` referenced a dev package absent from `--no-dev`. Fix: generated
manifests are no longer tracked; Composer regenerates them.

### 7.4 Remote node kept legacy VPS port

Symptom: remote agent node `Japan` (`54.252.207.25`) had `vps_api_port=8787`,
which is loopback-only behind the agent's nginx, so VPS deploy/status probes
timed out and the node showed offline. Fixes:

- `agent.py` now PATCHes `vps_api_port`/`vps_api_scheme` on the panel even when
  an existing `--node-id` is used.
- Admin node create/edit forms expose the VPS API port and scheme.
- The affected node was repaired in the live database (`8787` -> `8080`).

### 7.5 Guzzle dropped the `/api/vps` base path

Symptom: capabilities returned `The node returned an invalid response` and
the remote node stayed `offline` even though `curl :8080/api/vps/capabilities`
worked. Cause: `remoteCall()` used a base URI ending in `/api/vps` with a
leading-slash request path; Guzzle reset the path to `/capabilities` (Wings,
404). Fix: base URI now ends with `/api/vps/` and request paths are ltrimmed.
Verified: both nodes report `online=1`, `status=available`; remote
`/instances` returns cleanly.

### 7.6 Admin-controlled VPS deployment switch

Admin -> Virtual Machines -> Catalogue now has a global **Enable/Disable
deployments** switch stored at `settings::vps_deploy_enabled` (default on).
The flag is returned by the client VPS catalogue, shown on the deploy page,
and enforced server-side in `VpsDeployController::store()` (HTTP 403 when
disabled). Existing VMs remain manageable. Per-user `allow_vps` still applies.

### 7.7 Verification after fixes

- `curl http://32.236.84.125/downloads/venom/agent.py` -> 200, agent 1.3.0
- remote `:8080/api/vps/capabilities` with node token -> 200
- catalogue: node 1 `online=1 available`, node 2 `online=1 available`
- deploy switch off -> `deploy_enabled=false`, back on -> `true`
- frontend rebuilt (`yarn build:production`), bundle contains `deploy_enabled`

---

## 8. Node 2 VPS create error (2026-12-16, follow-up)

Symptom: creating a VPS on remote node 2 failed with
`The Venom VPS helper is not installed. Run: sudo php artisan venom:vps:install-helper`
even though the remote helper was healthy. Root cause: `RealVpsService::available()`
probed `GET /api/vps/health`, but the helper only served `/health` and
`/api/health` (the nginx proxy forwards `/api/vps/*` to the helper, which
returned 405). Fixes:

- Panel availability probe now uses the canonical `GET /api/vps/capabilities`.
- `venom-vpsd.py` now also accepts `/api/vps/health` and `/api/vps/metrics`
  for future callers.

Verified by running `sudo php artisan venom:vps:install-helper` (helper v2.0.2
reinstalled, active) and then creating a real VPS on node 2: operation reached
`done/ok`, QEMU instance `Node2Test` is `running` with SSH/serial/VNC ports,
and the panel lists it under the user's instances.

---

## 9. Console, file manager and credentials host (2026-12-16)

Reported: the VPS console would not connect, the file manager refused remote
nodes, and credentials showed the panel IP instead of the node that owns the
VM. Fixes:

### 9.1 Remote console route was missing

`agent.py` put every path except `/api/vps/*` and `/health` on the public node
port into Wings. Browser requests to `/console-ws` therefore reached Wings,
which answered 401 instead of the helper's websockify bridge. The unified-port
nginx template now proxies `/console-ws` and `/vnc-ws` to the loopback helper
on `127.0.0.1:8787`. `agent.py update` now also refreshes that nginx template,
the helper files and `sshpass`, so one command repairs an existing node.

### 9.2 Remote file manager and in-guest commands

The guest SSH port is bound to the node's own loopback, so the panel cannot
open SFTP directly. The helper gained `/api/vps/guest/exec`, `/guest/read` and
`/guest/write` endpoints backed by `sshpass + ssh` on the node. A new
`RemoteSftpAdapter` mirrors the SFTP methods used by `VpsFileService`; remote
VMs now support listing, upload, download, mkdir, rename and delete. Remote
in-guest command execution uses the same node API.

### 9.3 Node-correct host in credentials and UI

`node_host` is now derived from the owning node's `fqdn` per instance, not the
incoming panel request host. The credentials endpoint adds a `host` field, so
SSH/RDP commands and the connection endpoint show the node that actually runs
the VPS (for example `54.252.207.25` for node 2).

### 9.4 Verification

- helper `guest/exec` ran `echo hello-from-guest` in a real QEMU guest
- `RemoteSftpAdapter` stat/list/put/get/mkdir/rename/delete/df all returned OK
- frontend rebuilt; bundle contains per-instance `node_host`
- helper files and agent are served live from `/downloads/venom/*`

---

## 10. Agent CLI arguments were ignored (2026-12-16)

`agent.py update` opened the interactive menu instead of running the update.
`main()` was called without arguments, so its `if not argv and stdin.isatty()`
branch always won even when `update` was present in `sys.argv`. Fixed by
passing `sys.argv[1:]` explicitly from `__main__`. This affected every
non-interactive agent command on a TTY.

---

## 11. One-word agent updater (2026-12-16)

A remote node had the new helper (verified `/api/vps/health` and
`/api/vps/guest/exec`) but still the old nginx template, so
`/console-ws` reached Wings and returned 401. Terminals that mangle commands
with spaces or long lines could not run `agent.py update`. Added
`GET /u` serving `scripts/agent-update.sh`, which re-downloads the agent and
runs the update locally. On the node: `{curl,-fsSL,http://32.236.84.125/u,-ou}`,
`{chmod,+x,u}`, `./u`.

## 12. Remote VPS login/hostname/tunnel fix (2026-12-17)

### 12.1 Symptom (node 2, Debian 12, no KVM/TCG)

- User report: remote VPS login fails with shown user/pass, hostname shows
  `localhost`, tunnel gives connection timeout.
- Live evidence from node-2 VM `Tedr` (`689149e6-...`): serial log showed
  `Hostname set to <localhost>`, repeated `ssh.service FAILED` (no host keys),
  `localhost login:` prompt, and cloud-init finished with
  `Datasource DataSourceNone`. `guest/exec` over node loopback returned
  `Connection timed out during banner exchange` because sshd never came up.

### 12.2 Root cause

The Debian cloud image booted without usable cloud-init datasource and without
SSH host keys on this remote node. The old provisioning path depended on
cloud-init and `qemu-nbd` for offline injection. On nodes where
`qemu-nbd`/`/dev/nbd*` is unavailable (common on VPS kernels) injection was
skipped (`qemu-nbd attach failed` / no nbd device), so hostname, user,
password and ssh host keys were never written into the guest.

### 12.3 Fix (`scripts/venom-vpsd.py`)

- `free_nbd()` now tries `modprobe nbd` when `/dev/nbd0` is absent.
- Added raw loop fallback: flatten qcow2 -> raw, locate root partition via
  `sfdisk --json`, loop-mount with `losetup --offset`, inject guest config,
  convert raw back to qcow2, atomically replace disk. This works without nbd.
- `prepare_linux_disk()` returns success/fallback status and uses raw fallback
  when nbd attach/mount fails.
- Added `/api/vps/logs` endpoint (helper log tail) for diagnostics.
- Tunnel preflight: before starting Pinggy/localhost.run, helper now checks the
  forwarded guest port is actually listening; if not, it removes the temporary
  hostfwd and returns a clear error (prevents dead public URL / connection
  timeout when sshd/RDP is down inside guest).

### 12.4 Agent/diag (`agent.py`, `scripts/agent-diag.sh`)

- `install_vps_packages()` ensures `util-linux` provides `losetup/sfdisk/mount`
  and attempts `modprobe nbd`.
- `agent-diag.sh` reports qemu-nbd/qemu-img/sshpass/losetup/sfdisk/modprobe,
  `/dev/nbd*`, loop devices, and helper log tail.

### 12.5 Local verification (real QEMU, TCG, forced raw fallback)

- `VENOM_DISABLE_NBD=1` create completed using raw fallback.
- Guest booted with correct hostname `rawtest2`, `venom` user present,
  `systemctl is-active ssh` = `active`.
- Node guest exec worked: `hostname; id; /etc/hostname; ssh active`.
- Console ticket + websocket login worked with the injected password.
- Pinggy TCP tunnel opened and external SSH through tunnel succeeded:
  `hostname; id` returned `rawtest2` / `uid=1000(venom)`.

### 12.6 Node 2 rollout note

Node 2 must run the updater to get this helper:
`{curl,-fsSL,http://32.236.84.125/u,-ou} && {chmod,+x,u} && ./u`
Existing broken VMs (created before this fix) need **Reinstall** from panel
Settings so credentials/hostname/SSH keys are injected into the disk. New VMs
after update will be provisioned correctly.

## 13. Status page + allocation/avatar UX (2026-12-18)

- Added public `/status` page (no auth) showing node online/offline, memory/disk,
  game servers, and VPS instances with totals and maintenance/notice banner.
- Added admin settings page `Admin -> Settings -> Status Page` to enable/disable,
  set title, maintenance banner, and notice text.
- Fixed server-create allocation UX: when a node has no free allocations the
  page now shows a clear warning with a direct link to Node Allocations; when
  allocations exist the first free allocation is auto-selected.
- Fixed profile avatar visibility: `Avatar.User` now uses uploaded `user.avatar`
  when present, so the avatar appears in nav/shared UI (not only profile page).
- Verified: `/status` returns HTTP 200; PHP lint passes; frontend production
  build passes.
