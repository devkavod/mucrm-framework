<script setup>
import { Link, usePage } from '@inertiajs/vue3'
import { bootFromPage, hydrateFromWindow } from '@mucrm/lang.js'

// bootFromPage() sets the language, and hydrateFromWindow() loads the texts that came in the HTML.
// The pages only need import { t }. The messages of res()->success() and the others are shown by app.js.
const page = usePage()
bootFromPage(page.props)
hydrateFromWindow()
</script>

<template>
    <div class="min-h-screen bg-slate-950 text-slate-300 antialiased">
        <header class="border-b border-slate-800">
            <nav class="mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                <Link :href="to('home')" class="font-semibold text-slate-50">
                    {{ page.props.app.name }}
                </Link>

                <span v-if="page.props.auth.user" class="text-sm text-slate-400">
                    {{ page.props.auth.user.name }}
                </span>
            </nav>
        </header>

        <main class="mx-auto max-w-3xl px-4 py-12">
            <slot />
        </main>
    </div>
</template>
