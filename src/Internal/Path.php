<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;

/**
 * The addresses of the requests, past the one of the API.
 *
 * @internal
 */
final class Path
{
    /**
     * A path with each value in it encoded, so that an id can only be an id. `..` is refused: encoded it is still `..`, and
     * the address would lead to something else (deleting the message ".." of an inbox would delete the inbox).
     *
     * @param  string  $pattern  With %s where each value goes.
     */
    public static function to(string $pattern, string|int ...$values): string
    {
        return sprintf($pattern, ...array_map(self::segment(...), $values));
    }

    /**
     * A path with the parameters of a list that were given a value.
     *
     * @param  array<string, \DateTimeInterface|string|int|null>  $parameters
     */
    public static function withQuery(string $path, array $parameters): string
    {
        $parameters = array_map(static fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? Json::time($value) : $value, $parameters);

        // Both said, since a server's settings may have another separator.
        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);

        return $query === '' ? $path : "{$path}?{$query}";
    }

    private static function segment(string|int $value): string
    {
        if (is_int($value) ? $value < 0 : in_array($value, ['', '.', '..'], true)) {
            throw new InvalidCallException(ErrorCode::INVALID_REQUEST, "Expected an id, and got \"{$value}\".");
        }

        return rawurlencode((string) $value);
    }
}
