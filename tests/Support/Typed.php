<?php

declare(strict_types=1);

namespace SendOink\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A client, or a part of one, whose every answer is compared with the type that its method declares. An editor and PHPStan
 * know nothing else of an answer, and never see one.
 */
final class Typed
{
    /** @var array<string, string> The types of the library, by their names. */
    private static array $types = [];

    public function __construct(private readonly object $part) {}

    public function __get(string $name): self
    {
        return new self($this->part->{$name});
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $answer = $this->part->{$name}(...$arguments);
        preg_match('/@return (\\\\Generator<int, )?(.+?)(?(1), void, void>)$/m', (string) (new \ReflectionMethod($this->part, $name))->getDocComment(), $declared);

        return match (true) {
            is_string($answer) => $answer,
            $answer instanceof \Generator => self::each($answer, $declared[2]),
            default => self::compared($answer, $declared[2]),
        };
    }

    private static function each(\Generator $answers, string $type): \Generator
    {
        foreach ($answers as $place => $answer) {
            yield $place => self::compared($answer, $type);
        }
    }

    private static function compared(mixed $answer, string $type): mixed
    {
        Assert::assertSame([], self::differences($answer, $type), $type);

        return $answer;
    }

    /**
     * Where an answer is not what its type says: a field too many or too few, or something else in one.
     *
     * @return list<string>
     */
    private static function differences(mixed $value, string $type, string $place = 'answer'): array
    {
        // Of the types that it may be, the nearest.
        $tries = array_map(static fn (string $one): array => self::from($value, $one, $place), self::split($type, '|'));
        usort($tries, static fn (array $one, array $other): int => count($one) <=> count($other));

        return $tries[0];
    }

    /**
     * @return list<string>
     */
    private static function from(mixed $value, string $type, string $place): array
    {
        if ($type[0] === '?') {
            return $value === null ? [] : self::differences($value, substr($type, 1), $place);
        }

        if ($type[0] === "'" || in_array($type, ['string', 'int', 'float', 'bool', 'true', 'null'], true)) {
            $isIt = in_array($type, [get_debug_type($value), is_string($value) ? "'{$value}'" : json_encode($value)], true);

            return $isIt ? [] : [$place.' is '.json_encode($value)];
        }

        if (preg_match('/\Alist<(.+)>\z/', $type, $of) === 1) {
            $found = is_array($value) && array_is_list($value) ? [] : ["{$place} is no list"];

            foreach ($found === [] ? $value : [] as $index => $item) {
                array_push($found, ...self::differences($item, $of[1], "{$place}[{$index}]"));
            }

            return $found;
        }

        if (preg_match('/\Aarray\{(.+)\}\z/', $type, $shape) === 1) {
            return is_array($value) ? self::fields($value, self::split($shape[1], ','), $place) : ["{$place} is no object"];
        }

        return self::differences($value, self::types()[$type], $place);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $fields
     * @return list<string>
     */
    private static function fields(array $value, array $fields, string $place): array
    {
        $found = [];

        foreach ($fields as $field) {
            [$name, $type] = explode(': ', trim($field), 2);
            $needed = rtrim($name, '?');

            if (array_key_exists($needed, $value)) {
                array_push($found, ...self::differences($value[$needed], $type, "{$place}.{$needed}"));
                unset($value[$needed]);
            } elseif ($needed === $name) {
                $found[] = "{$place}.{$name} is missing";
            }
        }

        return [...$found, ...array_map(static fn (int|string $name): string => "{$place}.{$name} is not declared", array_keys($value))];
    }

    /**
     * @return array<string, string>
     */
    private static function types(): array
    {
        if (self::$types === []) {
            foreach ((array) glob(dirname(__DIR__, 2).'/src/Resources/*.php') as $file) {
                preg_match_all('/@phpstan-type (\w+) (array\{\R(?: \*     .+\R)+ \* \}|.+)/', (string) file_get_contents((string) $file), $found);
                // On one line, and with no comma after the last field.
                self::$types += array_combine($found[1], (array) preg_replace(['/\R \* */', '/, \}\z/'], [' ', '}'], $found[2]));
            }
        }

        return self::$types;
    }

    /**
     * The parts of a type, and not those of the types in it.
     *
     * @return list<string>
     */
    private static function split(string $type, string $separator): array
    {
        preg_match_all("/(?:'[^']*'|(\{(?:[^{}]|(?1))*\})|(<(?:[^<>]|(?2))*>)|[^'{}<>{$separator}])+/", $type, $parts);

        return $parts[0];
    }
}
