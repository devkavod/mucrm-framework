import './app.css'

import { createApp, h } from 'vue'
import { createInertiaApp, router } from '@inertiajs/vue3'
import { handleExpiredSession, resolvePage } from '@mucrm/inertia'
import { mucrm } from '@mucrm/vue'
import { Toaster, toast } from 'vue-sonner'
import 'vue-sonner/style.css'

const appName = document.querySelector('meta[name="application-name"]')?.content || 'MUCRM'

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),

    // Theme pages (pages/), module overrides (modules/), and the modules' own pages.
    resolve: (name) => resolvePage(name, import.meta.glob([
        './pages/**/*.vue',
        './modules/**/*.vue',
        '/app/modules/*/views/vue/**/*.vue',
    ])),

    // The layout lives on the page: defineOptions({ layout: AppLayout }).
    // The toaster sits outside the layouts, so it is on every page, including the first load.
    setup({ el, App, props, plugin }) {
        createApp({ render: () => [h(App, props), h(Toaster, { richColors: true })] })
            .use(plugin)
            .use(mucrm)
            .mount(el)
    },

    progress: {
        color: '#60a5fa',
    },
})

// Session expired while the page was open: a message, with what was typed still there.
handleExpiredSession(router, toast.error)

// res()->success() / error() / warning() / info() → a standard toast.
router.on('flash', (event) => {
    for (const [type, message] of Object.entries(event.detail.flash)) {
        if (typeof message === 'string') {
            ;(toast[type] ?? toast)(message)
        }
    }
})
