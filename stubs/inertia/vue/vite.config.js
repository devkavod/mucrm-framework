import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import mucrm from './vendor/devkavod/mucrm-framework/resources/js/vite.js'

export default defineConfig({
    plugins: [
        mucrm(), // entries: themes/*/vue/app.js and themes/*/react/app.jsx
        vue(),
        tailwindcss(),
    ],
})
