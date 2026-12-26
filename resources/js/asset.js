import { config } from './config.js'

/** URL of a file in public/ (same as src() in PHP). */
export function src(file = '') {
    return join(config().assets.public, file)
}

/** Same as src(). */
export function asset(file = '') {
    return src(file)
}

/**
 * URL of an uploaded file, on the default disk of config/storage.php: public/uploads,
 * Cloudflare R2, S3... Same as storage_url() in PHP. A full link (https://...) comes back
 * as it is; empty returns ''.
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

/** URL of a file in public/assets/. */
export function resource(file = '') {
    return join(config().assets.resource, file)
}

/** URL of a file in themes/{active theme}/assets/. */
export function theme_src(file = '') {
    return join(config().assets.theme, file)
}

/** Same as theme_src(). */
export function theme_asset(file = '') {
    return theme_src(file)
}

/** URL of a file in app/modules/{module}/views/assets/ (/modules/{module}/assets/...). */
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
