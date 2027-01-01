<?php

use AgenticGraph\Vector\EmbeddingsManager;
use AgenticGraph\Vector\Providers\PrismEmbeddingProvider;
use AgenticGraph\Vector\Rerankers\ApiReranker;
use AgenticGraph\Vector\Rerankers\PrismReranker;
use AgenticGraph\Vector\Stores\QdrantStore;
use AgenticGraph\Vector\Support\HttpRetry;
use AgenticGraph\Vector\Support\MetadataValidator;
use AgenticGraph\Vector\Support\Redactor;
use AgenticGraph\Vector\ValueObjects\SearchHit;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

// No user, password, token or key in an error message of the package, nor in one of its previous exceptions.

const SECRETS = ['svc-user', 'p4ss-word', 'tok-in-query', 'key-of-service'];
const SECRET_URL = 'http://svc-user:p4ss-word@127.0.0.1:1/v1?token=tok-in-query';

beforeEach(function () {
    config()->set('prism.providers.openai', ['url' => SECRET_URL, 'api_key' => 'key-of-service']);
});

/** @return list<Throwable> the exception and all previous ones */
function thrownChain(Closure $call): array
{
    try {
        $call();
    } catch (Throwable $exception) {
        for ($chain = []; $exception !== null; $exception = $exception->getPrevious()) {
            $chain[] = $exception;
        }

        return $chain;
    }

    throw new RuntimeException('The call did not fail.');
}

/** Each call that sends HTTP, with the secrets in its own config. @return array<string, Closure(string): mixed> */
function httpCalls(): array
{
    $hits = [new SearchHit(id: '1', content: 'text', score: 1.0)];

    return [
        'qdrant' => fn (string $url) => (new QdrantStore(['url' => $url, 'api_key' => 'key-of-service', 'retries' => 0], app(EmbeddingsManager::class), new MetadataValidator, 'q'))->fetch('docs', ['1']),
        'embeddings' => fn (string $url) => (new PrismEmbeddingProvider(['provider' => 'openai', 'model' => 'm', 'api_key' => 'key-of-service', 'url' => $url, 'retries' => 0]))->embed('text'),
        'embeddings, url and key of prism' => fn (string $url) => (new PrismEmbeddingProvider(['provider' => 'openai', 'model' => 'm', 'retries' => 0]))->embed('text'),
        'prism reranker' => fn (string $url) => (new PrismReranker('r', ['provider' => 'openai', 'model' => 'm', 'api_key' => 'key-of-service', 'url' => $url, 'retries' => 0]))->rerank('q', $hits, 1),
        'prism reranker, url and key of prism' => fn (string $url) => (new PrismReranker('r', ['provider' => 'openai', 'model' => 'm', 'retries' => 0]))->rerank('q', $hits, 1),
        'cohere reranker' => fn (string $url) => (new ApiReranker('cohere', 'r', ['model' => 'm', 'api_key' => 'key-of-service', 'retries' => 0]))->rerank('q', $hits, 1),
    ];
}

it('has no secret in the messages of a failed request', function (string $call, Closure|PromiseInterface|null $answer, string $url) {
    // Null: a real request to a closed port, so that the text is the one of cURL, Guzzle and Laravel.
    $answer === null ? Http::allowStrayRequests() : Http::fake(['*' => $answer instanceof Closure ? $answer() : $answer]);
    $answer === null && $call === 'cohere reranker' && Http::fake(['*' => Http::failedConnection('cURL error 7 for http://svc-user:p4ss-word@api.cohere.com/v2/rerank?key=key-of-service')]);

    config()->set('prism.providers.openai.url', $url);
    $chain = thrownChain(fn () => httpCalls()[$call]($url));

    // The failure of the request itself, not a mistake of this test.
    expect($chain[0]->getMessage())->toMatch('/^(Store \[q\]|Embedding generation failed: |Reranker \[r\] failed: |Unable to parse URI)/');
    foreach ($chain as $exception) {
        foreach (SECRETS as $secret) {
            expect($exception->getMessage())->not->toContain($secret);
        }
    }
})->with(array_keys(httpCallNames()))->with([
    'no connection' => [null, SECRET_URL],
    'an answer that repeats the request' => [fn () => Http::response(['error' => ['message' => 'refused key-of-service at '.SECRET_URL, 'type' => 'x'], 'status' => ['error' => 'refused key-of-service at '.SECRET_URL]], 401), SECRET_URL],
    'a text answer, cut in the key' => [fn () => Http::response(str_repeat('x', 113).' key-of-service', 500), SECRET_URL],
    'a 429' => [fn () => Http::response('slow down key-of-service '.SECRET_URL, 429), SECRET_URL],
    'a password with an @ and a /' => [null, 'http://svc-user:p4ss-word/@x@127.0.0.1:1/v1?token=tok-in-query'],
    'a url that does not parse' => [null, 'http://svc-user:p4ss-word@127.0.0.1:port/v1?token=tok-in-query'],
]);

/** @return array<string, true> */
function httpCallNames(): array
{
    return array_fill_keys(['qdrant', 'embeddings', 'embeddings, url and key of prism', 'prism reranker', 'prism reranker, url and key of prism', 'cohere reranker'], true);
}

it('keeps the host, the path, the type and the status of the error', function () {
    Http::fake(['*' => Http::response(['status' => ['error' => 'disk is full']], 500)]);
    $chain = thrownChain(fn () => httpCalls()['qdrant'](SECRET_URL));

    expect($chain[0]->getMessage())->toBe('Store [q]: disk is full');

    $chain = thrownChain(fn () => httpCalls()['embeddings']('https://svc-user:p4ss-word@h.test/v1'));
    expect($chain[0]->getMessage())->toContain('(configured url: https://***@h.test/v1)')
        ->and(HttpRetry::status(HttpRetry::cause($chain[0], null)))->toBe(500);

    Http::swap(new Factory);
    Http::allowStrayRequests();
    $chain = thrownChain(fn () => httpCalls()['qdrant'](SECRET_URL));

    expect($chain[0]->getMessage())->toStartWith('Store [q] could not reach Qdrant at http://***@127.0.0.1:1/v1?***: cURL error 7')
        ->and($chain[1])->toBeInstanceOf(ConnectionException::class)
        ->and($chain[0]->getMessage())->toContain($chain[1]->getMessage());
});

it('removes the secrets of any form, and nothing else', function (string $text, string $clean) {
    expect(Redactor::text($text, ['url' => 'https://me%40x:p%2Fw-1@h.test/v1?key=abcd%20e&list[]=item-1#frag', 'api_key' => 'sk-"1/2"', 'model' => 'gpt-model', 'access_token' => 'tok-9']))->toBe($clean);
})->with([
    'another url' => ['see https://a:b@c.test/x?y=z, then http://d.test/e', 'see https://***@c.test/x?*** then http://d.test/e'],
    'a url in a json text' => ['{"u":"https:\\/\\/a:b@c.test\\/x?y=z","n":1}', '{"u":"https:\\/\\/***@c.test\\/x?***","n":1}'],
    'decoded and encoded values' => ['me@x p/w-1 p%2Fw-1 abcd e abcd+e item-1', '*** *** *** *** *** ***'],
    'a key in json' => ['{"k":"sk-\\"1\\/2\\""} tok-9', '{"k":"***"} ***'],
    'control: no url, no secret' => ['model gpt-model: 429 at 10:30, a@b.test', 'model gpt-model: 429 at 10:30, a@b.test'],
]);

it('has no secret after the http library writes its message again', function () {
    Http::fake(['*' => Http::response('refused key-of-service', 500)]);
    $cause = HttpRetry::cause(thrownChain(fn () => httpCalls()['embeddings'](SECRET_URL))[0], null);

    $cause->report();

    expect($cause->getMessage())->toContain('refused ***')->not->toContain('key-of-service');
});
