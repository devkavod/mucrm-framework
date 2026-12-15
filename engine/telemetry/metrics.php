<?php

namespace MUCRM\engine\telemetry;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\reports_queue_stats;
use MUCRM\engine\support\log;

/**
 * Metrics for Prometheus: counters, timings (histogram) and current values.
 *
 *   metrics::increment('pedidos_criados_total', ['canal' => 'site']);
 *   metrics::timing('erp_resposta_ms', 182.4, ['operacao' => 'consulta_estoque']);
 *   metrics::gauge('carrinhos_abertos', 37);
 *
 * The kernel, the database and the worker feed these on their own:
 *
 *   mucrm_http_requests_total{method, route, status}     requests per route
 *   mucrm_http_request_duration_ms{method, route}        latency per route (histogram)
 *   mucrm_db_queries_total / mucrm_db_query_duration_ms  database queries
 *   mucrm_queue_jobs_total{queue, job, status}           jobs processed and failed
 *   mucrm_queue_job_duration_ms{queue, job}              time of each job
 *   mucrm_queue_size{queue}                              jobs waiting (read at scrape time)
 *   mucrm_queue_oldest_job_age_seconds{queue}            lag of the oldest job
 *
 * GET /metrics returns everything in Prometheus text format. Off by default; in
 * config/system.php:
 *
 *   'metrics' => [
 *       'enabled' => env('METRICS_ENABLED', false),
 *       'token'   => env('METRICS_TOKEN', ''),   // Authorization: Bearer {token}
 *   ],
 *
 * Values stay in memory during the request (or the job) and go to the cache store
 * once at the end, under a short lock. With Redis as the cache, several servers add
 * into the same place. When off, nothing is measured or stored.
 */
final class metrics
{
    public const PATH = '/metrics';

    /** Histogram bucket bounds (ms), when config doesn't set others. */
    public const BUCKETS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    private const DATA_KEY = 'metrics:data';
    private const LOCK_KEY = 'metrics:lock';

    /** Kept for a year (minutes): Prometheus keeps the history, here we only keep the total. */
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
     * Adds to the counter.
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
     * Records a duration in milliseconds (histogram).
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
     * Times the callback and records it.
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
     * Writes what was measured in this request (or job) to the store and clears the buffer.
     * Returns false when it couldn't get the lock (the buffer waits for next time).
     */
    public static function flush(): bool
    {
        if (self::buffer_empty()) {
            return true;
        }

        $store = self::store();

        if (!self::lock($store)) {
            log::warning('Métricas: trava ocupada; os valores ficam para o próximo envio.');

            return false;
        }

        try {
            $data = $store->get(self::DATA_KEY);
            $data = is_array($data) ? $data : ['counters' => [], 'histograms' => [], 'gauges' => []];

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

            $store->put(self::DATA_KEY, $data, self::DATA_MINUTES);

            self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];

            return true;
        } finally {
            $store->forget(self::LOCK_KEY);
        }
    }

    /**
     * What is stored (without the current request's buffer).
     *
     * @return array{counters: array<string, array<string, mixed>>, histograms: array<string, array<string, mixed>>, gauges: array<string, array<string, mixed>>}
     */
    public static function snapshot(): array
    {
        $data = self::store()->get(self::DATA_KEY);

        return is_array($data) ? $data + ['counters' => [], 'histograms' => [], 'gauges' => []] : ['counters' => [], 'histograms' => [], 'gauges' => []];
    }

    /** Deletes everything (stored data and the buffer). */
    public static function reset(): void
    {
        self::$buffer = ['counters' => [], 'histograms' => [], 'gauges' => []];
        self::store()->forget(self::DATA_KEY);
        self::store()->forget(self::LOCK_KEY);
    }

    /**
     * Everything in Prometheus text format (version 0.0.4), with queue size and lag
     * read right now.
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

    /** Token from the Authorization: Bearer header, or from ?token= (for a scraper with no header). */
    public static function given_token(array $server, array $query): string
    {
        $header = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return trim($m[1]);
        }

        return is_string($query['token'] ?? null) ? $query['token'] : '';
    }

    // Queue gauges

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

    /** Up to ~100 ms waiting on the lock (another request is writing). */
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

            $clean[$label] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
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
