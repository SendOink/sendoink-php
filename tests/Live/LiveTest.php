<?php

declare(strict_types=1);

namespace SendOink\Tests\Live;

use SendOink\Attachment;
use SendOink\ErrorCode;
use SendOink\Exceptions\ApiException;
use SendOink\Http\CurlClient;
use SendOink\Http\HttpClient;
use SendOink\Http\NoAnswer;
use SendOink\Http\Request;
use SendOink\Http\Response;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\Typed;
use SendOink\Tests\TestCase;
use SendOink\Tests\Unit\RequestsTest;

/**
 * The library against a real API. It sends emails to @example.com, and makes and deletes things, so it runs only where it is
 * told of one:
 *
 *     SENDOINK_LIVE_URL           where the API is
 *     SENDOINK_LIVE_KEY           a key with full access
 *     SENDOINK_LIVE_SENDING_KEY   a key with sending access
 *     SENDOINK_LIVE_TEST_KEY      a test key: the emails in the sandbox of its team are deleted, all of them
 *     SENDOINK_LIVE_FROM          a sender on a verified domain
 *     SENDOINK_LIVE_INBOX         an inbox with two emails or more, from a verified sender, the newest with an attachment
 */
final class LiveTest extends TestCase
{
    /** A computer at work takes its time, and a try that ran out would count as one of the answers lost below. */
    private const TIMEOUT = 120;

    private const NAMES = ['SENDOINK_LIVE_URL', 'SENDOINK_LIVE_KEY', 'SENDOINK_LIVE_SENDING_KEY', 'SENDOINK_LIVE_TEST_KEY', 'SENDOINK_LIVE_FROM', 'SENDOINK_LIVE_INBOX'];

    private string $url;

    private string $key;

    private string $sendingKey;

    private string $testKey;

    private string $inbox;

    private string $unique;

    private Typed $sendoink;

    private Typed $sender;

    private Typed $tester;

    /** @var array{from: string, to: string, subject: string, html: string} */
    private array $email;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = array_map(static fn (string $name): string => (string) getenv($name), self::NAMES);

        if (in_array('', $settings, true)) {
            self::markTestSkipped('No API is in the environment.');
        }

        [$this->url, $this->key, $this->sendingKey, $this->testKey, $from, $this->inbox] = $settings;
        Clock::$isReal = true;
        $this->unique = bin2hex(random_bytes(4));
        $this->sendoink = new Typed(new SendOink($this->key, $this->url, self::TIMEOUT));
        $this->sender = new Typed(new SendOink($this->sendingKey, $this->url, self::TIMEOUT));
        $this->tester = new Typed(new SendOink($this->testKey, $this->url, self::TIMEOUT));
        $this->email = ['from' => $from, 'to' => 'leo@example.com', 'subject' => 'Olá, Leo 🐷', 'html' => '<p>Hello, <b>Leo</b>.</p>'];
    }

    public function test_an_email_whose_answer_was_lost_is_sent_once(): void
    {
        [$client, $lost] = $this->deaf($this->sendingKey, 2);
        $accepted = $client->emails->send($this->email);

        self::assertSame([$accepted, $accepted], $lost->answers);

        $sent = $this->sendoink->emails->get($accepted['id']);
        self::assertSame([$this->email['from'], ['leo@example.com'], $this->email['subject'], null], [$sent['from'], $sent['to'], $sent['subject'], $sent['scheduled_at']]);
    }

    public function test_so_are_a_batch_a_scheduled_email_and_a_reply(): void
    {
        [$client, $lost] = $this->deaf($this->sendingKey);
        $batch = $client->emails->batch([$this->email, ['scheduled_at' => 'in 3 hours'] + $this->email]);
        self::assertSame([$batch], $lost->answers);
        self::assertCount(2, $batch['data']);
        self::assertMatchesRegularExpression('/\A\d{4}-.*Z\z/', $batch['data'][1]['scheduled_at'] ?? '');

        [$client, $lost] = $this->deaf($this->sendingKey);
        $later = $client->emails->send(['scheduled_at' => 'in 2 hours'] + $this->email);
        self::assertSame([$later], $lost->answers);

        [$client, $lost] = $this->deaf($this->key);
        $newest = $this->sendoink->inboxes->messages->list($this->inbox, limit: 1)['data'][0];
        self::assertSame([$client->inboxes->messages->reply($this->inbox, $newest['id'], ['text' => 'We are on it.'])], $lost->answers);

        $this->sender->emails->cancel($batch['data'][1]['id']);
        $this->sender->emails->cancel($later['id']);
    }

    public function test_the_key_of_an_exception_finds_the_email_that_left_before_it(): void
    {
        $unlucky = new class(new CurlClient) implements HttpClient
        {
            /** @var list<mixed> */
            public array $answers = [];

            public function __construct(private readonly HttpClient $http) {}

            public function send(Request $request): Response
            {
                if ($this->answers !== []) {
                    return new Response(429, ['Retry-After' => '0'], '{"error":{"code":"rate_limit_exceeded","message":"Too many."}}');
                }

                $this->answers[] = json_decode($this->http->send($request)->body, true);

                throw new NoAnswer('The connection was cut.');
            }
        };

        $client = new SendOink($this->sendingKey, $this->url, self::TIMEOUT, httpClient: $unlucky);
        $exception = self::thrownBy(fn () => $client->emails->send($this->email));
        self::assertSame([ErrorCode::RATE_LIMIT_EXCEEDED, true], [$exception->errorCode, $exception->outcomeUnknown]);
        self::assertSame([$this->sender->emails->send($this->email, $exception->idempotencyKey)], $unlucky->answers);

        // One refused before anything was done is known not to have left.
        $refused = self::thrownBy(fn () => $this->sender->emails->send(['to' => 'nobody'] + $this->email));
        self::assertSame([ErrorCode::VALIDATION_ERROR, false], [$refused->errorCode, $refused->outcomeUnknown]);
        self::assertNotNull($refused->idempotencyKey);
    }

    public function test_two_calls_are_two_emails_and_the_same_key_is_one(): void
    {
        self::assertNotSame($this->sender->emails->send($this->email)['id'], $this->sender->emails->send($this->email)['id']);

        $key = "live-{$this->unique}";
        $once = $this->sender->emails->send($this->email, idempotencyKey: $key);
        self::assertSame($once, $this->sender->emails->send($this->email, idempotencyKey: $key));

        $exception = self::thrownBy(fn () => $this->sender->emails->send(['subject' => 'Another'] + $this->email, idempotencyKey: $key));
        self::assertInstanceOf(ApiException::class, $exception);
        self::assertSame([ErrorCode::IDEMPOTENCY_KEY_REUSED, 409, $key], [$exception->errorCode, $exception->status, $exception->idempotencyKey]);
    }

    public function test_an_email_with_everything_in_it(): void
    {
        $when = new \DateTimeImmutable('@'.(time() + 86_400));
        $accepted = $this->sender->emails->send([
            'to' => ['leo@example.com', 'Ana <ana@example.com>'],
            'cc' => 'cc@example.com',
            'bcc' => [3 => 'bcc@example.com'],
            'reply_to' => 'support@example.com',
            'text' => 'Hello.',
            'headers' => ['X-Entity-Ref-ID' => $this->unique],
            'tags' => [['name' => 'kind', 'value' => 'live']],
            // In São Paulo's time: it is the moment that counts.
            'scheduled_at' => $when->setTimezone(new \DateTimeZone('America/Sao_Paulo')),
            'attachments' => [
                Attachment::fromBytes(implode('', array_map(chr(...), range(0, 255))), 'bytes.bin'),
                Attachment::fromBytes('text', 'a.txt', 'text/plain'),
                ['filename' => 'logo.png', 'content' => 'iVBORw0KGgo=', 'content_id' => 'logo', 'content_type' => null],
            ],
        ] + $this->email);

        self::assertSame($when->getTimestamp(), strtotime($accepted['scheduled_at'] ?? ''));

        $found = $this->sendoink->emails->get($accepted['id']);
        self::assertSame(
            ['scheduled', ['cc@example.com'], ['bcc@example.com'], ['support@example.com'], [['name' => 'kind', 'value' => 'live']]],
            [$found['status'], $found['cc'], $found['bcc'], $found['reply_to'], $found['tags']],
        );

        $moved = $this->sender->emails->reschedule($accepted['id'], $when->modify('+1 hour'));
        self::assertSame($when->getTimestamp() + 3600, strtotime($moved['scheduled_at']));

        self::assertSame('canceled', $this->sender->emails->cancel($accepted['id'])['status']);
        self::assertSame('canceled', $this->sender->emails->cancel($accepted['id'])['status']);
        self::assertSame(ErrorCode::EMAIL_NOT_SCHEDULED, self::thrownBy(fn () => $this->sender->emails->reschedule($accepted['id'], 'in 2 hours'))->errorCode);
    }

    public function test_what_is_null_or_empty_is_as_if_it_were_not_there(): void
    {
        $nothing = ['cc' => null, 'bcc' => [], 'reply_to' => null, 'text' => null, 'scheduled_at' => null, 'headers' => [], 'tags' => [], 'attachments' => []];
        $found = $this->sendoink->emails->get($this->sender->emails->send($nothing + $this->email)['id']);

        self::assertSame([[], [], [], [], null], [$found['cc'], $found['bcc'], $found['reply_to'], $found['tags'], $found['scheduled_at']]);
    }

    public function test_what_the_api_refuses_is_told_by_its_code_and_its_fields(): void
    {
        $invalid = self::thrownBy(fn () => $this->sender->emails->send(['from' => $this->email['from'], 'to' => 'not an address', 'html' => 'x', 'replyTo' => 'a@example.com']));
        self::assertSame([ErrorCode::VALIDATION_ERROR, 422], [$invalid->errorCode, $invalid->status]);
        self::assertEqualsCanonicalizing(['replyTo', 'subject', 'to.0'], array_keys($invalid->fields));

        $wrongKey = new SendOink(substr($this->key, 0, -1).(str_ends_with($this->key, '0') ? '1' : '0'), $this->url, self::TIMEOUT);

        foreach ([
            [ErrorCode::INSUFFICIENT_PERMISSIONS, 403, fn () => $this->sender->emails->get(self::ID)],
            [ErrorCode::NOT_FOUND, 404, fn () => $this->sendoink->emails->get(self::ID)],
            [ErrorCode::INVALID_API_KEY, 401, fn () => $wrongKey->domains->list()],
            [ErrorCode::VALIDATION_ERROR, 422, fn () => $this->sendoink->webhooks->create(['endpoint' => 'http://127.0.0.1', 'events' => ['email.sent']])],
            [ErrorCode::VALIDATION_ERROR, 422, fn () => $this->sendoink->apiKeys->list(limit: 101)],
            [ErrorCode::VALIDATION_ERROR, 422, fn () => $this->sendoink->suppressions->list(after: self::ID, before: self::ID)],
        ] as [$code, $status, $call]) {
            $exception = self::thrownBy($call);
            self::assertSame([$code, $status, false], [$exception->errorCode, $exception->status, $exception->outcomeUnknown]);
        }
    }

    public function test_domains(): void
    {
        $domains = $this->sendoink->domains;
        $domain = $domains->create(['name' => "{$this->unique}.example.org", 'return_path' => 'mail']);
        self::assertSame('not_started', $domain['status']);
        self::assertEqualsCanonicalizing(['dkim', 'dmarc', 'return_path'], array_column($domain['records'], 'purpose'));

        self::assertContains($domain['id'], array_column($domains->list()['data'], 'id'));
        self::assertSame('mail', $domains->get($domain['id'])['return_path']);
        self::assertTrue($domains->update($domain['id'], ['open_tracking' => true])['open_tracking']);
        self::assertSame($domain['id'], $domains->verify($domain['id'])['id']);
        self::assertIsBool($domains->connectLink($domain['id'])['supported']);
        self::assertSame(['id' => $domain['id'], 'deleted' => true], $domains->delete($domain['id']));
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $domains->delete($domain['id']))->errorCode);
    }

    public function test_api_keys(): void
    {
        $keys = $this->sendoink->apiKeys;
        $made = $keys->create(['name' => "Live {$this->unique}"]);
        self::assertSame('sending_access', $made['permission']);
        self::assertStringStartsWith($made['token_start'], $made['token']);

        $client = new SendOink($made['token'], $this->url, self::TIMEOUT);
        self::assertNotSame('', $client->emails->send($this->email)['id']);

        $all = array_column(iterator_to_array($keys->listAll(limit: 1)), 'id');
        self::assertGreaterThanOrEqual(3, count($all));
        self::assertSame(array_column($keys->list(limit: 100)['data'], 'id'), $all);

        self::assertSame(['id' => $made['id'], 'revoked' => true], $keys->revoke($made['id']));
        self::assertSame(ErrorCode::INVALID_API_KEY, self::thrownBy(fn () => $client->emails->send($this->email))->errorCode);
    }

    public function test_webhooks(): void
    {
        $webhooks = $this->sendoink->webhooks;
        $events = ['email.sent', 'email.bounced'];
        $webhook = $webhooks->create(['endpoint' => "https://example.com/{$this->unique}", 'events' => $events]);
        self::assertStringStartsWith('whsec_', $webhook['signing_secret']);

        self::assertSame($events, array_column($webhooks->list()['data'], 'events', 'id')[$webhook['id']]);
        self::assertSame($webhook['signing_secret'], $webhooks->get($webhook['id'])['signing_secret']);
        self::assertNotSame($webhook['signing_secret'], $webhooks->rotateSecret($webhook['id'])['signing_secret']);
        self::assertSame(['replayed' => 0, 'has_more' => false], $webhooks->replay($webhook['id']));
        self::assertSame(['replayed' => 0, 'has_more' => false], $webhooks->replay($webhook['id'], new \DateTimeImmutable('-1 hour')));
        self::assertSame('disabled', $webhooks->update($webhook['id'], ['status' => 'disabled'])['status']);
        self::assertSame(ErrorCode::WEBHOOK_INACTIVE, self::thrownBy(fn () => $webhooks->replay($webhook['id']))->errorCode);
        self::assertSame(['id' => $webhook['id'], 'deleted' => true], $webhooks->delete($webhook['id']));
    }

    public function test_suppressions_by_id_and_by_address(): void
    {
        $suppressions = $this->sendoink->suppressions;
        // With a slash, which an address may have and an id may not.
        $address = "leo/a+{$this->unique}@example.com";
        $added = $suppressions->create(['email' => $address]);
        self::assertSame([$address, 'manual'], [$added['email'], $added['origin']]);
        self::assertSame($added, $suppressions->create(['email' => strtoupper($address)]));
        self::assertSame($added, $suppressions->get($address));
        self::assertSame($added, $suppressions->get($added['id']));

        $suppressions->create(['email' => "ana+{$this->unique}@example.com"]);
        $all = array_column(iterator_to_array($suppressions->listAll(limit: 1, origin: 'manual')), 'email');
        self::assertSame(["ana+{$this->unique}@example.com", $address], array_slice($all, 0, 2));

        self::assertSame(['id' => $added['id'], 'deleted' => true], $suppressions->delete($address));
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $suppressions->get($address))->errorCode);
        $suppressions->delete("ana+{$this->unique}@example.com");
    }

    public function test_templates_and_an_email_made_from_one(): void
    {
        $templates = $this->sendoink->templates;
        $template = $templates->create([
            'name' => 'Live',
            'from' => $this->email['from'],
            'subject' => 'Hello, {{NAME}}',
            'html' => '<p>{{NAME}}: {{TOTAL}}</p>',
            'variables' => [['key' => 'NAME', 'fallback_value' => 'you'], ['key' => 'TOTAL', 'type' => 'number']],
        ]);
        $alias = "live-{$this->unique}";
        self::assertSame('draft', $template['status']);
        $draft = self::thrownBy(fn () => $this->sender->emails->send(['to' => 'leo@example.com', 'template' => ['id' => $template['id'], 'variables' => ['TOTAL' => 1]]]));
        self::assertSame(ErrorCode::VALIDATION_ERROR, $draft->errorCode);

        self::assertSame($alias, $templates->update($template['id'], ['alias' => $alias, 'reply_to' => 'support@example.com'])['alias']);
        self::assertSame('published', $templates->publish($alias)['status']);
        self::assertSame($template['id'], $templates->get($alias)['id']);

        $accepted = $this->sender->emails->send(['to' => 'leo@example.com', 'template' => ['id' => $alias, 'variables' => ['NAME' => null, 'TOTAL' => 0.1 + 0.2]]]);
        $sent = $this->sendoink->emails->get($accepted['id']);
        self::assertSame(['Hello, you', $template['id']], [$sent['subject'], $sent['template_id']]);

        // No variable at all is an empty object, which PHP writes as an empty list when nobody looks.
        $missing = self::thrownBy(fn () => $this->sender->emails->send(['to' => 'leo@example.com', 'template' => ['id' => $alias, 'variables' => []]]));
        self::assertSame(['template.variables.TOTAL'], array_keys($missing->fields));

        $copy = $templates->duplicate($alias);
        self::assertNull($copy['alias']);
        self::assertSame([$copy['id'], $template['id']], array_slice(array_column(iterator_to_array($templates->listAll(limit: 1)), 'id'), 0, 2));

        self::assertSame(['id' => $copy['id'], 'deleted' => true], $templates->delete($copy['id']));
        self::assertSame(['id' => $template['id'], 'deleted' => true], $templates->delete($alias));
    }

    public function test_inboxes_and_the_mail_in_one(): void
    {
        $inboxes = $this->sendoink->inboxes;
        $inbox = $inboxes->create(['username' => "live-{$this->unique}", 'display_name' => 'Live']);
        self::assertStringStartsWith("live-{$this->unique}@", $inbox['address']);
        self::assertSame($inbox, $inboxes->get($inbox['id']));
        self::assertContains($inbox['id'], array_column($inboxes->list()['data'], 'id'));
        self::assertSame(['id' => $inbox['id'], 'deleted' => true], $inboxes->delete($inbox['id']));

        $messages = $inboxes->messages;
        $all = iterator_to_array($messages->listAll($this->inbox, limit: 1));
        self::assertGreaterThanOrEqual(2, count($all));
        self::assertSame($messages->list($this->inbox)['data'], $all);

        $message = $messages->get($this->inbox, $all[0]['id']);
        self::assertSame([true, true, false], [$all[0]['is_parsed'], $message['is_parsed'], $message['is_truncated']]);
        $file = $message['attachments'][0];
        self::assertSame($file['size_bytes'], strlen($messages->attachment($this->inbox, $message['id'], $file['index'])));
        self::assertMatchesRegularExpression('/\A[\w-]+:.*\r\n/', $messages->raw($this->inbox, $message['id']));
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $messages->attachment($this->inbox, $message['id'], 99))->errorCode);

        $last = $all[count($all) - 1]['id'];
        self::assertSame(['id' => $last, 'deleted' => true], $messages->delete($this->inbox, $last));
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $messages->get($this->inbox, $last))->errorCode);
    }

    public function test_an_email_in_the_sandbox_is_found_read_downloaded_and_deleted(): void
    {
        $emails = $this->tester->sandbox->emails;
        $address = "leo+{$this->unique}@example.com";
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $before = new \DateTimeImmutable('-1 second');
        // No domain has to be verified for a test.
        $sent = $this->tester->emails->send([
            'from' => 'Acme <hello@not-verified.example>',
            'to' => ['ana@example.com', $address],
            'subject' => "Your code + {$this->unique}",
            'text' => 'Your code is 482913.',
            'attachments' => [Attachment::fromBytes($bytes, 'bytes.bin'), Attachment::fromBytes('hi', 'a.txt')],
        ] + $this->email);

        // The hours of these two zones are far apart, on both sides of UTC: a time that lost its zone would find something else.
        $east = $before->setTimezone(new \DateTimeZone('+14:00'));
        $west = $before->setTimezone(new \DateTimeZone('-11:00'));
        $wanted = ['to' => $address, 'subject' => "code + {$this->unique}"];

        foreach ([$east, $west, $east->format(\DATE_ATOM), $west->format(\DATE_RFC3339_EXTENDED)] as $since) {
            self::assertSame([$sent['id']], array_column($emails->list(...$wanted, since: $since)['data'], 'id'));
        }

        foreach ([['to' => "ana+{$this->unique}@example.com"], ['subject' => "code {$this->unique}"], ['since' => $west->modify('+1 hour')]] as $other) {
            self::assertSame(['data' => [], 'has_more' => false], $emails->list(...[...$wanted, ...$other]));
        }

        // Without its zone, nobody can tell which moment it is.
        $refused = self::thrownBy(fn () => $emails->list(since: $before->format('Y-m-d\TH:i:s')));
        self::assertSame([ErrorCode::VALIDATION_ERROR, ['since']], [$refused->errorCode, array_keys($refused->fields)]);

        $found = $emails->list(to: $address)['data'][0];
        self::assertSame(['Acme <hello@not-verified.example>', ['ana@example.com', $address], 'delivered', true], [$found['from'], $found['to'], $found['status'], $found['test']]);
        // A test key reads its emails where a live one reads those that it sent, and a key with full access reads them here too.
        self::assertSame($found, $this->tester->emails->get($sent['id']));
        self::assertSame([$found], $this->sendoink->sandbox->emails->list(to: $address)['data']);

        $email = $emails->get($sent['id']);
        self::assertSame($found, array_intersect_key($email, $found));
        self::assertSame(['Your code is 482913.', $this->email['html'], false], [$email['text'], $email['html'], $email['is_truncated']]);
        self::assertSame(['sent', 'delivered'], array_column($email['events'], 'type'));
        self::assertSame([[0, 'bytes.bin', 256], [1, 'a.txt', 2]], array_map(static fn (array $file): array => [$file['index'], $file['filename'], $file['size_bytes']], $email['attachments']));
        self::assertSame([$bytes, 'hi'], [$emails->attachment($sent['id'], 0), $emails->attachment($sent['id'], 1)]);
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $emails->attachment($sent['id'], 2))->errorCode);
        self::assertMatchesRegularExpression('/^To: .*'.preg_quote($address, '/').'\r\n/m', $emails->raw($sent['id']));

        self::assertSame(['id' => $sent['id'], 'deleted' => true], $emails->delete($sent['id']));
        self::assertSame(ErrorCode::NOT_FOUND, self::thrownBy(fn () => $emails->get($sent['id']))->errorCode);
    }

    /**
     * The example of the README, as it is written there, with an app that sends what it looks for.
     */
    public function test_the_readme_finds_in_the_sandbox_the_email_that_an_app_sent(): void
    {
        self::assertSame(1, preg_match('/^#### With the sandbox\n.*?^```php\n(.*?)^```\n/ms', (string) file_get_contents(dirname(__DIR__, 2).'/README.md'), $example));

        $sendoink = new SendOink($this->testKey, $this->url, self::TIMEOUT);
        $app = new class($sendoink)
        {
            public function __construct(private readonly SendOink $sendoink) {}

            public function signUp(string $address): void
            {
                $this->sendoink->emails->send(['from' => 'Acme <hello@acme.com>', 'to' => $address, 'subject' => 'Your account', 'html' => '<h1>Welcome to Acme</h1>']);
            }
        };
        $email = [];
        eval($example[1]);

        // Whatever php.ini makes of the assert() that the example ends with.
        self::assertStringContainsString('Welcome to Acme', $email['text'] ?? '');
    }

    public function test_an_address_chooses_what_becomes_of_an_email_in_the_sandbox(): void
    {
        // Resend's addresses do the same as the sandbox's own, whose domain is the one of its API.
        foreach (['bounced' => ['sent', 'bounced'], 'suppressed' => ['suppressed']] as $status => $events) {
            $email = $this->tester->sandbox->emails->get($this->tester->emails->send(['to' => "{$status}+{$this->unique}@resend.dev"] + $this->email)['id']);

            self::assertSame([$status, $events], [$email['status'], array_column($email['events'], 'type')]);
        }
    }

    public function test_the_sandbox_a_page_at_a_time_and_emptied_once(): void
    {
        $emails = $this->tester->sandbox->emails;
        $address = "leo+{$this->unique}@example.com";
        $sent = [];

        for ($i = 0; $i < 3; $i++) {
            $sent[] = $this->tester->emails->send(['to' => $address] + $this->email)['id'];
        }

        // Newest first, and the others after them.
        self::assertSame(array_reverse($sent), array_column(iterator_to_array($emails->listAll(to: $address, limit: 1)), 'id'));
        self::assertSame([$sent[0]], array_column(iterator_to_array($emails->listAll(to: $address, after: $sent[1])), 'id'));

        // They went, and nobody heard. Asked again, it would delete what came meanwhile.
        [$client, $lost] = $this->deaf($this->testKey);
        $exception = self::thrownBy(fn () => $client->sandbox->emails->clear());
        self::assertSame([ErrorCode::CONNECTION_FAILED, true], [$exception->errorCode, $exception->outcomeUnknown]);
        self::assertCount(1, $lost->answers);
        self::assertGreaterThanOrEqual(3, $lost->answers[0]['deleted'] ?? 0);

        self::assertSame(['deleted' => 0], $emails->clear());
        self::assertSame(['data' => [], 'has_more' => false], $emails->list());
    }

    /**
     * The README says what a test key can use. This asks the API for all the rest.
     */
    public function test_a_test_key_is_refused_all_but_its_emails_and_a_key_that_only_sends_has_no_sandbox(): void
    {
        $refused = [];
        $tester = new SendOink($this->testKey, $this->url, self::TIMEOUT);

        foreach (RequestsTest::calls() as $name => [$call]) {
            if (! in_array($name, ['emails->send', 'emails->batch', 'emails->get'], true) && ! str_starts_with($name, 'sandbox->')) {
                $refused[$name] = fn () => $call($tester);
            }
        }

        self::assertGreaterThan(35, count($refused));
        $refused['the sandbox, with a key that only sends'] = fn () => $this->sender->sandbox->emails->list();

        foreach ($refused as $name => $call) {
            $exception = self::thrownBy($call);

            self::assertSame([ErrorCode::INSUFFICIENT_PERMISSIONS, 403, false], [$exception->errorCode, $exception->status, $exception->outcomeUnknown], $name);
        }
    }

    /**
     * A client whose first answers never arrive: the API did what it was asked, and nobody heard.
     *
     * @return array{SendOink, object{answers: list<mixed>}}
     */
    private function deaf(string $key, int $times = 1): array
    {
        $http = new class(new CurlClient, $times) implements HttpClient
        {
            /** @var list<mixed> */
            public array $answers = [];

            public function __construct(private readonly HttpClient $http, private readonly int $times) {}

            public function send(Request $request): Response
            {
                $response = $this->http->send($request);

                if (count($this->answers) < $this->times) {
                    $this->answers[] = json_decode($response->body, true);

                    throw new NoAnswer('The connection was cut.');
                }

                return $response;
            }
        };

        return [new SendOink($key, $this->url, self::TIMEOUT, httpClient: $http), $http];
    }
}
