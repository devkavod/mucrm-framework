<?php

namespace MUCRM\engine\router;

/**
 * Turns route parameters (e.g. {id:number}) into regular expressions (search patterns).
 */
trait router_regex_trait
{
    protected array $currentBindings = [];

    /**
     * What each type of parameter accepts, as a regular expression.
     *
     * - 'string': letters, digits, hyphens, underscores, brackets, and parentheses.
     * - 'number' (or 'int'): digits only (0-9).
     * - 'any': anything except a slash (/).
     *
     * @var array<string, string>
     */
    protected array $patterns = [
        'string' => '(?P<%s>[a-zA-Z0-9\-_\[\]\(\)]+)',
        'number' => '(?P<%s>[0-9]+)',
        'int'    => '(?P<%s>[0-9]+)',
        'any'    => '(?P<%s>[^/]+)',
    ];

    /**
     * Turns the parameters of a route into a regular expression. The rest of the route is plain
     * text: the dot in '/sitemap.xml' matches only a dot.
     *
     * Examples:
     *   '/profile/{name:string}' matches '/profile/ana-silva', and name is 'ana-silva'
     *   '/blog/{page:int?}' also matches '/blog', and the slash goes with the parameter
     *
     * @param string $route The route string as written in the routes file.
     *
     * @return string The regular expression, ready for preg_match.
     */
    protected function parse_route(string $route): string
    {
        $this->currentBindings = [];

        // One parameter (with the slash before it) or one piece of plain text at a time.
        $pattern = (string) preg_replace_callback('~(/?)\{(\w+)(?::(\w+))?(\?)?\}|[^/{]+|.~s', function ($matches) {
            if (!isset($matches[2])) {
                return preg_quote($matches[0], '~');
            }

            $slash        = $matches[1];
            $name         = $matches[2];
            $typeOrColumn = ($matches[3] ?? '') !== '' ? $matches[3] : 'any';
            $optional     = isset($matches[4]);

            if (isset($this->patterns[$typeOrColumn])) {
                $pattern = $this->patterns[$typeOrColumn];
            } else {
                if ($typeOrColumn !== 'any') {
                    $this->currentBindings[$name] = $typeOrColumn;
                }
                $pattern = $this->patterns['any'];
            }

            $pattern = $slash . sprintf($pattern, $name);

            return $optional ? "(?:{$pattern})?" : $pattern;
        }, $route);

        // Only optional parameters ('/{page?}'): the home page is still '/'.
        return preg_match("~^{$pattern}$~", '') === 1 ? "(?:/|{$pattern})" : $pattern;
    }
}
