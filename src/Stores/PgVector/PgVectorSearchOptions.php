<?php

declare(strict_types=1);

namespace AgenticGraph\Vector\Stores\PgVector;

use AgenticGraph\Vector\Exceptions\VectorQueryException;
use Illuminate\Database\Connection;

/**
 * pgvector session tuning knobs passed via SearchQuery::$options (Builder::options()), applied with SET LOCAL.
 * An unknown key or a wrong value throws VectorQueryException.
 *
 * Supported keys:
 * - hnsw.ef_search (int): HNSW recall/latency tradeoff
 * - hnsw.iterative_scan (off, relaxed_order, strict_order): pgvector 0.8+; a filtered search keeps scanning until it
 *   has topK hits. Defaults to relaxed_order with a filter and off without one.
 * - hnsw.max_scan_tuples (int): the most rows an iterative scan visits (store config `max_scan_tuples`, 20000)
 * - ivfflat.probes (int): IVFFlat recall/latency tradeoff
 * - exact (bool): true scores every row (index scans off for this transaction), with the index left in place. HNSW
 *   and IVFFlat serve no bitmap scans, so bitmap scans stay on (a filter or the keyword index may still use them).
 */
final class PgVectorSearchOptions
{
    public const HNSW_EF_SEARCH = 'hnsw.ef_search';

    public const HNSW_ITERATIVE_SCAN = 'hnsw.iterative_scan';

    public const HNSW_MAX_SCAN_TUPLES = 'hnsw.max_scan_tuples';

    public const IVFFLAT_PROBES = 'ivfflat.probes';

    public const EXACT = 'exact';

    public const ITERATIVE_SCAN_MODES = ['off', 'relaxed_order', 'strict_order'];

    /** The store setting filter_plan. */
    public const FILTER_PLANS = ['auto', 'exact', 'index', 'planner'];

    /** hnsw.ef_search on the index path of a filtered search, unless the caller sets it. */
    public const FILTER_INDEX_EF_SEARCH = 160;

    /**
     * The query's scan mode overrides the store setting or the default for this query.
     *
     * @param  array<string, mixed>  $config  the store config
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function forSearch(array $config, array $options, bool $filtered): array
    {
        return [
            self::HNSW_ITERATIVE_SCAN => $config['iterative_scan'] ?? ($filtered ? 'relaxed_order' : 'off'),
            ...($filtered ? [self::HNSW_MAX_SCAN_TUPLES => $config['max_scan_tuples'] ?? 20000] : []),
            ...$options,
        ];
    }

    /**
     * Sends a search's settings in one round trip: one simple-query batch of SET LOCAL statements, then the
     * hnsw.ef_search raise. A prepared statement costs three round trips (prepare, execute, deallocate), so each
     * setting sent on its own cost three. The values are validated or cast here, never taken from the caller as text.
     *
     * With iteration off, HNSW returns at most `hnsw.ef_search` rows (pgvector's default 40). With iteration on,
     * it can fetch more candidates. A large take(), reranker candidate count, or hybrid depth raises the initial
     * width to $rows for this transaction. The raise
     * never lowers a higher setting (the batch's own included), and leaves a caller's own `hnsw.ef_search` option alone.
     * $width is the least width of this search (the store's ef_search on an unfiltered HNSW search), raised the same way.
     *
     * @param  array<string, string|int>  $settings  name => value, from settings() and filterPlanSettings()
     * @param  array<string, mixed>  $options  the caller's search options
     */
    public static function send(Connection $connection, array $settings, array $options, int $rows, int $width = 40): void
    {
        $sql = array_map(static fn (string $name, string|int $value): string => "SET LOCAL {$name} = {$value}", array_keys($settings), $settings);

        $width = max($width, min($rows, 1000));

        if ($width > 40 && ! array_key_exists(self::HNSW_EF_SEARCH, $options)) {
            $sql[] = "SELECT set_config('hnsw.ef_search', GREATEST(COALESCE(current_setting('hnsw.ef_search', true), '40')::int, {$width})::text, true)";
        }

        if ($sql !== []) {
            $connection->unprepared(implode('; ', $sql));
        }
    }

    /**
     * The settings of the caller's search options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, string|int>
     */
    public static function settings(array $options, bool $supportsIterativeScan): array
    {
        $settings = [];

        if (self::exact($options)) {
            $settings['enable_indexscan'] = 'off';
        }

        if (array_key_exists(self::HNSW_EF_SEARCH, $options)) {
            $settings['hnsw.ef_search'] = self::positiveInt($options[self::HNSW_EF_SEARCH]);
        }

        $iterative = $options[self::HNSW_ITERATIVE_SCAN] ?? 'off';

        if (! in_array($iterative, self::ITERATIVE_SCAN_MODES, true)) {
            throw new VectorQueryException('hnsw.iterative_scan must be one of '.implode(', ', self::ITERATIVE_SCAN_MODES).'.');
        }

        if ($supportsIterativeScan) {
            $settings['hnsw.iterative_scan'] = $iterative;

            if ($iterative !== 'off' && array_key_exists(self::HNSW_MAX_SCAN_TUPLES, $options)) {
                $settings['hnsw.max_scan_tuples'] = self::positiveInt($options[self::HNSW_MAX_SCAN_TUPLES]);
            }
        }

        if (array_key_exists(self::IVFFLAT_PROBES, $options)) {
            $settings['ivfflat.probes'] = self::positiveInt($options[self::IVFFLAT_PROBES]);
        }

        return $settings;
    }

    /**
     * The settings of a filtered dense search's plan (PgVectorStore::filterPlan). exact: index scans off, as the exact
     * option, so the field indexes (bitmap scans) find the rows. index: only the vector index can serve the scan,
     * with the resolved scan mode (the statement sorts its hits by distance).
     *
     * @param  'exact'|'index'|'planner'  $plan
     * @param  array<string, mixed>  $options
     * @return array<string, string|int>
     */
    public static function filterPlanSettings(string $plan, array $options): array
    {
        return match ($plan) {
            'exact' => ['enable_indexscan' => 'off'],
            'index' => [
                'enable_seqscan' => 'off',
                'enable_bitmapscan' => 'off',
                'enable_sort' => 'off',
                'jit' => 'off',
                ...(array_key_exists(self::HNSW_EF_SEARCH, $options) ? [] : ['hnsw.ef_search' => self::FILTER_INDEX_EF_SEARCH]),
            ],
            'planner' => [],
        };
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function exact(array $options): bool
    {
        $exact = $options[self::EXACT] ?? false;

        if (! is_bool($exact)) {
            throw new VectorQueryException('exact must be true or false.');
        }

        return $exact;
    }

    private static function positiveInt(mixed $value): int
    {
        return max(1, (int) $value);
    }
}
