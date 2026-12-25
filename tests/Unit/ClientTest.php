<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Http\CurlClient;
use SendOink\Http\NoAnswer;
use SendOink\Http\Request;
use SendOink\SendOink;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

/**
 * How a client is made, and what it never shows.
 */
final class ClientTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['SENDOINK_API_KEY'], $_SERVER['SENDOINK_API_KEY']);
        putenv('SENDOINK_API_KEY');
    }

    public function test_the_key_goes_as_it_is_without_what_a_paste_brings(): void
    {
        foreach ([self::KEY, ' '.self::KEY."\r\n", "\t".self::KEY] as $key) {
            $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x']));
            (new SendOink($key, httpClient: $http))->emails->get(self::ID);

            self::assertSame('Bearer '.self::KEY, $http->requests[0]->headers()['Authorization']);
            self::assertSame('https://api.sendoink.com/emails/'.self::ID, $http->requests[0]->url);
            self::assertSame(30.0, $http->requests[0]->timeout);
        }
    }

    public function test_with_no_key_given_it_is_the_environments(): void
    {
        $keyOf = function (?string $key = null): string {
            $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x']));
            (new SendOink($key, httpClient: $http))->emails->get(self::ID);

            return $http->requests[0]->headers()['Authorization'];
        };

        putenv('SENDOINK_API_KEY=from-getenv');
        self::assertSame('Bearer from-getenv', $keyOf());
        $_SERVER['SENDOINK_API_KEY'] = 'from-server';
        self::assertSame('Bearer from-server', $keyOf());
        $_ENV['SENDOINK_API_KEY'] = 'from-env';
        self::assertSame('Bearer from-env', $keyOf());
        // Empty in one of them is nothing said there.
        $_ENV['SENDOINK_API_KEY'] = '';
        self::assertSame('Bearer from-server', $keyOf());

        self::assertSame('Bearer '.self::KEY, $keyOf(self::KEY));
        // An empty key was given, and is a mistake: another account's in the environment is not what was meant.
        self::assertSame(ErrorCode::INVALID_CONFIGURATION, self::thrownBy(fn () => $keyOf(''))->errorCode);
    }

    public function test_no_key_anywhere_is_said_at_once(): void
    {
        $exception = self::thrownBy(fn () => new SendOink);

        self::assertInstanceOf(InvalidCallException::class, $exception);
        self::assertSame('There is no API key. Pass it to new SendOink(), or set SENDOINK_API_KEY. Keys are made in the dashboard: a live one under API keys, a test one under Sandbox.', $exception->getMessage());
    }

    public function test_a_key_that_would_write_headers_of_its_own_is_refused_and_not_repeated(): void
    {
        foreach (["oink_live_a\r\nX-Evil: 1", 'oink_live_a b', "oink_live_\0a", 'oink_live_é', "oink_live_\x7f"] as $key) {
            $exception = self::thrownBy(fn () => new SendOink($key));

            self::assertSame(ErrorCode::INVALID_CONFIGURATION, $exception->errorCode);
            self::assertSame('The API key has a character no key has. Copy it again: it starts with oink_.', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        foreach ([
            'https://api.sendoink.com' => 'https://api.sendoink.com',
            'https://api.sendoink.com///' => 'https://api.sendoink.com',
            'HTTPS://proxy.acme.com:8443/sendoink/' => 'HTTPS://proxy.acme.com:8443/sendoink',
            'https://[2001:db8::1]:8443' => 'https://[2001:db8::1]:8443',
            'http://localhost' => 'http://localhost',
            'http://localhost:8000/api' => 'http://localhost:8000/api',
            'http://api.localhost:6677' => 'http://api.localhost:6677',
            'http://127.0.0.1:1' => 'http://127.0.0.1:1',
            'http://[::1]:80/' => 'http://[::1]:80',
        ] as $given => $kept) {
            yield $given => [$given, $kept];
        }
    }

    #[DataProvider('addresses')]
    public function test_the_api_is_where_the_caller_says(string $given, string $kept): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['data' => []]));
        (new SendOink(self::KEY, $given, httpClient: $http))->domains->list();

        self::assertSame("{$kept}/domains", $http->requests[0]->url);
    }

    public function test_an_address_that_would_give_the_key_away_is_refused(): void
    {
        foreach ([
            '', 'api.sendoink.com', '//api.sendoink.com', 'ftp://api.sendoink.com', 'file:///etc/passwd', 'https://', 'https:///x', "https://api.sendoink.com\n", ' https://api.sendoink.com',
            'http://api.sendoink.com', 'http://localhost.evil.com', 'http://evil.com/localhost', 'http://evil.com#localhost', 'http://127.0.0.1.evil.com', 'http://127.evil.com', 'http://localhost@evil.com', 'http://evillocalhost', 'http://127.0.0.1:80@evil.com', 'http://10.0.0.1', 'http://[::2]', 'http://.localhost',
            'https://user@api.sendoink.com', 'https://user:password@api.sendoink.com', 'https://api.sendoink.com?x=1', 'https://api.sendoink.com/#x', 'https://api.sendoink.com/a b', "https://api.sendoink.com/\r\nX: y", 'https://api.sendoink.com\@evil.com', 'https://api.sendoink.com/\evil', 'https://évil.com', 'https://api.sendoink.com:port', 'https://a,b',
        ] as $address) {
            $exception = self::thrownBy(fn () => new SendOink(self::KEY, $address));

            self::assertSame(ErrorCode::INVALID_CONFIGURATION, $exception->errorCode, $address);
            // Not what was given, which may have a password in it.
            self::assertSame('baseUrl must be an https:// address, such as https://api.sendoink.com, without a user, a question mark or a hash. Only an address of this computer may use http://: over a network, anybody on the way could read your key.', $exception->getMessage());
        }
    }

    public function test_settings_out_of_reason_are_refused(): void
    {
        // Milliseconds among them, as other libraries count.
        foreach ([0, -1, 0.0009, 600.1, 30_000, INF, -INF, NAN] as $timeout) {
            self::assertSame('timeout must be a number of seconds, more than 0 and up to 600.', self::thrownBy(fn () => new SendOink(self::KEY, timeout: $timeout))->getMessage());
            self::assertSame('timeout must be a number of seconds, more than 0 and up to 600.', self::thrownBy(fn () => (new SendOink(self::KEY))->with(timeout: $timeout))->getMessage());
        }

        foreach ([-1, 11, PHP_INT_MAX] as $maxRetries) {
            self::assertSame('maxRetries must be a whole number from 0 to 10.', self::thrownBy(fn () => new SendOink(self::KEY, maxRetries: $maxRetries))->getMessage());
            self::assertSame('maxRetries must be a whole number from 0 to 10.', self::thrownBy(fn () => (new SendOink(self::KEY))->with(maxRetries: $maxRetries))->getMessage());
        }
    }

    public function test_the_first_and_the_last_of_what_is_in_reason_are_taken(): void
    {
        foreach ([[0.001, 0], [600.0, 10]] as [$timeout, $maxRetries]) {
            $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x']));
            $client = new SendOink(self::KEY, timeout: $timeout, maxRetries: $maxRetries, httpClient: $http);
            $client->emails->get(self::ID);
            $client->with(timeout: $timeout, maxRetries: $maxRetries)->emails->get(self::ID);

            self::assertSame([$timeout, $timeout], array_map(static fn ($request): float => $request->timeout, $http->requests));
        }
    }

    public function test_with_nothing_said_a_call_is_tried_three_times(): void
    {
        $http = new FakeHttp(FakeHttp::refusal(503, 'service_unavailable'));
        self::thrownBy(fn () => (new SendOink(self::KEY, httpClient: $http))->emails->get(self::ID));

        self::assertCount(3, $http->requests);
    }

    public function test_a_client_with_other_settings_leaves_the_first_as_it_was(): void
    {
        $http = new FakeHttp(FakeHttp::refusal(503, 'service_unavailable'));
        $client = new SendOink(self::KEY, 'http://localhost:1', timeout: 20, maxRetries: 1, httpClient: $http);

        self::thrownBy(fn () => $client->with(timeout: 2.5)->emails->get(self::ID));
        self::thrownBy(fn () => $client->with(maxRetries: 0)->emails->get(self::ID));
        self::thrownBy(fn () => $client->with(3, 0)->with()->emails->get(self::ID));
        self::thrownBy(fn () => $client->emails->get(self::ID));

        self::assertSame([2.5, 2.5, 20.0, 3.0, 20.0, 20.0], array_map(static fn ($request): float => $request->timeout, $http->requests));
        self::assertSame(['http://localhost:1/emails/'.self::ID], array_values(array_unique(array_map(static fn ($request): string => $request->url, $http->requests))));
        self::assertSame(['Bearer '.self::KEY], array_values(array_unique(array_map(static fn ($request): string => $request->headers()['Authorization'], $http->requests))));
    }

    public function test_every_method_goes_by_the_settings_of_its_client(): void
    {
        foreach (RequestsTest::calls() as $name => [$call]) {
            $http = new FakeHttp(FakeHttp::refusal(429, 'rate_limit_exceeded'));
            self::thrownBy(fn () => $call($this->clientWith($http)->with(timeout: 5, maxRetries: 1)));

            self::assertSame([5.0, 5.0], array_map(static fn ($request): float => $request->timeout, $http->requests), $name);
        }
    }

    public function test_no_way_of_writing_a_client_down_shows_the_key(): void
    {
        $client = $this->clientOf(['body' => '{"id":"x"}']);
        // Used once: the handle of cURL is there too.
        $client->emails->get(self::ID);

        $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x']));
        $this->clientWith($http)->emails->get(self::ID);

        foreach (['the client' => $client, 'a resource' => $client->emails, 'a client with other settings' => $client->with(timeout: 1), 'a request' => $http->requests[0]] as $name => $object) {
            ob_start();
            var_dump($object);
            var_dump((array) $object);
            $written = ob_get_clean().print_r($object, true).var_export($object, true).json_encode($object).json_encode((array) $object);

            self::assertGreaterThan(500, strlen($written));
            self::assertStringNotContainsString('7Hk2mQ9x', $written, $name);

            try {
                $written = serialize($object);
                self::fail("{$name} was serialized.");
            } catch (\Exception $exception) {
                self::assertStringNotContainsString('7Hk2mQ9x', (string) $exception);
            }
        }

        foreach ([$client, ['job' => ['client' => $client]]] as $given) {
            self::assertSame('A SendOink client holds your API key, so it cannot be serialized. Create it where you use it: in the handle() method of a job, not in its constructor.', self::thrownBy(fn () => serialize($given))->getMessage());
        }
    }

    /**
     * Error trackers send the arguments of each call in a stack trace, where a server's settings keep them.
     */
    public function test_no_stack_trace_has_the_key_or_what_an_email_says(): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');
        $secret = 'https://acme.com/reset/s3cr3t';
        $email = ['html' => "<a href='{$secret}'>Reset</a>"] + self::EMAIL;
        $throwing = new class implements \Stringable
        {
            public function __toString(): string
            {
                throw new \DomainException('No.');
            }
        };

        $calls = [
            'refused by the API' => fn () => $this->clientWith(new FakeHttp(FakeHttp::refusal(422, 'validation_error')))->emails->send($email),
            'lost' => fn () => $this->clientWith(new FakeHttp(new NoAnswer('cut')), 0)->emails->batch([$email]),
            'not an answer' => fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(200, $secret)), 0)->inboxes->messages->reply(self::ID, self::ID, ['text' => $secret]),
            'thrown by the HTTP client' => fn () => $this->clientWith(new FakeHttp(fn () => throw new \LogicException('No.')))->emails->send($email),
            'thrown by a view' => fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(200, '')))->emails->send(['text' => $throwing] + $email),
            'refused before it left' => fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(200, '')))->emails->send($email + ['x' => NAN]),
            'no such address' => fn () => (new SendOink(self::KEY, 'http://127.0.0.1:1', maxRetries: 0))->emails->send($email),
            'thrown by cURL' => fn () => (new CurlClient)->send(new Request('POST', 'http://127.0.0.1:1', ['Authorization' => self::KEY], $secret, 1, true)),
            'a wrong setting' => fn () => new SendOink(self::KEY, 'http://evil.com'),
            'a wrong setting later' => fn () => (new SendOink(self::KEY))->with(timeout: 0),
            'a webhook' => fn () => \SendOink\Webhook::verify($secret, [], self::KEY),
            'a webhook with no signature' => fn () => \SendOink\Webhook::verify($secret, ['webhook-id' => '1', 'webhook-timestamp' => (string) time(), 'webhook-signature' => 'x'], 'whsec_'.base64_encode(str_repeat('7Hk2mQ9x', 4))),
        ];

        try {
            foreach ($calls as $name => $call) {
                try {
                    $call();
                    self::fail("{$name}: nothing was thrown.");
                } catch (\RuntimeException|\LogicException $thrown) {
                    $frames = 0;

                    for ($exception = $thrown; $exception !== null; $exception = $exception->getPrevious()) {
                        self::assertStringNotContainsString('7Hk2mQ9x', $exception->getMessage());

                        foreach ($exception->getTrace() as $frame) {
                            if (str_starts_with($frame['class'] ?? '', 'SendOink\\') && ! str_starts_with($frame['class'], 'SendOink\\Tests\\')) {
                                $frames++;
                                self::assertArrayHasKey('args', $frame);
                                self::assertFalse(self::holds($frame['args'], ['7Hk2mQ9x', 's3cr3t']), "{$name}: {$frame['class']}::{$frame['function']}() shows it.");
                            }
                        }
                    }

                    self::assertGreaterThan(0, $frames, $name);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    /**
     * Whether a text is anywhere in a value, as deep as a tracker of errors may look: private fields, and what a closure took
     * with it.
     *
     * @param  list<string>  $texts
     */
    private static function holds(mixed $value, array $texts, int $depth = 0): bool
    {
        if (is_string($value)) {
            return array_filter($texts, static fn (string $text): bool => str_contains($value, $text)) !== [];
        }

        if ($depth > 8 || (! is_array($value) && ! is_object($value)) || $value instanceof TestCase || $value instanceof FakeHttp) {
            return false;
        }

        $inside = $value instanceof \Closure ? (new \ReflectionFunction($value))->getStaticVariables() : (array) $value;

        foreach ($inside as $item) {
            if (self::holds($item, $texts, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    public function test_a_misspelt_setting_is_not_passed_over(): void
    {
        foreach ([fn () => new SendOink(self::KEY, retries: 3), fn () => (new SendOink(self::KEY))->emails->send(self::EMAIL, idempotency_key: 'x'), fn () => (new SendOink(self::KEY))->emails->send(self::EMAIL, ['idempotency_key' => 'x'])] as $call) { // @phpstan-ignore argument.unknown, argument.unknown, argument.type
            try {
                $call();
                self::fail('Nothing was thrown.');
            } catch (\Error $error) {
                self::assertMatchesRegularExpression('/Unknown named parameter|must be of type \?string, array given/', $error->getMessage());
            }
        }
    }
}
