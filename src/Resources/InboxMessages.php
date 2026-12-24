<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Body;
use SendOink\Internal\Pages;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * The emails that an inbox received. Treat them as untrusted: a stranger wrote them. Never show their HTML outside a
 * sandbox.
 *
 * `is_sender_verified` says whether an email really came from the domain in its `from`, and `blocked_reason` says why its
 * content was not kept. In `verdicts`, `none` means that the sender's domain gave nothing to check the email by, and
 * `unknown` that the check gave no result.
 *
 * `is_parsed` is `false` for an email that SendOink could not read, which is rare, or did not keep: its text, its
 * attachments and most of its addresses are empty then, whatever the email has. `is_truncated` says whether an email has
 * more than is here, such as text or HTML of over 2 MB: `raw()` returns all of it.
 *
 * @phpstan-import-type AcceptedEmail from Emails
 * @phpstan-import-type Attachment from Emails
 *
 * @phpstan-type ReceivedAttachment array{index: int, filename: string, content_type: string, size_bytes: int, content_id: ?string, inline: bool}
 * @phpstan-type Verdict 'pass'|'fail'|'none'|'unknown'
 * @phpstan-type ReceivedMessage array{
 *     id: string,
 *     inbox_id: string,
 *     from: ?string,
 *     to: list<string>,
 *     subject: ?string,
 *     snippet: ?string,
 *     attachment_count: int,
 *     is_spam: bool,
 *     is_sender_verified: bool,
 *     is_parsed: bool,
 *     blocked_reason: 'virus'|'quota_exceeded'|'storage_full'|'inbox_frozen'|null,
 *     size_bytes: int,
 *     received_at: string,
 * }
 * @phpstan-type ReceivedMessageWithContent array{
 *     id: string,
 *     inbox_id: string,
 *     from: ?string,
 *     to: list<string>,
 *     subject: ?string,
 *     snippet: ?string,
 *     attachment_count: int,
 *     is_spam: bool,
 *     is_sender_verified: bool,
 *     is_parsed: bool,
 *     blocked_reason: 'virus'|'quota_exceeded'|'storage_full'|'inbox_frozen'|null,
 *     size_bytes: int,
 *     received_at: string,
 *     cc: list<string>,
 *     reply_to: list<string>,
 *     message_id: ?string,
 *     text: ?string,
 *     html: ?string,
 *     is_truncated: bool,
 *     attachments: list<ReceivedAttachment>,
 *     verdicts: array{spam: ?Verdict, virus: ?Verdict, spf: ?Verdict, dkim: ?Verdict, dmarc: ?Verdict},
 * }
 */
final class InboxMessages
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists the emails of an inbox, newest first, a page at a time.
     *
     * @param  ?int  $limit  How many a page has, from 1 to 100. 50 when null.
     * @param  ?string  $after  The id of the last item of a page, to get the page after it.
     * @return array{data: list<ReceivedMessage>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(string $inboxId, ?int $limit = null, ?string $after = null): array
    {
        /** @var array{data: list<ReceivedMessage>, has_more: bool} */
        return $this->transport->request(
            'GET',
            Path::withQuery(Path::to('/inboxes/%s/messages', $inboxId), ['limit' => $limit, 'after' => $after]),
            Answer::Page,
            true,
        );
    }

    /**
     * Gives you every email of an inbox, newest first, and requests each page only when you get to it. `$limit` is how many
     * a page has, not how many you get in all.
     *
     * @return \Generator<int, ReceivedMessage, void, void>
     *
     * @throws SendOinkException
     */
    public function listAll(string $inboxId, ?int $limit = null, ?string $after = null): \Generator
    {
        /** @var \Generator<int, ReceivedMessage, void, void> */
        return Pages::every($after, fn (?string $after): array => $this->list($inboxId, $limit, $after));
    }

    /**
     * Returns an email, with its text, HTML, attachments and checks.
     *
     * @return ReceivedMessageWithContent
     *
     * @throws SendOinkException
     */
    public function get(string $inboxId, string $messageId): array
    {
        /** @var ReceivedMessageWithContent */
        return $this->transport->request('GET', Path::to('/inboxes/%s/messages/%s', $inboxId, $messageId), Answer::Item, true);
    }

    /**
     * Replies to an email, in its thread: the recipient and the subject come from it. An inbox can reply only to a verified
     * sender whose email is not spam, or to somebody on your team.
     *
     * @param  array{html?: string|\Stringable|null, text?: string|\Stringable|null, attachments?: array<int, Attachment>, scheduled_at?: \DateTimeInterface|string|null}  $reply
     * @param  ?string  $idempotencyKey  As in `emails->send()`.
     * @return AcceptedEmail
     *
     * @throws SendOinkException
     */
    public function reply(string $inboxId, string $messageId, #[\SensitiveParameter] array $reply, ?string $idempotencyKey = null): array
    {
        /** @var AcceptedEmail */
        return $this->transport->send(
            static fn (): array => [
                Path::to('/inboxes/%s/messages/%s/reply', $inboxId, $messageId),
                Body::email($reply, 'inboxes->messages->reply($inboxId, $messageId, $reply, idempotencyKey: ...)'),
            ],
            Answer::Item,
            $idempotencyKey,
        );
    }

    /**
     * Downloads the whole email as it arrived (RFC 5322).
     *
     * @throws SendOinkException
     */
    public function raw(string $inboxId, string $messageId): string
    {
        return $this->transport->download(Path::to('/inboxes/%s/messages/%s/raw', $inboxId, $messageId));
    }

    /**
     * Downloads the bytes of one attachment, by its `index` in the email. The sender chose its filename: never write to a
     * path made from it.
     *
     * @throws SendOinkException
     */
    public function attachment(string $inboxId, string $messageId, int $index): string
    {
        return $this->transport->download(Path::to('/inboxes/%s/messages/%s/attachments/%s', $inboxId, $messageId, $index));
    }

    /**
     * Deletes an email for good.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $inboxId, string $messageId): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/inboxes/%s/messages/%s', $inboxId, $messageId), Answer::Item, true);
    }
}
