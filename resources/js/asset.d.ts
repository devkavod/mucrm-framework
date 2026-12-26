/** URL of a file in public/ (same as src() in PHP). */
export declare function src(file?: string): string

/** Same as src(). */
export declare function asset(file?: string): string

/**
 * URL of an uploaded file, on the default disk of config/storage.php (public/uploads, R2,
 * S3...). Same as storage_url() in PHP. A full link comes back as it is; empty returns ''.
 */
export declare function storage_url(path?: string | null): string

/** URL of a file in public/assets/. */
export declare function resource(file?: string): string

/** URL of a file in themes/{active theme}/assets/. */
export declare function theme_src(file?: string): string

/** Same as theme_src(). */
export declare function theme_asset(file?: string): string

/** URL of a file in app/modules/{module}/views/assets/ (/modules/{module}/assets/...). */
export declare function plugin_src(plugin: string, file?: string): string
