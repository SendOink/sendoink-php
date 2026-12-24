<?php

declare(strict_types=1);

namespace SendOink;

use SendOink\Exceptions\InvalidCallException;

/**
 * Makes the `attachments` of an email. The API reads the content of a file in base64, and these methods encode it for you.
 *
 * A file with a public URL needs neither of them: `['filename' => 'invoice.pdf', 'path' => 'https://...']`.
 *
 * @phpstan-type AttachedFile array{filename: string, content: string, content_type?: string, content_id?: string}
 */
final class Attachment
{
    /**
     * Makes an attachment of a file on this server.
     *
     * @param  ?string  $filename  The file's own name when null. An upload has a temporary one: pass the name it came with.
     * @param  ?string  $contentType  SendOink takes it from the filename when null.
     * @param  ?string  $contentId  For an image that the HTML shows with `cid:` and this id.
     * @return AttachedFile
     *
     * @throws InvalidCallException if the file cannot be read.
     */
    public static function fromFile(string $path, ?string $filename = null, ?string $contentType = null, ?string $contentId = null): array
    {
        // A folder opens as a file does on Linux, and has nothing in it.
        $bytes = is_file($path) ? @file_get_contents($path) : false;

        if ($bytes === false) {
            throw new InvalidCallException(ErrorCode::INVALID_REQUEST, "Could not read the file to attach: {$path}");
        }

        return self::fromBytes($bytes, $filename ?? basename($path), $contentType, $contentId);
    }

    /**
     * Makes an attachment of the bytes of a file, such as a PDF that your code has just made.
     *
     * @param  ?string  $contentType  SendOink takes it from the filename when null.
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
}
