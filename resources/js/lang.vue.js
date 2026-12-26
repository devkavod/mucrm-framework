/**
 * useLang() for Vue: a shortcut to @mucrm/lang.js, with no extra package.
 *
 *   import { useLang } from '@mucrm/lang.vue.js'
 *   const { t } = useLang()
 */

import { t, bootFromPage, load, setLocale, getLocale } from './lang.js'

export function useLang() {
    return {
        t,
        load,
        setLocale,
        getLocale,
        bootFromPage,
    }
}

export { t, bootFromPage, load, setLocale, getLocale }
