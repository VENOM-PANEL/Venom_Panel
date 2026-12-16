#!/bin/bash
# Venom VPS control loop.
#
# Runs as the container user (uid 999). It listens on stdin for commands from
# the panel (delivered through the Wings console), starts sshx/tmate tunnels and
# runs one-off shell commands. Everything persistent lives in /home/container/.vps.

set -u

VPS="/home/container/.vps"
BIN="$VPS/bin"
STATE="$VPS/state"
LOGS="$VPS/logs"
WORK="/home/container"

mkdir -p "$BIN" "$STATE" "$LOGS" "$STATE/exec"
export PATH="$BIN:$PATH"
export TERM="${TERM:-xterm-256color}"
export HOME="${HOME:-/home/container}"

log() { printf '[venom] %s\n' "$*"; }

# Cap a file to a maximum number of bytes without padding it with NULs.
cap_file() {
    local file="$1" max="$2" size
    [ -f "$file" ] || return 0
    size="$(wc -c < "$file" 2>/dev/null || printf '0')"
    if [ "${size:-0}" -gt "$max" ]; then
        head -c "$max" "$file" > "$file.tmp" 2>/dev/null && mv "$file.tmp" "$file"
    fi
}

arch() {
    case "$(uname -m)" in
        x86_64 | amd64) printf 'x86_64' ;;
        aarch64 | arm64) printf 'aarch64' ;;
        *) uname -m ;;
    esac
}

download() {
    local url="$1" target="$2"
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --retry 3 --connect-timeout 10 -o "$target.part" "$url" || return 1
    elif command -v wget >/dev/null 2>&1; then
        wget -qO "$target.part" "$url" || return 1
    else
        return 1
    fi
    mv "$target.part" "$target"
}

install_sshx() {
    [ -x "$BIN/sshx" ] && return 0
    local a url
    a="$(arch)"
    url="https://s3.amazonaws.com/sshx/sshx-${a}-unknown-linux-musl.tar.gz"
    log "downloading sshx for ${a}"
    download "$url" "$BIN/sshx.tar.gz" || return 1
    tar -xzf "$BIN/sshx.tar.gz" -C "$BIN" || return 1
    rm -f "$BIN/sshx.tar.gz"
    chmod 0755 "$BIN/sshx" 2>/dev/null
    [ -x "$BIN/sshx" ]
}

install_tmate() {
    [ -x "$BIN/tmate" ] && return 0
    local a url dir
    a="$(arch)"
    case "$a" in
        x86_64) url="https://github.com/tmate-io/tmate/releases/download/2.4.0/tmate-2.4.0-static-linux-amd64.tar.xz" ;;
        aarch64) url="https://github.com/tmate-io/tmate/releases/download/2.4.0/tmate-2.4.0-static-linux-arm64.tar.xz" ;;
        *)
            log "tmate is not available for ${a}"
            return 1
            ;;
    esac
    log "downloading tmate for ${a}"
    download "$url" "$BIN/tmate.tar.xz" || return 1
    dir="$(tar -tJf "$BIN/tmate.tar.xz" | head -n 1 | cut -d/ -f1)"
    tar -xJf "$BIN/tmate.tar.xz" -C "$BIN" || return 1
    if [ -n "$dir" ] && [ -f "$BIN/$dir/tmate" ]; then
        mv "$BIN/$dir/tmate" "$BIN/tmate"
    fi
    rm -rf "$BIN/tmate.tar.xz" "$BIN/$dir"
    chmod 0755 "$BIN/tmate" 2>/dev/null
    [ -x "$BIN/tmate" ]
}

write_status() {
    local provider="$1" status="$2" message="${3:-}"
    printf '%s' "$status" > "$STATE/$provider.status"
    printf '%s' "$message" > "$STATE/$provider.message"
    date +%s > "$STATE/$provider.updated"
}

stop_provider() {
    local provider="$1" pidfile="$STATE/$1.pid" pid
    if [ -f "$pidfile" ]; then
        pid="$(cat "$pidfile" 2>/dev/null || true)"
        if [ -n "${pid:-}" ]; then
            kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
            sleep 1
            kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
        fi
        rm -f "$pidfile"
    fi
    if [ "$provider" = "tmate" ] && [ -S "$STATE/tmate.sock" ]; then
        "$BIN/tmate" -S "$STATE/tmate.sock" kill-server >/dev/null 2>&1 || true
        rm -f "$STATE/tmate.sock"
    fi
    rm -f "$STATE/$provider.url" "$STATE/$provider.ssh"
    [ -f "$STATE/$provider.status" ] && write_status "$provider" stopped ""
}

start_sshx() {
    stop_provider sshx
    write_status sshx starting "Downloading sshx…"
    if ! install_sshx; then
        write_status sshx failed "Could not download the sshx binary. Check the container's network access."
        return
    fi

    : > "$LOGS/sshx.log"
    ( cd "$WORK" && setsid "$BIN/sshx" </dev/null >"$LOGS/sshx.log" 2>&1 & echo $! > "$STATE/sshx.pid" )
    write_status sshx starting "Waiting for the public link…"

    local url="" i
    for i in $(seq 1 45); do
        url="$(sed -n 's#.*\(https://[^[:space:][:cntrl:]]*\).*#\1#p' "$LOGS/sshx.log" 2>/dev/null | tail -n 1)"
        [ -n "$url" ] && break
        if [ -f "$STATE/sshx.pid" ] && ! kill -0 "$(cat "$STATE/sshx.pid" 2>/dev/null)" 2>/dev/null; then
            break
        fi
        sleep 1
    done

    if [ -n "$url" ]; then
        printf '%s' "$url" > "$STATE/sshx.url"
        write_status sshx running "$url"
        log "sshx link: $url"
    else
        write_status sshx failed "No link was printed. See the sshx log."
        log "sshx did not return a link"
    fi
}

start_tmate() {
    stop_provider tmate
    write_status tmate starting "Downloading tmate…"
    if ! install_tmate; then
        write_status tmate failed "Could not download the tmate binary. Check the container's network access."
        return
    fi

    : > "$LOGS/tmate.log"
    rm -f "$STATE/tmate.sock"
    if ! "$BIN/tmate" -S "$STATE/tmate.sock" new-session -d -s venom </dev/null >>"$LOGS/tmate.log" 2>&1; then
        write_status tmate failed "tmate could not start. See the tmate log."
        return
    fi
    write_status tmate starting "Connecting to tmate…"
    local web="" ssh="" i
    for i in $(seq 1 45); do
        web="$("$BIN/tmate" -S "$STATE/tmate.sock" display -p '#{tmate_web}' 2>/dev/null || true)"
        ssh="$("$BIN/tmate" -S "$STATE/tmate.sock" display -p '#{tmate_ssh}' 2>/dev/null || true)"
        [ -n "$web$ssh" ] && break
        sleep 1
    done

    if [ -n "$web$ssh" ]; then
        [ -n "$web" ] && printf '%s' "$web" > "$STATE/tmate.url"
        [ -n "$ssh" ] && printf '%s' "$ssh" > "$STATE/tmate.ssh"
        write_status tmate running "${web:-$ssh}"
        log "tmate web: ${web:-n/a}"
        log "tmate ssh: ${ssh:-n/a}"
    else
        write_status tmate failed "No link was printed. See the tmate log."
        log "tmate did not return a link"
    fi
}

run_exec() {
    local id="$1" payload="$2" cmd out err code
    if ! printf '%s' "$id" | grep -Eq '^[a-f0-9]{8,64}$'; then
        log "rejected exec id"
        return
    fi
    mkdir -p "$STATE/exec"
    out="$STATE/exec/$id.out"
    err="$STATE/exec/$id.err"
    code="$STATE/exec/$id.code"

    cmd="$(printf '%s' "$payload" | base64 -d 2>/dev/null || true)"
    if [ -z "$cmd" ]; then
        printf 'Could not decode the command.\n' > "$err"
        printf '2' > "$code"
        : > "$out"
        date +%s > "$STATE/exec/$id.done"
        return
    fi

    log "exec $id started"
    (
        cd "$WORK" || exit 1
        timeout 300 bash -lc "$cmd" </dev/null >"$out" 2>"$err"
        printf '%s' "$?" > "$code"
        cap_file "$out" 262144
        cap_file "$err" 65536
        date +%s > "$STATE/exec/$id.done"
        log "exec $id finished with $(cat "$code" 2>/dev/null || echo '?')"
    ) &
}

cleanup() {
    stop_provider sshx
    stop_provider tmate
    log "VPS control loop stopped"
}

on_signal() {
    cleanup
    exit 0
}

trap on_signal TERM INT

write_status sshx stopped ""
write_status tmate stopped ""
log "Venom VPS ready. Files live in /home/container and survive restarts."
log "VPS control loop ready"

while IFS= read -r line; do
    line="${line%$'\r'}"
    case "$line" in
        'venom:tunnel-start sshx') start_sshx ;;
        'venom:tunnel-start tmate') start_tmate ;;
        'venom:tunnel-start all') start_sshx; start_tmate ;;
        'venom:tunnel-stop sshx') stop_provider sshx ;;
        'venom:tunnel-stop tmate') stop_provider tmate ;;
        'venom:tunnel-stop all') stop_provider sshx; stop_provider tmate ;;
        'venom:status')
            [ -f "$STATE/sshx.status" ] || write_status sshx stopped ""
            [ -f "$STATE/tmate.status" ] || write_status tmate stopped ""
            ;;
        'venom:ping') log "pong" ;;
        venom:exec\ *)
            rest="${line#venom:exec }"
            id="${rest%% *}"
            payload="${rest#* }"
            if [ "$id" = "$payload" ]; then
                log "bad exec command"
            else
                run_exec "$id" "$payload"
            fi
            ;;
        '') ;;
        *) log "unknown command: $line" ;;
    esac
done

cleanup
