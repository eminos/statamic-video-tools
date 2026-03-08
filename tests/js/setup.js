import { config } from '@vue/test-utils';
import { vi } from 'vitest';

// Mock v-tooltip directive
config.global.directives = {
    tooltip: () => {},
};

// Mock Statamic global
global.Statamic = {
    $config: {
        get: (key) => {
            const values = {
                csrfToken: 'test-csrf-token',
                cpUrl: '/cp',
            };
            return values[key] ?? null;
        },
    },
    $toast: {
        success: vi.fn(),
        info: vi.fn(),
        error: vi.fn(),
    },
    $components: {
        register: vi.fn(),
        append: vi.fn(),
    },
    booting: vi.fn(),
};
