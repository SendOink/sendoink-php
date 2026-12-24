<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * What sends the library's requests: cURL, unless you pass one of your own to `new SendOink()`, for a proxy or for tests.
 *
 * One of your own has three rules to follow. It never follows a redirect, because the request carries your API key. It
 * always checks the server's certificate. And it never sends a request again by itself, unless the request `isRepeatable`.
 */
interface HttpClient
{
    /**
     * Sends a request once, and returns the response, whatever its status.
     *
     * @throws NoAnswer if no complete response came. After this one, the library tries again where that is safe. Any other
     *                  exception goes straight to the code that called the library.
     */
    public function send(Request $request): Response;
}
