import { to } from './url.js'
import { asset, plugin_src, resource, src, storage_url, theme_asset, theme_src } from './asset.js'

/**
 * Vue plugin: makes to(), src() and the other helpers available in the template.
 *
 *   createApp(...).use(plugin).use(mucrm).mount(el)
 *   <Link :href="to('customers.show', { slug })">
 */
export const mucrm = {
    install(app) {
        Object.assign(app.config.globalProperties, {
            to,
            src,
            asset,
            resource,
            theme_src,
            theme_asset,
            plugin_src,
            storage_url,
        })
    },
}

export default mucrm
