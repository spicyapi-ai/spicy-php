<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/SpicyClient.php';

use SpicyApi\HttpResponse;
use SpicyApi\SpicyApiError;
use SpicyApi\SpicyBillingError;
use SpicyApi\SpicyClient;
use SpicyApi\SpicyPermissionError;
use SpicyApi\SpicyTimeoutError;
use SpicyApi\SpicyTransportError;
use SpicyApi\Transport;

const KEY = 'generation-1';
const TASK = 'job_0123456789';
const LOCATION = ['location' => '/api/v1/jobs/recordInfo?taskId=' . TASK];

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label" . ($detail === '' ? '' : " -- $detail") . "\n"; }
}

/** Replays a list of answers and records the idempotency key of every call. */
final class ScriptedTransport implements Transport
{
    /** @var list<string|null> */
    public array $keys = [];

    /** @param list<HttpResponse|Throwable> $answers */
    public function __construct(private array $answers) {}

    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): HttpResponse
    {
        $this->keys[] = $headers['Idempotency-Key'] ?? null;
        $answer = array_shift($this->answers) ?? throw new LogicException("unexpected call $method $url");
        if ($answer instanceof Throwable) { throw $answer; }
        return $answer;
    }
}

function refusal(int $status, ?int $code = null, array $headers = [], mixed $data = null): HttpResponse
{
    $envelope = ['code' => $code ?? $status, 'msg' => 'Refused.', 'request_id' => 'req_1'];
    if ($data !== null) { $envelope['data'] = $data; }
    return new HttpResponse($status, $headers, json_encode($envelope, JSON_THROW_ON_ERROR));
}

function success(mixed $data, int $status = 200, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers, json_encode(
        ['code' => 200, 'msg' => 'success', 'data' => $data, 'request_id' => 'req_1'],
        JSON_THROW_ON_ERROR,
    ));
}

function client(ScriptedTransport $transport, int $maxRetries = 0): SpicyClient
{
    return new SpicyClient(transport: $transport, maxRetries: $maxRetries, sleeper: static function (float $s): void {});
}

function caught(callable $call): ?Throwable
{
    try { $call(); } catch (Throwable $error) { return $error; }
    return null;
}

function createError(ScriptedTransport $transport, int $maxRetries = 0, ?string $key = KEY): ?Throwable
{
    return caught(static fn () => client($transport, $maxRetries)
        ->createTask('maker/model/text-to-image', ['prompt' => 'a lighthouse at dusk'], idempotencyKey: $key));
}

/** The three recovery fields, and the class, in one comparable value. */
function held(?Throwable $error): array
{
    return [
        $error === null ? 'nothing thrown' : $error::class,
        $error->taskId ?? null,
        $error->idempotencyKey ?? null,
        $error->outcomeUnknown ?? null,
    ];
}

function checkHeld(string $label, ?Throwable $error, array $expected): void
{
    check($label, held($error) === $expected, json_encode(held($error), JSON_THROW_ON_ERROR));
}

putenv('SPICY_API_KEY=sk-spicy-' . str_repeat('a', 48));

echo "create: the outcome is unclear\n";
foreach ([
    'connection dropped' => [new SpicyTransportError('connection reset'), SpicyTransportError::class],
    'timeout' => [new SpicyTimeoutError('timed out'), SpicyTimeoutError::class],
    'response too large' => [new SpicyApiError('response exceeded 8 bytes', status: 200), SpicyApiError::class],
    'HTTP 500' => [refusal(500), SpicyApiError::class],
    'HTTP 503' => [refusal(503), SpicyApiError::class],
    'HTTP 408' => [refusal(408), SpicyApiError::class],
    'the same key is still in progress' => [refusal(409, headers: ['retry-after' => '2']), SpicyApiError::class],
    'gateway page' => [new HttpResponse(502, [], '<html>Bad gateway</html>'), SpicyApiError::class],
    '403 page of a proxy' => [new HttpResponse(403, [], '<html>Forbidden</html>'), SpicyApiError::class],
    '403 JSON of a proxy' => [new HttpResponse(403, [], '{"message":"Forbidden"}'), SpicyApiError::class],
    'unreadable success' => [new HttpResponse(202, [], '{"code":200,'), SpicyApiError::class],
    'success without a task ID' => [success(['state' => 'queued']), SpicyApiError::class],
    'success without data' => [success(null), SpicyApiError::class],
    'success with a blank task ID' => [success(['taskId' => ' ']), SpicyApiError::class],
] as $name => [$answer, $class]) {
    $error = createError(new ScriptedTransport([$answer]));
    checkHeld($name, $error, [$class, null, KEY, true]);
    check("$name: message and guidance say how to get it back",
        str_contains((string) $error?->getMessage(), KEY)
        && str_contains($error instanceof SpicyApiError ? $error->guidance() : '', 'same Idempotency-Key'));
}

$error = createError(new ScriptedTransport([refusal(409, headers: ['retry-after' => '2'])]));
check('a key still in progress is not explained as a conflict', $error instanceof SpicyApiError
    && str_contains($error->guidance(), 'still being processed') && !str_contains($error->guidance(), 'different request'));
check('and both the message and the guidance say how long to wait', $error instanceof SpicyApiError
    && str_contains($error->getMessage(), 'Wait 2s, then send the same request again')
    && str_contains($error->guidance(), 'Wait 2s, then send the same request again'));

echo "create: the platform refused it\n";
foreach ([
    [400, 400], [400, 40004], [401, 401], [404, 404], [409, 409], [409, 40901], [413, 413],
    [429, 429], [429, 42901], [503, 50301],
] as [$status, $code]) {
    $error = createError(new ScriptedTransport([refusal($status, $code)]));
    checkHeld("$status/$code created nothing", $error, [SpicyApiError::class, null, KEY, false]);
    check("$status/$code keeps the server's message", $error?->getMessage() === 'Refused.');
}
foreach ([
    [402, 402, SpicyBillingError::class], [402, 40201, SpicyBillingError::class], [402, 40202, SpicyBillingError::class],
    [403, 403, SpicyPermissionError::class], [403, 40301, SpicyPermissionError::class],
    [403, 40302, SpicyPermissionError::class], [403, 40303, SpicyPermissionError::class],
    [403, 40309, SpicyPermissionError::class], [403, 40310, SpicyPermissionError::class],
] as [$status, $code, $class]) {
    $transport = new ScriptedTransport([refusal($status, $code), refusal($status, $code)]);
    $error = createError($transport, maxRetries: 1);
    checkHeld("$status/$code has its own class and created nothing", $error, [$class, null, KEY, false]);
    check("$status/$code is sent once", count($transport->keys) === 1 && $error instanceof SpicyApiError);
}

echo "create: several attempts\n";
foreach ([[401, 401], [402, 40201], [403, 40310], [429, 42901], [400, 400]] as [$status, $code]) {
    $transport = new ScriptedTransport([
        new SpicyTransportError('connection reset'), refusal($status, $code), refusal($status, $code),
    ]);
    $error = createError($transport, maxRetries: 1);
    check("a later $status/$code does not settle an earlier unclear attempt",
        ($error->outcomeUnknown ?? null) === true && $transport->keys === [KEY, KEY]);
}
$error = createError(new ScriptedTransport([new SpicyTransportError('reset'), refusal(503, 50302)]), maxRetries: 1);
checkHeld('a refunded failure is settled', $error, [SpicyApiError::class, null, KEY, false]);
check('and still asks for a new key only', $error instanceof SpicyApiError
    && str_contains($error->guidance(), 'new Idempotency-Key') && !str_contains($error->guidance(), 'same Idempotency-Key'));

foreach ([[402, 40201], [402, 40202], [409, 40901], [429, 429], [429, 42901]] as [$status, $code]) {
    $error = createError(new ScriptedTransport([new SpicyTransportError('reset'), refusal($status, $code), refusal($status, $code)]), 1);
    $guidance = $error instanceof SpicyApiError ? $error->guidance() : '';
    check("$status/$code after an unclear attempt does not deny what it then warns about",
        str_contains($guidance, 'The task may already exist') && preg_match('/nothing was|no task was|not processed/i', $guidance) !== 1, $guidance);
}
foreach ([429, 42901] as $code) {
    $error = createError(new ScriptedTransport([refusal(429, $code)]));
    $guidance = $error instanceof SpicyApiError ? $error->guidance() : '';
    check("$code says to keep the key", str_contains($guidance, 'same Idempotency-Key')
        && preg_match('/no task was/i', $guidance) !== 1, $guidance);
}

echo "create: accepted, but the answer is unusable\n";
foreach (['{"code":200,', '[]', '{"code":200,"msg":"success","data":{}}', '{"code":200,"msg":"success"}'] as $body) {
    $error = createError(new ScriptedTransport([new HttpResponse(202, LOCATION, $body)]));
    checkHeld("$body names the task", $error, [SpicyApiError::class, TASK, KEY, false]);
    check("$body says not to submit again", str_contains((string) $error?->getMessage(), "waitForTerminal('" . TASK . "')"));
}
foreach ([
    'a gateway page' => new HttpResponse(502, LOCATION, '<html>'),
    'a failure envelope' => refusal(500, headers: LOCATION, data: ['taskId' => TASK]),
    'an unrelated redirect target' => new HttpResponse(202, ['location' => 'https://elsewhere.example/login?taskId=x'], '{'),
] as $name => $answer) {
    checkHeld("$name names no task", createError(new ScriptedTransport([$answer])), [SpicyApiError::class, null, KEY, true]);
}

echo "create: no key passed\n";
$transport = new ScriptedTransport([new SpicyTransportError('reset')]);
$error = createError($transport, maxRetries: 2, key: null);
$sent = $transport->keys[0] ?? null;
check('a key is generated and sent', is_string($sent) && strlen($sent) > 20);
check('the call is still sent only once', count($transport->keys) === 1);
checkHeld('the error carries the generated key', $error, [SpicyTransportError::class, null, $sent, true]);
$transport = new ScriptedTransport([refusal(500), success(['taskId' => TASK], 202), success(['taskId' => TASK], 202)]);
$client = client($transport);
$error = caught(static fn () => $client->createTask('m', ['prompt' => 'p']));
$client->createTask('m', ['prompt' => 'p'], idempotencyKey: $error->idempotencyKey ?? null);
$client->createTask('m', ['prompt' => 'p']);
check('resending under the reported key repeats that key', $transport->keys[0] !== null && $transport->keys[1] === $transport->keys[0]);
check('another create gets another key', $transport->keys[2] !== $transport->keys[1]);

echo "retryTask\n";
$error = caught(static fn () => client(new ScriptedTransport([new SpicyTransportError('reset')]))->retryTask(TASK, KEY));
checkHeld('an unclear retry carries the key', $error, [SpicyTransportError::class, null, KEY, true]);
$transport = new ScriptedTransport([refusal(500)]);
$error = caught(static fn () => client($transport, 2)->retryTask(TASK));
checkHeld('a generated key is carried too', $error, [SpicyApiError::class, null, $transport->keys[0] ?? 'none sent', true]);
check('and sent once', count($transport->keys) === 1);

echo "one exception object thrown again and again\n";
foreach ([new SpicyTransportError('reset'), new SpicyTimeoutError('timed out')] as $shared) {
    $original = $shared->getMessage();
    $client = client(new ScriptedTransport([$shared, $shared, $shared]));
    caught(static fn () => $client->getTask(TASK));
    if ($shared instanceof SpicyTransportError) {
        checkHeld('a wait names its task', caught(static fn () => $client->waitForTerminal(TASK)), [$shared::class, TASK, null, false]);
    } else {
        $shared->addRecovery('From a wait.', TASK);
    }
    $error = caught(static fn () => $client->createTask('m', ['prompt' => 'p'], idempotencyKey: KEY));
    checkHeld('the next create does not inherit that task', $error, [$shared::class, null, KEY, true]);
    check('nor its message', $error === $shared && !str_contains($error->getMessage(), TASK)
        && str_starts_with($error->getMessage(), $original . '. The task may have been created.'), (string) $error?->getMessage());
}
$shared = new SpicyTransportError('reset');
$client = client(new ScriptedTransport([$shared, $shared]));
caught(static fn () => $client->createTask('m', ['prompt' => 'p'], idempotencyKey: KEY));
$error = caught(static fn () => $client->waitForTerminal(TASK));
checkHeld('a wait does not inherit the key of an earlier create', $error, [SpicyTransportError::class, TASK, null, false]);
check('nor its message', !str_contains((string) $error?->getMessage(), KEY));

echo "never sent\n";
$own = new RuntimeException('from a custom transport');
$error = createError(new ScriptedTransport([$own]), key: null);
check('an exception outside the Transport contract passes through untouched',
    $error === $own && $own->getMessage() === 'from a custom transport');
$error = caught(static fn () => client(new ScriptedTransport([]))
    ->createTask('m', ['prompt' => str_repeat('a', SpicyClient::MAX_REQUEST_BYTES)], idempotencyKey: KEY));
checkHeld('an oversized request created nothing', $error, [SpicyApiError::class, null, KEY, false]);

echo "waiting\n";
foreach ([
    'HTTP 401' => [refusal(401), SpicyApiError::class],
    'HTTP 403' => [refusal(403), SpicyPermissionError::class],
    'HTTP 500' => [refusal(500), SpicyApiError::class],
    'connection dropped' => [new SpicyTransportError('reset'), SpicyTransportError::class],
    'unreadable body' => [new HttpResponse(200, [], '<html>'), SpicyApiError::class],
    'unknown state' => [success(['taskId' => TASK, 'state' => 'paused']), SpicyApiError::class],
] as $name => [$answer, $class]) {
    $error = caught(static fn () => client(new ScriptedTransport([$answer]))->waitForTerminal(TASK));
    checkHeld("$name names the task", $error, [$class, TASK, null, false]);
    check("$name says not to submit again", $error instanceof SpicyApiError
        && str_contains($error->getMessage(), "waitForTerminal('" . TASK . "')")
        && str_contains($error->guidance(), 'do not submit it again'));
}
$error = caught(static fn () => client(new ScriptedTransport([]))->waitForTerminal(TASK, 0.5));
checkHeld('the deadline names the task', $error, [SpicyTimeoutError::class, TASK, null, false]);
$error = caught(static fn () => client(new ScriptedTransport([refusal(404)]))->waitForTerminal(TASK));
checkHeld('a task this key cannot see is not claimed to exist', $error, [SpicyApiError::class, TASK, null, false]);
check('and its message is left alone', $error?->getMessage() === 'Refused.');
$own = new SpicyApiError('from the callback');
$error = caught(static fn () => client(new ScriptedTransport([success(['taskId' => TASK, 'state' => 'running'])]))
    ->waitForTerminal(TASK, null, static function () use ($own): void { throw $own; }));
check('an exception from onUpdate is not touched', $error === $own && $own->getMessage() === 'from the callback'
    && ($own->taskId ?? null) === null);

echo "fields of the current contract\n";
$error = createError(new ScriptedTransport([refusal(400, data: ['reason' => 'minor_safety'])]));
check('a reason this package does not list passes through', $error instanceof SpicyApiError && $error->reason === 'minor_safety');
$record = ['taskId' => TASK, 'state' => 'failed', 'errorCode' => 'content_rejected', 'errorReason' => 'minor_safety'];
check('errorReason stays on the task record', client(new ScriptedTransport([success($record)]))->waitForTerminal(TASK) === $record);

echo "\npassed $passed, failed $failed\n";
exit($failed === 0 ? 0 : 1);
