<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Tracing;

/**
 * Test-only stub of agenticgraph's CaptureDepth (core 0.11): the error block that TraceSpan asks for. Every exception
 * counts as a system error here; core decides which ones are.
 */
final class CaptureDepth
{
    /**
     * @return array{type: string, message?: string}
     */
    public static function exception(\Throwable $e, ?callable $code = null): array
    {
        return match (config('agenticgraph.tracing.capture.errors', 'message')) {
            'class' => ['type' => $e::class],
            'full' => ['type' => $e::class, 'message' => $e->getMessage()],
            default => ['type' => $e::class, 'message' => 'Message not sent'],
        };
    }
}
