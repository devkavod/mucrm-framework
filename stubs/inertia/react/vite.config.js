import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'
import mucrm from './vendor/devkavod/mucrm-framework/resources/js/vite.js'

export default defineConfig({
    plugins: [
        mucrm({ input: '__ENTRY__' }),
        react(),
        tailwindcss(),
    ],
})
