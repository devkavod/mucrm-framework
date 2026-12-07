import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import { to } from '../../resources/js/url.js'

const ROUTES = {
    home: { uri: '/', methods: ['GET'] },
    'servers.index': { uri: '/servidores', methods: ['GET'] },
    'servers.store': { uri: '/servidores', methods: ['POST'] },
    'servers.show': { uri: '/servidores/{slug:string}', methods: ['GET'] },
    'servers.logs': { uri: '/servidores/{id:number}/logs', methods: ['GET'] },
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
    assert.equal(to('servers.index'), 'http://127.0.0.1/app/servidores')
    assert.equal(to('admin.dashboard'), 'http://127.0.0.1/app/admin')
})

test('parâmetros por nome, posicionais e codificados', () => {
    assert.equal(to('servers.show', { slug: 'flame' }), 'http://127.0.0.1/app/servidores/flame')
    assert.equal(to('servers.show', 'flame'), 'http://127.0.0.1/app/servidores/flame')
    assert.equal(to('servers.show', ['flame']), 'http://127.0.0.1/app/servidores/flame')
    assert.equal(to('servers.show', { slug: 'a b/c' }), 'http://127.0.0.1/app/servidores/a%20b%2Fc')
})

test('o que sobra dos parâmetros vira query string', () => {
    assert.equal(
        to('servers.index', { page: 2, tags: ['pvp', 'rpg'], ativo: true, vazio: null }),
        'http://127.0.0.1/app/servidores?page=2&tags%5B%5D=pvp&tags%5B%5D=rpg&ativo=1',
    )
    assert.equal(to('servers.index', { filtro: { tipo: 'pvp' } }), 'http://127.0.0.1/app/servidores?filtro%5Btipo%5D=pvp')
})

test('caminho relativo com absolute = false', () => {
    assert.equal(to('servers.show', { slug: 'flame' }, false), '/app/servidores/flame')
})

test('erros dizem o que falta', () => {
    assert.throws(() => to('servers.show'), /precisa do parâmetro \[slug\]/)
    assert.throws(() => to('nada'), /Rota \[nada\] não encontrada/)

    delete globalThis.MUCRM
    assert.throws(() => to('home'), /js_routes\(\)/)
})

test('to.has', () => {
    assert.equal(to.has('servers.show'), true)
    assert.equal(to.has('nada'), false)
})

test('to.current e to.params pela URL atual', () => {
    visit('/app/servidores/flame')

    assert.equal(to.current(), 'servers.show')
    assert.equal(to.current('servers.show'), true)
    assert.equal(to.current('servers.*'), true)
    assert.equal(to.current('admin.*'), false)
    assert.equal(to.current('servers.show', { slug: 'flame' }), true)
    assert.equal(to.current('servers.show', { slug: 'outro' }), false)
    assert.deepEqual(to.params(), { slug: 'flame' })
})

test('to.current respeita o tipo do parâmetro e ignora barra no fim', () => {
    visit('/app/servidores/7/logs/')
    assert.equal(to.current(), 'servers.logs')

    visit('/app/servidores/sete/logs')
    assert.equal(to.current(), null)
})

test('com GET e POST na mesma URL, a rota atual é a GET', () => {
    visit('/app/servidores')
    assert.equal(to.current(), 'servers.index')
})

test('fora do navegador não há rota atual', () => {
    delete globalThis.window
    assert.equal(to.current(), null)
    assert.deepEqual(to.params(), {})
})
