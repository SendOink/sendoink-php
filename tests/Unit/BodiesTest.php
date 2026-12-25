<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\Attachment;
use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

enum Plan: string
{
    case Pro = 'pro';
}

enum Side
{
    case Left;
}

class Money implements \JsonSerializable
{
    public function __construct(private readonly mixed $written) {}

    public function jsonSerialize(): mixed
    {
        return $this->written;
    }
}

class View implements \Stringable
{
    public function __construct(private readonly string $html) {}

    public function __toString(): string
    {
        return $this->html;
    }
}

class OpenOrder
{
    public string $id = '1042';

    public ?string $note = null;

    public static string $shared = 'nobody asked';

    private static int $made = 0;
}

class SecretiveOrder extends OpenOrder
{
    protected string $total = '42';
}

class PrivateOrder extends OpenOrder
{
    private string $total = '42'; // @phpstan-ignore property.onlyWritten
}

class ChildOfPrivateOrder extends PrivateOrder {}

class EmptyOrder {}

/**
 * What the arrays of PHP become in JSON, which has two things where PHP has one, and holds less than PHP does.
 */
final class BodiesTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function emails(): iterable
    {
        yield 'a list with a hole, as array_filter() leaves' => [['to' => [1 => 'a@example.com', 5 => 'b@example.com']], '{"to":["a@example.com","b@example.com"]}'];
        yield 'every list an email has' => [
            ['cc' => [2 => 'a@example.com'], 'bcc' => [2 => 'b@example.com'], 'reply_to' => [2 => 'c@example.com'], 'tags' => [2 => ['name' => 'a', 'value' => 'b']], 'attachments' => [2 => ['filename' => 'a.txt', 'content' => 'aGk=']]],
            '{"cc":["a@example.com"],"bcc":["b@example.com"],"reply_to":["c@example.com"],"tags":[{"name":"a","value":"b"}],"attachments":[{"filename":"a.txt","content":"aGk="}]}',
        ];
        yield 'maps with nothing in them' => [['headers' => [], 'template' => ['id' => 'welcome', 'variables' => []]], '{"headers":{},"template":{"id":"welcome","variables":{}}}'];
        yield 'lists with nothing in them' => [['to' => [], 'tags' => [], 'attachments' => []], '{"to":[],"tags":[],"attachments":[]}'];
        yield 'variables named by numbers' => [['template' => ['id' => 'x', 'variables' => ['1' => 'a']]], '{"template":{"id":"x","variables":{"1":"a"}}}'];
        yield 'variables that are lists' => [['template' => ['id' => 'x', 'variables' => ['a', 'b']]], '{"template":{"id":"x","variables":{"0":"a","1":"b"}}}'];
        yield 'nothing at all' => [[], '{}'];
        yield 'null, true, false and whole numbers' => [['cc' => null, 'a' => true, 'b' => false, 'c' => 0, 'd' => PHP_INT_MAX], '{"cc":null,"a":true,"b":false,"c":0,"d":9223372036854775807}'];
        yield 'texts of every alphabet, and slashes' => [['subject' => "Olá, 世界 🐷 </p> \u{2028} \0 \""], "{\"subject\":\"Olá, 世界 🐷 </p> \\u2028 \\u0000 \\\"\"}"];
        yield 'numbers that stay numbers, and texts of digits that stay texts' => [['template' => ['id' => 'x', 'variables' => ['TOTAL' => 19.9, 'TAX' => 0.1 + 0.2, 'ROUND' => 20.0, 'ORDER' => '0042', 'BIG' => '1e5']]], '{"template":{"id":"x","variables":{"TOTAL":19.9,"TAX":0.30000000000000004,"ROUND":20,"ORDER":"0042","BIG":"1e5"}}}'];
        yield 'an address by itself' => [['to' => 'a@example.com'], '{"to":"a@example.com"}'];
    }

    /**
     * @param  array<string, mixed>  $email
     */
    #[DataProvider('emails')]
    public function test_an_array_arrives_as_what_it_was_meant_to_be(array $email, string $json): void
    {
        self::assertSame($json, $this->written($email));
    }

    public function test_objects_that_can_say_what_they_hold(): void
    {
        $day = new \DateTimeImmutable('2026-12-24T09:00:00.123456', new \DateTimeZone('America/Sao_Paulo'));

        self::assertSame('{"scheduled_at":"2026-12-24T12:00:00.123Z"}', $this->written(['scheduled_at' => $day]));
        self::assertSame('{"scheduled_at":"2026-12-24T12:00:00.123Z"}', $this->written(['scheduled_at' => \DateTime::createFromImmutable($day)]));
        self::assertSame('{"html":"<p>Olá</p>"}', $this->written(['html' => new View('<p>Olá</p>')]));
        self::assertSame('{"to":["a@example.com"]}', $this->written(['to' => new Money([3 => 'a@example.com'])]));
        self::assertSame('{"a":"pro","b":{"id":"1042","note":null},"c":{},"d":[{}],"e":{"x":[1]},"f":{"id":"1042","note":null}}', $this->written([
            'a' => Plan::Pro, 'b' => new OpenOrder, 'c' => new \stdClass, 'd' => [new Money(new \stdClass)], 'e' => (object) ['x' => [1]], 'f' => new class extends OpenOrder {},
        ]));
        self::assertSame('{"template":{"id":"x","variables":{"plan":"pro"}}}', $this->written(['template' => (object) ['id' => 'x', 'variables' => (object) ['plan' => Plan::Pro]]]));
        // The caller's own array stays as it was.
        $email = ['to' => [4 => 'a@example.com'], 'scheduled_at' => $day, 'headers' => []];
        $copy = $email;
        $this->written($email);
        self::assertSame($copy, $email);
    }

    /**
     * What would be lost or changed on the way, and the words that tell where it is.
     *
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refused(): iterable
    {
        $lost = ', and JSON would lose what it holds. Pass an array or a string made from it.';
        $noNumber = ' is not a finite number, so JSON cannot hold it.';
        $noText = ' is not valid UTF-8, the only text that JSON can hold. Convert it with mb_convert_encoding(). If it is a file, attach it with SendOink\Attachment.';
        $noBase64 = ' is not base64. SendOink\Attachment::fromFile() and ::fromBytes() encode it for you.';
        $addresses = " must be a list, such as ['Leo Martins <leo@example.com>', 'ana@example.com'].";

        yield 'a protected field' => [['template' => ['id' => 'x', 'variables' => ['order' => new SecretiveOrder]]], "template.variables.order is a value of type SendOink\Tests\Unit\SecretiveOrder{$lost}"];
        yield 'a private field' => [['x' => new PrivateOrder], "x is a value of type SendOink\Tests\Unit\PrivateOrder{$lost}"];
        yield 'a private field of a parent' => [['x' => new ChildOfPrivateOrder], "x is a value of type SendOink\Tests\Unit\ChildOfPrivateOrder{$lost}"];
        yield 'an object that shows nothing' => [['x' => new EmptyOrder], "x is a value of type SendOink\Tests\Unit\EmptyOrder{$lost}"];
        yield 'a function' => [['html' => fn () => '<p>Hi</p>'], "html is a value of type Closure{$lost}"];
        yield 'a generator' => [['to' => (fn () => yield 'a@example.com')()], "to is a value of type Generator{$lost}"];
        yield 'an iterator' => [['to' => new \ArrayObject(['a@example.com'])], "to is a value of type ArrayObject{$lost}"];
        yield 'an iterator that shows some of what it holds' => [['to' => new class(['a@example.com']) extends \ArrayObject
        {
            public string $list = 'customers';
        }], "to is a value of type ArrayObject@anonymous{$lost}"];
        yield 'an enum with no value' => [['x' => Side::Left], "x is a value of type SendOink\Tests\Unit\Side{$lost}"];
        yield 'an upload, whose path may pass for base64' => [['attachments' => [['filename' => 'a.pdf', 'content' => new \SplFileInfo('/tmp/phpAbCd')]]], 'attachments.0.content is a file. Attach it with SendOink\Attachment::fromFile($file->getPathname(), $filename).'];
        yield 'an open file' => [['attachments' => [['filename' => 'a.pdf', 'content' => fopen('php://memory', 'r')]]], 'attachments.0.content is a value of type resource (stream), which JSON cannot hold. Read it first, with stream_get_contents(). If it is a file to attach, use SendOink\Attachment.'];
        yield 'not a number' => [['template' => ['id' => 'x', 'variables' => ['TOTAL' => NAN]]], "template.variables.TOTAL{$noNumber}"];
        yield 'infinity' => [['x' => [1, INF]], "x.1{$noNumber}"];
        yield 'a text in Latin-1' => [['subject' => "Ol\xe1"], "subject{$noText}"];
        yield 'half of a character' => [['text' => substr('Olá', 0, 3)], "text{$noText}"];
        yield 'a name in Latin-1' => [['headers' => ["X-Ol\xe1" => 'x']], 'headers has a key that is not valid UTF-8.'];
        yield 'what it writes itself as' => [['html' => new View("\xff")], "html{$noText}"];
        yield 'the bytes of a file' => [['attachments' => [['filename' => 'a.png', 'content' => "\x89PNG\r\n\x1a\n"]]], "attachments.0.content{$noText}"];
        yield 'a text in the place of base64' => [['attachments' => [['filename' => 'a.csv', 'content' => 'name;total']]], "attachments.0.content{$noBase64}"];
        yield 'a data address' => [['attachments' => [['filename' => 'a.png', 'content' => 'data:image/png;base64,aGk=']]], "attachments.0.content{$noBase64}"];
        yield 'a file that could not be read' => [['attachments' => [['filename' => 'a.png', 'content' => 'aGk='], ['filename' => 'b.png', 'content' => false]]], "attachments.1.content{$noBase64}"];
        yield 'the fields as a list' => [['a@acme.com', 'b@example.com'], "Expected an array with the field names as keys, such as ['name' => ...], but got a list."];
        yield 'an address with its name for a key' => [['to' => ['leo@example.com' => 'Leo']], "to{$addresses}"];
        yield 'an address in parts' => [['cc' => ['email' => 'leo@example.com', 'name' => 'Leo']], "cc{$addresses}"];
        yield 'one attachment, and not a list of them' => [['attachments' => Attachment::fromBytes('hi', 'a.txt')], "attachments must be a list, such as [SendOink\Attachment::fromFile('invoice.pdf')]."];
        yield 'tags by their names' => [['tags' => ['order' => '1042']], "tags must be a list, such as [['name' => 'order', 'value' => '1042']]."];
        yield 'headers as lines' => [['headers' => ['X-Order: 1042']], "headers must be an array with the header names as keys, such as ['X-Entity-Ref-ID' => 'order-1042']."];
    }

    /**
     * @param  array<array-key, mixed>  $email
     */
    #[DataProvider('refused')]
    public function test_what_json_would_lose_in_silence_is_refused_by_its_name(array $email, string $message): void
    {
        foreach ([$email, $email + ['from' => 'a@acme.com']] as $given) {
            if ($given !== $email && array_is_list($email)) {
                continue;
            }

            $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID, 'data' => []]));
            $exception = self::thrownBy(fn () => $this->clientWith($http)->emails->send($given)); // @phpstan-ignore argument.type

            self::assertInstanceOf(InvalidCallException::class, $exception);
            self::assertSame(ErrorCode::INVALID_REQUEST, $exception->errorCode);
            self::assertSame($message, $exception->getMessage());
            self::assertSame([], $http->requests);

            // In a batch, with the place of the email.
            $batch = self::thrownBy(fn () => $this->clientWith($http)->emails->batch([self::EMAIL, $given])); // @phpstan-ignore argument.type
            self::assertSame(array_is_list($email) ? $message : "1.{$message}", $batch->getMessage());
        }
    }

    public function test_the_name_of_a_field_is_text_too(): void
    {
        $client = $this->clientWith(new FakeHttp(FakeHttp::answer(200, ['id' => self::ID, 'data' => []])));
        $email = ["Ol\xe1" => 'x'] + self::EMAIL;

        // @phpstan-ignore argument.type
        self::assertSame('What you passed has a key that is not valid UTF-8.', self::thrownBy(fn () => $client->emails->send($email))->getMessage());
        // @phpstan-ignore argument.type
        self::assertSame('1 has a key that is not valid UTF-8.', self::thrownBy(fn () => $client->emails->batch([self::EMAIL, $email]))->getMessage());
        // One with no name at all has none to say.
        // @phpstan-ignore argument.type
        self::assertSame('What you passed is not a finite number, so JSON cannot hold it.', self::thrownBy(fn () => $client->emails->send(['' => NAN] + self::EMAIL))->getMessage());
    }

    public function test_an_array_that_holds_itself_ends(): void
    {
        $email = ['headers' => []];
        $email['headers']['again'] = &$email;

        self::assertSame(str_repeat('headers.again.', 32).'headers is nested too deeply, or contains itself.', self::thrownBy(fn () => $this->written($email))->getMessage());

        // 60 deep is not.
        $deep = 'x';

        for ($i = 0; $i < 60; $i++) {
            $deep = [$deep];
        }

        self::assertStringContainsString('"x"', $this->written(['deep' => $deep]));
    }

    public function test_an_exception_of_the_callers_own_objects_is_not_hidden(): void
    {
        $view = new class implements \Stringable
        {
            public function __toString(): string
            {
                throw new \DomainException('The view is not there.');
            }
        };

        $this->expectExceptionObject(new \DomainException('The view is not there.'));
        $this->clientWith(new FakeHttp(FakeHttp::answer(200, ['id' => 'x'])))->emails->send(['html' => $view] + self::EMAIL);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function misplacedKeys(): iterable
    {
        foreach (['idempotencyKey', 'idempotency_key', 'idempotency-key', 'Idempotency-Key', 'IDEMPOTENCYKEY'] as $name) {
            yield "field {$name}" => [[$name => 'order-1042'], $name];
        }

        foreach (['Idempotency-Key', 'idempotency-key', 'SendOink-Idempotency-Key', 'Resend-Idempotency-Key'] as $name) {
            yield "header {$name}" => [['headers' => [$name => 'order-1042']], $name];
        }
    }

    /**
     * @param  array<string, mixed>  $misplaced
     */
    #[DataProvider('misplacedKeys')]
    public function test_a_key_to_send_once_left_in_the_email_is_refused(array $misplaced, string $name): void
    {
        $email = $misplaced + self::EMAIL;
        $client = $this->clientWith(new FakeHttp(FakeHttp::answer(200, ['id' => self::ID, 'data' => []])));

        // @phpstan-ignore argument.type
        self::assertSame("{$name} is inside the email, where it has no effect. Pass it beside the email: emails->send(\$email, idempotencyKey: ...).", self::thrownBy(fn () => $client->emails->send($email))->getMessage());
        // @phpstan-ignore argument.type
        self::assertSame("{$name} is inside the email, where it has no effect. Pass it beside the email: emails->batch(\$emails, idempotencyKey: ...), one key for all of them.", self::thrownBy(fn () => $client->emails->batch([self::EMAIL, $email]))->getMessage());
        // @phpstan-ignore argument.type
        self::assertSame("{$name} is inside the email, where it has no effect. Pass it beside the email: inboxes->messages->reply(\$inboxId, \$messageId, \$reply, idempotencyKey: ...).", self::thrownBy(fn () => $client->inboxes->messages->reply(self::ID, self::ID, $misplaced + ['text' => 'Hi']))->getMessage());
    }

    public function test_a_header_of_the_email_that_only_looks_like_one_goes(): void
    {
        self::assertSame('{"idempotency_key":null,"headers":{"X-Idempotency-Key":"a","Idempotency-Keys":"b"}}', $this->written(['idempotency_key' => null, 'headers' => ['X-Idempotency-Key' => 'a', 'Idempotency-Keys' => 'b']]));
    }

    public function test_a_batch_is_a_list_of_emails(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['data' => []]));
        $client = $this->clientWith($http);

        foreach ([self::EMAIL, ['x' => self::EMAIL], ['a@example.com'], [self::EMAIL, null]] as $wrong) {
            // @phpstan-ignore argument.type
            self::assertSame("Expected a list of emails: [['from' => ..., 'to' => ...], ...].", self::thrownBy(fn () => $client->emails->batch($wrong))->getMessage());
        }

        $client->emails->batch([3 => ['to' => 'a@example.com', 'headers' => []], 9 => ['to' => [7 => 'b@example.com']]]);
        $client->emails->batch([]);

        self::assertSame(['[{"to":"a@example.com","headers":{}},{"to":["b@example.com"]}]', '[]'], array_map(static fn ($request): ?string => $request->body, $http->requests));
    }

    public function test_the_other_calls_write_their_lists_and_maps_the_same_way(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID, 'replayed' => 0]));
        $client = $this->clientWith($http);

        $client->webhooks->create(['endpoint' => 'https://acme.com/hook', 'events' => [1 => 'email.sent', 4 => 'email.bounced']]);
        $client->templates->update('x', ['reply_to' => [1 => 'a@acme.com'], 'variables' => [2 => ['key' => 'A']]]);
        $client->domains->update(self::ID, []);
        $client->webhooks->replay(self::ID, new \DateTimeImmutable('2026-12-23T10:00:00+02:00'));
        $client->emails->reschedule(self::ID, new \DateTimeImmutable('2026-12-23T10:00:00+02:00'));

        self::assertSame([
            '{"endpoint":"https://acme.com/hook","events":["email.sent","email.bounced"]}',
            '{"reply_to":["a@acme.com"],"variables":[{"key":"A"}]}',
            '{}',
            '{"since":"2026-12-23T08:00:00.000Z"}',
            '{"scheduled_at":"2026-12-23T08:00:00.000Z"}',
        ], array_map(static fn ($request): ?string => $request->body, $http->requests));

        foreach ([fn () => $client->templates->create(['variables' => ['NAME' => 'there']]), fn () => $client->webhooks->create(['events' => ['email.sent' => true]]), fn () => $client->apiKeys->create(['Server']), fn () => $client->domains->create(['acme.com'])] as $call) { // @phpstan-ignore argument.type, argument.type, argument.type, argument.type
            self::assertSame(ErrorCode::INVALID_REQUEST, self::thrownBy($call)->errorCode);
        }
    }

    public function test_a_price_is_written_as_it_is_whatever_the_servers_precision(): void
    {
        $before = ini_get('serialize_precision');

        try {
            foreach (['17', '100', '5'] as $precision) {
                ini_set('serialize_precision', $precision);

                self::assertSame('{"template":{"id":"x","variables":{"TOTAL":1234567.89}}}', $this->written(['template' => ['id' => 'x', 'variables' => ['TOTAL' => 1234567.89]]]));
                // The server's own is left as it was, also after a refusal.
                self::assertSame($precision, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', (string) $before);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileIds(): iterable
    {
        yield 'nothing' => [''];
        yield 'here' => ['.'];
        yield 'one up' => ['..'];
        yield 'a slash' => ['/'];
        yield 'one up and down again' => ['../domains'];
        // The API reads %2F as a slash: this would be a file that a stranger wrote, in the place of the email it came with.
        yield 'something inside it' => [self::ID.'/attachments/0'];
    }

    #[DataProvider('hostileIds')]
    public function test_an_id_that_would_lead_elsewhere_is_refused(string $id): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x', 'data' => [], 'has_more' => false]));
        $client = $this->clientWith($http);
        // An email address may have a slash in it.
        $names = ['id', 'inboxId', 'messageId', 'idOrAlias', ...(str_contains($id, '/') ? [] : ['emailOrId'])];

        foreach (RequestsTest::calls() as $name => [, $line]) {
            // By reflection, every method that takes an id, with this one in each place.
            $parts = explode('->', $name);
            $method = array_pop($parts);
            $resource = array_reduce($parts, static fn (object $from, string $part): object => $from->{$part}, $client);
            $parameters = (new \ReflectionMethod($resource, $method))->getParameters();

            foreach ($parameters as $place => $parameter) {
                if (! in_array($parameter->getName(), $names, true)) {
                    continue;
                }

                $arguments = array_map(static fn (\ReflectionParameter $p): mixed => match ((string) $p->getType()) {
                    'string', 'DateTimeInterface|string' => self::ID, 'int' => 0, 'array' => [], default => null,
                }, array_filter($parameters, static fn (\ReflectionParameter $p): bool => ! $p->isOptional()));
                $arguments[$place] = $id;

                $given = fn () => $resource->{$method}(...$arguments);
                $exception = self::thrownBy(fn () => str_contains($name, 'listAll') ? iterator_to_array($given()) : $given());
                self::assertSame("Expected an id, but got \"{$id}\".", $exception->getMessage(), $line);
            }
        }

        self::assertSame([], $http->requests);
    }

    public function test_an_id_is_only_ever_one_part_of_the_address(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => 'x']));
        $client = $this->clientWith($http);

        foreach (['a?limit=1', 'a#b', 'a b', "a\r\nX-Evil: 1", 'a%2fb', 'é', '%s', "\0", '...'] as $id) {
            $client->emails->get($id);
        }

        self::assertSame(
            ['a%3Flimit%3D1', 'a%23b', 'a%20b', 'a%0D%0AX-Evil%3A%201', 'a%252fb', '%C3%A9', '%25s', '%00', '...'],
            array_map(static fn ($request): string => substr($request->url, strlen('https://api.sendoink.com/emails/')), $http->requests),
        );
    }

    public function test_an_index_is_a_number_from_0_and_no_id(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, 'bytes'));
        $client = $this->clientWith($http);

        foreach ([fn (int $index) => $client->inboxes->messages->attachment('a', 'b', $index), fn (int $index) => $client->sandbox->emails->attachment('a', $index)] as $download) {
            foreach ([-1, PHP_INT_MIN] as $index) {
                $exception = self::thrownBy(fn () => $download($index));
                self::assertSame([ErrorCode::INVALID_REQUEST, "Expected an index, 0 or more, but got \"{$index}\"."], [$exception->errorCode, $exception->getMessage()]);
            }

            array_map($download, [0, 12]);
        }

        self::assertSame(
            ['/inboxes/a/messages/b/attachments/0', '/inboxes/a/messages/b/attachments/12', '/sandbox/emails/a/attachments/0', '/sandbox/emails/a/attachments/12'],
            array_map(static fn ($request): string => substr($request->url, strlen('https://api.sendoink.com')), $http->requests),
        );
    }

    /**
     * @param  array<array-key, mixed>  $email
     */
    private function written(array $email): string
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID]));
        $this->clientWith($http)->emails->send($email); // @phpstan-ignore argument.type

        return (string) $http->requests[0]->body;
    }
}
