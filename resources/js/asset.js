import { config } from './config.js'

/** URL de um arquivo em public/ (igual ao src() do PHP). */
export function src(file = '') {
    return join(config().assets.public, file)
}

/** Mesmo que src(). */
export function asset(file = '') {
    return src(file)
}

/** URL de um arquivo em public/assets/. */
export function resource(file = '') {
    return join(config().assets.resource, file)
}

/** URL de um arquivo em themes/{tema ativo}/assets/. */
export function theme_src(file = '') {
    return join(config().assets.theme, file)
}

/** Mesmo que theme_src(). */
export function theme_asset(file = '') {
    return theme_src(file)
}

/** URL de um arquivo em app/modules/{módulo}/views/assets/ (/modules/{módulo}/assets/...). */
export function plugin_src(plugin, file = '') {
    if (!/^[A-Za-z0-9_]+$/.test(String(plugin || ''))) {
        throw new Error('Nome de módulo inválido para plugin_src().')
    }

    return join(`${config().assets.modules}/${plugin}/assets`, file)
}

function join(dir, file) {
    const base = String(dir || '').replace(/\/+$/, '')
    const path = String(file || '').replace(/^\/+/, '')

    return path === '' ? base : `${base}/${path}`
}
