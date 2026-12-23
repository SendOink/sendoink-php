<?php

/**
 * A small HTTP server that stands for the API: it plays the answers it was given, and keeps what it was asked.
 *
 * It runs by itself, since PHP cannot wait for an answer and give it in one process. Each test has a path of its own
 * here (`/<play>/emails`), so that a request which comes late, from a test already over, is not taken for another's.
 *
 *     POST /_/play/<play>   the answers, in order: the last one answers whatever comes after
 *     GET  /_/seen/<play>   the requests, in order
 *
 *     php server.php [a file with a certificate and its key, to speak TLS] [old, for TLS 1.1 alone]
 */

declare(strict_types=1);

const LONGEST_BODY_KEPT = 1_000_000;

$tls = $argv[1] ?? null;
$isOld = isset($argv[2]);
$versions = $isOld ? STREAM_CRYPTO_METHOD_TLSv1_1_SERVER : STREAM_CRYPTO_METHOD_TLS_SERVER;
$context = stream_context_create($tls === null ? [] : ['ssl' => ['local_cert' => $tls, 'verify_peer' => false, 'alpn_protocols' => 'h2,http/1.1'] + ($isOld ? ['ciphers' => 'ALL:@SECLEVEL=0'] : [])]);
$listener = stream_socket_server('tcp://127.0.0.1:0', $code, $reason, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($listener === false) {
    fwrite(STDERR, $reason);
    exit(1);
}

echo substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1), "\n";

/** @var array<int, resource> $sockets */
$sockets = [];
/** @var array<int, string> $read What came by each connection and is not answered yet. */
$read = [];
/** @var array<int, string> $unsent */
$unsent = [];
/** @var array<int, true> $closing Closed once all is sent. */
$closing = [];
$plays = [];
$seen = [];
$lastSign = time();

$close = function (int $id) use (&$sockets, &$read, &$unsent, &$closing): void {
    @fclose($sockets[$id]);
    unset($sockets[$id], $read[$id], $unsent[$id], $closing[$id]);
};

$write = function (int $id, int $status, array $headers, string $body, ?int $length = null) use (&$unsent): void {
    $lines = ["HTTP/1.1 {$status} Whatever", 'Content-Length: '.($length ?? strlen($body))];

    foreach ($headers as [$name, $value]) {
        $lines[] = "{$name}: {$value}";
    }

    $unsent[$id] = ($unsent[$id] ?? '').implode("\r\n", $lines)."\r\n\r\n".$body;
};

$answer = function (int $id, string $method, string $path, array $headers, string $body) use (&$plays, &$seen, &$unsent, &$closing, &$listener, $write, $close): void {
    [, $play, $rest] = explode('/', $path, 3) + ['', '', ''];

    if ($play === '_') {
        [$what, $of] = explode('/', $rest) + ['', ''];

        if ($what === 'play') {
            $plays[$of] = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $seen[$of] = [];
        }

        $write($id, 200, [], json_encode($seen[$of] ?? [], JSON_THROW_ON_ERROR));
        // PHP's own client reads until the end of the connection, whatever the length says.
        $closing[$id] = true;

        return;
    }

    $isKept = strlen($body) <= LONGEST_BODY_KEPT;
    $seen[$play][] = [
        'line' => "{$method} /{$rest}",
        'headers' => $headers,
        'body' => $isKept ? base64_encode($body) : null,
        'hash' => hash('sha256', $body),
        'length' => strlen($body),
        'connection' => $id,
        'at' => microtime(true),
    ];

    $next = count($plays[$play] ?? []) > 1 ? array_shift($plays[$play]) : ($plays[$play][0] ?? []);
    $text = base64_decode($next['body'] ?? '', true);

    switch ($next['do'] ?? 'answer') {
        case 'answer':
            $write($id, $next['status'] ?? 200, $next['headers'] ?? [], $text);
            break;
        case 'raw':
            $unsent[$id] = ($unsent[$id] ?? '').$text;
            break;
        case 'hang up':
            $close($id);
            break;
        case 'cut in the middle':
            $write($id, 200, [], '{"id":', 100);
            $closing[$id] = true;
            break;
        case 'begin and never end':
            $write($id, 200, [], '{"id":', 100);
            break;
        case 'never answer':
            break;
        case 'hang up and close the door':
            fclose($listener);
            $listener = null;
            $close($id);
            break;
    }
};

$next = 0;

while (time() - $lastSign < 120) {
    $readable = [...($listener === null ? [] : ['door' => $listener]), ...array_combine(array_map(fn (int $id): string => "c{$id}", array_keys($sockets)), $sockets)];
    $writable = array_combine(array_map(fn (int $id): string => "c{$id}", array_keys($unsent)), array_map(fn (int $id) => $sockets[$id], array_keys($unsent)));
    $broken = null;

    if ($readable === [] && $writable === []) {
        break;
    }

    if (@stream_select($readable, $writable, $broken, 5) === false) {
        break;
    }

    foreach ($writable as $name => $socket) {
        $id = (int) substr($name, 1);
        $sent = @fwrite($socket, $unsent[$id]);
        $unsent[$id] = substr($unsent[$id], (int) $sent);

        if ($unsent[$id] === '') {
            unset($unsent[$id]);

            if (isset($closing[$id])) {
                $close($id);
            }
        } elseif ($sent === false) {
            $close($id);
        }
    }

    foreach ($readable as $name => $socket) {
        $lastSign = time();

        if ($name === 'door') {
            $socket = @stream_socket_accept($listener, 0);

            if ($socket === false) {
                continue;
            }

            // Whoever does not trust the certificate leaves here.
            if ($tls !== null && @stream_socket_enable_crypto($socket, true, $versions) !== true) {
                fclose($socket);

                continue;
            }

            stream_set_blocking($socket, false);
            $sockets[++$next] = $socket;
            $read[$next] = '';

            continue;
        }

        $id = (int) substr($name, 1);

        if (! isset($sockets[$id])) {
            continue;
        }

        // TLS may have more ready than the socket shows.
        do {
            $piece = @fread($socket, 1 << 20);
            $read[$id] .= (string) $piece;
        } while ($piece !== '' && $piece !== false);

        while (isset($read[$id]) && ($end = strpos($read[$id], "\r\n\r\n")) !== false) {
            $lines = explode("\r\n", substr($read[$id], 0, $end));
            [$method, $path] = explode(' ', array_shift($lines));
            $headers = [];

            foreach ($lines as $line) {
                [$header, $value] = explode(':', $line, 2);
                $headers[strtolower($header)][] = trim($value);
            }

            $length = (int) ($headers['content-length'][0] ?? 0);

            if (strlen($read[$id]) < $end + 4 + $length) {
                break;
            }

            $body = substr($read[$id], $end + 4, $length);
            $read[$id] = substr($read[$id], $end + 4 + $length);
            $answer($id, $method, $path, $headers, $body);
        }

        if (isset($sockets[$id]) && feof($sockets[$id])) {
            $close($id);
        }
    }
}
