<?php

declare(strict_types=1);

namespace SendOink\Exceptions;

/**
 * The API returned an error: a 4xx or a 5xx. `errorCode` and the message say what went wrong and, for `validation_error`,
 * `fields` says where.
 */
final class ApiException extends SendOinkException {}
