<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SendOink\ErrorCode;
use SendOink\Exceptions\TransportException;
use SendOink\Http\CurlClient;
use SendOink\Http\NoAnswer;
use SendOink\Http\Request;
use SendOink\SendOink;
use SendOink\Tests\Support\Certificate;
use SendOink\Tests\Support\FakeApi;
use SendOink\Tests\TestCase;

/**
 * What cURL does on the wire, seen from the other side.
 */
final class CurlClientTest extends TestCase
{
    private const LIST = ['body' => '{"data":[]}'];

    public function test_no_redirect_is_followed(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            $client = $this->clientOf(['status' => $status, 'headers' => ['Location' => $this->api()->address().'/elsewhere/emails']], self::ACCEPTED);
            $exception = self::thrownBy(fn () => $client->emails->send(self::EMAIL));

            self::assertSame(ErrorCode::UNEXPECTED_REDIRECT, $exception->errorCode);
            self::assertSame('The API responded with a redirect. The library does not follow it, because your key would go to another address. Check baseUrl.', $exception->getMessage());
            self::assertSame($status, $exception->status);
            self::assertCount(1, $this->api()->seen());
            self::assertCount(0, $this->api()->seen('elsewhere'));
        }
    }

    /**
     * Nor is what goes in the clear, unless its address says so to the letter.
     */
    public function test_nothing_but_http_is_spoken(): void
    {
        file_put_contents($file = sys_get_temp_dir().'/sendoink-'.bin2hex(random_bytes(6)), 'a secret of this server');

        try {
            foreach (['file:///'.ltrim(str_replace('\\', '/', $file), '/'), 'gopher://127.0.0.1:1/x', 'ftp://127.0.0.1:1/x', 'dict://127.0.0.1:1/x', str_replace('http://', 'telnet://', $this->api()->address()), str_replace('http://', 'HTTP://', $this->api()->address())] as $address) {
                try {
                    (new CurlClient)->send(new Request('GET', $address, [], null, 2, true));
                    self::fail("{$address} was opened.");
                } catch (NoAnswer $why) {
                    self::assertMatchesRegularExpression('/protocol/i', $why->getMessage());
                    self::assertTrue($why->neverLeft);
                }
            }
        } finally {
            unlink($file);
        }
    }

    /**
     * With one setting missing, a request could go to a proxy, or with the headers of another: none goes.
     */
    public function test_a_request_curl_cannot_be_set_up_for_does_not_leave(): void
    {
        // cURL takes no text of more than 8 MB for a setting.
        $address = $this->api()->plays(self::LIST).'/'.str_repeat('a', 8_000_001);

        try {
            (new CurlClient)->send(new Request('GET', $address, [], null, 2, true));
            self::fail('It left.');
        } catch (NoAnswer $why) {
            self::assertSame('this build of cURL does not support a setting that the library needs', $why->getMessage());
            self::assertTrue($why->neverLeft);
        }

        self::assertSame([], $this->api()->seen());
    }

    public function test_a_connection_is_not_shared_by_a_copy_of_its_client(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('__clone');

        clone (new CurlClient);
    }

    public function test_one_connection_serves_every_call_that_is_harmless_to_repeat(): void
    {
        $client = $this->clientOf(self::LIST);
        $client->domains->list();
        $client->domains->list();
        $client->with(timeout: 5)->inboxes->list();
        self::thrownBy(fn () => $client->emails->get(self::ID));
        $client->webhooks->list();

        self::assertCount(1, array_unique(array_column($this->api()->seen(), 'connection')));
    }

    /**
     * cURL sends a request again by itself when the connection it kept turns out to be closed.
     */
    public function test_a_kept_connection_that_was_cut_never_does_a_thing_twice(): void
    {
        $client = $this->clientOf(self::LIST, ['do' => 'hang up']);
        $client->domains->list();
        $exception = self::thrownBy(fn () => $client->domains->create(['name' => 'acme.com']));

        self::assertSame(['GET /domains', 'POST /domains'], array_column($this->api()->seen(), 'line'));
        self::assertSame(ErrorCode::CONNECTION_FAILED, $exception->errorCode);
        self::assertTrue($exception->outcomeUnknown);

        // A send may, since it has a key: all of them have the same.
        $client = $this->clientOf(self::LIST, ['do' => 'hang up'], self::ACCEPTED);
        $client->domains->list();
        $client->emails->send(self::EMAIL);

        $sends = array_slice($this->api()->seen(), 1);
        self::assertCount(2, $sends);
        self::assertSame($sends[0]['headers']['idempotency-key'], $sends[1]['headers']['idempotency-key']);
    }

    /**
     * "Could not connect" is what cURL says here, though the request had been sent once by the connection it kept.
     */
    public function test_a_request_that_was_sent_once_is_never_taken_for_one_that_did_not_leave(): void
    {
        $api = new FakeApi;
        $client = new SendOink(self::KEY, $api->plays(self::LIST, ['do' => 'hang up and close the door']), maxRetries: 0, timeout: 10);
        $client->domains->list();

        self::assertTrue(self::thrownBy(fn () => $client->emails->send(self::EMAIL))->outcomeUnknown);
        // Nobody is there any more, so this one did not leave.
        self::assertFalse(self::thrownBy(fn () => $client->emails->send(self::EMAIL))->outcomeUnknown);
    }

    public function test_what_never_left_is_known_not_to_have_been_done(): void
    {
        $nobody = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($nobody);
        $address = 'http://'.stream_socket_get_name($nobody, false);
        fclose($nobody);

        foreach ([$address, 'https://nobody.invalid'] as $baseUrl) {
            $exception = self::thrownBy(fn () => (new SendOink(self::KEY, $baseUrl, timeout: 10, maxRetries: 1))->apiKeys->create(['name' => 'Server']));

            self::assertInstanceOf(TransportException::class, $exception);
            self::assertSame(ErrorCode::CONNECTION_FAILED, $exception->errorCode);
            self::assertStringStartsWith('Could not reach the API, or the connection was cut: ', $exception->getMessage());
            self::assertFalse($exception->outcomeUnknown);
        }
    }

    public function test_it_waits_no_longer_than_it_was_told(): void
    {
        foreach (['never answer', 'begin and never end'] as $do) {
            $client = $this->clientOf(['do' => $do])->with(timeout: 0.3, maxRetries: 0);
            $start = hrtime(true);
            $exception = self::thrownBy(fn () => $client->emails->send(self::EMAIL));

            self::assertSame(ErrorCode::TIMEOUT, $exception->errorCode);
            self::assertSame('The API did not send a complete response within 0.3 seconds.', $exception->getMessage());
            self::assertTrue($exception->outcomeUnknown);
            self::assertEqualsWithDelta(0.3, (hrtime(true) - $start) / 1e9, 0.25);
        }
    }

    public function test_a_connection_that_does_not_open_in_time_is_told_from_an_answer_that_does_not_come(): void
    {
        // The system takes the connection, and nobody ever says a word of TLS.
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);

        try {
            $exception = self::thrownBy(fn () => (new SendOink(self::KEY, 'https://'.stream_socket_get_name($silent, false), timeout: 0.3, maxRetries: 0))->emails->send(self::EMAIL));
        } finally {
            fclose($silent);
        }

        self::assertSame(ErrorCode::TIMEOUT, $exception->errorCode);
        self::assertSame('Could not connect to the API in time.', $exception->getMessage());
        self::assertFalse($exception->outcomeUnknown);
    }

    public function test_an_answer_cut_in_the_middle_is_none(): void
    {
        $client = $this->clientOf(['do' => 'cut in the middle'])->with(maxRetries: 0);

        foreach ([fn () => $client->emails->send(self::EMAIL), fn () => $client->inboxes->messages->raw(self::ID, self::ID)] as $call) {
            self::assertSame(ErrorCode::CONNECTION_FAILED, self::thrownBy($call)->errorCode);
        }
    }

    public function test_the_headers_are_those_of_the_last_answer_whatever_their_case(): void
    {
        $body = '{"error":{"code":"daily_quota_exceeded","message":"Tomorrow."}}';
        $client = $this->clientOf(['do' => 'raw', 'body' => "HTTP/1.1 103 Early Hints\r\nRetry-After: 99\r\n\r\nHTTP/1.1 429 No\r\nrEtRy-AfTeR:   7  \r\nContent-Length: ".strlen($body)."\r\n\r\n{$body}"]);
        $exception = self::thrownBy(fn () => $client->emails->send(self::EMAIL));

        self::assertSame([429, 7], [$exception->status, $exception->retryAfter]);

        // A header that came twice says nothing.
        $client = $this->clientOf(['status' => 422, 'headers' => ['Retry-After' => ['7', '9']], 'body' => $body]);
        self::assertNull(self::thrownBy(fn () => $client->emails->send(self::EMAIL))->retryAfter);
    }

    public function test_a_large_body_goes_whole_and_at_once(): void
    {
        $email = ['text' => str_repeat('Olá, "mundo" 🐷 / ', 200_000)] + self::EMAIL;
        $this->clientOf(self::ACCEPTED)->emails->send($email);
        [$seen] = $this->api()->seen();

        self::assertGreaterThan(4_000_000, $seen['length']);
        self::assertSame(hash('sha256', (string) json_encode($email, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $seen['hash']);
        // With it, cURL waits up to a second for a leave to send.
        self::assertArrayNotHasKey('expect', $seen['headers']);
        self::assertArrayNotHasKey('transfer-encoding', $seen['headers']);
    }

    public function test_nothing_of_a_request_is_kept_once_it_is_over(): void
    {
        $http = new CurlClient;
        $http->send(new Request('POST', $this->api()->plays(self::ACCEPTED).'/emails', ['Authorization' => 'Bearer x'], '{}', 5, true));
        $idle = (new \ReflectionProperty($http, 'idle'))->getValue($http);

        self::assertInstanceOf(\CurlHandle::class, $idle);
        self::assertSame('', curl_getinfo($idle, CURLINFO_EFFECTIVE_URL));

        // Nor does one request leave anything to the next.
        $http->send(new Request('GET', $this->api()->plays(self::ACCEPTED).'/emails', [], null, 5, true));
        [$seen] = $this->api()->seen();
        self::assertSame([0, false, false], [$seen['length'], isset($seen['headers']['authorization']), isset($seen['headers']['content-type'])]);
    }

    public function test_a_proxy_of_the_environment_sees_no_key(): void
    {
        $proxy = $this->api()->address();
        $this->api()->plays(self::LIST);
        $before = count($this->api()->seen(''));

        putenv("http_proxy={$proxy}");
        putenv("https_proxy={$proxy}");
        putenv("all_proxy={$proxy}");

        try {
            // HTTP, which is for this computer alone, goes to it straight.
            $api = new FakeApi;
            (new SendOink(self::KEY, $api->plays(self::LIST)))->domains->list();
            self::assertCount(1, $api->seen());

            // HTTPS goes through it, closed: it reads where to, and nothing else.
            self::thrownBy(fn () => (new SendOink(self::KEY, 'https://api.sendoink.invalid', timeout: 5, maxRetries: 0))->domains->list());
            $seen = array_slice($this->api()->seen(''), $before);
        } finally {
            putenv('http_proxy');
            putenv('https_proxy');
            putenv('all_proxy');
        }

        self::assertCount(1, $seen);
        self::assertStringStartsWith('CONNECT ', $seen[0]['line']);
        self::assertStringNotContainsString('oink_live', (string) json_encode($seen));
    }

    #[RequiresPhpExtension('openssl')]
    public function test_a_certificate_nobody_vouches_for_is_refused(): void
    {
        $folder = sys_get_temp_dir().'/sendoink-tests-'.bin2hex(random_bytes(6));
        mkdir($folder);

        try {
            $certificate = Certificate::make($folder, 'localhost');
            $api = new FakeApi($certificate);
            $address = str_replace('127.0.0.1', 'localhost', $api->plays(self::ACCEPTED));

            $exception = self::thrownBy(fn () => (new SendOink(self::KEY, $address, timeout: 10, maxRetries: 0))->emails->send(self::EMAIL));

            self::assertSame(ErrorCode::CONNECTION_FAILED, $exception->errorCode);
            self::assertStringEndsWith('. If this computer knows no certificate authorities, set openssl.cafile in php.ini to a file with them.', $exception->getMessage());
            self::assertFalse($exception->outcomeUnknown);
            self::assertSame([], $api->seen());

            // Vouched for in php.ini, it is good for its own name and for no other. The server would rather speak HTTP/2.
            $send = static fn (string $address): string => self::inAnotherProcess(['openssl.cafile' => $certificate], <<<'PHP'
                try {
                    echo (new SendOink\SendOink('oink_live_x', $argv[1], timeout: 10, maxRetries: 0))->emails->cancel('x')['id'];
                } catch (SendOink\Exceptions\SendOinkException $e) {
                    echo $e->errorCode, ' ', json_encode($e->outcomeUnknown);
                }
                PHP, $address);

            self::assertSame(self::ID, $send($address));
            self::assertCount(1, $api->seen());
            self::assertSame('connection_failed false', $send(str_replace('localhost', '127.0.0.1', $address)));
            self::assertCount(1, $api->seen());
        } finally {
            unset($api);
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    /**
     * cURL before 8.16 takes whatever OpenSSL takes, and there are computers set up to take all of it.
     */
    #[RequiresPhpExtension('openssl')]
    public function test_an_old_tls_is_refused_where_the_computer_would_take_it(): void
    {
        $folder = sys_get_temp_dir().'/sendoink-tests-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $before = getenv('OPENSSL_CONF');

        try {
            $certificate = Certificate::make($folder, 'localhost');
            $api = new FakeApi($certificate, isOld: true);
            $address = str_replace('127.0.0.1', 'localhost', $api->plays(self::ACCEPTED));

            file_put_contents("{$folder}/lax.cnf", "openssl_conf = o\n[o]\nssl_conf = s\n[s]\nsystem_default = d\n[d]\nMinProtocol = TLSv1\nCipherString = ALL:@SECLEVEL=0\n");
            putenv("OPENSSL_CONF={$folder}/lax.cnf");

            [$bare, $library] = explode("\n", self::inAnotherProcess(['openssl.cafile' => $certificate], <<<'PHP'
                $handle = curl_init($argv[1]);
                curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
                echo json_encode(is_string(curl_exec($handle))), "\n";

                try {
                    echo (new SendOink\SendOink('oink_live_x', $argv[1], timeout: 10, maxRetries: 0))->emails->cancel('x')['id'];
                } catch (SendOink\Exceptions\SendOinkException $e) {
                    echo $e->errorCode, ' ', json_encode($e->outcomeUnknown);
                }
                PHP, $address));

            self::assertSame('connection_failed false', $library);

            ['version' => $version, 'ssl_version' => $tls] = (array) curl_version();

            if (version_compare($version, '8.16.0', '<') && str_starts_with($tls, 'OpenSSL/')) {
                // The server is there, and answers whoever does not say how old is too old.
                self::assertSame('true', $bare);
            }
        } finally {
            putenv($before === false ? 'OPENSSL_CONF' : "OPENSSL_CONF={$before}");
            unset($api);
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    /**
     * PHP's own limit, which a web server has at 128 MB, and an email as large as the API takes: 25 MB of files.
     */
    public function test_a_large_attachment_fits_in_the_memory_of_a_web_request(): void
    {
        $file = sys_get_temp_dir().'/sendoink-'.bin2hex(random_bytes(6)).'.bin';
        file_put_contents($file, random_bytes(25_000_000));

        try {
            $peak = self::inAnotherProcess(['memory_limit' => '128M'], <<<'PHP'
                $sendoink = new SendOink\SendOink('oink_live_x', $argv[1], timeout: 60);
                $email = ['from' => 'a@acme.com', 'to' => 'b@example.com', 'subject' => 'x', 'text' => 'x'];
                $sendoink->emails->send($email + ['attachments' => [SendOink\Attachment::fromFile($argv[2])]]);
                // Once sent, nothing of it stays in the client.
                echo memory_get_peak_usage(), ' ', memory_get_usage();
                PHP, $this->api()->plays(self::ACCEPTED), $file);

            [$seen] = $this->api()->seen();
            self::assertGreaterThan(33_000_000, $seen['length']);
            self::assertMatchesRegularExpression('/^\d+ \d+$/', $peak);
            self::assertLessThan(128 * 1024 * 1024, (int) explode(' ', $peak)[0]);
            self::assertLessThan(4 * 1024 * 1024, (int) explode(' ', $peak)[1]);
        } finally {
            unlink($file);
        }
    }

    /**
     * With TLS, whoever closes a connection says goodbye to the server first, and it is the other process that is cut off.
     */
    #[RequiresPhpExtension('openssl')]
    #[RequiresPhpExtension('pcntl')]
    public function test_a_forked_process_does_not_close_the_connection_of_the_first(): void
    {
        $folder = sys_get_temp_dir().'/sendoink-tests-'.bin2hex(random_bytes(6));
        mkdir($folder);

        try {
            $certificate = Certificate::make($folder, 'localhost');
            $api = new FakeApi($certificate);

            self::assertSame('done', self::inAnotherProcess(['openssl.cafile' => $certificate], <<<'PHP'
                $client = new SendOink\SendOink('oink_live_x', $argv[1], timeout: 10);
                $client->domains->list();

                if (pcntl_fork() === 0) {
                    $client->inboxes->list();
                    posix_kill(posix_getpid(), SIGKILL);
                }

                pcntl_wait($status);
                $client->domains->list();
                echo 'done';
                PHP, str_replace('127.0.0.1', 'localhost', $api->plays(self::LIST))));

            [$first, $child, $again] = array_column($api->seen(), 'connection');
            self::assertNotSame($first, $child);
            self::assertSame($first, $again);
        } finally {
            unset($api);
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_forked_process_has_a_connection_of_its_own(): void
    {
        $client = $this->clientOf(self::LIST);
        $client->domains->list();

        $children = [];

        for ($i = 0; $i < 3; $i++) {
            $child = pcntl_fork();

            if ($child === 0) {
                // It goes with no farewell, or it would stop the server of the tests as it leaves.
                try {
                    $client->inboxes->list();
                    $client->inboxes->list();
                } finally {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }

            $children[] = $child;
        }

        $client->webhooks->list();
        array_map(static fn (int $child) => pcntl_waitpid($child, $status), $children);

        $connections = [];

        foreach ($this->api()->seen() as $request) {
            $connections[$request['line']][] = $request['connection'];
        }

        self::assertCount(6, $connections['GET /inboxes']);
        self::assertCount(3, array_unique($connections['GET /inboxes']));
        // The parent goes on with the one it had.
        self::assertSame($connections['GET /domains'], $connections['GET /webhooks']);
        self::assertNotContains($connections['GET /domains'][0], $connections['GET /inboxes']);
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_signal_in_the_middle_of_a_call_may_make_one_of_its_own(): void
    {
        $client = $this->clientOf(self::LIST, ['do' => 'never answer'], ['body' => '{"data":[{"id":"from the signal"}]}']);
        $client->domains->list();
        $fromTheSignal = null;

        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use ($client, &$fromTheSignal): void {
            $fromTheSignal = $client->webhooks->list()['data'];
        });
        pcntl_alarm(1);

        try {
            // The signal is heard as soon as cURL gives the time back, before anything else is done with its answer.
            $exception = self::thrownBy(fn () => $client->with(timeout: 1.5, maxRetries: 0)->inboxes->list());
        } finally {
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals(false);
        }

        self::assertSame([['id' => 'from the signal']], $fromTheSignal);
        self::assertSame(ErrorCode::TIMEOUT, $exception->errorCode);
        self::assertSame('The API did not send a complete response within 1.5 seconds.', $exception->getMessage());
    }

    /**
     * @param  array<string, string>  $settings
     */
    private static function inAnotherProcess(array $settings, string $code, string ...$arguments): string
    {
        $options = [];

        foreach ($settings as $name => $value) {
            array_push($options, '-d', "{$name}={$value}");
        }

        $autoload = var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true);
        $process = proc_open([PHP_BINARY, ...$options, '-r', "require {$autoload}; {$code}", '--', ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $written = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $written;
    }
}
