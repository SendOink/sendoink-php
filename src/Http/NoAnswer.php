<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * What an HttpClient throws when no whole answer came. Whoever calls the library gets a TransportException made from it.
 */
final class NoAnswer extends \RuntimeException
{
    /**
     * @param  string  $reason  In a few words, for a person to read. The API key is taken out of it, and nothing else.
     * @param  bool  $tookTooLong  Whether the time of the request ran out.
     * @param  bool  $neverLeft  Whether not one byte of the request was sent, so that it cannot have been done. Only when it
     *                           is certain: a call that would do more when done twice is then tried again.
     */
    public function __construct(string $reason, public readonly bool $tookTooLong = false, public readonly bool $neverLeft = false)
    {
        parent::__construct($reason);
    }
}
