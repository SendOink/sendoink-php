<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SendOink\ErrorCode;
use SendOink\Exceptions\ApiException;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Exceptions\TransportException;
use SendOink\Http\NoAnswer;
use SendOink\SendOink;
use SendOink\Tests\Support\Clock;
use SendOink\Tests\Support\FakeHttp;
use SendOink\Tests\TestCase;

/**
 * What an exception says, whatever was answered.
 */
final class ErrorsTest extends TestCase
{
    public function test_a_refusal_says_what_the_api_said(): void
    {
        $exception = self::thrownBy(fn () => $this->clientOf(['status' => 422, 'headers' => ['Content-Type' => 'application/json'], 'body' => (string) json_encode([
            'error' => ['code' => 'validation_error', 'message' => 'The to field is required.', 'fields' => ['to' => ['The to field is required.', 'Write one.'], 'attachments.0.filename' => ['Too long.']]],
            'name' => 'validation_error', 'message' => 'The to field is required.', 'statusCode' => 422,
        ])])->emails->send(self::EMAIL, 'order-1042'));

        self::assertInstanceOf(ApiException::class, $exception);
        self::assertSame(ErrorCode::VALIDATION_ERROR, $exception->errorCode);
        self::assertSame('The to field is required.', $exception->getMessage());
        self::assertSame(422, $exception->status);
        self::assertSame(422, $exception->getCode());
        self::assertSame(['to' => ['The to field is required.', 'Write one.'], 'attachments.0.filename' => ['Too long.']], $exception->fields);
        self::assertSame('order-1042', $exception->idempotencyKey);
        self::assertNull($exception->retryAfter);
        self::assertFalse($exception->outcomeUnknown);
        self::assertNull($exception->getPrevious());
    }

    /**
     * Answers that something on the way wrote, or somebody hostile.
     *
     * @return iterable<string, array{int, string}>
     */
    public static function strangeRefusals(): iterable
    {
        yield 'nothing' => [502, ''];
        yield 'a page' => [502, '<html><h1>502 Bad Gateway</h1></html>'];
        yield 'a text' => [404, '"not found"'];
        yield 'a number' => [404, '404'];
        yield 'null' => [500, 'null'];
        yield 'a list' => [400, '[{"error":1}]'];
        yield 'an error that is a text' => [400, '{"error":"no"}'];
        yield 'an error with nothing in it' => [400, '{"error":{}}'];
        yield 'an error that is a list' => [400, '{"error":[1,2]}'];
        yield 'a code that is a number' => [400, '{"error":{"code":42,"message":7}}'];
        yield 'a code that is a text for people' => [400, '{"error":{"code":"Not <b>good</b>","message":""}}'];
        yield 'a code with a line break' => [400, '{"error":{"code":"not_found\n","message":null}}'];
        yield 'a code that never ends' => [400, '{"error":{"code":"'.str_repeat('a', 65).'","message":[]}}'];
        yield 'nested past any reading' => [400, str_repeat('[', 5000).str_repeat(']', 5000)];
        yield 'bytes' => [500, "\xff\xfe\x00"];
    }

    #[DataProvider('strangeRefusals')]
    public function test_a_refusal_that_is_not_the_apis_says_its_status_and_repeats_none_of_it(int $status, string $body): void
    {
        $exception = self::thrownBy(fn () => $this->clientOf(['status' => $status, 'body' => $body])->with(maxRetries: 0)->emails->get(self::ID));

        self::assertInstanceOf(ApiException::class, $exception);
        self::assertSame(ErrorCode::HTTP_ERROR, $exception->errorCode);
        self::assertSame("The API returned status {$status} without an error message.", $exception->getMessage());
        self::assertSame($status, $exception->status);
        self::assertSame([], $exception->fields);
    }

    public function test_fields_in_any_shape_are_read_as_lists_of_texts(): void
    {
        $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(422, '{"error":{"code":"validation_error","message":"No.","fields":{"to":["a",{"b":1},2],"cc":"text","7":{"x":"y"}}}}')))->emails->send(self::EMAIL));

        self::assertSame(['to' => ['a', '{"b":1}', '2'], 7 => ['y']], $exception->fields);

        $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(422, '{"error":{"code":"validation_error","message":"No.","fields":"to"}}')))->emails->send(self::EMAIL));

        self::assertSame([], $exception->fields);
    }

    /**
     * @return iterable<string, array{string, ?int}>
     */
    public static function retryAfters(): iterable
    {
        yield 'seconds' => ['7', 7];
        yield 'none to wait' => ['0', 0];
        yield 'a date ahead' => ['Wed, 23 Dec 2026 12:01:30 GMT', 90];
        yield 'a date gone by' => ['Wed, 23 Dec 2026 11:00:00 GMT', 0];
        yield 'less than none' => ['-1', null];
        yield 'a fraction' => ['1.5', null];
        yield 'words that strtotime() would take' => ['tomorrow', null];
        yield 'nothing' => ['', null];
        yield 'two of them' => ['7, 9', null];
        yield 'more than a number holds' => ['99999999999999999999', null];
        yield 'a date of another zone' => ['Wed, 23 Dec 2026 12:01:30 +0300', null];
        yield 'a line of its own' => ["7\n", null];
    }

    #[DataProvider('retryAfters')]
    public function test_the_wait_is_a_number_of_seconds_or_nothing(string $header, ?int $seconds): void
    {
        Clock::$time = (int) strtotime('2026-12-23T12:00:00Z');
        $http = new FakeHttp(FakeHttp::answer(422, ['error' => ['code' => 'x', 'message' => 'x']], ['RETRY-AFTER' => $header]));

        self::assertSame($seconds, self::thrownBy(fn () => $this->clientWith($http)->emails->get(self::ID))->retryAfter);
    }

    public function test_the_key_is_taken_out_of_whatever_repeats_it(): void
    {
        $said = 'No such key: '.self::KEY.'.';

        $refused = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::answer(401, ['error' => ['code' => 'invalid_api_key', 'message' => $said, 'fields' => [self::KEY => [$said, [self::KEY]]]]])))->emails->send(self::EMAIL));
        $lost = self::thrownBy(fn () => $this->clientWith(new FakeHttp(new NoAnswer($said)))->emails->send(self::EMAIL));

        self::assertSame('No such key: [redacted].', $refused->getMessage());
        self::assertSame(['[redacted]' => ['No such key: [redacted].', '["[redacted]"]']], $refused->fields);
        self::assertSame('Could not reach the API, or the connection was cut: No such key: [redacted].', $lost->getMessage());
    }

    public function test_a_failure_with_nothing_to_say_says_so(): void
    {
        $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(new NoAnswer('')))->emails->get(self::ID));

        self::assertSame('Could not reach the API, or the connection was cut: no reason given.', $exception->getMessage());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAnswers(): iterable
    {
        yield 'nothing' => [''];
        yield 'a page' => ['<!doctype html>'];
        yield 'null' => ['null'];
        yield 'a list' => ['[]'];
        yield 'a list with an id in it' => ['[{"id":"x"}]'];
        yield 'no id' => ['{"data":{}}'];
        yield 'an id that is a number' => ['{"id":7}'];
        yield 'an id that is null' => ['{"id":null}'];
    }

    #[DataProvider('notAnswers')]
    public function test_an_answer_that_is_not_the_apis_is_never_taken_for_one(string $body): void
    {
        $exception = self::thrownBy(fn () => $this->clientOf(['body' => $body])->with(maxRetries: 0)->emails->send(self::EMAIL));

        self::assertInstanceOf(TransportException::class, $exception);
        self::assertSame(ErrorCode::INVALID_RESPONSE, $exception->errorCode);
        self::assertSame('The response (status 200) does not come from the SendOink API. Check baseUrl, and any proxy in between.', $exception->getMessage());
        self::assertSame(200, $exception->status);
        self::assertTrue($exception->outcomeUnknown);
    }

    public function test_lists_and_objects_are_looked_at_too(): void
    {
        foreach (['{"id":"x"}', '{"data":null}', '{"data":{"0":{"id":"x"},"2":{}}}', '{"data":"x"}'] as $body) {
            foreach ([fn ($s) => $s->domains->list(), fn ($s) => $s->emails->batch([self::EMAIL]), fn ($s) => $s->templates->list()] as $call) {
                self::assertSame(ErrorCode::INVALID_RESPONSE, self::thrownBy(fn () => $call($this->clientWith(new FakeHttp(FakeHttp::answer(200, $body)), 0)))->errorCode, $body);
            }
        }

        // Taken for the last page, one that does not say if there is another would lose the rest.
        foreach (['{"data":[]}', '{"data":[],"has_more":null}', '{"data":[],"has_more":1}'] as $body) {
            foreach ([fn ($s) => $s->templates->list(), fn ($s) => $s->apiKeys->list(), fn ($s) => $s->suppressions->list(), fn ($s) => $s->inboxes->messages->list(self::ID), fn ($s) => $s->sandbox->emails->list()] as $call) {
                self::assertSame(ErrorCode::INVALID_RESPONSE, self::thrownBy(fn () => $call($this->clientWith(new FakeHttp(FakeHttp::answer(200, $body)), 0)))->errorCode, $body);
            }
        }

        foreach (['[]', '{}', '[1]', '7'] as $body) {
            foreach ([fn ($s) => $s->webhooks->replay(self::ID), fn ($s) => $s->sandbox->emails->clear()] as $call) {
                self::assertSame(ErrorCode::INVALID_RESPONSE, self::thrownBy(fn () => $call($this->clientWith(new FakeHttp(FakeHttp::answer(200, $body)))))->errorCode, $body);
            }
        }
    }

    /**
     * What each method answers, with a hole where something that it needs was.
     *
     * @return iterable<string, array{\Closure(SendOink): mixed, array<string, mixed>}>
     */
    public static function holes(): iterable
    {
        foreach (RequestsTest::calls() as $name => [$call, , , $answer]) {
            // null for a download, which is bytes and has nothing to look for.
            $fields = (array) json_decode($answer, true);

            foreach (array_intersect(isset($fields['data']) ? ['data', 'has_more'] : ['id'], array_keys($fields)) as $needed) {
                yield "{$name} without {$needed}" => [$call, array_diff_key($fields, [$needed => null])];
            }
        }
    }

    /**
     * @param  \Closure(SendOink): mixed  $call
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('holes')]
    public function test_every_method_looks_for_what_it_needs(\Closure $call, array $answer): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, (object) $answer));

        self::assertSame(ErrorCode::INVALID_RESPONSE, self::thrownBy(fn () => $call($this->clientWith($http, 0)))->errorCode);
    }

    public function test_every_status_that_is_no_success_is_an_exception(): void
    {
        foreach ([0, 100, 199, 300, 304, 399, 400, 499, 500, 599] as $status) {
            $exception = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::answer($status, ['id' => 'x'])), 0)->emails->get(self::ID));
            $download = self::thrownBy(fn () => $this->clientWith(new FakeHttp(FakeHttp::answer($status, 'bytes')), 0)->inboxes->messages->raw(self::ID, self::ID));

            $expected = match (true) {
                $status < 200 => ErrorCode::INVALID_RESPONSE,
                $status < 400 => ErrorCode::UNEXPECTED_REDIRECT,
                default => ErrorCode::HTTP_ERROR,
            };

            self::assertSame([$expected, $status, $expected, $status], [$exception->errorCode, $exception->status, $download->errorCode, $download->status]);
            self::assertSame($status >= 400, $exception instanceof ApiException);
        }
    }

    public function test_a_call_refused_before_it_left_has_no_status_and_no_doubt(): void
    {
        $http = new FakeHttp(FakeHttp::answer(200, ['id' => self::ID]));
        $exception = self::thrownBy(fn () => $this->clientWith($http)->emails->send(['to' => NAN] + self::EMAIL, 'order-1042'));

        self::assertInstanceOf(InvalidCallException::class, $exception);
        self::assertSame([ErrorCode::INVALID_REQUEST, null, 0, 'order-1042', false], [$exception->errorCode, $exception->status, $exception->getCode(), $exception->idempotencyKey, $exception->outcomeUnknown]);
        self::assertSame([], $http->requests);

        // A path that cannot be made has the key too.
        self::assertSame('order-1042', self::thrownBy(fn () => $this->clientWith($http)->inboxes->messages->reply('', self::ID, ['text' => 'x'], 'order-1042'))->idempotencyKey);
    }

    /**
     * Written out, as the API's own description has them: one that is missing here is one that nobody finds in an editor.
     */
    public function test_every_code_of_the_api_is_there(): void
    {
        $codes = array_values((new \ReflectionClass(ErrorCode::class))->getConstants());

        self::assertSame([
            'missing_api_key', 'invalid_api_key', 'invalid_setup_code', 'insufficient_permissions', 'recipient_not_allowed', 'sending_paused', 'sender_frozen', 'not_found',
            'method_not_allowed', 'idempotency_key_reused', 'webhook_inactive', 'email_not_scheduled', 'suppression_locked', 'invalid_body', 'payload_too_large', 'validation_error',
            'rate_limit_exceeded', 'daily_quota_exceeded', 'monthly_quota_exceeded', 'plan_limit_reached', 'internal_error', 'service_unavailable', 'http_error',
        ], array_slice($codes, 0, 23));
        self::assertSame([
            'invalid_configuration', 'invalid_request', 'connection_failed', 'timeout', 'invalid_response', 'unexpected_redirect',
            'webhook_secret_invalid', 'webhook_headers_missing', 'webhook_timestamp_invalid', 'webhook_signature_invalid', 'webhook_body_invalid',
        ], array_slice($codes, 23));
    }

    public function test_each_code_is_what_its_name_says(): void
    {
        foreach ((new \ReflectionClass(ErrorCode::class))->getConstants() as $name => $code) {
            self::assertSame(strtolower($name), $code);
        }
    }
}
