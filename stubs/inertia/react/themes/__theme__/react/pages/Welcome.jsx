import { Head } from '@inertiajs/react'
import { src } from '@mucrm/asset'
import AppLayout from '@/layouts/AppLayout.jsx'

const code = 'rounded bg-slate-900 px-1.5 py-0.5 text-slate-200'

export default function Welcome({ framework }) {
    return (
        <>
            <Head title="Bem-vindo" />

            <img src={src('images/logo.png')} alt="MUCRM Game Framework" className="mb-8 w-72 max-w-full" />

            <h1 className="mb-2 text-2xl font-semibold text-slate-50">Sua aplicação MUCRM está funcionando.</h1>
            <p className="mb-8 text-slate-400">MUCRM Framework {framework} com Inertia e React.</p>

            <h2 className="mb-3 font-semibold text-slate-50">Próximos passos</h2>
            <ol className="mb-8 list-decimal space-y-1 pl-5">
                <li>Rode <code className={code}>npm run dev</code> enquanto desenvolve.</li>
                <li>Crie páginas em <code className={code}>__STACK_PATH__/pages</code>.</li>
                <li>Renderize no handler com <code className={code}>return inertia('Pagina', [...])</code>.</li>
                <li>Em produção, gere os assets com <code className={code}>npm run build</code>.</li>
            </ol>

            <p className="text-sm text-slate-500">
                Documentação:{' '}
                <a href="https://mucrm.com.br/docs" target="_blank" rel="noopener" className="text-blue-400 hover:underline">
                    mucrm.com.br/docs
                </a>
            </p>
        </>
    )
}

// Layout em volta da página (fica montado entre uma página e outra que usam o mesmo).
Welcome.layout = (page) => <AppLayout>{page}</AppLayout>
