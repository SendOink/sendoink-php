<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;

/**
 * Writes what the caller gave as JSON. What JSON would lose or change in silence is refused, by its name: an object with
 * private fields becomes {}, and an email would go out without them.
 *
 * @internal
 */
final class Json
{
    /** Far past anything the API takes: what is deeper holds itself. */
    private const DEEPEST = 64;

    /**
     * A value made of nothing but texts, numbers and arrays, and an empty stdClass for an object with nothing in it.
     */
    public static function plain(#[\SensitiveParameter] mixed $value, string $path = '', int $depth = 0): mixed
    {
        $name = $path === '' ? 'What you passed' : $path;

        if ($depth > self::DEEPEST) {
            throw self::refused("{$name} is nested too deeply, or contains itself.");
        }

        return match (true) {
            is_string($value) => preg_match('//u', $value) === 1 ? $value : throw self::refused("{$name} is not valid UTF-8, the only text that JSON can hold. Convert it with mb_convert_encoding(). If it is a file, attach it with SendOink\\Attachment."),
            is_array($value) => self::each($value, $path, $depth),
            is_object($value) => self::fromObject($value, $name, $path, $depth),
            is_float($value) && ! is_finite($value) => throw self::refused("{$name} is not a finite number, so JSON cannot hold it."),
            $value === null, is_scalar($value) => $value,
            default => throw self::refused("{$name} is a value of type ".get_debug_type($value).', which JSON cannot hold. Read it first, with stream_get_contents(). If it is a file to attach, use SendOink\\Attachment.'),
        };
    }

    /**
     * @param  mixed  $plain  What plain() gave.
     */
    public static function encode(#[\SensitiveParameter] mixed $plain): string
    {
        // With another precision, which some servers set, 19.9 is written 19.899999999999999.
        $precision = ini_get('serialize_precision');
        $isChanged = $precision !== false && $precision !== '-1' && ini_set('serialize_precision', '-1') !== false;

        try {
            // Unescaped, an attachment stays as long as its base64 is, and a text in Japanese half of what it would be.
            return json_encode($plain, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } finally {
            if ($isChanged) {
                ini_set('serialize_precision', $precision);
            }
        }
    }

    /**
     * A moment as the API writes it, whatever the zone it comes in. Cut to the millisecond, and so never later than it was.
     */
    public static function time(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function each(#[\SensitiveParameter] array $values, string $path, int $depth): array
    {
        $plain = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('//u', $key) !== 1) {
                throw self::refused(($path === '' ? 'What you passed' : $path).' has a key that is not valid UTF-8.');
            }

            $plain[$key] = self::plain($value, $path === '' ? (string) $key : "{$path}.{$key}", $depth + 1);
        }

        return $plain;
    }

    private static function fromObject(#[\SensitiveParameter] object $value, string $name, string $path, int $depth): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return self::time($value);
        }

        if ($value instanceof \SplFileInfo) {
            // As a text it is its path, an upload of Laravel's or Symfony's too, and a path may pass for base64.
            throw self::refused("{$name} is a file. Attach it with SendOink\\Attachment::fromFile(\$file->getPathname(), \$filename).");
        }

        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \JsonSerializable => self::plain($value->jsonSerialize(), $path, $depth + 1),
            // Such as a view or an HtmlString of Laravel's, which are their HTML.
            $value instanceof \Stringable => self::plain((string) $value, $path, $depth + 1),
            self::isSeenWhole($value) => self::each(get_object_vars($value), $path, $depth) ?: new \stdClass,
            default => throw self::refused("{$name} is a value of type ".get_debug_type($value).', and JSON would lose what it holds. Pass an array or a string made from it.'),
        };
    }

    /**
     * Whether all that an object holds is in fields that anybody can read.
     */
    private static function isSeenWhole(#[\SensitiveParameter] object $value): bool
    {
        if ($value instanceof \stdClass) {
            return true;
        }

        if ($value instanceof \Traversable || $value instanceof \Closure || $value instanceof \UnitEnum || get_object_vars($value) === []) {
            return false;
        }

        // Up to the first of its parents, whose private fields are not among those of its children.
        for ($class = new \ReflectionClass($value); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (! $property->isPublic() && ! $property->isStatic()) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function refused(string $message): InvalidCallException
    {
        return new InvalidCallException(ErrorCode::INVALID_REQUEST, $message);
    }
}
