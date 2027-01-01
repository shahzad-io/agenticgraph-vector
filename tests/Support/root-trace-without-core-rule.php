<?php

// Run by RootTraceErrorTest in its own process: core 0.9 and 0.10 have CaptureDepth, but not its exception(). The
// process of the suite has the stub of core 0.11. Prints the error of the root span of a failed root trace.

use AgenticGraph\Vector\Tests\Support\RecordingTraceExporter;
use AgenticGraph\Vector\Tracing\TraceSpan;
use Illuminate\Config\Repository;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\Tracer;

require __DIR__.'/../../vendor/autoload.php';

eval('namespace Shahzad\AgenticGraph\Tracing; final class CaptureDepth { public static function error(?string $type, ?string $message): array { return ["type" => $type, "message" => $message]; } }');

app()->instance('config', new Repository(['agenticgraph' => ['tracing' => ['enabled' => true]]]));
app()->singleton(Tracer::class);
app()->instance(TracerExporter::class, $exporter = new RecordingTraceExporter);

try {
    TraceSpan::rootTrace('vector:migrate', fn () => throw new RuntimeException('card-4111'));
} catch (RuntimeException) {
}

echo json_encode($exporter->calls[1][1]['error']);
