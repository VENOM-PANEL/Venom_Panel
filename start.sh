#!/usr/bin/env bash
#
# Venom Panel — friendly one-command launcher.
#
# This is a thin, interactive wrapper around setup.sh that installs the whole
# stack and starts the panel. It never re-implements the installer; it only
# collects the URL mode and the system user, then runs setup.sh.
#
# Usage:
#   bash start.sh                         # interactive menu
#   bash start.sh --mode public           # public IPv4
#   bash start.sh --mode localhost        # 127.0.0.1 only
#   bash start.sh --url http://1.2.3.4    # derive the mode from a URL
#   bash start.sh --user ubuntu           # system user for PHP-FPM/queue/cron
#   bash start.sh --all-in-one            # panel + local Wings node
#   bash start.sh -- --non-interactive    # pass anything after -- to setup.sh
#
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" >/dev/null 2>&1 && pwd)"
SETUP="$SCRIPT_DIR/setup.sh"
MODE=""
DOMAIN=""
WEB_USER=""
PASSTHRU=()

say() { printf '\n\033[1;32m%s\033[0m\n' "$*"; }
ask() { local label="$1" default="${2:-}" reply; read -r -p "$label${default:+ [$default]}: " reply || true; printf '%s' "${reply:-$default}"; }

usage() {
    cat <<'EOF'
Venom Panel — friendly one-command launcher.

Usage:
  bash start.sh                         # interactive menu
  bash start.sh --mode public           # public IPv4
  bash start.sh --mode localhost        # 127.0.0.1 only
  bash start.sh --url http://1.2.3.4    # derive the mode from a URL
  bash start.sh --user ubuntu           # system user for PHP-FPM/queue/cron
  bash start.sh --all-in-one            # panel + local Wings node
  bash start.sh -- --non-interactive    # pass anything after -- to setup.sh
EOF
}

derive_mode() {
    local url="$1"
    url="${url#http://}"; url="${url#https://}"; url="${url%%/*}"; url="${url%%:*}"
    case "$url" in
        ""|localhost|127.0.0.1) printf 'localhost' ;;
        *[a-zA-Z]*) printf 'domain' ;;
        *) printf 'public' ;;
    esac
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --mode)   MODE="$2"; shift 2 ;;
        --url)    MODE="$(derive_mode "$2")"; if [[ "$MODE" == domain ]]; then DOMAIN="${2#http://}"; DOMAIN="${DOMAIN#https://}"; DOMAIN="${DOMAIN%%/*}"; DOMAIN="${DOMAIN%%:*}"; fi; shift 2 ;;
        --domain) MODE="domain"; DOMAIN="$2"; shift 2 ;;
        --user|--web-user|--system-user) WEB_USER="$2"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        --) shift; PASSTHRU+=("$@"); break ;;
        *) PASSTHRU+=("$1"); shift ;;
    esac
done

[[ -f "$SETUP" ]] || { echo "setup.sh not found next to start.sh ($SCRIPT_DIR)." >&2; exit 1; }

if [[ -z "$MODE" && ${#PASSTHRU[@]} -eq 0 && -t 0 ]]; then
    say "Venom Panel installer"
    echo "  1) Public IP (recommended for a VPS)"
    echo "  2) Private / LAN IP"
    echo "  3) localhost only (SSH tunnel / reverse proxy)"
    echo "  4) Domain name with optional Let's Encrypt"
    choice="$(ask 'Choose 1-4' '1')"
    case "$choice" in
        1) MODE=public ;;
        2) MODE=private ;;
        3) MODE=localhost ;;
        4) MODE=domain; DOMAIN="$(ask 'Domain (panel.example.com)')" ;;
        *) echo "Invalid choice." >&2; exit 1 ;;
    esac
fi

if [[ -z "$WEB_USER" && -t 0 ]]; then
    WEB_USER="$(ask 'System user for PHP-FPM/queue/cron' 'www-data')"
fi

args=()
[[ -n "$MODE" ]] && args+=(--mode "$MODE")
[[ -n "$DOMAIN" ]] && args+=(--domain "$DOMAIN")
[[ -n "$WEB_USER" ]] && args+=(--web-user "$WEB_USER")
args+=("${PASSTHRU[@]}")

say "Running: bash setup.sh ${args[*]}"
exec bash "$SETUP" "${args[@]}"
