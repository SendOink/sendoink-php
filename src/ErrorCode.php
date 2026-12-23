<?php

declare(strict_types=1);

namespace SendOink;

/**
 * What an exception's `errorCode` may be. The API may gain a code before this library knows it, so it is a text and not an
 * enum: compare with the ones you handle, and leave room for others.
 */
final class ErrorCode
{
    // The API's own, whose meaning never changes: https://sendoink.com/docs/errors
    public const MISSING_API_KEY = 'missing_api_key';

    public const INVALID_API_KEY = 'invalid_api_key';

    public const INSUFFICIENT_PERMISSIONS = 'insufficient_permissions';

    public const RECIPIENT_NOT_ALLOWED = 'recipient_not_allowed';

    public const SENDING_PAUSED = 'sending_paused';

    public const SENDER_FROZEN = 'sender_frozen';

    public const NOT_FOUND = 'not_found';

    public const METHOD_NOT_ALLOWED = 'method_not_allowed';

    public const IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused';

    public const WEBHOOK_INACTIVE = 'webhook_inactive';

    public const EMAIL_NOT_SCHEDULED = 'email_not_scheduled';

    public const SUPPRESSION_LOCKED = 'suppression_locked';

    public const INVALID_BODY = 'invalid_body';

    public const PAYLOAD_TOO_LARGE = 'payload_too_large';

    public const VALIDATION_ERROR = 'validation_error';

    public const RATE_LIMIT_EXCEEDED = 'rate_limit_exceeded';

    public const DAILY_QUOTA_EXCEEDED = 'daily_quota_exceeded';

    public const MONTHLY_QUOTA_EXCEEDED = 'monthly_quota_exceeded';

    public const PLAN_LIMIT_REACHED = 'plan_limit_reached';

    public const INTERNAL_ERROR = 'internal_error';

    public const SERVICE_UNAVAILABLE = 'service_unavailable';

    /** Any other refusal, or one that something on the way wrote: the status says which. */
    public const HTTP_ERROR = 'http_error';

    // Of what went wrong on this side, or on the way.

    /** The client was set up wrong: no key, or an address that is not HTTPS. */
    public const INVALID_CONFIGURATION = 'invalid_configuration';

    /** The call was refused before anything was sent, such as one with an empty id. */
    public const INVALID_REQUEST = 'invalid_request';

    /** No answer came: the name, the connection or the network failed. */
    public const CONNECTION_FAILED = 'connection_failed';

    /** No whole answer came in time. */
    public const TIMEOUT = 'timeout';

    /** An answer came, and it is not one of the API's: something on the way wrote it, or it was cut short. */
    public const INVALID_RESPONSE = 'invalid_response';

    /** The answer led to another address, and the key is never sent there. */
    public const UNEXPECTED_REDIRECT = 'unexpected_redirect';

    /** The signing secret given to `Webhook::verify()` is not one: a mistake of this server, not of the request. */
    public const WEBHOOK_SECRET_INVALID = 'webhook_secret_invalid';

    public const WEBHOOK_HEADERS_MISSING = 'webhook_headers_missing';

    public const WEBHOOK_TIMESTAMP_INVALID = 'webhook_timestamp_invalid';

    public const WEBHOOK_SIGNATURE_INVALID = 'webhook_signature_invalid';

    public const WEBHOOK_BODY_INVALID = 'webhook_body_invalid';
}
