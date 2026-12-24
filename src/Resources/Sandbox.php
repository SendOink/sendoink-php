<?php

declare(strict_types=1);

namespace SendOink\Resources;

use SendOink\Internal\Transport;

/**
 * Where the emails that you send with a test key stay, and nobody receives them: https://sendoink.com/docs/sandbox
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
