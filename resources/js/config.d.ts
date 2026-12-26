/** A route as PHP sends it to JavaScript. */
export type RouteDefinition = string | { uri: string; methods: string[] }

/** Data the helpers of this package use: the site addresses, the active theme and the routes. */
export interface MucrmRuntime {
    url: string
    routes: Record<string, RouteDefinition>
    assets: {
        public: string
        resource: string
        theme: string
        modules: string
        /** Address where the uploads of the default disk start (used by storage_url()). */
        storage: string
    }
}

/** The data above (window.MUCRM). Throws if the page did not prepare it. */
export declare function config(): MucrmRuntime

declare global {
    var MUCRM: MucrmRuntime | undefined
}
