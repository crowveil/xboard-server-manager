# Called with ROOT, OWNER, NONCE and ACTION from the plugin through SSH stdin.
# Managed node files stay under ROOT.
fail() { echo "SM_ERROR:$1"; exit 1; }
if [ "$ACTION" = public_address ]; then
    if [ -f /etc/alpine-release ]; then
        set --
        command -v curl >/dev/null 2>&1 || set -- "$@" curl
        [ -s /etc/ssl/certs/ca-certificates.crt ] || set -- "$@" ca-certificates
        if [ "$#" -gt 0 ]; then
            [ "${PREPARE_DEPENDENCIES:-0}" = 1 ] || fail EGRESS_TOOLS_MISSING
            command -v apk >/dev/null 2>&1 || fail EGRESS_TOOLS_MISSING
            (umask 022; apk add --no-cache "$@") >/dev/null 2>&1 || fail EGRESS_INSTALL_FAILED
            [ -s /etc/ssl/certs/ca-certificates.crt ] || fail EGRESS_INSTALL_FAILED
        fi
    fi
    command -v curl >/dev/null 2>&1 || fail EGRESS_TOOLS_MISSING
    # Ignore ~/.curlrc and proxies; require verified HTTPS without following redirects.
    address=$(curl -q -fsS --noproxy '*' --proto '=https' --connect-timeout 4 --max-time 10 --max-filesize 128 https://api64.ipify.org) || fail PUBLIC_ADDRESS
    [ "${#address}" -le 64 ] || fail PUBLIC_ADDRESS
    case "$address" in *[!0-9a-fA-F.:]*|'') fail PUBLIC_ADDRESS;; esac
    echo "SM:address_base64=$(printf '%s' "$address" | base64 | tr -d '\n')"
    exit 0
fi
[ "$(id -u)" = 0 ] || fail PRIVILEGE
[ -d /proc ] || fail PROC
for tool in sh base64 sha256sum readlink; do command -v "$tool" >/dev/null 2>&1 || fail TOOLS; done
[ ! -L "$ROOT" ] || fail SYMLINK
validate_root() {
    [ -d "$ROOT" ] || return 0
    if [ -f "$ROOT/.owner" ] && [ ! -L "$ROOT/.owner" ]; then
        [ "$(cat "$ROOT/.owner")" = "$OWNER" ] || fail OWNER
    elif [ -n "$(ls -A "$ROOT")" ]; then fail FOREIGN
    fi
    for sub in bin data run logs tmp home .lock .rollback; do [ ! -L "$ROOT/$sub" ] || fail SYMLINK; done
    for file in config.yml credentials.env start.sh .revision .binary-sha256 .binary-version .instance; do [ ! -L "$ROOT/$file" ] || fail SYMLINK; done
}
validate_root
architecture() {
    case "$(uname -m)" in x86_64|amd64) ARCH=amd64;; aarch64|arm64) ARCH=arm64;; *) fail ARCH;; esac
    echo "SM:arch=$ARCH"
}
# Locate only this installation's executable, even after a lost PID file.
find_pid() {
    PID=''
    for exe in /proc/[0-9]*/exe; do
        [ -e "$exe" ] || continue
        target=$(readlink "$exe" 2>/dev/null || true)
        case "$target" in "$ROOT/bin/xboard-node"|"$ROOT/bin/xboard-node (deleted)")
            p=${exe#/proc/}; p=${p%/exe}
            kill -0 "$p" 2>/dev/null || continue
            if [ -n "$PID" ]; then fail PROCESS; fi
            PID=$p
        ;;
        */xboard-node|*/xboard-node\ \(deleted\))
            [ "$ACTION" = remove ] || [ "$ACTION" = release ] || fail UNMANAGED
        ;; esac
    done
}
stop_node() {
    find_pid
    if [ -n "$PID" ]; then
        target=$(readlink "/proc/$PID/exe" 2>/dev/null || true)
        case "$target" in "$ROOT/bin/xboard-node"|"$ROOT/bin/xboard-node (deleted)") kill "$PID" 2>/dev/null || true;; *) fail STOP;; esac
        i=0
        while [ "$i" -lt 10 ] && [ -e "/proc/$PID/exe" ]; do sleep 1; i=$((i+1)); done
        if [ -e "/proc/$PID/exe" ]; then
            target=$(readlink "/proc/$PID/exe" 2>/dev/null || true)
            case "$target" in "$ROOT/bin/xboard-node"|"$ROOT/bin/xboard-node (deleted)") kill -9 "$PID" 2>/dev/null || true;; *) fail STOP;; esac
            sleep 1
            [ ! -e "/proc/$PID/exe" ] || fail STOP
        fi
    fi
    rm -f "$ROOT/run/node.pid"
}
start_node() {
    # Ignore HUP and redirect all descriptors; no systemd or other supervisor needed.
    (trap '' HUP; exec "$ROOT/start.sh") < /dev/null >> "$ROOT/logs/node.log" 2>&1 &
    echo "$!" > "$ROOT/run/node.pid"
    sleep 3
    find_pid
    [ -n "$PID" ] || fail PROCESS
}
locked() { [ -f "$ROOT/.lock/nonce" ] && [ "$(cat "$ROOT/.lock/nonce")" = "$NONCE" ] || fail LOCKED; }
container_load() (
    # Verify both PID 1 and the managed executable against actual cgroup membership.
    # The SSH shell may be in a different child group. Its own group is not the target.
    base=/sys/fs/cgroup
    [ -n "$PID" ] && [ -r "$base/cgroup.controllers" ] || exit 0
    mount_root=$(awk '$5=="/sys/fs/cgroup" && / - cgroup2 / {print $4; exit}' /proc/self/mountinfo)
    [ -n "$mount_root" ] || exit 0
    init_group=$(awk -F: '$1=="0" && $2=="" {print $3; exit}' /proc/1/cgroup)
    node_group=$(awk -F: '$1=="0" && $2=="" {print $3; exit}' "/proc/$PID/cgroup")
    if [ ! -f /.dockerenv ] && [ ! -f /run/.containerenv ]; then
        case "$(cat /run/systemd/container 2>/dev/null):$init_group:$mount_root" in
            lxc:*|lxc-libvirt:*|podman:*|docker:*|*'/lxc/'*|*'/lxc.payload.'*|*'/docker/'*|*'/libpod-'*|*'/kubepods/'*) ;;
            *) awk '/ - fuse.lxcfs / {found=1} END {exit !found}' /proc/1/mountinfo || exit 0;;
        esac
    fi
    group_dir() {
        case "$1" in /*) ;; *) return 1;; esac
        case "$1/" in */../*|*/./*) return 1;; esac
        short=$1
        case "$1/" in "$mount_root/"*) short=${1#"$mount_root"};; esac
        for candidate in "$base${1%/}" "$base${short%/}"; do
            if [ -r "$candidate/cgroup.procs" ] &&
                awk -v id="$2" '$1==id {found=1; exit} END {exit !found}' "$candidate/cgroup.procs"; then
                printf '%s\n' "$candidate"
                return 0
            fi
        done
        return 1
    }
    root=$(group_dir "$init_group" 1) || exit 0
    node=$(group_dir "$node_group" "$PID") || exit 0
    root=${root%/init.scope}
    case "$node/" in "$root/"*) ;; *) exit 0;; esac

    inode=$(stat -c %i "$root") || exit 0
    boot=$(cat /proc/sys/kernel/random/boot_id) || exit 0
    stamp=$(printf '%s/%s' "$boot" "$inode" | sha256sum | awk '{print $1}')
    echo "SM:cg_stamp=$stamp"
    awk '{printf "SM:cg_uptime=%.0f\n", $1}' /proc/uptime
    if [ -r "$root/cpu.pressure" ]; then
        awk '$1=="some" {for(i=2;i<=NF;i++) if($i~/^total=[0-9]+$/) print "SM:cg_cpu_wait_usec=" substr($i,7)}' "$root/cpu.pressure"
    fi
    max=$(cat "$root/memory.max" 2>/dev/null)
    set -- $(cat "$root/cpu.max" 2>/dev/null)
    quota=${1:-max}; period=${2:-0}
    # A tighter visible parent is shared with siblings and cannot be attributed to this container.
    parent=$root
    while [ "$parent" != "$base" ]; do
        parent=${parent%/*}
        parent_max=$(cat "$parent/memory.max" 2>/dev/null)
        case "$parent_max:$max" in *max*|:*|*:) ;; *) [ "$parent_max" -ge "$max" ] || max=max;; esac
        set -- $(cat "$parent/cpu.max" 2>/dev/null)
        if [ "$quota" != max ] && [ "${1:-max}" != max ] && [ "${2:-0}" -gt 0 ]; then
            awk -v q="$quota" -v p="$period" -v aq="$1" -v ap="$2" 'BEGIN {exit !(aq*p >= q*ap)}' || quota=max
        fi
    done
    case "$max" in ''|*[!0-9]*) ;; *)
        echo "SM:cg_mem_max=$max"
        current=$(cat "$root/memory.current") && echo "SM:cg_mem_current=$current"
        awk '$1=="inactive_file" {print "SM:cg_inactive_file=" $2}' "$root/memory.stat"
        ;;
    esac
    case "$quota:$period" in *[!0-9:]*|:*|*:) ;; *)
        echo "SM:cg_cpu_quota=$quota"; echo "SM:cg_cpu_period=$period"
        awk '$1=="usage_usec" {print "SM:cg_usage_usec=" $2}' "$root/cpu.stat"
        ;;
    esac
)
metrics() {
    for item in 'tcp_congestion_control:tcp_cc' 'tcp_available_congestion_control:tcp_available'; do
        file=${item%%:*}; key=${item#*:}
        if [ -r "/proc/sys/net/ipv4/$file" ]; then
            value=$(cat "/proc/sys/net/ipv4/$file" | tr ' ' '_')
            case "$value" in *[!a-zA-Z0-9_-]*|'') ;; *) echo "SM:$key=$value";; esac
        fi
    done
    echo "SM:network_checked_at=$(date +%s)"
    if [ -f "$ROOT/.binary-version" ]; then
        version=$(cat "$ROOT/.binary-version")
        case "$version" in *[!A-Za-z0-9._-]*|'') ;; *) echo "SM:binary_version=$version";; esac
    fi
    find_pid
    if [ -n "$PID" ]; then
        echo 'SM:running=1'; echo "SM:pid=$PID"
        awk '/^VmRSS:/ {print "SM:rss_kib=" $2}' "/proc/$PID/status" 2>/dev/null || true
    else echo 'SM:running=0'; fi
    for pair in 'memory.current:memory_bytes' 'memory.max:memory_limit' 'memory.swap.current:swap_bytes'; do
        f=${pair%%:*}; key=${pair#*:}
        if [ -r "/sys/fs/cgroup/$f" ]; then v=$(cat "/sys/fs/cgroup/$f"); case "$v" in *[!0-9]*|'') ;; *) echo "SM:$key=$v";; esac; fi
    done
    if [ -r /sys/fs/cgroup/memory.events ]; then awk '$1=="oom_kill" {print "SM:oom_kill=" $2}' /sys/fs/cgroup/memory.events; fi
    if [ "${SAMPLE_LOAD:-0}" = 1 ]; then container_load 2>/dev/null || true; fi
}
case "$ACTION" in
listeners)
    find_pid
    sockets=''
    if [ -n "$PID" ]; then
        [ -r "/proc/$PID/fd" ] && [ -x "/proc/$PID/fd" ] || fail PROC
        for fd in /proc/"$PID"/fd/*; do
            target=$(readlink "$fd" 2>/dev/null || true)
            case "$target" in socket:\[*\]) sockets="$sockets ${target#socket:}";; esac
        done
    fi
    for listener in ${LISTENERS:-}; do
        proto=${listener%_*}; port=${listener#*_}
        case "$proto" in tcp) state=0A;; udp) state=07;; *) fail CONFIG;; esac
        case "$port" in *[!0-9]*|'') fail CONFIG;; esac
        [ "$port" -ge 1 ] && [ "$port" -le 65535 ] || fail CONFIG
        listening=0
        if [ -n "$PID" ]; then
            wanted=$(printf '%04X' "$port")
            for table in "/proc/$PID/net/$proto" "/proc/$PID/net/${proto}6"; do
                [ -r "$table" ] || continue
                for inode in $(awk -v port="$wanted" -v state="$state" '
                    $4 == state && $10 != 0 { split($2, local_addr, ":"); if (local_addr[2] == port) print $10 }
                ' "$table"); do
                    case "$sockets " in
                        *" [$inode] "*) listening=1; break 2;;
                    esac
                done
            done
        fi
        echo "SM:$listener=$listening"
    done
    ;;
inspect)
    architecture
    if [ ! -d "$ROOT" ]; then echo 'SM:exists=0'; echo 'SM:binary=0'; echo 'SM:running=0'; exit 0; fi
    echo 'SM:exists=1'
    if [ -d "$ROOT/.rollback" ]; then echo 'SM:pending_upgrade=1'; fi
    expected=$(cat "$ROOT/.binary-sha256" 2>/dev/null || true)
    case "$expected" in *[!a-f0-9]*) expected='';; esac
    [ "${#expected}" = 64 ] || expected=''
    find_pid
    valid=0
    if [ -n "$expected" ] && [ -x "$ROOT/bin/xboard-node" ]; then
        if [ -n "$PID" ] || [ "$(sha256sum "$ROOT/bin/xboard-node" | cut -d ' ' -f 1)" = "$expected" ]; then valid=1; fi
    fi
    echo "SM:binary=$valid"
    echo "SM:binary_sha256=$expected"
    if [ -f "$ROOT/.instance" ]; then
        instance=$(cat "$ROOT/.instance")
        case "$instance" in *[!a-f0-9]*|'') fail CONFIG;; esac
        [ "${#instance}" = 32 ] || fail CONFIG
        echo "SM:instance=$instance"
    fi
    metrics
    ;;
logs)
    echo "SM:log_base64=$(tail -c 12000 "$ROOT/logs/node.log" 2>/dev/null | base64 | tr -d '\n' || true)"
    if [ -f "$ROOT/logs/node.log" ] && [ "$(wc -c < "$ROOT/logs/node.log")" -gt 1048576 ]; then
        tail -c 131072 "$ROOT/logs/node.log" > "$ROOT/logs/previous.log"
        : > "$ROOT/logs/node.log"
    fi
    ;;
acquire)
    mkdir -p "$ROOT"; chmod 700 "$ROOT"
    printf '%s' "$OWNER" > "$ROOT/.owner"
    if ! mkdir "$ROOT/.lock" 2>/dev/null; then
        expiry=$(cat "$ROOT/.lock/expires" 2>/dev/null || echo 0)
        case "$expiry" in *[!0-9]*|'') expiry=0;; esac
        # Recover a lock whose creator died between mkdir and writing expires.
        if [ "$expiry" = 0 ]; then
            modified=$(stat -c %Y "$ROOT/.lock" 2>/dev/null || echo 0)
            case "$modified" in *[!0-9]*|'') modified=0;; esac
            [ "$modified" -gt 0 ] || fail LOCKED
            expiry=$((modified+900))
        fi
        [ "$expiry" -gt 0 ] && [ "$expiry" -lt "$(date +%s)" ] || fail LOCKED
        rm -rf "$ROOT/.lock"; mkdir "$ROOT/.lock" || fail LOCKED
    fi
    printf '%s' "$NONCE" > "$ROOT/.lock/nonce"
    echo "$(($(date +%s)+900))" > "$ROOT/.lock/expires"
    mkdir -p "$ROOT/bin" "$ROOT/data" "$ROOT/run" "$ROOT/logs" "$ROOT/tmp" "$ROOT/home"
    ;;
profile_prepare|profile_verify|profile_restore|profile_commit|profile_status)
    locked
    case "$OPERATION" in *[!a-f0-9]*|'') fail CONFIG;; esac
    [ "${#OPERATION}" = 32 ] || fail CONFIG
    profile_dir="$ROOT/.runtime-profile.$OPERATION"
    stage="$profile_dir.new"
    [ ! -L "$profile_dir" ] && [ ! -L "$stage" ] || fail SYMLINK
    if [ -d "$profile_dir" ]; then
        [ "$(cat "$profile_dir/operation")" = "$OPERATION" ] || fail PROFILE_BUSY
    elif [ "$ACTION" = profile_commit ]; then
        exit 0
    elif [ "$ACTION" != profile_prepare ] && [ "$ACTION" != profile_status ]; then
        fail PROFILE_BACKUP_MISSING
    fi
    if [ "$ACTION" = profile_commit ]; then rm -rf "$profile_dir"; exit 0; fi
    process_hash() {
        [ -n "$PID" ] && [ -r "/proc/$PID/environ" ] || return 1
        tr '\000' '\n' < "/proc/$PID/environ" | awk -F= '
            $1=="GOMEMLIMIT" {mem=$2}
            $1=="GOGC" {gc=$2}
            $1=="GOMAXPROCS" {cpus=$2}
            END {printf "%s\n%s\n%s\n", mem, gc, cpus}' | sha256sum | cut -d ' ' -f 1
    }
    if [ "$ACTION" = profile_prepare ] && [ ! -d "$profile_dir" ]; then
        [ ! -d "$ROOT/.rollback" ] || fail PENDING_UPGRADE
        [ -x "$ROOT/start.sh" ] && [ -x "$ROOT/bin/xboard-node" ] || fail CONFIG
        mkdir -p "$stage"
        for file in config.yml credentials.env start.sh .revision; do cp -p "$ROOT/$file" "$stage/$file"; done
        find_pid
        : > "$stage/process_hash"
        if [ -n "$PID" ]; then process_hash > "$stage/process_hash" || fail PROC; fi
        printf '%s' "$OPERATION" > "$stage/operation"
        mv "$stage" "$profile_dir"
    fi
    if [ "$ACTION" = profile_restore ] && [ ! -f "$profile_dir/restored" ]; then
        stop_node
        for file in config.yml credentials.env start.sh .revision; do
            cp -p "$profile_dir/$file" "$ROOT/$file.new"
            mv "$ROOT/$file.new" "$ROOT/$file"
        done
        start_node
        : > "$profile_dir/restored"
    fi
    [ -f "$ROOT/config.yml" ] && [ -f "$ROOT/credentials.env" ] || fail CONFIG
    printf 'SM:config_hash=%s\n' "$(cat "$ROOT/config.yml" "$ROOT/credentials.env" | sha256sum | cut -d ' ' -f 1)"
    if [ "$ACTION" != profile_status ]; then
        printf 'SM:original_hash=%s\n' "$(cat "$profile_dir/config.yml" "$profile_dir/credentials.env" | sha256sum | cut -d ' ' -f 1)"
        if [ -s "$profile_dir/process_hash" ]; then printf 'SM:original_process_hash=%s\n' "$(cat "$profile_dir/process_hash")"; fi
    fi
    printf 'SM:config_revision=%s\n' "$(cat "$ROOT/.revision")"
    metrics
    if [ -n "$PID" ]; then
        digest=$(process_hash) || fail PROC
        printf 'SM:process_hash=%s\n' "$digest"
    fi
    ;;
backup)
    locked
    # A previous interrupted upgrade must be resolved before replacing its backup.
    [ ! -d "$ROOT/.rollback" ] || fail PENDING_UPGRADE
    if [ -x "$ROOT/bin/xboard-node" ] && [ -x "$ROOT/start.sh" ]; then
        mkdir "$ROOT/.rollback"
        cp "$ROOT/bin/xboard-node" "$ROOT/.rollback/xboard-node"
        for file in config.yml credentials.env start.sh .revision .binary-sha256 .binary-version; do
            [ ! -f "$ROOT/$file" ] || cp "$ROOT/$file" "$ROOT/.rollback/$file"
        done
        : > "$ROOT/.rollback/ready"
    fi
    ;;
rollback)
    locked
    if [ ! -f "$ROOT/.rollback/ready" ]; then
        rm -rf "$ROOT/.rollback"
        echo 'SM:rolled_back=0'; exit 0
    fi
    stop_node
    # Keep a complete backup until the restored process starts, including on interrupted rollback.
    cp -p "$ROOT/.rollback/xboard-node" "$ROOT/bin/xboard-node.part"
    mv "$ROOT/bin/xboard-node.part" "$ROOT/bin/xboard-node"
    for file in config.yml credentials.env start.sh .revision .binary-sha256 .binary-version; do
        if [ -f "$ROOT/.rollback/$file" ]; then
            cp -p "$ROOT/.rollback/$file" "$ROOT/$file"
        else
            rm -f "$ROOT/$file"
        fi
    done
    start_node
    rm -rf "$ROOT/.rollback"
    metrics
    echo 'SM:rolled_back=1'
    ;;
commit)
    locked
    rm -rf "$ROOT/.rollback"
    ;;
apply)
    locked
    [ -x "$ROOT/bin/xboard-node" ] || fail CONFIG
    find_pid
    changed=0
    [ "$(cat "$ROOT/.revision" 2>/dev/null || true)" = "$REVISION" ] || changed=1
    [ -f "$ROOT/config.yml" ] && [ -f "$ROOT/credentials.env" ] && [ -x "$ROOT/start.sh" ] || changed=1
    # A single bounded log, truncated in place so the process keeps its descriptor.
    if [ -f "$ROOT/logs/node.log" ] && [ "$(wc -c < "$ROOT/logs/node.log")" -gt 1048576 ]; then
        tail -c 131072 "$ROOT/logs/node.log" > "$ROOT/logs/previous.log"
        : > "$ROOT/logs/node.log"
    fi
    if [ "$changed" = 1 ] || [ "$RESTART" = 1 ] || [ -z "$PID" ]; then
        stop_node
        printf '%s' "$CONFIG_B64" | base64 -d > "$ROOT/config.yml.new"
        printf '%s' "$ENV_B64" | base64 -d > "$ROOT/credentials.env.new"
        chmod 600 "$ROOT/config.yml.new" "$ROOT/credentials.env.new"
        mv "$ROOT/config.yml.new" "$ROOT/config.yml"
        mv "$ROOT/credentials.env.new" "$ROOT/credentials.env"
        cat > "$ROOT/start.sh" <<'START'
#!/bin/sh
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ROOT"
. "$ROOT/credentials.env"
export TMPDIR="$ROOT/tmp" XDG_CACHE_HOME="$ROOT/data/cache" XDG_DATA_HOME="$ROOT/data"
ulimit -c 0
exec "$ROOT/bin/xboard-node" -c "$ROOT/config.yml"
START
        chmod 700 "$ROOT/start.sh"
        start_node
        printf '%s' "$REVISION" > "$ROOT/.revision"
        echo 'SM:restarted=1'
    else echo 'SM:restarted=0'; fi
    printf '%s' "${INSTANCE:-$OWNER}" > "$ROOT/.instance"
    metrics
    ;;
remove)
    if [ ! -d "$ROOT" ]; then exit 0; fi
    locked
    stop_node
    cd /
    rm -rf "$ROOT"
    ;;
release)
    if [ -f "$ROOT/.lock/nonce" ] && [ "$(cat "$ROOT/.lock/nonce")" = "$NONCE" ]; then rm -rf "$ROOT/.lock"; fi
    ;;
*) exit 1;;
esac
