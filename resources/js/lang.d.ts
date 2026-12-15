export type LangReplace = Record<string, string | number | null | undefined>

export interface LangCatalog {
    [group: string]: Record<string, unknown>
}

export interface TFunction {
    (key: string, replace?: LangReplace, locale?: string): string
    choice(key: string, number: number, replace?: LangReplace, locale?: string): string
    setLocale(locale: string): void
    getLocale(): string
    setFallbackLocale(locale: string): void
    getFallbackLocale(): string
    load(locale?: string): Promise<LangCatalog>
    register(locale: string, catalog: LangCatalog): void
}

export declare const t: TFunction
export declare function load(locale?: string): Promise<LangCatalog>
export declare function register(locale: string, catalog: LangCatalog): void
export declare function setLocale(locale: string): void
export declare function getLocale(): string
export declare function setFallbackLocale(locale: string): void
export declare function getFallbackLocale(): string
export declare function bootFromPage(props?: { locale?: string; fallbackLocale?: string }): void
export declare function flush(): void
export declare function hydrateFromWindow(): boolean
export declare function hasCatalog(locale: string): boolean
export default t
