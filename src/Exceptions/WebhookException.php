<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * A request that you received did not pass the webhook check: respond with a 401, and do nothing that it says. A genuine one
 * fails too, when the clock of this server is off or the secret is of another endpoint.
 */
final class WebhookException extends SendOinkException {}
