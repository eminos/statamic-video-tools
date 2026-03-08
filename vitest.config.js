import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'path';

export default defineConfig({
    plugins: [vue()],
    test: {
        environment: 'jsdom',
        globals: true,
        setupFiles: ['./tests/js/setup.js'],
        include: ['tests/js/**/*.test.js'],
    },
    resolve: {
        alias: {
            '@statamic/cms/ui': resolve(__dirname, 'tests/js/mocks/statamic-ui.js'),
        },
    },
});
