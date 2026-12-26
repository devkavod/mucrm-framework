import './app.css'

import { createInertiaApp, router } from '@inertiajs/react'
import { createRoot } from 'react-dom/client'
import { handleExpiredSession, resolvePage } from '@mucrm/inertia'
import { Toaster, toast } from 'sonner'

const appName = document.querySelector('meta[name="application-name"]')?.getAttribute('content') || 'MUCRM'

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),

    // Pages of the theme (pages/), the theme's versions of module pages (modules/), and the modules' own pages.
    resolve: (name) => resolvePage(name, import.meta.glob([
        './pages/**/*.{jsx,tsx}',
        './modules/**/*.{jsx,tsx}',
        '/app/modules/*/views/react/**/*.{jsx,tsx}',
    ])),

    // Each page chooses its layout: Page.layout = (page) => <AppLayout>{page}</AppLayout>.
    // The toaster (messages on the corner of the screen) is outside the layouts, so every page has it.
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

// The session expired with the page open: shows a message and keeps what was typed.
handleExpiredSession(router, toast.error)

// res()->success() / error() / warning() / info() in PHP → a message on the screen.
const toasts = new Map([
    ['success', toast.success],
    ['error', toast.error],
    ['warning', toast.warning],
    ['info', toast.info],
])

router.on('flash', (event) => {
    for (const [type, message] of Object.entries(event.detail.flash)) {
        if (typeof message === 'string') {
            const show = toasts.get(type) ?? toast
            show(message)
        }
    }
})
