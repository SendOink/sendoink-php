<?php

declare(strict_types=1);

namespace SendOink;

use SendOink\Exceptions\InvalidCallException;
use SendOink\Http\CurlClient;
use SendOink\Http\HttpClient;
use SendOink\Internal\Transport;
use SendOink\Resources\ApiKeys;
use SendOink\Resources\Domains;
use SendOink\Resources\Emails;
use SendOink\Resources\Inboxes;
use SendOink\Resources\Sandbox;
use SendOink\Resources\Suppressions;
use SendOink\Resources\Templates;
use SendOink\Resources\Webhooks;

/**
 * A client of SendOink's API. Make one with your API key, or without it to read `SENDOINK_API_KEY`, and keep it: it reuses
 * its connection from one call to the next, even in a worker that runs for days or forks.
 */
final class SendOink
{
    public const VERSION = '0.2.0';

    /** The most seconds a try may have. Past it, somebody wrote milliseconds. */
    private const LONGEST_TIMEOUT = 600;

    private const MOST_RETRIES = 10;

    public readonly Emails $emails;

    public readonly Domains $domains;

    public readonly ApiKeys $apiKeys;

    public readonly Webhooks $webhooks;

    public readonly Suppressions $suppressions;

    public readonly Templates $templates;

    public readonly Inboxes $inboxes;

    public readonly Sandbox $sandbox;

    private readonly Transport $transport;

    /**
     * @param  ?string  $apiKey  Read from `SENDOINK_API_KEY` when null.
     * @param  string  $baseUrl  The address of the API.
     * @param  float  $timeout  How long each try may take, in seconds, its response included.
     * @param  int  $maxRetries  How many times to try again, from 0 to 10.
     * @param  ?HttpClient  $httpClient  One of your own, for a proxy or for tests. cURL when null.
     *
     * @throws InvalidCallException
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        string $baseUrl = 'https://api.sendoink.com',
        float $timeout = 30,
        int $maxRetries = 2,
        ?HttpClient $httpClient = null,
    ) {
        $this->transport = new Transport(
            new \SensitiveParameterValue(self::keyOf($apiKey ?? self::keyInTheEnvironment())),
            self::baseUrlOf($baseUrl),
            self::timeoutOf($timeout),
            self::maxRetriesOf($maxRetries),
            $httpClient ?? new CurlClient,
        );

        $this->emails = new Emails($this->transport);
        $this->domains = new Domains($this->transport);
        $this->apiKeys = new ApiKeys($this->transport);
        $this->webhooks = new Webhooks($this->transport);
        $this->suppressions = new Suppressions($this->transport);
        $this->templates = new Templates($this->transport);
        $this->inboxes = new Inboxes($this->transport);
        $this->sandbox = new Sandbox($this->transport);
    }

    /**
     * Returns a new client with another `timeout` or `maxRetries`, on the same connection. The original does not change. For
     * one call alone: `$sendoink->with(timeout: 5)->emails->send($email)`.
     *
     * @throws InvalidCallException
     */
    public function with(?float $timeout = null, ?int $maxRetries = null): self
    {
        return new self(
            $this->transport->key(),
            $this->transport->baseUrl,
            $timeout ?? $this->transport->timeout,
            $maxRetries ?? $this->transport->maxRetries,
            $this->transport->http,
        );
    }

    /**
     * Always throws: a serialized client would take your API key along, to a queue, a cache or a session.
     */
    public function __serialize(): never
    {
        throw self::misconfigured('A SendOink client holds your API key, so it cannot be serialized. Create it where you use it: in the handle() method of a job, not in its constructor.');
    }

    private static function keyInTheEnvironment(): string
    {
        // Frameworks that read a .env file may leave it in one of them alone.
        foreach ([$_ENV['SENDOINK_API_KEY'] ?? null, $_SERVER['SENDOINK_API_KEY'] ?? null, getenv('SENDOINK_API_KEY')] as $key) {
            if (is_string($key) && $key !== '') {
                return $key;
            }
        }

        return '';
    }

    /**
     * The key, without the spaces and the line break that come with a file or a paste. No message repeats it.
     */
    private static function keyOf(#[\SensitiveParameter] string $apiKey): string
    {
        $key = trim($apiKey);

        if ($key === '') {
            throw self::misconfigured('There is no API key. Pass it to new SendOink(), or set SENDOINK_API_KEY. Keys are made in the dashboard: a live one under API keys, a test one under Sandbox.');
        }

        // With a line break in it, it would write headers of its own.
        if (preg_match('/\A[\x21-\x7e]+\z/', $key) !== 1) {
            throw self::misconfigured('The API key has a character no key has. Copy it again: it starts with oink_.');
        }

        return $key;
    }

    /**
     * The address without a slash at its end. HTTPS, or the key would travel in the open; HTTP for this computer alone.
     */
    private static function baseUrlOf(string $address): string
    {
        $path = '(?::\d{1,5})?(?:/[\x21\x22\x24-\x3e\x40-\x5b\x5d-\x7e]*)?';

        if (preg_match('~\Ahttps://(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])'.$path.'\z~i', $address) !== 1 && preg_match('~\Ahttp://(?:(?:[a-z0-9_-]+\.)*localhost|127(?:\.\d{1,3}){3}|\[::1\])'.$path.'\z~i', $address) !== 1) {
            throw self::misconfigured('baseUrl must be an https:// address, such as https://api.sendoink.com, without a user, a question mark or a hash. Only an address of this computer may use http://: over a network, anybody on the way could read your key.');
        }

        return rtrim($address, '/');
    }

    private static function timeoutOf(float $seconds): float
    {
        return $seconds >= 0.001 && $seconds <= self::LONGEST_TIMEOUT ? $seconds : throw self::misconfigured('timeout must be a number of seconds, more than 0 and up to '.self::LONGEST_TIMEOUT.'.');
    }

    private static function maxRetriesOf(int $retries): int
    {
        return $retries >= 0 && $retries <= self::MOST_RETRIES ? $retries : throw self::misconfigured('maxRetries must be a whole number from 0 to '.self::MOST_RETRIES.'.');
    }

    private static function misconfigured(string $message): InvalidCallException
    {
        return new InvalidCallException(ErrorCode::INVALID_CONFIGURATION, $message);
    }
}
