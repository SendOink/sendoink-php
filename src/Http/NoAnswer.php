<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * What an `HttpClient` throws if no complete response came. The code that called the library gets a `TransportException`
 * made from it.
 */
final class NoAnswer extends \RuntimeException
{
    /**
     * @param  string  $reason  What went wrong, in a few words. Unless `$tookTooLong` is `true`, it becomes part of the
     *                          exception's message, and only the API key is taken out of it.
     * @param  bool  $tookTooLong  Whether the request ran out of time.
     * @param  bool  $neverLeft  Whether not one byte of the request was sent, so the API cannot have done it. Say `true`
     *                           only if you are certain: the library then tries again even a call that is not safe to run
     *                           twice.
     */
    public function __construct(string $reason, public readonly bool $tookTooLong = false, public readonly bool $neverLeft = false)
    {
        parent::__construct($reason);
    }
}
