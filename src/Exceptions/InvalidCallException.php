<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * The call is wrong, or the client's settings are, and nothing was sent: a mistake to put right in the code that calls.
 */
final class InvalidCallException extends SendOinkException {}
