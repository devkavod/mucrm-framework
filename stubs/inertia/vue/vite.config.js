import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import mucrm from './vendor/devkavod/mucrm-framework/resources/js/vite.js'

export default defineConfig({
    plugins: [
        mucrm(), // entradas: themes/*/vue/app.js e themes/*/react/app.jsx
        vue(),
        tailwindcss(),
    ],
})
