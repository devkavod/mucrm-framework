/** Result of import.meta.glob: the page files, already loaded or loaded only when needed. */
export type PageModules = Record<string, unknown>

/**
 * Finds the page the server asked for in the list of files from import.meta.glob.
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
 * When the session expires in the middle of a form (419), loads the page data again and shows a
 * message, instead of the error page in a white window.
 *
 *   handleExpiredSession(router, toast.error)
 *
 * @returns a function that turns it off
 */
export declare function handleExpiredSession(router: ExpiredSessionRouter, notify: (message: string) => unknown): () => void
