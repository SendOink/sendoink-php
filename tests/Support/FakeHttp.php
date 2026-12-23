<?php

declare(strict_types=1);

namespace SendOink\Tests\Support;

use SendOink\Http\HttpClient;
use SendOink\Http\Request;
use SendOink\Http\Response;

/**
 * An HttpClient with the answers written down, for what does not depend on the wire. The last one is given for ever.
 */
final class FakeHttp implements HttpClient
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<float> How long the library had slept when each request came. */
    public array $times = [];

    /** @var list<Response|\Throwable|\Closure(Request): Response> */
    private array $answers;

    public function __construct(Response|\Throwable|\Closure ...$answers)
    {
        $this->answers = array_values($answers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function answer(int $status, mixed $body = null, array $headers = []): Response
    {
        return new Response($status, $headers, is_string($body) ? $body : (string) json_encode($body));
    }

    public static function refusal(int $status, string $code, ?int $retryAfter = null): Response
    {
        return self::answer($status, ['error' => ['code' => $code, 'message' => 'A reason.']], $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter]);
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $this->times[] = Clock::$slept;
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return match (true) {
            $answer instanceof \Throwable => throw $answer,
            $answer instanceof \Closure => $answer($request),
            default => $answer,
        };
    }
}
