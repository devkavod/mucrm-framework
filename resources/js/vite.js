import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const RUNTIME = path.dirname(fileURLToPath(import.meta.url))

const LOCAL_ORIGIN = /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.1|\[::1\]|[^:]+\.test|[^:]+\.local)(?::\d+)?$/

const RELOAD_DIRS = ['app', 'config', 'routes', 'themes']

// Entradas procuradas em cada tema (mesma lista de vite::THEME_ENTRIES no PHP).
const THEME_ENTRIES = ['vue/app.js', 'vue/app.ts', 'react/app.jsx', 'react/app.tsx', 'react/app.js']

const THEMES_DIR = 'themes'

const ROUTES_ID = '\0virtual:mucrm-routes'

/**
 * Plugin do Vite para projetos MUCRM.
 *
 *   // vite.config.js
 *   import mucrm from './vendor/devkavod/mucrm-framework/resources/js/vite.js'
 *
 *   export default defineConfig({
 *       plugins: [mucrm(), vue()],
 *   })
 *
 * - Entradas: sem input, todo tema com vue/app.js ou react/app.jsx entra no build. Um tema
 *   novo é só uma pasta em themes/ — nada para configurar. input escolhe entradas à mão.
 * - npm run dev: grava a URL do dev server em public/hot (o vite() do PHP lê esse arquivo).
 * - npm run build: gera public/build com manifest.json.
 * - Aliases: @ → pasta do tema de quem importa (themes/{tema}/{vue|react});
 *   @mucrm → runtime do framework (to, src, resolvePage).
 * - Rotas: no npm run dev e no npm run build o plugin lê as rotas nomeadas e coloca
 *   no bundle. A lista não vai no HTML; o to() lê esse módulo.
 * - refresh: recarrega o navegador quando um .php de app/, config/, routes/ ou themes/ muda.
 *
 * @param {string|string[]|{input?: string|string[], refresh?: boolean, publicDirectory?: string, buildDirectory?: string}} [options]
 */
export default function mucrm(options) {
    const settings = resolveOptions(options)
    const hotFile = path.resolve(settings.publicDirectory, 'hot')
    let devUrl = null
    let building = false
    let projectRoot = process.cwd()
    let routesCache = null

    const removeHotFile = () => {
        if (fs.existsSync(hotFile)) {
            fs.rmSync(hotFile)
        }
    }

    const readRoutes = () => {
        if (routesCache !== null) {
            return routesCache
        }

        routesCache = exportRoutes(projectRoot)

        return routesCache
    }

    return {
        name: 'mucrm',
        enforce: 'post',

        configResolved(config) {
            projectRoot = config.root
        },

        config(user, { command }) {
            building = command === 'build'

            const server = user.server || {}
            const host = typeof server.host === 'string' && !['0.0.0.0', '::'].includes(server.host) ? server.host : 'localhost'
            const port = server.port || 5173
            const protocol = server.https ? 'https' : 'http'

            devUrl = server.origin || `${protocol}://${host}:${port}`

            return {
                base: user.base ?? (command === 'build' ? './' : '/'),
                publicDir: user.publicDir ?? false,
                build: {
                    manifest: user.build?.manifest ?? 'manifest.json',
                    outDir: user.build?.outDir ?? path.join(settings.publicDirectory, settings.buildDirectory),
                    emptyOutDir: user.build?.emptyOutDir ?? true,
                    rollupOptions: {
                        input: user.build?.rollupOptions?.input ?? settings.input,
                    },
                },
                server: {
                    host: server.host ?? 'localhost',
                    port,
                    strictPort: server.strictPort ?? true,
                    origin: devUrl,
                    cors: server.cors ?? { origin: LOCAL_ORIGIN },
                    watch: {
                        ignored: ['**/vendor/**', '**/storage/**', `**/${settings.publicDirectory}/${settings.buildDirectory}/**`],
                    },
                },
                resolve: {
                    alias: {
                        '@mucrm': RUNTIME,
                    },
                },
            }
        },

        // @/components/X → themes/{tema de quem importa}/{vue|react}/components/X.
        // Fora de um tema (ex.: página de módulo), usa a pasta da primeira entrada.
        async resolveId(source, importer, resolveOptions) {
            if (source === 'virtual:mucrm-routes') {
                return ROUTES_ID
            }

            if (!source.startsWith('@/')) {
                return null
            }

            const target = path.join(themeRoot(importer) ?? path.dirname(path.resolve(settings.input[0])), source.slice(2))
            const resolved = await this.resolve(target, importer, { ...resolveOptions, skipSelf: true })

            return resolved ?? target
        },

        load(id) {
            if (id !== ROUTES_ID) {
                return null
            }

            const configFile = pathToFileURL(path.join(RUNTIME, 'config.js')).href

            return {
                code: `import { boot } from ${JSON.stringify(configFile)}\nconst routes = ${readRoutes()}\nboot(routes)\nexport default routes\n`,
                moduleSideEffects: true,
            }
        },

        transform(code, id) {
            const file = path.resolve(id.split('?')[0])
            const entries = settings.input.map((entry) => path.resolve(entry))

            if (!entries.includes(file) || code.includes('virtual:mucrm-routes')) {
                return null
            }

            return {
                code: `import 'virtual:mucrm-routes'\n${code}`,
                map: null,
            }
        },

        buildStart() {
            if (!building) {
                return
            }

            removeHotFile()
            routesCache = null
            readRoutes()
        },

        configureServer(server) {
            routesCache = null
            readRoutes()

            server.httpServer?.once('listening', () => {
                const address = server.httpServer.address()
                let url = devUrl

                if (address && typeof address === 'object' && !server.config.server.origin) {
                    url = url.replace(/:\d+$/, `:${address.port}`)
                }

                fs.mkdirSync(path.dirname(hotFile), { recursive: true })
                fs.writeFileSync(hotFile, url)
            })

            const cleanup = () => {
                removeHotFile()
                process.exit()
            }

            process.on('exit', removeHotFile)
            process.once('SIGINT', cleanup)
            process.once('SIGTERM', cleanup)
            process.once('SIGHUP', cleanup)

            if (!settings.refresh) {
                return
            }

            const roots = RELOAD_DIRS.map((dir) => path.resolve(projectRoot, dir) + path.sep)
            let timer = null

            const refreshRoutes = (file) => {
                const absolute = path.resolve(file)

                if (!absolute.endsWith('.php') || !roots.some((root) => absolute.startsWith(root))) {
                    return
                }

                routesCache = null
                const mod = server.moduleGraph.getModuleById(ROUTES_ID)

                if (mod) {
                    server.moduleGraph.invalidateModule(mod)
                }

                clearTimeout(timer)
                timer = setTimeout(() => server.ws.send({ type: 'full-reload', path: '*' }), 50)
            }

            server.watcher.on('change', refreshRoutes)
            server.watcher.on('add', refreshRoutes)
            server.watcher.on('unlink', refreshRoutes)
        },
    }
}

function resolveOptions(options) {
    const settings = typeof options === 'string' || Array.isArray(options) ? { input: options } : { ...(options || {}) }
    let input = [].concat(settings.input || []).filter(Boolean)

    if (input.length === 0) {
        input = themeEntries()
    }

    if (input.length === 0) {
        throw new Error(
            'mucrm(): nenhum tema com vue/app.js ou react/app.jsx em themes/. '
            + 'Crie a entrada ou rode "php mucrm publish:inertia vue".'
        )
    }

    for (const entry of input) {
        if (!fs.existsSync(path.resolve(entry))) {
            throw new Error(`mucrm(): a entrada "${entry}" não existe.`)
        }
    }

    return {
        input,
        refresh: settings.refresh ?? true,
        publicDirectory: trimSlashes(settings.publicDirectory ?? 'public'),
        buildDirectory: trimSlashes(settings.buildDirectory ?? 'build'),
    }
}

/** Primeira entrada de cada tema: themes/{tema}/vue/app.js, react/app.jsx... */
function themeEntries() {
    if (!fs.existsSync(THEMES_DIR)) {
        return []
    }

    return fs.readdirSync(THEMES_DIR, { withFileTypes: true })
        .filter((dir) => dir.isDirectory() && !dir.name.startsWith('.'))
        .map((dir) => THEME_ENTRIES.map((entry) => `${THEMES_DIR}/${dir.name}/${entry}`).find((file) => fs.existsSync(file)))
        .filter(Boolean)
        .sort()
}

/** themes/{tema}/{vue|react} do arquivo que importa, ou null. */
function themeRoot(importer) {
    if (!importer) {
        return null
    }

    const file = path.resolve(importer.split('?')[0])
    const themes = path.resolve(THEMES_DIR) + path.sep

    if (!file.startsWith(themes)) {
        return null
    }

    const parts = file.slice(themes.length).split(path.sep)

    return parts.length > 2 ? path.join(themes, parts[0], parts[1]) : null
}

function trimSlashes(value) {
    return String(value).replace(/^\/+|\/+$/g, '')
}

/** JSON {nome: {uri, methods}} lido no dev e no build. Não é um comando à parte. */
function exportRoutes(root) {
    const php = process.env.PHP_BINARY || 'php'
    const script = path.join(RUNTIME, 'routes.php')
    const result = spawnSync(php, [script, root], {
        cwd: root,
        encoding: 'utf8',
        windowsHide: true,
    })

    if (result.error) {
        throw new Error(`mucrm(): não consegui executar o php (${php}).\n${result.error.message}`)
    }

    const line = (result.stdout || '').trim()

    if (result.status !== 0 || !line.startsWith('{')) {
        const detail = (result.stderr || result.stdout || 'sem saída').trim()
        throw new Error(`mucrm(): não consegui ler as rotas do projeto.\n${detail}`)
    }

    return line
}
