<?php
declare(strict_types=1);

/**
 * Пример файла конфигурации базы данных.
 *
 * Скопируйте его рядом с серверной частью под именем db-config.local.php,
 * заполните значения и НЕ добавляйте этот заполненный файл в систему
 * контроля версий (файл исключён в .gitignore).
 *
 * Файл читает queue.php. Путь к нему можно задать переменной окружения
 * TOTDICT_DB_CONFIG_FILE (рекомендуется: файл лежит вне публичной папки).
 */

// Защита от прямой загрузки по HTTP: при веб-запросе файл ничего не выводит.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

return [
    'DB_HOST' => 'localhost',
    'DB_NAME' => 'totdict',
    'DB_USER' => 'totdict_user',
    'DB_PASSWORD' => 'replace_me',

    // Адрес, на который уходят обращения из формы обратной связи
    // (корпоративный адрес АО «ВОЛ-ОПТИКА-ПРО»).
    'EMAIL_ADMIN' => 'mbarinov@voloptika.ru',
];
