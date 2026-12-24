<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Pages;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * Nobody receives a test email: `status` is what would have become of it, and `events` what would have happened to it, oldest
 * first. You choose both by the address you send it to, such as `bounced@sandbox.sendoink.com`. `is_truncated` is whether the
 * text or the HTML is longer than what is here, the first 2 MB of each: `raw()` has all of it.
 *
 * @phpstan-import-type EmailStatus from Emails
 * @phpstan-import-type Tag from Emails
 * @phpstan-import-type ReceivedAttachment from InboxMessages
 *
 * @phpstan-type TestEmail array{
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
 *     test: true,
 * }
 * @phpstan-type TestEmailEvent array{
 *     type: 'scheduled'|'canceled'|'sent'|'delivered'|'delivery_delayed'|'bounced'|'complained'|'failed'|'suppressed'|'opened'|'clicked',
 *     occurred_at: string,
 * }
 * @phpstan-type TestEmailWithContent array{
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
 *     test: true,
 *     text: ?string,
 *     html: ?string,
 *     is_truncated: bool,
 *     attachments: list<ReceivedAttachment>,
 *     events: list<TestEmailEvent>,
 * }
 */
final class SandboxEmails
{
    /** @internal */
    public function __construct(private readonly Transport $transport) {}

    /**
     * Lists the test emails, newest first, a page at a time. An app that sends in the background may take a moment: list again
     * until the email is there.
     *
     * @param  ?string  $to  Only those to this address, in To, Cc or Bcc.
     * @param  ?string  $subject  Only those with these words in the subject, in any case.
     * @param  \DateTimeInterface|string|null  $since  Only those that came at this moment or later: a date, or a text such as
     *                                                 `2026-12-24T19:00:00Z`, with its zone.
     * @param  ?int  $limit  How many a page has: 1 to 100, 50 when null.
     * @param  ?string  $after  The id of the last item of the page before.
     * @return array{data: list<TestEmail>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(?string $to = null, ?string $subject = null, \DateTimeInterface|string|null $since = null, ?int $limit = null, ?string $after = null): array
    {
        /** @var array{data: list<TestEmail>, has_more: bool} */
        return $this->transport->request(
            'GET',
            Path::withQuery('/sandbox/emails', ['to' => $to, 'subject' => $subject, 'since' => $since, 'limit' => $limit, 'after' => $after]),
            Answer::Page,
            true,
        );
    }

    /**
     * Every test email, page after page. What it takes is what `list()` takes.
     *
     * @return \Generator<int, TestEmail, void, void>
     *
     * @throws SendOinkException
     */
    public function listAll(?string $to = null, ?string $subject = null, \DateTimeInterface|string|null $since = null, ?int $limit = null, ?string $after = null): \Generator
    {
        // The same for every page, though a DateTime may change while they are read.
        $since = $since instanceof \DateTime ? clone $since : $since;

        /** @var \Generator<int, TestEmail, void, void> */
        return Pages::every($after, fn (?string $after): array => $this->list($to, $subject, $since, $limit, $after));
    }

    /**
     * Reads one test email: its text, HTML, attachments and events.
     *
     * @return TestEmailWithContent
     *
     * @throws SendOinkException
     */
    public function get(string $id): array
    {
        /** @var TestEmailWithContent */
        return $this->transport->request('GET', Path::to('/sandbox/emails/%s', $id), Answer::Item, true);
    }

    /**
     * Downloads the whole email as it would have been sent (RFC 5322).
     *
     * @throws SendOinkException
     */
    public function raw(string $id): string
    {
        return $this->transport->download(Path::to('/sandbox/emails/%s/raw', $id));
    }

    /**
     * Downloads the bytes of one attachment, by its `index` in the email.
     *
     * @throws SendOinkException
     */
    public function attachment(string $id, int $index): string
    {
        return $this->transport->download(Path::to('/sandbox/emails/%s/attachments/%s', $id, $index));
    }

    /**
     * Deletes a test email for good.
     *
     * @return array{id: string, deleted: true}
     *
     * @throws SendOinkException
     */
    public function delete(string $id): array
    {
        /** @var array{id: string, deleted: true} */
        return $this->transport->request('DELETE', Path::to('/sandbox/emails/%s', $id), Answer::Item, true);
    }

    /**
     * Deletes every test email of your team for good, and returns how many there were.
     *
     * @return array{deleted: int}
     *
     * @throws SendOinkException
     */
    public function clear(): array
    {
        // Never tried again in the dark: the second time would delete what came meanwhile, and nobody saw.
        /** @var array{deleted: int} */
        return $this->transport->request('DELETE', '/sandbox/emails', Answer::Object, false);
    }
}
