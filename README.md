<p align="center">
  <img src="public/assets/svgs/venom-mark.svg" width="96" alt="Venom logo">
</p>

<h1 align="center">Venom Panel</h1>

<p align="center">
  <strong>Game servers and real virtual machines. One dark, fast, self-hosted panel.</strong><br>
  Laravel 12 · React · Wings · QEMU/KVM · Redis · MariaDB
</p>

<p align="center">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white">
  <img alt="Laravel" src="https://img.shields.io/badge/Laravel-12-FF2D20?style=for-the-badge&logo=laravel&logoColor=white">
  <img alt="QEMU" src="https://img.shields.io/badge/QEMU-KVM%20%2F%20TCG-FF6600?style=for-the-badge">
  <img alt="License" src="https://img.shields.io/badge/license-MIT-22C55E?style=for-the-badge">
</p>

---

## What is Venom?

Venom is a self-hosted hosting panel built on the Pterodactyl core. It keeps the
mature game-server stack (Wings, eggs, SFTP, backups, schedules, subusers) and
adds a first-class **real VPS** product: QEMU virtual machines with an
interactive serial console, one-click public tunnels, plans and images per node,
live usage, resizing, snapshots, and remote-node provisioning.

The result is one panel for Minecraft servers, bots, web apps, databases, and
full Linux or Windows virtual machines.

```text
                         ┌──────────────────────────────┐
                         │        Venom Panel           │
                         │  Laravel + React + Redis     │
                         └──────────────┬───────────────┘
                                        │ HTTPS
              ┌─────────────────────────┼─────────────────────────┐
              │                         │                         │
     ┌────────▼────────┐       ┌────────▼────────┐       ┌────────▼────────┐
     │  Local node     │       │  Remote node    │       │  Remote node    │
     │  Wings + VPS    │       │  Wings + VPS    │       │  Wings + VPS    │
     │  helper :8787   │       │  one port :8080 │       │  one port :8080 │
     └────────┬────────┘       └────────┬────────┘       └────────┬────────┘
              │                         │                         │
        game servers              game servers              game servers
        QEMU/KVM VMs              QEMU/KVM VMs              QEMU/KVM VMs
```

## Highlights

### Real VPS hosting

- **QEMU virtual machines** with KVM acceleration when `/dev/kvm` exists, and a
  working TCG (software emulation) fallback when it does not.
- **14 images** out of the box, including Debian, Ubuntu, AlmaLinux, Rocky
  Linux, CentOS Stream, Fedora, openSUSE, Arch Linux, and Windows 11.
- **Interactive Linux console** in the browser: QEMU serial → websockify →
  xterm.js. Free-text input, resize, copy/paste, no client install.
- **Windows console** through noVNC, with the VNC password handled by the panel.
- **One-click public tunnels** for SSH, RDP, HTTP, and arbitrary guest ports
  through Pinggy or localhost.run. Live status and log, restart, stop.
- **Resize CPU and RAM** from the VPS page, bounded by the node, the plan, and
  the user quota.
- **Snapshots and backups**, restore, autostart, rename, reinstall, and a guest
  file manager over SFTP.
- **Live CPU, RAM, disk, and network** from the node, plus guest-reported
  metrics when the guest agent is reachable.
- **Per-node plans and images**: bind a plan to one node, leave it global, or
  hide images a node has not cached.

### Nodes and operations

- **One-shot node agent** (`agent.py`): installs Docker, Wings, the VPS helper,
  the metrics watcher, firewall rules, and the authenticated remote API. Run it
  once on a fresh server and the node is usable.
- **Remote node API** on the same public port as Wings (`:8080`) with
  bearer-token auth. The helper stays on loopback `:8787` behind nginx. The panel can
  list VMs, create VMs, run actions, read metrics, manage tunnels and backups,
  and relay a console on a node that is not the panel host.
- **Provisioning queue** with visible position and queue length; admins can
  cancel a queued build.
- **Live host cards** for CPU, memory, disk, and load.
- **One-click Wings install** for local nodes and a downloadable agent for
  remote nodes.
- **Public routing helper** for exposing game servers without opening a port.

### Panel experience

- Dark, compact interface with custom backgrounds for servers and VPS.
- Avatars, richer profiles, and account-level preferences.
- Admin VPS ownership assignment and a **My VPS / All VPS** scope switch.
- An optional built-in AI assistant (OpenCode bridge) for server diagnostics.
- Email, password, 2FA, SSH keys, API keys, activity logs, and subusers.

## Requirements

| Component | Minimum |
| --- | --- |
| OS | Debian 12 or Ubuntu 22.04/24.04, x86_64 |
| CPU | 2 vCPU (4+ recommended for VPS) |
| RAM | 2 GB panel only; 4 GB+ for VPS workloads |
| Disk | 20 GB panel; add space for images and VM disks |
| PHP | 8.2+ with FPM, MySQL, Redis, XML, ZIP, GD, Intl, BCMath |
| Database | MariaDB 10.6+ or MySQL 8 |
| Cache/queue | Redis 6+ |
| Web | nginx 1.18+ |
| Optional | `/dev/kvm` for hardware-accelerated VMs |

> Without KVM, VMs still run through TCG. They are real machines, but boot and
> I/O are much slower. Use KVM for production VPS.

## Install the panel

```bash
git clone https://github.com/VENOM-PANEL/Venom_Panel.git
cd venom
sudo bash setup.sh
```

The installer is interactive. It detects the public/private IP, creates the
database and admin account, installs PHP/nginx/MariaDB/Redis/Composer/Node,
builds the frontend, installs every helper, and writes credentials to
`/root/venom-credentials.txt`.

Non-interactive examples:

```bash
# Public IPv4, generated credentials
sudo bash setup.sh --mode public --non-interactive

# Domain with Let's Encrypt
sudo bash setup.sh --mode domain \
  --domain panel.example.com \
  --email you@example.com \
  --ssl yes

# Preview without changing anything
bash setup.sh --dry-run
```

Useful flags:

```text
--mode public|private|localhost|domain
--admin-email / --admin-username / --admin-password
--db-name / --db-user / --db-pass
--web-user <system-user>
--skip-frontend / --skip-packages
--with-wings / --all-in-one
--no-wings               Panel only: no node helpers, VPS helper, Wings or node firewall ports
--non-interactive / --dry-run
```

After installation:

1. Open the panel URL.
2. Sign in with the admin account in `/root/venom-credentials.txt`.
3. The local node is installed automatically: the same node runs game servers
   and real VPS machines through one public port, `8080`. Use `--no-wings` for
   a panel-only install.
4. To add another machine, run `agent.py` there with the panel URL and an
   Application API key; it installs Wings and the VPS helper together.
5. Open **Admin → VPS → Catalogue** to review plans and images.
6. Open **VPS** in the client area to deploy a machine.

### Install a remote node

On the new server:

```bash
curl -fsSL https://panel.example.com/downloads/venom/agent.py -o agent.py
sudo python3 agent.py
```

Choose **Install / register this node**. The agent handles the rest:

- base packages, Docker, and Wings
- the Venom VPS helper and its systemd units
- the host metrics watcher
- nginx on `:8080`: Wings stays on loopback `:8081` and `/api/vps` is proxied
  to the helper on loopback `:8787`
- one public node port (`:8080`) for both game servers and real VPS
- firewall rules for `80`, `443`, `8080`, and `2022`
- the shared daemon/API token

The panel stores `vps_api_port = 8080` for nodes created by the agent, so no
second port has to be opened on the remote server. Older nodes that still use
`:8787` continue to work unchanged.

The same agent also provides `status`, `logs`, `update`, `restart`, `vps`,
`vps-helper`, `servers`, `users`, `nodes`, `ssl`, and `uninstall` commands:

```bash
sudo python3 agent.py status
sudo python3 agent.py vps --vps-action list
sudo python3 agent.py vps-helper
sudo python3 agent.py menu
```

### Firewall for remote nodes

| Port | Purpose |
| --- | --- |
| `80`, `443` | Panel and public routing |
| `8080` | Wings API + real-VPS API (same port) |
| `2022` | Wings SFTP |
| `8787` | Helper loopback only on agent nodes; no firewall rule needed |
| `2200–2299` | VM SSH forwards (panel-local by default) |
| `5600–5699` | VM serial consoles (loopback only) |
| `5700–5899` | Temporary tunnel forwards (loopback only) |
| `6081`, `6082` | websockify and console relay (loopback only) |

Do not expose `8787` on agent-installed nodes: nginx on `8080` proxies only
`/api/vps` and `/health` to it. The API still requires the node's daemon token.

## VPS console

Linux machines use the serial console. The flow is:

```text
xterm.js  →  nginx /console-ws  →  websockify :6081  →  QEMU serial :5600
```

For a remote node:

```text
xterm.js → nginx /node-console-ws → panel relay :6082
         → node API /console-ws   → node websockify :6081 → QEMU serial
```

- Console tickets are short-lived and written with `0600`/`0640` permissions.
- A remote relay ticket can be reused for a few minutes so a browser reconnect
  does not fail.
- Windows machines keep the noVNC path on `/vnc-ws`.

## Tunnels

From a VPS page, open **Access → Public tunnel**:

- Provider: Pinggy or localhost.run
- Mode: TCP or HTTP
- Guest port: 22, 3389, 80, 443, or any port

Venom adds the QEMU host forward, starts the tunnel, parses the public URL, and
shows the live log. Free tunnels expire after about 60 minutes; restart from the
same panel.

## Panel operations

```bash
cd /var/www/venom

php artisan venom:vps:install-helper   # reinstall/repair the VPS helper
php artisan optimize:clear             # clear caches after .env changes
php artisan config:cache && php artisan route:cache && php artisan view:cache
systemctl status venom-vpsd venom-vnc venom-queue
journalctl -u venom-vpsd -f
```

The shipped VPS helper service binds to loopback `127.0.0.1:8787` and is
protected by the bearer token. The panel host calls it directly there; remote
agent nodes expose it through nginx on `:8080`. Its default service file is
`scripts/venom-vpsd.service`.

## Configuration

`.env` is created by the installer. The most important values:

```dotenv
APP_URL=https://panel.example.com
APP_ENV=production
APP_DEBUG=false

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=venom
DB_USERNAME=venom
DB_PASSWORD=...

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
```

Optional AI assistant:

```dotenv
AI_ENABLED=true
AI_PROVIDER=openrouter
AI_MODEL=deepseek/deepseek-chat-v3-0324:free
AI_API_KEY=...
```

## Development and tests

```bash
composer install
yarn install

npx tsc --noEmit
npx eslint './resources/scripts/**/*.{ts,tsx}' --ext .ts,.tsx
yarn build:production

php -l app/Path/File.php
php artisan migrate --force
php artisan optimize:clear
```

The production bundle is written to `public/assets` and referenced through
`public/assets/manifest.json`.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `venom-vpsd` exits with `226/NAMESPACE` | `install -d -m 0700 /etc/venom`, then restart the service |
| Console connects but shows no output | The guest may be booting. Press Enter; confirm `serial-getty@ttyS0` is enabled |
| Console ticket rejected | Tickets are short-lived. Reopen the console from the panel |
| Remote node shows no metrics | Check `:8080` from the panel, the daemon token, and `systemctl status wings nginx venom-vpsd` |
| VPS creation stays queued | Check `journalctl -u venom-vpsd` and the free disk on the node |
| Images will not download | Check outbound HTTPS and disk space; retry **Pull image** in the admin catalogue |
| `502` on WebSocket | Confirm nginx has the `/console-ws`, `/vnc-ws`, and `/node-console-ws` blocks |
| Admin login fails after reinstall | The installer keeps an existing admin password. Reset it from another admin or the database |

## Project layout

```text
app/                 Laravel application (controllers, services, models)
  Services/Vps/      local and remote VPS transport, catalogue, console, guest
  Services/Nodes/    node and metrics services
database/            migrations, seeders, factories
resources/scripts/   React/TypeScript client and admin UI
resources/views/     Blade shells and admin pages
public/console/      xterm.js serial terminal
public/novnc/        noVNC Windows console
scripts/             venom-vpsd.py, systemd units, installer helpers
agent.py             standalone node installer and manager
setup.sh             one-shot panel installer
start.sh             small installer launcher
storage/             logs, cache, sessions, compiled views
```

## Security

- Keep `/root/venom-credentials.txt` private.
- Keep `APP_DEBUG=false` in production and serve the panel over HTTPS.
- Do not expose the helper's `:8787` on agent nodes; use the single `:8080`
  entrypoint. Legacy direct installs should restrict `:8787` to the panel host.
- Keep `/etc/venom/vps-api.token` at mode `0600`.
- Back up the database and `/var/lib/venom/vps` before major upgrades.
- Free tunnels are convenience links, not a replacement for a firewall.

## License

Venom builds on the Pterodactyl panel, which is released under the MIT license.
Review the upstream license and the licenses of bundled dependencies before
redistributing this panel.
