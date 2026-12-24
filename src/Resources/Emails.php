<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * `test` is `true` in an email that was sent with a test key, which nobody received. Other emails do not have it.
 *
 * @phpstan-type Addresses string|\Stringable|array<int, string|\Stringable>
 * @phpstan-type Tag array{name: string, value: string}
 * @phpstan-type Attachment array{filename: string, content?: string, path?: string, content_type?: string|null, content_id?: string|null}
 * @phpstan-type BatchEmail array{
 *     from?: string,
 *     to: Addresses,
 *     cc?: Addresses|null,
 *     bcc?: Addresses|null,
 *     reply_to?: Addresses|null,
 *     subject?: string|\Stringable,
 *     html?: string|\Stringable|null,
 *     text?: string|\Stringable|null,
 *     template?: array{id: string, variables?: array<string, mixed>},
 *     headers?: array<string, string>,
 *     tags?: array<int, Tag>,
 *     scheduled_at?: \DateTimeInterface|string|null,
 * }
 * @phpstan-type NewEmail array{
 *     from?: string,
 *     to: Addresses,
 *     cc?: Addresses|null,
 *     bcc?: Addresses|null,
 *     reply_to?: Addresses|null,
 *     subject?: string|\Stringable,
 *     html?: string|\Stringable|null,
 *     text?: string|\Stringable|null,
 *     template?: array{id: string, variables?: array<string, mixed>},
 *     headers?: array<string, string>,
 *     tags?: array<int, Tag>,
 *     scheduled_at?: \DateTimeInterface|string|null,
 *     attachments?: array<int, Attachment>,
 * }
 * @phpstan-type AcceptedEmail array{id: string, scheduled_at?: string}
 * @phpstan-type EmailStatus 'scheduled'|'queued'|'sending'|'sent'|'delivery_delayed'|'delivered'|'bounced'|'complained'|'failed'|'suppressed'|'canceled'
 * @phpstan-type Email array{
 *     id: string,
 *     from: string,
 *     to: list<string>,
 *     cc: list<string>,
 *     bcc: list<string>,
 *     reply_to: list<string>,
 *     subject: string,
 *     status: EmailStatus,
 *     tags: list<Tag>,
 *     template_id: ?string,
 *     created_at: string,
 *     scheduled_at: ?string,
 *     sent_at: ?string,
 *     test?: true,
 * }
 */
final class Emails
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Sends an email, now or at `scheduled_at`. Accepted is not delivered: follow it with `get()` or webhooks.
     *
     * - `from`: `Acme <hello@acme.com>`, on a verified domain of your team, or one of its inboxes.
     * - `to`, `cc`, `bcc`, `reply_to`: an address or a list of them, up to 50 recipients in all.
     * - `html`, `text` or both. SendOink writes the text from the HTML when there is none.
     * - `template`: a published one, by its `id` or alias, with the `variables` it asks for.
     * - `attachments`: made with `SendOink\Attachment`, or a `filename` and the public `path` to fetch it from.
     * - `tags`: labels that come back in every webhook about the email.
     * - `scheduled_at`: a date, or words such as `in 2 hours`. Up to 30 days ahead.
     *
     * @param  NewEmail  $email
     * @param  ?string  $idempotencyKey  The same key sends the email once, however many times it is sent with it, for 30 days.
     *                                   Give one when your own code may run again, such as a queued job: made by the library,
     *                                   it covers the retries of one call alone.
     * @return AcceptedEmail
     *
     * @throws SendOinkException
     */
    public function send(#[\SensitiveParameter] array $email, ?string $idempotencyKey = null): array
    {
        /** @var AcceptedEmail */
        return $this->transport->send(
            static fn (): array => ['/emails', Body::email($email, 'emails->send($email, idempotencyKey: ...)')],
            Answer::Item,
            $idempotencyKey,
        );
    }

    /**
     * Sends up to 100 emails, all of them or none. The ids come in the order of the list. None may have attachments.
     *
     * @param  array<int, BatchEmail>  $emails
     * @param  ?string  $idempotencyKey  One for all of them: see `send()`.
     * @return array{data: list<AcceptedEmail>}
     *
     * @throws SendOinkException
     */
    public function batch(#[\SensitiveParameter] array $emails, ?string $idempotencyKey = null): array
    {
        /** @var array{data: list<AcceptedEmail>} */
        return $this->transport->send(
            static fn (): array => ['/emails/batch', Body::emails($emails, 'emails->batch($emails, idempotencyKey: ...), one key for all of them')],
            Answer::Items,
            $idempotencyKey,
        );
    }

    /**
     * Reads where an email stands, and never what it says.
     *
     * @return Email
     *
     * @throws SendOinkException
     */
    public function get(string $id): array
    {
        /** @var Email */
        return $this->transport->request('GET', Path::to('/emails/%s', $id), Answer::Item, true);
    }

    /**
     * Moves a scheduled email to another time.
     *
     * @return array{id: string, status: 'scheduled', scheduled_at: string}
     *
     * @throws SendOinkException
     */
    public function reschedule(string $id, \DateTimeInterface|string $scheduledAt): array
    {
        /** @var array{id: string, status: 'scheduled', scheduled_at: string} */
        return $this->transport->request('PATCH', Path::to('/emails/%s', $id), Answer::Item, true, Body::fields(['scheduled_at' => $scheduledAt]));
    }

    /**
     * Cancels a scheduled email, for good. Canceling it twice gives the same answer.
     *
     * @return array{id: string, status: 'canceled', scheduled_at: string}
     *
     * @throws SendOinkException
     */
    public function cancel(string $id): array
    {
        /** @var array{id: string, status: 'canceled', scheduled_at: string} */
        return $this->transport->request('POST', Path::to('/emails/%s/cancel', $id), Answer::Item, true);
    }
}
