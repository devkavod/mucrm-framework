import { createHash } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const RUNTIME = path.dirname(fileURLToPath(import.meta.url))

const LOCAL_ORIGIN = /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.1|\[::1\]|[^:]+\.test|[^:]+\.local)(?::\d+)?$/

const RELOAD_DIRS = ['app', 'config', 'routes', 'themes']

// Theme entry candidates (same list as vite::THEME_ENTRIES in PHP).
const THEME_ENTRIES = ['vue/app.js', 'vue/app.ts', 'react/app.jsx', 'react/app.tsx', 'react/app.js']

const THEMES_DIR = 'themes'

const ROUTES_ID = '\0virtual:mucrm-routes'

/**
 * Vite plugin for MUCRM apps.
 *
 *   // vite.config.js (shipped by the skeleton / publish:inertia)
 *   import mucrm from '…'
 *
 *   export default defineConfig({
 *       plugins: [mucrm(), vue()],
 *   })
 *
 * Without input, every theme with vue/app.js or react/app.jsx joins the build.
 * npm run dev writes public/hot and watches lang/ (plus engine/lang).
 * npm run build emits the manifest, named routes, and locale bundles.
 * Aliases: @ → current theme; @mucrm → runtime (to, src, t, resolvePage).
 * Locales come from the Translator via resources/js/lang.php (no separate CLI step).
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
    /** @type {Record<string, any>|null} */
    let langCatalogsCache = null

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

    const readLangCatalogs = () => {
        if (langCatalogsCache !== null) {
            return langCatalogsCache
        }

        langCatalogsCache = exportLangCatalogs(projectRoot)

        return langCatalogsCache
    }

    const writeDevLangBundles = () => {
        const catalogs = readLangCatalogs()
        const buildDir = path.resolve(projectRoot, settings.publicDirectory, settings.buildDirectory)
        writeLangBundles(buildDir, catalogs)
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
            langCatalogsCache = null
            readRoutes()
            readLangCatalogs()
        },

        // Locale bundles go into Vite's outDir (they survive emptyOutDir).
        generateBundle() {
            if (!building) {
                return
            }

            const catalogs = readLangCatalogs()
            const { files, manifest } = materializeLangBundles(catalogs)

            for (const { fileName, source } of files) {
                this.emitFile({ type: 'asset', fileName, source })
            }

            this.emitFile({
                type: 'asset',
                fileName: 'lang/manifest.json',
                source: `${JSON.stringify(manifest, null, 4)}\n`,
            })
        },

        configureServer(server) {
            routesCache = null
            langCatalogsCache = null
            readRoutes()
            writeDevLangBundles()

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

            const langRoots = langWatchRoots(projectRoot)
            let langTimer = null

            const refreshLang = (file) => {
                const absolute = path.resolve(file)

                if (!isLangSourceFile(absolute, langRoots)) {
                    return
                }

                langCatalogsCache = null
                clearTimeout(langTimer)
                langTimer = setTimeout(() => {
                    try {
                        writeDevLangBundles()
                        server.ws.send({ type: 'full-reload', path: '*' })
                    } catch (error) {
                        server.config.logger.error(`mucrm(): failed to rebuild locales.\n${error.message}`)
                    }
                }, 50)
            }

            for (const root of langRoots) {
                if (fs.existsSync(root)) {
                    server.watcher.add(root)
                }
            }

            server.watcher.on('change', refreshLang)
            server.watcher.on('add', refreshLang)
            server.watcher.on('unlink', refreshLang)
            server.watcher.on('addDir', refreshLang)
            server.watcher.on('unlinkDir', refreshLang)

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

                // Alterações em lang/ já são tratadas por refreshLang.
                if (isLangSourceFile(absolute, langRoots)) {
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
            'mucrm(): no theme with vue/app.js or react/app.jsx under themes/. '
            + 'Add an entry or run "php mucrm publish:inertia vue".'
        )
    }

    for (const entry of input) {
        if (!fs.existsSync(path.resolve(entry))) {
            throw new Error(`mucrm(): entry "${entry}" does not exist.`)
        }
    }

    return {
        input,
        refresh: settings.refresh ?? true,
        publicDirectory: trimSlashes(settings.publicDirectory ?? 'public'),
        buildDirectory: trimSlashes(settings.buildDirectory ?? 'build'),
    }
}

/** First matching entry per theme: themes/{theme}/vue/app.js, react/app.jsx, … */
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

/** themes/{theme}/{vue|react} for the importing file, or null. */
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

/** JSON {name: {uri, methods}} for dev and build. Not a separate CLI command. */
function exportRoutes(root) {
    const php = process.env.PHP_BINARY || 'php'
    const script = path.join(RUNTIME, 'routes.php')
    const result = spawnSync(php, [script, root], {
        cwd: root,
        encoding: 'utf8',
        windowsHide: true,
    })

    if (result.error) {
        throw new Error(`mucrm(): could not run php (${php}).\n${result.error.message}`)
    }

    const line = (result.stdout || '').trim()

    if (result.status !== 0 || !line.startsWith('{')) {
        const detail = (result.stderr || result.stdout || 'no output').trim()
        throw new Error(`mucrm(): could not read project routes.\n${detail}`)
    }

    return line
}

/**
 * Per-locale catalogs via Translator (resources/js/lang.php). Same pattern as routes.
 *
 * @returns {Record<string, Record<string, any>>}
 */
function exportLangCatalogs(root) {
    const php = process.env.PHP_BINARY || 'php'
    const script = path.join(RUNTIME, 'lang.php')
    const result = spawnSync(php, [script, root], {
        cwd: root,
        encoding: 'utf8',
        windowsHide: true,
        maxBuffer: 64 * 1024 * 1024,
    })

    if (result.error) {
        throw new Error(`mucrm(): could not run php (${php}).\n${result.error.message}`)
    }

    const line = (result.stdout || '').trim()

    if (result.status !== 0 || !line.startsWith('{')) {
        const detail = (result.stderr || result.stdout || 'no output').trim()
        throw new Error(`mucrm(): could not read project locales.\n${detail}`)
    }

    try {
        return JSON.parse(line)
    } catch (error) {
        throw new Error(`mucrm(): invalid locale JSON.\n${error.message}`)
    }
}

/**
 * @param {Record<string, Record<string, any>>} catalogs
 * @returns {{ files: list<{fileName: string, source: string}>, manifest: Record<string, {file: string, hash: string}> }}
 */
function materializeLangBundles(catalogs) {
    const files = []
    const manifest = {}
    const keep = new Set()

    for (const locale of Object.keys(catalogs).sort()) {
        const json = JSON.stringify(catalogs[locale])
        const hash = createHash('sha256').update(json).digest('hex').slice(0, 16)
        const fileName = `assets/lang/${locale}-${hash}.js`
        const source = `export default ${json};\n`

        keep.add(path.basename(fileName))
        files.push({ fileName, source })
        manifest[locale] = { file: fileName, hash }
    }

    return { files, manifest, keep }
}

/**
 * Writes bundles to disk (in dev, PHP serves public/build while Vite only does HMR).
 *
 * @param {string} buildDir
 * @param {Record<string, Record<string, any>>} catalogs
 */
function writeLangBundles(buildDir, catalogs) {
    const { files, manifest, keep } = materializeLangBundles(catalogs)
    const assetDir = path.join(buildDir, 'assets', 'lang')
    const langDir = path.join(buildDir, 'lang')

    fs.mkdirSync(assetDir, { recursive: true })
    fs.mkdirSync(langDir, { recursive: true })

    for (const { fileName, source } of files) {
        const absolute = path.join(buildDir, fileName)
        fs.mkdirSync(path.dirname(absolute), { recursive: true })

        if (fs.existsSync(absolute) && fs.readFileSync(absolute, 'utf8') === source) {
            continue
        }

        fs.writeFileSync(absolute, source)
    }

    fs.writeFileSync(path.join(langDir, 'manifest.json'), `${JSON.stringify(manifest, null, 4)}\n`)

    for (const entry of fs.readdirSync(assetDir)) {
        if (!keep.has(entry) && entry.endsWith('.js')) {
            fs.unlinkSync(path.join(assetDir, entry))
        }
    }

    // Drop the old public/build/lang/*.js layout (before assets/lang/).
    for (const entry of fs.readdirSync(langDir)) {
        if (entry.endsWith('.js')) {
            fs.unlinkSync(path.join(langDir, entry))
        }
    }
}

/** Locale source roots: app lang/ plus the framework engine/lang. */
function langWatchRoots(root) {
    const roots = [path.resolve(root, 'lang')]
    const engineLang = path.resolve(RUNTIME, '..', '..', 'engine', 'lang')

    if (fs.existsSync(engineLang)) {
        roots.push(engineLang)
    }

    return roots
}

/**
 * @param {string} absolute
 * @param {string[]} roots
 */
function isLangSourceFile(absolute, roots) {
    const under = roots.some((root) => absolute === root || absolute.startsWith(root + path.sep))

    if (!under) {
        return false
    }

    if (fs.existsSync(absolute) && fs.statSync(absolute).isDirectory()) {
        return true
    }

    return /\.(php|json)$/i.test(absolute)
}

export {
    exportLangCatalogs,
    materializeLangBundles,
    writeLangBundles,
    langWatchRoots,
    isLangSourceFile,
}
