import { test } from 'node:test'
import assert from 'node:assert/strict'
import { handleExpiredSession, resolvePage } from '../../resources/js/inertia.js'

// Mesmo formato do import.meta.glob: lazy (função) ou eager (módulo).
const PAGES = {
    './pages/Home.vue': async () => ({ default: 'HOME' }),
    './pages/customers/Show.vue': { default: 'SHOW' },
    './modules/shop/Index.vue': async () => ({ default: 'SHOP_DO_TEMA' }),
    '/app/modules/shop/views/vue/Index.vue': async () => ({ default: 'SHOP_DO_MODULO' }),
    '/app/modules/blog/views/vue/admin/Post.vue': async () => ({ default: 'BLOG_POST' }),
    '/app/modules/blog/views/vue/pages/Segredo.vue': async () => ({ default: 'NAO' }),
}

test('páginas do tema, lazy e eager', async () => {
    assert.equal(await resolvePage('Home', PAGES), 'HOME')
    assert.equal(await resolvePage('customers/Show', PAGES), 'SHOW')
})

test('página de módulo: a sobrescrita do tema ganha da do módulo', async () => {
    assert.equal(await resolvePage('shop::Index', PAGES), 'SHOP_DO_TEMA')
    assert.equal(await resolvePage('blog::admin/Post', PAGES), 'BLOG_POST')
})

test('página sem módulo não pega arquivo de dentro de app/modules', async () => {
    await assert.rejects(resolvePage('Segredo', PAGES), /not found/)
})

test('erro lista onde procurou e recusa nomes inválidos', async () => {
    await assert.rejects(resolvePage('customers/Edit', PAGES), /Inertia page \[customers\/Edit\] not found\. Looked in:/)
    await assert.rejects(resolvePage('../segredo', PAGES), /Invalid Inertia page name/)
    await assert.rejects(resolvePage('Shop::Index', PAGES), /Invalid Inertia page name/)
})

test('chaves com barra invertida (Windows) também são encontradas', async () => {
    assert.equal(await resolvePage('Home', { '.\\pages\\Home.vue': { default: 'WIN' } }), 'WIN')
})

// js_recovery(): o script da root view cria window.__MUCRM_RECOVERY__.
const withRecovery = async (recovery, run) => {
    const log = console.error
    console.error = () => {}
    globalThis.window = { __MUCRM_RECOVERY__: recovery, location: { href: 'http://loja.test/pedidos?page=2' } }
    try {
        await run()
    } finally {
        delete globalThis.window
        console.error = log
    }
}

const failing = (message) => ({ './pages/Home.vue': async () => { throw new TypeError(message) } })

test('arquivo da tela que não baixou recarrega a página', async () => {
    const messages = [
        'Failed to fetch dynamically imported module: http://loja.test/build/assets/Home-1.js',
        'error loading dynamically imported module: http://loja.test/build/assets/Home-1.js',
        'Importing a module script failed.',
        'Unable to preload CSS for /build/assets/Home-1.css',
    ]

    for (const message of messages) {
        let retries = 0
        await withRecovery({ retry: () => retries++ }, async () => {
            const result = await Promise.race([
                resolvePage('Home', failing(message)).then(() => 'resolveu', () => 'falhou'),
                new Promise((done) => setTimeout(done, 20, 'esperando')),
            ])
            assert.equal(result, 'esperando', message)
        })
        assert.equal(retries, 1, message)
    }
})

test('erro no código da tela, página inexistente ou sem js_recovery() continuam aparecendo', async () => {
    let retries = 0
    await withRecovery({ retry: () => retries++ }, async () => {
        await assert.rejects(resolvePage('Home', failing('x is not defined')), /x is not defined/)
        await assert.rejects(resolvePage('Nada', PAGES), /not found/)
    })
    assert.equal(retries, 0)

    await assert.rejects(resolvePage('Home', failing('Failed to fetch dynamically imported module')), /Failed to fetch/)
    await withRecovery({ text: {} }, () => assert.rejects(resolvePage('Home', failing('Failed to fetch dynamically imported module')), /Failed to fetch/))
})

const fakeRouter = () => {
    const listeners = {}
    return {
        visits: [],
        on(name, callback) {
            listeners[name] = callback
            return () => delete listeners[name]
        },
        visit(url, options) {
            this.visits.push({ url, options })
        },
        page: (auth) => listeners.navigate?.({ detail: { page: { props: { auth } } } }),
        answer(status) {
            const event = { prevented: false, preventDefault() { this.prevented = true }, detail: { response: { status } } }
            listeners.httpException?.(event)
            return event.prevented
        },
    }
}

const TEXT = { stale: 'ficou aberta', expired: 'venceu' }

test('419 logado: busca a tela de novo e avisa conforme o login', async () => {
    await withRecovery({ text: TEXT }, async () => {
        const router = fakeRouter()
        const shown = []
        handleExpiredSession(router, (message) => shown.push(message))

        // Vale para qualquer guard.
        router.page({ user: null, admin: { id: 1 } })
        assert.equal(router.answer(419), true)
        assert.equal(router.answer(419), true, 'Dois envios juntos: nenhum abre a janela branca.')
        assert.equal(router.visits.length, 1)

        const [{ url, options }] = router.visits
        assert.equal(url, 'http://loja.test/pedidos?page=2')
        assert.equal(options.preserveState, true)
        assert.deepEqual(shown, [])

        options.onSuccess({ props: { auth: { user: null, admin: null } } })
        options.onSuccess({ props: { auth: { admin: { id: 1 } } } })
        assert.deepEqual(shown, ['venceu', 'ficou aberta'])

        options.onFinish()
        router.answer(419)
        assert.equal(router.visits.length, 2)
    })
})

test('419 visitante: só avisa, e outros erros seguem com o Inertia', async () => {
    await withRecovery({ text: TEXT }, async () => {
        const router = fakeRouter()
        const shown = []
        const stop = handleExpiredSession(router, (message) => shown.push(message))

        router.page({ user: null })
        assert.equal(router.answer(419), true)
        assert.equal(router.answer(500), false)
        assert.deepEqual(shown, ['ficou aberta'])
        assert.equal(router.visits.length, 0)

        stop()
        assert.equal(router.answer(419), false)
    })
})

test('sem js_recovery() o aviso sai em inglês', async () => {
    const router = fakeRouter()
    const shown = []
    handleExpiredSession(router, (message) => shown.push(message))
    router.answer(419)
    assert.match(shown[0], /open for too long/)
})
