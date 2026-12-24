<?php

declare(strict_types=1);

namespace SendOink\Http;

/**
 * The response to a request.
 */
final class Response
{
    /** @var array<string, string> */
    private readonly array $headers;

    /**
     * @param  array<array-key, string|array<array-key, string>>  $headers  By name, in any case. One that came more than
     *                                                                      once is a list.
     */
    public function __construct(public readonly int $status, array $headers, public readonly string $body)
    {
        $byName = [];

        foreach ($headers as $name => $value) {
            $byName[strtolower((string) $name)] = implode(', ', (array) $value);
        }

        $this->headers = $byName;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
