/**
 * url and assets come from the page's data-mucrm div.
 * routes come from the bundle (virtual:mucrm-routes), not the HTML.
 */
export function boot(routes) {
    const fromDom = readRoot()
    const current = globalThis.MUCRM && typeof globalThis.MUCRM === 'object' ? globalThis.MUCRM : {}

    globalThis.MUCRM = {
        url: fromDom.url || current.url || '',
        assets: fromDom.assets || current.assets || {},
        routes: routes && typeof routes === 'object' ? routes : (current.routes || {}),
    }
}

export function config() {
    const data = globalThis.MUCRM

    if (!data || typeof data !== 'object') {
        throw new Error('window.MUCRM not found. The theme entry needs the mucrm() Vite plugin (data-mucrm on the root view).')
    }

    return data
}

function readRoot() {
    const el = globalThis.document?.querySelector?.('[data-mucrm]')

    if (!el) {
        return {}
    }

    try {
        const parsed = JSON.parse(el.getAttribute('data-mucrm') || '')

        return {
            url: typeof parsed.url === 'string' ? parsed.url : '',
            assets: parsed.assets && typeof parsed.assets === 'object' ? parsed.assets : {},
        }
    } catch {
        return {}
    }
}
