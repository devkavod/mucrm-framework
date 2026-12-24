import { config } from './config.js'

const PLACEHOLDER = /\{(\w+)(?::(\w+))?\}/g

const PATTERNS = {
    string: '[a-zA-Z0-9\\-_\\[\\]\\(\\)]+',
    number: '[0-9]+',
}

/**
 * Named-route URL, same idea as PHP to().
 *
 *   to('home')                                  // http://site.com/
 *   to('customers.show', { slug: 'acme' })        // http://site.com/customers/acme
 *   to('customers.show', 'acme')                  // positional param
 *   to('customers.index', { page: 2 })             // leftover becomes query: ?page=2
 *   to('customers.index', {}, false)               // path only: /customers
 */
export function to(name, params = {}, absolute = true) {
    const definition = find(name)

    if (!definition) {
        throw new Error(`Route [${name}] not found. Does it have ->name() in routes/?`)
    }

    const values = normalize(params, definition.uri)
    const query = { ...values }

    const uri = definition.uri.replace(PLACEHOLDER, (_, key) => {
        if (values[key] === undefined || values[key] === null || values[key] === '') {
            throw new Error(`Route [${name}] requires parameter [${key}].`)
        }

        delete query[key]

        return encodeURIComponent(String(values[key]))
    })

    const path = `${basePath()}/${uri.replace(/^\/+/, '')}`
    const search = buildQuery(query)
    const url = (absolute ? origin() : '') + path

    return search === '' ? url : `${url}?${search}`
}

/** Whether the route exists and was exposed to JavaScript. */
to.has = function has(name) {
    return find(name) !== null
}

/**
 * Locale-switch route URL with `redirect` set to the current page (path + query).
 * PHP uses intended_url() to come back here; it does not rely on Referer.
 *
 *   localeSwitchUrl('en')
 *   localeSwitchUrl('pt_BR', { route: 'locale.switch' })
 *
 * @param {string} locale
 * @param {{ route?: string, redirect?: string, absolute?: boolean }} [options]
 */
export function localeSwitchUrl(locale, options = {}) {
    const routeName = options.route ?? 'locale.switch'
    const absolute = options.absolute !== false
    const redirect = options.redirect
        ?? (typeof globalThis.location?.pathname === 'string'
            ? `${globalThis.location.pathname}${globalThis.location.search || ''}`
            : '/')

    return to(routeName, { locale, redirect }, absolute)
}

/**
 * With no args: current URL route name (or null).
 * With a name: does the current URL match? Wildcards work: to.current('admin.*').
 * With params: those values must match too.
 */
to.current = function current(name, params) {
    const found = currentRoute()

    if (name === undefined) {
        return found ? found.name : null
    }

    if (!found || !wildcard(name).test(found.name)) {
        return false
    }

    if (!params || typeof params !== 'object') {
        return true
    }

    return Object.entries(params).every(([key, value]) => String(found.params[key]) === String(value))
}

/** Params for the current route ({ slug: 'acme' }). */
to.params = function params() {
    const found = currentRoute()

    return found ? { ...found.params } : {}
}

function find(name) {
    const item = config().routes?.[name]

    if (typeof item === 'string') {
        return { uri: item, methods: ['GET'] }
    }

    return item && typeof item.uri === 'string' ? item : null
}

function normalize(params, uri) {
    if (params === null || params === undefined) {
        return {}
    }

    if (typeof params !== 'object' || Array.isArray(params)) {
        const list = Array.isArray(params) ? params : [params]
        const keys = [...uri.matchAll(PLACEHOLDER)].map((match) => match[1])

        return Object.fromEntries(keys.slice(0, list.length).map((key, index) => [key, list[index]]))
    }

    return { ...params }
}

function buildQuery(query) {
    const search = new URLSearchParams()

    const append = (key, value) => {
        if (value === undefined || value === null) {
            return
        }

        if (Array.isArray(value)) {
            value.forEach((item) => append(`${key}[]`, item))
        } else if (typeof value === 'object') {
            Object.entries(value).forEach(([child, item]) => append(`${key}[${child}]`, item))
        } else {
            search.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value))
        }
    }

    Object.entries(query).forEach(([key, value]) => append(key, value))

    return search.toString()
}

function currentRoute() {
    if (typeof window === 'undefined') {
        return null
    }

    const base = basePath()
    let path = decodeURI(window.location.pathname).replace(/\/+$/, '') || '/'

    if (base !== '' && path.toLowerCase().startsWith(base.toLowerCase())) {
        path = path.slice(base.length) || '/'
    }

    const routes = config().routes || {}
    let fallback = null

    for (const name of Object.keys(routes)) {
        const definition = find(name)
        const keys = []
        const source = definition.uri
            .replace(/\/+$/, '')
            .replace(/[.*+?^$|\\]/g, '\\$&')
            .replace(PLACEHOLDER, (_, key, type) => {
                keys.push(key)

                return `(${PATTERNS[type] || '[^/]+'})`
            })
        const match = new RegExp(`^${source || '/'}$`, 'i').exec(path)

        if (!match) {
            continue
        }

        const found = {
            name,
            params: Object.fromEntries(keys.map((key, index) => [key, decodeURIComponent(match[index + 1])])),
        }

        if (definition.methods.includes('GET')) {
            return found
        }

        fallback ??= found
    }

    return fallback
}

function wildcard(pattern) {
    return new RegExp(`^${String(pattern).replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*')}$`)
}

function origin() {
    try {
        return new URL(config().url).origin
    } catch {
        return ''
    }
}

function basePath() {
    try {
        return new URL(config().url).pathname.replace(/\/+$/, '')
    } catch {
        return ''
    }
}
