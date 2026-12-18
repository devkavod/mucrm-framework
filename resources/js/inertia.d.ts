/** Result of import.meta.glob: lazy loaders or already-loaded modules. */
export type PageModules = Record<string, unknown>

/**
 * Finds the page the server asked for inside an import.meta.glob map.
 *
 *   inertia('users/Index')        → pages/users/Index
 *   inertia('shop::admin/Index')  → theme modules/shop/admin/Index, or the module page
 *
 * @throws Error when the name is invalid or the page is missing (message lists places checked).
 */
export declare function resolvePage<T = any>(name: string, pages: PageModules): Promise<T>

/** The part of the Inertia router used here (same for Vue and React). */
export interface ExpiredSessionRouter {
    on(event: any, callback: (event: any) => any): () => void
    visit(href: string, options?: any): void
}

/**
 * Session that expired in the middle of a form (419): fetches the page again and shows a
 * message, instead of the error page in a white window.
 *
 *   handleExpiredSession(router, toast.error)
 *
 * @returns a function that turns it off
 */
export declare function handleExpiredSession(router: ExpiredSessionRouter, notify: (message: string) => unknown): () => void
