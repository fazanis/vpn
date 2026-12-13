#!/usr/bin/env bash
# No daemon or real credentials needed.
set -euo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
cp -r production scripts .env.production.example docker-compose.prod.yaml makefile "$tmp"
export GIT_DIR="$(git rev-parse --absolute-git-dir)"
cd "$tmp"
make prod-init
[[ $(stat -c %a .env.production) == 600 ]]
reject() {
    if "$@" >error.log 2>&1; then echo "Unexpected success: $*" >&2; exit 1; fi
    grep -q "$expected" error.log
}
expected='уже существует' reject make prod-init
expected='APP_DOMAIN' reject make prod-check
sed -i 's|^APP_DOMAIN=.*|APP_DOMAIN=https://bad.example|' .env.production
expected='APP_DOMAIN' reject make prod-check
sed -i 's/^APP_DOMAIN=.*/APP_DOMAIN=vpn.example.org/' .env.production
mkdir bin
for tool in bash dirname mkdir flock sed grep git; do
    ln -s "$(command -v "$tool")" "bin/$tool"
done
expected='Docker не найден' reject env PATH="$tmp/bin" bash scripts/production.sh prod-check
ln -s /bin/false bin/docker
expected='плагина Docker Compose' reject env PATH="$tmp/bin" bash scripts/production.sh prod-check
make prod-check
unset APP_DOMAIN APP_KEY MYSQL_ROOT_PASSWORD DB_PASSWORD
docker compose --env-file .env.production -f docker-compose.prod.yaml config --format json | python3 -c '
import json,sys
s=json.load(sys.stdin)["services"]
assert {k for k,v in s.items() if v.get("ports")} == {"caddy"}
assert {str(p["published"]) for p in s["caddy"]["ports"]} == {"80","443"}
for k in ["php","scheduler","queue"]:
    env=s[k]["environment"]
    assert env["APP_URL"]=="https://vpn.example.org"
    assert env["APP_DEBUG"]=="false" and not env["MYSQL_ROOT_PASSWORD"]
    assert env["DB_PASSWORD"]==s["db"]["environment"]["MYSQL_PASSWORD"]
    assert int(env["DB_QUEUE_RETRY_AFTER"])>1200
'
mkdir sample
(cd sample && echo stub | gzip >db.sql.gz && tar czf files.tar.gz -T /dev/null &&
 echo wrong >key.sha256 && sha256sum db.sql.gz files.tar.gz key.sha256 >SHA256SUMS)
expected='APP_KEY' reject make restore BACKUP=sample
echo corrupt >>sample/db.sql.gz
expected='db.sql.gz' reject make restore BACKUP=sample
echo 'Production config checks passed'
