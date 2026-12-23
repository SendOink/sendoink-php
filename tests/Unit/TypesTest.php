<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use SendOink\Tests\TestCase;

final class TypesTest extends TestCase
{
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
}
