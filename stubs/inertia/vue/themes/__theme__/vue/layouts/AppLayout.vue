<script setup>
import { Link, usePage } from '@inertiajs/vue3'

const page = usePage()
</script>

<template>
    <div class="min-h-screen bg-slate-950 text-slate-300 antialiased">
        <header class="border-b border-slate-800">
            <nav class="mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                <Link :href="route('home')" class="font-semibold text-slate-50">
                    {{ page.props.app.name }}
                </Link>

                <span v-if="page.props.auth.user" class="text-sm text-slate-400">
                    {{ page.props.auth.user.name }}
                </span>
            </nav>
        </header>

        <div
            v-for="(message, type) in page.flash"
            :key="type"
            class="mx-auto mt-6 max-w-3xl rounded-md border px-4 py-3 text-sm"
            :class="type === 'error' ? 'border-red-900 bg-red-950 text-red-200' : 'border-emerald-900 bg-emerald-950 text-emerald-200'"
        >
            {{ message }}
        </div>

        <main class="mx-auto max-w-3xl px-4 py-12">
            <slot />
        </main>
    </div>
</template>
