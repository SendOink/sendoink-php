<?php

declare(strict_types=1);

namespace SendOink\Tests;

use SendOink\Exceptions\SendOinkException;
use SendOink\Http\HttpClient;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\FakeApi;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** Made up, in the shape of a real one. */
    protected const KEY = 'oink_live_7Hk2mQ9xWz4RtLp8Nv3Bc6Yd1Fg5Js0AeUiQwE';

    protected const ID = '019b4f0a-7c1e-7d3a-9f52-3b8e6a4c2d10';

    protected const EMAIL = ['from' => 'Acme <hello@acme.com>', 'to' => 'leo@example.com', 'subject' => 'Your receipt', 'html' => '<p>Thank you.</p>'];

    protected const ACCEPTED = ['body' => '{"id":"'.self::ID.'"}'];

    protected function setUp(): void
    {
        Clock::reset();
    }

    protected function api(): FakeApi
    {
        return FakeApi::shared();
    }

    /**
     * A client of the server of the tests, which gives these answers.
     *
     * @param  array{do?: string, status?: int, headers?: array<string, string|list<string>>, body?: string}  ...$answers
     */
    protected function clientOf(array ...$answers): SendOink
    {
        return new SendOink(self::KEY, $this->api()->plays(...$answers), timeout: 10);
    }

    protected function clientWith(HttpClient $http, int $maxRetries = 2): SendOink
    {
        return new SendOink(self::KEY, httpClient: $http, maxRetries: $maxRetries);
    }

    /**
     * What a call throws.
     */
    protected static function thrownBy(\Closure $call): SendOinkException
    {
        try {
            $call();
        } catch (SendOinkException $exception) {
            return $exception;
        }

        self::fail('Nothing was thrown.');
    }
}
