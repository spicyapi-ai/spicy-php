<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/SpicyClient.php';

use SpicyApi\CurlTransport;
use SpicyApi\SpicyApiError;
use SpicyApi\SpicyClient;
use SpicyApi\StreamTransport;
use SpicyApi\Transport;
use SpicyApi\UploadContentType;

// Loopback tests: bypass the proxy, or libcurl sends even 127.0.0.1 through port 7890.
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
putenv('SPICY_API_KEY=sk-spicy-' . str_repeat('b', 48));

/**
 * Starts a real PHP built-in server and returns the port it listens on.
 *
 * This suite used not to run at all: it assumed somebody had already started a server on 8731,
 * while the repository contained neither the code to start one nor a tests/srv/ directory, so
 * `composer test` - the Tests step in CI - would fatal on the second suite.
 *
 * The kernel picks the port rather than hard-coding one: several sessions often run things on this
 * machine at once, a fixed port eventually collides, and a collision shows up as "connection
 * refused" - a phrase that points at the code under test rather than at the port.
 */
function spicy_start_stub_server(): int
{
    $router = __DIR__ . '/srv/router.php';
    if (!is_file($router)) {
        fwrite(STDERR, "missing {$router}\n");
        exit(1);
    }

    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        fwrite(STDERR, "could not probe for a free port: {$errstr}\n");
        exit(1);
    }
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);

    $process = proc_open(
        escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg($router),
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "the stub server would not start\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($process): void {
        @proc_terminate($process);
        @proc_close($process);
    });

    // proc_open returning does not mean the port is listening yet; wait until it truly connects.
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $ready = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($ready !== false) {
            fclose($ready);
            return $port;
        }
        usleep(50_000);
    }
    fwrite(STDERR, "the stub server did not begin listening within 5 seconds\n");
    exit(1);
}

$port = spicy_start_stub_server();
$base = "http://127.0.0.1:{$port}/api/v1";
$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label" . ($detail === '' ? '' : " -- $detail") . "\n"; }
}

foreach (['CurlTransport' => new CurlTransport(), 'StreamTransport' => new StreamTransport()] as $name => $transport) {
    echo "$name\n";
    @unlink(__DIR__ . '/srv/flaky.count');
    $client = new SpicyClient(baseUrl: $base, transport: $transport, sleeper: static fn (float $s) => usleep(1000));

    // A GET with an auth header genuinely crossed the network.
    $echo = $client->getTask('task_live');
    check("$name: GET reaches the server", $echo['method'] === 'GET');
    check("$name: query string preserved", str_contains($echo['path'], '/jobs/recordInfo'));
    check("$name: Authorization arrives", ($echo['headers']['authorization'] ?? '') === 'Bearer sk-spicy-' . str_repeat('b', 48));
    check("$name: User-Agent arrives", str_starts_with($echo['headers']['user-agent'] ?? '', SpicyClient::USER_AGENT_PRODUCT));

    // A POST with a JSON body.
    // The prompt deliberately mixes two-, three- and four-byte UTF-8 so that any re-encoding along
    // the way shows up here rather than in somebody's error message.
    $prompt = "a paper-cut city at dusk \u{2014} caf\u{e9}, \u{3c3}\u{3c6}\u{3ac}\u{3bb}\u{3bc}\u{3b1}, \u{1f6a7}";
    $echo = $client->quote('my/model/text-to-image', ['prompt' => $prompt]);
    check("$name: POST body round-trips", $echo['method'] === 'POST'
        && json_decode($echo['body'], true)['input']['prompt'] === $prompt);
    check("$name: Content-Type arrives", ($echo['headers']['content-type'] ?? '') === 'application/json');
    check("$name: UTF-8 is not escaped", str_contains($echo['body'], "caf\u{e9}"), $echo['body']);

    // The asset library uses two methods nothing else here does, PATCH and DELETE, and the only
    // header the client generates by itself. All three must survive a real socket on both transports.
    $echo = $client->assets->create(source: 'url', url: 'https://example.com/still.png', name: $prompt);
    check("$name: an asset save is a POST to /assets", $echo['method'] === 'POST' && str_ends_with($echo['path'], '/api/v1/assets'));
    check("$name: the generated Idempotency-Key arrives",
        str_starts_with($echo['headers']['idempotency-key'] ?? '', 'spicy-'), json_encode($echo['headers']));
    check("$name: the save body round-trips", json_decode($echo['body'], true)['name'] === $prompt);
    $echo = $client->assets->update('spicy://a/ast_live', favorite: true);
    check("$name: PATCH arrives with its body", $echo['method'] === 'PATCH'
        && str_ends_with($echo['path'], '/assets/ast_live') && json_decode($echo['body'], true) === ['favorite' => true],
        json_encode($echo));
    $echo = $client->assets->delete('ast_live');
    check("$name: DELETE arrives with no body", $echo['method'] === 'DELETE' && $echo['body'] === '', json_encode($echo));
    $echo = $client->assets->list(q: 'hero shot', favorite: false, source: ['task_output', 'upload']);
    parse_str((string) parse_url($echo['path'], PHP_URL_QUERY), $received);
    check("$name: the listing filters arrive decoded as sent",
        $received === ['source' => 'task_output,upload', 'q' => 'hero shot', 'favorite' => 'false'], $echo['path']);

    // Retry: a 503 with Retry-After.
    $t0 = microtime(true);
    $result = (new ReflectionClass($client)) instanceof ReflectionClass ? null : null;
    $flaky = (function () use ($client) {
        $method = new ReflectionMethod($client, 'request');
        $method->setAccessible(true);
        return $method->invoke($client, 'GET', '/flaky', null, [], true);
    })();
    check("$name: a 503 with Retry-After is retried and then succeeds", $flaky['attempts'] === 2, json_encode($flaky));

    // Business codes.
    try {
        (function () use ($client) {
            $method = new ReflectionMethod($client, 'request');
            $method->setAccessible(true);
            return $method->invoke($client, 'GET', '/boom', null, [], true);
        })();
        check("$name: 40004 raises", false);
    } catch (SpicyApiError $e) {
        check("$name: 40004 raises with code, msg and request_id",
            $e->businessCode === 40004 && $e->getMessage() === 'change aspect_ratio' && $e->requestId === 'r3');
    }
}

/** What a host application's logging or metrics wrapper looks like. */
final class ForwardingTransport implements Transport
{
    public function __construct(private readonly Transport $inner) {}
    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): \SpicyApi\HttpResponse
    {
        return $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
    }
}

/* The upload leg: really PUT bytes at the loopback "storage", checking streaming and header
   forwarding one by one. */
echo "upload (CurlTransport, streaming)\n";
$payload = random_bytes(300_000);
$tmp = tempnam(sys_get_temp_dir(), 'spicyup') . '.mp4';
file_put_contents($tmp, $payload);

final class TicketTransport implements Transport
{
    public array $calls = [];
    public function __construct(private Transport $inner, private string $storageUrl) {}
    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): \SpicyApi\HttpResponse
    {
        $this->calls[] = $url;
        if (str_ends_with($url, '/common/upload-url')) {
            return new \SpicyApi\HttpResponse(200, [], json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r',
                'data' => ['fileId' => 'fil_live', 'key' => 'spicy://f/fil_live', 'uploadUrl' => $this->storageUrl,
                    'method' => 'PUT', 'headers' => ['Content-Type' => 'video/mp4', 'x-amz-checksum-mode' => 'ENABLED'],
                    'expiresAt' => 'x', 'maxBytes' => 94371840]]));
        }
        if (str_ends_with($url, '/commit')) {
            return new \SpicyApi\HttpResponse(200, [], json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r',
                'data' => ['fileId' => 'fil_live', 'status' => 'ready', 'bytes' => 300000, 'contentType' => 'video/mp4',
                    'sha256' => str_repeat('a', 64), 'uri' => 'spicy://f/fil_live', 'expiresAt' => 'x']]));
        }
        return $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
    }
}

@unlink(__DIR__ . '/srv/received.bin');
$transport = new TicketTransport(new CurlTransport(), "http://127.0.0.1:{$port}/storage/put");
$client = new SpicyClient(baseUrl: $base, transport: $transport, sleeper: static fn (float $s) => usleep(1000));
$file = $client->uploadFile($tmp);
check('uploadFile commits and returns the URI', $file['uri'] === 'spicy://f/fil_live');
$received = (string) @file_get_contents(__DIR__ . '/srv/received.bin');
check('every byte arrived intact over a real PUT', $received === $payload,
    sprintf('sent=%d received=%d', strlen($payload), strlen($received)));
$sentHeaders = json_decode((string) @file_get_contents(__DIR__ . '/srv/received-headers.json'), true) ?: [];
check('ticket headers arrived verbatim',
    ($sentHeaders['content-type'] ?? '') === 'video/mp4' && ($sentHeaders['x-amz-checksum-mode'] ?? '') === 'ENABLED',
    json_encode($sentHeaders));
check('no Authorization reached the storage host', !isset($sentHeaders['authorization']), json_encode(array_keys($sentHeaders)));
check('Content-Length was set from the stream', (string) ($sentHeaders['content-length'] ?? '') === (string) strlen($payload));
check('Expect: 100-continue suppressed', !isset($sentHeaders['expect']));
unlink($tmp);

/* Persistent CurlHandle reuse and clean per-request reset */
echo "CurlTransport handle reuse and reset\n";
$reusedTransport = new CurlTransport();
$handleProp = new ReflectionProperty(CurlTransport::class, 'handle');
$handleProp->setAccessible(true);
$r1 = $reusedTransport->send('POST', "http://127.0.0.1:{$port}/api/v1/echo-post", ['X-Only-First' => 'yes', 'Content-Type' => 'application/json'], '{"hello":"world"}', 5.0);
$handleAfterPost = $handleProp->getValue($reusedTransport);
$r2 = $reusedTransport->send('GET', "http://127.0.0.1:{$port}/api/v1/echo-get", [], null, 5.0);
$handleAfterGet = $handleProp->getValue($reusedTransport);
check('CurlTransport reuses the exact same CurlHandle across requests',
    $handleAfterPost instanceof \CurlHandle && $handleAfterPost === $handleAfterGet);
$d2 = json_decode($r2->body, true)['data'] ?? [];
check('GET after POST does not inherit POST method, body or headers',
    ($d2['method'] ?? '') === 'GET' && ($d2['body'] ?? null) === '' && !isset($d2['headers']['x-only-first']),
    json_encode($d2));
$clonedTransport = clone $reusedTransport;
check('cloning CurlTransport detaches the CurlHandle', $handleProp->getValue($clonedTransport) === null);

// Streaming PUT upload followed by a plain GET on the same persistent handle must not retain UPLOAD mode.
$streamTmp = tempnam(sys_get_temp_dir(), 'spicyreuse');
file_put_contents($streamTmp, 'small upload payload');
$streamFp = fopen($streamTmp, 'rb');
$rPut = $reusedTransport->send('PUT', "http://127.0.0.1:{$port}/storage/reuse", ['Content-Type' => 'text/plain'], $streamFp, 5.0);
fclose($streamFp);
unlink($streamTmp);
$rAfterPut = $reusedTransport->send('GET', "http://127.0.0.1:{$port}/api/v1/after-put", [], null, 5.0);
$dAfterPut = json_decode($rAfterPut->body, true)['data'] ?? [];
check('GET after streaming PUT succeeds on the same reused handle',
    $rPut->status === 200 && $rAfterPut->status === 200
    && ($dAfterPut['method'] ?? '') === 'GET' && ($dAfterPut['body'] ?? null) === ''
    && $handleProp->getValue($reusedTransport) === $handleAfterPost,
    json_encode($dAfterPut));

// Prove genuine TCP Keep-Alive connection reuse across two HTTP/1.1 requests on a single CurlTransport.
$kaCode = <<<'PHP'
$srv = stream_socket_server('tcp://127.0.0.1:0', $e, $s);
if ($srv === false) { exit(1); }
echo stream_socket_get_name($srv, false) . "\n";
flush();
$accepts = 0;
$served = 0;
$deadline = microtime(true) + 5.0;
while ($served < 2 && microtime(true) < $deadline) {
    $conn = @stream_socket_accept($srv, 2.0);
    if ($conn === false) { break; }
    $accepts++;
    $peer = (string) stream_socket_get_name($conn, true);
    stream_set_timeout($conn, 2);
    while ($served < 2) {
        $req = '';
        while (!str_contains($req, "\r\n\r\n")) {
            $chunk = fread($conn, 4096);
            if ($chunk === '' || $chunk === false) { break 2; }
            $req .= $chunk;
        }
        $served++;
        $body = json_encode(['seq' => $served, 'accepts' => $accepts, 'peer' => $peer]);
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    }
    fclose($conn);
}
fclose($srv);
PHP;
$kaProc = proc_open(
    [PHP_BINARY, '-r', $kaCode],
    [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $kaPipes
);
if (is_resource($kaProc)) {
    $kaAddr = trim((string) fgets($kaPipes[1]));
    fclose($kaPipes[1]);
    $kaTransport = new CurlTransport();
    $ka1 = json_decode($kaTransport->send('GET', "http://{$kaAddr}/one", [], null, 5.0)->body, true);
    $ka2 = json_decode($kaTransport->send('GET', "http://{$kaAddr}/two", [], null, 5.0)->body, true);
    @proc_close($kaProc);
    check('CurlTransport reuses the underlying TCP connection (Keep-Alive)',
        ($ka1['accepts'] ?? 0) === 1
        && ($ka2['accepts'] ?? 0) === 1
        && ($ka1['peer'] ?? '') !== ''
        && ($ka1['peer'] ?? '') === ($ka2['peer'] ?? ''),
        json_encode([$ka1, $ka2]));
} else {
    check('CurlTransport keep-alive loopback server started', false);
}

// Regression PHP-1: a non-idempotent POST without Idempotency-Key must never be silently resent by
// libcurl when the server reads the request and drops the connection before writing response bytes.
$php1Code = <<<'PHP'
$srv = stream_socket_server('tcp://127.0.0.1:0', $e, $s);
if ($srv === false) { exit(1); }
stream_set_blocking($srv, false);
echo stream_socket_get_name($srv, false) . "\n";
flush();

$conns = [];
$postCount = 0;
$deadline = microtime(true) + 5.0;

$readHttpRequest = static function ($conn): ?array {
    stream_set_blocking($conn, true);
    stream_set_timeout($conn, 2);
    $raw = '';
    while (!str_contains($raw, "\r\n\r\n")) {
        $chunk = fread($conn, 4096);
        if ($chunk === '' || $chunk === false) { return null; }
        $raw .= $chunk;
    }
    [$head, $rest] = explode("\r\n\r\n", $raw, 2);
    $contentLength = 0;
    if (preg_match('/^content-length:\s*(\d+)/mi', $head, $m) === 1) {
        $contentLength = (int) $m[1];
    }
    while (strlen($rest) < $contentLength) {
        $chunk = fread($conn, $contentLength - strlen($rest));
        if ($chunk === '' || $chunk === false) { break; }
        $rest .= $chunk;
    }
    $firstLine = strtok($head, "\r\n") ?: '';
    $parts = explode(' ', $firstLine);
    return ['method' => strtoupper($parts[0] ?? ''), 'path' => $parts[1] ?? '', 'body' => $rest];
};

while (microtime(true) < $deadline) {
    $read = array_merge([$srv], $conns);
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 100_000);
    if ($ready === false || $ready === 0) {
        if ($postCount > 0 && $conns === []) { break; }
        continue;
    }
    foreach ($read as $sock) {
        if ($sock === $srv) {
            $accepted = @stream_socket_accept($srv, 0);
            if ($accepted !== false) {
                $conns[(int) $accepted] = $accepted;
            }
            continue;
        }
        $req = $readHttpRequest($sock);
        if ($req === null) {
            unset($conns[(int) $sock]);
            @fclose($sock);
            continue;
        }
        if ($req['method'] === 'GET') {
            $body = json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r1', 'data' => ['available' => '1.0']]);
            fwrite($sock, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
            continue;
        }
        $postCount++;
        if ($postCount === 1) {
            // Drop immediately after reading the full POST without sending any response bytes.
            unset($conns[(int) $sock]);
            @fclose($sock);
            // Wait briefly for any silent libcurl retry on a second connection.
            $deadline = min($deadline, microtime(true) + 0.4);
            continue;
        }
        $body = json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r2', 'data' => ['taskId' => 'dup_task', 'state' => 'queued']]);
        fwrite($sock, "HTTP/1.1 202 Accepted\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        unset($conns[(int) $sock]);
        @fclose($sock);
        $deadline = 0;
    }
}
foreach ($conns as $c) { @fclose($c); }
@fclose($srv);
echo "POST_COUNT={$postCount}\n";
PHP;
$php1Proc = proc_open(
    [PHP_BINARY, '-r', $php1Code],
    [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $php1Pipes
);
if (is_resource($php1Proc)) {
    $php1Addr = trim((string) fgets($php1Pipes[1]));
    $php1Transport = new CurlTransport();
    $php1Client = new SpicyClient(
        baseUrl: "http://{$php1Addr}/api/v1",
        transport: $php1Transport,
        maxRetries: 0,
        sleeper: static fn (float $s) => null,
    );
    // Warm up the persistent handle with a keep-alive GET.
    $warm = $php1Client->getBalance();
    check('PHP-1 warmup GET establishes idle connection', ($warm['available'] ?? '') === '1.0');
    $php1Threw = false;
    try {
        $php1Client->createTask(model: 'm', input: ['prompt' => 'p']);
    } catch (\SpicyApi\SpicyTransportError) {
        $php1Threw = true;
    }
    $php1Summary = trim((string) stream_get_contents($php1Pipes[1]));
    fclose($php1Pipes[1]);
    @proc_close($php1Proc);
    check('PHP-1 non-idempotent createTask without Idempotency-Key fails instead of silently resending',
        $php1Threw && $php1Summary === 'POST_COUNT=1',
        "threw=" . ($php1Threw ? 'yes' : 'no') . " summary={$php1Summary}");
} else {
    check('PHP-1 loopback server started', false);
}

// A paid call on a warm connection: the server creates the task, the connection dies, and a second
// request is refused. libcurl would send that second request by itself and report only its refusal,
// which reads as "nothing was created". Every attempt has to be one the client knows about.
foreach ([[401, 401], [403, 40301], [429, 42901]] as [$status, $code]) {
    foreach (['CurlTransport' => false, 'a transport around CurlTransport' => true] as $name => $wrapped) {
        foreach ([0, 2] as $maxRetries) {
            $proc = proc_open(
                [PHP_BINARY, __DIR__ . '/srv/drop-then-refuse.php', (string) $status, (string) $code],
                [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            $address = trim((string) fgets($pipes[1]));
            $curl = new CurlTransport();
            $client = new SpicyClient(
                baseUrl: "http://{$address}/api/v1",
                transport: $wrapped ? new ForwardingTransport($curl) : $curl,
                maxRetries: $maxRetries,
                sleeper: static function (float $s): void {},
            );
            $client->quote('m', ['prompt' => 'p']);
            $error = null;
            try {
                $client->createTask('m', ['prompt' => 'p'], idempotencyKey: 'generation-1');
            } catch (SpicyApiError $error) {
            }
            (new CurlTransport())->send('GET', "http://{$address}/stop", [], null, 5.0);
            $creates = (int) trim((string) fgets($pipes[1]));
            fclose($pipes[1]);
            proc_close($proc);

            $label = "$name, warm connection, $maxRetries retries, then $code";
            check("$label: the task may exist", ($error->outcomeUnknown ?? null) === true
                && ($error->idempotencyKey ?? null) === 'generation-1', (string) $error?->getMessage());
            // 401 and 403 end the call on the second attempt; 429 uses up every retry.
            $expected = $maxRetries === 0 ? 1 : ($status === 429 ? 3 : 2);
            check("$label: nothing is sent behind the client's back", $creates === $expected, "sent $creates, expected $expected");
        }
    }
}

// Regression PHP-2: a streamed file upload (resource body) must open a fresh connection instead of
// hitting a dead pooled keep-alive socket and failing with libcurl error 65 (rewind failed).
$php2Code = <<<'PHP'
$srv = stream_socket_server('tcp://127.0.0.1:0', $e, $s);
if ($srv === false) { exit(1); }
stream_set_blocking($srv, false);
echo stream_socket_get_name($srv, false) . "\n";
flush();

$warmConn = null;
$done = false;
$deadline = microtime(true) + 5.0;

while (!$done && microtime(true) < $deadline) {
    $read = $warmConn !== null ? [$srv, $warmConn] : [$srv];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 100_000);
    if ($ready === false || $ready === 0) { continue; }
    foreach ($read as $sock) {
        if ($sock === $warmConn) {
            // Any second request reusing the warmed connection hits an immediate disconnect.
            @fread($sock, 4096);
            @fclose($sock);
            $warmConn = null;
            continue;
        }
        $conn = @stream_socket_accept($srv, 0);
        if ($conn === false) { continue; }
        stream_set_blocking($conn, true);
        stream_set_timeout($conn, 3);
        $raw = '';
        while (!str_contains($raw, "\r\n\r\n")) {
            $chunk = fread($conn, 4096);
            if ($chunk === '' || $chunk === false) { break; }
            $raw .= $chunk;
        }
        [$head, $rest] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        if (str_starts_with($head, 'GET ')) {
            $body = '{"ok":true}';
            fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
            $warmConn = $conn;
            continue;
        }
        $contentLength = 0;
        if (preg_match('/^content-length:\s*(\d+)/mi', $head, $m) === 1) {
            $contentLength = (int) $m[1];
        }
        while (strlen($rest) < $contentLength) {
            $chunk = fread($conn, min(65536, $contentLength - strlen($rest)));
            if ($chunk === '' || $chunk === false) { break; }
            $rest .= $chunk;
        }
        $resp = json_encode(['bytes' => strlen($rest), 'sha256' => hash('sha256', $rest)]);
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($resp) . "\r\n\r\n" . $resp);
        fclose($conn);
        $done = true;
    }
}
if ($warmConn !== null) { @fclose($warmConn); }
@fclose($srv);
PHP;
$php2Proc = proc_open(
    [PHP_BINARY, '-r', $php2Code],
    [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $php2Pipes
);
if (is_resource($php2Proc)) {
    $php2Addr = trim((string) fgets($php2Pipes[1]));
    fclose($php2Pipes[1]);
    $php2Transport = new CurlTransport();
    $warmResp = $php2Transport->send('GET', "http://{$php2Addr}/warmup", [], null, 5.0);
    $uploadData = random_bytes(300_000);
    $uploadTmp = tempnam(sys_get_temp_dir(), 'spicyphp2');
    file_put_contents($uploadTmp, $uploadData);
    $uploadFp = fopen($uploadTmp, 'rb');
    try {
        $putResp = $php2Transport->send('PUT', "http://{$php2Addr}/upload", ['Content-Type' => 'application/octet-stream'], $uploadFp, 5.0);
        $putJson = json_decode($putResp->body, true);
        check('PHP-2 streamed resource upload uses a fresh connection and avoids curl error 65',
            $warmResp->status === 200 && $putResp->status === 200
            && ($putJson['bytes'] ?? 0) === strlen($uploadData)
            && ($putJson['sha256'] ?? '') === hash('sha256', $uploadData),
            $putResp->body);
    } catch (Throwable $e) {
        check('PHP-2 streamed resource upload uses a fresh connection and avoids curl error 65', false, $e->getMessage());
    } finally {
        fclose($uploadFp);
        unlink($uploadTmp);
        @proc_close($php2Proc);
    }
} else {
    check('PHP-2 loopback server started', false);
}

/* Response body size ceiling (both transports) */
echo "response size cap\n";
foreach (['CurlTransport' => new CurlTransport(maxResponseBytes: 1024), 'StreamTransport' => new StreamTransport(maxResponseBytes: 1024)] as $name => $capped) {
    $okResp = $capped->send('GET', "http://127.0.0.1:{$port}/api/v1/large?bytes=1024", [], null, 5.0);
    check("$name allows response exactly at the ceiling", $okResp->status === 200 && strlen($okResp->body) === 1024);
    try {
        $capped->send('GET', "http://127.0.0.1:{$port}/api/v1/large?bytes=65536", [], null, 5.0);
        check("$name aborts response over ceiling", false);
    } catch (SpicyApiError $e) {
        check("$name aborts response over ceiling", str_contains($e->getMessage(), 'exceeded 1024 bytes'), $e->getMessage());
    }
    // Reusing the same transport after an aborted oversized response still works cleanly.
    $afterCap = $capped->send('GET', "http://127.0.0.1:{$port}/api/v1/large?bytes=64", [], null, 5.0);
    check("$name remains usable after aborting an oversized response", $afterCap->status === 200 && strlen($afterCap->body) === 64);
}

/* baseUrl validation */
echo "baseUrl validation\n";
foreach ([
    'http://api.spicyapi.ai/api/v1' => 'HTTPS',
    'https://user:pw@api.spicyapi.ai/api/v1' => 'credentials',
    'https://api.spicyapi.ai/api/v1?x=1' => 'query',
    'not-a-url' => 'absolute',
] as $bad => $needle) {
    try { new SpicyClient(baseUrl: $bad, transport: new CurlTransport()); check("rejects $bad", false); }
    catch (InvalidArgumentException $e) { check("rejects $bad", str_contains($e->getMessage(), $needle), $e->getMessage()); }
}
try { new SpicyClient(baseUrl: 'http://localhost:8731/api/v1', transport: new CurlTransport()); check('allows http on loopback', true); }
catch (Throwable $e) { check('allows http on loopback', false, $e->getMessage()); }

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
