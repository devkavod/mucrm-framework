<?php

namespace MUCRM\engine\telemetry;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\file_cache;
use MUCRM\engine\cache\redis_cache;
use MUCRM\engine\cache\store;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\reports_queue_stats;
use MUCRM\engine\support\log;

/**
 * Numbers about the app for Prometheus (a monitoring tool): counters, times and current values.
 *
 *   metrics::increment('pedidos_criados_total', ['canal' => 'site']);
 *   metrics::timing('erp_resposta_ms', 182.4, ['operacao' => 'consulta_estoque']);
 *   metrics::gauge('carrinhos_abertos', 37);
 *
 * The framework fills these by itself:
 *
 *   mucrm_http_requests_total{method, route, status}     requests per route
 *   mucrm_http_request_duration_ms{method, route}        time of the requests per route
 *   mucrm_db_queries_total / mucrm_db_query_duration_ms  database queries and their time
 *   mucrm_queue_jobs_total{queue, job, status}           jobs processed and failed
 *   mucrm_queue_job_duration_ms{queue, job}              time of each job
 *   mucrm_queue_size{queue}                              jobs waiting (counted when Prometheus asks)
 *   mucrm_queue_oldest_job_age_seconds{queue}            how long the oldest job has been waiting
 *
 * GET /metrics returns everything in Prometheus text format. Off by default; in
 * config/system.php:
 *
 *   'metrics' => [
 *       'enabled' => env('METRICS_ENABLED', false),
 *       'token'   => env('METRICS_TOKEN', ''),   // Authorization: Bearer {token}
 *   ],
 *
 * The values stay in memory during the request (or the job) and are saved in the cache once, at
 * the end. With Redis as the cache, the numbers of all the servers are added together. When off,
 * nothing is measured or saved.
 */
final class metrics
{
    public const PATH = '/metrics';

    /** Time ranges (ms) used to group the durations, when the config does not set others. */
    public const BUCKETS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    private const DATA_KEY = 'metrics:data';
    private const LOCK_KEY = 'metrics:lock';

    /** Redis: a single hash (a key with many fields), with fields '{kind}|{part}|{series}' (see flush_to_redis()). */
    private const HASH_KEY = 'metrics:series';

    /** Kept for a year (in minutes). Prometheus keeps the history; only the totals stay here. */
    private const DATA_MINUTES = 525600;

    /** @var array{counters: array<string, array<string, mixed>>, histograms: array<string, array<string, mixed>>, gauges: array<string, array<string, mixed>>} */
    private static array $buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];

    private static ?bool $enabled = null;

    /** Turns measurement on (config system.metrics.enabled). */
    public static function enabled(): bool
    {
        if (self::$enabled !== null) {
            return self::$enabled;
        }

        $value = function_exists('config') ? config('system.metrics.enabled') : false;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Forces on or off (tests); null goes back to config. */
    public static function enable(?bool $enabled): void
    {
        self::$enabled = $enabled;
    }

    /**
     * Adds to a counter. The labels separate the counts (one per channel, for example).
     *
     * @param array<string, scalar|null> $labels
     */
    public static function increment(string $name, array $labels = [], float $by = 1): void
    {
        if (!self::enabled()) {
            return;
        }

        $name   = self::metric_name($name);
        $labels = self::clean_labels($labels);
        $key    = self::series_key($name, $labels);

        self::$buffer['counters'][$key] ??= ['name' => $name, 'labels' => $labels, 'value' => 0.0];
        self::$buffer['counters'][$key]['value'] += $by;
    }

    /**
     * Records how long something took, in milliseconds.
     *
     * @param array<string, scalar|null> $labels
     */
    public static function timing(string $name, float $milliseconds, array $labels = []): void
    {
        if (!self::enabled()) {
            return;
        }

        $name   = self::metric_name($name);
        $labels = self::clean_labels($labels);
        $key    = self::series_key($name, $labels);

        if (!isset(self::$buffer['histograms'][$key])) {
            self::$buffer['histograms'][$key] = [
                'name'    => $name,
                'labels'  => $labels,
                'buckets' => array_fill_keys(array_map('strval', self::buckets()), 0),
                'sum'     => 0.0,
                'count'   => 0,
            ];
        }

        foreach (self::buckets() as $limit) {
            if ($milliseconds <= $limit) {
                self::$buffer['histograms'][$key]['buckets'][(string) $limit]++;
            }
        }

        self::$buffer['histograms'][$key]['sum']   += $milliseconds;
        self::$buffer['histograms'][$key]['count'] += 1;
    }

    /**
     * Current value (replaces the previous one): items in the cart, open connections.
     *
     * @param array<string, scalar|null> $labels
     */
    public static function gauge(string $name, float $value, array $labels = []): void
    {
        if (!self::enabled()) {
            return;
        }

        $name   = self::metric_name($name);
        $labels = self::clean_labels($labels);

        self::$buffer['gauges'][self::series_key($name, $labels)] = ['name' => $name, 'labels' => $labels, 'value' => $value];
    }

    /**
     * Runs the function, records how long it took, and returns its result.
     *
     * @template T
     * @param callable(): T $callback
     * @param array<string, scalar|null> $labels
     * @return T
     */
    public static function measure(string $name, callable $callback, array $labels = []): mixed
    {
        $start = hrtime(true);

        try {
            return $callback();
        } finally {
            self::timing($name, (hrtime(true) - $start) / 1_000_000, $labels);
        }
    }

    /**
     * Saves what was measured in this request (or job) and empties the memory.
     *
     * Redis and the file cache add the numbers in one step. Other caches read, add and write while
     * holding a lock, so two requests do not overwrite each other. If the lock is not available, it
     * returns false and the numbers wait for the next time.
     */
    public static function flush(): bool
    {
        if (self::buffer_empty()) {
            return true;
        }

        $store = self::store();

        if ($store instanceof redis_cache) {
            self::flush_to_redis($store);
            self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];

            return true;
        }

        if ($store instanceof file_cache) {
            $store->update(self::DATA_KEY, self::add_buffer(...), self::DATA_MINUTES);
            self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];

            return true;
        }

        if (!self::lock($store)) {
            log::warning('Métricas: trava ocupada; os valores ficam para o próximo envio.');

            return false;
        }

        try {
            $store->put(self::DATA_KEY, self::add_buffer($store->get(self::DATA_KEY)), self::DATA_MINUTES);

            self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];

            return true;
        } finally {
            $store->forget(self::LOCK_KEY);
        }
    }

    /**
     * What is stored plus what was measured in this request.
     *
     * @return array{counters: array<string, array<string, mixed>>, histograms: array<string, array<string, mixed>>, gauges: array<string, array<string, mixed>>}
     */
    private static function add_buffer(mixed $stored): array
    {
        $data = is_array($stored) ? $stored : ['counters' => [], 'histograms' => [], 'gauges' => []];

        foreach (self::$buffer['counters'] as $key => $series) {
            $data['counters'][$key] ??= ['name' => $series['name'], 'labels' => $series['labels'], 'value' => 0.0];
            $data['counters'][$key]['value'] += $series['value'];
        }

        foreach (self::$buffer['histograms'] as $key => $series) {
            if (!isset($data['histograms'][$key])) {
                $data['histograms'][$key] = $series;
                continue;
            }

            foreach ($series['buckets'] as $limit => $count) {
                $data['histograms'][$key]['buckets'][$limit] = ($data['histograms'][$key]['buckets'][$limit] ?? 0) + $count;
            }

            $data['histograms'][$key]['sum']   += $series['sum'];
            $data['histograms'][$key]['count'] += $series['count'];
        }

        foreach (self::$buffer['gauges'] as $key => $series) {
            $data['gauges'][$key] = $series;
        }

        return $data;
    }

    /**
     * Each number is a field of the hash, and Redis itself adds to it. This way two requests at the
     * same moment never lose a value, and nobody waits for a lock.
     *
     *   counters|value|pedidos_total{canal="site"}   → 12
     *   counters|series|pedidos_total{canal="site"}  → {"name": "pedidos_total", "labels": {"canal": "site"}}
     *   histograms|bucket:250|erp_resposta_ms        → 7   (and |sum|, |count|, |series|)
     */
    private static function flush_to_redis(redis_cache $store): void
    {
        [$redis, $hash] = $store->raw(self::HASH_KEY);

        $redis->multi();

        foreach (self::$buffer as $kind => $all) {
            foreach ($all as $key => $series) {
                $redis->hSetNx($hash, "{$kind}|series|{$key}", json_encode(['name' => $series['name'], 'labels' => $series['labels']], JSON_THROW_ON_ERROR));

                if ($kind === 'gauges') {
                    $redis->hSet($hash, "{$kind}|value|{$key}", (string) $series['value']);
                    continue;
                }

                if ($kind === 'counters') {
                    $redis->hIncrByFloat($hash, "{$kind}|value|{$key}", (float) $series['value']);
                    continue;
                }

                foreach ($series['buckets'] as $limit => $count) {
                    $redis->hIncrBy($hash, "{$kind}|bucket:{$limit}|{$key}", $count);
                }

                $redis->hIncrByFloat($hash, "{$kind}|sum|{$key}", (float) $series['sum']);
                $redis->hIncrBy($hash, "{$kind}|count|{$key}", $series['count']);
            }
        }

        $redis->expire($hash, self::DATA_MINUTES * 60);
        $redis->exec();
    }

    /**
     * Reads the hash saved by flush_to_redis(), in the format of snapshot().
     *
     * @return array{counters: array<string, array<string, mixed>>, histograms: array<string, array<string, mixed>>, gauges: array<string, array<string, mixed>>}
     */
    private static function read_from_redis(redis_cache $store): array
    {
        [$redis, $hash] = $store->raw(self::HASH_KEY);

        $data = ['counters' => [], 'histograms' => [], 'gauges' => []];

        foreach ($redis->hGetAll($hash) ?: [] as $field => $value) {
            [$kind, $part, $key] = explode('|', (string) $field, 3);

            if ($part === 'series') {
                $data[$kind][$key] = (array) json_decode((string) $value, true) + ($data[$kind][$key] ?? []);
            } elseif (str_starts_with($part, 'bucket:')) {
                $data[$kind][$key]['buckets'][substr($part, 7)] = (int) $value;
            } else {
                $data[$kind][$key][$part] = $part === 'count' ? (int) $value : (float) $value;
            }
        }

        return $data;
    }

    /**
     * What is saved (without what the current request measured).
     *
     * @return array{counters: array<string, array<string, mixed>>, histograms: array<string, array<string, mixed>>, gauges: array<string, array<string, mixed>>}
     */
    public static function snapshot(): array
    {
        $store = self::store();

        if ($store instanceof redis_cache) {
            return self::read_from_redis($store);
        }

        $data = $store->get(self::DATA_KEY);

        return is_array($data) ? $data + ['counters' => [], 'histograms' => [], 'gauges' => []] : ['counters' => [], 'histograms' => [], 'gauges' => []];
    }

    /** Deletes everything, saved or still in memory. */
    public static function reset(): void
    {
        self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];
        self::store()->forget(self::DATA_KEY);
        self::store()->forget(self::LOCK_KEY);
        self::store()->forget(self::HASH_KEY);
    }

    /**
     * Everything in the text format Prometheus reads (version 0.0.4), with the queue size and its
     * oldest job counted now.
     */
    public static function render(): string
    {
        $data   = self::snapshot();
        $prefix = self::prefix();
        $lines  = [];
        $types  = [];

        foreach (self::queue_gauges() as $series) {
            $data['gauges'][self::series_key($series['name'], $series['labels'])] = $series;
        }

        $groups = [];

        foreach (['counters' => 'counter', 'gauges' => 'gauge', 'histograms' => 'histogram'] as $kind => $type) {
            foreach ($data[$kind] as $series) {
                $groups[$prefix . $series['name']][] = ['type' => $type, 'series' => $series];
            }
        }

        ksort($groups);

        foreach ($groups as $name => $entries) {
            $type = $entries[0]['type'];

            if (!isset($types[$name])) {
                $lines[]      = "# TYPE {$name} {$type}";
                $types[$name] = true;
            }

            usort($entries, static fn (array $a, array $b): int => strcmp(
                self::label_text($a['series']['labels']),
                self::label_text($b['series']['labels'])
            ));

            foreach ($entries as $entry) {
                $series = $entry['series'];

                if ($entry['type'] !== 'histogram') {
                    $lines[] = $name . self::label_text($series['labels']) . ' ' . self::number($series['value']);
                    continue;
                }

                $buckets = $series['buckets'];
                uksort($buckets, static fn ($a, $b): int => (float) $a <=> (float) $b);

                foreach ($buckets as $limit => $count) {
                    $lines[] = $name . '_bucket' . self::label_text($series['labels'] + ['le' => self::number((float) $limit)]) . ' ' . (int) $count;
                }

                $lines[] = $name . '_bucket' . self::label_text($series['labels'] + ['le' => '+Inf']) . ' ' . (int) $series['count'];
                $lines[] = $name . '_sum' . self::label_text($series['labels']) . ' ' . self::number($series['sum']);
                $lines[] = $name . '_count' . self::label_text($series['labels']) . ' ' . (int) $series['count'];
            }
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * Called by the kernel before the router: answers GET /metrics and returns true.
     * When off, returns false (the route falls through to the normal 404). Without the
     * right token, 401. If the project has its own GET /metrics route, that one wins.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes The router's routes (get_routes()).
     */
    public static function intercept(string $method, string $path, array $routes = []): bool
    {
        if ($path !== self::PATH || !in_array($method, ['GET', 'HEAD'], true) || !self::enabled()) {
            return false;
        }

        foreach ($routes['GET'] ?? [] as $route) {
            if (trim((string) ($route['uri'] ?? ''), '/') === trim(self::PATH, '/')) {
                return false;
            }
        }

        \MUCRM\engine\core\kernel::flush_output_buffers();
        \MUCRM\engine\http\headers::set('Cache-Control: no-store');

        if (!self::authorized()) {
            \MUCRM\engine\http\status::send(401);
            \MUCRM\engine\http\headers::set('Content-Type: text/plain; charset=utf-8');
            \MUCRM\engine\http\headers::set('WWW-Authenticate: Bearer');
            echo "token inválido\n";

            return true;
        }

        \MUCRM\engine\http\headers::set('Content-Type: text/plain; version=0.0.4; charset=utf-8');

        if ($method !== 'HEAD') {
            echo self::render();
        }

        return true;
    }

    /**
     * Does the request carry the system.metrics.token? With no token configured, nobody
     * gets in: metrics show routes and volume, so they stay closed unless you open them.
     */
    public static function authorized(?array $server = null, ?array $query = null): bool
    {
        $expected = function_exists('config') ? (string) config('system.metrics.token', '') : '';

        return $expected !== '' && hash_equals($expected, self::given_token($server ?? $_SERVER, $query ?? $_GET));
    }

    /** Token from the Authorization: Bearer header, or from ?token= when the tool cannot send headers. */
    public static function given_token(array $server, array $query): string
    {
        $header = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return trim($m[1]);
        }

        return is_string($query['token'] ?? null) ? $query['token'] : '';
    }

    // Current numbers of the queue

    /** @return list<array{name: string, labels: array<string, string>, value: float}> */
    private static function queue_gauges(): array
    {
        try {
            $driver = queue::driver();

            if (!$driver instanceof reports_queue_stats) {
                return [];
            }

            $series = [];

            foreach ($driver->stats() as $name => $stats) {
                $labels   = ['queue' => (string) $name];
                $series[] = ['name' => 'queue_size', 'labels' => $labels, 'value' => (float) $stats['size']];
                $series[] = ['name' => 'queue_oldest_job_age_seconds', 'labels' => $labels, 'value' => (float) ($stats['oldest_age_seconds'] ?? 0)];
            }

            return $series;
        } catch (\Throwable $e) {
            log::warning('Métricas: não foi possível ler a fila: ' . $e->getMessage());

            return [];
        }
    }

    private static function buffer_empty(): bool
    {
        return self::$buffer['counters'] === [] && self::$buffer['histograms'] === [] && self::$buffer['gauges'] === [];
    }

    /** Tries to get the lock for up to ~100 ms (another request may be writing). */
    private static function lock(store $store): bool
    {
        for ($try = 0; $try < 20; $try++) {
            if ($store->add_seconds(self::LOCK_KEY, 1, 5)) {
                return true;
            }

            usleep(5000);
        }

        return false;
    }

    private static function store(): store
    {
        return cache_manager::store('metrics');
    }

    private static function prefix(): string
    {
        $prefix = function_exists('config') ? config('system.metrics.prefix', 'mucrm_') : 'mucrm_';

        return is_string($prefix) ? $prefix : 'mucrm_';
    }

    /** @return list<float> */
    private static function buckets(): array
    {
        $buckets = function_exists('config') ? config('system.metrics.buckets') : null;

        if (!is_array($buckets) || $buckets === []) {
            return self::BUCKETS;
        }

        $buckets = array_values(array_unique(array_map('floatval', $buckets)));
        sort($buckets);

        return $buckets;
    }

    private static function metric_name(string $name): string
    {
        if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Nome de métrica inválido: [{$name}]. Use letras, números, _ e :.");
        }

        return $name;
    }

    /**
     * @param array<string, scalar|null> $labels
     * @return array<string, string>
     */
    private static function clean_labels(array $labels): array
    {
        $clean = [];

        foreach ($labels as $label => $value) {
            if (!is_string($label) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $label) !== 1 || str_starts_with($label, '__')) {
                throw new \InvalidArgumentException("Nome de label inválido: [{$label}].");
            }

            // mb_scrub replaces broken UTF-8, which would stop the metrics from being saved.
            $clean[$label] = is_bool($value) ? ($value ? 'true' : 'false') : mb_scrub((string) $value, 'UTF-8');
        }

        ksort($clean);

        return $clean;
    }

    /** @param array<string, string> $labels */
    private static function series_key(string $name, array $labels): string
    {
        return $name . self::label_text($labels);
    }

    /** @param array<string, string> $labels */
    private static function label_text(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $parts = [];

        foreach ($labels as $label => $value) {
            $value   = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $value);
            $parts[] = $label . '="' . $value . '"';
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function number(float|int $value): string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return (string) $value;
    }
}
