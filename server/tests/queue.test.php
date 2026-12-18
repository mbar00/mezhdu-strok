<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('DB_NAME') !== 'totdict_test') throw new RuntimeException('Run only against the isolated totdict_test database.');
require dirname(__DIR__) . '/queue.php';
$fixture = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$database = queueConnection();
$other = queueConnection();
$passed = 0;
function check(bool $condition, string $name): void
{
    global $passed;
    if (!$condition) throw new RuntimeException($name);
    $passed++;
    echo "PASS: {$name}\n";
}
function seed(PDO $database, array $story, string $title): void
{
    $statement = $database->prepare('INSERT INTO td_text_queue (genre_id, text, rules_json) VALUES (1, ?, ?)');
    $statement->execute([$story['text'], json_encode(['title' => $title, 'rules' => $story['rules']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
}
$schema = file_get_contents(dirname(__DIR__) . '/schema.sql');
$database->exec($schema);
check((int) $database->query('SELECT COUNT(*) FROM td_genres')->fetchColumn() === 50, 'Exactly 50 seeded genres');
$database->exec($schema);
check((int) $database->query('SELECT COUNT(DISTINCT text) FROM td_genres')->fetchColumn() === 50, 'Schema import is idempotent');
check(count($database->query('SHOW COLUMNS FROM td_genres')->fetchAll()) === 2, 'Genre table has two fields');
check(count($database->query('SHOW COLUMNS FROM td_text_queue')->fetchAll()) === 4, 'Queue table has four fields');
check(count($database->query('SHOW COLUMNS FROM td_text_reservations')->fetchAll()) === 3, 'Reservations stay in a separate three-field table');
$database->exec('DELETE FROM td_text_queue');
check(queueTake($database) === null, 'Empty queue returns no story');
$genres = $database->query('SELECT text FROM td_genres')->fetchAll(PDO::FETCH_COLUMN);
$result = queueProduce($database, static function (string $genre) use ($genres, $fixture): array {
    check(in_array($genre, $genres, true), 'Generator receives a genre from the database');
    return $fixture;
});
check($result['status'] === 'created' && queueCount($database) === 1, 'Producer inserts one story');
$loaded = queueTake($database);
check($loaded['story']['text'] === $fixture['text'] && $loaded['story']['rules'] == $fixture['rules'], 'Story and explanations survive SQL round trip');
check($loaded['story']['source'] === 'queue' && queueCount($database) === 0 && queueTotalCount($database) === 1, 'Taking a story reserves it without deleting it');
check(is_int($loaded['story']['queue_id']) && preg_match('/^[0-9a-f]{64}$/', $loaded['story']['queue_token']) === 1, 'Reservation carries its queue id and secure token');
check(queueTake($other) === null, 'Second visitor cannot get an already reserved story');
check(queueComplete($other, $loaded['story']['queue_id'], str_repeat('0', 64))['status'] === 'not_reserved' && queueTotalCount($database) === 1, 'Wrong completion token leaves the story queued');
$completed = queueComplete($other, $loaded['story']['queue_id'], $loaded['story']['queue_token']);
check($completed['status'] === 'removed' && $completed['available'] === 0 && queueTotalCount($database) === 0, 'Successful completion removes the reserved story');
check(queueComplete($other, $loaded['story']['queue_id'], $loaded['story']['queue_token'])['status'] === 'missing', 'Completion is idempotent');
seed($database, $fixture, 'История с истёкшим резервом');
$expired = queueTake($database);
$database->exec('UPDATE td_text_reservations SET expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE queue_id = ' . $expired['story']['queue_id']);
check(queueCount($database) === 1, 'Expired reservation returns the story to the available queue');
$reissued = queueTake($other);
check($reissued['story']['queue_id'] === $expired['story']['queue_id'] && $reissued['story']['queue_token'] !== $expired['story']['queue_token'], 'Expired reservation gets a fresh token');
check(queueComplete($database, $expired['story']['queue_id'], $expired['story']['queue_token'])['status'] === 'not_reserved', 'Expired completion token cannot delete the story');
queueComplete($database, $reissued['story']['queue_id'], $reissued['story']['queue_token']);
seed($database, $fixture, 'Первая история');
seed($database, $fixture, 'Вторая история');
$firstId = (int) $database->query('SELECT id FROM td_text_queue ORDER BY id LIMIT 1')->fetchColumn();
$reserve = $database->prepare('INSERT INTO td_text_reservations (queue_id, token, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND))');
$reserve->execute([$firstId, str_repeat('1', 64)]);
$second = queueTake($other);
check($second['story']['title'] === 'Вторая история', 'Consumer skips an already reserved story');
$database->prepare('DELETE FROM td_text_reservations WHERE queue_id = ?')->execute([$firstId]);
check(queueTake($database)['story']['title'] === 'Первая история', 'Unreserved story remains available');
seed($database, $fixture, 'Повреждённая запись');
$database->exec("UPDATE td_text_queue SET rules_json = JSON_SET(rules_json, '$.title', '')");
seed($database, $fixture, 'Живая история');
$taken = queueTake($database);
check(($taken['story']['title'] ?? null) === 'Живая история' && queueCount($database) === 0, 'Corrupted record is discarded and the next story is delivered');
$database->exec('DELETE FROM td_text_queue');
try { queueProduce($database, static function (): array { throw new RuntimeException('Provider unavailable'); }); }
catch (RuntimeException $error) { check(queueCount($database) === 0, 'Provider failure leaves queue unchanged'); }
check(queueProduce($other, static fn() => $fixture)['status'] === 'created', 'Producer lock released after provider failure');
$database->exec('DELETE FROM td_text_queue');
$database->exec('DELETE FROM td_genres');
$called = false;
try { queueProduce($database, static function () use (&$called): array { $called = true; return []; }); }
catch (GenerationFailure $error) { check($error->publicCode === 'no_genres' && !$called, 'Empty genre catalogue never calls AI'); }
$database->exec($schema);
$database->beginTransaction();
for ($index = 0; $index < 999; $index++) seed($database, $fixture, 'Запасная история ' . $index);
$database->commit();
$result = queueProduce($database, static function (string $genre) use ($other, $fixture): array {
    $called = false;
    $parallel = queueProduce($other, static function () use (&$called): array { $called = true; return []; });
    check($parallel['status'] === 'busy' && !$called, 'Parallel producer never starts a second AI request');
    return $fixture;
});
check($result['status'] === 'created' && queueCount($database) === 1000, 'Last free slot fills to exactly 1000');
$called = false;
$result = queueProduce($other, static function () use (&$called): array { $called = true; return []; });
check($result['status'] === 'full' && !$called && queueCount($database) === 1000, 'Full queue skips AI and never exceeds capacity');
foreach ([
    [['--unknown'], 2],
    [['--provider'], 2],
    [['--provider=unknown'], 2],
    [['--provider=local', '--provider=zai'], 2],
    [['--config'], 2],
    [['--config=a', '--config=b'], 2],
    [['extra'], 2],
    [['--help'], 0],
    [['--provider=local'], 0],
    [['--provider', 'cohere'], 0],
    [['--config=/nonexistent-llm-config.php'], 0],
    [[], 0],
] as [$arguments, $expectedExit]) {
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fill_queue.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === $expectedExit, 'CLI arguments: ' . implode(' ', $arguments) . ' ' . trim($stderr));
    if ($expectedExit === 0 && $arguments !== ['--help']) check(str_contains($stdout, 'Генерация не выполнялась'), 'Full queue bypasses model configuration and request');
}
echo "{$passed} MySQL queue and CLI tests passed.\n";
