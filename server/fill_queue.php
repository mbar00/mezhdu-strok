<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/queue.php';

$options = [];
for ($index = 1; $index < $argc; $index++) {
    if ($argv[$index] === '--help') {
        $options['help'] = true;
        continue;
    }
    if (!preg_match('/^--(provider|config)(?:=(.*))?$/sD', $argv[$index], $match) || isset($options[$match[1]])) {
        generationLog('Некорректные аргументы. Выполните php fill_queue.php --help.', true);
        exit(2);
    }
    $value = $match[2] ?? ($argv[++$index] ?? '');
    if ($value === '' || str_starts_with($value, '--')) {
        generationLog('Укажите значение после --' . $match[1] . '.', true);
        exit(2);
    }
    $options[$match[1]] = $value;
}
if (isset($options['help'])) {
    echo "Использование: php fill_queue.php [--provider=local|zai|yandex|cohere|ollama] [--config=/path/to/llm-config.php]\n";
    echo "Один запуск: проверка очереди, не более одного запроса к модели и одной новой записи, затем выход. Подходит для cron.\n";
    echo "При 1000 записях или занятом генераторе — выход без API-запроса. Повторов и ожидания блокировки нет.\n";
    echo "Провайдер по умолчанию: GENERATOR_PROVIDER в llm-config.local.php или окружении; если не задан — zai.\n";
    echo "Настройки: LOCAL_LLM_*, ZAI_*, YANDEX_*, COHERE_*, OLLAMA_*. Ключи хранятся только во внешнем PHP-файле или окружении.\n";
    echo "YANDEX_REASONING_EFFORT: low (быстрее и меньше reasoning-токенов), medium или high.\n";
    echo "MySQL: DB_HOST, DB_NAME, DB_USER, DB_PASSWORD в db-config.local.php, TOTDICT_DB_CONFIG_FILE или окружении.\n";
    echo "Приватный файл настроек модели: --config=/абсолютный/путь/вне/public_html/llm-config.php или TOTDICT_LLM_CONFIG_FILE.\n";
    exit(0);
}
if (isset($options['provider'])) {
    $options['provider'] = strtolower(trim($options['provider']));
    if (!in_array($options['provider'], ['local', 'zai', 'yandex', 'cohere', 'ollama'], true)) {
        generationLog('Неизвестный провайдер. Выберите local, zai, yandex, cohere или ollama.', true);
        exit(2);
    }
}
if (isset($options['config'])) {
    putenv('TOTDICT_LLM_CONFIG_FILE=' . $options['config']);
}

$config = null;
try {
    $database = queueConnection();
    $result = queueProduce($database, static function (string $genre) use (&$config, $options): array {
        $config = generationConfig($options['provider'] ?? null);
        return generateStory($config, $genre);
    });
    if ($result['status'] === 'full') {
        generationLog("Очередь заполнена: {$result['available']}/1000. Генерация не выполнялась.");
    } elseif ($result['status'] === 'busy') {
        generationLog('Другой генератор уже работает. Новый API-запрос не выполнялся.');
    } else {
        generationLog("Добавлен текст #{$result['id']}, жанр: {$result['genre']}. Модель: {$config['label']} / {$config['model']}. В очереди: {$result['available']}/1000.");
    }
} catch (GenerationFailure $error) {
    $model = $config === null ? '' : ' Модель: ' . $config['label'] . ' / ' . $config['model'] . '.';
    generationLog($error->getMessage() . $model . ' Автоматический повтор не выполняется.', true);
    exit(1);
} catch (PDOException $error) {
    $model = $config === null ? '' : ' Модель: ' . $config['label'] . ' / ' . $config['model'] . '.';
    $driverCode = $error->errorInfo[1] ?? 0;
    $driverMessage = trim((string) ($error->errorInfo[2] ?? $error->getMessage()));
    generationLog("Ошибка MySQL (SQLSTATE {$error->getCode()}, драйвер {$driverCode}: {$driverMessage}).{$model} Проверьте подключение, права и импорт schema.sql.", true);
    exit(1);
} catch (Throwable $error) {
    $model = $config === null ? '' : ' Модель: ' . $config['label'] . ' / ' . $config['model'] . '.';
    generationLog('Генератор остановлен: ' . get_class($error) . '.' . $model . ' Проверьте настройки и доступ к сервисам.', true);
    exit(1);
}
