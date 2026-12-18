import './app.css'

import { createInertiaApp, router } from '@inertiajs/react'
import { createRoot } from 'react-dom/client'
import { handleExpiredSession, resolvePage } from '@mucrm/inertia'
import { Toaster, toast } from 'sonner'

const appName = document.querySelector('meta[name="application-name"]')?.content || 'MUCRM'

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),

    // Theme pages (pages/), module overrides (modules/), and the modules' own pages.
    resolve: (name) => resolvePage(name, import.meta.glob([
        './pages/**/*.{jsx,tsx}',
        './modules/**/*.{jsx,tsx}',
        '/app/modules/*/views/react/**/*.{jsx,tsx}',
    ])),

    // The layout lives on the page: Page.layout = (page) => <AppLayout>{page}</AppLayout>.
    // The toaster sits outside the layouts, so it is on every page, including the first load.
    setup({ el, App, props }) {
        createRoot(el).render(
            <>
                <App {...props} />
                <Toaster richColors />
            </>,
        )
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
