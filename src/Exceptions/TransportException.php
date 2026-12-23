<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * No answer of the API's came back: the connection failed, it took too long, or something on the way answered instead.
 */
final class TransportException extends SendOinkException {}
