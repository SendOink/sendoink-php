<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\Support\Typed;
use SendOink\Tests\TestCase;

final class TypesTest extends TestCase
{
    /** One that has everything an email may have. */
    private const TEST_EMAIL = [
        'id' => self::ID,
        'from' => 'Acme <hello@acme.com>',
        'to' => ['leo@example.com'],
        'cc' => ['ana@example.com'],
        'bcc' => ['audit@example.com'],
        'reply_to' => ['support@acme.com'],
        'subject' => 'Your code',
        'status' => 'delivered',
        'tags' => [['name' => 'kind', 'value' => 'code']],
        'template_id' => self::ID,
        'created_at' => '2026-12-24T19:00:00Z',
        'scheduled_at' => '2026-12-24T20:00:00Z',
        'sent_at' => '2026-12-24T20:00:00Z',
        'test' => true,
        'text' => 'Your code is 482913.',
        'html' => '<p>Your code is 482913.</p>',
        'is_truncated' => false,
        'attachments' => [['index' => 0, 'filename' => 'terms.pdf', 'content_type' => 'application/pdf', 'size_bytes' => 48213, 'content_id' => null, 'inline' => false]],
        'events' => [['type' => 'sent', 'occurred_at' => '2026-12-24T20:00:00Z']],
    ];

    /** And what one may do without. */
    private const LEAST = [
        'cc' => [], 'bcc' => [], 'reply_to' => [], 'tags' => [], 'attachments' => [], 'events' => [],
        'template_id' => null, 'scheduled_at' => null, 'sent_at' => null, 'text' => null, 'html' => null,
    ];

    public function test_phpstan_refuses_each_line_that_is_wrong_and_no_other(): void
    {
        $root = dirname(__DIR__, 2);
        $file = "{$root}/tests/Types/Bad.php";
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=1G', "{$root}/vendor/phpstan/phpstan/phpstan", 'analyse', '--configuration', "{$root}/phpstan.neon", '--error-format=json', '--no-progress', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);
        $written = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        $found = json_decode($written, true);
        self::assertIsArray($found, $written);
        self::assertSame([], $found['errors']);
        self::assertCount(1, $found['files'], $written);

        $wrong = array_keys(array_filter((array) file($file), static fn (string|bool $line): bool => str_contains((string) $line, '// refused: ')));

        self::assertGreaterThan(20, count($wrong));
        self::assertSame(array_map(static fn (int $line): int => $line + 1, $wrong), array_values(array_unique(array_column(reset($found['files'])['messages'], 'line'))));
    }

    /**
     * What becomes of the answer above, and where it is no longer what its type says.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function answers(): iterable
    {
        yield 'nothing' => [[], []];
        yield 'all that may be empty is' => [self::LEAST, []];
        yield 'a field that the type does not have' => [['is_new' => true], ['answer.is_new is not declared']];
        yield 'a field less' => [['text' => 'left out'], ['answer.text is missing']];
        yield 'a null where there is none' => [['subject' => null], ['answer.subject is null']];
        yield 'a number for a text' => [['html' => 1], ['answer.html is 1']];
        yield 'a word that the type does not know' => [['status' => 'lost'], ['answer.status is "lost"']];
        yield 'a false that is always true' => [['test' => false], ['answer.test is false']];
        yield 'a text for a list' => [['to' => 'leo@example.com'], ['answer.to is no list']];
        yield 'an object for a list' => [['to' => ['a' => 'leo@example.com']], ['answer.to is no list']];
        yield 'a list for an object' => [['tags' => [['name' => 'kind', 'value' => 'code'], 'code']], ['answer.tags[1] is no object']];
        yield 'two things in the same' => [['events' => [['type' => 'read']]], ['answer.events[0].type is "read"', 'answer.events[0].occurred_at is missing']];
    }

    /**
     * The live tests compare what the API answers with the types that the methods declare. This is how they would notice.
     *
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $differences
     */
    #[DataProvider('answers')]
    public function test_an_answer_that_is_not_what_its_type_says_is_noticed(array $changes, array $differences): void
    {
        $answer = array_filter([...self::TEST_EMAIL, ...$changes], static fn (mixed $value): bool => $value !== 'left out');
        $emails = (new Typed($this->clientWith(new FakeHttp(FakeHttp::answer(200, $answer)))))->sandbox->emails;

        self::assertSame($differences, self::noticed(fn () => $emails->get(self::ID)));
    }

    public function test_so_is_one_among_the_items_of_every_page(): void
    {
        // Lists have all but what is in an email.
        $email = array_diff_key(self::TEST_EMAIL, array_flip(['text', 'html', 'is_truncated', 'attachments', 'events']));
        $listed = fn (array ...$items): array => self::noticed(fn () => iterator_to_array(
            (new Typed($this->clientWith(new FakeHttp(FakeHttp::answer(200, ['data' => $items, 'has_more' => false])))))->sandbox->emails->listAll(),
        ));

        self::assertSame([], $listed($email, array_intersect_key(self::LEAST, $email) + $email));
        self::assertSame(['answer.status is "lost"', 'answer.test is false'], $listed($email, ['status' => 'lost', 'test' => false] + $email));
    }

    public function test_a_field_that_may_be_left_out_is_compared_when_it_is_there(): void
    {
        $sent = fn (array $more): array => self::noticed(
            fn () => (new Typed($this->clientWith(new FakeHttp(FakeHttp::answer(200, ['id' => self::ID] + $more)))))->emails->send(self::EMAIL),
        );

        self::assertSame([], $sent([]));
        self::assertSame([], $sent(['scheduled_at' => '2026-12-24T20:00:00Z']));
        self::assertSame(['answer.scheduled_at is null'], $sent(['scheduled_at' => null]));
    }

    /**
     * @return list<string>
     */
    private static function noticed(\Closure $call): array
    {
        try {
            $call();
        } catch (ExpectationFailedException $exception) {
            return (array) $exception->getComparisonFailure()?->getActual();
        }

        return [];
    }
}
