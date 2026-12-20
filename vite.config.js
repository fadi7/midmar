import { cpSync, existsSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import vueDevTools from 'vite-plugin-vue-devtools';

// PDF.js needs its cMaps, standard fonts, WASM and ICC profiles served as
// static files (see PdfPreview.vue). They are copied from the installed
// pdfjs-dist package instead of being vendored into this repository, so
// they always match the locked pdfjs-dist version. The destination is
// git-ignored (public/vendor/pdfjs/).
function copyPdfjsAssets() {
    return {
        name: 'copy-pdfjs-assets',
        buildStart() {
            for (const dir of ['cmaps', 'standard_fonts', 'wasm', 'iccs']) {
                const from = `node_modules/pdfjs-dist/${dir}`;
                if (existsSync(from)) {
                    cpSync(from, `public/vendor/pdfjs/${dir}`, { recursive: true });
                }
            }
        },
    };
}

export default defineConfig({
    devtools: { apply: 'serve' },
    plugins: [
        copyPdfjsAssets(),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        vue(),
        vueDevTools({ appendTo: 'resources/js/app.js' }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
