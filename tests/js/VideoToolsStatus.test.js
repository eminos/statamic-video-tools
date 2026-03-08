import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import VideoToolsStatus from '../../resources/js/fieldtypes/VideoToolsStatus.vue';

// Stub all ui-* components globally
const uiStub = { template: '<div><slot /></div>', props: { text: String, color: String, pill: Boolean, size: String, icon: String, heading: String, inset: Boolean, disabled: Boolean, loading: Boolean } };

const globalConfig = {
    stubs: {
        'ui-badge': uiStub,
        'ui-button': uiStub,
        'ui-card': uiStub,
        'ui-panel': uiStub,
        'ui-alert': uiStub,
        'ui-popover': uiStub,
        'ui-separator': uiStub,
        'ui-icon': uiStub,
    },
    directives: { tooltip: () => {} },
};

// Base meta fixture
function makeMeta(overrides = {}) {
    return {
        asset: { container: 'assets', path: 'video.mp4', is_video: true },
        conversion_status: {
            status: 'available',
            conversions: [],
        },
        config: { transcription: { enabled: false } },
        rerun_url: '/cp/video-tools/rerun',
        rerun_all_url: '/cp/video-tools/rerun-all',
        status_url: '/cp/video-tools/status',
        generate_transcription_url: '/cp/video-tools/generate-transcription',
        ...overrides,
    };
}

function makeConversion(preset, status, extra = {}) {
    return { preset, status, is_hls: false, ...extra };
}

describe('VideoToolsStatus', () => {
    describe('initial render', () => {
        it('shows "No asset available" when meta has no asset', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: { meta: {} },
                global: globalConfig,
            });
            expect(wrapper.text()).toContain('No asset available');
        });

        it('shows "not a video" message for non-video assets', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: { meta: { asset: { is_video: false } } },
                global: globalConfig,
            });
            expect(wrapper.text()).toContain('not a video asset');
        });

        it('shows "not configured" when conversionStatus is not_configured', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: { meta: makeMeta({ conversion_status: { status: 'not_configured', conversions: [] } }) },
                global: globalConfig,
            });
            expect(wrapper.text()).toContain('not configured');
        });

        it('shows "no presets configured" when conversions list is empty', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: { meta: makeMeta() },
                global: globalConfig,
            });
            expect(wrapper.text()).toContain('No conversion presets configured');
        });
    });

    describe('status labels', () => {
        it('returns correct status labels for all statuses', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: { meta: makeMeta() },
                global: globalConfig,
            });
            expect(wrapper.vm.statusLabel('completed')).toBe('Completed');
            expect(wrapper.vm.statusLabel('failed')).toBe('Failed');
            expect(wrapper.vm.statusLabel('skipped')).toBe('Skipped');
            expect(wrapper.vm.statusLabel('processing')).toBe('Processing');
            expect(wrapper.vm.statusLabel('pending')).toBe('Pending');
            expect(wrapper.vm.statusLabel('not_started')).toBe('Not Started');
        });

        it('separates regular and HLS conversions', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: {
                            status: 'available',
                            conversions: [
                                makeConversion('mp4_1080p', 'completed'),
                                { preset: 'hls_adaptive', status: 'completed', is_hls: true },
                            ],
                        },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.text()).toContain('mp4_1080p');
            expect(wrapper.text()).toContain('hls_adaptive');
        });
    });

    describe('shouldPoll computed', () => {
        it('returns false when all conversions are in terminal status', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: {
                            status: 'available',
                            conversions: [
                                makeConversion('mp4_1080p', 'completed'),
                                makeConversion('mp4_720p', 'skipped'),
                            ],
                        },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.shouldPoll).toBe(false);
        });

        it('returns true when a conversion is processing', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: {
                            status: 'available',
                            conversions: [makeConversion('mp4_1080p', 'processing')],
                        },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.shouldPoll).toBe(true);
        });

        it('returns true when a conversion is pending', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: {
                            status: 'available',
                            conversions: [makeConversion('mp4_1080p', 'pending')],
                        },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.shouldPoll).toBe(true);
        });
    });

    describe('transcription panel', () => {
        it('does not show transcription panel when disabled', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                        config: { transcription: { enabled: false } },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.text()).not.toContain('Transcription');
        });

        it('shows transcription panel when enabled', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                        config: { transcription: { enabled: true } },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.transcriptionEnabled).toBe(true);
        });

        it('shows "Not Generated" when no transcription data', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                        config: { transcription: { enabled: true } },
                        video_transcription: null,
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.transcriptionStatus).toBe('not_generated');
        });

        it('shows "Processing" when transcription status is processing', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                        config: { transcription: { enabled: true } },
                        video_transcription: { status: 'processing' },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.transcriptionStatus).toBe('processing');
            expect(wrapper.vm.transcriptionStatusLabel).toBe('Processing');
        });

        it('shows completed status and available formats', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                        config: { transcription: { enabled: true } },
                        video_transcription: {
                            status: 'completed',
                            language: 'en',
                            vtt: { url: 'https://example.com/video.vtt', path: 'conversions/video/video.vtt' },
                            srt: { url: 'https://example.com/video.srt', path: 'conversions/video/video.srt' },
                        },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.transcriptionStatus).toBe('completed');
            const formats = wrapper.vm.availableFormats;
            expect(formats).toHaveLength(2);
            expect(formats.map(f => f.key)).toEqual(['vtt', 'srt']);
        });

        it('returns correct badge colors for all transcription statuses', () => {
            const cases = [
                ['completed', 'green'],
                ['processing', 'blue'],
                ['queued', 'blue'],
                ['skipped', 'yellow'],
                ['failed', 'red'],
                ['not_generated', 'default'],
            ];
            for (const [status, expectedColor] of cases) {
                const wrapper = mount(VideoToolsStatus, {
                    props: {
                        meta: makeMeta({
                            conversion_status: { status: 'available', conversions: [makeConversion('mp4_1080p', 'completed')] },
                            config: { transcription: { enabled: true } },
                            video_transcription: status === 'not_generated' ? null : { status },
                        }),
                    },
                    global: globalConfig,
                });
                expect(wrapper.vm.transcriptionBadgeColor).toBe(expectedColor);
            }
        });
    });

    describe('language name helper', () => {
        it('returns full language name for known codes', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        config: { transcription: { enabled: true } },
                        video_transcription: { status: 'completed', language: 'en' },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.languageName).toBe('English');
        });

        it('returns full language name for Swedish', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        config: { transcription: { enabled: true } },
                        video_transcription: { status: 'completed', language: 'sv' },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.languageName).toBe('Swedish');
        });

        it('returns uppercased code for unknown languages', () => {
            const wrapper = mount(VideoToolsStatus, {
                props: {
                    meta: makeMeta({
                        config: { transcription: { enabled: true } },
                        video_transcription: { status: 'completed', language: 'zz' },
                    }),
                },
                global: globalConfig,
            });
            expect(wrapper.vm.languageName).toBe('ZZ');
        });
    });
});
