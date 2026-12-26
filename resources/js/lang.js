/**
 * Translations in JavaScript. Same keys as __() and trans_choice() in PHP.
 *
 * The mucrm() Vite plugin creates one file per language on npm run dev / npm run build. It gets
 * the texts from PHP (resources/js/lang.php).
 *
 * Files, inside public/build:
 *   lang/manifest.json
 *   assets/lang/{locale}-{hash}.js
 *
 * locale (current language) and fallbackLocale (used when a text is missing) come from the
 * Inertia props, or from setLocale(). The layout calls bootFromPage() and hydrateFromWindow().
 *
 *   import { t } from '@mucrm/lang.js'
 *   t('app.welcome')
 *   t('app.hello', { name: 'André' })
 *   t.choice('validation.items', 3)
 */

let locale = 'pt_BR'
let fallbackLocale = 'pt_BR'
/** @type {Record<string, Record<string, any>>} */
const catalogs = Object.create(null)
/** @type {Record<string, Promise<Record<string, any>>>} */
const loading = Object.create(null)
/** @type {string|null} */
let manifestUrl = null
/** @type {Record<string, {file: string, hash: string}>|null} */
let manifest = null

/**
 * Loads the texts that PHP's js_lang() put in the HTML (window.__MUCRM_TRANSLATOR__). This way
 * t() works right away, and the page does not show the keys ('app.welcome') for a moment.
 * The layout calls it together with bootFromPage().
 *
 * @returns {boolean} true when at least one catalog was registered
 */
export function hydrateFromWindow() {
    const data = globalThis.__MUCRM_TRANSLATOR__

    if (!data || typeof data !== 'object') {
        return false
    }

    if (typeof data.locale === 'string' && data.locale !== '') {
        setLocale(data.locale)
    }

    if (typeof data.fallbackLocale === 'string' && data.fallbackLocale !== '') {
        setFallbackLocale(data.fallbackLocale)
    }

    const incoming = data.catalogs && typeof data.catalogs === 'object' ? data.catalogs : null

    if (!incoming) {
        return false
    }

    let count = 0

    for (const [loc, catalog] of Object.entries(incoming)) {
        if (catalog && typeof catalog === 'object') {
            catalogs[loc] = catalog
            count++
        }
    }

    return count > 0
}

/** @param {string} loc */
export function hasCatalog(loc) {
    return Boolean(catalogs[loc])
}

// Load the texts of the HTML as soon as this file is imported, before the first page is drawn.
hydrateFromWindow()

/**
 * @param {Record<string, any>} data
 * @param {string} key
 */
function dataGet(data, key) {
    if (Object.prototype.hasOwnProperty.call(data, key)) {
        return data[key]
    }

    const segments = key.split('.')
    let cursor = data

    for (const segment of segments) {
        if (cursor == null || typeof cursor !== 'object' || !(segment in cursor)) {
            return undefined
        }

        cursor = cursor[segment]
    }

    return cursor
}

/**
 * @param {string} line
 * @param {Record<string, string|number|null|undefined>} [replace]
 */
function makeReplacements(line, replace = {}) {
    const keys = Object.keys(replace)

    if (keys.length === 0) {
        return line
    }

    keys.sort((a, b) => b.length - a.length)

    let out = line

    for (const key of keys) {
        const value = replace[key]
        out = out.split(`:${key}`).join(value == null ? '' : String(value))
    }

    return out
}

/**
 * @param {number} number
 * @param {string} range
 */
function inRange(number, range) {
    const parts = range.split(',', 2)
    const from = parts[0].trim()
    const to = (parts[1] ?? parts[0]).trim()
    const min = from === '*' ? -Infinity : Number(from)
    const max = to === '*' ? Infinity : Number(to)

    return number >= min && number <= max
}

/**
 * @param {string} line
 * @param {number} number
 */
function choose(line, number) {
    const segments = line.split('|')

    if (segments.length === 1) {
        return line
    }

    for (const raw of segments) {
        const segment = raw.trim()
        let m = segment.match(/^\{(-?\d+)\}\s*([\s\S]*)$/)

        if (m) {
            if (Number(m[1]) === Number(number)) {
                return m[2]
            }

            continue
        }

        m = segment.match(/^\[([^\]]+)\]\s*([\s\S]*)$/)

        if (m && inRange(number, m[1])) {
            return m[2]
        }
    }

    const index = Number(number) === 1 ? 0 : Math.min(1, segments.length - 1)
    const plain = []

    for (const raw of segments) {
        const segment = raw.trim()

        if (/^\{|^\[/.test(segment)) {
            continue
        }

        plain.push(segment)
    }

    if (plain.length === 0) {
        return segments[Math.min(index, segments.length - 1)].trim()
    }

    return plain[Math.min(index, plain.length - 1)]
}

/**
 * @param {string} key
 * @param {string} loc
 */
function lineFrom(key, loc) {
    const catalog = catalogs[loc]

    if (!catalog) {
        return null
    }

    const parts = key.split('.')

    if (parts.length < 2 || !parts[0] || !parts.slice(1).join('.')) {
        return null
    }

    const group = parts[0]
    const item = parts.slice(1).join('.')
    const groupData = catalog[group]

    if (!groupData || typeof groupData !== 'object') {
        return null
    }

    const value = dataGet(groupData, item)

    return typeof value === 'string' ? value : null
}

function buildBaseUrl() {
    const base = (typeof globalThis.MUCRM === 'object' && globalThis.MUCRM?.url)
        ? String(globalThis.MUCRM.url).replace(/\/+$/, '')
        : ''

    return `${base}/build`
}

function resolveManifestUrl() {
    if (manifestUrl) {
        return manifestUrl
    }

    manifestUrl = `${buildBaseUrl()}/lang/manifest.json`

    return manifestUrl
}

/** Forgets the loaded texts and the list of files, so they are loaded again. */
export function flush() {
    for (const key of Object.keys(catalogs)) {
        delete catalogs[key]
    }

    for (const key of Object.keys(loading)) {
        delete loading[key]
    }

    manifest = null
    manifestUrl = null
}

async function loadManifest() {
    if (manifest) {
        return manifest
    }

    const response = await fetch(resolveManifestUrl(), { credentials: 'same-origin', cache: 'no-cache' })

    if (!response.ok) {
        throw new Error(`lang: manifest HTTP ${response.status}`)
    }

    manifest = await response.json()

    return manifest
}

/**
 * @param {string} loc
 * @returns {Promise<Record<string, any>>}
 */
export async function load(loc = locale) {
    if (catalogs[loc]) {
        return catalogs[loc]
    }

    if (loading[loc]) {
        return loading[loc]
    }

    loading[loc] = (async () => {
        const map = await loadManifest()
        const entry = map[loc]

        if (!entry?.file) {
            throw new Error(`lang: locale "${loc}" not in manifest`)
        }

        // entry.file starts inside public/build (e.g. assets/lang/pt_BR-abc.js)
        const url = `${buildBaseUrl()}/${String(entry.file).replace(/^\/+/, '')}`
        const mod = await import(/* @vite-ignore */ url)
        catalogs[loc] = mod.default || mod

        return catalogs[loc]
    })()

    try {
        return await loading[loc]
    } finally {
        delete loading[loc]
    }
}

/**
 * @param {string} loc
 * @param {Record<string, any>} catalog
 */
export function register(loc, catalog) {
    catalogs[loc] = catalog
}

/**
 * @param {string} loc
 */
export function setLocale(loc) {
    locale = loc
}

export function getLocale() {
    return locale
}

/**
 * @param {string} loc
 */
export function setFallbackLocale(loc) {
    fallbackLocale = loc
}

export function getFallbackLocale() {
    return fallbackLocale
}

/**
 * The text of the key, with the :names replaced. Uses only languages already loaded with
 * load(), register() or the HTML; it does not wait for a download.
 *
 * @param {string} key
 * @param {Record<string, string|number|null|undefined>} [replace]
 * @param {string} [loc]
 */
export function t(key, replace = {}, loc = locale) {
    let line = lineFrom(key, loc)

    if (line === null && loc !== fallbackLocale) {
        line = lineFrom(key, fallbackLocale)
    }

    if (line === null) {
        return makeReplacements(key, replace)
    }

    return makeReplacements(line, replace)
}

/**
 * The text of the key, choosing singular or plural by the number.
 *
 * @param {string} key
 * @param {number} number
 * @param {Record<string, string|number|null|undefined>} [replace]
 * @param {string} [loc]
 */
t.choice = function choice(key, number, replace = {}, loc = locale) {
    let line = lineFrom(key, loc)

    if (line === null && loc !== fallbackLocale) {
        line = lineFrom(key, fallbackLocale)
    }

    if (line === null) {
        line = key
    }

    const segment = choose(line, number)

    return makeReplacements(segment, { count: number, ...replace })
}

t.setLocale = setLocale
t.getLocale = getLocale
t.setFallbackLocale = setFallbackLocale
t.getFallbackLocale = getFallbackLocale
t.load = load
t.register = register
t.flush = flush
t.hydrateFromWindow = hydrateFromWindow
t.hasCatalog = hasCatalog

/**
 * Sets the language from the Inertia props. Call it once, when the layout starts.
 *
 * @param {{locale?: string, fallbackLocale?: string}} props
 */
export function bootFromPage(props = {}) {
    if (typeof props.locale === 'string' && props.locale !== '') {
        setLocale(props.locale)
    }

    if (typeof props.fallbackLocale === 'string' && props.fallbackLocale !== '') {
        setFallbackLocale(props.fallbackLocale)
    }

    // Keep the texts that came in the HTML (first visit or full reload).
    hydrateFromWindow()
}

export default t
