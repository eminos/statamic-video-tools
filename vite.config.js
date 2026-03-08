import { defineConfig } from 'vite';
import { existsSync } from 'fs';
import { pathToFileURL } from 'url';
import { resolve } from 'path';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import statamic from '@statamic/cms/vite-plugin';

// Load local dev server config (certificates, HMR host, etc.) if it exists.
// Copy vite.config.local.example.js to vite.config.local.js and adjust for your setup.
const localConfigPath = resolve(__dirname, 'vite.config.local.js');
const hasLocalConfig = existsSync(localConfigPath);

export default defineConfig(async () => {
    let localConfig = {};
    if (hasLocalConfig) {
        localConfig = (await import(pathToFileURL(localConfigPath).href)).default;
    }

    return {
        plugins: [
            statamic(),
            laravel({
                input: [
                    'resources/js/statamic-video-tools.js',
                    'resources/css/statamic-video-tools.css',
                ],
                hotFile: 'dist/vite.hot',
                publicDirectory: 'dist',
            }),
            tailwindcss(),
        ],
        define: {
            __VUE_PROD_DEVTOOLS__: true,
            __VUE_OPTIONS_API__: true,
        },
        server: localConfig.server || {},
    };
});
