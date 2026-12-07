import { test } from 'node:test'
import assert from 'node:assert/strict'
import { resolvePage } from '../../resources/js/inertia.js'

// Mesmo formato do import.meta.glob: lazy (função) ou eager (módulo).
const PAGES = {
    './pages/Home.vue': async () => ({ default: 'HOME' }),
    './pages/servers/Show.vue': { default: 'SHOW' },
    './modules/shop/Index.vue': async () => ({ default: 'SHOP_DO_TEMA' }),
    '/app/modules/shop/views/vue/Index.vue': async () => ({ default: 'SHOP_DO_MODULO' }),
    '/app/modules/blog/views/vue/admin/Post.vue': async () => ({ default: 'BLOG_POST' }),
    '/app/modules/blog/views/vue/pages/Segredo.vue': async () => ({ default: 'NAO' }),
}

test('páginas do tema, lazy e eager', async () => {
    assert.equal(await resolvePage('Home', PAGES), 'HOME')
    assert.equal(await resolvePage('servers/Show', PAGES), 'SHOW')
})

test('página de módulo: a sobrescrita do tema ganha da do módulo', async () => {
    assert.equal(await resolvePage('shop::Index', PAGES), 'SHOP_DO_TEMA')
    assert.equal(await resolvePage('blog::admin/Post', PAGES), 'BLOG_POST')
})

test('página sem módulo não pega arquivo de dentro de app/modules', async () => {
    await assert.rejects(resolvePage('Segredo', PAGES), /não encontrada/)
})

test('erro lista onde procurou e recusa nomes inválidos', async () => {
    await assert.rejects(resolvePage('servers/Edit', PAGES), /Página Inertia \[servers\/Edit\] não encontrada\. Procurei em:/)
    await assert.rejects(resolvePage('../segredo', PAGES), /Nome de página Inertia inválido/)
    await assert.rejects(resolvePage('Shop::Index', PAGES), /Nome de página Inertia inválido/)
})

test('chaves com barra invertida (Windows) também são encontradas', async () => {
    assert.equal(await resolvePage('Home', { '.\\pages\\Home.vue': { default: 'WIN' } }), 'WIN')
})
