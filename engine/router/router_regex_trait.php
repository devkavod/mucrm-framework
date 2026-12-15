<?php

namespace MUCRM\engine\router;

/**
 * Turns friendly route parameters (e.g. {id:number}) into regex patterns.
 */
trait router_regex_trait
{
    protected array $currentBindings = [];

    /**
     * Alias names mapped to regular-expression patterns.
     *
     * - 'string': alphanumerics, hyphens, underscores, and brackets.
     * - 'number': digits only (0-9).
     * - 'any': anything except a slash (/).
     *
     * @var array<string, string>
     */
    protected array $patterns = [
        'string' => '(?P<%s>[a-zA-Z0-9\-_\[\]\(\)]+)',
        'number' => '(?P<%s>[0-9]+)',
        'any'    => '(?P<%s>[^/]+)',
    ];

    /**
     * Turns a route's placeholders into capturing regex patterns.
     *
     * Example: '/profile/{name:string}' becomes '/profile/([a-zA-Z0-9\-_]+)'
     *
     * @param string $route The route string as written in the routes file.
     *
     * @return string The processed route, ready for preg_match.
     */
    protected function parse_route(string $route): string
    {
        $this->currentBindings = [];

        return preg_replace_callback('~{([\w]+)(?::([\w]+))?}~', function ($matches) {
            $name         = $matches[1];
            $typeOrColumn = $matches[2] ?? 'any';

            if (isset($this->patterns[$typeOrColumn])) {
                $pattern = $this->patterns[$typeOrColumn];
            } else {
                if ($typeOrColumn !== 'any') {
                    $this->currentBindings[$name] = $typeOrColumn;
                }
                $pattern = $this->patterns['any'];
            }

            return sprintf($pattern, $name);
        }, $route);
    }
}
