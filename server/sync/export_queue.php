<?php
declare(strict_types=1);

/**
 * Экспорт очереди учебных текстов из локальной базы в дельту для переноса
 * на другую установку (например, с песочницы на продакшн).
 *
 * Запуск (CLI):
 *   php export_queue.php [--all] [--out=DIR] [--known=FILE] [--state=FILE]
 *
 *   --all      выгрузить всю очередь, а не только новые строки;
 *   --out=DIR  каталог для файлов дельты (по умолчанию ./delta);
 *   --known=FILE  файл с MD5-хешами текстов, уже перенесённых на цель
 *                 (по умолчанию ищется prod_hashes.txt рядом со скриптом);
 *   --state=FILE  файл состояния (последний выгруженный id),
 *                 по умолчанию ./export_state.json.
 *
 * Результат:
 *   delta.tsv — данные для import_queue.php (base64, без проблем с экранированием);
 *   delta.sql — готовый SQL для импорта через phpMyAdmin;
 *   export_state.json — состояние выгрузки.
 *
 * Требования: PHP 8.1+, расширение pdo_mysql, рядом — queue.php (серверная часть).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function syncFindRoot(): string
{
    foreach ([__DIR__, __DIR__ . '/..', __DIR__ . '/../..', __DIR__ . '/../../..'] as $dir) {
        if (is_file($dir . '/queue.php')) {
            return $dir;
        }
    }
    fwrite(STDERR, "Не найден queue.php рядом со скриптом.\n");
    exit(1);
}

function syncOption(string $name, ?string $default = null): ?string
{
    global $argv;
    $prefix = '--' . $name . '=';
    foreach ($argv as $argument) {
        if (str_starts_with($argument, $prefix)) {
            return substr($argument, strlen($prefix));
        }
        if ($argument === '--' . $name) {
            return '';
        }
    }
    return $default;
}

function syncHasFlag(string $name): bool
{
    global $argv;
    foreach ($argv as $argument) {
        if ($argument === '--' . $name) {
            return true;
        }
    }
    return false;
}

function syncSqlString(string $value): string
{
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace("'", "''", $value);
    $value = str_replace(["\n", "\r", "\0"], ['\\n', '\\r', '\\0'], $value);
    return "'" . $value . "'";
}

$root = syncFindRoot();
require_once $root . '/queue.php';

$outDir = syncOption('out', $root . '/sync/delta') ?: $root . '/sync/delta';
$knownFile = syncOption('known', $root . '/sync/prod_hashes.txt') ?: $root . '/sync/prod_hashes.txt';
$stateFile = syncOption('state', $root . '/sync/export_state.json') ?: $root . '/sync/export_state.json';
$exportAll = syncHasFlag('all');

if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, 'Не удалось создать каталог ' . $outDir . "\n");
    exit(1);
}

$lastId = 0;
if (!$exportAll && is_file($stateFile)) {
    $state = json_decode((string) file_get_contents($stateFile), true);
    if (is_array($state) && isset($state['last_id'])) {
        $lastId = (int) $state['last_id'];
    }
}

$known = [];
if (is_file($knownFile)) {
    foreach (file($knownFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $known[$line] = true;
        }
    }
}

$database = queueConnection();
$rows = $database->query(
    'SELECT q.id, q.genre_id, g.text AS genre, q.text, q.rules_json
     FROM td_text_queue q
     LEFT JOIN td_genres g ON g.id = q.genre_id
     ORDER BY q.id'
)->fetchAll(PDO::FETCH_ASSOC);

$exported = 0;
$skippedKnown = 0;
$skippedOld = 0;
$maxId = $lastId;
$tsv = [];
$sql = ["-- Дельта очереди Totdict. Сформировано export_queue.php " . date('Y-m-d H:i:s'), 'SET NAMES utf8mb4;', ''];
$genres = [];

foreach ($rows as $row) {
    $id = (int) $row['id'];
    $text = (string) $row['text'];
    $hash = md5($text);
    if ($id <= $lastId) {
        $skippedOld++;
        continue;
    }
    if (isset($known[$hash])) {
        $skippedKnown++;
        $maxId = max($maxId, $id);
        continue;
    }
    $genre = (string) ($row['genre'] ?? '');
    $genreId = (int) $row['genre_id'];
    $rules = (string) $row['rules_json'];

    $tsv[] = implode("\t", [
        $id,
        base64_encode($genre),
        base64_encode($text),
        base64_encode($rules),
    ]);

    if ($genre !== '' && !isset($genres[$genre])) {
        $genres[$genre] = $genreId;
        $sql[] = 'INSERT IGNORE INTO td_genres (id, text) VALUES (' . $genreId . ', ' . syncSqlString($genre) . ');';
    }
    $sql[] = 'INSERT INTO td_text_queue (genre_id, text, rules_json) SELECT id, '
        . syncSqlString($text) . ', ' . syncSqlString($rules)
        . ' FROM td_genres WHERE text = ' . syncSqlString($genre) . ' LIMIT 1;';

    $exported++;
    $maxId = max($maxId, $id);
}

file_put_contents($outDir . '/delta.tsv', implode("\n", $tsv) . ($tsv ? "\n" : ''));
file_put_contents($outDir . '/delta.sql', implode("\n", $sql) . "\n");
file_put_contents($stateFile, json_encode([
    'last_id' => $maxId,
    'exported_at' => date('c'),
    'exported' => $exported,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "Экспортировано строк: {$exported}\n";
echo "Пропущено как уже перенесённые: {$skippedKnown}\n";
echo "Пропущено как старые (id <= {$lastId}): {$skippedOld}\n";
echo "Файлы: " . $outDir . "/delta.tsv, " . $outDir . "/delta.sql\n";
echo "Состояние: last_id={$maxId}\n";
