<?php

/**
 * A server that loses one answer: loopback.php runs it as `php drop-then-refuse.php <status> <code>`.
 *
 * Quotes are answered on a kept-alive connection. The first createTask is read in full and its
 * connection closed without a byte, as when the answer is lost after the task was created. Every
 * later createTask is refused. It prints its address, and the number of createTask requests it saw
 * once a request to /stop arrives.
 */

declare(strict_types=1);

[, $status, $code] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo stream_socket_get_name($server, false), "\n";

$creates = 0;
$connections = [];
$deadline = microtime(true) + 10.0;
while (microtime(true) < $deadline) {
    $ready = [$server, ...$connections];
    $none = null;
    if (!stream_select($ready, $none, $none, 1)) { continue; }
    foreach ($ready as $socket) {
        if ($socket === $server) {
            $accepted = stream_socket_accept($server, 0);
            if ($accepted !== false) { $connections[(int) $accepted] = $accepted; }
            continue;
        }
        $request = (string) fgets($socket);
        $length = 0;
        while (!in_array($line = fgets($socket), ["\r\n", false], true)) {
            if (stripos($line, 'content-length:') === 0) { $length = (int) substr($line, 15); }
        }
        if ($length > 0) { stream_get_contents($socket, $length); }

        $isCreate = str_contains($request, '/jobs/createTask');
        if ($request === '' || ($isCreate && ++$creates === 1)) {
            unset($connections[(int) $socket]);
            fclose($socket);
            continue;
        }
        $body = $isCreate
            ? json_encode(['code' => (int) $code, 'msg' => 'Refused.', 'request_id' => 'r2'])
            : json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r1', 'data' => [
                'quoteId' => 'q_1', 'currency' => 'USD', 'estimatedCost' => '0.02', 'maxCharge' => '0.02']]);
        fwrite($socket, sprintf(
            "HTTP/1.1 %s Status\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: %d\r\n\r\n%s",
            $isCreate ? $status : '200',
            strlen($body),
            $body,
        ));
        if (str_contains($request, '/stop')) { break 2; }
    }
}
echo $creates, "\n";
