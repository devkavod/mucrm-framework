import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import mucrm from '../../resources/js/vite.js'

// O plugin lê themes/ a partir da pasta atual: cada teste roda num projeto temporário.
const cwd = process.cwd()
let root

function file(relative) {
    const absolute = path.join(root, relative)
    fs.mkdirSync(path.dirname(absolute), { recursive: true })
    fs.writeFileSync(absolute, '')
}

before(() => {
    root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'mucrm-vite-')))
    file('themes/default/vue/app.js')
    file('themes/loja/react/app.jsx')
    file('themes/mails/welcome.mucrm.php')
    file('themes/.cache/vue/app.js')
    process.chdir(root)
})

after(() => {
    process.chdir(cwd)
    fs.rmSync(root, { recursive: true, force: true })
})

test('sem input, compila a entrada de cada tema', () => {
    const config = mucrm().config({}, { command: 'build' })

    assert.deepEqual(config.build.rollupOptions.input, ['themes/default/vue/app.js', 'themes/loja/react/app.jsx'])
    assert.equal(config.base, './')
    assert.equal(config.build.manifest, 'manifest.json')
    assert.equal(config.build.outDir, path.join('public', 'build'))
})

test('tema com Vue e React compila as duas entradas', () => {
    file('themes/default/react/app.jsx')

    try {
        assert.deepEqual(mucrm().config({}, { command: 'build' }).build.rollupOptions.input, [
            'themes/default/react/app.jsx',
            'themes/default/vue/app.js',
            'themes/loja/react/app.jsx',
        ])
    } finally {
        fs.rmSync(path.join(root, 'themes/default/react'), { recursive: true })
    }
})

test('input explícito e erros de entrada', () => {
    const config = mucrm('themes/loja/react/app.jsx').config({}, { command: 'serve' })

    assert.deepEqual(config.build.rollupOptions.input, ['themes/loja/react/app.jsx'])
    assert.equal(config.base, '/')
    assert.equal(config.server.origin, 'http://localhost:5173')
    assert.throws(() => mucrm({ input: 'themes/nada/vue/app.js' }), /does not exist/)
})

test('@/ aponta para a pasta do tema de quem importa', async () => {
    const plugin = mucrm()
    const context = { resolve: async (id) => ({ id }) }
    const importer = path.join(root, 'themes', 'loja', 'react', 'pages', 'Home.jsx')

    assert.equal(
        (await plugin.resolveId.call(context, '@/layouts/AppLayout.jsx', importer + '?v=1', {})).id,
        path.join(root, 'themes', 'loja', 'react', 'layouts', 'AppLayout.jsx'),
    )

    // Fora de um tema (página de módulo): pasta da primeira entrada.
    assert.equal(
        (await plugin.resolveId.call(context, '@/x.js', path.join(root, 'app', 'modules', 'shop', 'Index.vue'), {})).id,
        path.join(root, 'themes', 'default', 'vue', 'x.js'),
    )

    assert.equal(await plugin.resolveId.call(context, 'vue', importer, {}), null)
})

test('página de módulo usa o tema da mesma stack quando o projeto tem Vue e React', async () => {
    const plugin = mucrm()
    const module = path.join(root, 'app', 'modules', 'shop', 'views')
    const vue = path.join(root, 'themes', 'default', 'vue')
    const react = path.join(root, 'themes', 'loja', 'react')
    const context = { resolve: async (id) => ({ id }) }
    const target = async (importer) => (await plugin.resolveId.call(context, '@/layouts/AppLayout', importer, {})).id

    assert.equal(await target(path.join(module, 'react', 'Index.jsx')), path.join(react, 'layouts', 'AppLayout'))
    assert.equal(await target(path.join(module, 'vue', 'Index.vue')), path.join(vue, 'layouts', 'AppLayout'))
    // Um arquivo .js da pasta react também é da React.
    assert.equal(await target(path.join(module, 'react', 'format.js')), path.join(react, 'layouts', 'AppLayout'))
})

test('página de módulo usa o tema default mesmo com um painel em themes/admin', async () => {
    const admin = path.join(root, 'themes', 'admin')
    fs.mkdirSync(path.join(admin, 'vue'), { recursive: true })
    fs.writeFileSync(path.join(admin, 'vue', 'app.js'), '')

    const plugin = mucrm()
    const context = { resolve: async (id) => ({ id }) }
    const target = async (importer) => (await plugin.resolveId.call(context, '@/layouts/AppLayout.vue', importer, {})).id

    assert.equal(
        await target(path.join(root, 'app', 'modules', 'shop', 'views', 'vue', 'Index.vue')),
        path.join(root, 'themes', 'default', 'vue', 'layouts', 'AppLayout.vue'),
    )
    assert.equal(await target(path.join(admin, 'vue', 'pages', 'Orders.vue')), path.join(admin, 'vue', 'layouts', 'AppLayout.vue'))

    fs.rmSync(admin, { recursive: true, force: true })
})

test('a entrada do tema importa as rotas, e o HTML não as imprime', async () => {
    const plugin = mucrm()
    const id = path.join(root, 'themes', 'default', 'vue', 'app.js')
    const result = plugin.transform('import "./app.css"\n', id)

    assert.match(result.code, /^import 'virtual:mucrm-routes'\n/)
    assert.equal(await plugin.resolveId('virtual:mucrm-routes'), '\0virtual:mucrm-routes')
    assert.equal(plugin.transform('import "./app.css"\n', path.join(root, 'themes', 'default', 'vue', 'pages', 'Home.vue')), null)
})

test('sem tema com entrada, explica o que fazer', () => {
    fs.rmSync(path.join(root, 'themes'), { recursive: true, force: true })

    assert.throws(() => mucrm(), /no theme with vue\/app\.js or react\/app\.jsx/)
})
