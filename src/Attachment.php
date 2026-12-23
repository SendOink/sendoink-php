<?php

declare(strict_types=1);

namespace SendOink;

use SendOink\Exceptions\InvalidCallException;

/**
 * Files to put in the `attachments` of an email. The API takes them as base64, and PHP has one type for bytes and for text,
 * so nothing can tell which of them a string is: these two are given the one and write the other.
 *
 * A file with a public address needs neither: `['filename' => 'invoice.pdf', 'path' => 'https://...']`.
 *
 * @phpstan-type AttachedFile array{filename: string, content: string, content_type?: string, content_id?: string}
 */
final class Attachment
{
    /**
     * A file of this server.
     *
     * @param  ?string  $filename  Its own when null. An upload has a made up one: give it the name it came with.
     * @param  ?string  $contentType  Taken from the filename when null.
     * @param  ?string  $contentId  For an image that the HTML shows with `cid:` and this id.
     * @return AttachedFile
     *
     * @throws InvalidCallException when it cannot be read.
     */
    public static function fromFile(string $path, ?string $filename = null, ?string $contentType = null, ?string $contentId = null): array
    {
        // A folder opens as a file does on Linux, and has nothing in it.
        $bytes = is_file($path) ? @file_get_contents($path) : false;

        if ($bytes === false) {
            throw new InvalidCallException(ErrorCode::INVALID_REQUEST, "The file to attach cannot be read: {$path}");
        }

        return self::fromBytes($bytes, $filename ?? self::nameOf($path), $contentType, $contentId);
    }

    /**
     * What a file holds, such as a PDF just made.
     *
     * @param  ?string  $contentType  Taken from the filename when null.
     * @param  ?string  $contentId  For an image that the HTML shows with `cid:` and this id.
     * @return AttachedFile
     */
    public static function fromBytes(#[\SensitiveParameter] string $bytes, string $filename, ?string $contentType = null, ?string $contentId = null): array
    {
        return [
            'filename' => $filename,
            'content' => base64_encode($bytes),
            ...($contentType === null ? [] : ['content_type' => $contentType]),
            ...($contentId === null ? [] : ['content_id' => $contentId]),
        ];
    }

    /**
     * The end of a path. PHP's basename() goes by the server's locale, and may leave letters out.
     */
    private static function nameOf(string $path): string
    {
        return (string) preg_replace(DIRECTORY_SEPARATOR === '\\' ? '~\A.*[/\\\\]~s' : '~\A.*/~s', '', $path);
    }
}
