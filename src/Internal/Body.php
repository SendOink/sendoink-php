<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\InvalidCallException;

/**
 * The bodies of the requests. PHP has one array for what JSON writes in two ways: a list whose keys have a hole in them, as
 * array_filter() leaves, would arrive as an object, and an object with nothing in it as a list.
 *
 * @internal
 */
final class Body
{
    /** The fields that are lists, and one as it should be, for whoever wrote something else. */
    private const LISTS = [
        'to' => self::ADDRESSES,
        'cc' => self::ADDRESSES,
        'bcc' => self::ADDRESSES,
        'reply_to' => self::ADDRESSES,
        'tags' => "[['name' => 'order', 'value' => '1042']]",
        'attachments' => "[SendOink\\Attachment::fromFile('invoice.pdf')]",
        'variables' => "[['key' => 'NAME', 'fallback_value' => 'there']]",
        'events' => "['email.delivered', 'email.bounced']",
    ];

    private const ADDRESSES = "['Leo Martins <leo@example.com>', 'ana@example.com']";

    /** What base64 is written with, and the line breaks some put in it. */
    private const BASE64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/= \t\r\n";

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function fields(#[\SensitiveParameter] array $fields): string
    {
        return Json::encode((object) self::listed(self::named(self::plain($fields))));
    }

    /**
     * @param  array<array-key, mixed>  $email
     * @param  string  $right  How the idempotency key is given to this method.
     */
    public static function email(#[\SensitiveParameter] array $email, string $right): string
    {
        return Json::encode((object) self::sendable(self::plain($email), $right));
    }

    /**
     * @param  array<array-key, mixed>  $emails
     */
    public static function emails(#[\SensitiveParameter] array $emails, string $right): string
    {
        $list = [];

        foreach (self::plain($emails) as $key => $email) {
            if (! is_int($key) || ! is_array($email)) {
                throw self::refused("Expected a list of emails: [['from' => ..., 'to' => ...], ...].");
            }

            $list[] = (object) self::sendable($email, $right, "{$key}.");
        }

        return Json::encode($list);
    }

    /**
     * An email with nothing in it that the API would pass over, or read in another way than it was meant.
     *
     * @param  array<array-key, mixed>  $email
     * @return array<array-key, mixed>
     */
    private static function sendable(#[\SensitiveParameter] array $email, string $right, string $at = ''): array
    {
        $email = self::listed(self::named($email), $at);

        $headers = is_array($email['headers'] ?? null) ? $email['headers'] : [];

        if (array_filter(array_keys($headers), is_int(...)) !== []) {
            throw self::refused("{$at}headers must be an array with the header names as keys, such as ['X-Entity-Ref-ID' => 'order-1042'].");
        }

        // Among its headers, the names by which the API knows a key. Any other is a header of the email, and goes with it.
        $misplaced = self::given($email, '/^idempotency[-_]?key$/i') ?? self::given($headers, '/^(?:sendoink-|resend-)?idempotency-key$/i');

        if ($misplaced !== null) {
            throw self::refused("{$misplaced} is inside the email, where it has no effect. Pass it beside the email: {$right}.");
        }

        if (is_array($email['headers'] ?? null)) {
            $email['headers'] = (object) $headers;
        }

        if (is_array($email['template'] ?? null) && is_array($email['template']['variables'] ?? null)) {
            $email['template']['variables'] = (object) $email['template']['variables'];
        }

        foreach (is_array($email['attachments'] ?? null) ? $email['attachments'] : [] as $index => $attachment) {
            $content = is_array($attachment) ? $attachment['content'] ?? null : null;

            // false is a file that could not be read. What passes for base64 and is not one, nobody can tell.
            if ($content !== null && (! is_string($content) || strspn($content, self::BASE64) !== strlen($content))) {
                throw self::refused("{$at}attachments.{$index}.content is not base64. SendOink\\Attachment::fromFile() and ::fromBytes() encode it for you.");
            }
        }

        return $email;
    }

    /**
     * The fields with their lists as lists.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private static function listed(#[\SensitiveParameter] array $fields, string $at = ''): array
    {
        foreach (self::LISTS as $name => $example) {
            $list = $fields[$name] ?? null;

            if (! is_array($list)) {
                continue;
            }

            if (array_filter(array_keys($list), is_string(...)) !== []) {
                throw self::refused("{$at}{$name} must be a list, such as {$example}.");
            }

            $fields[$name] = array_values($list);
        }

        return $fields;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private static function named(#[\SensitiveParameter] array $fields): array
    {
        if ($fields !== [] && array_is_list($fields)) {
            throw self::refused("Expected an array with the field names as keys, such as ['name' => ...], but got a list.");
        }

        return $fields;
    }

    /**
     * The first field of this name that has a value.
     *
     * @param  array<array-key, mixed>  $fields
     */
    private static function given(#[\SensitiveParameter] array $fields, string $name): ?string
    {
        foreach ($fields as $field => $value) {
            if ($value !== null && preg_match($name, (string) $field) === 1) {
                return (string) $field;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function plain(#[\SensitiveParameter] array $given): array
    {
        $plain = Json::plain($given);

        assert(is_array($plain));

        return $plain;
    }

    private static function refused(string $message): InvalidCallException
    {
        return new InvalidCallException(ErrorCode::INVALID_REQUEST, $message);
    }
}
