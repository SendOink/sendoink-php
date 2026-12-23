<?php

declare(strict_types=1);

namespace SendOink\Internal;

use SendOink\ErrorCode;
use SendOink\Exceptions\ApiException;
use SendOink\Exceptions\SendOinkException;
use SendOink\Exceptions\TransportException;

/**
 * How one try of a request ended, when not well.
 *
 * @internal
 */
final class Failure
{
    /**
     * A 429 that waiting some seconds does not end.
     */
    private const LIMITS_OF_THE_PLAN = [ErrorCode::DAILY_QUOTA_EXCEEDED, ErrorCode::MONTHLY_QUOTA_EXCEEDED, ErrorCode::PLAN_LIMIT_REACHED];

    /**
     * @param  array<array-key, list<string>>  $fields
     */
    public function __construct(
        private readonly string $code,
        private readonly string $message,
        private readonly ?int $status = null,
        private readonly array $fields = [],
        public readonly ?int $retryAfter = null,
        private readonly bool $neverLeft = false,
    ) {}

    /**
     * Whether the API may have done what it was asked: anything but a 4xx, which is how a request is told that it was not, or
     * a request that never left. By the status and not by the code, which is the API's to choose.
     */
    public function mayHaveBeenDone(): bool
    {
        return ! $this->neverLeft && ($this->status === null || $this->status < 400 || $this->status >= 500);
    }

    public function isWorthAnotherTry(bool $isRepeatable): bool
    {
        return match (true) {
            $this->status === 429 => ! in_array($this->code, self::LIMITS_OF_THE_PLAN, true),
            $this->neverLeft => true,
            $this->isRedirect() => false,
            default => $isRepeatable && $this->mayHaveBeenDone(),
        };
    }

    public function exception(?string $idempotencyKey, bool $outcomeUnknown): SendOinkException
    {
        $isRefusal = $this->status !== null && $this->status >= 400;
        $class = $isRefusal ? ApiException::class : TransportException::class;

        return new $class($this->code, $this->message, $this->status, $this->fields, $this->retryAfter, $idempotencyKey, $outcomeUnknown);
    }

    private function isRedirect(): bool
    {
        return $this->status !== null && $this->status >= 300 && $this->status < 400;
    }
}
