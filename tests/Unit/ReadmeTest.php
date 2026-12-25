<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Http\CurlClient;
use SendOink\Http\HttpClient;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

/**
 * The README, held to the library: its examples are run as they are written, and its tables and links say what is there.
 */
final class ReadmeTest extends TestCase
{
    private const DAY = 86_400;

    /** The examples that are of a framework, or of a web server: a word of each. */
    private const NOT_RUN = ["env('SENDOINK_API_KEY')", '$this->app->singleton(', 'Illuminate\Http\Request'];

    private const WEBHOOK = "file_get_contents('php://input')";

    private const INBOXES = 'inboxes->messages->reply(';

    private const SANDBOX = 'sandbox->emails->list(to: ';

    private const REPOSITORY = 'https://github.com/SendOink/sendoink-php';

    /** What sendoink.com and its dashboard show for the first email. Whoever changes it changes it there too. */
    private const WEBSITE = <<<'PHP'
        // composer require sendoink/sendoink
        use SendOink\SendOink;

        $sendoink = new SendOink(); // reads SENDOINK_API_KEY

        $email = $sendoink->emails->send([
            'from' => 'Acme <hello@acme.com>',
            'to' => 'ana@example.com',
            'subject' => 'Welcome aboard!',
            'html' => '<h1>Hello!</h1>',
        ]);

        echo $email['id'];
        PHP;

    /** Where the page may lead, besides its own headings, the files of its repository and the docs. */
    private const ADDRESSES = [
        'https://sendoink.com',
        'https://sendoink.com/docs',
        'https://sendoink.com/quickstart',
        'https://sendoink.com/llms.txt',
        'https://sendoink.com/brand/logo-light.png',
        'https://sendoink.com/brand/logo-dark.png',
        self::REPOSITORY.'/issues',
        self::REPOSITORY.'/actions/workflows/test.yml',
        self::REPOSITORY.'/actions/workflows/test.yml/badge.svg?branch=main',
        'https://github.com/SendOink/.github/blob/main/SECURITY.md',
        'https://github.com/SendOink/.github/blob/main/CONTRIBUTING.md',
        'https://packagist.org/packages/sendoink/sendoink',
        'https://img.shields.io/packagist/v/sendoink/sendoink',
        'https://img.shields.io/badge/license-MIT-blue',
        'https://semver.org',
    ];

    /** The pages of the docs it may lead to. Nothing here can tell whether one is there: open it before you add it. */
    private const DOCS = ['api', 'authentication', 'domains', 'errors', 'idempotency', 'inboxes', 'laravel', 'moving-from-resend', 'sandbox', 'templates'];

    /** Whom it tells people to write to. */
    private const MAILBOXES = ['security@sendoink.com', 'support@sendoink.com'];

    /**
     * What each example asks of the API, each request with its body; what it prints; and, where the example is about them, the
     * headers and the timeout of its requests.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2: string, 3?: array<string, string>, 4?: float}>
     */
    public static function examples(): iterable
    {
        $id = self::ID;
        $receipt = '"from":"Acme <hello@acme.com>","to":"leo@example.com","subject":"Your receipt"';

        yield 'send' => ['new SendOink(); // reads SENDOINK_API_KEY', ['POST /emails {'.$receipt.',"html":"<p>Thanks for your order, Leo.</p>"}'], $id, ['Authorization' => 'Bearer '.self::KEY]];
        yield 'attachments' => ['Attachment::fromFile(', [
            'POST /emails {"from":"Acme <hello@acme.com>","to":["leo@example.com","ana@example.com"],"reply_to":"support@acme.com","subject":"Your invoice","text":"The invoice is attached.",'
            .'"attachments":[{"filename":"invoice.pdf","content":"'.base64_encode('%PDF').'"},{"filename":"orders.csv","content":"'.base64_encode("day,orders\n1,42\n").'"},{"filename":"terms.pdf","path":"https://acme.com/terms.pdf"}],'
            .'"tags":[{"name":"kind","value":"invoice"}],"scheduled_at":"tomorrow at 9am ET"}',
        ], ''];
        yield 'a batch' => ['emails->batch(', ['POST /emails/batch [{"from":"Acme <hello@acme.com>","to":"leo@example.com","subject":"Hello, Leo","text":"Welcome."},{"to":"ana@example.com","template":{"id":"welcome","variables":{"NAME":"Ana"}}}]'], "{$id}\nanother\n"];
        // The time that it moves to is looked at below.
        yield 'check, reschedule, cancel' => ['emails->cancel(', ['POST /emails {"to":"leo@example.com","template":{"id":"welcome"},"scheduled_at":"in 2 hours"}', "PATCH /emails/{$id} {\"scheduled_at\":\"%s\"}", "POST /emails/{$id}/cancel", "GET /emails/{$id}"], 'canceled'];
        yield 'errors' => ['ErrorCode::VALIDATION_ERROR', ['POST /emails {"from":"hello@acme.com","to":"leo@example.com","subject":"Hi","text":"Hi"}'], "Array\n(\n    [from] => Array\n        (\n            [0] => acme.com is not verified.\n        )\n\n)\n"];
        yield 'a key of your own' => ["    idempotencyKey: 'order-1042-receipt',\n", ['POST /emails {'.$receipt.',"text":"Thanks."}'], '', ['Idempotency-Key' => 'order-1042-receipt']];
        yield 'after an error' => ['$e->idempotencyKey', array_fill(0, 2, 'POST /emails {'.$receipt.',"text":"Thanks."}'), ''];
        yield 'less time' => ['with(timeout: 5, maxRetries: 0)->emails', ['POST /emails '.json_encode(self::EMAIL, JSON_UNESCAPED_SLASHES)], '', ['Idempotency-Key' => 'order-1042-receipt'], 5];
        yield 'lists' => ['suppressions->listAll()', ['GET /suppressions?limit=100&origin=bounce', 'GET /suppressions', 'GET /suppressions?after=two'], "one@example.com bounce\ntwo@example.com manual\nthree@example.com complaint\n"];
        yield 'a domain' => ['domains->create(', ['POST /domains {"name":"acme.com"}', "POST /domains/{$id}/verify"], "TXT sendoink._domainkey.acme.com p=...\n"];
        yield 'options' => ['maxRetries: 5)', ['GET /domains'], '', ['Authorization' => 'Bearer '.self::KEY], 5];
        yield 'tests' => ['implements HttpClient', [], ''];
    }

    /**
     * @param  list<string>  $asked
     * @param  array<string, string>  $headers
     */
    #[DataProvider('examples')]
    public function test_the_example_does_what_it_says(string $text, array $asked, string $printed, array $headers = [], float $timeout = 30): void
    {
        $address = '';
        $http = new FakeHttp(function (Request $request) use (&$address, $text): Response {
            $address = $request->method.' '.substr($request->url, strlen('https://api.sendoink.com'));

            return match ($address) {
                'POST /emails' => match (true) {
                    str_contains($text, 'VALIDATION_ERROR') => FakeHttp::answer(422, ['error' => ['code' => 'validation_error', 'message' => 'The given data was invalid.', 'fields' => ['from' => ['acme.com is not verified.']]]]),
                    default => FakeHttp::answer(200, ['id' => self::ID]),
                },
                'POST /emails/batch' => FakeHttp::answer(200, ['data' => [['id' => self::ID], ['id' => 'another']]]),
                'GET /suppressions' => FakeHttp::answer(200, ['data' => [['id' => 'one', 'email' => 'one@example.com', 'origin' => 'bounce'], ['id' => 'two', 'email' => 'two@example.com', 'origin' => 'manual']], 'has_more' => true]),
                'GET /suppressions?after=two', 'GET /suppressions?limit=100&origin=bounce' => FakeHttp::answer(200, ['data' => [['id' => 'three', 'email' => 'three@example.com', 'origin' => 'complaint']], 'has_more' => false]),
                'GET /domains' => FakeHttp::answer(200, ['data' => []]),
                'POST /domains' => FakeHttp::answer(201, ['id' => self::ID, 'records' => [['type' => 'TXT', 'name' => 'sendoink._domainkey.acme.com', 'value' => 'p=...']]]),
                default => FakeHttp::answer(200, ['id' => self::ID, 'status' => 'canceled']),
            };
        });
        $variables = ['sendoink' => new SendOink(self::KEY, httpClient: $http), 'http' => $http, 'email' => self::EMAIL];

        if (str_contains($text, '$e->idempotencyKey')) {
            $variables['sendoink'] = new SendOink(self::KEY, httpClient: $http = new FakeHttp(FakeHttp::refusal(429, 'daily_quota_exceeded'), FakeHttp::answer(200, ['id' => self::ID])));
        }

        // One that makes its own client is not to go out to the real API.
        $code = (string) preg_replace_callback(
            '/new SendOink\((.*)\)/',
            static fn (array $made): string => str_contains($made[1], 'httpClient:') ? $made[0] : 'new SendOink('.ltrim("{$made[1]}, httpClient: \$http", ', ').')',
            self::example($text),
        );

        // By the name that the page tells people to give it. Whoever runs the tests may have a key of their own there.
        [$name] = self::said('/environment, as `(\w+)`/');
        unset($_ENV[$name], $_SERVER[$name]);
        putenv("{$name}=".self::KEY);

        chdir(self::folderWithAnInvoice());
        ob_start();

        try {
            $this->evaluate($code, $variables);
        } finally {
            $written = str_replace(PHP_EOL, "\n", (string) ob_get_clean());
            chdir(dirname(__DIR__, 2));
            putenv($name);
        }

        self::assertSame($printed, $written);
        self::assertStringMatchesFormat(implode("\n", $asked), implode("\n", array_map(
            static fn (Request $request): string => rtrim($request->method.' '.substr($request->url, strlen('https://api.sendoink.com')).' '.$request->body),
            $http->requests,
        )));

        foreach ($http->requests as $request) {
            self::assertSame($headers, array_intersect_key($request->headers(), $headers));
            self::assertSame($timeout, $request->timeout);
        }

        if (str_contains($text, '$e->idempotencyKey')) {
            self::assertSame($http->requests[0]->headers()['Idempotency-Key'], $http->requests[1]->headers()['Idempotency-Key']);
        }

        if (str_contains($text, 'emails->cancel(')) {
            // Three days from whenever this runs, give or take the hour of a summer time.
            $movedTo = json_decode((string) $http->requests[1]->body, true)['scheduled_at'];
            self::assertEqualsWithDelta(time() + 3 * self::DAY, strtotime($movedTo), 2 * 3600);
        }
    }

    public function test_the_example_that_the_website_shows_does_what_it_says(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID]));
        $code = str_replace('new SendOink()', 'new SendOink(httpClient: $http)', self::WEBSITE, $clients);

        unset($_ENV['SENDOINK_API_KEY'], $_SERVER['SENDOINK_API_KEY']);
        putenv('SENDOINK_API_KEY='.self::KEY);
        ob_start();

        try {
            $this->evaluate($code, ['http' => $http]);
        } finally {
            $printed = ob_get_clean();
            putenv('SENDOINK_API_KEY');
        }

        self::assertSame(1, $clients);
        self::assertSame(self::ID, $printed);
        self::assertCount(1, $http->requests);
        self::assertSame('POST https://api.sendoink.com/emails', $http->requests[0]->method.' '.$http->requests[0]->url);
        self::assertSame('Bearer '.self::KEY, $http->requests[0]->headers()['Authorization']);
        self::assertSame(
            ['from' => 'Acme <hello@acme.com>', 'to' => 'ana@example.com', 'subject' => 'Welcome aboard!', 'html' => '<h1>Hello!</h1>'],
            json_decode((string) $http->requests[0]->body, true),
        );

        $package = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);
        self::assertStringStartsWith("// composer require {$package['name']}\n", self::WEBSITE);
    }

    public function test_an_example_that_catches_an_error_throws_the_ones_it_was_not_written_for(): void
    {
        $client = $this->clientWith(new FakeHttp(FakeHttp::refusal(403, 'sending_paused')));

        self::assertSame('sending_paused', self::thrownBy(fn () => $this->evaluate(self::example('ErrorCode::VALIDATION_ERROR'), ['sendoink' => $client]))->errorCode);

        // Nor does one hide an error that is not the library's: it ends there, whatever was left to do.
        $other = new \LogicException('Not of the library.');
        $mail = [
            FakeHttp::answer(200, ['data' => [['id' => 'one']]]),
            FakeHttp::answer(200, ['data' => [self::newEmail('first'), self::newEmail('second')], 'has_more' => false]),
        ];

        foreach (['ErrorCode::VALIDATION_ERROR' => [], '$e->idempotencyKey' => [], self::INBOXES => $mail] as $text => $before) {
            $http = new FakeHttp(...[...$before, $other]);
            $thrown = null;

            try {
                $this->evaluate(self::example($text), ['sendoink' => $this->clientWith($http)]);
            } catch (\LogicException $thrown) {
            }

            self::assertSame($other, $thrown, $text);
            self::assertCount(count($before) + 1, $http->requests, "{$text}: it went on.");
        }
    }

    public function test_the_inbox_example_gives_a_blocked_message_no_reply_and_a_reply_that_is_refused_stops_no_other(): void
    {
        $blocked = array_map(static fn (string $reason): array => self::newEmail($reason, $reason), ['virus', 'quota_exceeded', 'storage_full', 'inbox_frozen']);
        $accepted = FakeHttp::answer(200, ['id' => 'reply']);
        $http = new FakeHttp(
            FakeHttp::answer(200, ['data' => [['id' => 'one'], ['id' => 'two']]]),
            FakeHttp::answer(200, ['data' => [self::newEmail('refused'), ...$blocked, self::newEmail('next')], 'has_more' => false]),
            FakeHttp::refusal(422, 'validation_error'),
            $accepted,
            FakeHttp::answer(200, ['data' => [self::newEmail('other')], 'has_more' => false]),
            $accepted,
        );
        $log = (string) tempnam(sys_get_temp_dir(), 'sendoink-');
        $before = (string) ini_set('error_log', $log);

        try {
            $this->evaluate(self::example(self::INBOXES), ['sendoink' => $this->clientWith($http)]);
            $logged = (string) preg_replace('/^\[[^\]]*\] /m', '', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', $before);
            unlink($log);
        }

        $reply = '{"text":"We got it, thank you."}';

        self::assertSame([
            'GET /inboxes',
            'GET /inboxes/one/messages',
            "POST /inboxes/one/messages/refused/reply reply-refused {$reply}",
            "POST /inboxes/one/messages/next/reply reply-next {$reply}",
            'GET /inboxes/two/messages',
            "POST /inboxes/two/messages/other/reply reply-other {$reply}",
        ], array_map(static fn (Request $request): string => rtrim(implode(' ', [
            $request->method,
            substr($request->url, strlen('https://api.sendoink.com')),
            $request->headers()['Idempotency-Key'] ?? '',
            $request->body,
        ])), $http->requests));
        self::assertSame('refused: validation_error'.PHP_EOL, $logged);
    }

    public function test_the_inbox_example_run_every_day_answers_each_email_once_and_passes_over_none(): void
    {
        $start = (int) gmmktime(8, 0, 0, 1, 1, 2027);
        $answers = [6 => 'RE: Hello', 7 => null, 8 => 'Automatic reply: Re: Hello'];
        $received = [];

        // Every other day an email comes a minute after the run, the worst moment there is: the next run is a day older. Some
        // come half a minute before an answer, and are not to be passed over with it.
        for ($index = 0; $index < 50; $index++) {
            $received[] = [
                'id' => "message-{$index}",
                'received_at' => gmdate('Y-m-d\TH:i:s\Z', $start + ($index % 10 === 5 ? ($index + 1) * 2 * self::DAY + 30 : $index * 2 * self::DAY + 60)),
                'is_spam' => $index % 10 === 3,
                'is_sender_verified' => $index % 10 !== 4,
                'blocked_reason' => $index % 10 === 2 ? 'quota_exceeded' : null,
                // Two answers to what was answered, one of them a program's; no subject at all; and words that only end like "re:".
                'subject' => array_key_exists($index % 10, $answers) ? $answers[$index % 10] : 'Share: hours of the store: Sunday',
            ];
        }

        // As the API does it: newest first, two a page, and a key forgotten with its email after 30 days.
        $api = new class($received) implements HttpClient
        {
            /** @var list<string> */
            public array $answered = [];

            public int $pages = 0;

            /** @var array<string, int> */
            private array $keys = [];

            /** @param list<array<string, mixed>> $received */
            public function __construct(private readonly array $received) {}

            public function send(Request $request): Response
            {
                $path = (string) parse_url($request->url, PHP_URL_PATH);
                parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

                if ($path === '/inboxes') {
                    return FakeHttp::answer(200, ['data' => [['id' => 'one'], ['id' => 'two']]]);
                }

                if ($request->method === 'POST') {
                    $key = $request->headers()['Idempotency-Key'];

                    if (! isset($this->keys[$key]) || Clock::$time - $this->keys[$key] >= 30 * 86_400) {
                        $this->keys[$key] = (int) Clock::$time;
                        $this->answered[] = $path;
                    }

                    return FakeHttp::answer(200, ['id' => 'reply']);
                }

                $this->pages++;
                // The second inbox gets one email, by when the first has many that are old.
                $inbox = str_starts_with($path, '/inboxes/one/') ? $this->received : [['id' => 'other'] + $this->received[25]];
                $here = array_reverse(array_values(array_filter($inbox, static fn (array $message): bool => strtotime($message['received_at']) <= Clock::$time)));
                $from = isset($query['after']) ? (int) array_search($query['after'], array_column($here, 'id'), true) + 1 : 0;

                return FakeHttp::answer(200, ['data' => array_slice($here, $from, 2), 'has_more' => $from + 2 < count($here)]);
            }
        };
        $client = $this->clientWith($api);
        $code = self::example(self::INBOXES);

        for ($day = 0; $day < 110; $day++) {
            // Never at the same minute: each run is up to nine minutes further from the last than a day.
            Clock::$time = $start + $day * self::DAY + $day * 7 % 10 * 60;
            $api->pages = 0;
            $this->evaluate($code, ['sendoink' => $client]);
            self::assertLessThanOrEqual(4, $api->pages, "Day {$day}: it goes on past what is old.");
        }

        $expected = array_filter($received, static fn (array $message): bool => ! $message['is_spam'] && $message['is_sender_verified'] && $message['blocked_reason'] === null && ! in_array($message['subject'], ['RE: Hello', 'Automatic reply: Re: Hello'], true));

        self::assertSame(
            array_map(static fn (array $message): string => "/inboxes/one/messages/{$message['id']}/reply", array_values($expected)),
            array_values(array_filter($api->answered, static fn (string $path): bool => str_starts_with($path, '/inboxes/one/'))),
        );
        // What is old in one inbox does not end the others.
        self::assertSame(['/inboxes/two/messages/other/reply'], array_values(array_filter($api->answered, static fn (string $path): bool => str_starts_with($path, '/inboxes/two/'))));
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([10])]
    public function test_the_sandbox_example_asks_again_until_the_email_is_there(int $seconds): void
    {
        $nothing = FakeHttp::answer(200, ['data' => [], 'has_more' => false]);
        $http = new FakeHttp(...[...array_fill(0, $seconds, $nothing), ...self::sandboxWith('Welcome to Acme.')]);
        $app = self::app();
        $this->evaluate(self::example(self::SANDBOX), ['sendoink' => $this->clientWith($http), 'app' => $app]);

        $list = 'https://api.sendoink.com/sandbox/emails';
        self::assertSame(
            [...array_fill(0, $seconds + 1, "{$list}?to=".rawurlencode($app->signedUp[0])), "{$list}/".self::ID],
            array_column($http->requests, 'url'),
        );
        self::assertSame((float) $seconds, Clock::$slept);
    }

    /**
     * With no email, or with another, the test that somebody copies from here has to fail, and to say why.
     */
    public function test_the_sandbox_example_gives_up_after_ten_seconds(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['data' => [], 'has_more' => false]));
        $failure = null;

        try {
            $this->evaluate(self::example(self::SANDBOX), ['sendoink' => $this->clientWith($http), 'app' => self::app()]);
        } catch (ExpectationFailedException $failure) {
        }

        self::assertStringStartsWith("No email came in ten seconds.\n", (string) $failure?->getMessage());
        self::assertCount(11, $http->requests);
        self::assertSame(10.0, Clock::$slept);
    }

    #[TestWith(['Your receipt.'])]
    #[TestWith([''])]
    #[TestWith([null])]
    public function test_the_sandbox_example_fails_when_the_email_says_something_else(?string $text): void
    {
        $code = self::example(self::SANDBOX);
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage(' contains "Welcome"');

        $this->evaluate($code, ['sendoink' => $this->clientWith(new FakeHttp(...self::sandboxWith($text))), 'app' => self::app()]);
    }

    public function test_the_sandbox_example_has_a_new_address_each_time(): void
    {
        $app = self::app();

        for ($run = 0; $run < 3; $run++) {
            $this->evaluate(self::example(self::SANDBOX), ['sendoink' => $this->clientWith(new FakeHttp(...self::sandboxWith('Welcome'))), 'app' => $app]);
        }

        self::assertCount(3, array_unique($app->signedUp));
        self::assertSame($app->signedUp, array_filter($app->signedUp, static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false));
    }

    public function test_the_webhook_example_tells_a_forgery_from_a_mistake_of_its_own_server(): void
    {
        $key = str_repeat("\x07", 32);
        $secret = 'whsec_'.base64_encode($key);
        $body = '{"type":"email.bounced","created_at":"x","data":{"recipients":["leo@example.com"],"bounce":{"message":"No such user"}}}';
        $received = '{"type":"email.received","created_at":"x","data":{"email_id":"one","inbox_id":"two"}}';
        $folder = sys_get_temp_dir().'/sendoink-'.bin2hex(random_bytes(6));
        mkdir($folder);

        // The page as it is, after a line that takes the secret from the request, so that one server is enough.
        file_put_contents("{$folder}/index.php", implode("\n", [
            '<?php',
            'require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';',
            "if (isset(\$_SERVER['HTTP_X_SECRET'])) putenv('SENDOINK_WEBHOOK_SECRET='.\$_SERVER['HTTP_X_SECRET']);",
            "else putenv('SENDOINK_WEBHOOK_SECRET');",
            self::example(self::WEBHOOK),
        ]));

        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($free);
        $address = (string) stream_socket_get_name($free, false);
        fclose($free);

        // As PHP comes: errors in the page, and then a 200 for whatever was thrown and not caught.
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', "error_log={$folder}/errors", '-S', $address, '-t', $folder],
            [1 => ['file', "{$folder}/out", 'w'], 2 => ['file', "{$folder}/out", 'w']],
            $pipes,
        );
        self::assertIsResource($server);

        $answer = static function (?string $secret, string $signed, string $sent) use ($address, $key, $folder): array {
            $at = (string) time();
            $signature = base64_encode(hash_hmac('sha256', "msg_1.{$at}.{$signed}", $key, true));
            @unlink("{$folder}/errors");
            $curl = curl_init("http://{$address}/");
            self::assertNotFalse($curl);
            curl_setopt_array($curl, [
                CURLOPT_POSTFIELDS => $sent,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'webhook-id: msg_1', "webhook-timestamp: {$at}", "webhook-signature: v1,{$signature}", ...($secret === null ? [] : ["X-Secret: {$secret}"])],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_PROXY => '',
                CURLOPT_TIMEOUT => 10,
            ]);
            $page = curl_exec($curl);

            return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $page, (string) preg_replace('/^\[[^\]]*\] /m', '', (string) @file_get_contents("{$folder}/errors"))];
        };

        try {
            for ($tries = 0; $tries < 100 && ! @stream_socket_client("tcp://{$address}"); $tries++) {
                usleep(50_000);
            }

            self::assertSame([204, '', 'Bounced: leo@example.com'.PHP_EOL], $answer($secret, $body, $body));
            self::assertSame([204, '', 'Email one in inbox two'.PHP_EOL], $answer($secret, $received, $received));

            foreach ([[401, $secret, "None of the webhook's signatures matches."], [500, null, 'This is not a signing secret.'], [500, 'not a secret', 'This is not a signing secret.']] as [$status, $given, $why]) {
                [$got, $page, $logged] = $answer($given, $body, $status === 401 ? "{$body} " : $body);

                self::assertSame([$status, ''], [$got, $page]);
                self::assertStringStartsWith($why, $logged);
                self::assertSame(1, substr_count($logged, "\n"));
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            array_map(unlink(...), (array) glob("{$folder}/*"));
            rmdir($folder);
        }
    }

    public function test_no_example_ends_in_an_assert_that_php_passes_over(): void
    {
        // Where php.ini says so, as the one for production does: a test copied from here would pass whatever was sent.
        foreach (self::all() as $code) {
            self::assertDoesNotMatchRegularExpression('/^\s*assert\(/m', $code);
        }
    }

    public function test_phpstan_finds_nothing_wrong_in_the_examples(): void
    {
        $root = dirname(__DIR__, 2);
        $folder = sys_get_temp_dir().'/sendoink-'.bin2hex(random_bytes(6));
        mkdir($folder);

        try {
            foreach (self::all() as $index => $code) {
                if (! self::isNotRun($code)) {
                    // What an example has from the one before it.
                    $before = str_contains($code, '$sendoink = ') ? '' : '$sendoink = new \SendOink\SendOink;';
                    $before .= str_contains($code, '->send($email') && ! str_contains($code, '$email = ') ? "\$email = ['to' => 'leo@example.com'];" : '';
                    $before .= str_contains($code, '$app->') ? '$app = new class { public function signUp(string $address): void {} };' : '';
                    // One with PHPUnit's assertions is a piece of a test, and is read inside one, under what it says that it uses.
                    [$start, $end, $uses] = str_contains($code, '$this->assert') ? ['final class SignUpTest extends \PHPUnit\Framework\TestCase { public function test_it(): void {', '} }', '/^(?:use [^;]+;\s+)*/'] : ['', '', '/^/'];
                    $code = (string) preg_replace($uses, "\$0{$start}{$before}\n", $code, 1);
                    file_put_contents("{$folder}/{$index}.php", "<?php\n{$code}{$end}");
                }
            }

            // One that is wrong, to know that it looks.
            file_put_contents("{$folder}/wrong.php", '<?php (new \SendOink\SendOink)->emails->send(["subject" => "To nobody"]);');

            $process = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=1G', "{$root}/vendor/phpstan/phpstan/phpstan", 'analyse', '--level=max', '--autoload-file', "{$root}/vendor/autoload.php", '--error-format=json', '--no-progress', $folder],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $folder,
            );
            self::assertIsResource($process);
            $written = (string) stream_get_contents($pipes[1]);
            proc_close($process);

            $found = json_decode($written, true);
            self::assertIsArray($found, $written);
            self::assertSame([], $found['errors']);
            self::assertSame(['wrong.php'], array_map(static fn (string $file): string => basename($file), array_keys($found['files'])), $written);
        } finally {
            array_map(unlink(...), (array) glob("{$folder}/*"));
            rmdir($folder);
        }
    }

    /**
     * An example nobody runs is one that may be wrong.
     */
    public function test_every_example_is_run_or_is_known_not_to_be(): void
    {
        $texts = [...array_column(iterator_to_array(self::examples()), 0), self::WEBHOOK, self::INBOXES, self::SANDBOX, ...self::NOT_RUN];

        self::assertCount(count(self::all()), $texts);

        foreach ($texts as $text) {
            $code = self::example($text);
            // The settings of Laravel are a piece of an array.
            $code = str_starts_with($code, "'") ? "return [{$code}];" : $code;

            self::assertNotEmpty(token_get_all("<?php\n{$code}", TOKEN_PARSE));
        }

        // Besides them there is the command that installs it. None hides in a block that is not looked for: in another
        // language, with other signs or further from the margin.
        self::assertSame(2 * count($texts) + 2, preg_match_all('/^\s*(?:`{3,}|~{3,})/m', self::readme()));
    }

    /**
     * What a page shows is what people copy, and a key in the code ends in a repository.
     */
    public function test_no_key_is_shown_in_the_code_but_the_made_up_one_of_a_client_that_sends_nothing(): void
    {
        preg_match_all('/\boink_\w*/', self::readme(), $keys);

        self::assertSame(['oink_test_key'], $keys[0]);
        self::assertStringContainsString("new SendOink('oink_test_key', httpClient: \$http)", self::example('implements HttpClient'));
    }

    /**
     * A test key goes where every other does: in a variable of its own, no client would ever find it.
     */
    public function test_the_environment_has_the_same_names_all_over_the_page(): void
    {
        preg_match_all('/\bSENDOINK_\w+/', self::readme(), $names);

        self::assertEqualsCanonicalizing(['SENDOINK_API_KEY', 'SENDOINK_WEBHOOK_SECRET'], array_values(array_unique($names[0])));
    }

    /**
     * Nobody runs the examples of Laravel. One without its imports binds a class that is not there, and no error says so.
     */
    public function test_the_examples_of_laravel_import_every_class_they_name_and_give_the_route_the_address_the_page_says(): void
    {
        foreach (self::NOT_RUN as $text) {
            $code = self::example($text);
            preg_match_all('/^use ([\w\\\\]+);$/m', $code, $imports);
            $named = array_filter(
                \PhpToken::tokenize("<?php\n".preg_replace('/^use .+;$/m', '', $code)),
                static fn (\PhpToken $token): bool => $token->is(T_STRING) && ctype_upper($token->text[0]),
            );

            self::assertEqualsCanonicalizing(
                array_unique(array_map(static fn (\PhpToken $token): string => $token->text, $named)),
                array_map(static fn (string $class): string => substr((string) strrchr($class, '\\'), 1), $imports[1]),
                $text,
            );
            self::assertSame([], array_filter($imports[1], static fn (string $class): bool => str_starts_with($class, 'SendOink\\') && ! class_exists($class)));
        }

        // Laravel puts "api" before the path of each route of that file.
        [$address] = self::said('~ put its route in `routes/api\.php`, where it answers at `/api([^`]+)`, ~');
        self::assertStringContainsString("Route::post('{$address}', ", self::example('Illuminate\Http\Request'));
    }

    public function test_the_table_has_every_method(): void
    {
        $methods = [];

        foreach ((new \ReflectionClass(SendOink::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $methods += self::methodsOf($property->getName(), (string) $property->getType());
        }

        // What only holds others, as `sandbox` does, has no row.
        $methods = array_filter($methods);

        preg_match_all('/^\| `([\w>-]+)` \| ((?:`\w+` ?)+)\|$/m', self::readme(), $rows, PREG_SET_ORDER);
        $table = [];

        foreach ($rows as [, $name, $cells]) {
            $table[$name] = explode(' ', trim(str_replace('`', '', $cells)));
        }

        self::assertCount(9, $table);
        self::assertEquals($methods, $table);

        // And what the page says of the two ways to list.
        $having = static fn (string $method): array => array_keys(array_filter($methods, static fn (array $of): bool => in_array($method, $of, true)));
        $names = '((?:`[\w>-]+`(?:, | and )?)+)';
        [$both, $atOnce] = self::said("/{$names} have both\. {$names} come all at once/");
        self::assertEqualsCanonicalizing($having('listAll'), self::inCode($both));
        self::assertEqualsCanonicalizing(array_diff($having('list'), $having('listAll')), self::inCode($atOnce));

        // And of a key without full access: each method that it names is there, in one resource alone.
        [$allowed] = self::said('/ a key can use only (.*?)\. /');
        self::assertSame([], array_values(array_filter(self::inCode($allowed), static fn (string $method): bool => count($having($method)) !== 1)));

        // And of a test key. The live tests ask the API for all the rest, and are refused.
        [$allowed, $of, $whole] = self::said('/ A test key can use only (.*?) of `(\w+)`, and `([\w>-]+)`\. /');
        self::assertSame([['send', 'batch', 'get'], 'emails', 'sandbox->emails'], [self::inCode($allowed), $of, $whole]);
        // Which the page says too where get() comes first.
        self::said('/ `get\(\)` tells you where the email stands, and needs a key with full access, or a test key for a test email\. /');
    }

    public function test_the_table_of_options_has_every_one_there_is_and_the_default_it_has(): void
    {
        $options = [];

        foreach ((new \ReflectionMethod(SendOink::class, '__construct'))->getParameters() as $parameter) {
            $default = $parameter->getDefaultValue();
            $options[$parameter->getName()] = match (true) {
                $default === null => 'cURL',
                is_string($default) => "`'{$default}'`",
                default => "`{$default}`",
            };
        }

        // The key is no option: it comes first, as the page says.
        self::assertSame('apiKey', array_key_first($options));
        unset($options['apiKey']);

        self::assertEquals($options, array_map(static fn (array $cells): string => $cells[0], self::table('| Option | Default | What it does |')));

        // And what the page says of two of them in words: three tries of 30 seconds are a minute and a half.
        self::said('/ the library tries again, up to twice\. /');
        self::said('/ Each try may take 30 seconds, so a call that is tried again may take a minute and a half, /');
        self::assertSame(['`2`', '`30`'], [$options['maxRetries'], $options['timeout']]);

        // With no client given, it is the one of cURL.
        self::assertInstanceOf(CurlClient::class, (fn (): HttpClient => $this->transport->http)->call(new SendOink(self::KEY)));

        // The two numbers are taken, or this throws. What is past them is refused.
        [$least, $most] = array_map(intval(...), self::said('/How many times to try again, from (\d+) to (\d+)\./'));
        new SendOink(self::KEY, maxRetries: $least);
        new SendOink(self::KEY, maxRetries: $most);
        self::thrownBy(fn () => new SendOink(self::KEY, maxRetries: $least - 1));
        self::thrownBy(fn () => new SendOink(self::KEY, maxRetries: $most + 1));
    }

    public function test_the_tables_of_errors_have_every_property_every_class_and_every_code_of_its_own(): void
    {
        $root = dirname(__DIR__, 2);

        $properties = array_map(static fn (\ReflectionProperty $property): string => $property->getName(), (new \ReflectionClass(SendOinkException::class))->getProperties(\ReflectionProperty::IS_PUBLIC));
        self::assertEqualsCanonicalizing(['getMessage()', ...$properties], array_keys(self::table('| Property | What it tells you |')));

        $classes = array_map(static fn (string $file): string => basename($file, '.php'), (array) glob("{$root}/src/Exceptions/*.php"));
        self::assertEqualsCanonicalizing($classes, ['SendOinkException', ...array_keys(self::table('| Class | When |'))]);

        // Those of the API come first in that file, and are in its docs.
        $parts = explode("// The library's own codes.", (string) file_get_contents("{$root}/src/ErrorCode.php"));
        self::assertCount(2, $parts);
        preg_match_all("/ = '(\w+)';/", $parts[1], $codes);
        [$own] = self::said('/The library\'s own codes are (.*?), and those of `Webhook::verify\(\)`, which start with `webhook_`\./');
        self::assertEqualsCanonicalizing(array_filter($codes[1], static fn (string $code): bool => ! str_starts_with($code, 'webhook_')), self::inCode($own));
    }

    /**
     * The list is closed: a link that is not in it was written wrong, or is one to open before it is added.
     */
    public function test_every_link_leads_to_a_place_that_is_known_to_be_there(): void
    {
        preg_match_all('/^#+ (.+)$/m', self::page(), $titles);
        $known = [
            ...self::ADDRESSES,
            ...array_map(static fn (string $name): string => "https://sendoink.com/docs/{$name}", self::DOCS),
            // The headings of the page, by the names that GitHub gives them.
            ...array_map(static fn (string $title): string => '#'.str_replace(' ', '-', (string) preg_replace('/[^\w -]/', '', strtolower($title))), $titles[1]),
        ];
        $files = self::REPOSITORY.'/blob/main/';

        // An address in code is no link.
        $text = (string) preg_replace('/`[^`\n]*`/', '', self::page());
        $written = '/(?|\]\(([^)]*)\)|\b(?:href|src|srcset)="([^"]*)")/';
        preg_match_all($written, $text, $links);
        self::assertGreaterThan(25, count($links[1]));

        self::assertSame([], array_values(array_filter($links[1], static fn (string $link): bool => match (true) {
            str_starts_with($link, $files) => ! self::isFile(substr($link, strlen($files))),
            default => ! in_array($link, $known, true),
        })));

        // GitHub makes a link of what is written in other ways too, and nothing above looked at those: there are none.
        $left = (string) preg_replace($written, '', $text);
        self::assertDoesNotMatchRegularExpression('~://|www\.|\b(?:href|src|srcset)\s*=|^ *\[[^\]]+\]:~im', $left);
        preg_match_all('/[\w.+-]+@[\w.-]*\w/', $left, $mailboxes);
        self::assertSame([], array_values(array_diff($mailboxes[0], self::MAILBOXES)));
    }

    /**
     * @param  class-string  $class
     * @return array<string, list<string>>
     */
    private static function methodsOf(string $name, string $class): array
    {
        $class = new \ReflectionClass($class);
        $methods = [$name => []];

        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor()) {
                $methods[$name][] = $method->getName();
            }
        }

        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $methods += self::methodsOf("{$name}->{$property->getName()}", (string) $property->getType());
        }

        return $methods;
    }

    /**
     * Whether the folder has a file by this exact name, which Windows and macOS do not ask for.
     */
    private static function isFile(string $path): bool
    {
        $path = dirname(__DIR__, 2)."/{$path}";

        return is_file($path) && in_array(basename($path), (array) scandir(dirname($path)), true);
    }

    private static function readme(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/README.md');
    }

    /**
     * The README without its blocks of code.
     */
    private static function page(): string
    {
        return (string) preg_replace('/^```.*?^```$/ms', '', self::readme());
    }

    /**
     * What the one sentence like this one says, whatever line it breaks in.
     *
     * @return list<string>
     */
    private static function said(string $pattern): array
    {
        self::assertSame(1, preg_match_all($pattern, (string) preg_replace('/\s+/', ' ', self::page()), $found, PREG_SET_ORDER), $pattern);

        return array_slice($found[0], 1);
    }

    /**
     * @return list<string> What a text has between backticks.
     */
    private static function inCode(string $text): array
    {
        preg_match_all('/`([^`]+)`/', $text, $found);

        return $found[1];
    }

    /**
     * The one table with this heading: the cells of each row, by the code that its first one has.
     *
     * @return array<string, list<string>>
     */
    private static function table(string $heading): array
    {
        $parts = explode("\n{$heading}\n", self::page());
        self::assertCount(2, $parts, $heading);
        $rows = [];

        foreach (array_slice(explode("\n", strstr($parts[1], "\n\n", true) ?: $parts[1]), 1) as $row) {
            $cells = array_map(trim(...), explode('|', trim($row, '|')));
            $rows[trim((string) array_shift($cells), '`')] = $cells;
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function all(): array
    {
        preg_match_all('/^```php\n(.*?)^```$/ms', self::readme(), $found);

        return $found[1];
    }

    /**
     * The one example that has a text in it.
     */
    private static function example(string $text): string
    {
        $found = array_values(array_filter(self::all(), static fn (string $code): bool => str_contains($code, $text)));
        self::assertCount(1, $found, $text);

        return $found[0];
    }

    /**
     * An email that an inbox just received. With a reason, its content was not kept, and SendOink refuses a reply to it.
     *
     * @return array<string, mixed>
     */
    private static function newEmail(string $id, ?string $blockedReason = null): array
    {
        return ['id' => $id, 'received_at' => gmdate('Y-m-d\TH:i:s\Z'), 'subject' => 'Hello', 'is_spam' => false, 'is_sender_verified' => true, 'blocked_reason' => $blockedReason];
    }

    /**
     * What the API answers when the email is in the sandbox: the list that has it, and then the email.
     *
     * @return list<Response>
     */
    private static function sandboxWith(?string $text): array
    {
        return [FakeHttp::answer(200, ['data' => [['id' => self::ID]], 'has_more' => false]), FakeHttp::answer(200, ['id' => self::ID, 'text' => $text])];
    }

    /**
     * The app that the example of the sandbox tests: it only writes down who signed up.
     */
    private static function app(): object
    {
        return new class
        {
            /** @var list<string> */
            public array $signedUp = [];

            public function signUp(string $address): void
            {
                $this->signedUp[] = $address;
            }
        };
    }

    private static function isNotRun(string $code): bool
    {
        return array_filter(self::NOT_RUN, static fn (string $text): bool => str_contains($code, $text)) !== [];
    }

    /**
     * Runs an example in a namespace whose time() is the tests' clock, as a part of this test.
     *
     * @param  array<string, mixed>  $variables
     */
    private function evaluate(string $code, array $variables): void
    {
        (function () use ($code, $variables): void {
            extract($variables);
            eval("namespace SendOink\\Tests\\Example;\n".str_replace(
                ['new DateTimeImmutable', ' PHP_EOL'],
                ['new \DateTimeImmutable', ' \PHP_EOL'],
                $code,
            ));
        })();
    }

    private static function folderWithAnInvoice(): string
    {
        static $folder = null;

        if ($folder === null) {
            $folder = sys_get_temp_dir().'/sendoink-'.bin2hex(random_bytes(6));
            mkdir($folder);
            file_put_contents("{$folder}/invoice.pdf", '%PDF');
            register_shutdown_function(static function () use ($folder): void {
                unlink("{$folder}/invoice.pdf");
                rmdir($folder);
            });
        }

        return $folder;
    }
}
