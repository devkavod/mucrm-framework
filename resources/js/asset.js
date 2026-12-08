import { config } from './config.js'

/** URL de um arquivo em public/ (igual ao src() do PHP). */
export function src(file = '') {
    return join(config().assets.public, file)
}

/** Mesmo que src(). */
export function asset(file = '') {
    return src(file)
}

/**
 * URL de um arquivo enviado (upload), no disco padrão do config/storage.php: public/uploads,
 * Cloudflare R2, S3... Igual ao storage_url() do PHP. Um link completo (https://...) volta
 * como está; vazio devolve ''.
 *
 *   storage_url(product.image)   // 'products/a1b2.webp' → 'https://img.loja.com/products/a1b2.webp'
 */
export function storage_url(path = '') {
    if (!path) {
        return ''
    }

    if (/^https?:\/\//i.test(path)) {
        return path
    }

    return join(config().assets.storage, path)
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
