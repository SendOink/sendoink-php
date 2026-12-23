<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\Http\HttpClient;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

/**
 * The examples of the README, run as they are written.
 */
final class ReadmeTest extends TestCase
{
    private const DAY = 86_400;

    /** The examples that are of a framework, or of a web server: a word of each. */
    private const NOT_RUN = ["env('SENDOINK_API_KEY')", '$this->app->singleton(', 'Illuminate\Http\Request'];

    private const WEBHOOK = "file_get_contents('php://input')";

    private const INBOXES = 'inboxes->messages->reply(';

    /**
     * What each example asks of the API, and what it prints.
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function examples(): iterable
    {
        $id = self::ID;

        yield 'send' => ["new SendOink('oink_live_...');", ['POST /emails'], $id];
        yield 'attachments' => ['Attachment::fromFile(', ['POST /emails'], ''];
        yield 'a batch' => ['emails->batch(', ['POST /emails/batch'], "{$id}\nanother\n"];
        yield 'follow, move, cancel' => ['emails->cancel(', ['POST /emails', "PATCH /emails/{$id}", "POST /emails/{$id}/cancel", "GET /emails/{$id}"], 'canceled'];
        yield 'errors' => ['ErrorCode::VALIDATION_ERROR', ['POST /emails'], "Array\n(\n    [from] => Array\n        (\n            [0] => acme.com is not verified.\n        )\n\n)\n"];
        yield 'a key of your own' => ["    idempotencyKey: 'order-1042-receipt',\n", ['POST /emails'], ''];
        yield 'after an error' => ['$e->idempotencyKey', ['POST /emails', 'POST /emails'], ''];
        yield 'less time' => ['with(timeout: 5, maxRetries: 0)', ['POST /emails'], ''];
        yield 'lists' => ['suppressions->listAll()', ['GET /suppressions?limit=100&origin=bounce', 'GET /suppressions', 'GET /suppressions?after=two'], "one@example.com bounce\ntwo@example.com manual\nthree@example.com complaint\n"];
        yield 'a domain' => ['domains->create(', ['POST /domains', "POST /domains/{$id}/verify"], "TXT sendoink._domainkey.acme.com p=...\n"];
        yield 'options' => ['maxRetries: 5', [], ''];
        yield 'tests' => ['implements HttpClient', [], ''];
    }

    /**
     * @param  list<string>  $asked
     */
    #[DataProvider('examples')]
    public function test_the_example_does_what_it_says(string $text, array $asked, string $printed): void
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
                'POST /domains' => FakeHttp::answer(201, ['id' => self::ID, 'records' => [['type' => 'TXT', 'name' => 'sendoink._domainkey.acme.com', 'value' => 'p=...']]]),
                default => FakeHttp::answer(200, ['id' => self::ID, 'status' => 'canceled']),
            };
        });
        $variables = ['sendoink' => new SendOink(self::KEY, httpClient: $http), 'http' => $http, 'email' => self::EMAIL];

        if (str_contains($text, '$e->idempotencyKey')) {
            $variables['sendoink'] = new SendOink(self::KEY, httpClient: $http = new FakeHttp(FakeHttp::refusal(429, 'daily_quota_exceeded'), FakeHttp::answer(200, ['id' => self::ID])));
        }

        // The one that makes its own client is not to go out to the real API.
        $code = str_replace("new SendOink('oink_live_...');", "new SendOink('oink_live_...', httpClient: \$http);", self::example($text));

        chdir(self::folderWithAnInvoice());
        ob_start();

        try {
            self::evaluate($code, $variables);
        } finally {
            $written = str_replace(PHP_EOL, "\n", (string) ob_get_clean());
            chdir(dirname(__DIR__, 2));
        }

        self::assertSame($printed, $written);
        self::assertSame($asked, array_map(static fn (Request $request): string => $request->method.' '.substr($request->url, strlen('https://api.sendoink.com')), $http->requests));

        if (str_contains($text, '$e->idempotencyKey')) {
            self::assertSame($http->requests[0]->headers()['Idempotency-Key'], $http->requests[1]->headers()['Idempotency-Key']);
            self::assertSame($http->requests[0]->body, $http->requests[1]->body);
        }

        if (str_contains($text, 'Attachment::fromFile(')) {
            $sent = json_decode((string) $http->requests[0]->body, true);
            self::assertSame(['invoice.pdf', 'orders.csv', 'terms.pdf'], array_column($sent['attachments'], 'filename'));
            self::assertSame(['%PDF', "day,orders\n1,42\n"], array_map(base64_decode(...), array_column($sent['attachments'], 'content')));
        }
    }

    public function test_the_inbox_example_run_every_day_answers_each_email_once_and_passes_over_none(): void
    {
        $start = (int) gmmktime(8, 0, 0, 1, 1, 2027);
        $answers = [6 => 'RE: Hello', 7 => null, 8 => 'Automatic reply: Re: Hello'];
        $received = [];

        // Every other day an email comes a minute after the run, the worst moment there is: the next run is a day older.
        for ($index = 0; $index < 50; $index++) {
            $received[] = [
                'id' => "message-{$index}",
                'received_at' => gmdate('Y-m-d\TH:i:s\Z', $start + $index * 2 * self::DAY + 60),
                'is_spam' => $index % 10 === 3,
                'is_sender_verified' => $index % 10 !== 4,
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
            self::evaluate($code, ['sendoink' => $client]);
            self::assertLessThanOrEqual(4, $api->pages, "Day {$day}: it goes on past what is old.");
        }

        $expected = array_filter($received, static fn (array $message): bool => ! $message['is_spam'] && $message['is_sender_verified'] && ! in_array($message['subject'], ['RE: Hello', 'Automatic reply: Re: Hello'], true));

        self::assertSame(
            array_map(static fn (array $message): string => "/inboxes/one/messages/{$message['id']}/reply", array_values($expected)),
            array_values(array_filter($api->answered, static fn (string $path): bool => str_starts_with($path, '/inboxes/one/'))),
        );
        // What is old in one inbox does not end the others.
        self::assertSame(['/inboxes/two/messages/other/reply'], array_values(array_filter($api->answered, static fn (string $path): bool => str_starts_with($path, '/inboxes/two/'))));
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

            foreach ([[401, $secret, 'No signature of the webhook matches.'], [500, null, 'The signing secret is not one'], [500, 'not a secret', 'The signing secret is not one']] as [$status, $given, $why]) {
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
                    file_put_contents("{$folder}/{$index}.php", "<?php\n{$before}\n{$code}");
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
        $texts = [...array_column(iterator_to_array(self::examples()), 0), self::WEBHOOK, self::INBOXES, ...self::NOT_RUN];

        self::assertCount(count(self::all()), $texts);

        foreach ($texts as $text) {
            $code = self::example($text);
            // The settings of Laravel are a piece of an array.
            $code = str_starts_with($code, "'") ? "return [{$code}];" : $code;

            self::assertNotEmpty(token_get_all("<?php\n{$code}", TOKEN_PARSE));
        }
    }

    public function test_the_table_has_every_method(): void
    {
        $methods = [];

        foreach ((new \ReflectionClass(SendOink::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $methods += self::methodsOf($property->getName(), (string) $property->getType());
        }

        preg_match_all('/^\| `([\w>-]+)` \| ((?:`\w+` ?)+)\|$/m', self::readme(), $rows, PREG_SET_ORDER);
        $table = [];

        foreach ($rows as [, $name, $cells]) {
            $table[$name] = explode(' ', trim(str_replace('`', '', $cells)));
        }

        self::assertCount(8, $table);
        self::assertEquals($methods, $table);
    }

    public function test_every_link_is_written_well(): void
    {
        preg_match_all('/\]\(([^)]+)\)/', self::readme(), $links);
        self::assertGreaterThan(8, count($links[1]));

        foreach ($links[1] as $link) {
            match (true) {
                str_starts_with($link, '#') => self::assertStringContainsString("\n## ".ucfirst(substr($link, 1))."\n", self::readme()),
                str_contains($link, '://') => self::assertMatchesRegularExpression('~\Ahttps://sendoink\.com(/docs/[a-z-]+)?\z~', $link),
                default => self::assertFileExists(dirname(__DIR__, 2)."/{$link}"),
            };
        }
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

    private static function readme(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/README.md');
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

    private static function isNotRun(string $code): bool
    {
        return array_filter(self::NOT_RUN, static fn (string $text): bool => str_contains($code, $text)) !== [];
    }

    /**
     * Runs an example in a namespace whose time() is the tests' clock.
     *
     * @param  array<string, mixed>  $variables
     */
    private static function evaluate(string $code, array $variables): void
    {
        (static function () use ($code, $variables): void {
            extract($variables);
            eval("namespace SendOink\\Tests\\Example;\n".str_replace(['new DateTimeImmutable', ' PHP_EOL'], ['new \DateTimeImmutable', ' \PHP_EOL'], $code));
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
