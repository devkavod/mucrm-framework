/**
 * Thin Vue helpers around @mucrm/lang.js — no extra dependency.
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
