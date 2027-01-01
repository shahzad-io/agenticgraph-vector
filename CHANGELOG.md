# Changelog

All notable changes to `agenticgraph/vector` will be documented in this file.

## 0.3.1 - 2027-01-01

Less text in traces and error messages. No new setting, and no change for a call that works.

### Fixed

- **A failed `vector:migrate` no longer sends its full error to the trace.** The root span had the message with SQL values and document text, also with `AGENTICGRAPH_CAPTURE_ERRORS=class`. It now follows `tracing.capture.errors` of the core, as the other spans do. All versions from 0.1.0 had this fault. Traces that were already sent keep the text.
- **No user, password, token or key in an error message.** Qdrant, embedding and reranker errors had the configured URL as it is, and a service can repeat the key that it got. These values are now `***`, also in the previous exceptions. The host and the path stay.
- **`vector:migrate` writes a failure of the database or of a service to the log**, one time and with the full message. It was only on the console, so a scheduled run could lose it. A refusal, for example an unknown collection, is still only on the console.

### Before you update

- **With core 0.9 or 0.10, set `AGENTICGRAPH_CAPTURE_ERRORS=class` or update to core 0.11.** The default `message` of those cores sends the full message of every exception in their own spans, SQL values and document text included. Vector cannot change that.
- **An error tracker that is connected to Laravel's `report()` now also gets the errors of `vector:migrate`.**
- A log, `failed_jobs` and the stored errors of a queued ingest (`vector_ingest_runs`) can hold document text, as before.
- With a core older than 0.11, or with Prism alone, catch the errors of Vector in a tool, or the model gets the full message: [Errors in a tool](https://agenticgraph.dev/docs/vector-reference-exceptions#errors-in-a-tool).

## 0.3.0 - 2026-12-25

A short outage of Qdrant or of the embedding provider no longer fails a search. The default behavior changes, so `^0.2` does not install this version.

**Made for core 0.9.** Core 0.9 runs a failed node once, and these retries take the place of the node retries. Update both together: `composer require agenticgraph/agenticgraph:^0.9 agenticgraph/vector:^0.3 -W`. The core stays optional.

**With core 0.8 or older, stay on `^0.2.3`.** Composer refuses 0.3.0 there: see [With an older core](#with-an-older-core).

### Added

- **A failed Qdrant read is sent again, up to 3 times**, after a 408, a 429, a 5xx, a timeout or a connection error: search, fetch, `listIds()`, counts and the collection record. The waits are 0.5 to 1, 1 to 2 and 2 to 4 seconds, or a `Retry-After` of up to 10 seconds. A write is never sent again, because one that timed out may have been applied. `healthCheck()` has no retry.
- `stores.qdrant.retries` (`VECTOR_QDRANT_RETRIES`, default `3`, `0` turns it off). A published config needs no change.
- **With core 0.9, retries stay in the time of the job.** No embedding, Qdrant or rerank retry starts that cannot end before the queue worker stops the job or the lease of the run ends, and its timeout is cut to the time that is left.

### Changed

- **A Composer conflict with core below 0.9.** An app without the core, and an app with a development branch of it, install as before.
- **Embedding retries are longer:** 3 retries (it was 2), a first wait of 1000 ms (500) and a `Retry-After` of up to 10000 ms (2000). A published `config/vector.php` keeps its own values: change `retries`, `retry_sleep_ms` and `retry_after_max_ms` there.
- A 408 is a temporary error, for embeddings and rerankers too.
- The locked development dependencies have the current security updates. The version ranges of the package do not change.
- In a batch job of a queued ingest the Qdrant reads have no retries, like the embedding request: the job retries the batch.

### Before you update

- **Remove other retries around a search, or set the new ones to 0.** They multiply. With core 0.9 and no node retries, one request that always fails is sent up to 4 times, and a search with an embedding sends up to 12 requests.
- **Without core 0.9 the package does not know when a job must end.** The longest time is about 127 seconds for an embedding request (it was about 92) and about 47 seconds for a Qdrant read (it was 10). If a job or a web request has less time, lower `timeout` or `retries`.

### With an older core

Composer refuses 0.3.0 next to core 0.8 or older, because the retries are not safe there:

- **They multiply with the node retries**, which are 3 by default before core 0.9. One request that always fails is sent up to 16 times (0.2.3: 4 for a Qdrant search, 12 for an embedding), and a search with an embedding sends up to 36 requests.
- **They do not know the time of the job.** The queue worker can kill the job during a retry.

Use `^0.2.3` there. `composer require agenticgraph/vector` without a version picks it for you.

## 0.2.3 - 2026-12-16

### Changed

- Allow `prism-php/prism` `^0.103.0` next to `^0.102.0`. Core 0.7 needs Prism 0.103; older core versions keep Prism 0.102. Embeddings, reranking and search do not change: the suite gives the same results on both Prism versions.
- CI tests both Prism lines.

## 0.2.2 - 2026-12-11

### Fixed

- Apply the same HNSW scan defaults on pgvector 0.8 and 1.0. Honor the caller's or store's scan mode, including `off` on the filtered index path.

### Changed

- Test against pgvector 0.8.3 and 1.0.0 and log the installed extension version.
- Refresh locked dependencies to resolve Composer audit advisories.
- Document core 0.5.x and 0.6.x compatibility and refresh the Boost skill's docs reference.
- Restore the Qdrant URL after tests that change it.

## 0.2.1 - 2026-11-27

### Changed

- **Boost skill:** `docs-sha` points to the docs of this release.
- **README:** the compatibility table lists core 0.4.x, stream client 0.2.x and vector 0.2.x.

## 0.2.0 - 2026-11-15

Several stores behind one contract, and a Qdrant driver.

### Added

- **Qdrant driver** (`qdrant`, Qdrant v1.20+ over REST through the Laravel HTTP client, no SDK, no automatic retry). Config `stores.qdrant`: `url`, `api_key`, `timeout`, `connect_timeout`, `batch_size`, `collection_prefix`. Capabilities: `ListIds`, `UpdateMetadata`, `DeleteByFilter`, `FilterNot`, `FilterContains`, `FilterRange`, `Aliases`, `QueuedIngest`. Limits:
  - no keyword or hybrid search (`keyword: true` is refused at create);
  - no migrations: create a new collection, copy the documents, and switch an alias with `pointAlias()`;
  - filters on declared fields only, and a new filterable field needs a new collection;
  - `insert()` checks the ids, then writes in `insert_only` mode: in a race with another writer the existing point is kept and that duplicate is not reported;
  - `updateMetadata()` is one batch request, not atomic;
  - two Qdrant stores with the same URL and the same `collection_prefix` share their collections.
- **Neutral `Metric` enum** (`cosine`, `l2`, `inner_product`) used by every contract class and store.
- **Declared filterable fields:** `CollectionDefinition::$filterable` maps a field to a `FieldType` (`Keyword`, `Integer`, `Float`, `Bool`, `Datetime`, `KeywordList`). A declared field is validated on write, and its operators give the same result on every store.
- **New capability flags:** `KeywordWebsearch`, `KeywordLanguages`, `AtomicBatches`, `Migrations` (split from `Aliases`, with its own `MigrationStoreContract`), `UndeclaredFilters`.
- **`table_prefix`** on a pgvector store, so two pgvector stores can share one connection.
- **`vector:migrate --filterable=field:type`**, repeatable, declares the fields of the new collection (it replaces the source's, so name every field to keep). When `createCollection()` finds other declared fields than the existing collection's, the refusal prints this command.

### Changed

- A zero vector under `cosine` is refused on insert, upsert and search with `VectorQueryException`. `l2` and `inner_product` accept it.
- Floats keep their type: metadata `3.0` comes back as `3.0`, and an integer written to a declared `Float` field is stored as a float. Data written before keeps its old form.
- `pointAlias()` creates the alias when it does not exist and re-points it when it does. It refuses the name of a physical collection.
- The shipped config no longer sets `stores.pgvector.registry_table`. Its default is `{table_prefix}vector_collection_registry`, the same name as before when `table_prefix` is empty.
- A search after the first one in a request makes one store call: collection descriptions are cached per scoped manager.
- **pgvector search latency.** A dense search binds the query vector once (nine significant digits), caches its registry lookup per store instance, and asks for the index (`SET LOCAL enable_seqscan = off`) when it has no filter. New store setting `prefer_index` (`VECTOR_PGVECTOR_PREFER_INDEX`, default `true`) and search option `exact` (index scans off, index kept). Small collections, whose vectors the planner costs too low, now get index results, which are approximate, where before they got exact ones; pass `exact: true` for the old results. SciFact (5,183 documents), store time at concurrency 1: dense p50 from 24.86 ms (commit dd1db1d) to 2.95 ms (current baseline). The dense list of an unfiltered hybrid search asks for the index too: SciFact hybrid p50 from 39.548 ms (commit e6866c9, before the change) to 21.671 ms (current baseline).
- **pgvector filtered search.** A declared field gets a plain filter predicate and its own index, made by `createCollection` and a migration target (a btree, GIN for `keyword_list`); undeclared fields keep the type-guarded form. A filtered dense search on declared fields counts its matches up to T + 1 (T: the larger of `filter_exact_max_rows`, default 2,500, and `filter_exact_min_share`, default 0.01, x the table's row count). At most T it scores them exactly through the field index; above, it walks the vector index (iterative scan, `ef_search` 160 unless set). New store setting `filter_plan` (`auto`, `exact`, `index`, `planner`). A filter on an undeclared field and a filtered hybrid search are left to the planner. On a large table, a filter that keeps about 1% of the rows has no fast path in pgvector: exact scoring grows with the matches, and the vector index drops most of the rows it visits.

- **pgvector default search width.** New store setting `ef_search` (`VECTOR_PGVECTOR_EF_SEARCH`, default 80): an unfiltered search on an HNSW index raises `hnsw.ef_search` to it unless the caller sets one (pgvector's own default is 40); a higher setting already in effect is kept, and a large `take()` still raises it further, and the index path of a filtered search keeps 160. It goes in the same `SET LOCAL` batch, no extra round trip. Recall@10 at width 40 against 80: 0.927 and 0.975 on SIFT1M, 0.951 and 0.977 on dbpedia-openai-100k (both m16-ef64 builds).
- **Published config merge.** The package merges its defaults under a published `config/vector.php`; the published values win. A default store the file does not list (such as `qdrant`) is added and works once its env values are set; new keys of a default store and of each section get their defaults. Lists (`queue.backoff`) and provider maps are used as published.
- **Undeclared filter error.** A filter on an undeclared field, on a store that filters declared fields only, names the field, the collection and the store, shows the `filterable:` line that declares it, and says how to add it to the existing collection (`vector:migrate --filterable` on a store with migrations).
- **pgvector search settings** (`SET LOCAL`) go in one round trip. One filtered dense search: from 17 to 9 round trips on the exact path, 32 to 9 on the index path.

### Deprecated

- `PgVectorMetric`. Use `Metric`. It stays as a thin enum until 1.0.

### Upgrade from 0.1.0

An app on pgvector or memory runs with no code change. Check these points:

- **Custom capability list.** A `MemoryStore` built with your own `StoreCapabilities`, or a custom store from `Vector::extend()`, must list the new flags it supports, or the matching features are refused: `KeywordWebsearch` for the websearch keyword syntax, `KeywordLanguages` for a per-document language map, `AtomicBatches`, `Migrations` (no longer implied by `Aliases`; implement `MigrationStoreContract` too) and `UndeclaredFilters` for filters on fields that `filterable` does not declare.
- **`PgVectorMetric`** is deprecated. Replace it with `Metric`; the cases have the same values.
- **Declared filterable fields.** Optional on pgvector and memory, which keep filtering undeclared fields. Required on Qdrant, which refuses a filter on a field it was not told about. A declared field rejects a value of another type on write.
- **Zero vectors under `cosine`** now throw `VectorQueryException` on insert, upsert and search.
- **Floats keep their type.** Code that compared a returned `3.0` with `3` using `===` sees a float now.
- **`pointAlias()` creates the alias.** Code that called it only to re-point keeps working. A call that used to fail on a missing alias now creates it.
- **`table_prefix` and `registry_table`.** With an empty prefix nothing changes. If your published config still sets `registry_table`, it is used as written. Set a prefix only for a second pgvector store on the same connection; existing collections keep their tables.
- **Published `config/vector.php`.** A file published from 0.1.0 has no `qdrant` store and lacks the new pgvector keys; you do not need to republish it. Its values stay, the missing keys get their defaults, and `Vector::store('qdrant')` works once `VECTOR_QDRANT_URL` is set.
- **Declaring a field later.** On pgvector and memory, `php artisan vector:migrate {name} --filterable=tenant:keyword` (repeat the option for every field to keep) declares it and builds its index. The error for a filter on an undeclared field prints the line and the command.
- **Qdrant.** Set `VECTOR_QDRANT_URL` and declare every field you filter on. Read the limits above before you move a pgvector collection that uses keyword search or migrations.

## 0.1.0 - 2026-11-06

Initial release. Laravel-native vector retrieval: store documents, embed text, search, and hand the results to your LLM layer.

- **Stores:** PostgreSQL with pgvector (HNSW or IVFFlat) and an in-memory store for tests. Stores are named in config; add your own with `Vector::extend()` and check it with the `StoreConformanceTests` trait.
- **Embeddings through Prism:** any Prism embedding provider, several named providers in one app, an optional `url` for an OpenAI-compatible gateway, and timeouts and retries with sensible defaults. Each collection remembers the provider it was created with.
- **Fluent search:** `similarTo()` or `usingVector()`, `take()`, `minScore()`, typed metadata filters (`where()` with comparison operators, `whereIn()`, `whereNotIn()`, `whereContains()`, date ranges) and `collapse()` for one hit per parent document.
- **Hybrid search:** Postgres full-text search fused with vector search, a per-document language map, and optional accent folding (`vector:text-search:install`). Filtered searches use pgvector's iterative scan, so a selective filter still returns `take()` hits.
- **Reranking:** Cohere, Voyage or any LLM through Prism, with a total time budget and fail-open by default (a failed rerank returns the vector order).
- **Ingest:** `upsert()`, `insert()`, `TextSplitter` with `upsertChunks()` for long documents, metadata-only updates, and `queue()` for background ingest with a tracked run and `vector:ingest:resume`.
- **Schema changes without downtime:** aliases and `vector:migrate` (copy, or re-embed with a new model), with rollback, plus `vector:index:rebuild` that does not block searches or writes.
- **Observability:** events for every operation, embedding and rerank, and `vector` spans in AgenticGraph traces when core is installed. `SearchResult::toContextItems()` feeds core's `$this->llm()->context()`.
- Safe under Laravel Octane and queue workers.

**Requirements:** PHP 8.3+, Laravel 12.61.1+ or 13.12+, `prism-php/prism` `^0.102.0`, PostgreSQL with pgvector (0.8+ for iterative scan).

**Compatible core:** `agenticgraph/agenticgraph` 0.2.x, optional (tracing and `context()`). The package works without it.

### Fixed

- `vector:migrate --dry-run` no longer changes the database schema. Reads (`listCollections()`, `listAliases()`, `describeCollection()`, `countDocuments()`, `collectionExists()`, the migration record) no longer create the pgvector extension or the registry, alias and migration tables: a missing registry means nothing is registered yet. A dry run works for a database user without CREATE rights.
