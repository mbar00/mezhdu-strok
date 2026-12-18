<?php
declare(strict_types=1);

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Метод не поддерживается.']);
}

if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    respond(403, ['error' => 'Запросы разрешены только со страницы обратной связи.']);
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') === false) {
    respond(415, ['error' => 'Ожидается application/json.']);
}

$body = file_get_contents('php://input');
$data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);

$name    = trim((string) ($data['name'] ?? ''));
$email   = trim((string) ($data['email'] ?? ''));
$subject = trim((string) ($data['subject'] ?? ''));
$message = trim((string) ($data['message'] ?? ''));

if ($name === '' || $email === '' || mb_strlen($message) < 10) {
    respond(422, ['error' => 'Заполните все обязательные поля.']);
}
if (!preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email)) {
    respond(422, ['error' => 'Укажите корректный адрес электронной почты.']);
}

$adminEmail = '';
$configFile = trim((string) (getenv('TOTDICT_LLM_CONFIG_FILE') ?: ''));
if ($configFile === '' && is_file(__DIR__ . '/llm-config.local.php')) {
    $configFile = __DIR__ . '/llm-config.local.php';
}
if ($configFile === '') {
    // Конфигурация модели лежит в приватной папке вне публичного каталога.
    $privateDir = trim((string) (getenv('TOTDICT_PRIVATE_DIR') ?: ''));
    if ($privateDir === '') {
        $privateDir = dirname(__DIR__) . '/totdict-private';
    }
    $configFile = rtrim(str_replace('\\', '/', $privateDir), '/') . '/llm-config.local.php';
}
$resolved = realpath($configFile);
if ($resolved !== false && is_file($resolved)) {
    $cfg = require $resolved;
    $adminEmail = trim((string) ($cfg['EMAIL_ADMIN'] ?? ''));
}
if ($adminEmail === '') {
    $adminEmail = trim((string) (getenv('EMAIL_ADMIN') ?: ''));
}
if ($adminEmail === '') {
    respond(503, ['error' => 'Адрес администратора не настроен.']);
}

$subjectLabels = [
    'bug'        => 'Ошибка на сайте',
    'suggestion' => 'Предложение',
    'content'    => 'Контент и истории',
    'account'    => 'Учётная запись',
    'other'      => 'Другое',
];
$subjectLine = 'Между строк — обратная связь'
    . ($subject !== '' ? ': ' . ($subjectLabels[$subject] ?? $subject) : '');

$mailBody  = "Имя: {$name}\n";
$mailBody .= "Почта: {$email}\n";
$mailBody .= "Тема: " . ($subject !== '' ? ($subjectLabels[$subject] ?? $subject) : 'не указана') . "\n";
$mailBody .= "\n{$message}\n";

$headers  = "From: noreply@{$_SERVER['SERVER_NAME']}\r\n";
$headers .= "Reply-To: {$email}\r\n";
$headers .= "Content-Type: text/plain; charset=utf-8\r\n";

$sent = mail($adminEmail, $subjectLine, $mailBody, $headers);

if (!$sent) {
    respond(502, ['error' => 'Не удалось отправить письмо. Попробуйте позже.']);
}

respond(200, ['status' => 'ok']);
