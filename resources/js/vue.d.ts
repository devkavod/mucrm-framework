import type { Plugin } from 'vue'
import type { To } from './url'
import type { asset, plugin_src, resource, src, storage_url, theme_asset, theme_src } from './asset'

/**
 * Plugin Vue: to(), src() e os demais helpers direto no template.
 *
 *   withApp: (app) => app.use(mucrm)
 */
export declare const mucrm: Plugin

export default mucrm

// Os helpers do plugin no template (autocomplete e checagem no editor).
declare module 'vue' {
    interface ComponentCustomProperties {
        to: To
        src: typeof src
        asset: typeof asset
        resource: typeof resource
        theme_src: typeof theme_src
        theme_asset: typeof theme_asset
        plugin_src: typeof plugin_src
        storage_url: typeof storage_url
    }
}
