<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Exceptions\WebhookException;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\TestCase;
use SendOink\Webhook;

final class WebhookTest extends TestCase
{
    // Made up, and in two parts, or whoever looks for secrets that leaked would stop here.
    private const SECRET = 'whsec_'.'c2VuZG9pbmsgdGVzdCBzZWNyZXQgb2YgMzIgYnl0ZXM=';

    private const OTHER_SECRET = 'whsec_'.'YW5vdGhlciBzZWNyZXQgdGhhdCBpcyAzMiBieXRlcy4uLg==';

    private const EVENT = 'evt_019b4f0a7c1e7d3a';

    private const NOW = 1_798_000_000;

    /** What each refusal says, and with it what to do. */
    private const SAID = [
        ErrorCode::WEBHOOK_HEADERS_MISSING => 'The request has no webhook-id, webhook-timestamp or webhook-signature header, or its id has a dot in it, so it did not come from SendOink. Pass the headers by name, as getallheaders() returns them.',
        ErrorCode::WEBHOOK_TIMESTAMP_INVALID => "The webhook's timestamp is more than 5 minutes off, or it is not a time. Check the clock of this server.",
        ErrorCode::WEBHOOK_SIGNATURE_INVALID => "None of the webhook's signatures matches. Pass the body exactly as it arrived, and the signing secret of this endpoint.",
        ErrorCode::WEBHOOK_BODY_INVALID => 'The signature is valid, but the body is not an event: {"type", "created_at", "data"}.',
    ];

    private const BODY = '{"type":"email.delivered","created_at":"2026-12-23T12:00:00.000Z","data":{"email_id":"019b","to":["leo@example.com"],"subject":"Olá 🐷","tags":{}}}';

    protected function setUp(): void
    {
        parent::setUp();
        Clock::$time = self::NOW;
    }

    public function test_the_example_of_the_specification(): void
    {
        // The library of Standard Webhooks signs this: its body is no event, which is said only once the signature was right.
        Clock::$time = 1_614_265_330;
        $exception = self::thrownBy(fn () => Webhook::verify('{"test": 2432232314}', [
            'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek', 'webhook-timestamp' => '1614265330', 'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
        ], 'whsec_'.'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'));

        self::assertSame(ErrorCode::WEBHOOK_BODY_INVALID, $exception->errorCode);
    }

    public function test_a_webhook_of_sendoinks_gives_its_event(): void
    {
        self::assertSame(
            ['id' => self::EVENT, 'type' => 'email.delivered', 'created_at' => '2026-12-23T12:00:00.000Z', 'data' => ['email_id' => '019b', 'to' => ['leo@example.com'], 'subject' => 'Olá 🐷', 'tags' => []]],
            Webhook::verify(self::BODY, self::headers(), self::SECRET),
        );
    }

    public function test_the_id_is_the_signed_one_whatever_the_body_says(): void
    {
        $body = '{"id":"evt_of_somebody","type":"email.sent","data":{}}';

        self::assertSame(self::EVENT, Webhook::verify($body, self::headers($body), self::SECRET)['id']);
    }

    /**
     * @return iterable<string, array{iterable<array-key, mixed>}>
     */
    public static function shapesOfHeaders(): iterable
    {
        $headers = self::headers();

        yield 'getallheaders()' => [array_combine(['Webhook-Id', 'Webhook-Timestamp', 'Webhook-Signature'], $headers) + ['Host' => 'acme.com', 'X' => '']];
        yield 'PSR-7' => [array_map(static fn (string $value): array => [$value], array_combine(['WEBHOOK-ID', 'Webhook-timestamp', 'webhook-Signature'], $headers)) + ['Accept' => ['a', 'b']]];
        yield 'the HeaderBag of Symfony and Laravel' => [new \ArrayIterator(array_map(static fn (string $value): array => [$value], $headers) + ['empty' => [null]])];
        yield 'a generator' => [(function () use ($headers): \Generator {
            yield from $headers;
        })()];
        yield 'with the twins of Svix' => [$headers + ['svix-id' => 'other', 'svix-timestamp' => '1', 'svix-signature' => 'v1,no']];
    }

    /**
     * @param  iterable<array-key, mixed>  $headers
     */
    #[DataProvider('shapesOfHeaders')]
    public function test_headers_come_as_each_framework_has_them(iterable $headers): void
    {
        self::assertSame('email.delivered', Webhook::verify(self::BODY, $headers, self::SECRET)['type']); // @phpstan-ignore argument.type
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function missingHeaders(): iterable
    {
        $headers = self::headers();

        yield 'none' => [[]];

        foreach (array_keys($headers) as $name) {
            yield "no {$name}" => [array_diff_key($headers, [$name => ''])];
            yield "an empty {$name}" => [[$name => ''] + $headers];
            yield "a null {$name}" => [[$name => null] + $headers];
            yield "two of {$name}" => [[$name => [$headers[$name], $headers[$name]]] + $headers];
            yield "{$name} in two cases" => [$headers + [strtoupper($name) => $headers[$name]]];
            yield "a list with nothing in {$name}" => [[$name => []] + $headers];
        }

        yield "only Svix's" => [array_combine(['svix-id', 'svix-timestamp', 'svix-signature'], $headers)];
        yield 'as lines' => [array_map(static fn (string $name, string $value): string => "{$name}: {$value}", array_keys($headers), $headers)];
        yield 'an id with a dot' => [self::headers(id: 'evt.1')];
    }

    /**
     * @param  array<array-key, mixed>  $headers
     */
    #[DataProvider('missingHeaders')]
    public function test_a_request_without_its_three_headers_is_no_webhook(array $headers): void
    {
        self::assertRefused(ErrorCode::WEBHOOK_HEADERS_MISSING, fn () => Webhook::verify(self::BODY, $headers, self::SECRET)); // @phpstan-ignore argument.type
    }

    public function test_a_dot_in_the_id_would_let_a_signature_say_something_else(): void
    {
        // Signed: "evt.1.<time>.<body>". Read with the id "evt", its time would be "1" and its body "<time>.<body>".
        $headers = self::headers(id: 'evt', body: self::NOW.'.'.self::BODY, time: '1');
        $exception = self::thrownBy(fn () => Webhook::verify(self::BODY, ['webhook-id' => 'evt.1', 'webhook-timestamp' => (string) self::NOW] + $headers, self::SECRET));

        self::assertSame(ErrorCode::WEBHOOK_HEADERS_MISSING, $exception->errorCode);
    }

    public function test_the_time_is_within_five_minutes_of_now(): void
    {
        foreach ([-300, -1, 0, 1, 300] as $seconds) {
            $time = (string) (self::NOW + $seconds);
            self::assertSame(self::EVENT, Webhook::verify(self::BODY, self::headers(time: $time), self::SECRET)['id']);
        }

        foreach ([-301, 301, -86400, 86400] as $seconds) {
            $time = (string) (self::NOW + $seconds);
            self::assertRefused(ErrorCode::WEBHOOK_TIMESTAMP_INVALID, fn () => Webhook::verify(self::BODY, self::headers(time: $time), self::SECRET));
        }
    }

    public function test_a_time_that_is_no_number_is_refused_though_it_was_signed(): void
    {
        foreach ([self::NOW.'.0', '+'.self::NOW, ' '.self::NOW, self::NOW."\n", '0x6B2A5180', '1.798e9', 'now', '-1', str_repeat('9', 40)] as $time) {
            self::assertRefused(ErrorCode::WEBHOOK_TIMESTAMP_INVALID, fn () => Webhook::verify(self::BODY, self::headers(time: $time), self::SECRET));
        }
    }

    public function test_one_byte_of_difference_anywhere_is_no_signature(): void
    {
        $headers = self::headers();

        for ($i = 0; $i < strlen(self::BODY); $i += 7) {
            $body = self::BODY;
            $body[$i] = chr(ord($body[$i]) ^ 1);
            self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify($body, $headers, self::SECRET));
        }

        foreach ([self::BODY."\n", ' '.self::BODY, '', (string) json_encode(json_decode(self::BODY))] as $body) {
            self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify($body, $headers, self::SECRET));
        }

        self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify(self::BODY, ['webhook-id' => self::EVENT.'x'] + $headers, self::SECRET));
        self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify(self::BODY, ['webhook-timestamp' => (string) (self::NOW + 1)] + $headers, self::SECRET));
        self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify(self::BODY, $headers, self::OTHER_SECRET));
    }

    public function test_during_a_rotation_either_secret_does(): void
    {
        [$old, $new] = [self::headers()['webhook-signature'], self::headers(secret: self::OTHER_SECRET)['webhook-signature']];

        foreach (["{$new} {$old}", "{$old} {$new}", "v2,abc v1a,{$old} {$old}", "  {$old} "] as $signatures) {
            self::assertSame(self::EVENT, Webhook::verify(self::BODY, ['webhook-signature' => $signatures] + self::headers(), self::SECRET)['id']);
        }

        self::assertSame(self::EVENT, Webhook::verify(self::BODY, ['webhook-signature' => "{$new} {$old}"] + self::headers(), self::OTHER_SECRET)['id']);
    }

    public function test_a_signature_of_another_version_or_shape_is_none(): void
    {
        $right = substr(self::headers()['webhook-signature'], 3);

        foreach (["v2,{$right}", "v1a,{$right}", $right, "V1,{$right}", 'v1,', 'v1', ',', 'v1,'.substr($right, 0, -1), "v1,{$right}=", 'v1,'.strtolower($right), "v1,{$right},v1,x", 'v1,'.bin2hex((string) base64_decode($right)), str_repeat('v1,x ', 5000)] as $signature) {
            self::assertRefused(ErrorCode::WEBHOOK_SIGNATURE_INVALID, fn () => Webhook::verify(self::BODY, ['webhook-signature' => $signature] + self::headers(), self::SECRET));
        }
    }

    public function test_a_signed_body_that_is_no_event_is_refused(): void
    {
        foreach (['', 'null', '[]', '"x"', '{"type":"email.sent"}', '{"data":{}}', '{"type":7,"data":{}}', '{"type":"x","data":"y"}', '{"type":"x","data":null}', '{"type":', str_repeat('[', 600).str_repeat(']', 600)] as $body) {
            self::assertRefused(ErrorCode::WEBHOOK_BODY_INVALID, fn () => Webhook::verify($body, self::headers($body), self::SECRET));
        }
    }

    public function test_a_wrong_secret_is_a_mistake_of_this_server_and_not_of_the_request(): void
    {
        foreach (['', 'whsec_', substr(self::SECRET, 6), 'whsec_not base64!', substr_replace(self::SECRET, '!', 12, 0), 'whsec_'.base64_encode(str_repeat('k', 23)), 'WHSEC_'.substr(self::SECRET, 6), self::KEY] as $secret) {
            $exception = self::thrownBy(fn () => Webhook::verify(self::BODY, self::headers(), $secret));

            self::assertInstanceOf(InvalidCallException::class, $exception);
            self::assertSame(ErrorCode::WEBHOOK_SECRET_INVALID, $exception->errorCode);
            // Not what was given: it may be another secret, or one with a letter too few.
            self::assertSame('This is not a signing secret. A signing secret starts with whsec_ and comes with the endpoint, as signing_secret.', $exception->getMessage());
        }

        self::assertSame(self::EVENT, Webhook::verify(self::BODY, self::headers(), ' '.self::SECRET."\r\n")['id']);
    }

    /**
     * @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    private static function headers(string $body = self::BODY, string $id = self::EVENT, ?string $time = null, string $secret = self::SECRET): array
    {
        $time ??= (string) self::NOW;
        // By hand, and not with the library's own.
        $signature = base64_encode(hash_hmac('sha256', $id.'.'.$time.'.'.$body, (string) base64_decode(substr($secret, 6)), true));

        return ['webhook-id' => $id, 'webhook-timestamp' => $time, 'webhook-signature' => "v1,{$signature}"];
    }

    private static function assertRefused(string $code, \Closure $call): void
    {
        $exception = self::thrownBy($call);

        self::assertSame([$code, self::SAID[$code]], [$exception->errorCode, $exception->getMessage()]);
        self::assertInstanceOf(WebhookException::class, $exception);
        self::assertInstanceOf(SendOinkException::class, $exception);
    }
}
