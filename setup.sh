#!/usr/bin/env bash
#
# Venom Panel — one-command VPS installer
# ---------------------------------------
# Installs the full stack (PHP-FPM, MariaDB, Redis, nginx, Composer, Node/Yarn),
# configures the panel, database, admin account, queue worker and cron, and
# optionally issues a Let's Encrypt certificate for a domain.
#
# Usage:
#   bash setup.sh                          # interactive
#   bash setup.sh --mode public            # auto-detect public IPv4
#   bash setup.sh --mode private           # LAN/private IPv4
#   bash setup.sh --mode localhost         # 127.0.0.1 only
#   bash setup.sh --mode domain --domain panel.example.com --email you@example.com --ssl yes
#
# Run `bash setup.sh --help` for all flags. Use `--dry-run` to preview.
#
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" >/dev/null 2>&1 && pwd)"
APP_DIR="$SCRIPT_DIR"
PHP_VER="8.3"
PHP_BIN=""
WEB_USER="www-data"
NGINX_SITE="venom"
QUEUE_SERVICE="venom-queue"
MODE=""
DOMAIN=""
LETSENCRYPT_EMAIL=""
SSL="ask"
ADMIN_EMAIL=""
ADMIN_USERNAME="admin"
ADMIN_FIRST_NAME="Venom"
ADMIN_LAST_NAME="Admin"
ADMIN_PASSWORD=""
ADMIN_PASSWORD_SET="0"
DB_NAME="venom"
DB_USER="venom"
DB_PASS=""
DB_HOST="127.0.0.1"
NON_INTERACTIVE="0"
DRY_RUN="0"
SKIP_FRONTEND="0"
SKIP_PACKAGES="0"
WITH_WINGS="1"
APP_URL=""
SERVER_NAME=""
PUBLIC_IP=""
PRIVATE_IP=""

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------
if [[ -t 1 ]]; then
    C_RESET=$'\033[0m'; C_GREEN=$'\033[1;32m'; C_YELLOW=$'\033[1;33m'
    C_RED=$'\033[1;31m'; C_CYAN=$'\033[1;36m'; C_DIM=$'\033[2m'
else
    C_RESET=""; C_GREEN=""; C_YELLOW=""; C_RED=""; C_CYAN=""; C_DIM=""
fi

log()  { printf '%s[venom]%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
step() { printf '\n%s==>%s %s\n' "$C_CYAN" "$C_RESET" "$*"; }
warn() { printf '%s[warn]%s %s\n' "$C_YELLOW" "$C_RESET" "$*" >&2; }
die()  { printf '%s[error]%s %s\n' "$C_RED" "$C_RESET" "$*" >&2; exit 1; }

run() {
    if [[ "$DRY_RUN" == "1" ]]; then
        printf '%s  + %s%s\n' "$C_DIM" "$*" "$C_RESET"
        return 0
    fi
    "$@"
}

run_shell() {
    if [[ "$DRY_RUN" == "1" ]]; then
        printf '%s  + %s%s\n' "$C_DIM" "$*" "$C_RESET"
        return 0
    fi
    bash -c "$*"
}

usage() {
    cat <<'EOF'
Venom Panel installer

Usage:
  bash setup.sh [options]

Install modes:
  --mode public        Reachable on the server's public IPv4 (default if IP detected)
  --mode private       Reachable on a private/LAN IPv4
  --mode localhost     Only reachable on 127.0.0.1 (use SSH tunnel / reverse proxy)
  --mode domain        Public domain name, optional Let's Encrypt SSL

Options:
  --domain <fqdn>          Domain for --mode domain (e.g. panel.example.com)
  --email <address>        Let's Encrypt / admin contact email
  --ssl yes|no|ask         Issue a Let's Encrypt certificate (domain mode). Default: ask
  --admin-email <address>  Panel admin email (default admin@<host>)
  --admin-username <name>  Panel admin username (default admin)
  --admin-password <pass>  Panel admin password (default: generated)
  --db-name <name>         Database name (default venom)
  --db-user <name>         Database user (default venom)
  --db-pass <pass>         Database password (default: generated)
  --dir <path>             Panel directory (default: this script's directory)
  --web-user <name>        System user that runs PHP-FPM/queue/cron (default www-data)
  --skip-frontend          Do not install Node/Yarn or rebuild the frontend
  --skip-packages          Do not apt-install system packages (advanced)
  --with-wings             Install Docker + Wings on this machine (default)
  --no-wings               Panel only; no local Wings/VPS node on this machine
  --all-in-one             Explicit alias for the default all-in-one install
  --non-interactive        Never prompt; use defaults/flags
  --dry-run                Print what would happen without changing anything
  -h, --help               Show this help

Examples:
  bash setup.sh
  bash setup.sh --mode domain --domain panel.example.com --email me@example.com --ssl yes
  bash setup.sh --mode public --non-interactive --admin-password 'ChangeMe123!'
EOF
}

# ---------------------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------------------
need_value() {
    [[ $# -ge 2 && -n "${2:-}" ]] || die "Option $1 requires a value."
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --mode)            need_value "$@"; MODE="$2"; shift 2 ;;
        --domain)          need_value "$@"; DOMAIN="${2,,}"; shift 2 ;;
        --email)           need_value "$@"; LETSENCRYPT_EMAIL="$2"; shift 2 ;;
        --ssl)             need_value "$@"; SSL="${2,,}"; shift 2 ;;
        --admin-email)     need_value "$@"; ADMIN_EMAIL="$2"; shift 2 ;;
        --admin-username)  need_value "$@"; ADMIN_USERNAME="$2"; shift 2 ;;
        --admin-password)  need_value "$@"; ADMIN_PASSWORD="$2"; ADMIN_PASSWORD_SET="1"; shift 2 ;;
        --db-name)         need_value "$@"; DB_NAME="$2"; shift 2 ;;
        --db-user)         need_value "$@"; DB_USER="$2"; shift 2 ;;
        --db-pass)         need_value "$@"; DB_PASS="$2"; shift 2 ;;
        --dir)             need_value "$@"; APP_DIR="$2"; shift 2 ;;
        --web-user)        need_value "$@"; WEB_USER="$2"; shift 2 ;;
        --skip-frontend)   SKIP_FRONTEND="1"; shift ;;
        --skip-packages)   SKIP_PACKAGES="1"; shift ;;
        --with-wings)      WITH_WINGS="1"; shift ;;
        --no-wings)        WITH_WINGS="0"; shift ;;
        --all-in-one)      WITH_WINGS="1"; shift ;;
        --non-interactive) NON_INTERACTIVE="1"; shift ;;
        --dry-run)         DRY_RUN="1"; shift ;;
        -h|--help)         usage; exit 0 ;;
        *)                 die "Unknown option: $1 (see --help)" ;;
    esac
done

case "$SSL" in yes|no|ask) ;; *) die "--ssl must be yes, no or ask." ;; esac

if ! id -u "$WEB_USER" >/dev/null 2>&1; then
    die "The web user '$WEB_USER' does not exist on this system."
fi
WEB_GROUP="$(id -gn "$WEB_USER" 2>/dev/null || echo "$WEB_USER")"

# ---------------------------------------------------------------------------
# Small utilities
# ---------------------------------------------------------------------------
random_secret() {
    # openssl rand -hex is pipe-free, so `set -o pipefail` can never see a
    # SIGPIPE from `head` and abort a fresh install.
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -hex 16
    else
        od -An -N16 -tx1 /dev/urandom | tr -d ' \n'
    fi
}

prompt() {
    # prompt <variable> <question> <default>
    local __var="$1" __question="$2" __default="${3:-}" __answer=""
    if [[ "$NON_INTERACTIVE" == "1" || ! -t 0 ]]; then
        printf -v "$__var" '%s' "$__default"
        return
    fi

    if [[ -n "$__default" ]]; then
        read -r -p "$__question [$__default]: " __answer || true
        __answer="${__answer:-$__default}"
    else
        while [[ -z "$__answer" ]]; do
            read -r -p "$__question: " __answer || true
        done
    fi

    printf -v "$__var" '%s' "$__answer"
}

prompt_secret() {
    local __var="$1" __question="$2" __answer=""
    if [[ "$NON_INTERACTIVE" == "1" || ! -t 0 ]]; then
        return 1
    fi

    read -r -s -p "$__question: " __answer || true
    printf '\n'
    [[ -n "$__answer" ]] || return 1
    printf -v "$__var" '%s' "$__answer"
}

validate_domain() {
    [[ "$1" =~ ^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$ ]]
}

validate_email() {
    [[ "$1" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]
}

# Update (or append) KEY=value in a dotenv file without loading it.
set_env() {
    local key="$1" value="$2" file="${3:-$APP_DIR/.env}" escaped display

    if [[ "$DRY_RUN" == "1" ]]; then
        case "$key" in
            *PASSWORD*|*API_KEY*|APP_KEY) display='********' ;;
            *) display="$value" ;;
        esac
        log "  + set ${key}=${display}"
        return 0
    fi

    # Quote values that contain whitespace or characters dotenv treats specially.
    if [[ "$value" =~ [[:space:]\"#] ]]; then
        value="\"$(printf '%s' "$value" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')\""
    fi

    escaped="$(printf '%s' "$value" | sed -e 's/[\\&|]/\\&/g')"

    if grep -qE "^[[:space:]]*${key}=" "$file" 2>/dev/null; then
        sed -i "s|^[[:space:]]*${key}=.*|${key}=${escaped}|" "$file"
    else
        printf '\n%s=%s\n' "$key" "$value" >> "$file"
    fi
}

# ---------------------------------------------------------------------------
# Pre-flight
# ---------------------------------------------------------------------------
step "Pre-flight checks"

if [[ "$DRY_RUN" != "1" && "${EUID:-$(id -u)}" -ne 0 ]]; then
    die "This installer must run as root. Try: sudo bash setup.sh"
fi

[[ -d "$APP_DIR" ]] || die "Panel directory does not exist: $APP_DIR"
[[ -f "$APP_DIR/artisan" ]] || die "No artisan file found in $APP_DIR. Run this script from the panel root."
[[ -f "$APP_DIR/composer.json" ]] || die "No composer.json found in $APP_DIR."

if [[ -f /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    OS_ID="${ID:-unknown}"
    OS_LIKE="${ID_LIKE:-}"
    OS_VERSION="${VERSION_ID:-unknown}"
    log "Operating system: ${PRETTY_NAME:-$OS_ID $OS_VERSION}"
else
    die "Cannot detect the operating system (/etc/os-release missing)."
fi

if [[ "$OS_ID" != "debian" && "$OS_ID" != "ubuntu" && "$OS_LIKE" != *"debian"* && "$OS_LIKE" != *"ubuntu"* ]]; then
    die "Unsupported OS. Venom's installer supports Debian and Ubuntu."
fi

command -v curl >/dev/null 2>&1 || [[ "$DRY_RUN" == "1" ]] || die "curl is required. Install it with: apt-get install -y curl"

if [[ "$DRY_RUN" != "1" && ! -f "$APP_DIR/.env.example" ]]; then
    warn ".env.example is missing; a minimal .env will be generated."
fi

# ---------------------------------------------------------------------------
# Install mode
# ---------------------------------------------------------------------------
step "Install mode"

detect_ips() {
    PUBLIC_IP="$(curl -4 -fsS --max-time 5 https://api.ipify.org 2>/dev/null || true)"
    if [[ -z "$PUBLIC_IP" ]]; then
        PUBLIC_IP="$(curl -4 -fsS --max-time 5 https://ifconfig.me 2>/dev/null || true)"
    fi

    PRIVATE_IP="$(hostname -I 2>/dev/null | tr ' ' '\n' | grep -E '^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)' | head -n1 || true)"
    if [[ -z "$PRIVATE_IP" ]]; then
        PRIVATE_IP="$(hostname -I 2>/dev/null | tr ' ' '\n' | grep -vE '^127\.' | head -n1 || true)"
    fi
}

detect_ips

if [[ -z "$MODE" ]]; then
    if [[ "$NON_INTERACTIVE" == "1" ]]; then
        if [[ -n "$DOMAIN" ]]; then MODE="domain"; elif [[ -n "$PUBLIC_IP" ]]; then MODE="public"; else MODE="localhost"; fi
    else
        cat <<EOF

How should the panel be reachable?

  1) Public IPv4   ${PUBLIC_IP:-<not detected>}
  2) Private IPv4  ${PRIVATE_IP:-<not detected>}
  3) Localhost     127.0.0.1 (SSH tunnel / reverse proxy)
  4) Domain        panel.example.com (optional Let's Encrypt SSL)

EOF
        choice=""
        while [[ ! "$choice" =~ ^[1-4]$ ]]; do
            read -r -p "Choose 1-4 [1]: " choice || true
            choice="${choice:-1}"
        done

        case "$choice" in
            1) MODE="public" ;;
            2) MODE="private" ;;
            3) MODE="localhost" ;;
            4) MODE="domain" ;;
        esac
    fi
fi

MODE="${MODE,,}"
case "$MODE" in
    public|private|localhost|domain) ;;
    *) die "--mode must be one of: public, private, localhost, domain" ;;
esac
log "Mode: $MODE"

case "$MODE" in
    localhost)
        SERVER_NAME="_"
        APP_URL="http://127.0.0.1"
        ;;
    public)
        if [[ -z "$PUBLIC_IP" ]]; then
            PUBLIC_IP="$(hostname -I 2>/dev/null | tr ' ' '\n' | grep -vE '^127\.' | head -n1 || true)"
        fi
        if [[ -z "$PUBLIC_IP" && "$DRY_RUN" == "1" ]]; then
            PUBLIC_IP="203.0.113.10"
            warn "Public IP could not be detected; using a placeholder for the dry run."
        fi
        if [[ -z "$PUBLIC_IP" ]]; then
            prompt PUBLIC_IP "Public IPv4 address" ""
            [[ -n "$PUBLIC_IP" ]] || die "Could not detect the public IPv4. Pass a mode/IP or use --mode domain."
        fi
        SERVER_NAME="$PUBLIC_IP"
        APP_URL="http://$PUBLIC_IP"
        ;;
    private)
        if [[ -z "$PRIVATE_IP" ]]; then
            prompt PRIVATE_IP "Private/LAN IPv4 address" ""
            [[ -n "$PRIVATE_IP" ]] || die "Could not detect a private IPv4 address."
        fi
        SERVER_NAME="$PRIVATE_IP"
        APP_URL="http://$PRIVATE_IP"
        ;;
    domain)
        if [[ -z "$DOMAIN" ]]; then
            prompt DOMAIN "Domain name (e.g. panel.example.com)" ""
        fi
        validate_domain "$DOMAIN" || die "Invalid domain: '$DOMAIN'"

        if [[ "$SSL" == "ask" ]]; then
            if [[ "$NON_INTERACTIVE" == "1" ]]; then
                SSL="no"
            else
                answer=""
                read -r -p "Issue a free Let's Encrypt SSL certificate for $DOMAIN? [Y/n]: " answer || true
                case "${answer,,}" in n|no) SSL="no" ;; *) SSL="yes" ;; esac
            fi
        fi

        if [[ "$SSL" == "yes" && -z "$LETSENCRYPT_EMAIL" ]]; then
            prompt LETSENCRYPT_EMAIL "Email for Let's Encrypt expiry notices" ""
            validate_email "$LETSENCRYPT_EMAIL" || die "A valid email is required for Let's Encrypt."
        fi

        SERVER_NAME="$DOMAIN"
        if [[ "$SSL" == "yes" ]]; then
            APP_URL="https://$DOMAIN"
        else
            APP_URL="http://$DOMAIN"
        fi
        ;;
esac

log "Panel URL: $APP_URL"

# ---------------------------------------------------------------------------
# Credentials
# ---------------------------------------------------------------------------
step "Credentials"

if [[ -z "$DB_PASS" ]]; then DB_PASS="$(random_secret)"; fi
if [[ -z "$ADMIN_PASSWORD" ]]; then ADMIN_PASSWORD="$(random_secret)"; fi
if [[ -z "$ADMIN_EMAIL" ]]; then
    if [[ "$MODE" == "domain" ]]; then ADMIN_EMAIL="admin@$DOMAIN"; else ADMIN_EMAIL="admin@venom.local"; fi
fi

if [[ "$NON_INTERACTIVE" != "1" ]]; then
    prompt ADMIN_EMAIL "Admin email" "$ADMIN_EMAIL"
    prompt ADMIN_USERNAME "Admin username" "$ADMIN_USERNAME"
    if [[ "$ADMIN_PASSWORD_SET" != "1" ]] && ! prompt_secret ADMIN_PASSWORD "Admin password (leave blank to generate)"; then
        ADMIN_PASSWORD="$(random_secret)"
        log "Generated an admin password."
    fi
fi

validate_email "$ADMIN_EMAIL" || die "Invalid admin email: $ADMIN_EMAIL"
[[ "$ADMIN_USERNAME" =~ ^[A-Za-z0-9_.-]{3,64}$ ]] || die "Admin username must be 3-64 characters (letters, numbers, _ . -)."
[[ ${#ADMIN_PASSWORD} -ge 8 ]] || die "Admin password must be at least 8 characters."

DB_NAME="$(printf '%s' "$DB_NAME" | tr -dc 'A-Za-z0-9_')"
DB_USER="$(printf '%s' "$DB_USER" | tr -dc 'A-Za-z0-9_')"
[[ -n "$DB_NAME" && -n "$DB_USER" ]] || die "Database name/user may only contain letters, numbers and underscores."

# ---------------------------------------------------------------------------
# Packages
# ---------------------------------------------------------------------------
step "System packages"

install_base_packages() {
    export DEBIAN_FRONTEND=noninteractive
    run apt-get update -y
    run apt-get install -y --no-install-recommends \
        curl ca-certificates gnupg lsb-release apt-transport-https \
        unzip zip git cron openssl sqlite3 python3 \
        nginx mariadb-server redis-server \
        software-properties-common
}

php_available() {
    apt-cache show "php$1-fpm" >/dev/null 2>&1
}

add_php_repository() {
    warn "PHP 8.2+ is not in the default repositories; adding the PHP package repository."
    if [[ "$OS_ID" == "ubuntu" ]]; then
        run apt-get install -y software-properties-common
        run add-apt-repository -y ppa:ondrej/php
    else
        run apt-get install -y ca-certificates apt-transport-https lsb-release gnupg
        if [[ "$DRY_RUN" != "1" ]]; then
            curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/sury-php.gpg
            echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" \
                > /etc/apt/sources.list.d/sury-php.list
        else
            log "  + add sury.org PHP repository"
        fi
    fi
    run apt-get update -y
}

select_php_version() {
    for candidate in 8.4 8.3 8.2; do
        if php_available "$candidate"; then
            PHP_VER="$candidate"
            log "Using PHP $PHP_VER"
            return
        fi
    done

    add_php_repository

    for candidate in 8.4 8.3 8.2; do
        if php_available "$candidate"; then
            PHP_VER="$candidate"
            log "Using PHP $PHP_VER"
            return
        fi
    done

    if [[ "$DRY_RUN" == "1" ]]; then
        PHP_VER="8.3"
        warn "No PHP package found (dry run); assuming PHP $PHP_VER."
        return
    fi

    die "Could not find a PHP 8.2+ package for this OS."
}

install_php_packages() {
    run apt-get install -y --no-install-recommends \
        "php${PHP_VER}-cli" "php${PHP_VER}-fpm" "php${PHP_VER}-common" \
        "php${PHP_VER}-mysql" "php${PHP_VER}-mbstring" "php${PHP_VER}-bcmath" \
        "php${PHP_VER}-xml" "php${PHP_VER}-curl" "php${PHP_VER}-zip" \
        "php${PHP_VER}-gd" "php${PHP_VER}-intl" "php${PHP_VER}-redis" \
        "php${PHP_VER}-sqlite3" "php${PHP_VER}-opcache"
}

configure_php_fpm() {
    # The panel files are owned by WEB_USER, so PHP-FPM must run as that user
    # too. Otherwise `--web-user ubuntu` leaves the panel unable to write
    # storage/ and bootstrap/cache.
    local pool="/etc/php/${PHP_VER}/fpm/pool.d/www.conf"
    if [[ "$WEB_USER" == "www-data" ]]; then
        return
    fi
    if [[ ! -f "$pool" ]]; then
        warn "PHP-FPM pool not found at $pool; leaving the default runtime user."
        return
    fi
    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + set PHP-FPM user/group to ${WEB_USER}:${WEB_GROUP} in $pool"
        return
    fi
    sed -i -E "s/^user = .*/user = ${WEB_USER}/; s/^group = .*/group = ${WEB_GROUP}/" "$pool"
    log "PHP-FPM runs as ${WEB_USER}:${WEB_GROUP}."
}

if [[ "$SKIP_PACKAGES" != "1" ]]; then
    install_base_packages
    select_php_version
    install_php_packages

    if [[ "$MODE" == "domain" && "$SSL" == "yes" ]]; then
        run apt-get install -y certbot python3-certbot-nginx
    fi
else
    warn "Skipping package installation (--skip-packages)."
    if command -v php >/dev/null 2>&1; then
        PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo "$PHP_VER")"
    fi
fi

PHP_BIN="$(command -v php || true)"
if [[ -z "$PHP_BIN" && "$DRY_RUN" != "1" ]]; then
    die "php binary not found after installation."
fi
[[ -n "$PHP_BIN" ]] || PHP_BIN="/usr/bin/php${PHP_VER}"

# Even with --skip-packages the FPM pool may exist and still run as www-data
# while the panel files belong to another user, so apply the mapping whenever
# the pool is present.
configure_php_fpm

install_composer() {
    if command -v composer >/dev/null 2>&1; then
        log "Composer already installed: $(composer --version 2>/dev/null | head -n1)"
        return
    fi

    run_shell "curl -fsSL https://getcomposer.org/installer -o /tmp/venom-composer-setup.php"
    run_shell "php /tmp/venom-composer-setup.php --install-dir=/usr/local/bin --filename=composer"
    run_shell "rm -f /tmp/venom-composer-setup.php"
}

install_composer

# ---------------------------------------------------------------------------
# .env + application key
# ---------------------------------------------------------------------------
step "Panel configuration"

cd "$APP_DIR"

if [[ ! -f .env ]]; then
    if [[ -f .env.example ]]; then
        run cp .env.example .env
    else
        run_shell "printf '%s\n' 'APP_NAME=Venom' 'APP_ENV=production' 'APP_DEBUG=false' 'APP_KEY=' > '$APP_DIR/.env'"
    fi
    log "Created .env from the template."
else
    run cp .env ".env.backup.$(date +%Y%m%d%H%M%S)"
    log "Existing .env backed up."
fi

# Composer's post-autoload scripts boot Laravel before artisan key:generate
# can run below. A truly fresh .env has an empty APP_KEY, so set one here.
if grep -qE '^APP_KEY=[[:space:]]*$' .env; then
    set_env APP_KEY "base64:$(openssl rand -base64 32 | tr -d '\n')"
    log "Generated a fresh application encryption key."
fi

set_env APP_NAME "Venom"
set_env APP_ENV "production"
set_env APP_DEBUG "false"
set_env APP_URL "$APP_URL"
set_env APP_TIMEZONE "UTC"
set_env APP_ENVIRONMENT_ONLY "false"
set_env LOG_LEVEL "warning"

set_env DB_CONNECTION "mysql"
set_env DB_HOST "$DB_HOST"
set_env DB_PORT "3306"
set_env DB_DATABASE "$DB_NAME"
set_env DB_USERNAME "$DB_USER"
set_env DB_PASSWORD "$DB_PASS"

set_env CACHE_STORE "redis"
set_env SESSION_DRIVER "redis"
set_env QUEUE_CONNECTION "redis"
set_env REDIS_HOST "127.0.0.1"
set_env REDIS_PORT "6379"

set_env SESSION_SECURE_COOKIE "$([[ "$APP_URL" == https://* ]] && echo true || echo false)"

# The panel ships with Pterodactyl's shared reCAPTCHA keys, which fail domain
# verification on any other host. Disable it by default so login works; set
# your own keys and RECAPTCHA_ENABLED=true if you want captchas.
set_env RECAPTCHA_ENABLED "false"

MAIL_HOSTNAME="$SERVER_NAME"
if [[ "$MAIL_HOSTNAME" == "_" || "$MAIL_HOSTNAME" =~ ^[0-9.]+$ ]]; then
    MAIL_HOSTNAME="localhost"
fi
set_env MAIL_FROM_ADDRESS "no-reply@${MAIL_HOSTNAME}"
set_env MAIL_FROM_NAME "Venom Panel"

# AI defaults (everything can be changed later in the admin panel).
if ! grep -qE '^AI_ENABLED=' .env 2>/dev/null; then
    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + append default AI_* settings to .env"
    else
        cat >> .env <<'EOF'

# --- AI Assistant (optional; configure in Admin -> Settings -> AI Assistant) ---
AI_ENABLED=false
AI_PROVIDER=openrouter
AI_MODEL=deepseek/deepseek-chat-v3-0324:free
AI_BASE_URL=
AI_API_KEY=
AI_TEMPERATURE=0.2
AI_MAX_TOKENS=2048
AI_TIMEOUT=120
AI_MAX_TOOL_ROUNDS=6
AI_ALLOW_FILE_WRITE=true
AI_ALLOW_COMMAND=true
AI_ALLOW_POWER=true
AI_ALLOW_DELETE=true
EOF
    fi
fi

# ---------------------------------------------------------------------------
# Database
# ---------------------------------------------------------------------------
step "Database"

run systemctl enable --now mariadb 2>/dev/null || run systemctl enable --now mysql
run systemctl enable --now redis-server

if [[ "$DRY_RUN" != "1" ]]; then
    DB_READY="0"
    for _ in $(seq 1 30); do
        if mysqladmin ping >/dev/null 2>&1; then DB_READY="1"; break; fi
        sleep 1
    done
    [[ "$DB_READY" == "1" ]] || die "MariaDB/MySQL did not start. Check: systemctl status mariadb"
fi

DB_PASS_SQL="${DB_PASS//\'/\'\'}"
if [[ "$DRY_RUN" != "1" ]]; then
    mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS_SQL}';
ALTER USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS_SQL}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    log "Database '$DB_NAME' and user '$DB_USER' are ready."
else
    log "  + create database $DB_NAME and user $DB_USER"
fi

# ---------------------------------------------------------------------------
# Composer dependencies + migrations
# ---------------------------------------------------------------------------
# Composer post-autoload scripts boot Laravel, which resolves the view
# compiler and fails with "Please provide a valid cache path" if the empty
# runtime directories are missing from a source archive.
step "Runtime directories"
run install -d -m 0775 -o "$WEB_USER" -g "$WEB_USER" \
    "$APP_DIR/bootstrap/cache" \
    "$APP_DIR/storage/logs" \
    "$APP_DIR/storage/framework/cache/data" \
    "$APP_DIR/storage/framework/sessions" \
    "$APP_DIR/storage/framework/views" \
    "$APP_DIR/storage/framework/testing" \
    "$APP_DIR/storage/app/public" \
    "$APP_DIR/public/avatars"

step "Installing panel dependencies"

run env COMPOSER_ALLOW_SUPERUSER=1 composer install \
    --no-dev --no-interaction --prefer-dist --optimize-autoloader

# key:generate needs the Composer autoloader, so it must run after install.
if grep -qE '^APP_KEY=[[:space:]]*$' .env; then
    run "$PHP_BIN" artisan key:generate --force
fi

run "$PHP_BIN" artisan migrate --force --seed

run "$PHP_BIN" artisan optimize:clear

# ---------------------------------------------------------------------------
# Administrator
# ---------------------------------------------------------------------------
step "Administrator account"

ADMIN_EMAIL_SQL="${ADMIN_EMAIL//\'/\'\'}"
ADMIN_USERNAME_SQL="${ADMIN_USERNAME//\'/\'\'}"
ADMIN_EXISTS="0"
if [[ "$DRY_RUN" != "1" ]]; then
    ADMIN_EXISTS="$(mysql -N -B -u"$DB_USER" -p"$DB_PASS" -h"$DB_HOST" "$DB_NAME" \
        -e "SELECT COUNT(*) FROM users WHERE email='${ADMIN_EMAIL_SQL}' OR username='${ADMIN_USERNAME_SQL}';" \
        2>/dev/null || echo "0")"
fi

ADMIN_CREATED="1"
if [[ "$ADMIN_EXISTS" != "0" ]]; then
    ADMIN_CREATED="0"
    warn "Administrator '${ADMIN_USERNAME}' already exists; keeping its current password."
    log "Reset a forgotten password from another admin account or the database."
else
    run "$PHP_BIN" artisan p:user:make \
        --email="$ADMIN_EMAIL" \
        --username="$ADMIN_USERNAME" \
        --name-first="$ADMIN_FIRST_NAME" \
        --name-last="$ADMIN_LAST_NAME" \
        --password="$ADMIN_PASSWORD" \
        --admin=1 --no-interaction
fi

# Safety net: older versions passed `--admin` without a value, which the
# command treats as missing and silently created a non-admin user. Force the
# administrator flag after creation so the panel is never left without an admin.
if [[ "$DRY_RUN" != "1" ]]; then
    mysql -u"$DB_USER" -p"$DB_PASS" -h"$DB_HOST" "$DB_NAME" <<SQL
UPDATE users SET root_admin = 1 WHERE email = '${ADMIN_EMAIL_SQL}' OR username = '${ADMIN_USERNAME_SQL}';
SQL
    log "Administrator '${ADMIN_USERNAME}' verified with root_admin = 1."
fi

# ---------------------------------------------------------------------------
# Game server eggs
# ---------------------------------------------------------------------------
step "Game server eggs"

# Venom ships only the original Pterodactyl eggs (Minecraft, Source Engine,
# Voice Servers, Rust). They are imported by `migrate --seed` above and live in
# database/Seeders/eggs. Real VPS machines are a separate product and never
# appear in the game-server egg list.
if [[ "$DRY_RUN" == "1" ]]; then
    log "  + original Pterodactyl eggs only (14 eggs, 4 nests)"
    log "  + $PHP_BIN artisan venom:eggs:repair-minecraft (PaperMC v3 jar downloads)"
else
    log "Original Pterodactyl eggs ready. Create a game server from Admin -> Servers."
fi

# The upstream catalog still ships retired PaperMC v2 installers. Always
# re-apply the v3 installer so new Minecraft servers download a real jar.
if [[ "$DRY_RUN" == "1" ]]; then
    :
elif "$PHP_BIN" artisan venom:eggs:repair-minecraft; then
    log "Minecraft PaperMC v3 installers verified."
else
    warn "The Minecraft egg repair failed; retry with: $PHP_BIN artisan venom:eggs:repair-minecraft"
fi

# ---------------------------------------------------------------------------
# Permissions
# ---------------------------------------------------------------------------
step "File permissions"

run mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
run mkdir -p public/avatars public/backgrounds/servers public/backgrounds/vps public/vps-icons
run chown -R "$WEB_USER:$WEB_GROUP" storage bootstrap/cache
run chown -R "$WEB_USER:$WEB_GROUP" public/avatars public/backgrounds public/vps-icons
run chmod -R u+rwX,g+rwX storage bootstrap/cache public/avatars public/backgrounds public/vps-icons
run chmod 2775 public/avatars public/backgrounds public/backgrounds/servers public/backgrounds/vps public/vps-icons
run chown "$WEB_USER:$WEB_GROUP" .env
run chmod 640 .env

# ---------------------------------------------------------------------------
# nginx + PHP-FPM
# ---------------------------------------------------------------------------
step "Web server"

NGINX_CONF="/etc/nginx/sites-available/${NGINX_SITE}.conf"

if [[ "$DRY_RUN" != "1" ]]; then
    cat > "$NGINX_CONF" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${SERVER_NAME};

    root "${APP_DIR}/public";
    index index.php;

    charset utf-8;
    client_max_body_size 1024m;
    client_body_timeout 600s;
    send_timeout 600s;

    access_log /var/log/nginx/venom.access.log;
    error_log  /var/log/nginx/venom.error.log;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    # Browser terminal console (xterm.js -> websockify -> QEMU serial loopback)
    location /console-ws {
        proxy_pass http://127.0.0.1:6081;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_buffering off;
    }

    # Browser VNC console (noVNC -> websockify -> QEMU loopback)
    location /vnc-ws {
        proxy_pass http://127.0.0.1:6081;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_buffering off;
    }

    # Remote node console relay (panel helper -> node API -> remote websockify)
    location /node-console-ws {
        proxy_pass http://127.0.0.1:6082;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_buffering off;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~ \\.php\$ {
        fastcgi_pass unix:/run/php/php${PHP_VER}-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 600;
    }

    location ~ /\\.(?!well-known).* {
        deny all;
    }
}
EOF

    ln -sfn "$NGINX_CONF" "/etc/nginx/sites-enabled/${NGINX_SITE}.conf"
    rm -f /etc/nginx/sites-enabled/default
    nginx -t
    systemctl enable --now "php${PHP_VER}-fpm"
    systemctl enable --now nginx
else
    log "  + write $NGINX_CONF (root $APP_DIR/public, server_name $SERVER_NAME)"
    log "  + enable php${PHP_VER}-fpm and nginx"
fi

# ---------------------------------------------------------------------------
# Queue worker + scheduler
# ---------------------------------------------------------------------------
step "Queue worker and scheduler"

QUEUE_UNIT="/etc/systemd/system/${QUEUE_SERVICE}.service"

if [[ "$DRY_RUN" != "1" ]]; then
    cat > "$QUEUE_UNIT" <<EOF
[Unit]
Description=Venom Panel Queue Worker
After=network.target mariadb.service redis-server.service

[Service]
Type=simple
User=${WEB_USER}
Group=${WEB_GROUP}
Restart=always
RestartSec=5
ExecStart="${PHP_BIN}" "${APP_DIR}/artisan" queue:work --sleep=3 --tries=3 --max-time=3600
StandardOutput=append:/var/log/venom-queue.log
StandardError=append:/var/log/venom-queue.log

[Install]
WantedBy=multi-user.target
EOF

    touch /var/log/venom-queue.log
    chown "$WEB_USER:$WEB_USER" /var/log/venom-queue.log

    systemctl daemon-reload
    systemctl enable --now "$QUEUE_SERVICE"

    cat > /etc/cron.d/venom <<EOF
# Venom Panel scheduler
* * * * * ${WEB_USER} cd "${APP_DIR}" && ${PHP_BIN} artisan schedule:run >> /dev/null 2>&1
EOF

    chmod 644 /etc/cron.d/venom
else
    log "  + write $QUEUE_UNIT and enable $QUEUE_SERVICE"
    log "  + write /etc/cron.d/venom"
fi

# ---------------------------------------------------------------------------
# Frontend
# ---------------------------------------------------------------------------
step "Frontend assets"

build_frontend() {
    if [[ -f public/assets/manifest.json ]]; then
        log "Built assets already present; skipping the frontend build."
        return
    fi

    if command -v node >/dev/null 2>&1; then
        NODE_MAJOR="$(node -p 'process.versions.node.split(".")[0]' 2>/dev/null || echo 0)"
    else
        NODE_MAJOR=0
    fi

    if [[ "$NODE_MAJOR" -lt 18 ]]; then
        run_shell "curl -fsSL https://deb.nodesource.com/setup_22.x | bash -"
        run apt-get update -y
        run apt-get install -y nodejs
    fi

    if ! command -v yarn >/dev/null 2>&1; then
        run_shell "npm install -g yarn"
    fi

    run yarn install --frozen-lockfile
    run env NODE_OPTIONS=--max-old-space-size=1536 yarn build:production
}

if [[ "$SKIP_FRONTEND" == "1" ]]; then
    warn "Skipping frontend build (--skip-frontend)."
elif [[ "$DRY_RUN" == "1" ]]; then
    log "  + install Node/Yarn (if needed) and run yarn build:production"
else
    build_frontend
fi

# ---------------------------------------------------------------------------
# AI assistant (OpenCode bridge)
# ---------------------------------------------------------------------------
step "AI assistant (OpenCode)"

if [[ "$DRY_RUN" == "1" ]]; then
    log "  + install OpenCode v2 and the local AI bridge"
    log "  + run $PHP_BIN artisan venom:ai:setup"
else
    if [[ -f "$APP_DIR/scripts/install-opencode-ai.sh" ]]; then
        chmod +x "$APP_DIR/scripts/install-opencode-ai.sh" 2>/dev/null || true

        if bash "$APP_DIR/scripts/install-opencode-ai.sh"; then
            run "$PHP_BIN" artisan venom:ai:setup || \
                warn "AI settings could not be written; open Admin -> Settings -> AI Assistant."
        else
            warn "AI bridge setup failed. The panel still works; re-run scripts/install-opencode-ai.sh later."
        fi
    else
        warn "scripts/install-opencode-ai.sh is missing; install the AI bridge manually later."
    fi
fi

# ---------------------------------------------------------------------------
# Wings deploy helper (one-click node install)
# ---------------------------------------------------------------------------
if [[ "$WITH_WINGS" == "1" ]]; then
    step "Wings deploy helper"

    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + $PHP_BIN artisan venom:wings:install-helper (root deploy watcher)"
    else
        if "$PHP_BIN" artisan venom:wings:install-helper; then
            log "Wings deploy helper installed; use 'Create local node & install Wings' in Admin -> Nodes."
        else
            warn "Wings deploy helper could not be installed. The panel still works; node deploys will be unavailable."
        fi
    fi
fi

# ---------------------------------------------------------------------------
# Public routing helper (Bore tunnels)
# ---------------------------------------------------------------------------
step "Public routing helper"

if [[ "$DRY_RUN" == "1" ]]; then
    log "  + $PHP_BIN artisan venom:router:install-helper (Bore tunnel watcher)"
else
    if "$PHP_BIN" artisan venom:router:install-helper; then
        log "Routing helper installed; server owners can open Routing and start a public tunnel."
    else
        warn "Routing helper could not be installed. The panel still works; server routing stays unavailable until it is installed."
    fi
fi

# ---------------------------------------------------------------------------
# Host metrics helper (live node + server monitoring)
# ---------------------------------------------------------------------------
if [[ "$WITH_WINGS" == "1" ]]; then
    step "Host metrics helper"

    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + $PHP_BIN artisan venom:monitor:install-helper (host metrics watcher)"
    else
        if "$PHP_BIN" artisan venom:monitor:install-helper; then
            log "Metrics helper installed; Live Monitor and node/server cards show host CPU, RAM and disk."
        else
            warn "Metrics helper could not be installed. The panel still works; live hosting metrics stay unavailable."
        fi
    fi
fi

# ---------------------------------------------------------------------------
# Local database services helper (one-click MariaDB/PostgreSQL/Redis install)
# ---------------------------------------------------------------------------
step "Database services helper"

if [[ "$DRY_RUN" == "1" ]]; then
    log "  + $PHP_BIN artisan venom:services:install-helper (root database install watcher)"
else
    if "$PHP_BIN" artisan venom:services:install-helper; then
        log "Services helper installed; use Admin -> Database Engines for one-click installs."
    else
        warn "Services helper could not be installed. The panel still works; use Admin -> Database Hosts to add one manually."
    fi
fi

# ---------------------------------------------------------------------------
# Real VPS helper (QEMU/KVM virtual machines)
# ---------------------------------------------------------------------------
# --no-wings means a genuinely panel-only install: no Wings, no VPS helper,
# no node firewall ports. The node is added later with agent.py (or the
# one-click admin action) so a fresh install can be tested end to end.
if [[ "$WITH_WINGS" == "1" ]]; then
    step "Real VPS helper"

    # The helper's systemd unit uses ReadWritePaths=/etc/venom. If that directory
    # is missing, systemd refuses to start the unit (status 226/NAMESPACE).
    run install -d -m 0700 /etc/venom

    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + $PHP_BIN artisan venom:vps:install-helper (QEMU/KVM + genisoimage + OVMF)"
    else
        if "$PHP_BIN" artisan venom:vps:install-helper; then
            log "VPS helper installed; Admin -> Virtual Machines provisions real KVM or noKVM VMs."
        else
            warn "VPS helper could not be installed. The panel still works; containers and game servers are unaffected."
        fi
    fi

    step "Wings node (all-in-one)"
    if [[ "$DRY_RUN" == "1" ]]; then
        log "  + $PHP_BIN artisan venom:wings:auto-setup --wait"
    else
        "$PHP_BIN" artisan venom:wings:auto-setup --wait --timeout=1200 || \
            warn "Wings auto-setup failed. Open Admin -> Nodes and use the one-click button, or see WINGS.md."
    fi
fi

# Best-effort firewall openings when ufw is active. Nothing is opened if ufw
# is installed but disabled.
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q 'Status: active'; then
    step "Firewall rules (ufw)"
    run ufw allow 80/tcp
    run ufw allow 443/tcp
    if [[ "$WITH_WINGS" == "1" ]]; then
        run ufw allow 8080/tcp
        run ufw allow 8787/tcp
        run ufw allow 2022/tcp
    fi
fi

# The scheduler relies on cron; make sure the daemon is running even on
# minimal images that ship it disabled.
if [[ "$DRY_RUN" != "1" ]] && command -v systemctl >/dev/null 2>&1; then
    systemctl enable --now cron >/dev/null 2>&1 || systemctl enable --now crond >/dev/null 2>&1 || true
fi

# ---------------------------------------------------------------------------
# SSL
# ---------------------------------------------------------------------------
if [[ "$MODE" == "domain" && "$SSL" == "yes" ]]; then
    step "Let's Encrypt SSL"
    run certbot --nginx -d "$DOMAIN" \
        --non-interactive --agree-tos --redirect \
        --email "$LETSENCRYPT_EMAIL"
fi

# ---------------------------------------------------------------------------
# Final caches + health
# ---------------------------------------------------------------------------
step "Finalizing"

run "$PHP_BIN" artisan optimize:clear
run "$PHP_BIN" artisan config:cache
run "$PHP_BIN" artisan route:cache
run "$PHP_BIN" artisan view:cache
run systemctl restart "php${PHP_VER}-fpm"
run systemctl enable --now nginx
run systemctl restart "$QUEUE_SERVICE"

# ---------------------------------------------------------------------------
# Credentials file
# ---------------------------------------------------------------------------
CREDENTIALS_FILE="/root/venom-credentials.txt"

if [[ "$DRY_RUN" != "1" ]]; then
    if [[ "$ADMIN_CREATED" == "1" ]]; then
        ADMIN_PASSWORD_NOTE="$ADMIN_PASSWORD"
    else
        ADMIN_PASSWORD_NOTE="unchanged (administrator already existed)"
    fi

    umask 077
    cat > "$CREDENTIALS_FILE" <<EOF
Venom Panel — installation credentials
Generated: $(date -u '+%Y-%m-%d %H:%M:%S UTC')

Panel URL:        ${APP_URL}
Admin URL:        ${APP_URL}/admin
Admin email:      ${ADMIN_EMAIL}
Admin username:   ${ADMIN_USERNAME}
Admin password:   ${ADMIN_PASSWORD_NOTE}

Database:         ${DB_NAME}
Database user:    ${DB_USER}
Database password: ${DB_PASS}

Panel directory:  ${APP_DIR}
Queue service:    ${QUEUE_SERVICE}
Nginx site:       ${NGINX_SITE}
EOF

    chmod 600 "$CREDENTIALS_FILE"
    chown root:root "$CREDENTIALS_FILE"
fi

printf '\n'
log "Installation complete."
if [[ "$WITH_WINGS" == "1" ]]; then
    NODE_NEXT_STEP="  3. The local node is installed and online. To add another machine, run agent.py there with this panel URL."
else
    NODE_NEXT_STEP="  3. No node was installed (--no-wings). Add one with Admin -> Nodes or run agent.py on any server."
fi
printf '%s\n' "  Panel:      $APP_URL" \
              "  Admin:      $APP_URL/admin" \
              "  Username:   $ADMIN_USERNAME" \
              "  Email:      $ADMIN_EMAIL" \
              "  Password:   (saved in $CREDENTIALS_FILE)" \
              "" \
              "Next steps:" \
              "  1. Point your domain (if used) at this server and open the panel." \
              "  2. The AI assistant (OpenCode) is already installed; add a provider key in Admin -> Settings -> AI Assistant if you want paid models." \
              "$NODE_NEXT_STEP" \
              "  4. Keep the credentials file private."
printf '\n'

if [[ "$DRY_RUN" == "1" ]]; then
    warn "Dry run only — nothing was installed or changed."
fi
