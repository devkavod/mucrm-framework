import type { Plugin } from 'vite'

export interface MucrmOptions {
    /** Manual entries. Without input, each theme entry is used (themes/{theme}/vue/app.js, react/app.jsx, …). */
    input?: string | string[]
    /** Full browser reload when a .php under app/, config/, routes/, or themes/ changes. Default: true. */
    refresh?: boolean
    /** Default: 'public'. */
    publicDirectory?: string
    /** Default: 'build' (inside publicDirectory). */
    buildDirectory?: string
}

/** Vite plugin for MUCRM: theme entries, public/hot, manifest, and @ / @mucrm aliases. */
export default function mucrm(options?: string | string[] | MucrmOptions): Plugin
