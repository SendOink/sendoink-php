<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * The request is not a webhook of SendOink's, or it is an old one: answer it with a 401, and do nothing it says.
 */
final class WebhookException extends SendOinkException {}
