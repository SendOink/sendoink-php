<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * A request to the API, for an `HttpClient` to send.
 */
final class Request
{
    private readonly \SensitiveParameterValue $headers;

    /**
     * @param  array<string, string>  $headers
     * @param  ?string  $body  JSON, or null for none.
     * @param  float  $timeout  How long it may take, in seconds, its response included.
     * @param  bool  $isRepeatable  Whether it is safe to run twice. Some HTTP clients, cURL among them, send a request again
     *                              by themselves when a connection that they reused turns out to be closed. If this is
     *                              `false`, they must not.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] public readonly ?string $body,
        public readonly float $timeout,
        public readonly bool $isRepeatable,
    ) {
        $this->headers = new \SensitiveParameterValue($headers);
    }

    /**
     * The headers by name, your API key among them: never log them. No dump of this object shows them.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        /** @var array<string, string> */
        return $this->headers->getValue();
    }
}
