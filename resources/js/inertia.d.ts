/** Resultado de import.meta.glob: módulos carregados sob demanda (função) ou já carregados. */
export type PageModules = Record<string, unknown>

/**
 * Encontra a página pedida pelo servidor no resultado de import.meta.glob.
 *
 *   inertia('users/Index')        → pages/users/Index
 *   inertia('shop::admin/Index')  → modules/shop/admin/Index do tema, ou a página do módulo
 *
 * @throws Error se o nome for inválido ou a página não existir (a mensagem lista onde procurou).
 */
export declare function resolvePage<T = any>(name: string, pages: PageModules): Promise<T>
