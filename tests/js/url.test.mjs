import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import { to } from '../../resources/js/url.js'

const ROUTES = {
    home: { uri: '/', methods: ['GET'] },
    'customers.index': { uri: '/clientes', methods: ['GET'] },
    'customers.store': { uri: '/clientes', methods: ['POST'] },
    'customers.show': { uri: '/clientes/{slug:string}', methods: ['GET'] },
    'customers.logs': { uri: '/clientes/{id:number}/logs', methods: ['GET'] },
    'admin.dashboard': '/admin',
}

function visit(pathname) {
    globalThis.window = { location: { pathname } }
}

beforeEach(() => {
    globalThis.MUCRM = { url: 'http://127.0.0.1/app', routes: ROUTES, assets: {} }
    visit('/app/')
})

test('monta a URL absoluta com a subpasta do site', () => {
    assert.equal(to('home'), 'http://127.0.0.1/app/')
    assert.equal(to('customers.index'), 'http://127.0.0.1/app/clientes')
    assert.equal(to('admin.dashboard'), 'http://127.0.0.1/app/admin')
})

test('parâmetros por nome, posicionais e codificados', () => {
    assert.equal(to('customers.show', { slug: 'acme' }), 'http://127.0.0.1/app/clientes/acme')
    assert.equal(to('customers.show', 'acme'), 'http://127.0.0.1/app/clientes/acme')
    assert.equal(to('customers.show', ['acme']), 'http://127.0.0.1/app/clientes/acme')
    assert.equal(to('customers.show', { slug: 'a b/c' }), 'http://127.0.0.1/app/clientes/a%20b%2Fc')
})

test('o que sobra dos parâmetros vira query string', () => {
    assert.equal(
        to('customers.index', { page: 2, tags: ['novo', 'vip'], ativo: true, vazio: null }),
        'http://127.0.0.1/app/clientes?page=2&tags%5B%5D=novo&tags%5B%5D=vip&ativo=1',
    )
    assert.equal(to('customers.index', { filtro: { tipo: 'novo' } }), 'http://127.0.0.1/app/clientes?filtro%5Btipo%5D=novo')
})

test('caminho relativo com absolute = false', () => {
    assert.equal(to('customers.show', { slug: 'acme' }, false), '/app/clientes/acme')
})

test('erros dizem o que falta', () => {
    assert.throws(() => to('customers.show'), /requires parameter \[slug\]/)
    assert.throws(() => to('nada'), /Route \[nada\] not found/)

    delete globalThis.MUCRM
    assert.throws(() => to('home'), /data-mucrm/)
})

test('parâmetro opcional: com, sem e reconhecido na página atual', () => {
    globalThis.MUCRM.routes = {
        blog: { uri: '/blog/{page:int?}', methods: ['GET'] },
        site: { uri: '/{lang?}', methods: ['GET'] },
    }

    assert.equal(to('blog'), 'http://127.0.0.1/app/blog')
    assert.equal(to('blog', { page: null, q: 'a' }), 'http://127.0.0.1/app/blog?q=a')
    assert.equal(to('blog', 3), 'http://127.0.0.1/app/blog/3')

    visit('/app/blog')
    assert.equal(to.current(), 'blog')
    assert.deepEqual(to.params(), {})

    visit('/app/blog/3')
    assert.deepEqual(to.params(), { page: '3' })

    visit('/app/')
    assert.equal(to.current(), 'site')
})

test('to.has', () => {
    assert.equal(to.has('customers.show'), true)
    assert.equal(to.has('nada'), false)
})

test('to.current e to.params pela URL atual', () => {
    visit('/app/clientes/acme')

    assert.equal(to.current(), 'customers.show')
    assert.equal(to.current('customers.show'), true)
    assert.equal(to.current('customers.*'), true)
    assert.equal(to.current('admin.*'), false)
    assert.equal(to.current('customers.show', { slug: 'acme' }), true)
    assert.equal(to.current('customers.show', { slug: 'outro' }), false)
    assert.deepEqual(to.params(), { slug: 'acme' })
})

test('to.current respeita o tipo do parâmetro e ignora barra no fim', () => {
    visit('/app/clientes/7/logs/')
    assert.equal(to.current(), 'customers.logs')

    visit('/app/clientes/sete/logs')
    assert.equal(to.current(), null)
})

test('com GET e POST na mesma URL, a rota atual é a GET', () => {
    visit('/app/clientes')
    assert.equal(to.current(), 'customers.index')
})

test('fora do navegador não há rota atual', () => {
    delete globalThis.window
    assert.equal(to.current(), null)
    assert.deepEqual(to.params(), {})
})
