<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Http\HttpClient;
use SendOink\Http\NoAnswer;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;

/**
 * Sends the requests, and tries again those that may be.
 *
 * @internal
 */
final class Transport
{
    /** The longest wait between two tries. When the API asks for more, the exception says how much, and the caller decides. */
    private const LONGEST_WAIT = 30;

    private const LONGEST_PAUSE = 8.0;

    public function __construct(
        private readonly \SensitiveParameterValue $apiKey,
        public readonly string $baseUrl,
        public readonly float $timeout,
        public readonly int $maxRetries,
        public readonly HttpClient $http,
    ) {}

    /**
     * @param  bool  $isRepeatable  Whether doing it twice does no more than doing it once. Only then is it tried again when
     *                              nobody knows if it was done.
     * @return array<string, mixed>
     *
     * @throws SendOinkException
     */
    public function request(string $method, string $path, Answer $answer, bool $isRepeatable, #[\SensitiveParameter] ?string $body = null): array
    {
        $given = $this->run($this->requestTo($method, $path, $body, $isRepeatable), $answer);

        assert(is_array($given));

        return $given;
    }

    /**
     * @throws SendOinkException
     */
    public function download(string $path): string
    {
        $given = $this->run($this->requestTo('GET', $path, null, true, accept: '*/*'), null);

        assert(is_string($given));

        return $given;
    }

    /**
     * Sends email, with an Idempotency-Key that is the same in all of its tries. The path and the body are made once the key is
     * known, so that every exception has the key, also one about an email refused before it left.
     *
     * @param  \Closure(): array{string, string}  $make
     * @return array<string, mixed>
     *
     * @throws SendOinkException
     */
    public function send(#[\SensitiveParameter] \Closure $make, Answer $answer, ?string $idempotencyKey): array
    {
        if ($idempotencyKey !== null && preg_match('/\A[\x21-\x7e]{1,256}\z/', $idempotencyKey) !== 1) {
            throw new InvalidCallException(
                ErrorCode::INVALID_REQUEST,
                'idempotencyKey is 1 to 256 visible ASCII characters, with no spaces. Leave it out to have one made for you.',
            );
        }

        $idempotencyKey ??= 'sendoink-php-'.self::uuid();

        try {
            [$path, $body] = $make();
        } catch (InvalidCallException $exception) {
            throw new InvalidCallException($exception->errorCode, $exception->getMessage(), idempotencyKey: $idempotencyKey);
        }

        $given = $this->run($this->requestTo('POST', $path, $body, true, $idempotencyKey), $answer, $idempotencyKey);

        assert(is_array($given));

        return $given;
    }

    private function requestTo(string $method, string $path, #[\SensitiveParameter] ?string $body, bool $isRepeatable, ?string $idempotencyKey = null, string $accept = 'application/json'): Request
    {
        return new Request(
            $method,
            $this->baseUrl.$path,
            [
                'Authorization' => 'Bearer '.$this->key(),
                'Accept' => $accept,
                'User-Agent' => 'sendoink-php/'.SendOink::VERSION,
                ...($body === null ? [] : ['Content-Type' => 'application/json']),
                ...($idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]),
            ],
            $body,
            $this->timeout,
            $isRepeatable,
        );
    }

    /**
     * @param  ?Answer  $answer  null for whatever bytes come.
     * @return array<string, mixed>|string
     */
    private function run(#[\SensitiveParameter] Request $request, ?Answer $answer, ?string $idempotencyKey = null): array|string
    {
        $outcomeUnknown = false;

        // Each try sends the same bytes with the same key.
        for ($tries = 1; ; $tries++) {
            $given = $this->try($request, $answer);

            if (! $given instanceof Failure) {
                return $given;
            }

            // Only an answer that it was done settles it. A refusal does not: the API looks at the key, the rate and the fields
            // before it looks for an email accepted already, and the try nobody heard of may still be at work. To read does nothing.
            $outcomeUnknown = $outcomeUnknown || ($request->method !== 'GET' && $given->mayHaveBeenDone());

            if ($tries > $this->maxRetries || $given->retryAfter > self::LONGEST_WAIT || ! $given->isWorthAnotherTry($request->isRepeatable)) {
                throw $given->exception($idempotencyKey, $outcomeUnknown);
            }

            // Half a second, then double, never the same twice: programs that failed together do not come back together. Not
            // with mt_rand(), whose numbers are the same in all the processes forked from one.
            $pause = min(self::LONGEST_PAUSE, 0.5 * 2 ** ($tries - 1)) * (0.5 + random_int(0, 1_000_000) / 2_000_000);

            self::wait($given->retryAfter === null ? $pause : $given->retryAfter + $pause / 2);
        }
    }

    /**
     * @return array<string, mixed>|string|Failure
     */
    private function try(#[\SensitiveParameter] Request $request, ?Answer $answer): array|string|Failure
    {
        try {
            $response = $this->http->send($request);
        } catch (NoAnswer $why) {
            // Not kept as the previous one: what it was thrown with holds the request, and the API key with it.
            return $why->tookTooLong
                ? new Failure(ErrorCode::TIMEOUT, "The API gave no whole answer in {$this->timeout} seconds.", neverLeft: $why->neverLeft)
                : new Failure(ErrorCode::CONNECTION_FAILED, 'The API could not be reached, or stopped answering: '.$this->reasonOf($why).'.', neverLeft: $why->neverLeft);
        }

        if ($response->status >= 400) {
            return $this->refusalIn($response);
        }

        if ($response->status >= 300) {
            return new Failure(
                ErrorCode::UNEXPECTED_REDIRECT,
                'The API answered with a redirect, which is not followed: your key would go to another address. Check baseUrl.',
                $response->status,
            );
        }

        if ($response->status >= 200 && $answer === null) {
            return $response->body;
        }

        $given = json_decode($response->body, true);

        if ($response->status < 200 || ! $answer->isIn($given)) {
            return new Failure(
                ErrorCode::INVALID_RESPONSE,
                "The answer (status {$response->status}) is not one of the API's. Check baseUrl, and any proxy on the way.",
                $response->status,
            );
        }

        return $given;
    }

    /**
     * What the API says of an error, or only its status when something else on the way answered.
     */
    private function refusalIn(#[\SensitiveParameter] Response $response): Failure
    {
        $answer = json_decode($response->body, true);
        $error = is_array($answer) && is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $code = $error['code'] ?? null;
        $message = $error['message'] ?? null;

        return new Failure(
            is_string($code) && preg_match('/\A[a-z0-9_]{1,64}\z/', $code) === 1 ? $code : ErrorCode::HTTP_ERROR,
            is_string($message) && $message !== '' ? $this->redacted($message) : "The API answered with status {$response->status}, and no reason.",
            $response->status,
            $this->fieldsIn($error['fields'] ?? null),
            self::secondsIn($response->header('retry-after')),
        );
    }

    /**
     * @return array<array-key, list<string>>
     */
    private function fieldsIn(#[\SensitiveParameter] mixed $given): array
    {
        $fields = [];

        foreach (is_array($given) ? $given : [] as $field => $problems) {
            if (is_array($problems)) {
                $fields[$this->redacted((string) $field)] = array_map(
                    fn (mixed $problem): string => $this->redacted(is_string($problem) ? $problem : (string) json_encode($problem)),
                    array_values($problems),
                );
            }
        }

        return $fields;
    }

    /**
     * The seconds in a Retry-After header: a number, or the time until a date.
     */
    private static function secondsIn(?string $header): ?int
    {
        if ($header === null) {
            return null;
        }

        if (preg_match('/\A\d{1,9}\z/', $header) === 1) {
            return (int) $header;
        }

        // In the one way HTTP writes a date. strtotime() would find a time in almost anything.
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - time());
    }

    /**
     * Why there was no answer, in a few words.
     */
    private function reasonOf(#[\SensitiveParameter] NoAnswer $why): string
    {
        $reason = rtrim(self::cut($this->redacted($why->getMessage()), 300), '.');

        return $reason === '' ? 'no reason given' : $reason;
    }

    /**
     * A text from outside, without the key: a proxy, or a client of the caller's, may repeat the headers it was given.
     */
    private function redacted(#[\SensitiveParameter] string $text): string
    {
        return str_replace($this->key(), '[redacted]', $text);
    }

    public function key(): string
    {
        $key = $this->apiKey->getValue();

        assert(is_string($key));

        return $key;
    }

    /**
     * The first bytes of a text, and never half of a character at its end.
     */
    private static function cut(string $text, int $bytes): string
    {
        return strlen($text) <= $bytes ? $text : (string) preg_replace('/[\xc0-\xff][\x80-\xbf]*\z/', '', substr($text, 0, $bytes));
    }

    /**
     * Waits for that long, also when a signal wakes the process before.
     */
    private static function wait(float $seconds): void
    {
        $until = hrtime(true) + (int) ($seconds * 1e9);

        while (($left = $until - hrtime(true)) > 0) {
            // Some systems take no more than a second at a time.
            usleep((int) min(999_999, ceil($left / 1000)));
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
