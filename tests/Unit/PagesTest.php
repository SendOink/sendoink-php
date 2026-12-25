<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\SendOink;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

final class PagesTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(SendOink, mixed...): \Generator<int, array{id: string}>, string}>
     */
    public static function lists(): iterable
    {
        yield 'apiKeys' => [fn (SendOink $s, mixed ...$with) => $s->apiKeys->listAll(...$with), '/api-keys'];
        yield 'templates' => [fn (SendOink $s, mixed ...$with) => $s->templates->listAll(...$with), '/templates'];
        yield 'suppressions' => [fn (SendOink $s, mixed ...$with) => $s->suppressions->listAll(...$with), '/suppressions'];
        yield 'inboxes->messages' => [fn (SendOink $s, mixed ...$with) => $s->inboxes->messages->listAll(self::ID, ...$with), '/inboxes/'.self::ID.'/messages'];
        yield 'sandbox->emails' => [fn (SendOink $s, mixed ...$with) => $s->sandbox->emails->listAll(...$with), '/sandbox/emails'];
    }

    /**
     * @param  \Closure(SendOink, mixed...): \Generator<int, array{id: string}>  $listAll
     */
    #[DataProvider('lists')]
    public function test_every_item_of_every_page_comes_once_and_in_order(\Closure $listAll, string $path): void
    {
        $http = new FakeHttp(self::page(['a', 'b'], true), self::page(['c', 'd'], true), self::page(['e'], false));
        $items = iterator_to_array($listAll($this->clientWith($http), limit: 2));

        // With keys that start again at each page, the last would write over the first.
        self::assertSame(['a', 'b', 'c', 'd', 'e'], array_column($items, 'id'));
        self::assertSame([0, 1, 2, 3, 4], array_keys($items));
        self::assertSame(["{$path}?limit=2", "{$path}?limit=2&after=b", "{$path}?limit=2&after=d"], self::paths($http));
    }

    /**
     * @param  \Closure(SendOink, mixed...): \Generator<int, array{id: string}>  $listAll
     */
    #[DataProvider('lists')]
    public function test_a_page_is_asked_for_only_once_the_one_before_was_read(\Closure $listAll): void
    {
        $http = new FakeHttp(self::page(['a', 'b'], true), self::page(['c'], false));
        $items = $listAll($this->clientWith($http));

        self::assertCount(0, $http->requests);

        foreach ($items as $item) {
            self::assertCount($item['id'] === 'c' ? 2 : 1, $http->requests);

            if ($item['id'] === 'b') {
                break;
            }
        }

        self::assertCount(1, $http->requests);
    }

    /**
     * @param  \Closure(SendOink, mixed...): \Generator<int, array{id: string}>  $listAll
     */
    #[DataProvider('lists')]
    public function test_it_never_asks_for_the_same_page_for_ever(\Closure $listAll): void
    {
        $strange = [
            'another page after an empty one' => [new FakeHttp(self::page([], true)), 1],
            'another page after an empty one that came later' => [new FakeHttp(self::page(['a'], true), self::page([], true)), 2],
            'the same page again' => [new FakeHttp(self::page(['a'], true)), 2],
            'items with no id' => [new FakeHttp(FakeHttp::answer(200, ['data' => [['name' => 'x']], 'has_more' => true])), 1],
            'an id that is a number' => [new FakeHttp(FakeHttp::answer(200, ['data' => [['id' => 7]], 'has_more' => true])), 1],
        ];

        foreach ($strange as $name => [$http, $requests]) {
            $exception = self::thrownBy(fn () => iterator_to_array($listAll($this->clientWith($http))));

            self::assertSame(ErrorCode::INVALID_RESPONSE, $exception->errorCode, $name);
            self::assertSame('The API said that there is another page, but gave no id to request it with.', $exception->getMessage(), $name);
            self::assertCount($requests, $http->requests, $name);
        }
    }

    public function test_an_empty_list_has_nothing_in_it(): void
    {
        self::assertSame([], iterator_to_array($this->clientWith(new FakeHttp(self::page([], false)))->templates->listAll()));
    }

    public function test_a_page_that_fails_says_so_where_it_is_read(): void
    {
        $read = [];

        try {
            foreach ($this->clientWith(new FakeHttp(self::page(['a'], true), FakeHttp::refusal(403, 'insufficient_permissions')))->templates->listAll() as $template) {
                $read[] = $template['id'];
            }

            self::fail('Nothing was thrown.');
        } catch (\SendOink\Exceptions\ApiException $exception) {
            self::assertSame('insufficient_permissions', $exception->errorCode);
        }

        self::assertSame(['a'], $read);
    }

    public function test_the_origin_goes_with_every_page(): void
    {
        $http = new FakeHttp(self::page(['a'], true), self::page(['b'], false));
        iterator_to_array($this->clientWith($http)->suppressions->listAll(after: 'z', origin: 'complaint'));

        self::assertSame(['/suppressions?after=z&origin=complaint', '/suppressions?after=a&origin=complaint'], self::paths($http));
    }

    public function test_what_finds_a_test_email_goes_with_every_page(): void
    {
        $since = new \DateTime('2026-12-24T10:00:00.123999-03:00');
        $http = new FakeHttp(self::page(['a'], true), self::page(['b'], true), self::page(['c'], false));

        foreach ($this->clientWith($http)->sandbox->emails->listAll('leo+a1@example.com', 'Your code', $since, 1, 'z') as $email) {
            // The caller's to change, as any DateTime is. The pages that are left are of the same list.
            $since->modify('+1 day');
        }

        $found = '/sandbox/emails?to=leo%2Ba1%40example.com&subject=Your%20code&since=2026-12-24T13%3A00%3A00.123Z&limit=1';
        self::assertSame(["{$found}&after=z", "{$found}&after=a", "{$found}&after=b"], self::paths($http));
    }

    public function test_a_time_to_look_from_is_never_later_than_it_was_and_a_text_goes_as_it_is(): void
    {
        $http = new FakeHttp(self::page([], false));
        $emails = $this->clientWith($http)->sandbox->emails;
        $newYear = new \DateTime('2026-12-31T23:59:59.999999-03:00');
        $times = [
            // An email that came in that very moment is one of those asked for.
            [$newYear, '2027-01-01T02:59:59.999Z'],
            [new \DateTimeImmutable('2026-12-24T10:00:00.999999+05:30'), '2026-12-24T04:30:00.999Z'],
            [new \DateTimeImmutable('2026-12-24T10:00:00', new \DateTimeZone('America/Sao_Paulo')), '2026-12-24T13:00:00.000Z'],
            // What is wrong with a text, the API says.
            ['2026-12-24T10:00:00.123456+02:00', '2026-12-24T10:00:00.123456+02:00'],
            ['yesterday', 'yesterday'],
        ];

        foreach ($times as [$since, $written]) {
            $emails->list(since: $since);
            $emails->listAll(since: $since)->current();

            self::assertSame(array_fill(0, 2, '/sandbox/emails?since='.rawurlencode($written)), array_slice(self::paths($http), -2));
        }

        // The caller's own stays as it was, zone and all.
        self::assertSame('2026-12-31T23:59:59.999999-03:00', $newYear->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blanks(): iterable
    {
        yield 'nothing' => [''];
        yield 'a space' => [' '];
        yield 'a tab and a line break' => ["\t\r\n"];
        yield 'spaces of other alphabets' => ["\u{a0}\u{3000}\u{2028}"];
    }

    /**
     * With no filter the list has every test email: a test whose address came out empty would read another's, and pass.
     */
    #[DataProvider('blanks')]
    public function test_a_filter_that_came_out_empty_is_refused(string $blank): void
    {
        $http = new FakeHttp(self::page(['of another test'], false));
        $emails = $this->clientWith($http)->sandbox->emails;

        foreach (['to', 'subject', 'since'] as $name) {
            // The one beside it is right.
            $given = [$name => $blank] + ['to' => 'leo@example.com'];

            foreach ([fn () => $emails->list(...$given), fn () => iterator_to_array($emails->listAll(...$given))] as $call) {
                $exception = self::thrownBy($call);

                self::assertInstanceOf(InvalidCallException::class, $exception);
                self::assertSame([ErrorCode::INVALID_REQUEST, "{$name} cannot be empty. Leave it out to list every test email."], [$exception->errorCode, $exception->getMessage()]);
            }
        }

        self::assertSame([], $http->requests);
    }

    public function test_a_filter_that_only_looks_empty_goes_as_it_is(): void
    {
        $http = new FakeHttp(self::page([], false));
        $emails = $this->clientWith($http)->sandbox->emails;
        $emails->list(to: ' leo@example.com ', subject: '0');
        // What is not text at all, the API says.
        $emails->list(subject: " \xff");
        // An id that is empty is no filter: it is where the list begins.
        $emails->list(after: '');

        self::assertSame(['/sandbox/emails?to=%20leo%40example.com%20&subject=0', '/sandbox/emails?subject=%20%FF', '/sandbox/emails?after='], self::paths($http));
    }

    public function test_a_page_is_asked_for_by_what_comes_after_it_too(): void
    {
        $http = new FakeHttp(self::page([], false));
        $client = $this->clientWith($http);
        $client->apiKeys->list(before: 'b');
        $client->suppressions->list(before: 'b');
        $client->templates->list(before: 'b');

        self::assertSame(['/api-keys?before=b', '/suppressions?before=b', '/templates?before=b'], self::paths($http));
    }

    public function test_the_parameters_are_encoded_whatever_the_servers_settings(): void
    {
        $before = ini_set('arg_separator.output', '&amp;');

        try {
            $http = new FakeHttp(self::page([], false));
            $this->clientWith($http)->suppressions->list(limit: 0, after: 'a&limit=1 é+', before: '');

            self::assertSame(['/suppressions?limit=0&after=a%26limit%3D1%20%C3%A9%2B&before='], self::paths($http));
        } finally {
            ini_set('arg_separator.output', (string) $before);
        }
    }

    /**
     * @param  list<string>  $ids
     */
    private static function page(array $ids, bool $hasMore): \SendOink\Http\Response
    {
        return FakeHttp::answer(200, ['data' => array_map(static fn (string $id): array => ['id' => $id], $ids), 'has_more' => $hasMore]);
    }

    /**
     * @return list<string>
     */
    private static function paths(FakeHttp $http): array
    {
        return array_map(static fn ($request): string => substr($request->url, strlen('https://api.sendoink.com')), $http->requests);
    }
}
