import type { Plugin } from 'vite'

export interface MucrmOptions {
    /** Files where the build starts. Without input, each theme's own is used (themes/{theme}/vue/app.js, react/app.jsx, …). */
    input?: string | string[]
    /** Reload the browser when a .php file in app/, config/, routes/, or themes/ changes. Default: true. */
    refresh?: boolean
    /** Default: 'public'. */
    publicDirectory?: string
    /** Default: 'build' (inside publicDirectory). */
    buildDirectory?: string
}

/** Vite plugin of MUCRM: finds the themes, connects Vite to PHP, and creates the @ and @mucrm shortcuts. */
export default function mucrm(options?: string | string[] | MucrmOptions): Plugin
