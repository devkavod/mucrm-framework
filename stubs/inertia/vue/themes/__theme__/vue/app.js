import './app.css'

import { createInertiaApp } from '@inertiajs/vue3'
import { resolvePage } from '@mucrm/inertia'
import { mucrm } from '@mucrm/vue'
import AppLayout from './layouts/AppLayout.vue'

const appName = document.querySelector('meta[name="application-name"]')?.content || 'MUCRM'

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),

    // Páginas do tema (pages/), sobrescritas de módulos (modules/) e páginas dos módulos.
    resolve: (name) => resolvePage(name, import.meta.glob([
        './pages/**/*.vue',
        './modules/**/*.vue',
        '/app/modules/*/views/vue/**/*.vue',
    ])),

    // Layout das páginas que não definem o próprio (defineOptions({ layout: ... })).
    layout: () => AppLayout,

    // route(), src(), theme_src()... nos templates.
    withApp: (app) => app.use(mucrm),

    progress: {
        color: '#60a5fa',
    },
})
