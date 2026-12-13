#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
umask 077
fail() { echo "Ошибка: $*" >&2; exit 1; }
action=${1:?}
mkdir -p .production
exec 9>.production/lock
flock -n 9 || fail 'Другая операция ещё выполняется'
settings=.env.production
if [[ $action == prod-init ]]; then
    [[ ! -e $settings ]] || fail "$settings уже существует"
    tmp=$(mktemp .production/env.XXXXXX)
    sed -e "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|" \
        -e "s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 32)/" \
        -e "s/^MYSQL_ROOT_PASSWORD=$/MYSQL_ROOT_PASSWORD=$(openssl rand -hex 32)/" \
        .env.production.example > "$tmp"
    mv "$tmp" "$settings"
    echo "Укажите APP_DOMAIN и параметры интеграций в $settings"
    exit
fi
require_docker() {
    command -v docker >/dev/null || fail 'Docker не найден в PATH. Проверьте command -v docker или установите Docker Engine и Compose по инструкции production/README.md'
    docker compose version >/dev/null 2>&1 || fail 'Нет рабочего плагина Docker Compose. Проверьте docker compose version и раздел подготовки в production/README.md'
}
finish_backup() {
    (cd "$1" && gzip -t db.sql.gz && tar -tzf files.tar.gz >/dev/null &&
        sha256sum db.sql.gz files.tar.gz key.sha256 > SHA256SUMS)
    echo "Копия сохранена в $1"
}
if [[ $action == export-local ]]; then
    require_docker
    grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' .env || fail 'Проверьте локальный APP_KEY'
    dir=backups/local-$(date -u +%Y%m%dT%H%M%SZ)
    mkdir -p backups
    mkdir "$dir"
    docker compose -f docker-compose.yaml exec -T db sh -ec '
        export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
        exec mysqldump -uroot --no-tablespaces --single-transaction --quick --hex-blob --set-gtid-purged=OFF "$MYSQL_DATABASE"
    ' | gzip > "$dir/db.sql.gz"
    tar -C storage/app -czf "$dir/files.tar.gz" .
    grep '^APP_KEY=' .env | sha256sum | cut -d' ' -f1 > "$dir/key.sha256"
    finish_backup "$dir"
    exit
fi
[[ -f $settings ]] || fail 'Сначала выполните make prod-init'
domain=$(sed -n 's/^APP_DOMAIN=//p' "$settings")
[[ $domain =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail 'APP_DOMAIN должен содержать домен без схемы и пути'
grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' "$settings" || fail 'Проверьте APP_KEY'
unset APP_DOMAIN APP_KEY MYSQL_ROOT_PASSWORD DB_PASSWORD COMPOSE_PROFILES
RELEASE=$(git rev-parse --short=12 HEAD)
export RELEASE
dc() {
    docker compose -p vpn-production --env-file "$settings" -f docker-compose.prod.yaml "$@"
}
require_docker
dc config -q
check_https() {
    curl -fsS --retry 12 --retry-delay 5 --retry-all-errors --max-time 8 \
        -o /dev/null -w '%{http_code}' "https://$domain/up" | grep -qx 200 || fail "Проверьте DNS, порты и логи Caddy для $domain"
    echo "HTTPS OK https://$domain/up"
}
db() {
    dc exec -T db sh -ec 'export MYSQL_PWD="$MYSQL_PASSWORD"; exec "$@"' sh "$@"
}
fingerprint() {
    grep '^APP_KEY=' "$settings" | sha256sum | cut -d' ' -f1
}
snapshot() {
    local dir
    mkdir -p backups
    dir=backups/$(date -u +%Y%m%dT%H%M%SZ)
    mkdir "$dir"
    db mysqldump -u vpn --no-tablespaces --single-transaction --quick --hex-blob --set-gtid-purged=OFF vpn | gzip > "$dir/db.sql.gz"
    dc run --rm --no-deps -T php tar -C storage/app -czf - . > "$dir/files.tar.gz"
    fingerprint > "$dir/key.sha256"
    finish_backup "$dir"
}
if [[ -f .production/key.sha256 ]]; then
    [[ $(fingerprint) == "$(cat .production/key.sha256)" ]] || fail 'APP_KEY изменился после первого запуска'
fi
case "$action" in
    prod-check) echo "Конфигурация Compose для $domain проверена"; exit 0 ;;
    prod-status) dc ps -a; exit ;;
    prod-logs) flock -u 9; dc logs --tail 100 -f; exit ;;
    prod-admin) dc exec php php artisan make:user; exit ;;
    prod-restart) dc restart; check_https; exit ;;
    ssl-check) check_https; exit ;;
    update)
        [[ -z $(git status --porcelain) ]] || fail 'Рабочая копия содержит изменения'
        git pull --ff-only
        flock -u 9
        exec bash scripts/production.sh deploy ;;
    backup)
        dc exec -T php true
        dc stop scheduler queue nginx php
        trap 'dc start php nginx queue scheduler' EXIT
        snapshot
        exit ;;
    restore)
        dir=${BACKUP:?make restore BACKUP=backups/ID}
        (cd "$dir" && sha256sum -c SHA256SUMS && gzip -t db.sql.gz && tar -tzf files.tar.gz >/dev/null)
        [[ $(fingerprint) == "$(cat "$dir/key.sha256")" ]] || fail 'Нужен исходный APP_KEY' ;;
    deploy) ;;
    *) fail 'Неизвестная команда' ;;
esac
dc build php nginx
dc run --rm --no-deps -T caddy caddy validate --config /etc/caddy/Caddyfile
dc up -d --wait db
tables=$(db mysql -u vpn -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='vpn'")
[[ $tables =~ ^[0-9]+$ ]] || fail 'Не удалось проверить базу'
if [[ $action == restore ]]; then
    [[ $tables == 0 ]] || fail 'Восстановление разрешено только в пустую базу'
    dc run --rm --no-deps -T php sh -ec 'test -z "$(find storage/app -mindepth 1 ! -type d -print -quit)"' || fail 'Хранилище не пусто'
    gzip -dc "$dir/db.sql.gz" | db mysql -u vpn vpn
    dc run --rm --no-deps -T php tar -C storage/app -xzf - < "$dir/files.tar.gz"
elif [[ $tables != 0 ]]; then
    dc stop scheduler queue nginx php
    trap 'dc start php nginx queue scheduler' EXIT
    snapshot
    trap - EXIT
fi
fingerprint > .production/key.sha256
dc run --rm --no-deps -T php php artisan migrate --force
dc up -d --no-build --force-recreate --no-deps php
dc up -d --no-build --force-recreate --no-deps nginx queue scheduler
dc up -d --no-build --force-recreate --no-deps caddy
dc exec -T php php artisan migrate:status
dc exec -T php test -s storage/app/public/images/familivpn.png || echo 'Внимание: нет изображения familivpn.png для Telegram' >&2
check_https
