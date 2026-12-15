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
