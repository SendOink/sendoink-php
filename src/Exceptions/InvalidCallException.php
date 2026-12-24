<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * The call or the client's settings are wrong, and nothing was sent. The mistake is on this server: in its code or in its
 * settings.
 */
final class InvalidCallException extends SendOinkException {}
