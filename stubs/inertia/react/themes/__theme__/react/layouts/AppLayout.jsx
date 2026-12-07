import { Link, usePage } from '@inertiajs/react'
import { route } from '@mucrm/route'

export default function AppLayout({ children }) {
    const { props, flash } = usePage()

    return (
        <div className="min-h-screen bg-slate-950 text-slate-300 antialiased">
            <header className="border-b border-slate-800">
                <nav className="mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                    <Link href={route('home')} className="font-semibold text-slate-50">
                        {props.app.name}
                    </Link>

                    {props.auth.user && <span className="text-sm text-slate-400">{props.auth.user.name}</span>}
                </nav>
            </header>

            {Object.entries(flash || {}).map(([type, message]) => (
                <div
                    key={type}
                    className={`mx-auto mt-6 max-w-3xl rounded-md border px-4 py-3 text-sm ${
                        type === 'error' ? 'border-red-900 bg-red-950 text-red-200' : 'border-emerald-900 bg-emerald-950 text-emerald-200'
                    }`}
                >
                    {String(message)}
                </div>
            ))}

            <main className="mx-auto max-w-3xl px-4 py-12">{children}</main>
        </div>
    )
}
