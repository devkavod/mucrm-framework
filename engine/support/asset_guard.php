<?php

namespace MUCRM\engine\support;

/**
 * Answers 404 for a static file (image, CSS, JavaScript) that does not exist.
 * Runs before the router, so the app does not look for a route for it.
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
     * Checks the address of the request. If it ends in one of the extensions above, answers
     * 404 and ends the script.
     *
     * @param string $path Path of the current request (/images/logo.png).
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
