<?php
declare(strict_types=1);

// Файлы генерации текста лежат вне публичной папки. Путь задаётся переменной
// TOTDICT_PRIVATE_DIR (см. .htaccess), иначе берётся соседний каталог
// totdict-private рядом с docroot. Локальная сборка (все файлы рядом) тоже работает.
function totdictPrivateDirectory(): string
{
    $configured = trim((string) (getenv('TOTDICT_PRIVATE_DIR') ?: ''));
    if ($configured !== '') {
        return rtrim(str_replace('\\', '/', $configured), '/');
    }
    if (is_file(__DIR__ . '/queue.php')) {
        return __DIR__;
    }
    return dirname(__DIR__) . '/totdict-private';
}

$totdictQueueFile = totdictPrivateDirectory() . '/queue.php';
if (!is_file($totdictQueueFile)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ready' => false,
        'available' => 0,
        'csrf' => '',
        'code' => 'configuration_error',
        'error' => 'Файл очереди не найден. Проверьте TOTDICT_PRIVATE_DIR.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
require_once $totdictQueueFile;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        respond(405, ['error' => 'Этот метод не поддерживается.']);
    }
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        respond(403, ['error' => 'Запросы разрешены только со страницы тренажёра.']);
    }
    session_name('totdict_session');
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api.php')), '/') . '/';
    if (!session_start([
        'use_strict_mode' => true,
        'cookie_httponly' => true,
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'cookie_samesite' => 'Strict',
        'cookie_path' => $path,
    ])) {
        throw new GenerationFailure('session_error', 'Не удалось создать сессию. Проверьте настройки PHP.', 503);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $csrf = $_SESSION['csrf'];
    session_write_close();
    if ($method === 'GET') respond(200, ['ready' => true, 'available' => queueCount(queueConnection()), 'csrf' => $csrf]);
    if (!hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        respond(403, ['error' => 'Сессия устарела. Повторите запрос или обновите страницу.']);
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        respond(415, ['error' => 'Ожидается JSON.']);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1024) respond(413, ['error' => 'Слишком большой запрос.']);
    $raw = file_get_contents('php://input', false, null, 0, 1025);
    if ($raw === false || strlen($raw) > 1024) respond(413, ['error' => 'Слишком большой запрос.']);
    try { $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { respond(400, ['error' => 'Некорректный JSON.']); }
    if (!is_array($input)) {
        respond(400, ['error' => 'Ожидается JSON-объект.']);
    }
    $action = $input['action'] ?? '';
    if ($action === 'take' && count($input) === 1) {
        $result = queueTake(queueConnection());
        if ($result === null) {
            respond(404, ['code' => 'queue_empty', 'error' => 'Очередь пока пуста. Попробуйте позже или откройте пример.', 'available' => 0]);
        }
        respond(200, $result);
    }
    if ($action === 'complete' && count($input) === 3
        && isset($input['id'], $input['token'])
        && is_int($input['id']) && $input['id'] > 0
        && is_string($input['token']) && preg_match('/^[0-9a-f]{64}$/', $input['token']) === 1
    ) {
        $result = queueComplete(queueConnection(), $input['id'], $input['token']);
        if ($result['status'] === 'not_reserved') {
            respond(409, ['code' => 'reservation_mismatch', 'error' => 'Резервирование истории истекло или уже изменено.']);
        }
        respond(200, $result);
    }
    respond(400, ['error' => 'Неизвестное действие.']);
} catch (GenerationFailure $error) {
    respond($error->httpStatus, ['ready' => false, 'available' => 0, 'csrf' => $csrf ?? '', 'code' => $error->publicCode, 'error' => $error->getMessage()]);
} catch (PDOException $error) {
    error_log('Totdict database SQLSTATE: ' . $error->getCode() . ' ' . trim((string) ($error->errorInfo[2] ?? $error->getMessage())));
    respond(503, ['ready' => false, 'available' => 0, 'csrf' => $csrf ?? '', 'code' => 'database_unavailable', 'error' => 'Очередь текстов недоступна. Проверьте MySQL и импорт schema.sql.']);
} catch (Throwable $error) {
    error_log('Totdict internal error: ' . get_class($error));
    respond(500, ['code' => 'internal_error', 'error' => 'Ошибка сервера. Проверьте журнал PHP; ваш прежний текст не изменён.']);
}
