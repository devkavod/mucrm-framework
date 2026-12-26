<?php

namespace MUCRM\engine\console;

use MUCRM\engine\eloquent\container;

/**
 * route:list — lists the registered routes (routes/*.php and app/modules/{module}/routes*.php).
 *
 *   php mucrm route:list
 *   php mucrm route:list --name=admin.*     only routes whose name matches the pattern (* = anything)
 *   php mucrm route:list --method=POST
 *   php mucrm route:list --path=/api*       only URIs that match the pattern
 *
 * Shows method, URI, name (what goes in to()), handler and middlewares. "no CSRF" marks the
 * routes with without_csrf(), which accept forms without the security token.
 */
final class route_list_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $filters = ['name' => null, 'method' => null, 'path' => null];

        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--(name|method|path)=(.+)$/', $arg, $m)) {
                $filters[$m[1]] = $m[2];
                continue;
            }

            $out->error("ERROR: unknown option: {$arg}");
            $out->error('Usage: php mucrm route:list [--name=admin.*] [--method=GET] [--path=/api*]');

            return 1;
        }

        $rows = $this->rows($filters);

        if ($rows === []) {
            $out->line('No route found.');

            return 0;
        }

        $headers = ['METHOD', 'URI', 'NAME', 'HANDLER', 'MIDDLEWARE'];
        $widths  = array_map('mb_strlen', $headers);

        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i], mb_strlen($cell));
            }
        }

        $out->line($this->format($headers, $widths));

        foreach ($rows as $row) {
            $out->line($this->format($row, $widths));
        }

        $out->line();
        $out->line(count($rows) === 1 ? '1 route.' : count($rows) . ' routes.');

        return 0;
    }

    /**
     * Builds the table lines of the routes that pass the filters.
     *
     * @param array{name: ?string, method: ?string, path: ?string} $filters
     * @return list<list<string>>
     */
    private function rows(array $filters): array
    {
        if (!container::has('router')) {
            return [];
        }

        $rows = [];

        foreach (container::get('router')->get_routes() as $method => $routes) {
            $method = strtoupper((string) $method);

            if ($filters['method'] !== null && strcasecmp($method, $filters['method']) !== 0) {
                continue;
            }

            foreach ((array) $routes as $data) {
                $uri  = '/' . ltrim((string) ($data['uri'] ?? ''), '/');
                $name = (string) ($data['name'] ?? '');

                if ($filters['name'] !== null && !$this->matches($name, $filters['name'])) {
                    continue;
                }

                if ($filters['path'] !== null && !$this->matches($uri, $filters['path'])) {
                    continue;
                }

                $middlewares = array_map('strval', array_filter((array) ($data['middlewares'] ?? []), 'is_string'));

                if (!empty($data['without_csrf'])) {
                    $middlewares[] = 'no CSRF';
                }

                $rows[] = [$method, $uri, $name, $this->handler($data['handler'] ?? null), implode(', ', $middlewares)];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return $rows;
    }

    /** Short text for the handler: [class, method], "class:method", a class with __invoke() or a function. */
    private function handler(mixed $handler): string
    {
        if ($handler instanceof \Closure) {
            return 'Closure';
        }

        if (is_array($handler)) {
            $class  = is_object($handler[0] ?? null) ? get_class($handler[0]) : (string) ($handler[0] ?? '');
            $method = (string) ($handler[1] ?? '__invoke');
        } else {
            [$class, $method] = array_pad(explode(':', (string) $handler, 2), 2, '__invoke');
        }

        $class = preg_replace('/^\\\\?MUCRM\\\\/', '', $class) ?? $class;

        return $method === '__invoke' ? $class : "{$class}@{$method}";
    }

    private function matches(string $value, string $pattern): bool
    {
        return preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i', $value) === 1;
    }

    /**
     * Builds one line of the table, with aligned columns.
     *
     * @param list<string> $cells
     * @param list<int>    $widths
     */
    private function format(array $cells, array $widths): string
    {
        $line = '';

        foreach ($cells as $i => $cell) {
            $line .= $cell . str_repeat(' ', $widths[$i] - mb_strlen($cell) + 2);
        }

        return rtrim($line);
    }
}
