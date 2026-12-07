import './app.css'

import { createInertiaApp } from '@inertiajs/react'
import { createRoot } from 'react-dom/client'
import { resolvePage } from '@mucrm/inertia'
import AppLayout from './layouts/AppLayout.jsx'

const appName = document.querySelector('meta[name="application-name"]')?.content || 'MUCRM'

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),

    // Páginas do tema (pages/), sobrescritas de módulos (modules/) e páginas dos módulos.
    resolve: (name) => resolvePage(name, import.meta.glob([
        './pages/**/*.{jsx,tsx}',
        './modules/**/*.{jsx,tsx}',
        '/app/modules/*/views/react/**/*.{jsx,tsx}',
    ])),

    // Layout das páginas que não definem o próprio (Pagina.layout = ...).
    layout: () => AppLayout,

    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />)
    },

    progress: {
        color: '#60a5fa',
    },
})
