/**
 * Runs the callback for each notification sent through the websocket channel
 * (to_websocket() or to_array() in the PHP class).
 *
 *   const stop = onNotification((n) => toast.success(n.message))
 *
 * @returns a function that stops listening
 */
export declare function onNotification<T = any>(callback: (notification: T) => unknown): () => void

/**
 * Runs the callback for each websocket::send($user, event, data).
 *
 *   const stop = onMessage('order.updated', (order) => refresh(order.id))
 *
 * @returns a function that stops listening
 */
export declare function onMessage<T = any>(event: string, callback: (data: T) => unknown): () => void

/**
 * Connects with the API token instead of the session: front end on another domain or a
 * mobile app in JavaScript. Call it again after a login; null as the token disconnects.
 *
 *   connectToApi('https://api.example.com', () => localStorage.getItem('token'))
 */
export declare function connectToApi(
    url: string,
    token: string | null | (() => string | null | Promise<string | null>),
): void

/** Used by js_websocket() in .mucrm.php views: each message becomes a mucrm:{event} event on window. */
export declare function start(url: string): void
