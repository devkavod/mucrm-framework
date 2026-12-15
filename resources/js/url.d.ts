/** Route params by name ({ slug: 'flame' }) or positional ('flame', ['flame', 2]). */
export type RouteParams =
    | Record<string, unknown>
    | string
    | number
    | Array<string | number>
    | null
    | undefined

export interface To {
    /**
     * Named-route URL, same idea as PHP to(). Leftover params become the query string.
     *
     *   to('servers.show', { slug: 'flame' })   // http://site.com/servidores/flame
     *   to('servers.index', {}, false)           // path only: /servidores
     *
     * @throws Error when the route is missing or a required param is absent.
     */
    (name: string, params?: RouteParams, absolute?: boolean): string

    /** Whether the route exists and was exposed to JavaScript. */
    has(name: string): boolean

    /** Current URL route name, or null. */
    current(): string | null

    /** Whether the current URL matches this route. Supports wildcards ('admin.*') and optional param checks. */
    current(name: string, params?: Record<string, unknown>): boolean

    /** Params for the current route: { slug: 'flame' }. */
    params(): Record<string, string>
}

export declare const to: To

/** Options for localeSwitchUrl(). */
export interface LocaleSwitchOptions {
    /** Route name (default: locale.switch). */
    route?: string
    /** Return path/URL; default: browser pathname + search. */
    redirect?: string
    /** Absolute URL (default: true). */
    absolute?: boolean
}

/**
 * Locale-switch route URL with a redirect back to the current page.
 * PHP resolves it with intended_url() and keeps you on the same URL.
 */
export declare function localeSwitchUrl(locale: string, options?: LocaleSwitchOptions): string
