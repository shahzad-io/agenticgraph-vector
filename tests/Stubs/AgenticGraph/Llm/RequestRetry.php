<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Llm;

/**
 * Test-only stub of agenticgraph's RequestRetry (core 0.9): the time rule that HttpRetry asks before a retry.
 */
final class RequestRetry
{
    /** Seconds left for the run or job. Null: no known limit. */
    public static ?int $secondsLeft = null;

    public static function timeoutInTimeLeft(int|float $timeout, int $delayMs = 0): int|float|null
    {
        if (self::$secondsLeft === null) {
            return $timeout;
        }
        $left = self::$secondsLeft - 2 - (int) ceil($delayMs / 1000);

        return $left < min($timeout, 10) ? null : min($timeout, $left);
    }
}
