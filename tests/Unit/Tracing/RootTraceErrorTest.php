<?php

use AgenticGraph\Vector\Exceptions\VectorConnectionException;
use AgenticGraph\Vector\Exceptions\VectorEmbeddingException;
use AgenticGraph\Vector\Facades\Vector;
use AgenticGraph\Vector\Tests\Support\RecordingTraceExporter;
use AgenticGraph\Vector\Tracing\TraceSpan;
use AgenticGraph\Vector\ValueObjects\CollectionDefinition;
use AgenticGraph\Vector\ValueObjects\Document;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Shahzad\AgenticGraph\Tracing\Contracts\TracerExporter;
use Shahzad\AgenticGraph\Tracing\Tracer;

beforeEach(function () {
    config()->set('agenticgraph.tracing.enabled', true);
    config()->set('vector.default', 'memory');
    app()->singleton(Tracer::class);
    app()->instance(TracerExporter::class, $this->exporter = new RecordingTraceExporter);
});

/** vector:migrate whose embedding provider refuses the request and repeats the document in its answer. */
function migrateWithProviderError(): int
{
    config()->set('vector.embeddings.providers.broken', ['driver' => 'prism', 'provider' => 'openai', 'model' => 'm', 'dimensions' => 3, 'api_key' => 'fake', 'retries' => 0]);
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'refused: card-4111', 'type' => 'invalid']], 400)]);
    Vector::store()->createCollection(new CollectionDefinition('cards', dimensions: 8));
    Vector::store()->collection('cards')->upsert([new Document('1', 'card-4111')]);

    return Artisan::call('vector:migrate', ['alias' => 'cards', '--embeddings' => 'broken', '--dimensions' => 3, '--reembed' => true]);
}

it('sends the error of a root trace by the rule and the setting of core', function (string $mode, array $error) {
    config()->set('agenticgraph.tracing.capture.errors', $mode);

    expect(fn () => TraceSpan::rootTrace('vector:migrate', fn () => throw new VectorConnectionException('SQL: values (card-4111)')))
        ->toThrow(VectorConnectionException::class, 'card-4111');

    expect($this->exporter->calls[1][1]['error'])->toBe(['type' => VectorConnectionException::class] + $error)
        ->and($this->exporter->calls[1][1]['status_code'])->toBe('ERROR');
})->with([
    'message' => ['message', ['message' => 'Message not sent']],
    'class' => ['class', []],
    'control: full' => ['full', ['message' => 'SQL: values (card-4111)']],
]);

it('sends the class only with a core that has no rule for a system error', function () {
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/Support/root-trace-without-core-rule.php'), $output, $exit);

    expect($exit)->toBe(0)->and($output)->toBe(['{"type":"RuntimeException"}']);
});

it('keeps the document text of a failed vector:migrate out of the root span, not out of the console', function () {
    expect(migrateWithProviderError())->toBe(1)
        ->and($this->exporter->calls[1][1]['error']['type'])->toBe(VectorEmbeddingException::class)
        ->and(json_encode($this->exporter->calls[1][1]))->not->toContain('card-4111')
        ->and(Artisan::output())->toContain('card-4111');
});

it('reports the full error of a failed vector:migrate to the log', function () {
    Exceptions::fake();

    migrateWithProviderError();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (VectorEmbeddingException $e): bool => str_contains($e->getMessage(), 'card-4111'));
});

it('control: does not report a refused vector:migrate', function () {
    Exceptions::fake();

    expect(Artisan::call('vector:migrate', ['alias' => 'no_such_collection', '--dimensions' => 3]))->toBe(1);

    Exceptions::assertNothingReported();
});
