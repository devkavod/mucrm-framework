import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const RUNTIME = path.dirname(fileURLToPath(import.meta.url))

const LOCAL_ORIGIN = /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.1|\[::1\]|[^:]+\.test|[^:]+\.local)(?::\d+)?$/

const RELOAD_DIRS = ['app', 'config', 'routes', 'themes']

/**
 * Plugin do Vite para projetos MUCRM.
 *
 *   // vite.config.js
 *   import mucrm from './vendor/devkavod/mucrm-framework/resources/js/vite.js'
 *
 *   export default defineConfig({
 *       plugins: [mucrm({ input: 'themes/default/vue/app.js' }), vue()],
 *   })
 *
 * - npm run dev: grava a URL do dev server em public/hot (o vite() do PHP lê esse arquivo).
 * - npm run build: gera public/build com manifest.json.
 * - Aliases: @ → pasta da primeira entrada; @mucrm → runtime do framework (route, src, resolvePage).
 * - refresh: recarrega o navegador quando um .php de app/, config/, routes/ ou themes/ muda.
 *
 * @param {string|string[]|{input: string|string[], refresh?: boolean, publicDirectory?: string, buildDirectory?: string}} options
 */
export default function mucrm(options) {
    const settings = resolveOptions(options)
    const hotFile = path.resolve(settings.publicDirectory, 'hot')
    let devUrl = null
    let building = false

    const removeHotFile = () => {
        if (fs.existsSync(hotFile)) {
            fs.rmSync(hotFile)
        }
    }

    return {
        name: 'mucrm',
        enforce: 'post',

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
                        '@': path.resolve(path.dirname(settings.input[0])),
                    },
                },
            }
        },

        buildStart() {
            if (building) {
                removeHotFile()
            }
        },

        configureServer(server) {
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

            const roots = RELOAD_DIRS.map((dir) => path.resolve(dir) + path.sep)
            let timer = null

            server.watcher.on('change', (file) => {
                const absolute = path.resolve(file)

                if (!absolute.endsWith('.php') || !roots.some((root) => absolute.startsWith(root))) {
                    return
                }

                clearTimeout(timer)
                timer = setTimeout(() => server.ws.send({ type: 'full-reload', path: '*' }), 50)
            })
        },
    }
}

function resolveOptions(options) {
    const settings = typeof options === 'string' || Array.isArray(options) ? { input: options } : { ...(options || {}) }
    const input = [].concat(settings.input || []).filter(Boolean)

    if (input.length === 0) {
        throw new Error('mucrm(): informe input, ex.: mucrm({ input: "themes/default/vue/app.js" }).')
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

function trimSlashes(value) {
    return String(value).replace(/^\/+|\/+$/g, '')
}
