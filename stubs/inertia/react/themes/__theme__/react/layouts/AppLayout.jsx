import { Link, usePage } from '@inertiajs/react'
import { to } from '@mucrm/url'
import { bootFromPage, hydrateFromWindow } from '@mucrm/lang.js'

/**
 * MUCRM Translator Initialization: bootFromPage + hydrateFromWindow.
 * Pages only import { t } from '@mucrm/lang.js'.
 * Flash: Toaster + router.on('flash') in app.jsx (sonner).
 */
export default function AppLayout({ children }) {
    const page = usePage()
    const { props } = page

    bootFromPage(props)
    hydrateFromWindow()

    return (
        <div className="min-h-screen bg-slate-950 text-slate-300 antialiased">
            <header className="border-b border-slate-800">
                <nav className="mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                    <Link href={to('home')} className="font-semibold text-slate-50">
                        {props.app.name}
                    </Link>

                    {props.auth.user && <span className="text-sm text-slate-400">{props.auth.user.name}</span>}
                </nav>
            </header>

            <main className="mx-auto max-w-3xl px-4 py-12">{children}</main>
        </div>
    )
}
