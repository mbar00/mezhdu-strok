<?php
declare(strict_types=1);

const DEFAULT_GENERATOR_PROVIDER = 'zai';
const LOCAL_LLM_BASE_URL = 'http://127.0.0.1:8080/v1';
const LOCAL_LLM_MODEL = 'Ternary-Bonsai-2-4B-Q2_0';
const ZAI_BASE_URL = 'https://api.z.ai/api/paas/v4';
const ZAI_MODEL = 'GLM-4.5-Flash';
const YANDEX_BASE_URL = 'https://ai.api.cloud.yandex.net/v1';
const YANDEX_MODEL = 'aliceai-llm-flash/latest';
const COHERE_BASE_URL = 'https://api.cohere.com/v2';
const COHERE_MODEL = 'command-a-plus-05-2026';
const OLLAMA_BASE_URL = '';
const OLLAMA_MODEL = 'OxW/Vikhr-Nemo-12B-Instruct-R-21-09-24:q4_K_M';
const COHERE_USAGE_FILE = __DIR__ . '/cohere-usage.jsonl';
const STORY_MIN_LENGTH = 2100;
const STORY_MAX_LENGTH = 3100;
const QUEUE_STORY_MAX_LENGTH = 3500;
const MIN_PASSED_RULE_CHECKS = 3;
const SKIP_STORY_VALIDATION = false;

final class GenerationFailure extends RuntimeException
{
    public function __construct(public readonly string $publicCode, string $message, public readonly int $httpStatus = 502)
    {
        parent::__construct($message);
    }
}

function generationFileConfig(): array
{
    $path = trim((string) (getenv('TOTDICT_LLM_CONFIG_FILE') ?: ''));
    if ($path === '' && is_file(__DIR__ . '/llm-config.local.php')) {
        $path = __DIR__ . '/llm-config.local.php';
    }
    if ($path === '') {
        return [];
    }
    $resolved = realpath($path);
    if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
        throw new GenerationFailure('configuration_error', 'Файл настроек модели не найден. Проверьте TOTDICT_LLM_CONFIG_FILE.', 503);
    }
    $loaded = require $resolved;
    if (!is_array($loaded)) {
        throw new GenerationFailure('configuration_error', 'Файл настроек модели должен возвращать массив.', 503);
    }
    return $loaded;
}

function generationValue(array $fileConfig, string $key): mixed
{
    if (isset($fileConfig[$key]) && $fileConfig[$key] !== '') {
        return $fileConfig[$key];
    }
    $value = getenv($key);
    $value = trim(is_string($value) ? $value : '');
    return $value !== '' ? $value : null;
}

function generationProvider(mixed $value): string
{
    $provider = strtolower(trim((string) $value));
    if (!in_array($provider, ['local', 'zai', 'yandex', 'cohere', 'ollama'], true)) {
        throw new GenerationFailure('configuration_error', 'Неизвестный провайдер. Выберите local, zai, yandex, cohere или ollama.', 503);
    }
    return $provider;
}

function generationLogLine(string $message): string
{
    $moment = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
    return '[' . $moment->format('d.m.Y H:i') . '] ' . $message;
}

function generationLog(string $message, bool $error = false): void
{
    fwrite($error ? STDERR : STDOUT, generationLogLine($message) . PHP_EOL);
}

function generationErrorLog(string $message, ?string $model = null): void
{
    if ($model !== null && $model !== '') {
        $message = 'model=' . $model . ' ' . $message;
    }
    error_log(generationLogLine($message));
}

function generationBoolean(mixed $value, bool $default): bool
{
    if ($value === null) {
        return $default;
    }
    return is_bool($value) ? $value : in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on', 'enabled'], true);
}

function generationReasoningEffort(mixed $value, ?string $default): ?string
{
    $value = $value === null ? $default : strtolower(trim((string) $value));
    if ($value === null || $value === '') {
        return null;
    }
    if (!in_array($value, ['low', 'medium', 'high'], true)) {
        throw new GenerationFailure('configuration_error', 'YANDEX_REASONING_EFFORT должен быть low, medium или high.', 503);
    }
    return $value;
}

function generationConfig(?string $provider = null): array
{
    $fileConfig = generationFileConfig();
    $provider = generationProvider($provider ?? generationValue($fileConfig, 'GENERATOR_PROVIDER') ?? DEFAULT_GENERATOR_PROVIDER);
    $defaults = match ($provider) {
        'local' => [
            'label' => 'Локальная модель',
            'prefix' => 'LOCAL_LLM',
            'base_url' => LOCAL_LLM_BASE_URL,
            'model' => LOCAL_LLM_MODEL,
            'thinking' => false,
            'max_tokens' => 6000,
            'temperature' => 0.6,
            'timeout' => 1800,
        ],
        'zai' => [
            'label' => 'Z.AI',
            'prefix' => 'ZAI',
            'base_url' => ZAI_BASE_URL,
            'model' => ZAI_MODEL,
            'thinking' => true,
            'max_tokens' => 16000,
            'temperature' => 0.6,
            'timeout' => 600,
        ],
        'yandex' => [
            'label' => 'Yandex GPT',
            'prefix' => 'YANDEX',
            'base_url' => YANDEX_BASE_URL,
            'model' => YANDEX_MODEL,
            'thinking' => false,
            'reasoning_effort' => 'low',
            'max_tokens' => 8000,
            'temperature' => 0.6,
            'timeout' => 600,
        ],
        'cohere' => [
            'label' => 'Cohere',
            'prefix' => 'COHERE',
            'base_url' => COHERE_BASE_URL,
            'model' => COHERE_MODEL,
            'thinking' => false,
            'max_tokens' => 8000,
            'temperature' => 0.6,
            'timeout' => 600,
        ],
        'ollama' => [
            'label' => 'Ollama',
            'prefix' => 'OLLAMA',
            'base_url' => OLLAMA_BASE_URL,
            'model' => OLLAMA_MODEL,
            'thinking' => false,
            'max_tokens' => 8000,
            'temperature' => 0.6,
            'timeout' => 1200,
        ],
    };
    $prefix = $defaults['prefix'];
    $baseUrl = rtrim((string) generationValue($fileConfig, $prefix . '_BASE_URL') ?: $defaults['base_url'], '/');
    $model = trim((string) generationValue($fileConfig, $prefix . '_MODEL') ?: $defaults['model']);
    $url = parse_url($baseUrl);
    if (!$url || !in_array($url['scheme'] ?? '', ['http', 'https'], true) || empty($url['host'])
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
        || preg_match('/[\x00-\x20\x7F]/', $baseUrl)) {
        throw new GenerationFailure('configuration_error', $prefix . '_BASE_URL должен быть HTTP(S)-адресом API.', 503);
    }
    if ($model === '' || strlen($model) > 256 || preg_match('/[\x00-\x1F\x7F]/', $model)) {
        throw new GenerationFailure('configuration_error', 'Проверьте имя модели в ' . $prefix . '_MODEL.', 503);
    }

    $keyName = $provider === 'local' ? null : $prefix . '_API_KEY';
    $configuredKey = $keyName === null ? null : generationValue($fileConfig, $keyName);
    $apiKey = trim((string) $configuredKey);
    if ($apiKey === '') {
        $apiKey = null;
    } elseif (strlen($apiKey) < 16 || preg_match('/[\x00-\x1F\x7F]/', $apiKey)) {
        throw new GenerationFailure('configuration_error', 'Проверьте ' . ($keyName ?? 'OLLAMA_API_KEY') . ' в llm-config.local.php или в переменных окружения.', 503);
    }
    if (in_array($provider, ['zai', 'yandex', 'cohere'], true) && $apiKey === null) {
        throw new GenerationFailure('configuration_error', 'Не задан ' . $keyName . '. Укажите его в llm-config.local.php или в переменных окружения.', 503);
    }
    $folderId = trim((string) generationValue($fileConfig, 'YANDEX_FOLDER_ID'));
    if ($provider === 'yandex' && ($folderId === '' || strlen($folderId) > 128 || preg_match('/[\x00-\x1F\x7F]/', $folderId))) {
        throw new GenerationFailure('configuration_error', 'Не задан YANDEX_FOLDER_ID. Укажите идентификатор каталога в llm-config.local.php или в переменных окружения.', 503);
    }

    return [
        'provider' => $provider,
        'label' => $defaults['label'],
        'prefix' => $prefix,
        'key_name' => $keyName,
        'base_url' => $baseUrl,
        'model' => $model,
        'api_key' => $apiKey,
        'folder_id' => $folderId,
        'thinking' => generationBoolean(generationValue($fileConfig, $prefix . '_THINKING'), $defaults['thinking']),
        'reasoning_effort' => $provider === 'yandex'
            ? generationReasoningEffort(generationValue($fileConfig, 'YANDEX_REASONING_EFFORT'), $defaults['reasoning_effort'])
            : null,
        'max_tokens' => max(512, (int) (generationValue($fileConfig, $prefix . '_MAX_TOKENS') ?? $defaults['max_tokens'])),
        'temperature' => (float) (generationValue($fileConfig, $prefix . '_TEMPERATURE') ?? $defaults['temperature']),
        'timeout' => max(30, (int) (generationValue($fileConfig, $prefix . '_TIMEOUT') ?? $defaults['timeout'])),
        'usage_file' => $provider === 'cohere'
            ? (string) (generationValue($fileConfig, 'COHERE_USAGE_FILE') ?: COHERE_USAGE_FILE)
            : null,
    ];
}

function storySchema(): array
{
    $examples = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => ['quote' => ['type' => 'string'], 'explanation' => ['type' => 'string']],
            'required' => ['quote', 'explanation'],
            'additionalProperties' => false,
        ],
    ];
    return [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string'],
            'text' => ['type' => 'string'],
            'rules' => [
                'type' => 'object',
                'properties' => array_fill_keys(['direct_speech', 'subordinate', 'coordinate', 'nn'], $examples),
                'required' => ['direct_speech', 'subordinate', 'coordinate', 'nn'],
                'additionalProperties' => false,
            ],
        ],
        'required' => ['title', 'text', 'rules'],
        'additionalProperties' => false,
    ];
}

function generationPrompt(string $genre): string
{
    $places = ['маленькая обсерватория', 'город у реки', 'забытая мастерская', 'далёкая станция', 'сад на крыше', 'горная долина', 'портовый город',
        'старая библиотека', 'ботаническая оранжерея', 'рыбацкая деревня', 'лесной кордон', 'пустынный маяк', 'курортный посёлок', 'речной пароход',
        'тундра под северным сиянием', 'предместье с трамвайным депо', 'высокогорный перевал', 'заброшенная мельница', 'винный погреб', 'пасека у кромки леса',
        'старый яблоневый сад', 'уездный городок с кремлём', 'прибрежный парк с ротондой', 'старый каменоломный карьер'];
    $events = ['неожиданная встреча', 'находка с необычной историей', 'возвращение после долгого отсутствия', 'подготовка общего праздника', 'решение помочь незнакомцу',
        'переезд в незнакомое место', 'спор из-за старинной карты', 'пропажа любимой вещи', 'первый снег и первые шаги', 'письмо, пришедшее с запозданием на годы',
        'общая работа, сплотившая чужих людей', 'тайна старой фотографии', 'помощь заблудившемуся путнику', 'удачный ремонт, который никто не ожидал',
        'концерт самодеятельного оркестра', 'спасение утопающего щенка', 'находка в книжном переплёте', 'день открытых дверей в мастерской',
        'долгая дорога домой через незнакомый лес', 'примирение после многолетней ссоры', 'подготовка к сельскохозяйственной ярмарке',
        'наблюдение за кометой студенческой ночью', 'восстановление разрушенного колодца', 'история одного потерянного зонта'];
    $place = $places[random_int(0, count($places) - 1)];
    $event = $events[random_int(0, count($events) - 1)];
    return <<<PROMPT
Ты редактор учебных диктантов по русскому языку. Создай новый самостоятельный рассказ на русском языке.
Жанр и стилистическое направление: {$genre}. Соблюдай характерные приёмы жанра, но используй современную русскую орфографию.
Отправная точка: {$place}; событие: {$event}. Придумай собственные имена, сюжет и завершение.
Не цитируй и не пересказывай существующие произведения, не используй их персонажей, названия или узнаваемые эпизоды. Не подражай конкретному писателю. Не утверждай юридическую гарантию уникальности.
Рассказ для широкой аудитории без жестокости, эротики, политики, рекламы и мета-обсуждения задания.
Длина поля text: около 3000 знаков С ПРОБЕЛАМИ (строго от 2300 до 3100 Unicode-символов). Это важное условие — обрати на него особое внимание! Заголовок и разбор в эту длину не входят. Сделай 8–10 содержательных абзацев, в каждом 4–6 полных предложений; всего не менее 32 предложений. Не сокращай повествование и не повторяй одну мысль разными словами. Без Markdown, HTML, списков и сокращений с точками.
Органично включи:
1. Не менее одного предложения с прямой речью в кавычках: допустимы и «ёлочки» («»), и прямые двойные кавычки ("). Слова автора перед репликой с двоеточием; или реплика перед словами автора с тире. Или слова автора разрывают прямую речь. Проверь все знаки и регистр.
2. Не менее двух разных сложноподчинённых предложений с запятыми и разными союзами/союзными словами.
3. Не менее двух разных сложносочинённых предложений, где запятая обязательна. У частей разные грамматические основы; нет общего второстепенного члена или общего придаточного.
4. Минимум три разных слова с НН в прилагательных/причастиях (разные причины написания) и минимум два разных прилагательных с одной Н для контраста. Не используй спорные случаи. Включи исключение «деревянный», «стеклянный» или «оловянный» в подходящей форме.
5. Минимум по одному предложению с причастным и деепричастным оборотом.
6. Минимум одно предложение с тире
7. Минимум одно предложение, где требуется двоеточие
8. Минимум одно предложение с однородными членами
9. Минимум два случая написания частицы -не- слитно или раздельно с различными частями речи
Верни JSON по указанной схеме: title, text, rules. В rules.direct_speech, rules.subordinate, rules.coordinate по два объекта: quote — ТОЧНАЯ цитата полного предложения из text; explanation — краткое верное объяснение правила, для сложных предложений укажи грамматические основы. В rules.nn ровно шесть объектов: первые четыре quote — разные отдельные слова с НН из text, ещё два — отдельные прилагательные с одной Н; explanation объясняет конкретное написание. Все quote должны встречаться в text дословно, с тем же регистром. Не вставляй метки правил в рассказ. Не выводи рассуждения, план, пояснения или процесс проверки. Сразу верни только один валидный JSON-объект.
PROMPT;
}

/**
 * Приводит все типографские кавычки (« », „ “, ”) к прямой двойной ".
 * Форматы « » и " равнозначны и не должны влиять на разбор.
 */
function normalizeQuoteChars(string $text): string
{
    return strtr($text, ['«' => '"', '»' => '"', '„' => '"', '“' => '"', '”' => '"']);
}

/**
 * Проверяет, что в фрагменте есть закрытая пара кавычек любого формата.
 */
function hasQuotedSpeech(string $text): bool
{
    return preg_match('/"[^"\n]{2,}"/u', normalizeQuoteChars($text)) === 1;
}

/**
 * Прямая речь в любом формате кавычек: « » либо ".
 * Достаточно закрытой пары кавычек: двоеточие и тире могут стоять
 * за пределами цитаты (слова автора после реплики).
 */
function isDirectSpeechQuote(string $quote): bool
{
    return preg_match('/"[^"\n]{2,}"/u', normalizeQuoteChars($quote)) === 1;
}

/**
 * Восстанавливает пример прямой речи из самого текста, когда модель
 * не дала валидной пары «цитата + объяснение». Формат кавычек не важен:
 * принимаются « », " „ “ ”.
 */
function recoverDirectSpeechItems(string $text): array
{
    $items = [];
    $pattern = '/«[^«»]{3,}»|"[^"]{3,}?"|„[^“”]{3,}[“”]|“[^“”]{3,}”/u';
    if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) return $items;
    foreach ($matches[0] as [$span, $byteOffset]) {
        $span = trim($span);
        if ($span === '' || mb_strlen($span) > 700) continue;
        $start = mb_strlen(substr($text, 0, $byteOffset), 'UTF-8');
        $spanEnd = $start + mb_strlen($span);
        if (in_array(mb_substr($text, $spanEnd, 1), ['.', '!', '?'], true)) $spanEnd++;
        $span = mb_substr($text, $start, $spanEnd - $start);
        if (mb_strlen($span) > 700) continue;
        $before = mb_substr($text, max(0, $start - 200), 200);
        $after = mb_substr($text, $spanEnd, 200);
        $beforeTrim = rtrim($before);
        $afterTrim = ltrim($after);
        if (preg_match('/:\s*$/u', $beforeTrim)) {
            $explanation = 'Слова автора перед прямой речью отделяются двоеточием.';
            $clause = recoverAuthorClause($beforeTrim);
            $exampleStart = $start - mb_strlen($clause);
            $example = mb_substr($text, $exampleStart, ($start + mb_strlen($span)) - $exampleStart);
        } elseif (preg_match('/^[,;]?\s*[-–—]\s*[а-яё]/u', $afterTrim)) {
            $explanation = 'Прямая речь перед словами автора; слова автора начинаются со строчной буквы.';
            $example = $span;
        } elseif (preg_match('/[—–]\s*[а-яё]/u', $span)) {
            $explanation = 'Слова автора разрывают прямую речь: кавычки закрываются и открываются вновь.';
            $example = $span;
        } else {
            continue;
        }
        if (mb_strlen($example) > 700) continue;
        $example = trim($example);
        if ($example === '' || !str_contains($text, $example)) continue;
        $items[] = ['quote' => $example, 'explanation' => $explanation];
        if (count($items) >= 2) break;
    }
    return $items;
}

/**
 * Возвращает начало предложения, в котором стоят слова автора перед двоеточием.
 */
function recoverAuthorClause(string $beforeTrim): string
{
    if (!preg_match_all('/(?<=[.!?…])\s+/u', $beforeTrim, $breaks, PREG_OFFSET_CAPTURE)) return $beforeTrim;
    $last = end($breaks[0]);
    if (!is_array($last)) return $beforeTrim;
    $start = mb_strlen(substr($beforeTrim, 0, $last[1]), 'UTF-8');
    return mb_substr($beforeTrim, $start);
}

/**
 * Иноязычные вставки в тексте: латиница (кроме римских цифр и одиночной
 * «i» в выражении «точки над i») и иероглифы.
 */
function foreignTokens(string $text): array
{
    $tokens = [];
    if (preg_match_all('/[A-Za-z]+/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as [$word, $offset]) {
            $lower = mb_strtolower($word);
            $before = substr($text, max(0, $offset - 1), 1);
            $after = substr($text, $offset + strlen($word), 1);
            if ($lower === 'i' && preg_match('/[A-Za-z]/', $before . $after) !== 1) continue;
            if ($word === mb_strtoupper($word) && preg_match('/^[IVXLCDM]+$/', $word) === 1) continue;
            $tokens[$lower] = $word;
        }
    }
    if (preg_match_all('/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{F900}-\x{FAFF}]+/u', $text, $matches)) {
        foreach ($matches[0] as $word) $tokens[$word] = $word;
    }
    return array_values($tokens);
}

/**
 * Устойчивые обороты и смешанные написания: заменяются целиком.
 */
function foreignPhraseReplacements(): array
{
    return [
        'newfound respect for the land he had crossed' => 'новым уважением к земле, которую он пересек',
        'ни рыба nor ни морские волки' => 'ни рыба, ни морские волны',
        'время seemed замедленным' => 'время казалось замедленным',
        'у нас难得的机会' => 'у нас редкая возможность',
        'где р宽宽地 растекалась' => 'где река широко растекалась',
        'людям过去' => 'людям в прошлом',
        'Иван Петрович,感动到几乎说不出话，感激но принял' => 'Иван Петрович, так тронут, что едва говорит, с благодарностью принял',
        '感动到几乎说不出话' => 'так тронут, что едва говорит',
        '感激но принял' => 'с благодарностью принял',
        'только刚刚开始' => 'только что началось',
        'сорвать最后一ые' => 'сорвать последние',
        '最后一ые' => 'последние',
        'он漫步 по' => 'он гулял по',
        'подруга Sophie' => 'подруга София',
        'письмо Sophie' => 'письмо Софии',
        'мы все nodded' => 'мы все кивнули',
        'Дети nodded' => 'Дети кивнули',
        'Лена nodded' => 'Лена кивнула',
        'кивнул и nodded' => 'кивнул и согласился',
        'внутренним compass' => 'внутренним компасом',
        'этого celestialа' => 'этого небесного',
        'на моей tongue' => 'на моем языке',
        'его melody' => 'его мелодию',
        'пропаściach' => 'пропастях',
        'ковертanka' => 'конвертка',
        'карierre' => 'карьере',
        'рucksack' => 'рюкзак',
        'kивнули' => 'кивнули',
        'с me навсегда' => 'со мной навсегда',
        'я arrived у дома' => 'я добрался до дома',
        'онаreflects небо' => 'она отражает небо',
        'на horizon' => 'на горизонт',
        'grand-празднику' => 'большому празднику',
        "outpost'а" => 'аванпоста',
        'но rewarding был' => 'но благодарным был',
    ];
}

/**
 * Отдельные иноязычные слова: заменяются с учётом границ слова.
 */
function foreignWordReplacements(): array
{
    return [
        'outpost' => 'аванпост',
        'nodded' => 'кивнул',
        'suddenly' => 'вдруг',
        'abruptly' => 'внезапно',
        'carefully' => 'тщательно',
        'happily' => 'счастливо',
        'slightly' => 'слегка',
        'trembled' => 'дрожали',
        'desperately' => 'отчаянно',
        'agreed' => 'согласились',
        'caution' => 'осторожность',
        'sturdy' => 'крепкий',
        'nineteenth' => 'девятнадцатого',
        'eccentric' => 'чудаковатый',
        'smaller' => 'меньшие',
        'sentinel' => 'страж',
        'anticipation' => 'предвкушения',
        'surprises' => 'сюрпризы',
        'dusty' => 'пыльной',
        'treasure' => 'сокровище',
        'gleammed' => 'сияли',
        'fragile' => 'хрупким',
        'Sophie' => 'София',
        'rusty' => 'ржавый',
    ];
}

/**
 * Убирает иноязычные вставки из текста: сначала устойчивые обороты,
 * затем отдельные слова.
 */
function repairForeignWords(string $text): string
{
    $phrases = foreignPhraseReplacements();
    uksort($phrases, static fn(string $a, string $b): int => mb_strlen($b) - mb_strlen($a));
    foreach ($phrases as $from => $to) {
        if (str_contains($text, $from)) $text = str_replace($from, $to, $text);
    }
    foreach (foreignWordReplacements() as $from => $to) {
        $pattern = '/(?<![A-Za-zА-Яа-яЁё])' . preg_quote($from, '/') . '(?![A-Za-zА-Яа-яЁё])/ui';
        $text = preg_replace_callback($pattern, static function (array $match) use ($to): string {
            if (preg_match('/^[A-ZА-ЯЁ]/u', $match[0]) !== 1) return $to;
            return mb_strtoupper(mb_substr($to, 0, 1)) . mb_substr($to, 1);
        }, $text) ?? $text;
    }
    return $text;
}

/**
 * Убирает иноязычные вставки из текста и из цитат примеров: цитаты
 * должны оставаться дословными фрагментами текста.
 */
function repairStoryForeignWords(array $story): array
{
    if (!is_string($story['text'] ?? null)) return $story;
    $text = repairForeignWords($story['text']);
    if ($text === $story['text']) return $story;
    $story['text'] = $text;
    if (!is_array($story['rules'] ?? null)) return $story;
    foreach ($story['rules'] as $category => $items) {
        if (!is_array($items)) continue;
        foreach ($items as $index => $item) {
            if (is_array($item) && is_string($item['quote'] ?? null)) {
                $story['rules'][$category][$index]['quote'] = repairForeignWords($item['quote']);
            }
        }
    }
    return $story;
}

function validRuleItems(?array $items, string $rule, string $text): array
{
    $valid = [];
    $seen = [];
    foreach ($items ?? [] as $item) {
        if (!is_array($item) || !is_string($item['quote'] ?? null) || !is_string($item['explanation'] ?? null)) continue;
        $quote = $item['quote'];
        if (trim($quote) === '' || mb_strlen($quote) > 700
            || mb_strlen(trim($item['explanation'])) < 15 || mb_strlen(trim($item['explanation'])) > 1000
            || !str_contains($text, $quote)) continue;
        $lower = mb_strtolower($quote);
        if (in_array($lower, $seen, true)) continue;
        if ($rule === 'direct_speech' && !isDirectSpeechQuote($quote)) continue;
        if ($rule === 'subordinate' && (!str_contains($quote, ',') || !preg_match('/\b(что|чтобы|когда|если|хотя|пока|котор\p{L}*|где|поскольку|как|будто|словно|чей|почему)\b/iu', $quote))) continue;
        if ($rule === 'coordinate' && !preg_match('/,\s+(и|а|но|зато|однако|либо|или|да)\b/iu', $quote)) continue;
        if ($rule === 'nn' && (!preg_match('/^[а-яё]+$/iuD', $quote)
            || !preg_match('/(?<![а-яё])' . preg_quote($quote, '/') . '(?![а-яё])/u', $text))) continue;
        $seen[] = $lower;
        $valid[] = $item;
    }
    return array_slice($valid, 0, 12);
}

function textRuleChecks(string $text): array
{
    return [
        'participles' => preg_match('/[а-яё]+(ущ|ющ|ащ|ящ|вш)(ий|ая|ое|ые|ую|юю|их|им|ими|его|ему|ом|ой|ей)\b/iu', $text) === 1
            && preg_match('/[а-яё]{2,}(учи|ючи|вши|вшись)\b/iu', $text) === 1,
        'dash' => preg_match('/(?<=\s)[—–](?=\s)/u', $text) === 1,
        'colon' => preg_match('/[а-яё]\s*:(?=\s|«|"|„|“)/iu', $text) === 1,
        'homogeneous' => preg_match('/,\s*(?:а|но|или|да)\s+[а-яё]/iu', $text) === 1
            || preg_match('/(?:^|[\s,(])(?:и|ни|или)\s+[а-яё][^.!?]{0,60}?(?:и|ни|или)\s+[а-яё]/iu', $text) === 1
            || preg_match('/[а-яё]+,\s[а-яё]+,\s(?:и\s)?[а-яё]+/iu', $text) === 1,
        'particle_ne' => preg_match('/(?=.*(?<![а-яё])не\s+[а-яё]+)(?=.*(?<![а-яё])(?:негде|некуда|неоткуда|некогда|нехотя|незачем|нельзя|недолго|недалеко|недавно|непременно|неправильно|несколько|нечего|некого)(?![а-яё]))/ius', $text) === 1,
    ];
}

function validateStory(array $story, ?int $maxLength = null, ?string $model = null, bool $allowForeign = false): array
{
    if (SKIP_STORY_VALIDATION === true) {
        $story['title'] = trim((string) ($story['title'] ?? ''));
        $story['text'] = trim(str_replace(["\r\n", "\r"], "\n", (string) ($story['text'] ?? '')));
        $story['characterCount'] = mb_strlen($story['text']);
        generationErrorLog('Totdict: SKIP_STORY_VALIDATION=true — проверки пропущены, длина=' . $story['characterCount'], $model);
        return $story;
    }

    if (!is_string($story['title'] ?? null) || mb_strlen(trim($story['title'])) < 2 || mb_strlen($story['title']) > 120
        || !is_string($story['text'] ?? null) || !is_array($story['rules'] ?? null)) {
        throw new GenerationFailure('invalid_story', 'ИИ вернул неполный текст. Создайте другую историю.');
    }
    $story['title'] = trim($story['title']);
    $story['text'] = trim(str_replace(["\r\n", "\r"], "\n", $story['text']));
    // Иноязычные вставки исправляются на месте: текст и цитаты примеров
    // заменяются одним и тем же правилом, поэтому цитаты остаются
    // дословными фрагментами текста.
    $story = repairStoryForeignWords($story);
    $foreign = foreignTokens($story['text']);
    $length = mb_strlen($story['text']);
    $maxLength ??= STORY_MAX_LENGTH;
    if ($length < STORY_MIN_LENGTH || $length > $maxLength) {
        generationErrorLog(sprintf(
            'Totdict: invalid_length title=%s actual=%d (need %d..%d) head=%s tail=%s',
            $story['title'],
            $length,
            STORY_MIN_LENGTH,
            $maxLength,
            mb_substr($story['text'], 0, 200),
            mb_substr($story['text'], -200),
        ), $model);
        throw new GenerationFailure(
            'invalid_length',
            'ИИ не соблюдает объём ' . STORY_MIN_LENGTH . '–' . $maxLength . ' знаков (фактически: ' . $length . '). Текст не принят; попробуйте создать новую историю.'
        );
    }
    if (preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F]/u', $story['text'])
        || preg_match_all('/[а-яё]/iu', $story['text']) < $length * 0.55) {
        throw new GenerationFailure('invalid_story', 'ИИ вернул текст неподходящего формата или языка. Создайте другую историю.');
    }
    if ($foreign !== [] && !$allowForeign) {
        generationErrorLog('Totdict: иноязычные вставки [' . implode(', ', array_slice($foreign, 0, 10))
            . '] title=' . $story['title'], $model);
        throw new GenerationFailure('foreign_words',
            'В тексте остались иноязычные слова (' . implode(', ', array_slice($foreign, 0, 3))
            . '). Текст не принят; попробуйте создать новую историю.');
    }

    $passed = [];
    $failed = [];
    $cleanRules = [];
    foreach (['direct_speech' => 1, 'subordinate' => 2, 'coordinate' => 2] as $rule => $minimum) {
        $raw = $story['rules'][$rule] ?? null;
        $items = validRuleItems(is_array($raw) ? $raw : null, $rule, $story['text']);
        if ($rule === 'direct_speech' && count($items) < $minimum) {
            foreach (recoverDirectSpeechItems($story['text']) as $recovered) {
                if (count($items) >= 2) break;
                $duplicate = false;
                foreach ($items as $item) {
                    if (($item['quote'] ?? null) === $recovered['quote']) { $duplicate = true; break; }
                }
                if (!$duplicate) $items[] = $recovered;
            }
        }
        if (count($items) >= $minimum) {
            $cleanRules[$rule] = $items;
            $passed[] = $rule;
        } else {
            $failed[] = $rule;
        }
    }
    $nnItems = validRuleItems(is_array($story['rules']['nn'] ?? null) ? $story['rules']['nn'] : null, 'nn', $story['text']);
    $nnLower = array_map(static fn(array $item): string => mb_strtolower($item['quote']), $nnItems);
    $double = count(array_filter($nnLower, static fn(string $word): bool => str_contains($word, 'нн')));
    $single = count(array_filter($nnLower, static fn(string $word): bool => !str_contains($word, 'нн') && str_contains($word, 'н')));
    if ($double >= 3 && $single >= 2) {
        $cleanRules['nn'] = $nnItems;
        $passed[] = 'nn';
    } else {
        $failed[] = 'nn';
    }
    foreach (textRuleChecks($story['text']) as $check => $ok) {
        if ($ok) {
            $passed[] = $check;
        } else {
            $failed[] = $check;
        }
    }

    if (count($passed) < MIN_PASSED_RULE_CHECKS || $cleanRules === []) {
        generationErrorLog('Totdict: checks ' . count($passed) . '/9 passed=[' . implode(', ', $passed)
            . '] failed=[' . implode(', ', $failed) . '] title=' . $story['title'], $model);
        throw new GenerationFailure('insufficient_rules',
            'Пройдено только ' . count($passed) . ' проверок из 9 (нужно не менее ' . MIN_PASSED_RULE_CHECKS
            . ' и хотя бы один раздел с примерами). Текст не принят; попробуйте создать новую историю.');
    }
    generationErrorLog('Totdict: checks ' . count($passed) . '/9 accepted, pruned=[' . implode(', ', $failed) . '] title=' . $story['title'], $model);
    $story['rules'] = $cleanRules;
    $story['characterCount'] = $length;
    return $story;
}

function storyFromModelText(string $text, string $label, ?string $model = null, bool $allowForeign = false): array
{
    $text = trim($text);
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```(?:json)?\s*\n?/i', '', $text);
        $text = preg_replace('/\n?```\s*$/D', '', $text);
        $text = trim($text);
    }
    try {
        $story = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($story)) throw new JsonException('Expected object');
        return validateStory($story, null, $model, $allowForeign);
    } catch (JsonException $error) {
        throw new GenerationFailure('invalid_response', $label . ' вернула некорректный JSON. Текст не сохранён.');
    }
}

function parseChatResponse(string $body, string $label = 'Локальная модель', ?string $model = null, bool $allowForeign = false): array
{
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $choice = $response['choices'][0] ?? null;
        if (!is_array($response) || !empty($response['error']) || !is_array($choice)) {
            throw new GenerationFailure('invalid_response', $label . ' вернула некорректный ответ Chat Completions.');
        }
        $reasoning = $choice['message']['reasoning_content'] ?? null;
        if (is_string($reasoning) && $reasoning !== '') {
            generationErrorLog('Totdict: ' . $label . ' reasoning tail: ' . mb_substr($reasoning, -2000), $model);
        }
        if (($choice['finish_reason'] ?? '') !== 'stop') {
            throw new GenerationFailure('incomplete', $label . ' не завершила ответ. Увеличьте лимит токенов модели.', 502);
        }
        $text = $choice['message']['content'] ?? null;
        if (!is_string($text) || $text === '' || !empty($choice['message']['refusal'])) {
            throw new GenerationFailure('invalid_response', $label . ' не вернула текст рассказа.');
        }
        return storyFromModelText($text, $label, $model, $allowForeign);
    } catch (JsonException $error) {
        throw new GenerationFailure('invalid_response', $label . ' вернула некорректный JSON. Текст не сохранён.');
    }
}

function parseCohereResponse(string $body, ?string $model = null, bool $allowForeign = false): array
{
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !empty($response['error']) || !is_array($response['message'] ?? null)) {
            throw new GenerationFailure('invalid_response', 'Cohere вернула некорректный ответ Chat API.');
        }
    } catch (JsonException $error) {
        throw new GenerationFailure('invalid_response', 'Cohere вернула некорректный JSON. Текст не сохранён.');
    }

    $finishReason = $response['finish_reason'] ?? '';
    if ($finishReason === 'MAX_TOKENS') {
        throw new GenerationFailure('incomplete', 'Cohere не завершила ответ. Увеличьте COHERE_MAX_TOKENS.', 502);
    }
    if ($finishReason !== 'COMPLETE') {
        throw new GenerationFailure('incomplete', 'Cohere не завершила ответ (finish_reason=' . $finishReason . ').', 502);
    }
    $content = $response['message']['content'] ?? null;
    if (is_string($content)) {
        $text = $content;
    } elseif (is_array($content)) {
        $parts = [];
        foreach ($content as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'text' && is_string($item['text'] ?? null)) {
                $parts[] = $item['text'];
            }
        }
        $text = implode('', $parts);
    } else {
        $text = '';
    }
    if ($text === '') {
        throw new GenerationFailure('invalid_response', 'Cohere не вернула текст рассказа.');
    }
    return storyFromModelText($text, 'Cohere', $model, $allowForeign);
}

function parseYandexResponse(string $body, ?string $model = null, bool $allowForeign = false): array
{
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !empty($response['error'])) {
            throw new GenerationFailure('invalid_response', 'Yandex GPT вернула некорректный ответ Responses API.');
        }
    } catch (JsonException $error) {
        throw new GenerationFailure('invalid_response', 'Yandex GPT вернула некорректный JSON. Текст не сохранён.');
    }

    $status = (string) ($response['status'] ?? '');
    if ($status === 'incomplete') {
        $reason = (string) ($response['incomplete_details']['reason'] ?? '');
        $reasoningItems = 0;
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'reasoning') {
                $reasoningItems++;
            }
        }
        $outputTokens = (int) ($response['usage']['output_tokens'] ?? 0);
        $reasoningTokens = (int) ($response['usage']['output_tokens_details']['reasoning_tokens'] ?? 0);
        generationErrorLog(sprintf(
            'Totdict: yandex_incomplete reason=%s output_tokens=%d reasoning_tokens=%d reasoning_items=%d',
            $reason,
            $outputTokens,
            $reasoningTokens,
            $reasoningItems,
        ), $model);
        if ($reason === 'max_output_tokens') {
            if ($reasoningTokens > 0 && $reasoningTokens === $outputTokens) {
                throw new GenerationFailure('incomplete', 'Yandex GPT потратила весь max_output_tokens на reasoning и не начала ответ. Выберите другую модель.', 502);
            }
            throw new GenerationFailure('incomplete', 'Yandex GPT исчерпала max_output_tokens. Ответ не завершён; проверьте YANDEX_MAX_TOKENS и YANDEX_REASONING_EFFORT или выберите другую модель.', 502);
        }
        throw new GenerationFailure('incomplete', 'Yandex GPT не завершила ответ (status=incomplete, reason=' . $reason . ').', 502);
    }
    if ($status !== 'completed') {
        throw new GenerationFailure('incomplete', 'Yandex GPT не завершила ответ (status=' . $status . ').', 502);
    }

    $parts = [];
    $output = is_array($response['output'] ?? null) ? $response['output'] : [];
    foreach ($output as $item) {
        if (!is_array($item) || ($item['type'] ?? '') !== 'message') {
            continue;
        }
        $contentItems = is_array($item['content'] ?? null) ? $item['content'] : [];
        foreach ($contentItems as $content) {
            if (is_array($content) && ($content['type'] ?? '') === 'output_text' && is_string($content['text'] ?? null)) {
                $parts[] = $content['text'];
            }
        }
    }
    $text = implode('', $parts);
    if ($text === '') {
        throw new GenerationFailure('invalid_response', 'Yandex GPT не вернула текст рассказа.');
    }
    return storyFromModelText($text, 'Yandex GPT', $model, $allowForeign);
}

function parseOllamaResponse(string $body, ?string $model = null, bool $allowForeign = false): array
{
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !empty($response['error']) || !is_array($response['message'] ?? null)) {
            throw new GenerationFailure('invalid_response', 'Ollama вернула некорректный ответ Chat API.');
        }
    } catch (JsonException $error) {
        throw new GenerationFailure('invalid_response', 'Ollama вернула некорректный JSON. Текст не сохранён.');
    }

    if (($response['done'] ?? false) !== true) {
        throw new GenerationFailure('incomplete', 'Ollama не завершила ответ.', 502);
    }
    $finishReason = (string) ($response['done_reason'] ?? 'stop');
    if ($finishReason === 'length') {
        throw new GenerationFailure('incomplete', 'Ollama не завершила ответ. Увеличьте OLLAMA_MAX_TOKENS.', 502);
    }
    if ($finishReason !== 'stop') {
        throw new GenerationFailure('incomplete', 'Ollama не завершила ответ (done_reason=' . $finishReason . ').', 502);
    }
    $text = $response['message']['content'] ?? null;
    if (!is_string($text) || $text === '') {
        throw new GenerationFailure('invalid_response', 'Ollama не вернула текст рассказа.');
    }
    return storyFromModelText($text, 'Ollama', $model, $allowForeign);
}

function recordCohereUsage(string $body, array $config): void
{
    try {
        $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return;
    }
    if (!is_array($response) || !is_array($response['usage'] ?? null)) {
        return;
    }
    $tokens = is_array($response['usage']['tokens'] ?? null) ? $response['usage']['tokens'] : [];
    $billed = is_array($response['usage']['billed_units'] ?? null) ? $response['usage']['billed_units'] : [];
    $input = max(0, (int) ($tokens['input_tokens'] ?? 0));
    $output = max(0, (int) ($tokens['output_tokens'] ?? 0));
    $billedInput = max(0, (int) ($billed['input_tokens'] ?? 0));
    $billedOutput = max(0, (int) ($billed['output_tokens'] ?? 0));
    $total = $input + $output;
    $billedTotal = $billedInput + $billedOutput;
    if ($total === 0 && $billedTotal === 0) {
        return;
    }

    $record = [
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'month' => gmdate('Y-m'),
        'model' => (string) ($config['model'] ?? ''),
        'request_id' => is_string($response['id'] ?? null) ? $response['id'] : null,
        'input_tokens' => $input,
        'output_tokens' => $output,
        'total_tokens' => $total,
        'billed_input_tokens' => $billedInput,
        'billed_output_tokens' => $billedOutput,
        'billed_total_tokens' => $billedTotal,
    ];
    $path = (string) ($config['usage_file'] ?? COHERE_USAGE_FILE);
    if ($path === '') {
        return;
    }
    $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
        generationErrorLog('Totdict: не удалось записать учёт Cohere в ' . $path, (string) ($config['model'] ?? ''));
    }
}

function generationPayload(array $config, string $genre, ?string $prompt = null): array
{
    $prompt ??= generationPrompt($genre);
    if ($config['provider'] === 'yandex') {
        $schema = storySchema();
        $schema['properties']['text']['minLength'] = 2300;
        $schema['properties']['text']['maxLength'] = STORY_MAX_LENGTH;
        $payload = [
            'model' => 'gpt://' . $config['folder_id'] . '/' . $config['model'],
            'temperature' => $config['temperature'],
            'instructions' => 'Ты редактор русских учебных текстов. Следуй заданию и верни только JSON по указанной схеме.',
            'input' => $prompt,
            'max_output_tokens' => $config['max_tokens'],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'russian_practice',
                    'strict' => true,
                    'schema' => $schema,
                ],
            ],
        ];
        if ($config['reasoning_effort'] !== null) {
            $payload['reasoning'] = ['effort' => $config['reasoning_effort']];
        }
        return $payload;
    }
    if ($config['provider'] === 'ollama') {
        return [
            'model' => $config['model'],
            'messages' => [
                ['role' => 'system', 'content' => 'Ты редактор русских учебных текстов. Следуй заданию и верни только JSON по указанной схеме.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'stream' => false,
            'format' => storySchema(),
            'options' => [
                'temperature' => $config['temperature'],
                'num_predict' => $config['max_tokens'],
            ],
        ];
    }

    $payload = [
        'model' => $config['model'],
        'messages' => [
            ['role' => 'system', 'content' => 'Ты редактор русских учебных текстов. Следуй заданию и верни только JSON по указанной схеме.'],
            ['role' => 'user', 'content' => $prompt],
        ],
        'stream' => false,
        'temperature' => $config['temperature'],
        'max_tokens' => $config['max_tokens'],
    ];
    if ($config['provider'] === 'cohere') {
        $payload['response_format'] = ['type' => 'json_object', 'json_schema' => storySchema()];
        $payload['thinking'] = ['type' => $config['thinking'] ? 'enabled' : 'disabled'];
    } else {
        $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'russian_practice', 'strict' => true, 'schema' => storySchema()]];
        if ($config['provider'] === 'local') {
            $payload['chat_template_kwargs'] = ['enable_thinking' => $config['thinking']];
        } elseif ($config['provider'] === 'zai') {
            $payload['thinking'] = ['type' => $config['thinking'] ? 'enabled' : 'disabled'];
        }
    }
    return $payload;
}

function generationEndpoint(array $config): string
{
    $path = match ($config['provider']) {
        'cohere' => '/chat',
        'yandex' => '/responses',
        'ollama' => '/api/chat',
        default => '/chat/completions',
    };
    return $config['base_url'] . $path;
}

function generationHeaders(array $config): array
{
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($config['api_key'] !== null && $config['api_key'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $config['api_key'];
    }
    if ($config['provider'] === 'yandex') {
        $headers[] = 'OpenAI-Project: ' . $config['folder_id'];
    }
    return $headers;
}

function requestGenerationApi(array $config, array $payload): string
{
    $endpoint = generationEndpoint($config);
    $headers = generationHeaders($config);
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
    curl_close($curl);

    if ($ok === false) {
        generationErrorLog('Totdict: transport_error curl_errno=' . $errno . ' timeout=' . $config['timeout'], $config['model']);
        throw new GenerationFailure('transport_error', $errno === CURLE_OPERATION_TIMEDOUT
            ? $config['label'] . ' не ответила за ' . $config['timeout'] . ' секунд. Текст не сохранён.'
            : 'Не удалось связаться с ' . $config['label'] . '. Проверьте адрес API и сетевое подключение.', 504);
    }
    if (in_array($http, [401, 403, 498], true)) {
        $message = $config['provider'] === 'yandex'
            ? 'Yandex GPT API отклонила доступ. Проверьте YANDEX_API_KEY и YANDEX_FOLDER_ID.'
            : ($config['api_key'] === null
                ? $config['label'] . ' отклонила доступ. Проверьте настройки сервера.'
                : $config['label'] . ' API отклонила ключ. Проверьте ' . $config['key_name'] . '.');
        throw new GenerationFailure('provider_auth', $message, 502);
    }
    if ($http === 429) {
        throw new GenerationFailure('provider_limit', 'Превышен лимит запросов к ' . $config['label'] . ' API. Подождите немного и попробуйте снова.', 503);
    }
    if ($http < 200 || $http >= 300) {
        generationErrorLog('Totdict: ' . $config['label'] . ' API HTTP ' . $http . ' body: ' . mb_substr($body, 0, 1000), $config['model']);
        throw new GenerationFailure('provider_error', $config['label'] . ' API отклонила запрос (HTTP ' . $http . '). Проверьте имя модели и параметры ' . $config['prefix'] . '_*.');
    }
    return $body;
}

function parseModelBody(array $config, string $body, bool $allowForeign = false): array
{
    if ($config['provider'] === 'cohere') {
        try {
            return parseCohereResponse($body, $config['model'], $allowForeign);
        } finally {
            recordCohereUsage($body, $config);
        }
    }
    if ($config['provider'] === 'yandex') {
        return parseYandexResponse($body, $config['model'], $allowForeign);
    }
    if ($config['provider'] === 'ollama') {
        return parseOllamaResponse($body, $config['model'], $allowForeign);
    }
    return parseChatResponse($body, $config['label'], $config['model'], $allowForeign);
}

/**
 * Задание на исправление иноязычных вставок: модель возвращает тот же
 * JSON с исправленным текстом и примерами.
 */
function repairPrompt(array $story, array $foreign): string
{
    $words = implode(', ', array_map(static fn(string $word): string => '«' . $word . '»', $foreign));
    $text = (string) ($story['text'] ?? '');
    $rules = json_encode($story['rules'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return <<<PROMPT
Ты редактор русских учебных текстов. В тексте остались иноязычные вставки: {$words}.
Замени каждую иноязычную вставку подходящим по смыслу русским словом или выражением. Весь остальной текст, его объём, сюжет и языковые конструкции оставь без изменений. Римские цифры (например, XVIII) и одиночная «i» в выражении «точки над i» иноязычными вставками не считаются — их не меняй.
Верни тот же JSON по указанной схеме: title, text, rules. В rules.direct_speech, rules.subordinate, rules.coordinate по два объекта: quote — ТОЧНАЯ цитата полного предложения из ИСПРАВЛЕННОГО text; explanation — краткое верное объяснение правила. В rules.nn ровно шесть объектов: четыре отдельных слова с НН из text и два прилагательных с одной Н; explanation объясняет конкретное написание. Все quote должны встречаться в text дословно, с тем же регистром. Не выводи рассуждения — верни только один валидный JSON-объект.

Текст для исправления:
{$text}

Примеры из прежней версии текста (цитаты приведи в соответствие с исправленным текстом):
{$rules}
PROMPT;
}

/**
 * Повторный запрос к модели: исправить иноязычные вставки в готовом тексте.
 */
function repairStoryWithModel(array $config, array $story, array $foreign, string $genre): array
{
    generationLog('Модель: ' . $config['label'] . ' / ' . $config['model']
        . '. Исправление иноязычных вставок: ' . implode(', ', array_slice($foreign, 0, 10)));
    $body = requestGenerationApi($config, generationPayload($config, $genre, repairPrompt($story, $foreign)));
    return parseModelBody($config, $body);
}

function generateStory(array $config, string $genre): array
{
    generationLog('Модель: ' . $config['label'] . ' / ' . $config['model']
        . '. Начата генерация (max_tokens=' . $config['max_tokens'] . ', timeout=' . $config['timeout']
        . ($config['provider'] === 'yandex' ? ', reasoning_effort=' . ($config['reasoning_effort'] ?? 'default') : '') . ').');
    $body = requestGenerationApi($config, generationPayload($config, $genre));
    // Сначала разбор без жёсткого отказа по иноязычным вставкам: словарь
    // уже починил известные случаи, а неизвестные попробуем исправить запросом.
    $story = parseModelBody($config, $body, true);
    $foreign = foreignTokens((string) ($story['text'] ?? ''));
    if ($foreign !== []) {
        generationErrorLog('Totdict: иноязычные вставки в готовом тексте: ' . implode(', ', array_slice($foreign, 0, 10)));
        try {
            $story = repairStoryWithModel($config, $story, $foreign, $genre);
        } catch (Throwable $error) {
            // Модель не справилась с починкой: остаётся словарная версия,
            // строгая проверка отклонит текст, если вставки остались.
            generationErrorLog('Totdict: починка моделью не удалась: ' . $error->getMessage());
            $story = validateStory($story, null, $config['model'] ?? null);
        }
    }
    $story['genre'] = $genre;
    $story['source'] = 'ai';
    return $story;
}
