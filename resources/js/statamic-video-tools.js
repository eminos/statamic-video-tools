import '../css/statamic-video-tools.css';
import VideoToolsStatus from './fieldtypes/VideoToolsStatus.vue';
import VideoToolsStatusIndex from './fieldtypes/VideoToolsStatusIndex.vue';

Statamic.booting(() => {
    Statamic.$components.register('video_tools_status-fieldtype', VideoToolsStatus);
    Statamic.$components.register('video_tools_status-fieldtype-index', VideoToolsStatusIndex);
});