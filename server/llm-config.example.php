<?php
declare(strict_types=1);

/**
 * Пример файла конфигурации генератора текстов.
 *
 * Скопируйте его рядом с серверной частью под именем llm-config.local.php,
 * заполните ключи и НЕ добавляйте заполненный файл в систему контроля
 * версий (файл исключён в .gitignore).
 *
 * Читается generation.php; приоритет над переменными окружения.
 * Путь можно переопределить переменной TOTDICT_LLM_CONFIG_FILE.
 */

// Защита от прямой загрузки по HTTP: при веб-запросе файл ничего не выводит.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

return [
    // Провайдер генерации: yandex | zai | cohere | ollama | local
    'GENERATOR_PROVIDER' => 'yandex',

    // --- Локальная OpenAI-совместимая модель ---
    'LOCAL_LLM_BASE_URL' => 'http://127.0.0.1:8080/v1',
    'LOCAL_LLM_MODEL' => 'your-local-model',
    'LOCAL_LLM_THINKING' => false,
    'LOCAL_LLM_MAX_TOKENS' => 6000,
    'LOCAL_LLM_TEMPERATURE' => 0.6,
    'LOCAL_LLM_TIMEOUT' => 1200,

    // --- Yandex Cloud AI ---
    'YANDEX_API_KEY' => '',
    'YANDEX_FOLDER_ID' => '',
    'YANDEX_BASE_URL' => 'https://ai.api.cloud.yandex.net/v1',
    'YANDEX_MODEL' => 'aliceai-llm-flash/latest',
    'YANDEX_REASONING_EFFORT' => 'low',
    'YANDEX_MAX_TOKENS' => 8000,
    'YANDEX_TEMPERATURE' => 0.6,
    'YANDEX_TIMEOUT' => 600,

    // --- Z.AI ---
    'ZAI_API_KEY' => '',
    'ZAI_BASE_URL' => 'https://api.z.ai/api/paas/v4',
    'ZAI_MODEL' => 'GLM-4.5-Flash',
    // thinking=true — без рассуждений модель пишет тексты короче требуемого.
    'ZAI_THINKING' => true,
    'ZAI_MAX_TOKENS' => 20000,
    'ZAI_TEMPERATURE' => 0.6,
    'ZAI_TIMEOUT' => 600,

    // --- Cohere ---
    'COHERE_API_KEY' => '',
    'COHERE_BASE_URL' => 'https://api.cohere.com/v2',
    'COHERE_MODEL' => 'command-a-plus-05-2026',
    'COHERE_THINKING' => false,
    'COHERE_MAX_TOKENS' => 8000,
    'COHERE_TEMPERATURE' => 0.6,
    'COHERE_TIMEOUT' => 600,
    // Пусто — используется файл cohere-usage.jsonl рядом с серверной частью.
    'COHERE_USAGE_FILE' => '',
    // Остаток считается от этого лимита; Cohere API не сообщает баланс.
    'COHERE_MONTHLY_TOKEN_LIMIT' => '',

    // --- Ollama ---
    'OLLAMA_API_KEY' => '',
    'OLLAMA_BASE_URL' => '',
    'OLLAMA_MODEL' => 'your-ollama-model',
    'OLLAMA_MAX_TOKENS' => 8000,
    'OLLAMA_TEMPERATURE' => 0.6,
    'OLLAMA_TIMEOUT' => 1200,

    // --- Обратная связь ---
    // Корпоративный адрес АО «ВОЛ-ОПТИКА-ПРО» для обращений пользователей
    // из формы обратной связи (продукт: https://voloptika.ru/td/).
    'EMAIL_ADMIN' => 'mbarinov@voloptika.ru',
];
