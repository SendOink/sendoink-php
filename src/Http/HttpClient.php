<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * How the library's requests leave. cURL does it unless you give `new SendOink()` one of yours: for tests, or to go through
 * an HTTP client you have already.
 *
 * One of yours keeps to three things. It follows no redirect: the request carries your API key. It checks the certificate of
 * whoever answers. And it repeats nothing by itself, unless the request says that it is harmless.
 */
interface HttpClient
{
    /**
     * Sends a request once, and gives whatever was answered, whatever its status.
     *
     * @throws NoAnswer when no whole answer came. Only this is taken for a failure to try again after: anything else you
     *                  throw goes through to whoever called, as it is.
     */
    public function send(Request $request): Response;
}
