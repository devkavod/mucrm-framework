/** URL de um arquivo em public/ (igual ao src() do PHP). */
export declare function src(file?: string): string

/** Mesmo que src(). */
export declare function asset(file?: string): string

/**
 * URL de um arquivo enviado (upload), no disco padrão do config/storage.php (public/uploads,
 * R2, S3...). Igual ao storage_url() do PHP. Link completo volta como está; vazio devolve ''.
 */
export declare function storage_url(path?: string | null): string

/** URL de um arquivo em public/assets/. */
export declare function resource(file?: string): string

/** URL de um arquivo em themes/{tema ativo}/assets/. */
export declare function theme_src(file?: string): string

/** Mesmo que theme_src(). */
export declare function theme_asset(file?: string): string

/** URL de um arquivo em app/modules/{módulo}/views/assets/ (/modules/{módulo}/assets/...). */
export declare function plugin_src(plugin: string, file?: string): string
