<?php

/**
 * PHP looks for a function in the namespace of whoever calls it before its own, so these are the ones the library calls.
 */

declare(strict_types=1);

namespace SendOink\Internal
{
    use SendOink\Tests\Support\Clock;

    function hrtime(bool $asNumber): int|float
    {
        return Clock::$isReal ? \hrtime(true) : (int) round(Clock::$slept * 1e9);
    }

    function usleep(int $microseconds): void
    {
        Clock::$sleeps[] = $microseconds;
        Clock::$slept += $microseconds / 1e6 * Clock::$wokenAfter;

        if (Clock::$isReal) {
            \usleep($microseconds);
        }
    }

    function time(): int
    {
        return Clock::$time ?? \time();
    }

    function random_int(int $least, int $most): int
    {
        return Clock::$dice === null ? \random_int($least, $most) : $least + (int) round(($most - $least) * Clock::$dice);
    }
}

namespace SendOink
{
    use SendOink\Tests\Support\Clock;

    function time(): int
    {
        return Clock::$time ?? \time();
    }
}

// The examples of the README are run here.

namespace SendOink\Tests\Example
{
    use SendOink\Tests\Support\Clock;

    function time(): int
    {
        return Clock::$time ?? \time();
    }

    function sleep(int $seconds): void
    {
        Clock::$slept += $seconds;
        Clock::$time = time() + $seconds;
    }
}
