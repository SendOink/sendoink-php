<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * One request to the API, as an HttpClient is to send it.
 */
final class Request
{
    private readonly \SensitiveParameterValue $headers;

    /**
     * @param  array<string, string>  $headers
     * @param  ?string  $body  JSON, or null for none.
     * @param  float  $timeout  The seconds it may take, its answer included.
     * @param  bool  $isRepeatable  Whether the API doing it twice is the same as doing it once. Some HTTP clients send a
     *                              request again by themselves when a connection they kept turns out to be closed, cURL among
     *                              them: with false here, they must not.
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
     * The headers by their names, your API key among them: write them nowhere. No dump of this object shows them.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        /** @var array<string, string> */
        return $this->headers->getValue();
    }
}
