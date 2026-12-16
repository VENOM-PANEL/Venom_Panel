#!/usr/bin/env bash
#
# Install the Venom AI engine (OpenCode v2 + local OpenAI-compatible bridge).
#
# Safe to run more than once. Called automatically by setup.sh, and can be run
# manually after upgrading the panel:
#
#   sudo bash scripts/install-opencode-ai.sh
#
# The panel still needs an AI provider/model key in Admin -> Settings -> AI
# Assistant. The key can be added before or after running this script.
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" >/dev/null 2>&1 && pwd)"
APP_DIR="$(cd -- "$SCRIPT_DIR/.." >/dev/null 2>&1 && pwd)"
WEB_USER="${WEB_USER:-www-data}"
OPENCODE_HOME="${OPENCODE_HOME:-/var/lib/venom-ai}"
OPENCODE_BIN="${OPENCODE_BIN:-/opt/opencode/bin/opencode}"
BRIDGE_SRC="$APP_DIR/scripts/venom-ai-bridge.py"
UNIT_SRC="$APP_DIR/scripts/venom-ai-bridge.service"
BRIDGE_DST="/usr/local/sbin/venom-ai-bridge"
UNIT_DST="/etc/systemd/system/venom-ai-bridge.service"

log()  { printf '[venom-ai] %s\n' "$*"; }
warn() { printf '[venom-ai] warning: %s\n' "$*" >&2; }
die()  { printf '[venom-ai] error: %s\n' "$*" >&2; exit 1; }

[[ "${EUID:-$(id -u)}" -eq 0 ]] || die "Run as root (sudo bash scripts/install-opencode-ai.sh)."
[[ -f "$BRIDGE_SRC" ]] || die "Missing $BRIDGE_SRC"
[[ -f "$UNIT_SRC" ]] || die "Missing $UNIT_SRC"

if ! command -v python3 >/dev/null 2>&1; then
    log "Installing python3 (required by the AI bridge)."
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y
    apt-get install -y --no-install-recommends python3
fi

# ---------------------------------------------------------------------------
# OpenCode binary
# ---------------------------------------------------------------------------
find_opencode() {
    for candidate in \
        "$OPENCODE_BIN" \
        /root/.opencode/bin/opencode \
        /root/.local/bin/opencode \
        /usr/local/bin/opencode \
        /usr/bin/opencode; do
        if [[ -x "$candidate" ]]; then
            printf '%s\n' "$candidate"
            return 0
        fi
    done

    return 1
}

if found="$(find_opencode)"; then
    log "Using existing OpenCode binary: $found"
else
    log "Installing OpenCode v2 from opencode.ai."
    curl -fsSL https://opencode.ai/v2/install | bash
    found="$(find_opencode)" || die "OpenCode installer finished but no binary was found."
fi

install -d -m 755 /opt/opencode/bin
if [[ "$found" != "$OPENCODE_BIN" ]]; then
    install -m 755 "$found" "$OPENCODE_BIN"
fi
ln -sfn "$OPENCODE_BIN" /usr/local/bin/opencode
log "OpenCode: $($OPENCODE_BIN --version 2>/dev/null | head -n1 || echo 'installed')"

# ---------------------------------------------------------------------------
# Dedicated home, bridge and service
# ---------------------------------------------------------------------------
install -d -o "$WEB_USER" -g "$WEB_USER" -m 750 \
    "$OPENCODE_HOME" \
    "$OPENCODE_HOME/.config/opencode" \
    "$OPENCODE_HOME/work" \
    "$OPENCODE_HOME/.local/share" \
    "$OPENCODE_HOME/.local/state" \
    "$OPENCODE_HOME/.cache"

install -m 755 "$BRIDGE_SRC" "$BRIDGE_DST"
install -m 644 "$UNIT_SRC" "$UNIT_DST"

# A minimal agent config. `php artisan venom:ai:setup` replaces this with the
# provider selected in the panel, including its API key alias.
if [[ ! -f "$OPENCODE_HOME/.config/opencode/opencode.jsonc" ]]; then
    cat > "$OPENCODE_HOME/.config/opencode/opencode.jsonc" <<'JSON'
{
  "$schema": "https://opencode.ai/config.json",
  "agents": {
    "venom-chat": {
      "description": "Text-only assistant for the Venom panel",
      "mode": "primary",
      "system": "You are a text-only API assistant. Follow the instructions in the user message exactly. Never call or use any tool.",
      "permissions": [ { "action": "*", "resource": "*", "effect": "deny" } ]
    }
  }
}
JSON
fi

if [[ ! -f "$OPENCODE_HOME/bridge.env" ]]; then
    touch "$OPENCODE_HOME/bridge.env"
fi

chown -R "$WEB_USER:$WEB_USER" "$OPENCODE_HOME"
chmod 600 "$OPENCODE_HOME/bridge.env" 2>/dev/null || true
chmod 700 "$OPENCODE_HOME"

systemctl daemon-reload
systemctl enable venom-ai-bridge >/dev/null 2>&1 || true
systemctl restart venom-ai-bridge

for _ in $(seq 1 20); do
    if curl -fsS --max-time 2 http://127.0.0.1:8791/health >/dev/null 2>&1; then
        log "AI bridge is healthy on 127.0.0.1:8791."
        exit 0
    fi
    sleep 1
done

warn "The bridge service did not answer on 127.0.0.1:8791."
warn "Check: journalctl -u venom-ai-bridge -n 50 --no-pager"
exit 1
