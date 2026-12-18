<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/generation.php';

function cohereTokensUsage(): void
{
    fwrite(STDOUT, <<<'TEXT'
Проверка остатка Cohere по локальному журналу расхода.

Использование:
  php cohere_tokens.php [--json] [--month=YYYY-MM] [--limit=N] [--used=N]
                         [--usage-file=PATH] [--config=PATH]

  --json           Вывести JSON.
  --month=YYYY-MM  Месяц в UTC; по умолчанию текущий.
  --limit=N        Месячный лимит токенов; иначе COHERE_MONTHLY_TOKEN_LIMIT.
  --used=N         Расход до появления журнала, который нужно добавить к итогу.
  --usage-file     Путь к журналу; иначе COHERE_USAGE_FILE.
  --config         Альтернативный llm-config.local.php.

Cohere API не сообщает остаток токенов аккаунта. Результат показывает остаток
от указанного лимита и учитывает только запросы, записанные этим генератором.
TEXT . PHP_EOL);
}

function cohereTokensFail(string $message, int $status = 2): never
{
    fwrite(STDERR, 'Ошибка: ' . $message . PHP_EOL);
    exit($status);
}

function cohereTokensInteger(mixed $value, string $name): int
{
    if (is_int($value) && $value >= 0) {
        return $value;
    }
    if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value)) {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed !== false) {
            return $parsed;
        }
    }
    cohereTokensFail($name . ' должен быть целым неотрицательным числом.');
}

$options = [];
$valueOptions = ['month', 'limit', 'used', 'usage-file', 'config'];
for ($index = 1; $index < count($argv); $index++) {
    $argument = $argv[$index];
    if ($argument === '--help' || $argument === '-h') {
        cohereTokensUsage();
        exit(0);
    }
    if ($argument === '--json') {
        if (isset($options['json'])) {
            cohereTokensFail('Параметр --json указан повторно.');
        }
        $options['json'] = true;
        continue;
    }
    if (!str_starts_with($argument, '--')) {
        cohereTokensFail('Неизвестный аргумент: ' . $argument);
    }
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
    $name = substr($name, 2);
    if (!in_array($name, $valueOptions, true)) {
        cohereTokensFail('Неизвестный параметметр: --' . $name);
    }
    if (array_key_exists($name, $options)) {
        cohereTokensFail('Параметр --' . $name . ' указан повторно.');
    }
    if ($value === null) {
        if ($index + 1 >= count($argv) || str_starts_with($argv[$index + 1], '--')) {
            cohereTokensFail('У параметра --' . $name . ' нет значения.');
        }
        $value = $argv[++$index];
    }
    if ($value === '') {
        cohereTokensFail('Параметр --' . $name . ' не может быть пустым.');
    }
    $options[$name] = $value;
}

try {
    if (isset($options['config'])) {
        putenv('TOTDICT_LLM_CONFIG_FILE=' . $options['config']);
    }
    $fileConfig = generationFileConfig();
    $month = $options['month'] ?? gmdate('Y-m');
    if (!is_string($month) || !preg_match('/^[0-9]{4}-[0-9]{2}$/D', $month)
        || !checkdate((int) substr($month, 5, 2), 1, (int) substr($month, 0, 4))) {
        cohereTokensFail('--month должен иметь формат YYYY-MM и содержать существующий месяц.');
    }
    $usageFile = $options['usage-file'] ?? generationValue($fileConfig, 'COHERE_USAGE_FILE') ?? COHERE_USAGE_FILE;
    if (!is_string($usageFile) || $usageFile === '') {
        cohereTokensFail('Не задан путь к журналу Cohere.');
    }
    $limitValue = $options['limit'] ?? generationValue($fileConfig, 'COHERE_MONTHLY_TOKEN_LIMIT');
    $limit = $limitValue === null || $limitValue === '' ? null : cohereTokensInteger($limitValue, 'Месячный лимит');
    if ($limit !== null && $limit === 0) {
        cohereTokensFail('Месячный лимит должен быть больше нуля.');
    }
    $baseline = cohereTokensInteger($options['used'] ?? 0, '--used');

    $lines = [];
    if (file_exists($usageFile)) {
        if (!is_file($usageFile) || !is_readable($usageFile)) {
            cohereTokensFail('Журнал Cohere недоступен для чтения: ' . $usageFile, 1);
        }
        $lines = file($usageFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            cohereTokensFail('Не удалось прочитать журнал Cohere: ' . $usageFile, 1);
        }
    }

    $requests = 0;
    $invalidLines = 0;
    $input = 0;
    $output = 0;
    $billedInput = 0;
    $billedOutput = 0;
    foreach ($lines as $line) {
        try {
            $record = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $invalidLines++;
            continue;
        }
        if (!is_array($record) || (string) ($record['month'] ?? '') !== $month) {
            if (!is_array($record)) {
                $invalidLines++;
            }
            continue;
        }
        $requests++;
        $recordInput = max(0, (int) ($record['input_tokens'] ?? 0));
        $recordOutput = max(0, (int) ($record['output_tokens'] ?? 0));
        $input += $recordInput;
        $output += $recordOutput;
        $billedInput += max(0, (int) ($record['billed_input_tokens'] ?? 0));
        $billedOutput += max(0, (int) ($record['billed_output_tokens'] ?? 0));
    }
    $total = $baseline + $input + $output;
    $billedTotal = $billedInput + $billedOutput;
    $remaining = $limit === null ? null : max(0, $limit - $total);
    $overLimit = $limit === null ? null : max(0, $total - $limit);
    $notice = 'Cohere API не предоставляет остаток аккаунта. Расчёт основан на локальном журнале и заданном лимите; запросы вне этого генератора не учитываются.';

    $result = [
        'month' => $month,
        'source' => 'local_usage_ledger',
        'usage_file' => $usageFile,
        'tracked_requests' => $requests,
        'invalid_lines' => $invalidLines,
        'baseline_tokens' => $baseline,
        'input_tokens' => $input,
        'output_tokens' => $output,
        'total_tokens' => $total,
        'billed_input_tokens' => $billedInput,
        'billed_output_tokens' => $billedOutput,
        'billed_total_tokens' => $billedTotal,
        'monthly_limit' => $limit,
        'remaining_tokens' => $remaining,
        'over_limit_tokens' => $overLimit,
        'notice' => $notice,
    ];

    if (isset($options['json'])) {
        fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }

    fwrite(STDOUT, 'Месяц (UTC): ' . $month . PHP_EOL);
    fwrite(STDOUT, 'Журнал: ' . $usageFile . PHP_EOL);
    fwrite(STDOUT, 'Запросов в журнале: ' . $requests . PHP_EOL);
    fwrite(STDOUT, 'Повреждённых строк: ' . $invalidLines . PHP_EOL);
    fwrite(STDOUT, 'Расход до начала учёта: ' . $baseline . PHP_EOL);
    fwrite(STDOUT, 'Входные токены: ' . $input . PHP_EOL);
    fwrite(STDOUT, 'Выходные токены: ' . $output . PHP_EOL);
    fwrite(STDOUT, 'Всего токенов: ' . $total . PHP_EOL);
    fwrite(STDOUT, 'Тарифицируемые токены: ' . $billedTotal . PHP_EOL);
    if ($limit === null) {
        fwrite(STDOUT, 'Остаток: определить нельзя — задайте COHERE_MONTHLY_TOKEN_LIMIT или --limit=N.' . PHP_EOL);
    } else {
        fwrite(STDOUT, 'Месячный лимит: ' . $limit . PHP_EOL);
        fwrite(STDOUT, 'Остаток: ' . $remaining . PHP_EOL);
        fwrite(STDOUT, 'Превышение лимита: ' . $overLimit . PHP_EOL);
    }
    fwrite(STDOUT, PHP_EOL . $notice . PHP_EOL);
    exit(0);
} catch (Throwable $error) {
    cohereTokensFail($error->getMessage(), 1);
}
