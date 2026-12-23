<?php

declare(strict_types=1);

namespace SendOink\Tests\Support;

/**
 * The time as the library sees it. It stands still in the tests, but for what the library sleeps.
 */
final class Clock
{
    /** The seconds slept since the test began. */
    public static float $slept = 0;

    /** @var list<int> Each sleep, in microseconds. */
    public static array $sleeps = [];

    /** What the clock on the wall says; null for this computer's. */
    public static ?int $time = null;

    /** Whether it really sleeps. */
    public static bool $isReal = false;

    /** What random_int() gives: null for a number of its own, or 0 to 1 for how far it is between the least and the most. */
    public static ?float $dice = null;

    /** How much of each sleep goes by before something wakes it: a signal does. */
    public static float $wokenAfter = 1;

    public static function reset(): void
    {
        self::$slept = 0;
        self::$sleeps = [];
        self::$time = null;
        self::$isReal = false;
        self::$dice = null;
        self::$wokenAfter = 1;
    }
}
