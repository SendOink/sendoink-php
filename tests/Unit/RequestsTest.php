<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\Attachment;
use SendOink\SendOink;
use SendOink\Tests\TestCase;

/**
 * What each method asks the API, seen from the other side.
 */
final class RequestsTest extends TestCase
{
    private const OTHER = '019b4f0a-9999-7d3a-9f52-3b8e6a4c2d10';

    private const LIST = '{"data":[{"id":"'.self::ID.'"}]}';

    private const PAGE = '{"data":[{"id":"'.self::ID.'"}],"has_more":false}';

    private const ITEM = '{"id":"'.self::ID.'","name":"x"}';

    private const BYTES = "\x00\xff\r\n not json";

    /**
     * Each method, how it is called, what the API gets (the body as it is written, or null for none) and what it answers.
     *
     * @return iterable<string, array{\Closure(SendOink): mixed, string, ?string, string}>
     */
    public static function calls(): iterable
    {
        yield 'emails->send' => [fn (SendOink $s) => $s->emails->send(self::EMAIL), 'POST /emails', '{"from":"Acme <hello@acme.com>","to":"leo@example.com","subject":"Your receipt","html":"<p>Thank you.</p>"}', self::ITEM];
        yield 'emails->batch' => [fn (SendOink $s) => $s->emails->batch([['from' => 'a@acme.com', 'to' => ['b@example.com'], 'subject' => 'One', 'text' => '1'], ['from' => 'a@acme.com', 'to' => 'c@example.com', 'subject' => 'Two', 'text' => '2']]), 'POST /emails/batch', '[{"from":"a@acme.com","to":["b@example.com"],"subject":"One","text":"1"},{"from":"a@acme.com","to":"c@example.com","subject":"Two","text":"2"}]', self::LIST];
        yield 'emails->get' => [fn (SendOink $s) => $s->emails->get(self::ID), 'GET /emails/'.self::ID, null, self::ITEM];
        yield 'emails->reschedule' => [fn (SendOink $s) => $s->emails->reschedule(self::ID, 'in 2 hours'), 'PATCH /emails/'.self::ID, '{"scheduled_at":"in 2 hours"}', self::ITEM];
        yield 'emails->cancel' => [fn (SendOink $s) => $s->emails->cancel(self::ID), 'POST /emails/'.self::ID.'/cancel', '', self::ITEM];

        yield 'domains->list' => [fn (SendOink $s) => $s->domains->list(), 'GET /domains', null, self::LIST];
        yield 'domains->create' => [fn (SendOink $s) => $s->domains->create(['name' => 'acme.com', 'open_tracking' => false]), 'POST /domains', '{"name":"acme.com","open_tracking":false}', self::ITEM];
        yield 'domains->get' => [fn (SendOink $s) => $s->domains->get(self::ID), 'GET /domains/'.self::ID, null, self::ITEM];
        yield 'domains->update' => [fn (SendOink $s) => $s->domains->update(self::ID, ['click_tracking' => true]), 'PATCH /domains/'.self::ID, '{"click_tracking":true}', self::ITEM];
        yield 'domains->verify' => [fn (SendOink $s) => $s->domains->verify(self::ID), 'POST /domains/'.self::ID.'/verify', '', self::ITEM];
        yield 'domains->connectLink' => [fn (SendOink $s) => $s->domains->connectLink(self::ID), 'GET /domains/'.self::ID.'/connect-link', null, '{"supported":false,"dns_provider":null,"links":[]}'];
        yield 'domains->delete' => [fn (SendOink $s) => $s->domains->delete(self::ID), 'DELETE /domains/'.self::ID, null, self::ITEM];

        yield 'apiKeys->list' => [fn (SendOink $s) => $s->apiKeys->list(limit: 10, before: self::ID), 'GET /api-keys?limit=10&before='.self::ID, null, self::PAGE];
        yield 'apiKeys->listAll' => [fn (SendOink $s) => iterator_to_array($s->apiKeys->listAll(limit: 10)), 'GET /api-keys?limit=10', null, self::PAGE];
        yield 'apiKeys->create' => [fn (SendOink $s) => $s->apiKeys->create(['name' => 'Server', 'permission' => 'full_access']), 'POST /api-keys', '{"name":"Server","permission":"full_access"}', self::ITEM];
        yield 'apiKeys->revoke' => [fn (SendOink $s) => $s->apiKeys->revoke(self::ID), 'DELETE /api-keys/'.self::ID, null, self::ITEM];

        yield 'webhooks->list' => [fn (SendOink $s) => $s->webhooks->list(), 'GET /webhooks', null, self::LIST];
        yield 'webhooks->create' => [fn (SendOink $s) => $s->webhooks->create(['endpoint' => 'https://acme.com/hook', 'events' => ['email.bounced']]), 'POST /webhooks', '{"endpoint":"https://acme.com/hook","events":["email.bounced"]}', self::ITEM];
        yield 'webhooks->get' => [fn (SendOink $s) => $s->webhooks->get(self::ID), 'GET /webhooks/'.self::ID, null, self::ITEM];
        yield 'webhooks->update' => [fn (SendOink $s) => $s->webhooks->update(self::ID, ['status' => 'disabled']), 'PATCH /webhooks/'.self::ID, '{"status":"disabled"}', self::ITEM];
        yield 'webhooks->replay' => [fn (SendOink $s) => $s->webhooks->replay(self::ID), 'POST /webhooks/'.self::ID.'/replay', '{}', '{"replayed":2,"has_more":false}'];
        yield 'webhooks->rotateSecret' => [fn (SendOink $s) => $s->webhooks->rotateSecret(self::ID), 'POST /webhooks/'.self::ID.'/rotate-secret', '', self::ITEM];
        yield 'webhooks->delete' => [fn (SendOink $s) => $s->webhooks->delete(self::ID), 'DELETE /webhooks/'.self::ID, null, self::ITEM];

        yield 'suppressions->list' => [fn (SendOink $s) => $s->suppressions->list(limit: 5, after: self::ID, origin: 'bounce'), 'GET /suppressions?limit=5&after='.self::ID.'&origin=bounce', null, self::PAGE];
        yield 'suppressions->listAll' => [fn (SendOink $s) => iterator_to_array($s->suppressions->listAll(origin: 'manual')), 'GET /suppressions?origin=manual', null, self::PAGE];
        yield 'suppressions->create' => [fn (SendOink $s) => $s->suppressions->create(['email' => 'leo@example.com']), 'POST /suppressions', '{"email":"leo@example.com"}', self::ITEM];
        yield 'suppressions->get' => [fn (SendOink $s) => $s->suppressions->get('leo+a/b?c#d@example.com'), 'GET /suppressions/leo%2Ba%2Fb%3Fc%23d%40example.com', null, self::ITEM];
        yield 'suppressions->delete' => [fn (SendOink $s) => $s->suppressions->delete('leo/a@example.com'), 'DELETE /suppressions/leo%2Fa%40example.com', null, self::ITEM];

        yield 'templates->list' => [fn (SendOink $s) => $s->templates->list(), 'GET /templates', null, self::PAGE];
        yield 'templates->listAll' => [fn (SendOink $s) => iterator_to_array($s->templates->listAll(after: self::ID)), 'GET /templates?after='.self::ID, null, self::PAGE];
        yield 'templates->create' => [fn (SendOink $s) => $s->templates->create(['name' => 'Welcome', 'html' => '<p>{{NAME}}</p>', 'variables' => [['key' => 'NAME', 'fallback_value' => 'there']]]), 'POST /templates', '{"name":"Welcome","html":"<p>{{NAME}}</p>","variables":[{"key":"NAME","fallback_value":"there"}]}', self::ITEM];
        yield 'templates->get' => [fn (SendOink $s) => $s->templates->get('welcome'), 'GET /templates/welcome', null, self::ITEM];
        yield 'templates->update' => [fn (SendOink $s) => $s->templates->update('welcome', ['alias' => null]), 'PATCH /templates/welcome', '{"alias":null}', self::ITEM];
        yield 'templates->publish' => [fn (SendOink $s) => $s->templates->publish('welcome'), 'POST /templates/welcome/publish', '', self::ITEM];
        yield 'templates->duplicate' => [fn (SendOink $s) => $s->templates->duplicate('welcome'), 'POST /templates/welcome/duplicate', '', self::ITEM];
        yield 'templates->delete' => [fn (SendOink $s) => $s->templates->delete('welcome'), 'DELETE /templates/welcome', null, self::ITEM];

        yield 'inboxes->list' => [fn (SendOink $s) => $s->inboxes->list(), 'GET /inboxes', null, self::LIST];
        yield 'inboxes->create' => [fn (SendOink $s) => $s->inboxes->create(), 'POST /inboxes', '{}', self::ITEM];
        yield 'inboxes->get' => [fn (SendOink $s) => $s->inboxes->get(self::ID), 'GET /inboxes/'.self::ID, null, self::ITEM];
        yield 'inboxes->delete' => [fn (SendOink $s) => $s->inboxes->delete(self::ID), 'DELETE /inboxes/'.self::ID, null, self::ITEM];

        $message = '/inboxes/'.self::ID.'/messages/'.self::OTHER;
        yield 'inboxes->messages->list' => [fn (SendOink $s) => $s->inboxes->messages->list(self::ID, limit: 1, after: self::OTHER), 'GET /inboxes/'.self::ID.'/messages?limit=1&after='.self::OTHER, null, self::PAGE];
        yield 'inboxes->messages->listAll' => [fn (SendOink $s) => iterator_to_array($s->inboxes->messages->listAll(self::ID, limit: 100)), 'GET /inboxes/'.self::ID.'/messages?limit=100', null, self::PAGE];
        yield 'inboxes->messages->get' => [fn (SendOink $s) => $s->inboxes->messages->get(self::ID, self::OTHER), 'GET '.$message, null, self::ITEM];
        yield 'inboxes->messages->reply' => [fn (SendOink $s) => $s->inboxes->messages->reply(self::ID, self::OTHER, ['text' => 'On its way.', 'attachments' => [Attachment::fromBytes('hi', 'a.txt')]]), "POST {$message}/reply", '{"text":"On its way.","attachments":[{"filename":"a.txt","content":"aGk="}]}', self::ITEM];
        yield 'inboxes->messages->raw' => [fn (SendOink $s) => $s->inboxes->messages->raw(self::ID, self::OTHER), "GET {$message}/raw", null, self::BYTES];
        yield 'inboxes->messages->attachment' => [fn (SendOink $s) => $s->inboxes->messages->attachment(self::ID, self::OTHER, 0), "GET {$message}/attachments/0", null, self::BYTES];
        yield 'inboxes->messages->delete' => [fn (SendOink $s) => $s->inboxes->messages->delete(self::ID, self::OTHER), 'DELETE '.$message, null, self::ITEM];

        $email = '/sandbox/emails/'.self::ID;
        // In a query a + is a space, and an address, a subject and a time may all have one that is not.
        yield 'sandbox->emails->list' => [fn (SendOink $s) => $s->sandbox->emails->list(to: 'leo+a1@example.com', subject: 'Milk + bread & more', since: '2026-12-24T10:00:00+02:00', limit: 1, after: self::OTHER), 'GET /sandbox/emails?to=leo%2Ba1%40example.com&subject=Milk%20%2B%20bread%20%26%20more&since=2026-12-24T10%3A00%3A00%2B02%3A00&limit=1&after='.self::OTHER, null, self::PAGE];
        yield 'sandbox->emails->listAll' => [fn (SendOink $s) => iterator_to_array($s->sandbox->emails->listAll()), 'GET /sandbox/emails', null, self::PAGE];
        yield 'sandbox->emails->get' => [fn (SendOink $s) => $s->sandbox->emails->get(self::ID), 'GET '.$email, null, self::ITEM];
        yield 'sandbox->emails->raw' => [fn (SendOink $s) => $s->sandbox->emails->raw(self::ID), "GET {$email}/raw", null, self::BYTES];
        yield 'sandbox->emails->attachment' => [fn (SendOink $s) => $s->sandbox->emails->attachment(self::ID, 0), "GET {$email}/attachments/0", null, self::BYTES];
        yield 'sandbox->emails->delete' => [fn (SendOink $s) => $s->sandbox->emails->delete(self::ID), 'DELETE '.$email, null, self::ITEM];
        yield 'sandbox->emails->clear' => [fn (SendOink $s) => $s->sandbox->emails->clear(), 'DELETE /sandbox/emails', null, '{"deleted":3}'];
    }

    /**
     * @param  \Closure(SendOink): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_each_method_asks_for_its_own_and_gives_what_was_answered(\Closure $call, string $line, ?string $body, string $answer): void
    {
        $given = $call($this->clientOf(['body' => $answer]));
        $seen = $this->api()->seen();

        self::assertCount(1, $seen);
        self::assertSame($line, $seen[0]['line']);
        self::assertSame($body ?? '', $seen[0]['body']);
        self::assertSame(['Bearer '.self::KEY], $seen[0]['headers']['authorization']);
        self::assertSame(['sendoink-php/'.SendOink::VERSION], $seen[0]['headers']['user-agent']);
        self::assertSame([$answer === self::BYTES ? '*/*' : 'application/json'], $seen[0]['headers']['accept']);

        // A length for whatever may have a body, and a type only for the one that has.
        self::assertSame($body === null ? null : [(string) strlen($body)], $seen[0]['headers']['content-length'] ?? null);
        self::assertSame(($body ?? '') === '' ? null : ['application/json'], $seen[0]['headers']['content-type'] ?? null);

        $isSend = preg_match('#^POST (/emails|/emails/batch|.+/reply)$#', $line) === 1;
        self::assertSame($isSend, isset($seen[0]['headers']['idempotency-key']));

        self::assertSame(match (true) {
            $answer === self::BYTES => self::BYTES,
            str_contains($this->dataName(), 'listAll') => [['id' => self::ID]],
            default => json_decode($answer, true),
        }, $given);
    }

    public function test_no_method_is_left_out(): void
    {
        $methods = [];

        $collect = function (object $resource, string $name) use (&$collect, &$methods): void {
            $class = new \ReflectionClass($resource);

            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (! $method->isConstructor()) {
                    $methods[] = "{$name}->{$method->getName()}";
                }
            }

            foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                $collect($property->getValue($resource), "{$name}->{$property->getName()}");
            }
        };

        $client = new SendOink(self::KEY);

        foreach ((new \ReflectionClass($client))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $collect($property->getValue($client), $property->getName());
        }

        $called = array_keys(iterator_to_array(self::calls()));

        self::assertGreaterThan(40, count($methods));
        self::assertSame([], array_diff($methods, $called));
        self::assertSame([], array_diff($called, $methods));
    }
}
