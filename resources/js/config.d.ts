/** Route shape as PHP sends it to JavaScript. */
export type RouteDefinition = string | { uri: string; methods: string[] }

/** Payload js_routes() used to print on the root view (window.MUCRM). */
export interface MucrmRuntime {
    url: string
    routes: Record<string, RouteDefinition>
    assets: {
        public: string
        resource: string
        theme: string
        modules: string
        /** Public root of the default upload disk (storage_url). */
        storage: string
    }
}

/** window.MUCRM; throws if the root view never set it up. */
export declare function config(): MucrmRuntime

declare global {
    var MUCRM: MucrmRuntime | undefined
}
