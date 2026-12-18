#!/bin/sh
# Синхронизация очереди учебных текстов: площадка-источник -> площадка-приёмник.
#
# Сценарий выполняет один цикл:
#   1) в контейнере с PHP формируется дельта (только новые тексты);
#   2) дельта копируется на приёмник по SSH и импортируется в базу;
#   3) обновлённый список хешей очереди забирается обратно, чтобы следующие
#      циклы не переносили одни и те же тексты.
#
# Требования: docker, ssh/scp, ключ доступа к серверу-приёмнику,
#              развёрнутые скрипты server/sync/ на обеих сторонах.
#
# Настройки берутся из переменных окружения или из файла sync.env рядом
# со скриптом (файл не публикуется — см. .gitignore):
#
#   TOTDICT_SYNC_KEY   путь к приватному ключу SSH
#   TOTDICT_PROD_HOST  сервер-приёмник
#   TOTDICT_PROD_USER  пользователь SSH на приёмнике
#   TOTDICT_PROD_DIR   каталог серверной части на приёмнике
#   TOTDICT_PROD_PHP   интерпретатор PHP на приёмнике (по умолчанию php)
#   TOTDICT_PROD_TMP   временный файл дельты на приёмнике
#   TOTDICT_SYNC_LOG   журнал
#
# Запуск вручную:  sh /путь/к/sync-to-prod.sh
# Запуск по крону: 5,25,45 * * * * /путь/к/sync-to-prod.sh

set -eu

PRODUCT_DIR="${TOTDICT_PRODUCT_DIR:-/home/mb/webserver/html/totdict}"
SYNC_DIR="$PRODUCT_DIR/sync"
DELTA_DIR="$SYNC_DIR/delta"
CONTAINER="${TOTDICT_CONTAINER:-php_app}"
CONTAINER_PRODUCT="${TOTDICT_CONTAINER_PRODUCT:-/usr/share/nginx/html/totdict}"

# Локальные настройки (не публикуются).
if [ -f "$SYNC_DIR/sync.env" ]; then
    . "$SYNC_DIR/sync.env"
fi

KEY="${TOTDICT_SYNC_KEY:-$HOME/.ssh/totdict_prod}"
PROD_HOST="${TOTDICT_PROD_HOST:-}"
PROD_USER="${TOTDICT_PROD_USER:-}"
PROD_DIR="${TOTDICT_PROD_DIR:-}"
PROD_PHP="${TOTDICT_PROD_PHP:-php}"
PROD_TMP="${TOTDICT_PROD_TMP:-/tmp/totdict-delta.tsv}"
LOG="${TOTDICT_SYNC_LOG:-$HOME/totdict-sync.log}"

if [ -z "$PROD_HOST" ] || [ -z "$PROD_USER" ] || [ -z "$PROD_DIR" ]; then
    echo "Задайте TOTDICT_PROD_HOST, TOTDICT_PROD_USER и TOTDICT_PROD_DIR" >&2
    echo "(например, в файле $SYNC_DIR/sync.env)" >&2
    exit 2
fi

mkdir -p "$DELTA_DIR"
exec >>"$LOG" 2>&1
echo "=== $(date '+%F %T') синхронизация очереди -> $PROD_HOST ==="

# 1. дельта
docker exec "$CONTAINER" php "$CONTAINER_PRODUCT/sync/export_queue.php" \
    --out="$CONTAINER_PRODUCT/sync/delta"

if [ ! -s "$DELTA_DIR/delta.tsv" ]; then
    echo "новых текстов нет — перенос не требуется"
    exit 0
fi

SSH_OPTS="-i $KEY -o StrictHostKeyChecking=accept-new -o BatchMode=yes"

# 2. перенос и импорт на приёмнике
# shellcheck disable=SC2086
scp $SSH_OPTS "$DELTA_DIR/delta.tsv" "$PROD_USER@$PROD_HOST:$PROD_TMP"

# shellcheck disable=SC2086
ssh $SSH_OPTS "$PROD_USER@$PROD_HOST" \
    "$PROD_PHP $PROD_DIR/sync/import_queue.php --file=$PROD_TMP --hashes=$PROD_DIR/sync/prod_hashes.txt"

# 3. обратно забираем хеши очереди приёмника
# shellcheck disable=SC2086
scp $SSH_OPTS "$PROD_USER@$PROD_HOST:$PROD_DIR/sync/prod_hashes.txt" "$SYNC_DIR/prod_hashes.txt"

# 4. уборка временного файла на приёмнике
# shellcheck disable=SC2086
ssh $SSH_OPTS "$PROD_USER@$PROD_HOST" "rm -f $PROD_TMP"

echo "=== $(date '+%F %T') синхронизация завершена ==="
