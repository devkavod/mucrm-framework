const EXTENSION = /\.(vue|jsx|tsx|js|ts)$/

// Messages of Chrome, Firefox, Safari and Vite when a file does not load. An error in the page's own code is not here.
const NOT_LOADED = /dynamically imported module|importing a module script failed|unable to preload css/i

/**
 * Finds the page the server asked for in the list of files from import.meta.glob.
 *
 *   inertia('users/Index')        → pages/users/Index.vue
 *   inertia('shop::admin/Index')  → theme modules/shop/admin/Index.vue (override)
 *                                   or app/modules/shop/views/{vue|react}/admin/Index.vue
 *
 *   resolve: (name) => resolvePage(name, import.meta.glob([
 *       './pages/**\/*.vue',
 *       './modules/**\/*.vue',
 *       '/app/modules/*\/views/vue/**\/*.vue',
 *   ])),
 *
 * With js_recovery() in the root view, when a page file does not load (a tab open since before
 * a deploy, for example), the page reloads instead of staying blank.
 */
export async function resolvePage(name, pages) {
    const loader = find(String(name), pages || {})

    if (!loader) {
        throw new Error(`Inertia page [${name}] not found. Looked in: ${candidates(String(name)).map(String).join(', ')}`)
    }

    const module = typeof loader === 'function' ? await load(loader) : loader

    return module?.default ?? module
}

/**
 * Handles a session that expired in the middle of a form (419). Without this, Inertia shows the
 * error page in a white window over everything.
 *
 *   handleExpiredSession(router, toast.error)
 *
 * Signed in: the page is fetched again, with no full reload. If the login is over, the app
 * goes to the login page; if not, what was typed stays. Guest: only the message, because the
 * 419 response already brought a new session and the next submit works.
 *
 * @returns a function that turns it off
 */
export function handleExpiredSession(router, notify) {
    let signedIn = false
    let refreshing = false

    const stops = [
        router.on('navigate', (event) => {
            signedIn = isSignedIn(event.detail.page)
        }),
        router.on('httpException', (event) => {
            if (event.detail.response.status !== 419) {
                return
            }

            event.preventDefault()

            if (!signedIn) {
                notify(text('stale'))
                return
            }

            if (refreshing) {
                return
            }

            refreshing = true
            router.visit(window.location.href, {
                replace: true,
                preserveState: true,
                preserveScroll: true,
                onSuccess: (page) => notify(text(isSignedIn(page) ? 'stale' : 'expired')),
                onFinish: () => {
                    refreshing = false
                },
            })
        }),
    ]

    return () => stops.forEach((stop) => stop())
}

/** props.auth has one key per guard: { user: {…}, admin: null }. */
function isSignedIn(page) {
    return Object.values(page?.props?.auth ?? {}).some(Boolean)
}

/** Texts come from js_recovery(), in the page's language. */
function text(key) {
    return globalThis.window?.__MUCRM_RECOVERY__?.text?.[key] || {
        stale: 'The page was open for too long. Check the data and try again.',
        expired: 'Your session expired. Sign in again to continue.',
    }[key]
}

async function load(loader) {
    try {
        return await loader()
    } catch (error) {
        const retry = globalThis.window?.__MUCRM_RECOVERY__?.retry

        if (!retry || !NOT_LOADED.test(String(error?.message))) {
            throw error
        }

        console.error(error)
        retry()

        // The page is about to reload: never answer, so no error appears before that.
        return new Promise(() => {})
    }
}

function find(name, pages) {
    const entries = Object.keys(pages).map((key) => [key.replace(/\\/g, '/').replace(EXTENSION, ''), key])

    for (const pattern of candidates(name)) {
        const hit = entries.find(([path]) => pattern.test(path))

        if (hit) {
            return pages[hit[1]]
        }
    }

    return null
}

function candidates(name) {
    if (!/^([a-z][a-z0-9_]*::)?[A-Za-z0-9_\-]+(\/[A-Za-z0-9_\-]+)*$/.test(name)) {
        throw new Error(`Invalid Inertia page name: [${name}].`)
    }

    const [module, page] = name.includes('::') ? name.split('::') : [null, name]
    const path = escape(page)

    if (module === null) {
        return [new RegExp(`^(?!.*\\/app\\/modules\\/)(?:\\.|.*)\\/pages\\/${path}$`)]
    }

    const slug = escape(module)

    return [
        new RegExp(`^(?!.*\\/app\\/modules\\/)(?:\\.|.*)\\/modules\\/${slug}\\/${path}$`),
        new RegExp(`(?:^|\\/)app\\/modules\\/${slug}\\/views\\/[^/]+\\/${path}$`),
    ]
}

function escape(value) {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}
