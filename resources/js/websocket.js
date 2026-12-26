/**
 * Receives messages from the server without reloading the page (php mucrm websocket:serve).
 *
 *   const stop = onNotification((n) => toast.success(n.message))
 *   const stop = onMessage('order.updated', (order) => refresh(order.id))
 *
 * The first call opens the connection, which the whole page shares; when nobody is listening
 * anymore, it closes. If the connection drops, it connects again by itself.
 *
 * Front end on another domain, or a mobile app in JavaScript, with the API token:
 *
 *   connectToApi('https://api.example.com', () => localStorage.getItem('token'))
 *
 * This file has no imports: .mucrm.php views get it as it is (js_websocket() in PHP), and a
 * project outside MUCRM can copy it.
 */

const PROTOCOL = 'mucrm'

const NOTIFICATION = 'notification'

const MAX_WAIT = 30000

// The server sends something every 25 seconds. With no message for longer than this (ms), the connection is lost.
const SILENCE = 70000

/** event => functions that listen to it */
const listeners = new Map()

let endpoint = null
// Function that returns the API token; null = the browser's session.
let apiToken = null
let socket = null
// The connection attempt in progress; null when there is none.
let connecting = null
let attempts = 0
let retryTimer = null
let silenceTimer = null
let closeTimer = null
// Why it is not trying to connect. 'guest': nobody logged in; 'off': WEBSOCKET_ENABLED is false.
let paused = null
let watching = false

/** Runs the callback for each notification sent through the websocket channel. */
export function onNotification(callback) {
    return onMessage(NOTIFICATION, callback)
}

/**
 * Runs the callback for each websocket::send($user, event, data).
 *
 * @returns a function that stops listening
 */
export function onMessage(event, callback) {
    // A new object each time, so the same function registered twice counts as two listeners.
    const listener = { callback }

    if (!listeners.has(event)) {
        listeners.set(event, new Set())
    }

    listeners.get(event).add(listener)
    clearTimeout(closeTimer)

    // Someone asked to listen now: the login may have just happened.
    if (paused === 'guest') {
        paused = null
    }

    connect()

    return () => {
        listeners.get(event)?.delete(listener)

        if (listeners.get(event)?.size === 0) {
            listeners.delete(event)
        }

        // During a page change, the old layout leaves before the new one arrives: wait before closing.
        if (listeners.size === 0) {
            clearTimeout(closeTimer)
            closeTimer = setTimeout(disconnect, 1000)
        }
    }
}

/**
 * Connects with the API token instead of the session. Call it when the app starts and again
 * after a login; on logout, pass null as the token to disconnect.
 *
 * @param {string} url Address of the MUCRM site ('https://api.example.com').
 * @param {string|null|(() => string|null|Promise<string|null>)} token
 */
export function connectToApi(url, token) {
    endpoint = `${String(url).replace(/\/+$/, '')}/_websocket`
    apiToken = typeof token === 'function' ? token : () => token
    disconnect()
    resume()
}

/**
 * For .mucrm.php views: each message becomes an event on window.
 *
 *   window.addEventListener('mucrm:notification', (event) => alert(event.detail.message))
 *   window.addEventListener('mucrm:order.updated', (event) => refresh(event.detail.id))
 */
export function start(url) {
    endpoint = url
    onMessage('*', (data, event) => {
        window.dispatchEvent(new CustomEvent(`mucrm:${event}`, { detail: data }))
    })
}

async function connect() {
    if (typeof window === 'undefined' || typeof WebSocket === 'undefined') {
        return
    }

    watch()

    if (socket || connecting || paused || listeners.size === 0) {
        return
    }

    const attempt = {}

    connecting = attempt
    clearTimeout(retryTimer)

    const access = await askAccess().catch(() => ({ failed: true }))

    // disconnect() was called while the site answered: this answer is not for the current login.
    if (connecting !== attempt) {
        return
    }

    connecting = null

    if (access.failed) {
        retry()
    } else if (access.paused) {
        paused = access.paused
    } else if (listeners.size > 0) {
        open(access)
    }
}

/** Address and token for this login, or { paused } when there is no reason to connect. */
async function askAccess() {
    const headers = { Accept: 'application/json' }

    if (apiToken) {
        const token = await apiToken()

        if (!token) {
            return { paused: 'guest' }
        }

        headers.Authorization = `Bearer ${token}`
    }

    const response = await fetch(endpoint ?? `${globalThis.MUCRM?.url ?? ''}/_websocket`, {
        headers,
        credentials: 'same-origin',
        cache: 'no-store',
    })

    if (response.status === 401) {
        return { paused: 'guest' }
    }

    if (response.status === 404) {
        console.warn('mucrm: the WebSocket is off. Set WEBSOCKET_ENABLED=true in .env.')
        return { paused: 'off' }
    }

    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`)
    }

    return response.json()
}

function open({ url, token }) {
    let current

    try {
        current = new WebSocket(url, [PROTOCOL, token])
    } catch (error) {
        // Invalid address, or ws:// on an https page: try again later, with a new address.
        console.error('[MUCRM] WebSocket:', error)
        retry()

        return
    }

    socket = current

    current.onopen = () => {
        if (socket === current) {
            attempts = 0
            listenForSilence()
        }
    }

    current.onmessage = (message) => {
        if (socket === current) {
            listenForSilence()
            receive(message.data)
        }
    }

    current.onclose = () => {
        if (socket === current) {
            socket = null
            clearTimeout(silenceTimer)
            retry()
        }
    }
}

function receive(text) {
    const { event, data } = JSON.parse(text)

    // With no event, it is only the server saying it is alive.
    if (!event) {
        return
    }

    for (const listener of [...(listeners.get(event) ?? []), ...(listeners.get('*') ?? [])]) {
        try {
            listener.callback(data, event)
        } catch (error) {
            // An error in one listener does not stop the others from receiving the message.
            console.error(error)
        }
    }
}

/** Waits 1s, 2s, 4s... up to 30s. The random part stops all the browsers from coming back together. */
function retry() {
    if (paused || listeners.size === 0) {
        return
    }

    const wait = Math.min(MAX_WAIT, 1000 * 2 ** attempts)

    attempts++
    clearTimeout(retryTimer)
    retryTimer = setTimeout(connect, wait / 2 + Math.random() * wait)
}

function listenForSilence() {
    clearTimeout(silenceTimer)
    silenceTimer = setTimeout(reconnect, SILENCE)
}

function reconnect() {
    disconnect()
    connect()
}

function disconnect() {
    const current = socket

    // Clear it first, so the onclose of this connection does not try to connect again.
    socket = null
    connecting = null
    attempts = 0
    clearTimeout(retryTimer)
    clearTimeout(silenceTimer)
    current?.close()
}

/** Moments when it is worth trying right away, such as the network coming back. */
function watch() {
    // React Native has WebSocket and fetch, but no document.
    if (watching || typeof document === 'undefined') {
        return
    }

    watching = true

    const wakeUp = () => {
        if (!socket && !document.hidden) {
            resume()
        }
    }

    window.addEventListener('online', wakeUp)
    document.addEventListener('visibilitychange', wakeUp)

    // Inertia changes pages with no reload: the login and the logout happen here.
    document.addEventListener('inertia:navigate', (event) => {
        const guards = event.detail?.page?.props?.auth

        if (!apiToken && guards && !Object.values(guards).some(Boolean)) {
            paused = 'guest'
            disconnect()
        } else if (!socket) {
            resume()
        }
    })
}

function resume() {
    if (paused === 'guest') {
        paused = null
    }

    connect()
}
