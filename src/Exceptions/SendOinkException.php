<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * When something goes wrong, every method throws one of these. Its class tells you where the problem is:
 *
 * - `ApiException`: the API returned an error, a 4xx or a 5xx.
 * - `TransportException`: no valid response came back from the API.
 * - `InvalidCallException`: the call or the client's settings are wrong, and nothing was sent.
 * - `WebhookException`: a request that you received did not pass the webhook check.
 */
abstract class SendOinkException extends \RuntimeException
{
    /**
     * @param  string  $errorCode  What went wrong, for your code to read: a code of `SendOink\ErrorCode`, or a newer one.
     * @param  ?int  $status  The HTTP status, if there was a response. `getCode()` has it too, or 0 if there was none.
     * @param  array<array-key, list<string>>  $fields  For `validation_error`: each field, and what is wrong with it.
     * @param  ?int  $retryAfter  How many seconds to wait before you try again, if the API said.
     * @param  ?string  $idempotencyKey  The key the email was sent with, yours or one that the library made. After any
     *                                   error, sending the email again with this key is safe for 30 days, and it is the only
     *                                   safe way.
     * @param  bool  $outcomeUnknown  `true` if the call may have worked anyway: one of its tries was sent and got no
     *                                response, a 5xx, a redirect or a response that cannot be read, and no later try was
     *                                accepted. Never `true` for a call that only reads. All else in the exception is about
     *                                the last try: a `rate_limit_exceeded` may come after a try that sent the email.
     */
    final public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $status = null,
        public readonly array $fields = [],
        public readonly ?int $retryAfter = null,
        public readonly ?string $idempotencyKey = null,
        public readonly bool $outcomeUnknown = false,
    ) {
        parent::__construct($message, $status ?? 0);
    }
}
