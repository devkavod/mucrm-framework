import { route } from './route.js'
import { asset, plugin_src, resource, src, theme_asset, theme_src } from './asset.js'

/**
 * Plugin Vue: route(), src() e os demais helpers direto no template.
 *
 *   createApp(...).use(plugin).use(mucrm).mount(el)
 *   <Link :href="route('servers.show', { slug })">
 */
export const mucrm = {
    install(app) {
        Object.assign(app.config.globalProperties, {
            route,
            src,
            asset,
            resource,
            theme_src,
            theme_asset,
            plugin_src,
        })
    },
}

export default mucrm
