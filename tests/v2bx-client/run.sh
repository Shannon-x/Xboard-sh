#!/usr/bin/env bash
# 起一个真的面板，用 Go 版 V2bX 自己的面板客户端去拉配置、拉用户、报流量、报在线设备，
# 再把 V2bX 读到的东西和 expected.json 逐字比对，并核对库里记下的流量。说明见 README.md。
#
#   tests/v2bx-client/run.sh            核对
#   UPDATE_EXPECTED=1 tests/v2bx-client/run.sh   有意改了下发内容时，重写 expected.json
#
# 数据库：没设 DB_CONNECTION 时用临时的 sqlite 文件；设了（CI 里是 MySQL）就用它，库必须是空的。
# Redis：没设 REDIS_PORT 时自己起一个临时的；设了就用它，键都带本次运行独有的前缀。
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
work=$(mktemp -d)
pids=()
cleanup() {
    for pid in "${pids[@]}"; do
        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    done
    rm -rf "$work"
}
trap cleanup EXIT

free_port() {
    php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];'
}
listening() {
    php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1], $e, $m, 1) ? 0 : 1);' "$1"
}
wait_for() {
    for _ in $(seq 100); do
        if listening "$1"; then return 0; fi
        sleep 0.1
    done
    echo "$2 did not start; its log:" >&2
    cat "$3" >&2
    return 1
}

export APP_ENV=local APP_DEBUG=false APP_URL=http://127.0.0.1
export APP_KEY='base64:eGJvYXJkLXBocHVuaXQta3hib2FyZC1waHB1bml0LWs='
export LOG_CHANNEL=stderr MAIL_DRIVER=array SESSION_DRIVER=array
# 上报在请求里直接入账，不另起队列进程；缓存和在线设备用真的 Redis，和线上一样
export QUEUE_CONNECTION=sync CACHE_DRIVER=redis
export REDIS_PREFIX="v2bx_contract_$$_" CACHE_PREFIX="v2bx_contract_$$"

if [ -z "${DB_CONNECTION:-}" ]; then
    export DB_CONNECTION=sqlite
    touch "$work/panel.sqlite"
    # config/database.php 把 sqlite 的路径接在项目目录后面，所以给相对路径
    DB_DATABASE=$(realpath --relative-to="$root" "$work/panel.sqlite")
    export DB_DATABASE
fi

if [ -z "${REDIS_PORT:-}" ]; then
    REDIS_PORT=$(free_port)
    export REDIS_HOST=127.0.0.1 REDIS_PORT
    redis-server --port "$REDIS_PORT" --bind 127.0.0.1 --save '' --appendonly no --dir "$work" >"$work/redis.log" 2>&1 &
    pids+=($!)
    wait_for "$REDIS_PORT" redis-server "$work/redis.log"
fi

cd "$root"
php artisan migrate --force >"$work/migrate.log" 2>&1 || { cat "$work/migrate.log" >&2; exit 1; }
seeded=$(php "$here/panel.php" seed)
token=$(php -r 'echo json_decode($argv[1], true)["token"];' "$seeded")

port=$(free_port)
# --no-reload：让上面这些环境变量原样传给处理请求的进程
PHP_CLI_SERVER_WORKERS=4 php artisan serve --no-reload --host 127.0.0.1 --port "$port" >"$work/panel.log" 2>&1 &
pids+=($!)
wait_for "$port" 'The panel' "$work/panel.log"

(cd "$here" && CGO_ENABLED=0 GOEXPERIMENT=jsonv2 go build -mod=readonly -o "$work/v2bx-client" .)
if ! "$work/v2bx-client" -panel "http://127.0.0.1:$port" -token "$token" >"$work/seen.json"; then
    echo '--- the panel said:' >&2
    grep -v -E ' \.+ ~ [0-9.]+m?s$|^$' "$work/panel.log" | tail -n 40 >&2 || true
    exit 1
fi

if [ -n "${UPDATE_EXPECTED:-}" ]; then
    cp "$work/seen.json" "$here/expected.json"
    echo "expected.json rewritten; review its diff before committing."
elif ! diff -u "$here/expected.json" "$work/seen.json"; then
    echo >&2
    echo 'V2bX no longer reads what it used to from this panel (the diff above: - before, + now).' >&2
    echo 'Most nodes in service are V2bX. If the change is meant and safe for them, run' >&2
    echo '  UPDATE_EXPECTED=1 tests/v2bx-client/run.sh' >&2
    echo 'and commit expected.json with it.' >&2
    exit 1
fi

php "$here/panel.php" billed
echo 'V2bX reads this panel as before, and its reports were billed.'
