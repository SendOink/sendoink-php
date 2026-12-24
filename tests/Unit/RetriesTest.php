<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
use SendOink\Exceptions\ApiException;
use SendOink\Exceptions\TransportException;
use SendOink\Http\NoAnswer;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

/**
 * What is tried again, when, and what the caller is told once it is given up. Never an email twice, nor silence about one
 * that may have left.
 */
final class RetriesTest extends TestCase
{
    /** A redirect, too, may come after it was done: what wrote it is not the API. */
    private const REDIRECT = 'a redirect';

    /**
     * Ends after which nobody knows if the API did what it was asked.
     *
     * @return array<string, array{Response|\Throwable, string}>
     */
    private static function nobodyKnows(): array
    {
        return [
            'a cut connection' => [new NoAnswer('Empty reply from server'), ErrorCode::CONNECTION_FAILED],
            'no answer in time' => [new NoAnswer('Operation timed out', tookTooLong: true), ErrorCode::TIMEOUT],
            'a 500' => [FakeHttp::refusal(500, 'internal_error'), ErrorCode::INTERNAL_ERROR],
            'a 502 of a proxy' => [FakeHttp::answer(502, '<h1>Bad gateway</h1>'), ErrorCode::HTTP_ERROR],
            'a 503' => [FakeHttp::refusal(503, 'service_unavailable'), ErrorCode::SERVICE_UNAVAILABLE],
            'a 500 with the code of a refusal' => [FakeHttp::refusal(500, 'validation_error'), ErrorCode::VALIDATION_ERROR],
            'a page in the place of the answer' => [FakeHttp::answer(200, '<html>Sign in to the Wi-Fi</html>'), ErrorCode::INVALID_RESPONSE],
            'an answer with nothing in it' => [FakeHttp::answer(204, ''), ErrorCode::INVALID_RESPONSE],
            'an answer cut short' => [FakeHttp::answer(200, '{"id":"019b'), ErrorCode::INVALID_RESPONSE],
            self::REDIRECT => [FakeHttp::answer(302, '', ['Location' => 'https://elsewhere.example']), ErrorCode::UNEXPECTED_REDIRECT],
        ];
    }

    /**
     * Calls that do more when they are done twice.
     *
     * @return array<string, \Closure(SendOink): mixed>
     */
    private static function notRepeatable(): array
    {
        return [
            'apiKeys->create' => fn (SendOink $s) => $s->apiKeys->create(['name' => 'Server']),
            'domains->create' => fn (SendOink $s) => $s->domains->create(['name' => 'acme.com']),
            'inboxes->create' => fn (SendOink $s) => $s->inboxes->create(),
            'sandbox->emails->clear' => fn (SendOink $s) => $s->sandbox->emails->clear(),
            'templates->create' => fn (SendOink $s) => $s->templates->create(['name' => 'Welcome', 'text' => 'Hi']),
            'templates->duplicate' => fn (SendOink $s) => $s->templates->duplicate(self::ID),
            'webhooks->create' => fn (SendOink $s) => $s->webhooks->create(['endpoint' => 'https://acme.com/hook', 'events' => ['email.sent']]),
            'webhooks->replay' => fn (SendOink $s) => $s->webhooks->replay(self::ID),
            'webhooks->rotateSecret' => fn (SendOink $s) => $s->webhooks->rotateSecret(self::ID),
        ];
    }

    /**
     * Every method, by what may be done with it in the dark.
     *
     * @return iterable<string, array{\Closure(SendOink): mixed, bool, bool}>
     */
    public static function everyMethod(): iterable
    {
        foreach (RequestsTest::calls() as $name => [$call, $line]) {
            yield $name => [$call, ! isset(self::notRepeatable()[$name]), ! str_starts_with($line, 'GET ')];
        }
    }

    /**
     * @param  \Closure(SendOink): mixed  $call
     */
    #[DataProvider('everyMethod')]
    public function test_what_may_have_been_done_is_done_again_only_where_that_is_harmless(\Closure $call, bool $isRepeatable, bool $doesSomething): void
    {
        foreach (self::nobodyKnows() as $name => [$end, $code]) {
            $http = new FakeHttp($end);
            // A download gives whatever bytes come.
            if ($end instanceof Response && $end->status < 300 && preg_match('/->(raw|attachment)$/', $this->dataName()) === 1) {
                continue;
            }

            $exception = self::thrownBy(fn () => $call($this->clientWith($http)));

            self::assertCount($isRepeatable && $name !== self::REDIRECT ? 3 : 1, $http->requests, $name);
            self::assertSame($code, $exception->errorCode, $name);
            self::assertSame($doesSomething, $exception->outcomeUnknown, $name);
            self::assertSame($isRepeatable, $http->requests[0]->isRepeatable, $name);
        }
    }

    /**
     * @param  \Closure(SendOink): mixed  $call
     */
    #[DataProvider('everyMethod')]
    public function test_what_never_left_is_tried_again_whatever_it_is(\Closure $call): void
    {
        foreach ([false, true] as $tookTooLong) {
            $http = new FakeHttp(new NoAnswer('Could not connect', $tookTooLong, neverLeft: true));
            $exception = self::thrownBy(fn () => $call($this->clientWith($http)));

            self::assertCount(3, $http->requests);
            self::assertFalse($exception->outcomeUnknown);
            self::assertSame(
                $tookTooLong ? [ErrorCode::TIMEOUT, 'Could not connect to the API in time.'] : [ErrorCode::CONNECTION_FAILED, 'Could not reach the API, or the connection was cut: Could not connect.'],
                [$exception->errorCode, $exception->getMessage()],
            );
        }
    }

    /**
     * @param  \Closure(SendOink): mixed  $call
     */
    #[DataProvider('everyMethod')]
    public function test_a_429_did_nothing_and_is_tried_again_whatever_it_is(\Closure $call): void
    {
        $http = new FakeHttp(FakeHttp::refusal(429, 'rate_limit_exceeded', 1));
        $exception = self::thrownBy(fn () => $call($this->clientWith($http)));

        self::assertCount(3, $http->requests);
        self::assertFalse($exception->outcomeUnknown);
        self::assertSame(1, $exception->retryAfter);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function refusals(): iterable
    {
        yield 'invalid_body' => [400, 'invalid_body'];
        yield 'invalid_api_key' => [401, 'invalid_api_key'];
        yield 'sending_paused' => [403, 'sending_paused'];
        yield 'not_found' => [404, 'not_found'];
        yield 'http_error 408' => [408, 'http_error'];
        yield 'idempotency_key_reused' => [409, 'idempotency_key_reused'];
        yield 'payload_too_large' => [413, 'payload_too_large'];
        yield 'validation_error' => [422, 'validation_error'];
        yield 'a 4xx that says it is a 5xx' => [400, 'internal_error'];
        yield 'a code nobody knew' => [418, 'something_new'];
        yield 'daily_quota_exceeded' => [429, 'daily_quota_exceeded'];
        yield 'monthly_quota_exceeded' => [429, 'monthly_quota_exceeded'];
        yield 'plan_limit_reached' => [429, 'plan_limit_reached'];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_not_argued_with(int $status, string $code): void
    {
        $http = new FakeHttp(FakeHttp::refusal($status, $code));
        $exception = self::thrownBy(fn () => $this->clientWith($http)->emails->send(self::EMAIL));

        self::assertCount(1, $http->requests);
        self::assertInstanceOf(ApiException::class, $exception);
        self::assertSame([$code, $status, false], [$exception->errorCode, $exception->status, $exception->outcomeUnknown]);
        self::assertSame(0.0, Clock::$slept);
    }

    public function test_a_send_keeps_one_key_through_its_tries_and_each_send_has_its_own(): void
    {
        $http = new FakeHttp(new NoAnswer('cut'), FakeHttp::refusal(500, 'internal_error'), FakeHttp::answer(200, ['id' => self::ID]));
        $client = $this->clientWith($http);

        self::assertSame(['id' => self::ID], $client->emails->send(self::EMAIL));
        $client->emails->send(self::EMAIL);

        $keys = array_map(static fn (Request $request): string => $request->headers()['Idempotency-Key'], $http->requests);

        self::assertCount(4, $keys);
        self::assertCount(1, array_unique(array_slice($keys, 0, 3)));
        self::assertNotSame($keys[0], $keys[3]);
        self::assertMatchesRegularExpression('/\Asendoink-php-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $keys[0]);
        self::assertCount(1, array_unique(array_map(static fn (Request $request): ?string => $request->body, $http->requests)));
    }

    /**
     * @return iterable<string, array{\Closure(SendOink, ?string): mixed}>
     */
    public static function sends(): iterable
    {
        yield 'emails->send' => [fn (SendOink $s, ?string $key) => $s->emails->send(self::EMAIL, $key)];
        yield 'emails->batch' => [fn (SendOink $s, ?string $key) => $s->emails->batch([self::EMAIL], $key)];
        yield 'inboxes->messages->reply' => [fn (SendOink $s, ?string $key) => $s->inboxes->messages->reply(self::ID, self::ID, ['text' => 'Hi'], $key)];
    }

    /**
     * @param  \Closure(SendOink, ?string): mixed  $send
     */
    #[DataProvider('sends')]
    public function test_the_callers_key_goes_as_it_is_and_comes_back_in_every_error(\Closure $send): void
    {
        foreach (['order-1042', '!~', str_repeat('k', 256)] as $key) {
            $http = new FakeHttp(FakeHttp::refusal(500, 'internal_error'));
            $exception = self::thrownBy(fn () => $send($this->clientWith($http), $key));

            self::assertSame([$key, $key, $key], array_map(static fn (Request $request): string => $request->headers()['Idempotency-Key'], $http->requests));
            self::assertSame($key, $exception->idempotencyKey);
        }
    }

    /**
     * @param  \Closure(SendOink, ?string): mixed  $send
     */
    #[DataProvider('sends')]
    public function test_the_key_made_by_the_library_comes_back_in_every_error(\Closure $send): void
    {
        foreach ([new NoAnswer('cut'), FakeHttp::refusal(422, 'validation_error'), FakeHttp::answer(200, 'what')] as $end) {
            $http = new FakeHttp($end);
            $exception = self::thrownBy(fn () => $send($this->clientWith($http), null));

            self::assertStringStartsWith('sendoink-php-', (string) $exception->idempotencyKey);
            self::assertSame($http->requests[0]->headers()['Idempotency-Key'], $exception->idempotencyKey);
        }
    }

    /**
     * @param  \Closure(SendOink, ?string): mixed  $send
     */
    #[DataProvider('sends')]
    public function test_a_key_that_no_header_can_hold_is_refused(\Closure $send): void
    {
        // An empty one above all: it would be no key, and the second time a second email.
        foreach (['', ' ', 'order 1042', "a\r\nX-Evil: 1", "a\n", 'pedido-é', str_repeat('k', 257), "\x7f"] as $key) {
            $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID, 'data' => []]));
            $exception = self::thrownBy(fn () => $send($this->clientWith($http), $key));

            self::assertSame(ErrorCode::INVALID_REQUEST, $exception->errorCode);
            self::assertSame('idempotencyKey must be 1 to 256 visible ASCII characters, without spaces. Leave it out, and the library makes one.', $exception->getMessage());
            self::assertSame([], $http->requests);
        }
    }

    public function test_a_doubt_once_there_stays_whatever_comes_after(): void
    {
        foreach ([FakeHttp::refusal(429, 'rate_limit_exceeded', 1), FakeHttp::refusal(429, 'daily_quota_exceeded'), FakeHttp::refusal(401, 'invalid_api_key'), new NoAnswer('no route', neverLeft: true)] as $last) {
            $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(new NoAnswer('cut'), $last))->emails->send(self::EMAIL));

            self::assertTrue($exception->outcomeUnknown);
        }

        // The other way round: refused, then lost.
        $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::refusal(429, 'rate_limit_exceeded'), new NoAnswer('cut')))->emails->send(self::EMAIL));

        self::assertTrue($exception->outcomeUnknown);
        self::assertInstanceOf(TransportException::class, $exception);
    }

    public function test_the_doubt_of_one_call_is_not_the_next_ones(): void
    {
        $client = $this->clientWith(new FakeHttp(new NoAnswer('cut'), FakeHttp::refusal(422, 'validation_error')));

        self::assertTrue(self::thrownBy(fn () => $client->emails->send(self::EMAIL))->outcomeUnknown);
        self::assertFalse(self::thrownBy(fn () => $client->emails->send(self::EMAIL))->outcomeUnknown);
    }

    public function test_the_number_of_tries_is_the_callers(): void
    {
        foreach ([0, 1, 10] as $maxRetries) {
            $http = new FakeHttp(FakeHttp::refusal(503, 'service_unavailable'));
            self::thrownBy(fn () => $this->clientWith($http, $maxRetries)->emails->get(self::ID));

            self::assertCount($maxRetries + 1, $http->requests);
        }
    }

    public function test_the_pauses_double_and_none_is_known_ahead(): void
    {
        foreach ([[0.0, [0.25, 0.5, 1.0, 2.0, 4.0, 4.0]], [1.0, [0.5, 1.0, 2.0, 4.0, 8.0, 8.0]]] as [$dice, $expected]) {
            Clock::reset();
            Clock::$dice = $dice;
            $http = new FakeHttp(new NoAnswer('cut'));
            self::thrownBy(fn () => $this->clientWith($http, 6)->emails->send(self::EMAIL));

            self::assertEqualsWithDelta($expected, self::pauses($http), 0.001);
        }

        Clock::reset();
        $http = new FakeHttp(new NoAnswer('cut'));
        self::thrownBy(fn () => $this->clientWith($http, 1)->emails->send(self::EMAIL));
        self::thrownBy(fn () => $this->clientWith($http, 1)->emails->send(self::EMAIL));

        self::assertNotSame($http->times[1] - $http->times[0], $http->times[3] - $http->times[2]);
    }

    public function test_it_waits_what_the_api_asks_for_and_a_little_more(): void
    {
        Clock::$dice = 1.0;
        $http = new FakeHttp(FakeHttp::refusal(429, 'rate_limit_exceeded', 30), FakeHttp::refusal(503, 'service_unavailable', 0), FakeHttp::answer(200, ['id' => self::ID]));
        $this->clientWith($http)->emails->send(self::EMAIL);

        self::assertEqualsWithDelta([30.25, 0.5], self::pauses($http), 0.001);
        // A second at a time at most, which is all that some systems take.
        self::assertLessThan(1_000_000, max(Clock::$sleeps));
    }

    public function test_a_longer_wait_is_the_callers_to_decide(): void
    {
        foreach ([31, 3600, 999_999_999] as $seconds) {
            $http = new FakeHttp(FakeHttp::refusal(503, 'service_unavailable', $seconds));
            $exception = self::thrownBy(fn () => $this->clientWith($http)->emails->send(self::EMAIL));

            self::assertCount(1, $http->requests);
            self::assertSame($seconds, $exception->retryAfter);
        }

        self::assertSame(0.0, Clock::$slept);
    }

    public function test_a_signal_that_wakes_it_does_not_cut_the_wait(): void
    {
        Clock::$dice = 1.0;
        Clock::$wokenAfter = 0.3;
        $http = new FakeHttp(FakeHttp::refusal(429, 'rate_limit_exceeded', 5), FakeHttp::answer(200, ['id' => self::ID]));
        $this->clientWith($http)->emails->send(self::EMAIL);

        self::assertEqualsWithDelta([5.25], self::pauses($http), 0.001);
    }

    public function test_it_really_sleeps(): void
    {
        Clock::$isReal = true;
        Clock::$dice = 0.0;
        $start = hrtime(true);
        self::thrownBy(fn () => $this->clientWith(new FakeHttp(new NoAnswer('cut')), 1)->emails->send(self::EMAIL));

        self::assertEqualsWithDelta(0.25, (hrtime(true) - $start) / 1e9, 0.2);
    }

    public function test_what_is_no_failure_of_the_network_goes_through_untouched(): void
    {
        // Such as the exception a queue throws from a signal, when the time of a job is over.
        $mistake = new \LogicException('The job took too long.');
        $http = new FakeHttp($mistake);

        try {
            $this->clientWith($http)->emails->send(self::EMAIL);
            self::fail('Nothing was thrown.');
        } catch (\LogicException $thrown) {
            self::assertSame($mistake, $thrown);
        }

        self::assertCount(1, $http->requests);
    }

    /**
     * On the wire, with cURL.
     */
    public function test_the_same_bytes_and_the_same_key_reach_the_api_again(): void
    {
        $client = $this->clientOf(['do' => 'hang up'], ['status' => 503], self::ACCEPTED);

        self::assertSame(['id' => self::ID], $client->emails->send(self::EMAIL));

        $seen = $this->api()->seen();
        self::assertCount(3, $seen);
        self::assertCount(1, array_unique(array_column($seen, 'hash')));
        self::assertCount(1, array_unique(array_map(static fn (array $request): string => $request['headers']['idempotency-key'][0], $seen)));
    }

    /**
     * @return list<float>
     */
    private static function pauses(FakeHttp $http): array
    {
        return array_map(static fn (float $time, float $before): float => $time - $before, array_slice($http->times, 1), array_slice($http->times, 0, -1));
    }
}
