<?php

declare(strict_types=1);

namespace SendOink;

use SendOink\Exceptions\InvalidCallException;
use SendOink\Exceptions\WebhookException;

/**
 * Checks the requests that SendOink sends to your endpoints.
 *
 * Two fields in the `data` of an event are there only when they are `true`. `test`: the event is about an email that was sent
 * with a test key, which nobody received. `is_truncated`: there was more to say than fits in an event, so its lists have only
 * their first entries and its long texts only their start, and the API has the rest.
 *
 * `is_parsed` is `false` for a received email that SendOink could not read, which is rare: its attachments and most of its
 * addresses are empty then, whatever it holds.
 *
 * @phpstan-import-type DomainStatus from \SendOink\Resources\Domains
 * @phpstan-import-type DomainRecord from \SendOink\Resources\Domains
 * @phpstan-import-type ReceivedAttachment from \SendOink\Resources\InboxMessages
 * @phpstan-import-type SuppressionOrigin from \SendOink\Resources\Suppressions
 *
 * @phpstan-type FailureReason 'domain_not_verified'|'rejected'|'too_many_attempts'|'provider_unavailable'|'team_paused'|'api_key_revoked'|'team_closed'|'inbox_deleted'
 * @phpstan-type SentEmailEvent array{id: string, type: 'email.sent'|'email.delivered'|'email.delivery_delayed'|'email.complained', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, test?: true, is_truncated?: true}}
 * @phpstan-type ScheduledEvent array{id: string, type: 'email.scheduled', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, scheduled_at: string, test?: true, is_truncated?: true}}
 * @phpstan-type BouncedEvent array{id: string, type: 'email.bounced', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, bounce: array{type: ?string, subType: ?string, message: ?string}, test?: true, is_truncated?: true}}
 * @phpstan-type FailedEvent array{id: string, type: 'email.failed', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, failed: array{reason: FailureReason}, test?: true, is_truncated?: true}}
 * @phpstan-type SuppressedEvent array{id: string, type: 'email.suppressed', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, suppressed: array{type: string, message: string}, test?: true, is_truncated?: true}}
 * @phpstan-type OpenedEvent array{id: string, type: 'email.opened', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, open: array{timestamp: string, userAgent: ?string}, test?: true, is_truncated?: true}}
 * @phpstan-type ClickedEvent array{id: string, type: 'email.clicked', created_at: string, data: array{email_id: string, created_at: string, from: string, to: list<string>, subject: string, tags: array<string, string>, template_id?: string, recipients?: list<string>, click: array{link: ?string, timestamp: string, userAgent: ?string}, test?: true, is_truncated?: true}}
 * @phpstan-type ReceivedEvent array{id: string, type: 'email.received', created_at: string, data: array{email_id: string, inbox_id: string, created_at: string, from: ?string, to: list<string>, cc: list<string>, subject: ?string, message_id: ?string, is_spam: bool, is_sender_verified: bool, is_parsed: bool, attachments: list<ReceivedAttachment>, is_truncated?: true}}
 * @phpstan-type DomainEvent array{id: string, type: 'domain.created'|'domain.updated'|'domain.deleted', created_at: string, data: array{id: string, name: string, status: DomainStatus, return_path: string, open_tracking: bool, click_tracking: bool, verified_at: ?string, last_checked_at: ?string, frozen_at: ?string, created_at: string, records: list<DomainRecord>, is_truncated?: true}}
 * @phpstan-type SuppressionEvent array{id: string, type: 'suppression.added'|'suppression.removed', created_at: string, data: array{id: string, email: string, origin: SuppressionOrigin, source_id: ?string, created_at: string, is_truncated?: true}}
 * @phpstan-type WebhookEvent SentEmailEvent|ScheduledEvent|BouncedEvent|FailedEvent|SuppressedEvent|OpenedEvent|ClickedEvent|ReceivedEvent|DomainEvent|SuppressionEvent
 */
final class Webhook
{
    /** How far from now, in seconds, the time of a request may be. Past it, it may be an old one sent again. */
    private const TOLERANCE = 5 * 60;

    /** What the Standard Webhooks specification has as the shortest key. SendOink's have 32 bytes. */
    private const SHORTEST_KEY = 24;

    /**
     * Checks that a request came from SendOink, and returns the event in it.
     *
     * The same event may arrive more than once, always with the same `id`: keep the ids you have handled, and skip the ones
     * you have seen.
     *
     * @param  string  $payload  The body exactly as it arrived, before anything parses it:
     *                           `file_get_contents('php://input')`, or `$request->getContent()` in Laravel and Symfony.
     * @param  iterable<array-key, mixed>  $headers  The request's headers by name, each a string or a list of strings:
     *                                               `getallheaders()`, `$request->headers` in Laravel and Symfony, or
     *                                               `getHeaders()` of a PSR-7 request.
     * @param  string  $secret  The `signing_secret` of the endpoint.
     * @return WebhookEvent
     *
     * @throws WebhookException if the request does not pass the check.
     * @throws InvalidCallException if the secret is missing or malformed, which is a mistake on this server.
     */
    public static function verify(#[\SensitiveParameter] string $payload, iterable $headers, #[\SensitiveParameter] string $secret): array
    {
        $key = self::keyOf($secret);
        [$id, $timestamp, $signatures] = self::signedHeaders($headers);

        if (preg_match('/\A\d{1,12}\z/', $timestamp) !== 1 || abs(time() - (int) $timestamp) > self::TOLERANCE) {
            throw new WebhookException(ErrorCode::WEBHOOK_TIMESTAMP_INVALID, "The webhook's timestamp is more than 5 minutes off, or it is not a time. Check the clock of this server.");
        }

        // The version this library knows. During a rotation there are two signatures, one of each secret.
        $right = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$payload}", $key, true));

        foreach (explode(' ', $signatures) as $signature) {
            if (hash_equals($right, $signature)) {
                return self::eventIn($id, $payload);
            }
        }

        throw new WebhookException(ErrorCode::WEBHOOK_SIGNATURE_INVALID, "None of the webhook's signatures matches. Pass the body exactly as it arrived, and the signing secret of this endpoint.");
    }

    private static function keyOf(#[\SensitiveParameter] string $secret): string
    {
        // Without the spaces and the line break that come with a file or a paste.
        $secret = trim($secret);
        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, strlen('whsec_')), true) : false;

        if ($key === false || strlen($key) < self::SHORTEST_KEY) {
            throw new InvalidCallException(ErrorCode::WEBHOOK_SECRET_INVALID, 'This is not a signing secret. A signing secret starts with whsec_ and comes with the endpoint, as signing_secret.');
        }

        return $key;
    }

    /**
     * The id, the time and the signatures. SendOink sends the same under Svix's names too, for code written for others: they
     * are not read here, since a request that has them alone is not as SendOink sent it.
     *
     * @param  iterable<array-key, mixed>  $headers
     * @return array{string, string, string}
     */
    private static function signedHeaders(iterable $headers): array
    {
        $found = ['webhook-id' => [], 'webhook-timestamp' => [], 'webhook-signature' => []];

        foreach ($headers as $name => $values) {
            $name = strtolower((string) $name);

            if (isset($found[$name])) {
                $found[$name] = [...$found[$name], ...(is_iterable($values) ? $values : [$values])];
            }
        }

        // One of each, and no more: of two, this server could check one and somebody on the way have read the other.
        [$id, $timestamp, $signatures] = array_map(
            static fn (array $values): string => count($values) === 1 && is_string(reset($values)) ? reset($values) : '',
            array_values($found),
        );

        // A dot is what separates the id, the time and the body in what is signed: with one in the id, they could be cut elsewhere.
        if ($id === '' || str_contains($id, '.') || $timestamp === '' || $signatures === '') {
            throw new WebhookException(ErrorCode::WEBHOOK_HEADERS_MISSING, 'The request has no webhook-id, webhook-timestamp or webhook-signature header, or its id has a dot in it, so it did not come from SendOink. Pass the headers by name, as getallheaders() returns them.');
        }

        return [$id, $timestamp, $signatures];
    }

    /**
     * @return WebhookEvent
     */
    private static function eventIn(string $id, #[\SensitiveParameter] string $payload): array
    {
        $event = json_decode($payload, true);

        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data'] ?? null)) {
            throw new WebhookException(ErrorCode::WEBHOOK_BODY_INVALID, 'The signature is valid, but the body is not an event: {"type", "created_at", "data"}.');
        }

        /** @var WebhookEvent */
        return ['id' => $id] + $event;
    }
}
