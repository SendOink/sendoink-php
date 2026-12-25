<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\TransportException;

/**
 * @internal
 */
final class Pages
{
    /**
     * Every item of every page, asking for a page only once the one before it was read.
     *
     * @param  ?string  $after  Where to start.
     * @param  \Closure(?string): array{data: list<array{id: string}>, has_more: bool}  $read  Reads the page after an id.
     * @return \Generator<int, array{id: string}, void, void>
     */
    public static function every(?string $after, \Closure $read): \Generator
    {
        do {
            $page = $read($after);

            // One by one, for the keys to go on counting: with `yield from` each page starts at 0 again, and
            // iterator_to_array() keeps the last page alone.
            foreach ($page['data'] as $item) {
                yield $item;
            }

            $last = $page['data'][array_key_last($page['data']) ?? 0]['id'] ?? null;

            // Without a new place to go on from, it would ask for the same page for ever.
            if ($page['has_more'] && (! is_string($last) || $last === $after)) {
                throw new TransportException(ErrorCode::INVALID_RESPONSE, 'The API said that there is another page, but gave no id to request it with.');
            }

            $after = $last;
        } while ($page['has_more']);
    }
}
