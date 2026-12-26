import { config } from './config.js'

// {slug}, {id:number} or, when it may be left out, {page?} (the slash before it goes along).
const PLACEHOLDER = /(\/?)\{(\w+)(?::(\w+))?(\?)?\}/g
const PLACEHOLDER_OR_TEXT = new RegExp(`${PLACEHOLDER.source}|[^/{]+|[^]`, 'g')

const PATTERNS = {
    string: '[a-zA-Z0-9\\-_\\[\\]\\(\\)]+',
    number: '[0-9]+',
    int: '[0-9]+',
}

/**
 * URL of a named route, same as to() in PHP.
 *
 *   to('home')                                  // http://site.com/
 *   to('customers.show', { slug: 'acme' })        // http://site.com/customers/acme
 *   to('customers.show', 'acme')                  // parameter by order
 *   to('customers.index', { page: 2 })             // a parameter the route does not have: ?page=2
 *   to('customers.index', {}, false)               // path only: /customers
 */
export function to(name, params = {}, absolute = true) {
    const definition = find(name)

    if (!definition) {
        throw new Error(`Route [${name}] not found. Does it have ->name() in routes/?`)
    }

    const values = normalize(params, definition.uri)
    const query = { ...values }

    const uri = definition.uri.replace(PLACEHOLDER, (_, slash, key, type, optional) => {
        if (values[key] === undefined || values[key] === null || values[key] === '') {
            if (optional) {
                delete query[key]

                return ''
            }

            throw new Error(`Route [${name}] requires parameter [${key}].`)
        }

        delete query[key]

        return slash + encodeURIComponent(String(values[key]))
    })

    const path = `${basePath()}/${uri.replace(/^\/+/, '')}`
    const search = buildQuery(query)
    const url = (absolute ? origin() : '') + path

    return search === '' ? url : `${url}?${search}`
}

/** Does the route exist in JavaScript? */
to.has = function has(name) {
    return find(name) !== null
}

/**
 * URL that changes the language. `redirect` carries the current page (path + query), and PHP
 * reads it with intended_url() to come back here.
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
 * With no arguments: name of the current route (or null).
 * With a name: is the page on this route? '*' is accepted: to.current('admin.*').
 * With params: the parameters must have those values too.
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

/** Parameters of the current route ({ slug: 'acme' }). */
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
        const keys = [...uri.matchAll(PLACEHOLDER)].map((match) => match[2])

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
            .replace(PLACEHOLDER_OR_TEXT, (text, slash, key, type, optional) => {
                if (key === undefined) {
                    return text.replace(/[.*+?^$|\\()[\]{}]/g, '\\$&')
                }

                keys.push(key)

                const part = `${slash}(${PATTERNS[type] || '[^/]+'})`

                return optional ? `(?:${part})?` : part
            })
        const pattern = new RegExp(`^${source || '/'}$`, 'i')
        // '/{page?}' with no page is the home page.
        const match = pattern.exec(path) ?? (path === '/' ? pattern.exec('') : null)

        if (!match) {
            continue
        }

        const found = {
            name,
            params: Object.fromEntries(keys
                .map((key, index) => [key, match[index + 1]])
                .filter(([, value]) => value !== undefined)
                .map(([key, value]) => [key, decodeURIComponent(value)])),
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
