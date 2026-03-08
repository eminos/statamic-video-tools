import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import VideoToolsStatusIndex from '../../resources/js/fieldtypes/VideoToolsStatusIndex.vue';

const uiStub = { template: '<div><slot /></div>', props: { text: String, color: String, pill: Boolean, size: String, icon: String, name: String, heading: String, side: String, align: String } };

const globalConfig = {
    stubs: {
        'ui-badge': uiStub,
        'ui-icon': uiStub,
        'ui-popover': { template: '<div><slot name="trigger" /><slot /></div>', props: { side: String, align: String } },
    },
};

function makeProps(conversions) {
    return {
        handle: 'video_tools_status',
        value: conversions ? { conversions } : null,
        values: {},
    };
}

describe('VideoToolsStatusIndex', () => {
    it('renders placeholder dash when value is null', () => {
        const wrapper = mount(VideoToolsStatusIndex, {
            props: makeProps(null),
            global: globalConfig,
        });
        expect(wrapper.text()).toContain('—');
    });

    it('renders placeholder dash when conversions array is empty', () => {
        const wrapper = mount(VideoToolsStatusIndex, {
            props: makeProps([]),
            global: globalConfig,
        });
        expect(wrapper.text()).toContain('—');
    });

    it('renders icon and popover when conversions exist', () => {
        const wrapper = mount(VideoToolsStatusIndex, {
            props: makeProps([
                { preset: 'mp4_1080p', status: 'completed', is_hls: false },
            ]),
            global: globalConfig,
        });
        expect(wrapper.text()).not.toContain('—');
        expect(wrapper.text()).toContain('mp4_1080p');
    });

    it('shows all conversion presets in the popover', () => {
        const wrapper = mount(VideoToolsStatusIndex, {
            props: makeProps([
                { preset: 'mp4_1080p', status: 'completed', is_hls: false },
                { preset: 'webm_720p', status: 'pending', is_hls: false },
                { preset: 'hls_adaptive', status: 'processing', is_hls: true },
            ]),
            global: globalConfig,
        });
        expect(wrapper.text()).toContain('mp4_1080p');
        expect(wrapper.text()).toContain('webm_720p');
        expect(wrapper.text()).toContain('hls_adaptive');
    });

    describe('overallState', () => {
        it('returns "done" when all conversions are completed', () => {
            const wrapper = mount(VideoToolsStatusIndex, {
                props: makeProps([
                    { preset: 'mp4_1080p', status: 'completed', is_hls: false },
                    { preset: 'webm_720p', status: 'skipped', is_hls: false },
                ]),
                global: globalConfig,
            });
            expect(wrapper.vm.overallState).toBe('done');
        });

        it('returns "failed" when any conversion has failed', () => {
            const wrapper = mount(VideoToolsStatusIndex, {
                props: makeProps([
                    { preset: 'mp4_1080p', status: 'completed', is_hls: false },
                    { preset: 'webm_720p', status: 'failed', is_hls: false },
                ]),
                global: globalConfig,
            });
            expect(wrapper.vm.overallState).toBe('failed');
        });

        it('returns "active" when any conversion is processing', () => {
            const wrapper = mount(VideoToolsStatusIndex, {
                props: makeProps([
                    { preset: 'mp4_1080p', status: 'processing', is_hls: false },
                ]),
                global: globalConfig,
            });
            expect(wrapper.vm.overallState).toBe('active');
        });

        it('returns "not_started" when all conversions are not_started', () => {
            const wrapper = mount(VideoToolsStatusIndex, {
                props: makeProps([
                    { preset: 'mp4_1080p', status: 'not_started', is_hls: false },
                ]),
                global: globalConfig,
            });
            expect(wrapper.vm.overallState).toBe('not_started');
        });
    });

    describe('statusLabel', () => {
        it('returns correct labels for all statuses', () => {
            const wrapper = mount(VideoToolsStatusIndex, {
                props: makeProps([{ preset: 'test', status: 'completed', is_hls: false }]),
                global: globalConfig,
            });
            expect(wrapper.vm.statusLabel('completed')).toBe('Completed');
            expect(wrapper.vm.statusLabel('pending')).toBe('Pending');
            expect(wrapper.vm.statusLabel('processing')).toBe('Processing');
            expect(wrapper.vm.statusLabel('failed')).toBe('Failed');
            expect(wrapper.vm.statusLabel('skipped')).toBe('Skipped');
            expect(wrapper.vm.statusLabel('missing')).toBe('File Missing');
            expect(wrapper.vm.statusLabel('not_started')).toBe('Not Started');
        });
    });
});
