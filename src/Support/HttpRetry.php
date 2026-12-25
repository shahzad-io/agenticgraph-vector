<?php

declare(strict_types=1);

namespace AgenticGraph\Vector\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The retry rule for embedding, rerank and Qdrant read requests, decided on the raw HTTP client exception (before
 * Prism maps it): 408, 429, 5xx (529 included) and connection errors or timeouts retry; every other status does not.
 */
final class HttpRetry
{
    /** Core 0.9 and later: its timeoutInTimeLeft() knows how long another request may take in this run or job. */
    private const CORE_RETRY_CLASS = 'Shahzad\AgenticGraph\Llm\RequestRetry';

    public static function retryable(?Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        $status = self::status($exception);

        return $status === 408 || $status === 429 || $status >= 500;
    }

    public static function status(?Throwable $exception): ?int
    {
        return $exception instanceof RequestException ? $exception->response->status() : null;
    }

    /**
     * The raw HTTP exception behind $exception (it or a previous one), else $fallback: the last one the retry
     * callback saw, for errors Prism maps without keeping the cause (429, 529, 413).
     */
    public static function cause(Throwable $exception, ?Throwable $fallback): ?Throwable
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException || $cause instanceof ConnectionException) {
                return $cause;
            }
        }

        return $fallback;
    }

    /**
     * The `when` of a Laravel HTTP retry: shouldRetry(), and the retry can end in the time that core gives. The next
     * try gets the shorter timeout. Without core 0.9 no limit is known, so the timeout and the retries are the limit.
     */
    public static function allows(Throwable $exception, PendingRequest $request, int $retryAfterMaxMs, int $longestWaitMs): bool
    {
        if (! self::shouldRetry($exception, $retryAfterMaxMs)) {
            return false;
        }

        $timeout = self::timeoutInTimeLeft($request->getOptions()['timeout'], max($longestWaitMs, self::retryAfterMs($exception)));

        if ($timeout === null) {
            return false;
        }

        $request->timeout($timeout);

        return true;
    }

    /**
     * The timeout of a retry after $waitMs, cut to the time that core gives. Null: no time for a useful retry.
     * Every retry loop of this package asks this before it waits.
     */
    private static function timeoutInTimeLeft(int|float $timeout, int $waitMs): int|float|null
    {
        return class_exists(self::CORE_RETRY_CLASS) ? (self::CORE_RETRY_CLASS)::timeoutInTimeLeft($timeout, $waitMs) : $timeout;
    }

    /**
     * Whether a request retries: the error is retryable and the server's Retry-After, if any, is at most
     * $retryAfterMaxMs. A longer Retry-After fails the request (still retryable) rather than sleeping.
     */
    public static function shouldRetry(?Throwable $exception, int $retryAfterMaxMs): bool
    {
        return self::retryable($exception) && self::retryAfterMs($exception) <= $retryAfterMaxMs;
    }

    /**
     * Milliseconds before retry $retry (1-based): a random wait between half and all of sleep x 2^(retry - 1),
     * or the provider's Retry-After when that is longer.
     */
    public static function delayMs(int $retry, int $sleepMs, ?Throwable $exception = null): int
    {
        $ceiling = $sleepMs * 2 ** max(0, $retry - 1);

        return max(random_int(intdiv($ceiling, 2), $ceiling), self::retryAfterMs($exception));
    }

    /**
     * Run $attempt (given the seconds left) until it returns, fails with a non-retryable error, has used
     * $retries retries, or the next try (after its wait, Retry-After included) would start past the $budget
     * seconds or cannot end in the time that core gives; then its last error is thrown.
     * So the whole call, sleeps included, ends within the budget plus connection teardown.
     *
     * @template TReturn
     *
     * @param  callable(float): TReturn  $attempt
     * @return TReturn
     */
    public static function withinBudget(float $budget, int $retries, int $sleepMs, callable $attempt): mixed
    {
        $deadline = hrtime(true) + (int) ($budget * 1e9);

        for ($retry = 1; ; $retry++) {
            try {
                return $attempt(max(0.001, ($deadline - hrtime(true)) / 1e9));
            } catch (Throwable $exception) {
                $cause = self::cause($exception, null);
                $sleep = self::delayMs($retry, $sleepMs, $cause);
                $next = hrtime(true) + $sleep * 1_000_000;
                $seconds = $retry > $retries || ! self::retryable($cause) || $next >= $deadline
                    ? null
                    : self::timeoutInTimeLeft(($deadline - $next) / 1e9, $sleep);

                if ($seconds === null) {
                    throw $exception;
                }

                $deadline = min($deadline, $next + (int) ($seconds * 1e9));
                Sleep::usleep($sleep * 1000);
            }
        }
    }

    private static function retryAfterMs(?Throwable $exception): int
    {
        $header = $exception instanceof RequestException ? trim($exception->response->header('Retry-After')) : '';

        if ($header === '') {
            return 0;
        }

        $seconds = is_numeric($header) ? (float) $header : (float) ((strtotime($header) ?: time()) - time());

        return max(0, (int) ceil($seconds * 1000));
    }
}
