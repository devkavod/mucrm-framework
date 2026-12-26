/** Route parameters by name ({ slug: 'acme' }) or in order ('acme', ['acme', 2]). */
export type RouteParams =
    | Record<string, unknown>
    | string
    | number
    | Array<string | number>
    | null
    | undefined

export interface To {
    /**
     * URL of a named route, same as to() in PHP. Parameters the route does not have go after the "?".
     *
     *   to('customers.show', { slug: 'acme' }) // http://site.com/customers/acme
     *   to('customers.index', {}, false)         // path only: /customers
     *
     * @throws Error when the route does not exist or a required parameter is missing.
     */
    (name: string, params?: RouteParams, absolute?: boolean): string

    /** Does the route exist in JavaScript? */
    has(name: string): boolean

    /** Current URL route name, or null. */
    current(): string | null

    /** Is the page on this route? Accepts '*' ('admin.*') and can also compare the parameters. */
    current(name: string, params?: Record<string, unknown>): boolean

    /** Parameters of the current route: { slug: 'acme' }. */
    params(): Record<string, string>
}

export declare const to: To

/** Options for localeSwitchUrl(). */
export interface LocaleSwitchOptions {
    /** Route name (default: locale.switch). */
    route?: string
    /** Where to go back to; default: the current page. */
    redirect?: string
    /** Absolute URL (default: true). */
    absolute?: boolean
}

/**
 * URL that changes the language and comes back to the current page
 * (PHP reads the return address with intended_url()).
 */
export declare function localeSwitchUrl(locale: string, options?: LocaleSwitchOptions): string
