<?php

namespace MUCRM\engine\support;

/**
 * Stops the app from treating static files as routes.
 * Runs before routing so asset paths are not handled as dynamic routes.
 */
class asset_guard
{
    /**
     * Known file extensions, grouped by kind.
     *
     * @var array<string, array<int, string>>
     */
    protected static array $extensions = [
        'web'    => ['css', 'js', 'map', 'scss'],
        'images' => ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'ico'],
        'fonts'  => ['woff', 'woff2', 'ttf', 'otf'],
        'docs'   => ['pdf', 'doc', 'docx', 'zip', 'rar'],
    ];

    private static ?array $flattened = null;

    /**
     * Checks the request path.
     *
     * If the path ends in a protected extension, the script stops with a 404.
     * That keeps the router from spending memory on files that are missing or static.
     *
     * @param string $path Path (URI) of the current request.
     */
    public static function enforce(string $path): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (empty($extension)) {
            return;
        }

        if (self::$flattened === null) {
            self::$flattened = array_merge(...array_values(self::$extensions));
        }

        if (in_array($extension, self::$flattened)) {
            \MUCRM\engine\http\status::send(404);

            \MUCRM\engine\core\kernel::terminate();
        }
    }
}
