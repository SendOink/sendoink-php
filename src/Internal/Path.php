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
     * A path with each value in it encoded, so that an id can only be an id. Two are refused, since they would lead to
     * something else all the same: `..`, which is still `..` once it is encoded (deleting the message ".." of an inbox would
     * delete the inbox), and one with a slash, which the API decodes before it looks for the route (the email
     * "<id>/attachments/0" would be whatever a stranger wrote in that file).
     *
     * @param  string  $pattern  With %s where each value goes.
     * @param  string|int  ...$values  Ids, and the index of an attachment, which is a number.
     */
    public static function to(string $pattern, string|int ...$values): string
    {
        return sprintf($pattern, ...array_map(self::segment(...), $values));
    }

    /**
     * A path with an email address in it, or an id. An address may have a slash, and the API takes one in this place.
     *
     * @param  string  $pattern  With %s where it goes.
     */
    public static function withEmailOrId(string $pattern, string $emailOrId): string
    {
        return sprintf($pattern, self::encoded($emailOrId));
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
        if (is_int($value)) {
            return $value >= 0 ? (string) $value : throw self::refused('an index, 0 or more', $value);
        }

        return str_contains($value, '/') ? throw self::refused('an id', $value) : self::encoded($value);
    }

    private static function encoded(string $value): string
    {
        return in_array($value, ['', '.', '..'], true) ? throw self::refused('an id', $value) : rawurlencode($value);
    }

    private static function refused(string $expected, string|int $value): InvalidCallException
    {
        return new InvalidCallException(ErrorCode::INVALID_REQUEST, "Expected {$expected}, but got \"{$value}\".");
    }
}
