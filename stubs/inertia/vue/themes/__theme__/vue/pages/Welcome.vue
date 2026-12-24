<script setup>
import { Head } from '@inertiajs/vue3'
import { t } from '@mucrm/lang.js'
import AppLayout from '@/layouts/AppLayout.vue'

// Layout around the page. It stays mounted between pages that share it.
defineOptions({ layout: AppLayout })

defineProps({
    framework: String,
})
</script>

<template>
    <Head :title="t('app.welcome')" />

    <div class="mb-8 flex items-center gap-3">
        <img :src="src('images/icon.png')" alt="" class="size-12" />
        <span class="text-2xl font-bold text-slate-50">MUCRM</span>
    </div>

    <h1 class="mb-2 text-2xl font-semibold text-slate-50">{{ t('app.tagline') }}</h1>
    <p class="mb-8 text-slate-400">
        {{ t('app.powered_by', { version: framework }) }} — Inertia + Vue
    </p>

    <h2 class="mb-3 font-semibold text-slate-50">{{ t('app.next_steps') }}</h2>
    <ol class="mb-8 list-decimal space-y-1 pl-5">
        <li>Rode <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">npm run dev</code> enquanto desenvolve.</li>
        <li>Crie páginas em <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">__STACK_PATH__/pages</code>.</li>
        <li>Renderize no handler com <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">return inertia('Pagina', [...])</code>.</li>
        <li>Em produção, gere os assets com <code class="rounded bg-slate-900 px-1.5 py-0.5 text-slate-200">npm run build</code>.</li>
    </ol>

    <p class="text-sm text-slate-500">
        {{ t('app.docs') }}:
        <a href="https://mucrm.com.br/docs" target="_blank" rel="noopener" class="text-blue-400 hover:underline">mucrm.com.br/docs</a>
    </p>
</template>
