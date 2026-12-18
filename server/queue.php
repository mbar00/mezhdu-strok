<?php
declare(strict_types=1);

require_once __DIR__ . '/generation.php';

const TEXT_QUEUE_CAPACITY = 1000;
const TEXT_QUEUE_RESERVATION_SECONDS = 86400;

function queueDatabaseConfig(): array
{
    $path = trim((string) (getenv('TOTDICT_DB_CONFIG_FILE') ?: ''));
    if ($path === '' && is_file(__DIR__ . '/db-config.local.php')) {
        $path = __DIR__ . '/db-config.local.php';
    }
    $fileConfig = [];
    if ($path !== '') {
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved)) {
            throw new GenerationFailure('configuration_error', 'Файл настроек БД не найден. Проверьте TOTDICT_DB_CONFIG_FILE.', 503);
        }
        $loaded = require $resolved;
        if (!is_array($loaded)) {
            throw new GenerationFailure('configuration_error', 'Файл настроек БД должен возвращать массив.', 503);
        }
        $fileConfig = $loaded;
    }
    $pick = static function (string $key) use ($fileConfig) {
        if (isset($fileConfig[$key]) && $fileConfig[$key] !== '') {
            return $fileConfig[$key];
        }
        $env = getenv($key);
        $env = trim(is_string($env) ? $env : '');
        return $env !== '' ? $env : null;
    };
    return [
        'host' => (string) ($pick('DB_HOST') ?? 'db'),
        'name' => (string) ($pick('DB_NAME') ?? 'my_database'),
        'user' => (string) ($pick('DB_USER') ?? ''),
        'password' => $pick('DB_PASSWORD'),
    ];
}

function queueConnection(): PDO
{
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
        throw new GenerationFailure('database_unavailable', 'В PHP не установлен драйвер pdo_mysql. Пересоберите PHP-образ.', 503);
    }
    $config = queueDatabaseConfig();
    $host = $config['host'];
    $name = $config['name'];
    $user = $config['user'];
    $password = $config['password'];
    if ($user === '' || !is_string($password) || preg_match('/[;\x00-\x20]/', $host . $name)) {
        throw new GenerationFailure('database_unavailable', 'Настройте DB_HOST, DB_NAME, DB_USER и DB_PASSWORD в файле настроек БД или окружении.', 503);
    }
    try {
        $database = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        // Некоторые хостинги игнорируют charset в DSN: MySQL отдаёт текст в
        // кодировке сервера (cp1251) и JSON-экодирование падает с JsonException.
        try {
            $database->exec('SET NAMES utf8mb4');
        } catch (PDOException $error) {
            $database->exec('SET NAMES utf8');
        }
        return $database;
    } catch (PDOException $error) {
        throw new GenerationFailure('database_unavailable', 'Не удалось подключиться к MySQL. Проверьте настройки PHP-сервиса.', 503);
    }
}

function queueCount(PDO $database): int
{
    $database->exec('DELETE FROM td_text_reservations WHERE expires_at <= UTC_TIMESTAMP(6)');
    return (int) $database->query(
        'SELECT COUNT(q.id) FROM td_text_queue q
         LEFT JOIN td_text_reservations r ON r.queue_id = q.id
         WHERE r.queue_id IS NULL'
    )->fetchColumn();
}

function queueTotalCount(PDO $database): int
{
    return (int) $database->query('SELECT COUNT(*) FROM td_text_queue')->fetchColumn();
}

function queueTake(PDO $database): ?array
{
    $database->exec('DELETE FROM td_text_reservations WHERE expires_at <= UTC_TIMESTAMP(6)');
    $discarded = 0;
    while ($discarded < 10) {
        $row = $database->query(
            'SELECT q.id, q.genre_id, q.text, q.rules_json
             FROM td_text_queue q
             LEFT JOIN td_text_reservations r ON r.queue_id = q.id
             WHERE r.queue_id IS NULL
             ORDER BY q.id LIMIT 1'
        )->fetch();
        if (!$row) {
            return null;
        }
        try {
            $metadata = json_decode($row['rules_json'], true, 32, JSON_THROW_ON_ERROR);
            $story = validateStory(['title' => $metadata['title'] ?? null, 'text' => $row['text'], 'rules' => $metadata['rules'] ?? null], QUEUE_STORY_MAX_LENGTH);
            $genre = $database->prepare('SELECT text FROM td_genres WHERE id = ?');
            $genre->execute([$row['genre_id']]);
            $genreText = $genre->fetchColumn();
            if ($genreText === false) {
                throw new GenerationFailure('invalid_story', 'Жанр записи отсутствует в справочнике.');
            }
        } catch (GenerationFailure | JsonException $error) {
            generationErrorLog('Totdict: discarded corrupted queue row id=' . $row['id']
                . ' (' . (method_exists($error, 'getPublicCode') ? $error->getPublicCode() : get_class($error)) . ')');
            $database->prepare('DELETE FROM td_text_queue WHERE id = ?')->execute([$row['id']]);
            $discarded++;
            continue;
        }

        $token = bin2hex(random_bytes(32));
        $database->beginTransaction();
        try {
            $reserve = $database->prepare(
                'INSERT IGNORE INTO td_text_reservations (queue_id, token, expires_at)
                 VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND))'
            );
            $reserve->execute([$row['id'], $token, TEXT_QUEUE_RESERVATION_SECONDS]);
            if ($reserve->rowCount() !== 1) {
                $database->rollBack();
                continue;
            }
            $story['genre'] = $genreText;
            $story['source'] = 'queue';
            $story['queue_id'] = (int) $row['id'];
            $story['queue_token'] = $token;
            $available = queueCount($database);
            $database->commit();
            return ['story' => $story, 'available' => $available];
        } catch (Throwable $error) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $error;
        }
    }
    throw new GenerationFailure('queue_corrupted', 'Первые 10 записей очереди повреждены. Проверьте генератор и журнал PHP.', 503);
}

function queueComplete(PDO $database, int $queueId, string $token): array
{
    $database->beginTransaction();
    try {
        $database->exec('DELETE FROM td_text_reservations WHERE expires_at <= UTC_TIMESTAMP(6)');
        $reservation = $database->prepare(
            'SELECT queue_id FROM td_text_reservations WHERE queue_id = ? AND token = ? FOR UPDATE'
        );
        $reservation->execute([$queueId, $token]);
        if ($reservation->fetchColumn() === false) {
            $queued = $database->prepare('SELECT id FROM td_text_queue WHERE id = ?');
            $queued->execute([$queueId]);
            $missing = $queued->fetchColumn() === false;
            $database->commit();
            return ['status' => $missing ? 'missing' : 'not_reserved'];
        }
        $delete = $database->prepare('DELETE FROM td_text_queue WHERE id = ?');
        $delete->execute([$queueId]);
        $database->commit();
        return ['status' => 'removed', 'available' => queueCount($database)];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

function queueProduce(PDO $database, callable $generate): array
{
    $name = 'td-producer-' . substr(hash('sha256', (string) $database->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $lock = $database->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$name]);
    if ((int) $lock->fetchColumn() !== 1) return ['status' => 'busy'];
    try {
        $count = queueTotalCount($database);
        if ($count >= TEXT_QUEUE_CAPACITY) return ['status' => 'full', 'available' => $count];
        $genre = $database->query('SELECT id, text FROM td_genres ORDER BY RAND() LIMIT 1')->fetch();
        if (!$genre) throw new GenerationFailure('no_genres', 'Справочник жанров пуст. Импортируйте schema.sql.', 503);
        $story = validateStory($generate($genre['text']));
        $insert = $database->prepare('INSERT INTO td_text_queue (genre_id, text, rules_json) VALUES (?, ?, ?)');
        $insert->execute([$genre['id'], $story['text'], json_encode([
            'title' => $story['title'], 'rules' => $story['rules'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        return ['status' => 'created', 'id' => $database->lastInsertId(), 'genre' => $genre['text'], 'available' => queueCount($database)];
    } finally {
        $release = $database->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$name]);
    }
}
