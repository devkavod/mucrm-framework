import { Head } from '@inertiajs/react'
import { src } from '@mucrm/asset'
import { t } from '@mucrm/lang.js'
import AppLayout from '@/layouts/AppLayout.jsx'

const code = 'rounded bg-slate-900 px-1.5 py-0.5 text-slate-200'

export default function Welcome({ framework }) {
    return (
        <>
            <Head title={t('app.welcome')} />

            <div className="mb-8 flex items-center gap-3">
                <img src={src('images/icon.png')} alt="" className="size-12" />
                <span className="text-2xl font-bold text-slate-50">MUCRM</span>
            </div>

            <h1 className="mb-2 text-2xl font-semibold text-slate-50">{t('app.tagline')}</h1>
            <p className="mb-8 text-slate-400">
                {t('app.powered_by', { version: framework })} — Inertia + React
            </p>

            <h2 className="mb-3 font-semibold text-slate-50">{t('app.next_steps')}</h2>
            <ol className="mb-8 list-decimal space-y-1 pl-5">
                <li>Rode <code className={code}>npm run dev</code> enquanto desenvolve.</li>
                <li>Crie páginas em <code className={code}>__STACK_PATH__/pages</code>.</li>
                <li>Renderize no handler com <code className={code}>return inertia('Pagina', [...])</code>.</li>
                <li>Em produção, gere os assets com <code className={code}>npm run build</code>.</li>
            </ol>

            <p className="text-sm text-slate-500">
                {t('app.docs')}:{' '}
                <a href="https://mucrm.com.br/docs" target="_blank" rel="noopener" className="text-blue-400 hover:underline">
                    mucrm.com.br/docs
                </a>
            </p>
        </>
    )
}

// Layout around the page. It stays mounted between pages that share it.
Welcome.layout = (page) => <AppLayout>{page}</AppLayout>
