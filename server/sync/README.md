# Синхронизация очереди учебных текстов

Очередь текстов живёт в базе MySQL. В песочнице она наполняется автоматически
(задание cron запускает генератор), а на продакшне её нужно поддерживать
в актуальном состоянии. Прямое подключение к MySQL продакшна с песочницы
закрыто, поэтому перенос выполняется файлом дельты.

## Состав

| Файл | Где запускается | Назначение |
|---|---|---|
| `export_queue.php` | сторона-источник (песочница) | выгружает новые тексты в `delta.tsv` и `delta.sql` |
| `import_queue.php` | сторона-приёмник (продакшн) | импортирует дельту, пропуская дубликаты по MD5 текста |
| `sync-to-prod.sh` | сторона-источник (песочница) | полный цикл: экспорт → передача по SSH → импорт → обратная загрузка хешей |

## Разовое перенос всей очереди

```bash
# 1. на песочнице: выгрузить всё, кроме уже перенесённого
docker exec php_app php /usr/share/nginx/html/totdict/sync/export_queue.php --all

# 2. скопировать delta.tsv на продакшн
scp /home/mb/webserver/html/totdict/sync/delta/delta.tsv user@server.example.com:/home/user/totdict-delta.tsv

# 3. на продакшне: импортировать (дубликаты будут пропущены)
php83 /home/user/site/server/sync/import_queue.php \
    --file=/home/user/totdict-delta.tsv \
    --hashes=/home/user/site/server/sync/prod_hashes.txt
```

Скрипт `sync-to-prod.sh` выполняет те же шаги автоматически — при первом
переносе достаточно запустить его один раз вручную:

```bash
sh /home/mb/webserver/html/totdict/sync/sync-to-prod.sh
```

Проверить результат без записи:

```bash
php83 .../import_queue.php --file=delta.tsv --dry-run
```

## Ручной импорт через phpMyAdmin

Если нет доступа к консоли, используйте `delta.sql` из каталога дельты:
файл содержит готовые `INSERT`-выражения (жанры добавляются через
`INSERT IGNORE`). Импортируйте его в базу данных через phpMyAdmin.

## Автоматическая синхронизация

На песочнице нужен ключ доступа к продакшну:

```bash
ssh-keygen -t ed25519 -N '' -f ~/.ssh/totdict_prod -C 'totdict-sync'
# публичный ключ добавляется в ~/.ssh/authorized_keys на сервере продакшна
```

Настройки приёмника задаются переменными окружения либо файлом
`sync.env` рядом со скриптом (файл не публикуется — см. `.gitignore`):

```bash
# sync.env
TOTDICT_SYNC_KEY="$HOME/.ssh/totdict_prod"
TOTDICT_PROD_HOST="server.example.com"
TOTDICT_PROD_USER="user"
TOTDICT_PROD_DIR="/home/user/site/server"
TOTDICT_PROD_PHP="/usr/bin/php83"
TOTDICT_PROD_TMP="/home/user/totdict-delta.tsv"
TOTDICT_SYNC_LOG="$HOME/totdict-sync.log"
```

Задание cron на песочнице:

```
5,25,45 * * * * /home/mb/webserver/html/totdict/sync/sync-to-prod.sh
```

Журнал: `/home/mb/totdict-sync.log`.

Скрипт идемпотентен: дубликаты отсекаются по MD5 текста, а список хешей
очереди продакшна возвращается на песочницу после каждого цикла.

### Что происходит в цикле

1. `export_queue.php` выгружает только новые тексты: сверяется с файлом
   `sync/prod_hashes.txt` (список хешей продакшна) и с состоянием
   `sync/export_state.json` (последний выгруженный `id`).
2. `delta.tsv` копируется на продакшн по SSH и импортируется
   `import_queue.php` — дубликаты по MD5 пропускаются, жанры
   сопоставляются по названию.
3. Обновлённый `prod_hashes.txt` забирается обратно, временный файл на
   продакшне удаляется.

Если новых текстов нет, цикл завершается без передачи файла.

### Проверка

```bash
tail -20 /home/mb/totdict-sync.log
# состояние очереди на продакшне
php83 /home/user/site/server/sync/import_queue.php --hashes-only
```

## Настройки

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `TOTDICT_SYNC_KEY` | `~/.ssh/totdict_prod` | ключ SSH |
| `TOTDICT_PROD_HOST` | — (обязательно) | сервер-приёмник |
| `TOTDICT_PROD_USER` | — (обязательно) | пользователь SSH |
| `TOTDICT_PROD_DIR` | — (обязательно) | каталог серверной части на приёмнике |
| `TOTDICT_PROD_PHP` | `php` | интерпретатор PHP на приёмнике |
| `TOTDICT_PROD_TMP` | `/tmp/totdict-delta.tsv` | временный файл дельты на приёмнике |
| `TOTDICT_SYNC_LOG` | `~/totdict-sync.log` | журнал |
| `TOTDICT_PRODUCT_DIR` | `/home/mb/webserver/html/totdict` | каталог продукта на источнике |
| `TOTDICT_CONTAINER` | `php_app` | контейнер с PHP на источнике |
| `TOTDICT_CONTAINER_PRODUCT` | `/usr/share/nginx/html/totdict` | путь к продукту внутри контейнера |

Те же значения можно задать в файле `sync.env` рядом со скриптом.
