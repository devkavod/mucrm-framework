import { afterEach, beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'

/**
 * Cliente do navegador com rede, relógio e documento simulados. Cada teste importa uma
 * cópia nova do módulo, porque a conexão é uma só por página.
 */
let copy = 0
const load = () => import(`../../resources/js/websocket.js?copia=${++copy}`)

const flush = async () => {
    for (let i = 0; i < 20; i++) await Promise.resolve()
}

class fake_socket {
    static opened = []

    constructor(url, protocols) {
        Object.assign(this, { url, protocols, closed: false })
        fake_socket.opened.push(this)
    }

    close() {
        this.closed = true
        this.onclose?.()
    }

    /** O servidor manda uma mensagem. */
    send_event(event, data = {}) {
        this.onmessage({ data: JSON.stringify({ event, data }) })
    }
}

const last = () => fake_socket.opened.at(-1)

let requests
let answer
let real

beforeEach(() => {
    real = { WebSocket: globalThis.WebSocket, fetch: globalThis.fetch, warn: console.warn, error: console.error }
    fake_socket.opened = []
    requests = []
    answer = () => ({ status: 200, body: { url: 'wss://portal.test/ws', token: 'abc.def' } })

    const document = new EventTarget()
    document.hidden = false

    globalThis.document = document
    globalThis.window = new EventTarget()
    globalThis.WebSocket = fake_socket
    globalThis.fetch = async (url, options) => {
        requests.push({ url, ...options })
        const { status, body } = answer()
        return { status, ok: status >= 200 && status < 300, json: async () => body }
    }
})

afterEach(() => {
    Object.assign(globalThis, { WebSocket: real.WebSocket, fetch: real.fetch })
    console.warn = real.warn
    console.error = real.error
    delete globalThis.document
    delete globalThis.window
    delete globalThis.MUCRM
})

test('a primeira escuta conecta, e a página inteira usa a mesma conexão', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    globalThis.MUCRM = { url: 'https://portal.test' }
    const { onNotification, onMessage } = await load()
    const received = []

    onNotification((n) => received.push(['sino', n.message]))
    onNotification((n) => received.push(['toast', n.message]))
    onMessage('order.updated', (order) => received.push(['pedido', order.id]))
    await flush()

    assert.equal(requests.length, 1)
    assert.equal(requests[0].url, 'https://portal.test/_websocket')
    assert.equal(requests[0].credentials, 'same-origin')
    assert.equal(requests[0].headers.Authorization, undefined)
    assert.equal(fake_socket.opened.length, 1)
    assert.equal(last().url, 'wss://portal.test/ws')
    assert.deepEqual(last().protocols, ['mucrm', 'abc.def'])

    last().onopen()
    last().send_event('notification', { message: 'Fatura paga' })
    last().send_event('order.updated', { id: 7 })
    last().send_event('outro', {})
    last().onmessage({ data: '{}' })

    assert.deepEqual(received, [['sino', 'Fatura paga'], ['toast', 'Fatura paga'], ['pedido', 7]])
})

test('um callback com erro não tira a mensagem dos outros', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    console.error = () => {}
    const { onNotification } = await load()
    const received = []

    onNotification(() => { throw new Error('quebrou') })
    onNotification((n) => received.push(n.id))
    await flush()
    last().send_event('notification', { id: 1 })

    assert.deepEqual(received, [1])
})

test('parar de ouvir: a conexão só fecha depois do último, e sobrevive à troca de página', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { onNotification } = await load()
    const received = []
    const callback = (n) => received.push(n.id)
    const stop = onNotification(callback)
    onNotification(callback)()
    await flush()

    last().send_event('notification', { id: 1 })
    assert.deepEqual(received, [1], 'a mesma função registrada duas vezes: parar uma não para a outra')

    // Um layout sai e o próximo entra.
    stop()
    t.mock.timers.tick(500)
    const stopNext = onNotification(callback)
    t.mock.timers.tick(5000)
    assert.equal(last().closed, false)

    stopNext()
    stopNext()
    t.mock.timers.tick(1000)
    assert.equal(last().closed, true)
    await flush()
    t.mock.timers.tick(60000)
    await flush()
    assert.equal(fake_socket.opened.length, 1, 'ninguém ouvindo: não volta')
})

test('conexão que cai volta sozinha, com token novo e espera crescente', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { onNotification } = await load()
    onNotification(() => {})
    await flush()
    last().onopen()

    last().onclose()
    assert.equal(requests.length, 1)
    t.mock.timers.tick(1500)
    await flush()
    assert.equal(requests.length, 2)
    assert.equal(fake_socket.opened.length, 2)

    // O servidor não sobe: entre uma tentativa e outra, no máximo 45 s.
    for (let i = 0; i < 10; i++) {
        last().onclose()
        t.mock.timers.tick(45000)
        await flush()
    }
    assert.equal(fake_socket.opened.length, 12)

    // O site fora do ar (500) também não faz desistir.
    answer = () => ({ status: 500, body: {} })
    last().onclose()
    t.mock.timers.tick(45000)
    await flush()
    answer = () => ({ status: 200, body: { url: 'wss://portal.test/ws', token: 'novo' } })
    t.mock.timers.tick(45000)
    await flush()
    assert.deepEqual(last().protocols, ['mucrm', 'novo'])
})

test('navegador que recusa o endereço: avisa e tenta de novo', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    console.error = () => {}
    let refusals = 1

    globalThis.WebSocket = class extends fake_socket {
        constructor(url, protocols) {
            if (refusals-- > 0) throw new SyntaxError('ws:// numa página https')
            super(url, protocols)
        }
    }

    const { onMessage } = await load()
    const received = []
    onMessage('order.updated', (order) => received.push(order.id))
    await flush()
    assert.equal(fake_socket.opened.length, 0)

    t.mock.timers.tick(60_000)
    await flush()
    assert.equal(fake_socket.opened.length, 1)

    last().onopen()
    last().send_event('order.updated', { id: 7 })
    assert.deepEqual(received, [7])
})

test('70 segundos de silêncio é conexão morta', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { onNotification } = await load()
    onNotification(() => {})
    await flush()
    last().onopen()

    for (let i = 0; i < 5; i++) {
        t.mock.timers.tick(25000)
        last().onmessage({ data: '{}' })
    }
    assert.equal(fake_socket.opened.length, 1)

    t.mock.timers.tick(70000)
    await flush()
    assert.equal(fake_socket.opened[0].closed, true)
    assert.equal(fake_socket.opened.length, 2)
})

test('sem login não fica tentando; o login pelo Inertia conecta e o logout fecha', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const navigate = (auth) => {
        const event = new Event('inertia:navigate')
        event.detail = { page: { props: { auth } } }
        document.dispatchEvent(event)
    }
    const { onNotification } = await load()

    answer = () => ({ status: 401, body: {} })
    onNotification(() => {})
    await flush()
    t.mock.timers.tick(120000)
    await flush()
    assert.equal(requests.length, 1)

    answer = () => ({ status: 200, body: { url: 'wss://portal.test/ws', token: 'abc.def' } })
    navigate({ user: { id: 15 } })
    await flush()
    assert.equal(fake_socket.opened.length, 1)

    navigate({ user: { id: 15 } })
    await flush()
    assert.equal(fake_socket.opened.length, 1, 'trocar de página não reconecta')

    navigate({ user: null })
    assert.equal(last().closed, true)
    t.mock.timers.tick(120000)
    await flush()
    assert.equal(fake_socket.opened.length, 1)
})

test('WebSocket desligado avisa uma vez e para', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const warnings = []
    console.warn = (text) => warnings.push(text)
    answer = () => ({ status: 404, body: {} })

    const { onNotification } = await load()
    onNotification(() => {})
    await flush()
    onNotification(() => {})
    window.dispatchEvent(new Event('online'))
    await flush()

    assert.equal(requests.length, 1)
    assert.equal(warnings.length, 1)
    assert.match(warnings[0], /WEBSOCKET_ENABLED=true/)
})

test('a internet voltou ou a aba apareceu: tenta na hora', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { onNotification } = await load()
    onNotification(() => {})
    await flush()

    last().onclose()
    window.dispatchEvent(new Event('online'))
    await flush()
    assert.equal(fake_socket.opened.length, 2)

    last().onclose()
    document.hidden = true
    document.dispatchEvent(new Event('visibilitychange'))
    await flush()
    assert.equal(fake_socket.opened.length, 2, 'aba escondida espera')

    document.hidden = false
    document.dispatchEvent(new Event('visibilitychange'))
    await flush()
    assert.equal(fake_socket.opened.length, 3)
})

test('connectToApi: token da API, texto ou função', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { connectToApi, onNotification } = await load()

    connectToApi('https://api.empresa.test/', async () => 'mcrm_123')
    await flush()
    assert.equal(requests.length, 0, 'ninguém ouvindo ainda')

    onNotification(() => {})
    await flush()
    assert.equal(requests[0].url, 'https://api.empresa.test/_websocket')
    assert.equal(requests[0].headers.Authorization, 'Bearer mcrm_123')

    // Outra pessoa entrou no mesmo aparelho.
    connectToApi('https://api.empresa.test', 'mcrm_456')
    await flush()
    assert.equal(fake_socket.opened[0].closed, true)
    assert.equal(requests[1].headers.Authorization, 'Bearer mcrm_456')
    assert.equal(fake_socket.opened.length, 2)

    // Logout.
    connectToApi('https://api.empresa.test', null)
    await flush()
    t.mock.timers.tick(120000)
    await flush()
    assert.equal(last().closed, true)
    assert.equal(requests.length, 2)
})

test('resposta do login anterior que chega atrasada é ignorada', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { connectToApi, onNotification } = await load()
    const waiting = []
    globalThis.fetch = (url, options) => new Promise((resolve) => {
        waiting.push({ token: options.headers.Authorization, resolve: () => resolve({ status: 200, ok: true, json: async () => ({ url: 'wss://x/ws', token: options.headers.Authorization }) }) })
    })

    connectToApi('https://api.empresa.test', 'ana')
    onNotification(() => {})
    await flush()
    connectToApi('https://api.empresa.test', 'bruno')
    await flush()

    waiting[1].resolve()
    await flush()
    waiting[0].resolve()
    await flush()

    assert.equal(fake_socket.opened.length, 1)
    assert.deepEqual(last().protocols, ['mucrm', 'Bearer bruno'])
})

test('React Native: sem document', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    delete globalThis.document
    const { connectToApi, onNotification } = await load()
    const received = []

    connectToApi('https://api.empresa.test', 'mcrm_123')
    onNotification((n) => received.push(n.id))
    await flush()
    last().send_event('notification', { id: 3 })

    assert.deepEqual(received, [3])
})

test('no servidor (SSR) não faz nada', async () => {
    delete globalThis.window
    const { onNotification } = await load()
    onNotification(() => {})()
    await flush()
    assert.equal(requests.length, 0)
})

test('start: cada mensagem vira um evento na janela (.mucrm.php)', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const { start } = await load()
    const received = []

    window.addEventListener('mucrm:notification', (event) => received.push(event.detail.message))
    window.addEventListener('mucrm:order.updated', (event) => received.push(event.detail.id))
    start('https://portal.test/sistema/_websocket')
    await flush()

    assert.equal(requests[0].url, 'https://portal.test/sistema/_websocket')
    last().send_event('notification', { message: 'Fatura paga' })
    last().send_event('order.updated', { id: 7 })

    assert.deepEqual(received, ['Fatura paga', 7])
})
