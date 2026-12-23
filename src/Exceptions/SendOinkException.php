<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * What every call of this library throws when something goes wrong. Its class says whose turn it is:
 *
 * - ApiException: the API refused the request.
 * - TransportException: no answer of the API's came back.
 * - InvalidCallException: the call itself is wrong, and nothing was sent.
 * - WebhookException: a request is not a webhook of SendOink's.
 */
abstract class SendOinkException extends \RuntimeException
{
    /**
     * @param  string  $errorCode  What went wrong, for code to read: one of `SendOink\ErrorCode`, or a newer one of the API's.
     * @param  ?int  $status  The HTTP status, when an answer came. `getCode()` has it too, and 0 when none did.
     * @param  array<array-key, list<string>>  $fields  With `validation_error`: each field, and what is wrong with it.
     * @param  ?int  $retryAfter  The seconds to wait before trying again, when the API said how many.
     * @param  ?string  $idempotencyKey  The key the email was sent with, given or made by the library. After any error of a
     *                                   send, sending it again with this key is safe for 30 days, and it is the only safe way.
     * @param  bool  $outcomeUnknown  Whether it may have been done all the same: one of the tries ended with nobody knowing
     *                                (no answer in time, a cut connection, a 5xx, an answer that cannot be read), and none
     *                                after it was accepted. `errorCode` is of the last try alone: a `rate_limit_exceeded`
     *                                may come after an email that left.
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
