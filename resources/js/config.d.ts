/** Rota como o PHP a manda para o JavaScript. */
export type RouteDefinition = string | { uri: string; methods: string[] }

/** Dados que o js_routes() imprime na root view (window.MUCRM). */
export interface MucrmRuntime {
    url: string
    routes: Record<string, RouteDefinition>
    assets: {
        public: string
        resource: string
        theme: string
        modules: string
        /** Raiz pública do disco padrão de uploads (storage_url). */
        storage: string
    }
}

/** window.MUCRM; lança um erro se a root view não tiver o js_routes(). */
export declare function config(): MucrmRuntime

declare global {
    var MUCRM: MucrmRuntime | undefined
}
