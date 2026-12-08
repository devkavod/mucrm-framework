<script setup>
import { Head } from '@inertiajs/vue3'
import AppLayout from '@/layouts/AppLayout.vue'

// Layout em volta da página (fica montado entre uma página e outra que usam o mesmo).
defineOptions({ layout: AppLayout })

defineProps({
    framework: String,
})
</script>

<template>
    <Head title="Bem-vindo" />

    <img :src="src('images/logo.png')" alt="MUCRM Game Framework" class="mb-8 w-72 max-w-full" />

    <h1 class="mb-2 text-2xl font-semibold text-slate-50">Sua aplicação MUCRM está funcionando.</h1>
    <p class="mb-8 text-slate-400">
        MUCRM Framework {{ framework }} com Inertia e Vue.
    </p>

    <h2 class="mb-3 font-semibold text-slate-50">Próximos passos</h2>
    <ol class="mb-8 list-decimal space-y-1 pl-5">
        <li>Rode <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">npm run dev</code> enquanto desenvolve.</li>
        <li>Crie páginas em <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">__STACK_PATH__/pages</code>.</li>
        <li>Renderize no handler com <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">return inertia('Pagina', [...])</code>.</li>
        <li>Em produção, gere os assets com <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">npm run build</code>.</li>
    </ol>

    <p class="text-sm text-slate-500">
        Documentação:
        <a href="https://mucrm.com.br/docs" target="_blank" rel="noopener" class="text-blue-400 hover:underline">mucrm.com.br/docs</a>
    </p>
</template>
