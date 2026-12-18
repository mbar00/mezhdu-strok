<?php
declare(strict_types=1);

$checkKey = 'REPLACE_WITH_YOUR_OWN_LONG_RANDOM_KEY';
if (PHP_SAPI !== 'cli' && !hash_equals($checkKey, $_GET['key'] ?? '')) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function report(string $label, mixed $value): void
{
    echo $label . ': ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}

report('PHP', PHP_VERSION);
report('SAPI', PHP_SAPI);
report('pdo_mysql', extension_loaded('pdo_mysql') ? 'loaded' : 'MISSING');
report('open_basedir', ini_get('open_basedir') ?: '(not set)');

$configuredPath = trim((string) (getenv('TOTDICT_DB_CONFIG_FILE') ?: ''));
$defaultPath = __DIR__ . '/db-config.local.php';
$selectedPath = $configuredPath !== '' ? $configuredPath : (is_file($defaultPath) ? $defaultPath : '');
report('TOTDICT_DB_CONFIG_FILE', $configuredPath !== '' ? $configuredPath : '(not set)');
report('Default config exists', is_file($defaultPath) ? 'yes' : 'no');
report('Selected config path', $selectedPath !== '' ? $selectedPath : '(none)');

$fileConfig = [];
if ($selectedPath !== '') {
    $resolved = realpath($selectedPath);
    report('Config realpath', $resolved !== false ? $resolved : '(not resolved)');
    report('Config is file', $resolved !== false && is_file($resolved) ? 'yes' : 'no');
    report('Config readable', $resolved !== false && is_readable($resolved) ? 'yes' : 'no');
    if ($resolved !== false && is_readable($resolved)) {
        try {
            $loaded = require $resolved;
            if (is_array($loaded)) {
                $fileConfig = $loaded;
                report('Config returns array', 'yes');
                report('Config keys', array_keys($loaded));
            } else {
                report('Config returns array', 'no');
            }
        } catch (Throwable $error) {
            report('Config load error', get_class($error) . ': ' . $error->getMessage());
        }
    }
}

$pick = static function (string $key) use ($fileConfig): ?string {
    if (isset($fileConfig[$key]) && $fileConfig[$key] !== '') {
        return (string) $fileConfig[$key];
    }
    $value = getenv($key);
    $value = trim(is_string($value) ? $value : '');
    return $value !== '' ? $value : null;
};

$host = $pick('DB_HOST');
$name = $pick('DB_NAME');
$user = $pick('DB_USER');
$password = $pick('DB_PASSWORD');
report('DB_HOST', $host ?? '(not set)');
report('DB_NAME', $name ?? '(not set)');
report('DB_USER', $user ?? '(not set)');
report('DB_PASSWORD', $password === null ? 'MISSING' : 'set, length=' . strlen($password));
if ($password !== null) {
    report('DB_PASSWORD edge whitespace', $password !== trim($password) ? 'DETECTED' : 'none');
    report('DB_PASSWORD control characters', preg_match('/[\x00-\x1F\x7F]/', $password) === 1 ? 'DETECTED' : 'none');
}
foreach (['DB_HOST', 'DB_NAME', 'DB_USER'] as $key) {
    $value = $pick($key);
    report($key . ' edge whitespace', $value !== null && $value !== trim($value) ? 'DETECTED' : 'none');
}

if ($host !== null && $name !== null && $user !== null && $password !== null) {
    foreach (array_unique([$host, $host === 'localhost' ? '127.0.0.1' : $host]) as $testHost) {
        try {
            $direct = new PDO("mysql:host={$testHost};dbname={$name};charset=utf8mb4", $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            report('Direct PDO ' . $testHost, 'OK, MySQL ' . $direct->query('SELECT VERSION()')->fetchColumn());
        } catch (PDOException $error) {
            report('Direct PDO ' . $testHost, 'SQLSTATE ' . $error->getCode() . ': ' . $error->getMessage());
        }
    }
}

foreach (['api.php', 'queue.php', 'generation.php'] as $requiredFile) {
    report('Required file ' . $requiredFile, is_readable(__DIR__ . '/' . $requiredFile) ? 'readable' : 'MISSING');
}

try {
    require_once __DIR__ . '/queue.php';
    $database = queueConnection();
    report('Connection', 'OK');
    report('MySQL version', $database->query('SELECT VERSION()')->fetchColumn());
    report('Current database', $database->query('SELECT DATABASE()')->fetchColumn());
    $tables = $database->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('td_genres', 'td_text_queue', 'td_text_reservations')"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach (['td_genres', 'td_text_queue', 'td_text_reservations'] as $table) {
        report('Table ' . $table, in_array($table, $tables, true) ? 'exists' : 'MISSING');
    }
    if (count($tables) === 3) {
        report('Available stories', queueCount($database));
        report('Total stories', queueTotalCount($database));
    } else {
        report('Next step', 'Import schema.sql into this database.');
    }
} catch (GenerationFailure $error) {
    report('Connection error', $error->publicCode . ': ' . $error->getMessage());
} catch (PDOException $error) {
    report('SQL error', 'SQLSTATE ' . $error->getCode() . ': ' . $error->getMessage());
} catch (Throwable $error) {
    report('Other error', get_class($error) . ': ' . $error->getMessage());
}
