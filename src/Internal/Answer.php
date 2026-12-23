<?php

declare(strict_types=1);

namespace SendOink\Internal;

/**
 * What an answer has to have in it to be one of the API's.
 *
 * @internal
 */
enum Answer
{
    /** An `id`. */
    case Item;

    /** A list in `data`. */
    case Items;

    /** A list in `data`, and in `has_more` whether there is another page. Without it, the rest would be lost in silence. */
    case Page;

    /** Any object. */
    case Object;

    /**
     * Whether a decoded answer is one. A list has the fields 0, 1, 2 for PHP, and none by these names.
     *
     * @phpstan-assert-if-true array<string, mixed> $answer
     */
    public function isIn(mixed $answer): bool
    {
        return is_array($answer) && match ($this) {
            self::Item => is_string($answer['id'] ?? null),
            self::Items, self::Page => is_array($answer['data'] ?? null) && array_is_list($answer['data']) && ($this === self::Items || is_bool($answer['has_more'] ?? null)),
            self::Object => $answer !== [] && ! array_is_list($answer),
        };
    }
}
