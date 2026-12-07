/** Parâmetros de uma rota: por nome ({ slug: 'flame' }) ou posicionais ('flame', ['flame', 2]). */
export type RouteParams =
    | Record<string, unknown>
    | string
    | number
    | Array<string | number>
    | null
    | undefined

export interface To {
    /**
     * URL de uma rota nomeada, igual ao to() do PHP. O que sobra dos parâmetros vira query string.
     *
     *   to('servers.show', { slug: 'flame' })   // http://site.com/servidores/flame
     *   to('servers.index', {}, false)           // só o caminho: /servidores
     *
     * @throws Error se a rota não existir ou faltar um parâmetro obrigatório.
     */
    (name: string, params?: RouteParams, absolute?: boolean): string

    /** A rota existe (e foi exposta para o JavaScript)? */
    has(name: string): boolean

    /** Nome da rota da URL atual, ou null. */
    current(): string | null

    /** A URL atual é dessa rota? Aceita curinga ('admin.*') e compara os parâmetros, se vierem. */
    current(name: string, params?: Record<string, unknown>): boolean

    /** Parâmetros da rota atual: { slug: 'flame' }. */
    params(): Record<string, string>
}

export declare const to: To
