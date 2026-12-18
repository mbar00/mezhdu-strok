<?php
declare(strict_types=1);

/**
 * Импорт дельты очереди учебных текстов в локальную базу.
 *
 * Запуск (CLI):
 *   php import_queue.php --file=delta.tsv [--hashes=FILE] [--dry-run]
 *
 *   --file=FILE    файл дельты, созданный export_queue.php (delta.tsv);
 *   --hashes=FILE  файл, в который записываются MD5-хеши всех текстов очереди
 *                  (по умолчанию prod_hashes.txt рядом со скриптом) — его можно
 *                  забрать на стороне источника, чтобы не переносить дубли;
 *   --dry-run      ничего не записывать, только показать статистику.
 *
 * Дубликаты определяются по MD5 текста: уже имеющиеся в очереди строки
 * пропускаются. Жанры сопоставляются по названию; отсутствующий жанр
 * добавляется автоматически.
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

$root = syncFindRoot();
require_once $root . '/queue.php';

$file = syncOption('file');
$hashesOnly = syncHasFlag('hashes-only');
$hashesFile = syncOption('hashes', $root . '/sync/prod_hashes.txt') ?: $root . '/sync/prod_hashes.txt';

if ($hashesOnly) {
    $database = queueConnection();
    $hashes = [];
    foreach ($database->query('SELECT MD5(text) AS h FROM td_text_queue')->fetchAll(PDO::FETCH_COLUMN) as $hash) {
        $hashes[] = (string) $hash;
    }
    sort($hashes);
    $dir = dirname($hashesFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    file_put_contents($hashesFile, implode("\n", $hashes) . "\n");
    echo 'Хеши очереди записаны: ' . $hashesFile . ' (строк: ' . count($hashes) . ")\n";
    exit(0);
}

if ($file === null || $file === '') {
    fwrite(STDERR, "Укажите файл дельты: --file=delta.tsv\n");
    exit(2);
}
if (!is_file($file)) {
    fwrite(STDERR, "Файл не найден: {$file}\n");
    exit(2);
}
$dryRun = syncHasFlag('dry-run');

$database = queueConnection();

// Хеши уже имеющихся текстов.
$existing = [];
foreach ($database->query('SELECT MD5(text) AS h FROM td_text_queue')->fetchAll(PDO::FETCH_COLUMN) as $hash) {
    $existing[(string) $hash] = true;
}
$before = count($existing);

// Справочник жанров: название -> id.
$genres = [];
foreach ($database->query('SELECT id, text FROM td_genres')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $genres[(string) $row['text']] = (int) $row['id'];
}

$insert = $database->prepare(
    'INSERT INTO td_text_queue (genre_id, text, rules_json)
     VALUES (:genre_id, :text, :rules_json)'
);
$insertGenre = $database->prepare('INSERT IGNORE INTO td_genres (id, text) VALUES (:id, :text)');

$imported = 0;
$duplicates = 0;
$unknownGenre = 0;
$invalid = 0;

$database->beginTransaction();
try {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) < 4) {
            $invalid++;
            continue;
        }
        [$id, $genreB64, $textB64, $rulesB64] = $parts;
        $genre = (string) base64_decode($genreB64, true);
        $text = (string) base64_decode($textB64, true);
        $rules = (string) base64_decode($rulesB64, true);
        if ($text === '' || $rules === '') {
            $invalid++;
            continue;
        }
        $hash = md5($text);
        if (isset($existing[$hash])) {
            $duplicates++;
            continue;
        }
        $genreId = $genres[$genre] ?? null;
        if ($genreId === null) {
            if ($genre === '') {
                $unknownGenre++;
                continue;
            }
            $genreId = (int) $id;
            if (!$dryRun) {
                $insertGenre->execute(['id' => $genreId, 'text' => $genre]);
                $genres[$genre] = $genreId;
            }
        }
        if (!$dryRun) {
            $insert->execute([
                'genre_id' => $genreId,
                'text' => $text,
                'rules_json' => $rules,
            ]);
        }
        $existing[$hash] = true;
        $imported++;
    }
    if (!$dryRun) {
        $database->commit();
    }
} catch (Throwable $error) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    fwrite(STDERR, 'Ошибка импорта: ' . get_class($error) . ': ' . $error->getMessage() . "\n");
    exit(1);
}

if (!$dryRun && $hashesFile !== '') {
    $dir = dirname($hashesFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $hashes = [];
    foreach ($database->query('SELECT MD5(text) AS h FROM td_text_queue')->fetchAll(PDO::FETCH_COLUMN) as $hash) {
        $hashes[] = (string) $hash;
    }
    sort($hashes);
    file_put_contents($hashesFile, implode("\n", $hashes) . "\n");
}

echo ($dryRun ? "[ dry-run ] " : '') . "Импортировано: {$imported}\n";
echo "Пропущено дубликатов: {$duplicates}\n";
echo "Неизвестный жанр: {$unknownGenre}\n";
echo "Некорректных строк: {$invalid}\n";
echo "Было текстов в очереди: {$before}\n";
echo 'Стало текстов в очереди: ' . $database->query('SELECT COUNT(*) FROM td_text_queue')->fetchColumn() . "\n";
if (!$dryRun && $hashesFile !== '') {
    echo "Хеши очереди записаны: {$hashesFile}\n";
}
