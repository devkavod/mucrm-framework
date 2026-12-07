const EXTENSION = /\.(vue|jsx|tsx|js|ts)$/

/**
 * Encontra a página pedida pelo servidor no resultado de import.meta.glob.
 *
 *   inertia('users/Index')        → pages/users/Index.vue
 *   inertia('shop::admin/Index')  → modules/shop/admin/Index.vue do tema (sobrescrita)
 *                                   ou app/modules/shop/views/{vue|react}/admin/Index.vue
 *
 *   resolve: (name) => resolvePage(name, import.meta.glob([
 *       './pages/**\/*.vue',
 *       './modules/**\/*.vue',
 *       '/app/modules/*\/views/vue/**\/*.vue',
 *   ])),
 */
export async function resolvePage(name, pages) {
    const loader = find(String(name), pages || {})

    if (!loader) {
        throw new Error(`Página Inertia [${name}] não encontrada. Procurei em: ${candidates(String(name)).map(String).join(', ')}`)
    }

    const module = typeof loader === 'function' ? await loader() : loader

    return module?.default ?? module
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
        throw new Error(`Nome de página Inertia inválido: [${name}].`)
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
