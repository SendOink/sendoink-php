<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Internal\Answer;
use SendOink\Internal\Pages;
use SendOink\Internal\Path;
use SendOink\Internal\Transport;

/**
 * The emails that your team sent with a test key, for your tests to find and read. To read them, the client needs a test
 * key too, or a key with full access.
 *
 * Nobody received them: `status` says what would have become of an email, and `events` what would have happened to it,
 * oldest first. The address that you send it to decides both: an email to `bounced@sandbox.sendoink.com` bounces.
 *
 * `is_truncated` says whether `text` or `html` has only its first 2 MB here: `raw()` returns the whole email.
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
     * Lists the test emails, newest first, a page at a time. An app that sends in the background may take a moment: list
     * again until the email is there.
     *
     * @param  ?string  $to  Only those sent to this address, in `to`, `cc` or `bcc`.
     * @param  ?string  $subject  Only those with this text in the subject, in upper or lower case.
     * @param  \DateTimeInterface|string|null  $since  Only those that came at this time or later: a `DateTimeInterface`, or
     *                                                 a string with its time zone, such as `2026-12-24T19:00:00Z`. With a
     *                                                 string that has none, the call throws `validation_error`.
     * @param  ?int  $limit  How many a page has, from 1 to 100. 50 when null.
     * @param  ?string  $after  The id of the last item of a page, to get the page after it.
     * @return array{data: list<TestEmail>, has_more: bool}
     *
     * @throws SendOinkException
     */
    public function list(?string $to = null, ?string $subject = null, \DateTimeInterface|string|null $since = null, ?int $limit = null, ?string $after = null): array
    {
        foreach (['to' => $to, 'subject' => $subject, 'since' => $since] as $name => $given) {
            // The API takes it for none: a test whose address came out empty would read the email of another test, and pass.
            if (is_string($given) && preg_match('/\A\s*\z/u', $given) === 1) {
                throw new InvalidCallException(ErrorCode::INVALID_REQUEST, "{$name} cannot be empty. Leave it out to list every test email.");
            }
        }

        /** @var array{data: list<TestEmail>, has_more: bool} */
        return $this->transport->request(
            'GET',
            Path::withQuery('/sandbox/emails', ['to' => $to, 'subject' => $subject, 'since' => $since, 'limit' => $limit, 'after' => $after]),
            Answer::Page,
            true,
        );
    }

    /**
     * Gives you every test email that `$to`, `$subject` and `$since` find, as in `list()`, newest first, and requests each
     * page only when you get to it. `$limit` is how many a page has, not how many you get in all.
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
     * Returns a test email, with its text, HTML, attachments and events.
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
     * Downloads the bytes of one attachment, by its `index` in the email. That may not be its place in the list you sent:
     * the images that the HTML shows come first.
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
     * Deletes every test email of your team for good. `deleted` is how many there were.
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
