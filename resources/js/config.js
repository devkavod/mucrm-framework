/**
 * Dados que o PHP imprime na página com js_routes():
 * window.MUCRM = { url, routes, assets }.
 */
export function config() {
    const data = globalThis.MUCRM

    if (!data || typeof data !== 'object') {
        throw new Error('window.MUCRM não encontrado. Coloque <?= js_routes() ?> no <head> da root view.')
    }

    return data
}
