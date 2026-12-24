<?php

declare(strict_types=1);

namespace SendOink;

/**
 * What an exception's `errorCode` may be. It is a string and not an enum, because the API may have codes that are newer than
 * this version: handle the ones you care about, and keep a default for the rest.
 *
 * The docs explain each of the API's codes: https://sendoink.com/docs/errors
 */
final class ErrorCode
{
    // The API's codes. A code never changes its meaning.

    public const MISSING_API_KEY = 'missing_api_key';

    public const INVALID_API_KEY = 'invalid_api_key';

    public const INVALID_SETUP_CODE = 'invalid_setup_code';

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

    /** Any other error: `status` says which. It may come from something in between, such as a proxy, and not from the API. */
    public const HTTP_ERROR = 'http_error';

    // The library's own codes.

    /** The client's settings are wrong: there is no API key, for example, or `baseUrl` is not an HTTPS address. */
    public const INVALID_CONFIGURATION = 'invalid_configuration';

    /** The library refused the call before it sent anything, such as one with an empty id. */
    public const INVALID_REQUEST = 'invalid_request';

    /** No response came: the library could not reach the API, or the connection was cut. */
    public const CONNECTION_FAILED = 'connection_failed';

    /** No complete response came in time. */
    public const TIMEOUT = 'timeout';

    /** A response came, but not a valid one from the API: a proxy wrote it, for example, or part of it is missing. */
    public const INVALID_RESPONSE = 'invalid_response';

    /** The API responded with a redirect. The library does not follow it, because your key would go to another address. */
    public const UNEXPECTED_REDIRECT = 'unexpected_redirect';

    /** What `Webhook::verify()` got is not a signing secret. That is a mistake on this server, not in the request. */
    public const WEBHOOK_SECRET_INVALID = 'webhook_secret_invalid';

    /** The request does not have the headers of a webhook of SendOink, or they were not passed by name. */
    public const WEBHOOK_HEADERS_MISSING = 'webhook_headers_missing';

    /** The timestamp is more than 5 minutes off. A genuine request fails too, when the clock of this server is off. */
    public const WEBHOOK_TIMESTAMP_INVALID = 'webhook_timestamp_invalid';

    /** No signature matches. A genuine request fails too, if its body was changed or the secret is of another endpoint. */
    public const WEBHOOK_SIGNATURE_INVALID = 'webhook_signature_invalid';

    /** The signature is valid, but the body is not an event. */
    public const WEBHOOK_BODY_INVALID = 'webhook_body_invalid';
}
