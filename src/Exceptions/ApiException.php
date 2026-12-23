<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * The API refused the request: `errorCode` and the message say why, and `fields` where.
 */
final class ApiException extends SendOinkException {}
