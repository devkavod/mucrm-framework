import type { Plugin } from 'vite'

export interface MucrmOptions {
    /** Entradas escolhidas à mão. Sem input, entra a de cada tema (themes/{tema}/vue/app.js, react/app.jsx...). */
    input?: string | string[]
    /** Recarregar o navegador quando um .php de app/, config/, routes/ ou themes/ muda. Padrão: true. */
    refresh?: boolean
    /** Padrão: 'public'. */
    publicDirectory?: string
    /** Padrão: 'build' (dentro de publicDirectory). */
    buildDirectory?: string
}

/** Plugin do Vite para projetos MUCRM: entradas dos temas, public/hot, manifest e aliases @ e @mucrm. */
export default function mucrm(options?: string | string[] | MucrmOptions): Plugin
