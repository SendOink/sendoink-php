<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * No valid response came back from the API: the connection failed, it took too long, or something in between, such as a
 * proxy, responded instead.
 */
final class TransportException extends SendOinkException {}
