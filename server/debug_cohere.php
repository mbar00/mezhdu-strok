<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/generation.php';

function debugCohereHelp(): void
{
    fwrite(STDOUT, <<<'TEXT'
Один отладочный запрос к Cohere без записи в очередь.

Использование:
  php debug_cohere.php [--genre=ТЕКСТ] [--max-tokens=N] [--thinking=enabled|disabled]
                       [--save=PATH] [--config=PATH]

  --genre           Жанр для промпта; по умолчанию «Детектив».
  --max-tokens      Переопределить COHERE_MAX_TOKENS.
  --thinking        Переопределить COHERE_THINKING.
  --save            Сохранить сырой HTTP-ответ в файл.
  --config          Альтернативный llm-config.local.php.

Скрипт печатает HTTP-статус, сырой ответ, usage, извлечённый текст и причину
отказа парсера или валидатора. API-ключ и заголовок Authorization не выводятся.
Расход запроса учитывается в обычном журнале Cohere.
TEXT . PHP_EOL);
}

function debugCohereFail(string $message, int $status = 2): never
{
    fwrite(STDERR, 'Ошибка: ' . $message . PHP_EOL);
    exit($status);
}

$options = ['genre' => 'Детектив'];
$valueOptions = ['genre', 'max-tokens', 'thinking', 'save', 'config'];
for ($index = 1; $index < $argc; $index++) {
    $argument = $argv[$index];
    if ($argument === '--help' || $argument === '-h') {
        debugCohereHelp();
        exit(0);
    }
    if (!str_starts_with($argument, '--')) {
        debugCohereFail('Неизвестный аргумент: ' . $argument);
    }
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
    $name = substr($name, 2);
    if (!in_array($name, $valueOptions, true)) {
        debugCohereFail('Неизвестный параметметр: --' . $name);
    }
    if ($name !== 'genre' && array_key_exists($name, $options)) {
        debugCohereFail('Параметр --' . $name . ' указан повторно.');
    }
    if ($value === null) {
        if ($index + 1 >= $argc || str_starts_with($argv[$index + 1], '--')) {
            debugCohereFail('У параметра --' . $name . ' нет значения.');
        }
        $value = $argv[++$index];
    }
    if ($value === '') {
        debugCohereFail('Параметр --' . $name . ' не может быть пустым.');
    }
    $options[$name] = $value;
}

try {
    if (isset($options['config'])) {
        putenv('TOTDICT_LLM_CONFIG_FILE=' . $options['config']);
    }
    $config = generationConfig('cohere');
    $payload = generationPayload($config, $options['genre']);
    if (isset($options['max-tokens'])) {
        if (!preg_match('/^[1-9][0-9]*$/D', $options['max-tokens'])) {
            debugCohereFail('--max-tokens должен быть положительным целым числом.');
        }
        $payload['max_tokens'] = (int) $options['max-tokens'];
    }
    if (isset($options['thinking'])) {
        if (!in_array($options['thinking'], ['enabled', 'disabled'], true)) {
            debugCohereFail('--thinking должен быть enabled или disabled.');
        }
        $payload['thinking'] = ['type' => $options['thinking']];
    }

    fwrite(STDOUT, 'Модель: ' . $config['model'] . PHP_EOL);
    fwrite(STDOUT, 'Endpoint: ' . $config['base_url'] . '/chat' . PHP_EOL);
    fwrite(STDOUT, 'Жанр: ' . $options['genre'] . PHP_EOL);
    fwrite(STDOUT, 'max_tokens: ' . $payload['max_tokens'] . PHP_EOL);
    fwrite(STDOUT, 'thinking: ' . $payload['thinking']['type'] . PHP_EOL);
    fwrite(STDOUT, 'response_format: ' . $payload['response_format']['type'] . PHP_EOL . PHP_EOL);

    $endpoint = $config['base_url'] . '/chat';
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($config['api_key'] !== null && $config['api_key'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $config['api_key'];
    }
    $body = '';
    $curl = curl_init($endpoint);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $config['timeout'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 1048576) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $http = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $duration = curl_getinfo($curl, CURLINFO_TOTAL_TIME);
    curl_close($curl);

    fwrite(STDOUT, 'HTTP: ' . $http . PHP_EOL);
    fwrite(STDOUT, 'Время: ' . round($duration, 2) . ' с' . PHP_EOL);
    if ($ok === false) {
        fwrite(STDOUT, 'cURL: ' . $errno . ' ' . $curlError . PHP_EOL);
        exit(2);
    }
    if (isset($options['save'])) {
        if (file_put_contents($options['save'], $body) === false) {
            fwrite(STDERR, 'Не удалось сохранить ответ: ' . $options['save'] . PHP_EOL);
        } else {
            fwrite(STDOUT, 'Сырой ответ сохранён: ' . $options['save'] . PHP_EOL);
        }
    }
    recordCohereUsage($body, $config);

    fwrite(STDOUT, PHP_EOL . '=== СЫРОЙ HTTP-ОТВЕТ ===' . PHP_EOL);
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        fwrite(STDOUT, json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    } catch (JsonException $error) {
        fwrite(STDOUT, $body . PHP_EOL);
        fwrite(STDOUT, 'Ошибка JSON HTTP-ответа: ' . $error->getMessage() . PHP_EOL);
        exit(1);
    }

    if (!is_array($response)) {
        fwrite(STDOUT, 'HTTP-ответ не является JSON-объектом.' . PHP_EOL);
        exit(1);
    }
    fwrite(STDOUT, PHP_EOL . '=== СВОДКА ===' . PHP_EOL);
    fwrite(STDOUT, 'id: ' . (string) ($response['id'] ?? '') . PHP_EOL);
    fwrite(STDOUT, 'finish_reason: ' . (string) ($response['finish_reason'] ?? '') . PHP_EOL);
    fwrite(STDOUT, 'usage: ' . json_encode($response['usage'] ?? null, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    $content = $response['message']['content'] ?? null;
    fwrite(STDOUT, 'content type: ' . get_debug_type($content) . PHP_EOL);
    if (is_array($content)) {
        foreach ($content as $index => $block) {
            $isBlock = is_array($block);
            fwrite(STDOUT, 'block[' . $index . ']: type=' . ($isBlock ? (string) ($block['type'] ?? '') : get_debug_type($block))
                . ' keys=' . ($isBlock ? implode(',', array_keys($block)) : '')
                . ' text_length=' . ($isBlock && is_string($block['text'] ?? null) ? mb_strlen($block['text']) : 0) . PHP_EOL);
        }
    }

    $text = '';
    if (is_string($content)) {
        $text = $content;
    } elseif (is_array($content)) {
        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }
        $text = implode('', $parts);
    }
    fwrite(STDOUT, PHP_EOL . '=== ИЗВЛЕЧЁННЫЙ ТЕКСТ (' . mb_strlen($text) . ' знаков) ===' . PHP_EOL);
    fwrite(STDOUT, $text . PHP_EOL);

    fwrite(STDOUT, PHP_EOL . '=== ПРОВЕРКА ===' . PHP_EOL);
    try {
        $story = parseCohereResponse($body);
        fwrite(STDOUT, 'Принято. Заголовок: ' . $story['title'] . PHP_EOL);
        fwrite(STDOUT, 'Длина: ' . $story['characterCount'] . PHP_EOL);
        fwrite(STDOUT, 'Разделы правил: ' . implode(', ', array_keys($story['rules'])) . PHP_EOL);
        exit(0);
    } catch (GenerationFailure $error) {
        fwrite(STDOUT, 'Отклонено: ' . $error->getMessage() . PHP_EOL);
        fwrite(STDOUT, 'Код: ' . $error->publicCode . '; HTTP-код ошибки: ' . $error->httpStatus . PHP_EOL);
    }

    $candidate = trim($text);
    if (str_starts_with($candidate, '```')) {
        $candidate = preg_replace('/^```(?:json)?\s*\n?/i', '', $candidate) ?? $candidate;
        $candidate = preg_replace('/\n?```\s*$/D', '', $candidate) ?? $candidate;
        $candidate = trim($candidate);
    }
    try {
        $decoded = json_decode($candidate, true, 64, JSON_THROW_ON_ERROR);
        fwrite(STDOUT, 'JSON рассказа декодируется; тип: ' . get_debug_type($decoded) . PHP_EOL);
        if (is_array($decoded)) {
            fwrite(STDOUT, 'Поля: ' . implode(', ', array_keys($decoded)) . PHP_EOL);
            fwrite(STDOUT, 'Длина text: ' . mb_strlen((string) ($decoded['text'] ?? '')) . PHP_EOL);
        }
    } catch (JsonException $error) {
        fwrite(STDOUT, 'JSON рассказа не декодируется: ' . $error->getMessage() . PHP_EOL);
        fwrite(STDOUT, 'Код ошибки JSON: ' . $error->getCode() . PHP_EOL);
        fwrite(STDOUT, 'Начало текста:' . PHP_EOL . mb_substr($candidate, 0, 1200, 'UTF-8') . PHP_EOL);
        fwrite(STDOUT, 'Конец текста:' . PHP_EOL . mb_substr($candidate, -1200, 1200, 'UTF-8') . PHP_EOL);
    }
    exit(1);
} catch (Throwable $error) {
    debugCohereFail(get_class($error) . ': ' . $error->getMessage(), 1);
}
