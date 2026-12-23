<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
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
        ];

        foreach ($strange as $name => [$http, $requests]) {
            $exception = self::thrownBy(fn () => iterator_to_array($listAll($this->clientWith($http))));

            self::assertSame(ErrorCode::INVALID_RESPONSE, $exception->errorCode, $name);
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
