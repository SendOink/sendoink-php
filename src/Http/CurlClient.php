<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * Sends the requests with cURL, and keeps the connection for the next one, so that a worker with many emails to send opens
 * it once.
 */
final class CurlClient implements HttpClient
{
    /** The seconds to wait for a connection, of those the request has. */
    private const CONNECT_TIMEOUT = 10.0;

    /**
     * Connections of a process this one was forked from. Never used, nor closed before their time: closing one says goodbye
     * to the server in the name of the other process, which may be using it.
     *
     * @var list<\CurlHandle>
     */
    private static array $inherited = [];

    private ?\CurlHandle $idle = null;

    private int|false $process = false;

    public function send(#[\SensitiveParameter] Request $request): Response
    {
        $handle = $this->take();
        $headers = [];

        try {
            if (! curl_setopt_array($handle, self::options($request, $headers))) {
                // Such as a cURL built with no TLS. Without all of them, the request does not leave.
                throw new NoAnswer('this cURL does not take the settings the library needs', neverLeft: true);
            }

            $body = curl_exec($handle);

            if (! is_string($body)) {
                throw self::noAnswer($handle);
            }

            return new Response(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $headers, $body);
        } finally {
            // It would keep a copy of the body, attachments and all, and the API key, for as long as the worker lives.
            curl_reset($handle);
            $this->idle = $handle;
        }
    }

    /**
     * The handle nobody is using, or a new one. It is taken away while it is in use: a signal that comes in the middle of a
     * request, or another coroutine of Swoole, may send an email of its own.
     */
    private function take(): \CurlHandle
    {
        [$handle, $this->idle] = [$this->idle, null];

        if ($handle !== null && $this->process !== getmypid()) {
            // Two processes on one connection would read each other's answers.
            self::$inherited = [...self::$inherited, $handle];
            $handle = null;
        }

        $this->process = getmypid();
        $handle ??= curl_init();

        return $handle !== false ? $handle : throw new NoAnswer('cURL could not start', neverLeft: true);
    }

    /**
     * @param  array<string, list<string>>  $headers  Where the headers of the answer are put.
     * @return array<int, mixed>
     */
    private static function options(#[\SensitiveParameter] Request $request, array &$headers): array
    {
        $isHttps = ! str_starts_with($request->url, 'http://');
        $milliseconds = static fn (float $seconds): int => max(1, (int) round($seconds * 1000));
        // cURL waits up to a second for a server to say that it may send a large body. It just sends it.
        $lines = ['Expect:'];

        foreach ($request->headers() as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            // The version the tests speak. With one request at a time, HTTP/2 has nothing to add.
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_TIMEOUT_MS => $milliseconds($request->timeout),
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds(min($request->timeout, self::CONNECT_TIMEOUT)),
            // Without it, some builds of cURL cannot count less than a second, or stop the process with a signal.
            CURLOPT_NOSIGNAL => true,
            // When a kept connection turns out to be closed, cURL sends the request again by itself, and tells nobody. One
            // that would do more when done twice goes by a connection of its own.
            CURLOPT_FRESH_CONNECT => ! $request->isRepeatable,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // The headers of an answer before this one, such as a 100 or a proxy's.
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower($name)][] = trim($value);
                }

                return strlen($line);
            },
        ];

        // PHP 8.2 may not have the newer name.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[(int) constant('CURLOPT_PROTOCOLS_STR')] = $isHttps ? 'https' : 'http';
        } else {
            $options[CURLOPT_PROTOCOLS] = $isHttps ? CURLPROTO_HTTPS : CURLPROTO_HTTP;
        }

        if (! $isHttps) {
            // An address of this computer: a proxy named in the environment would read the key, which HTTP does not hide.
            $options[CURLOPT_PROXY] = '';
        } elseif (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && (string) ini_get('curl.cainfo') === '' && (string) ini_get('openssl.cafile') === '') {
            // PHP for Windows comes with no list of certificate authorities. Windows has one.
            $options[CURLOPT_SSL_OPTIONS] = constant('CURLSSLOPT_NATIVE_CA');
        }

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        } elseif (in_array($request->method, ['POST', 'PATCH'], true)) {
            // With nothing in it, and saying so: a server may refuse one that does not tell its length.
            $options[CURLOPT_POSTFIELDS] = '';
            $lines[] = 'Content-Type:';
        }

        return $options + [CURLOPT_HTTPHEADER => $lines];
    }

    private static function noAnswer(\CurlHandle $handle): NoAnswer
    {
        $code = curl_errno($handle);
        $reason = curl_error($handle) ?: (string) curl_strerror($code);

        if (in_array($code, [CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE], true)) {
            $reason .= '. If this computer knows no certificate authorities, set openssl.cafile in php.ini to a file with them';
        }

        return new NoAnswer(
            $reason,
            tookTooLong: $code === CURLE_OPERATION_TIMEDOUT,
            // By the bytes sent and not by the kind of error: "could not connect" may come after the request was sent once
            // by a kept connection that was cut.
            neverLeft: curl_getinfo($handle, CURLINFO_REQUEST_SIZE) === 0,
        );
    }

    /** Two of them would use the same connection. */
    private function __clone() {}
}
