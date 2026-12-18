<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/generation.php';
$rawFixture = stream_get_contents(STDIN);
if (trim((string) $rawFixture) === '') {
    $rawFixture = file_get_contents(__DIR__ . '/fixtures/story.json');
    check(is_string($rawFixture) && $rawFixture !== '', 'Bundled story fixture is available');
}
$fixture = json_decode($rawFixture, true, 32, JSON_THROW_ON_ERROR);
$passed = 0;
function check(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) throw new RuntimeException($message);
    $passed++;
    echo "PASS: {$message}\n";
}
function rejected(callable $callback, string $code, string $message): void
{
    try { $callback(); }
    catch (GenerationFailure $error) { check($error->publicCode === $code, $message); return; }
    throw new RuntimeException('Expected rejection: ' . $message);
}
$validated = validateStory($fixture);
check($validated['characterCount'] === mb_strlen($fixture['text']), 'Valid story and Unicode character count');
check(preg_match('/^\[\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}\] /D', generationLogLine('test')) === 1, 'Generation log lines include Moscow timestamps');
$wire = json_encode(['choices' => [[
    'finish_reason' => 'stop',
    'message' => ['role' => 'assistant', 'content' => json_encode($fixture, JSON_UNESCAPED_UNICODE)],
]]], JSON_UNESCAPED_UNICODE);
check(parseChatResponse($wire)['text'] === $fixture['text'], 'Chat Completions content parsed');
$cohereWire = json_encode(['finish_reason' => 'COMPLETE', 'message' => ['content' => [
    ['type' => 'thinking', 'thinking' => 'Служебные рассуждения'],
    ['type' => 'text', 'text' => json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(parseCohereResponse($cohereWire)['text'] === $fixture['text'], 'Cohere v2 text content parsed and thinking ignored');
$cohereStringWire = json_encode(['finish_reason' => 'COMPLETE', 'message' => ['content' => json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(parseCohereResponse($cohereStringWire)['text'] === $fixture['text'], 'Cohere string content accepted');
rejected(fn() => parseCohereResponse('{"finish_reason":"MAX_TOKENS","message":{"content":[]}}'), 'incomplete', 'Cohere token limit rejection');
rejected(fn() => parseCohereResponse('{broken'), 'invalid_response', 'Malformed Cohere JSON rejected');
$storyJson = json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$yandexWire = json_encode([
    'status' => 'completed',
    'output' => [
        ['type' => 'reasoning', 'summary' => []],
        ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $storyJson]]],
    ],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(parseYandexResponse($yandexWire)['text'] === $fixture['text'], 'Yandex Responses API text parsed');
rejected(fn() => parseYandexResponse('{broken'), 'invalid_response', 'Malformed Yandex JSON rejected');
rejected(fn() => parseYandexResponse('{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"},"output":[]}'), 'incomplete', 'Yandex token limit rejection');
try {
    parseYandexResponse('{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"},"usage":{"output_tokens":4000,"output_tokens_details":{"reasoning_tokens":4000}},"output":[{"type":"reasoning"}]}');
    throw new RuntimeException('Expected reasoning-only token exhaustion');
} catch (GenerationFailure $error) {
    check(str_contains($error->getMessage(), 'весь max_output_tokens на reasoning'), 'Reasoning-only Yandex exhaustion has a specific diagnostic');
}
rejected(fn() => parseYandexResponse('{"status":"failed","output":[]}'), 'incomplete', 'Failed Yandex response rejected');
rejected(fn() => parseYandexResponse('{"status":"completed","output":[]}'), 'invalid_response', 'Missing Yandex output text rejected');
$ollamaWire = json_encode([
    'message' => ['role' => 'assistant', 'content' => $storyJson, 'thinking' => 'Служебные рассуждения'],
    'done' => true,
    'done_reason' => 'stop',
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(parseOllamaResponse($ollamaWire)['text'] === $fixture['text'], 'Ollama chat content parsed and thinking ignored');
rejected(fn() => parseOllamaResponse('{broken'), 'invalid_response', 'Malformed Ollama JSON rejected');
rejected(fn() => parseOllamaResponse('{"message":{"content":""},"done":false}'), 'incomplete', 'Unfinished Ollama response rejected');
rejected(fn() => parseOllamaResponse('{"message":{"content":""},"done":true,"done_reason":"length"}'), 'incomplete', 'Ollama token limit rejection');
$usagePath = tempnam(sys_get_temp_dir(), 'totdict-cohere-usage-');
$usageWire = json_encode([
    'id' => 'cohere-request-test',
    'finish_reason' => 'MAX_TOKENS',
    'message' => ['content' => []],
    'usage' => [
        'tokens' => ['input_tokens' => 1200, 'output_tokens' => 800],
        'billed_units' => ['input_tokens' => 1000, 'output_tokens' => 600],
    ],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
recordCohereUsage($usageWire, ['model' => 'test-model', 'usage_file' => $usagePath, 'api_key' => 'test-secret-api-key']);
$usageLines = file($usagePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
check(is_array($usageLines) && count($usageLines) === 1, 'Cohere usage is appended to the local ledger');
$usageRecord = json_decode($usageLines[0], true, 64, JSON_THROW_ON_ERROR);
check($usageRecord['input_tokens'] === 1200 && $usageRecord['output_tokens'] === 800 && $usageRecord['total_tokens'] === 2000, 'Cohere token usage is recorded');
check($usageRecord['billed_total_tokens'] === 1600 && $usageRecord['request_id'] === 'cohere-request-test', 'Cohere billed units and request ID are recorded');
check(!str_contains($usageLines[0], 'test-secret-api-key') && !str_contains($usageLines[0], 'prompt'), 'Cohere ledger contains no credentials or prompt data');
unlink($usagePath);
rejected(fn() => parseChatResponse('{broken'), 'invalid_response', 'Malformed API JSON rejected');
rejected(fn() => parseChatResponse('{"choices":[{"finish_reason":"length","message":{"content":"{}"}}]}'), 'incomplete', 'Truncated completion rejected');
rejected(fn() => parseChatResponse('{"choices":[{"finish_reason":"stop","message":{"content":null,"refusal":"No"}}]}'), 'invalid_response', 'Refusal rejected');
rejected(fn() => parseChatResponse('{"choices":[]}'), 'invalid_response', 'Missing choices rejected');
rejected(fn() => parseChatResponse('null'), 'invalid_response', 'Null response rejected');
rejected(fn() => parseChatResponse('{"status":"completed","output":[]}'), 'invalid_response', 'Old Responses protocol rejected');
rejected(fn() => parseChatResponse('{"choices":[{"finish_reason":"stop","message":{"content":"not json"}}]}'), 'invalid_response', 'Non-JSON completion rejected');
$short = $fixture; $short['text'] = 'Мало текста.';
rejected(fn() => validateStory($short), 'invalid_length', 'Short text rejected');
$long = $fixture; $long['text'] = str_repeat('текст ', 1000);
rejected(fn() => validateStory($long), 'invalid_length', 'Long text rejected');
// Мягкий допуск (>=3 из 9): сломанная категория вырезается, текст принимается.
$missing = $fixture; unset($missing['rules']['coordinate']);
$validatedMissing = validateStory($missing);
check(!isset($validatedMissing['rules']['coordinate']) && count($validatedMissing['rules']) === 3, 'Missing category pruned, story accepted');
$forged = $fixture; $forged['rules']['subordinate'][0]['quote'] = 'Этого предложения нет в рассказе.';
check(!isset(validateStory($forged)['rules']['subordinate']), 'Category with invented evidence pruned');
$duplicate = $fixture; $duplicate['rules']['coordinate'][1] = $duplicate['rules']['coordinate'][0];
check(!isset(validateStory($duplicate)['rules']['coordinate']), 'Category with duplicated evidence pruned');
$nn = $fixture; $nn['rules']['nn'] = [];
check(!isset(validateStory($nn)['rules']['nn']), 'Empty NN category pruned');
$noQuotes = $fixture;
$noQuotes['text'] = str_replace(['«', '»'], '', $noQuotes['text']);
$noQuotes['rules']['direct_speech'] = [];
check(!isset(validateStory($noQuotes)['rules']['direct_speech']), 'Story without quotation marks loses the direct speech category');
$empty = $fixture;
foreach (['direct_speech', 'subordinate', 'coordinate', 'nn'] as $key) { $empty['rules'][$key] = []; }
$validatedEmpty = validateStory($empty);
check(count($validatedEmpty['rules']['direct_speech'] ?? []) >= 1, 'Direct speech example is synthesized from the text when the model returns no examples');
$emptyNoQuotes = $noQuotes;
foreach (['direct_speech', 'subordinate', 'coordinate', 'nn'] as $key) { $emptyNoQuotes['rules'][$key] = []; }
rejected(fn() => validateStory($emptyNoQuotes), 'insufficient_rules', 'No valid example categories rejected');
$markup = $fixture; $markup['text'] .= '<script>x</script>';
rejected(fn() => validateStory($markup), 'invalid_story', 'HTML output rejected');
check(storySchema()['properties']['rules']['required'] === ['direct_speech', 'subordinate', 'coordinate', 'nn'], 'Schema requires all four rule categories');
check(4 + count(textRuleChecks($fixture['text'])) === 9, 'Four example categories and five text checks make nine rules');
check(textRuleChecks('Он не знал ответа, но негде не было покоя.')['particle_ne'], 'Separate and merged particle не satisfy the ninth check');
check(textRuleChecks('Он не знал ответа, но спорить было нельзя.')['particle_ne'], 'Merged predicative нельзя counts as a different part of speech');
check(!textRuleChecks('Он не знал ответа и не понял вопроса.')['particle_ne'], 'Only separate particle не does not satisfy the ninth check');
check(MIN_PASSED_RULE_CHECKS === 3, 'Soft threshold remains three of nine');
// Форматы кавычек равнозначны: « » и " принимаются одинаково.
$straight = $fixture;
$straight['text'] = strtr($straight['text'], ['«' => '"', '»' => '"', '„' => '"', '“' => '"', '”' => '"']);
$straight['rules']['direct_speech'] = array_map(static function (array $item): array {
    $item['quote'] = strtr($item['quote'], ['«' => '"', '»' => '"', '„' => '"', '“' => '"', '”' => '"']);
    return $item;
}, $straight['rules']['direct_speech']);
$validatedStraight = validateStory($straight);
check(count($validatedStraight['rules']['direct_speech'] ?? []) === count($fixture['rules']['direct_speech']), 'Straight double quotes are accepted like guillemets');
check(count(validateStory($fixture)['rules']['direct_speech'] ?? []) === 2, 'Guillemet examples stay in the rule set');
$recovered = $fixture;
unset($recovered['rules']['direct_speech']);
$validatedRecovered = validateStory($recovered);
check(count($validatedRecovered['rules']['direct_speech'] ?? []) >= 1, 'Direct speech example is recovered from the text when the model omits it');
$recoveredStraight = $straight;
unset($recoveredStraight['rules']['direct_speech']);
$validatedRecoveredStraight = validateStory($recoveredStraight);
check(count($validatedRecoveredStraight['rules']['direct_speech'] ?? []) >= 1, 'Direct speech example is recovered from text with straight quotes');
check(hasQuotedSpeech('Он сказал: "Привет"') && hasQuotedSpeech('Он сказал: «Привет»'), 'Both quote formats are detected');
check(!hasQuotedSpeech('Он сказал: «Привет'), 'Unclosed quotation is not treated as direct speech');
check(isDirectSpeechQuote('Он сказал: "Привет".'), 'Direct speech with straight quotes is recognised');
check(isDirectSpeechQuote('"Привет", — сказал он.'), 'Direct speech before author words with a dash is recognised');
check(isDirectSpeechQuote('«Добро пожаловать, старик», сказал старик.'), 'Direct speech without colon and dash is accepted');
check(textRuleChecks('Он сказал: "Привет"')['colon'], 'Colon before straight quotes counts as a colon');
check(textRuleChecks('Он сказал: «Привет»')['colon'], 'Colon before guillemets counts as a colon');
check(str_contains(generationPrompt('Детектив'), '«»)'), 'Prompt mentions guillemets');
check(str_contains(generationPrompt('Детектив'), 'прямые двойные кавычки'), 'Prompt allows straight double quotes');
// Иноязычные вставки: известные случаи чинятся по словарю, неизвестные — отказ.
check(in_array('nodded', foreignTokens('Он кивнул и said "nodded"'), true), 'English word detected');
check(foreignTokens('Расставить все точки над i') === [], 'Standalone i is not a foreign word');
check(foreignTokens('Издание поэта XVIII века') === [], 'Roman numerals are not foreign words');
check(foreignTokens('Мы помогаем людям过去') === ['过去'], 'CJK fragment detected');
check(repairForeignWords('— Я nodded, и я понял') === '— Я кивнул, и я понял', 'Known English word repaired');
check(repairForeignWords('Инструмент был rusty, но он работал') === 'Инструмент был ржавый, но он работал', 'Rusted tool repaired');
check(repairForeignWords('Ветер не шептал о пропаściach') === 'Ветер не шептал о пропастях', 'Mixed-script word repaired');
$foreignStory = $fixture;
$foreignStory['text'] = $fixture['text'] . ' Наконец он nodded.';
$validatedForeign = validateStory($foreignStory);
check(!str_contains($validatedForeign['text'], 'nodded') && str_contains($validatedForeign['text'], 'кивнул'), 'Foreign word removed from the story');
$unknownStory = $fixture;
$unknownStory['text'] = $fixture['text'] . ' И тут же zzzword.';
rejected(fn() => validateStory($unknownStory), 'foreign_words', 'Unknown foreign word rejected');
$lenient = validateStory($unknownStory, null, null, true);
check(str_contains($lenient['text'], 'zzzword'), 'Lenient mode keeps unknown foreign words for the model to fix');
check(str_contains(generationPrompt('Фэнтези'), 'Не цитируй'), 'Prompt excludes borrowed works');
check(str_contains(generationPrompt('Фэнтези'), 'строго от 2300 до 3100') && str_contains(generationPrompt('Фэнтези'), 'не менее 32 предложений'), 'Prompt length matches validation and requires substantive paragraphs');
$configPath = tempnam(sys_get_temp_dir(), 'totdict-llm-test-');
file_put_contents($configPath, "<?php return [];\n");
putenv('TOTDICT_LLM_CONFIG_FILE=' . $configPath);
foreach ([
    'GENERATOR_PROVIDER', 'LOCAL_LLM_BASE_URL', 'LOCAL_LLM_MODEL', 'LOCAL_LLM_THINKING', 'LOCAL_LLM_MAX_TOKENS', 'LOCAL_LLM_TEMPERATURE', 'LOCAL_LLM_TIMEOUT',
    'ZAI_API_KEY', 'ZAI_BASE_URL', 'ZAI_MODEL', 'ZAI_THINKING', 'ZAI_MAX_TOKENS', 'ZAI_TEMPERATURE', 'ZAI_TIMEOUT',
    'YANDEX_API_KEY', 'YANDEX_FOLDER_ID', 'YANDEX_BASE_URL', 'YANDEX_MODEL', 'YANDEX_REASONING_EFFORT', 'YANDEX_MAX_TOKENS', 'YANDEX_TEMPERATURE', 'YANDEX_TIMEOUT',
    'COHERE_API_KEY', 'COHERE_THINKING', 'COHERE_USAGE_FILE', 'COHERE_MONTHLY_TOKEN_LIMIT',
    'OLLAMA_API_KEY', 'OLLAMA_BASE_URL', 'OLLAMA_MODEL', 'OLLAMA_MAX_TOKENS', 'OLLAMA_TEMPERATURE', 'OLLAMA_TIMEOUT',
] as $key) {
    putenv($key);
}
$local = generationConfig('local');
check($local['provider'] === 'local' && $local['base_url'] === LOCAL_LLM_BASE_URL && $local['model'] === LOCAL_LLM_MODEL && $local['api_key'] === null, 'Local model defaults require no API key');
putenv('LOCAL_LLM_BASE_URL=http://localhost:8080/v1/');
putenv('LOCAL_LLM_MODEL=test-model');
$local = generationConfig('local');
check($local['base_url'] === 'http://localhost:8080/v1' && $local['model'] === 'test-model', 'Local endpoint and model are configurable');
foreach (['file:///tmp/model', 'http://user:secret@localhost/v1', 'http://localhost/v1?key=value', 'http://localhost/v1#fragment', "http://localhost/\nbad"] as $url) {
    putenv('LOCAL_LLM_BASE_URL=' . $url);
    rejected(fn() => generationConfig('local'), 'configuration_error', 'Invalid API endpoint rejected');
}
putenv('LOCAL_LLM_BASE_URL');
putenv('LOCAL_LLM_MODEL');
$localPayload = generationPayload(generationConfig('local'), 'Детектив');
check($localPayload['chat_template_kwargs'] === ['enable_thinking' => false], 'Local llama.cpp thinking is disabled by default');
putenv('LOCAL_LLM_THINKING=true');
check(generationPayload(generationConfig('local'), 'Детектив')['chat_template_kwargs'] === ['enable_thinking' => true], 'Local llama.cpp thinking can be enabled explicitly');
putenv('LOCAL_LLM_THINKING');
putenv('YANDEX_FOLDER_ID=folder-test');
rejected(fn() => generationConfig('yandex'), 'configuration_error', 'Yandex requires an API key');
putenv('YANDEX_API_KEY=test-yandex-key-1234567890');
$yandex = generationConfig('yandex');
check($yandex['provider'] === 'yandex' && $yandex['base_url'] === YANDEX_BASE_URL && $yandex['model'] === YANDEX_MODEL && $yandex['folder_id'] === 'folder-test', 'Yandex defaults and folder configuration');
check(generationEndpoint($yandex) === YANDEX_BASE_URL . '/responses', 'Yandex uses the Responses endpoint');
$yandexPayload = generationPayload($yandex, 'Детектив');
check($yandexPayload['model'] === 'gpt://folder-test/aliceai-llm-flash/latest', 'Yandex Responses model URI includes the configured folder');
check($yandexPayload['max_output_tokens'] === $yandex['max_tokens'] && is_string($yandexPayload['input']) && is_string($yandexPayload['instructions']), 'Yandex payload uses Responses input, instructions and token limit');
check($yandex['reasoning_effort'] === 'low' && $yandexPayload['reasoning'] === ['effort' => 'low'], 'Yandex defaults to low reasoning effort');
$yandexFormat = $yandexPayload['text']['format'];
check($yandexFormat['type'] === 'json_schema' && $yandexFormat['strict'] === true, 'Yandex requests strict structured output');
check($yandexFormat['schema']['properties']['text']['minLength'] === 2300 && $yandexFormat['schema']['properties']['text']['maxLength'] === STORY_MAX_LENGTH, 'Yandex schema enforces prompt length during generation');
putenv('YANDEX_REASONING_EFFORT=high');
check(generationPayload(generationConfig('yandex'), 'Детектив')['reasoning'] === ['effort' => 'high'], 'Yandex reasoning effort is configurable');
putenv('YANDEX_REASONING_EFFORT=invalid');
rejected(fn() => generationConfig('yandex'), 'configuration_error', 'Invalid Yandex reasoning effort rejected');
putenv('YANDEX_REASONING_EFFORT');
check(!isset($yandexPayload['modelUri']) && !isset($yandexPayload['completionOptions']) && !isset($yandexPayload['messages']), 'Yandex payload excludes legacy Completion fields');
$yandexHeaders = generationHeaders($yandex);
check(in_array('Authorization: Bearer test-yandex-key-1234567890', $yandexHeaders, true), 'Yandex uses Bearer authentication');
check(in_array('OpenAI-Project: folder-test', $yandexHeaders, true), 'Yandex sends the folder in OpenAI-Project');
putenv('YANDEX_FOLDER_ID');
rejected(fn() => generationConfig('yandex'), 'configuration_error', 'Yandex requires a folder ID');
putenv('YANDEX_FOLDER_ID=folder-test');
putenv('OLLAMA_BASE_URL=http://localhost:11434');
$ollama = generationConfig('ollama');
check($ollama['provider'] === 'ollama' && $ollama['base_url'] === 'http://localhost:11434' && $ollama['model'] === OLLAMA_MODEL && $ollama['api_key'] === null, 'Ollama defaults require no API key');
check(generationEndpoint($ollama) === 'http://localhost:11434' . '/api/chat', 'Ollama uses the native chat endpoint');
$ollamaPayload = generationPayload($ollama, 'Детектив');
check($ollamaPayload['format'] === storySchema() && $ollamaPayload['stream'] === false, 'Ollama requests non-streaming JSON Schema output');
check($ollamaPayload['options']['num_predict'] === $ollama['max_tokens'] && !isset($ollamaPayload['think']), 'Ollama maps token and temperature options without unsupported thinking');
putenv('OLLAMA_API_KEY=test-ollama-key-1234567890');
check(generationConfig('ollama')['api_key'] === 'test-ollama-key-1234567890', 'Ollama tunnel API key is optional and configurable');
putenv('OLLAMA_API_KEY');
putenv('ZAI_API_KEY=test-zai-key-1234567890');
putenv('COHERE_API_KEY=test-cohere-key-1234567890');
putenv('GENERATOR_PROVIDER=cohere');
check(generationConfig()['provider'] === 'cohere', 'Environment provider switch selects Cohere');
$cohere = generationConfig('cohere');
check($cohere['model'] === COHERE_MODEL && $cohere['base_url'] === COHERE_BASE_URL, 'Cohere defaults match the v2 Chat API');
$payload = generationPayload($cohere, 'Детектив');
check($payload['response_format']['type'] === 'json_object' && isset($payload['response_format']['json_schema']), 'Cohere uses the v2 json_schema response format');
check($payload['thinking'] === ['type' => 'disabled'], 'Cohere thinking is disabled by default');
putenv('COHERE_THINKING=true');
check(generationPayload(generationConfig('cohere'), 'Детектив')['thinking'] === ['type' => 'enabled'], 'Cohere thinking can be enabled');
putenv('COHERE_THINKING');
file_put_contents($configPath, "<?php return ['GENERATOR_PROVIDER' => 'local', 'LOCAL_LLM_BASE_URL' => 'http://file.local/v1', 'LOCAL_LLM_MODEL' => 'file-model'];\n");
$fromFile = generationConfig();
check($fromFile['provider'] === 'local' && $fromFile['model'] === 'file-model', 'Private config file takes precedence over environment');
check(generationConfig('zai')['provider'] === 'zai', 'CLI provider override takes precedence over config file');
putenv('TOTDICT_LLM_CONFIG_FILE=' . dirname(__DIR__) . '/llm-config.example.php');
check(generationConfig('local')['model'] === 'your-local-model', 'Example config can be loaded explicitly');
putenv('TOTDICT_LLM_CONFIG_FILE=' . $configPath . '-missing');
rejected(fn() => generationConfig('local'), 'configuration_error', 'Missing private config rejected');
rejected(fn() => generationConfig('unknown'), 'configuration_error', 'Unknown provider rejected');
$tokenLedger = tempnam(sys_get_temp_dir(), 'totdict-token-ledger-');
file_put_contents($tokenLedger, implode("\n", [
    json_encode(['month' => '2026-11', 'input_tokens' => 300, 'output_tokens' => 50, 'billed_input_tokens' => 250, 'billed_output_tokens' => 20], JSON_THROW_ON_ERROR),
    json_encode(['month' => '2026-10', 'input_tokens' => 9000, 'output_tokens' => 1000], JSON_THROW_ON_ERROR),
    '{broken',
]) . "\n");
$tokenCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/cohere_tokens.php')
    . ' --json --month=2026-11 --limit=1000 --used=100 --usage-file=' . escapeshellarg($tokenLedger)
    . ' --config=' . escapeshellarg($configPath);
$tokenOutput = [];
$tokenStatus = 0;
exec($tokenCommand . ' 2>&1', $tokenOutput, $tokenStatus);
check($tokenStatus === 0, 'Token report command succeeds');
$tokenReport = json_decode(implode("\n", $tokenOutput), true, 64, JSON_THROW_ON_ERROR);
check($tokenReport['tracked_requests'] === 1 && $tokenReport['invalid_lines'] === 1, 'Token report filters months and reports malformed lines');
check($tokenReport['total_tokens'] === 450 && $tokenReport['billed_total_tokens'] === 270, 'Token report adds the pre-ledger baseline');
check($tokenReport['remaining_tokens'] === 550 && $tokenReport['monthly_limit'] === 1000, 'Token report calculates the remaining monthly allowance');
$tokenCommandWithoutLimit = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/cohere_tokens.php')
    . ' --json --month=2026-11 --used=100 --usage-file=' . escapeshellarg($tokenLedger)
    . ' --config=' . escapeshellarg($configPath);
$tokenOutput = [];
exec($tokenCommandWithoutLimit . ' 2>&1', $tokenOutput, $tokenStatus);
check($tokenStatus === 0 && json_decode(implode("\n", $tokenOutput), true, 64, JSON_THROW_ON_ERROR)['remaining_tokens'] === null, 'Token report does not invent a balance without a monthly limit');
unlink($tokenLedger);
unlink($configPath);
putenv('TOTDICT_LLM_CONFIG_FILE');
echo "{$passed} PHP tests passed\n";
