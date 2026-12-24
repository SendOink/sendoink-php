<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Internal\Transport;

/**
 * What you send with a test key stays here, and nobody receives it: https://sendoink.com/docs/sandbox
 */
final class Sandbox
{
    /** The test emails, for your tests to find and read. */
    public readonly SandboxEmails $emails;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->emails = new SandboxEmails($transport);
    }
}
