<template>
  <div class="video-conversion-status text-sm">

    <!-- Not an asset -->
    <p v-if="!meta?.asset" class="text-sm text-gray-500 dark:text-gray-400">No asset available.</p>

    <!-- Not a video -->
    <p v-else-if="!meta?.asset?.is_video" class="text-sm text-gray-500 dark:text-gray-400">This is not a video asset.</p>

    <div v-else>

      <!-- Container not configured -->
      <p v-if="conversionStatus === 'not_configured'" class="text-sm text-gray-400 dark:text-gray-500">
        This container is not configured for video encoding.
      </p>

      <!-- No presets -->
      <p v-else-if="allConversions.length === 0" class="text-sm text-gray-400 dark:text-gray-500">
        No conversion presets configured for this container.
      </p>

      <ui-panel v-else heading="Conversions" class="!mb-0">

        <template #header-actions>
          <ui-button
            size="sm"
            variant="ghost"
            :icon="rerunningAll ? null : 'sync'"
            text="Re-run All"
            :loading="rerunningAll"
            :disabled="rerunningAll"
            @click="rerunAll"
          />
        </template>

        <div class="space-y-1.5">

        <!-- Regular conversions -->
        <ui-card v-for="(conversion, i) in regularConversions" :key="'r-' + i" inset>

          <!-- Row header -->
          <div class="flex items-center justify-between px-3 py-2">
            <span class="font-mono text-xs text-gray-700 dark:text-gray-300">{{ conversion.preset }}</span>
            <div class="flex items-center gap-2">
              <ui-button
                size="xs"
                variant="ghost"
                :icon="isRerunning(conversion.preset) ? null : 'sync'"
                icon-only
                :loading="isRerunning(conversion.preset)"
                :disabled="isRerunning(conversion.preset)"
                @click="rerunPreset(conversion.preset)"
                v-tooltip="'Re-run conversion'"
              />
              <ui-badge size="sm" pill :color="badgeColor(getStatus(conversion))" :text="statusLabel(getStatus(conversion))" />
            </div>
          </div>

          <!-- Completed details -->
          <div v-if="getStatus(conversion) === 'completed'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 space-y-2">
            <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
              <span v-if="formatFileSize(conversion.size)">{{ formatFileSize(conversion.size) }}</span>
              <span v-if="conversion.codec" class="uppercase font-mono">{{ conversion.codec }}</span>
              <span v-if="conversion.width && conversion.height">{{ conversion.width }}x{{ conversion.height }}</span>
              <span v-if="formatDuration(conversion.duration)">{{ formatDuration(conversion.duration) }}</span>
            </div>
            <div class="flex items-center gap-1">
              <ui-button size="xs" variant="ghost" icon="download" text="Download" :href="conversion.url" target="_blank" />
              <ui-button size="xs" variant="ghost" icon="clipboard" text="Copy URL" @click="copyToClipboard(conversion.url)" />
            </div>
          </div>

          <!-- Failed -->
          <ui-alert v-if="getStatus(conversion) === 'failed'" variant="error" :text="conversion.error || 'Conversion failed.'" class="mx-2 mb-2" />

          <!-- Skipped -->
          <div v-if="getStatus(conversion) === 'skipped'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 text-xs text-gray-400 dark:text-gray-500">
            <template v-if="conversion.reason">Skipped because of condition: <span class="font-mono">{{ conversion.reason }}</span></template>
            <template v-else>Preset was skipped.</template>
          </div>

        </ui-card>

        <!-- HLS conversions -->
        <ui-card v-for="(conversion, i) in hlsConversions" :key="'hls-' + i" inset>

          <!-- Row header -->
          <div class="flex items-center justify-between px-3 py-2">
            <div class="flex items-center gap-2">
              <ui-badge color="blue" size="sm" text="HLS" />
              <span class="font-mono text-xs text-gray-700 dark:text-gray-300">{{ conversion.preset }}</span>
            </div>
            <div class="flex items-center gap-2">
              <ui-button
                size="xs"
                variant="ghost"
                :icon="isRerunning(conversion.preset) ? null : 'sync'"
                icon-only
                :loading="isRerunning(conversion.preset)"
                :disabled="isRerunning(conversion.preset)"
                @click="rerunPreset(conversion.preset)"
                v-tooltip="'Re-run conversion'"
              />
              <ui-badge size="sm" pill :color="badgeColor(getStatus(conversion))" :text="statusLabel(getStatus(conversion))" />
            </div>
          </div>

          <!-- Completed details -->
          <div v-if="getStatus(conversion) === 'completed'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 space-y-2">
            <div class="text-xs text-gray-500 dark:text-gray-400">
              {{ streamCount(conversion) }} quality level{{ streamCount(conversion) !== 1 ? 's' : '' }}<span v-if="conversion.segment_duration"> &mdash; {{ conversion.segment_duration }}s segments</span>
            </div>
            <div v-if="conversion.streams && conversion.streams.length" class="flex flex-wrap gap-1">
              <ui-badge
                v-for="(stream, si) in conversion.streams"
                :key="si"
                size="sm"
                color="blue"
                :text="`${stream.height}p — ${stream.bitrate}k`"
              />
            </div>
            <ui-button size="xs" variant="ghost" icon="clipboard" text="Copy m3u8 URL" @click="copyToClipboard(conversion.url)" />
          </div>

          <!-- Failed -->
          <ui-alert v-if="getStatus(conversion) === 'failed'" variant="error" :text="conversion.error || 'HLS conversion failed.'" class="mx-2 mb-2" />

          <!-- Skipped -->
          <div v-if="getStatus(conversion) === 'skipped'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 text-xs text-gray-400 dark:text-gray-500">
            <template v-if="conversion.reason">Skipped because of condition: <span class="font-mono">{{ conversion.reason }}</span></template>
            <template v-else>Preset was skipped.</template>
          </div>

        </ui-card>

        </div>
      </ui-panel>

      <!-- Transcription Panel -->
      <ui-panel v-if="transcriptionEnabled" heading="Transcription" class="!mb-0 mt-4">

        <template #header-actions>
          <ui-button
            size="sm"
            variant="ghost"
            :icon="generatingTranscription ? null : (transcriptionStatus === 'completed' ? 'sync' : 'plus')"
            :text="transcriptionStatus === 'completed' ? 'Re-generate' : 'Generate'"
            :loading="generatingTranscription"
            :disabled="generatingTranscription"
            @click="generateTranscription"
          />
        </template>

        <ui-card inset>
          <!-- Status row -->
          <div class="flex items-center justify-between px-3 py-2">
            <span class="text-xs text-gray-700 dark:text-gray-300">Status</span>
            <ui-badge size="sm" pill :color="transcriptionBadgeColor" :text="transcriptionStatusLabel" />
          </div>

          <!-- Completed: show language and format downloads -->
          <div v-if="transcriptionStatus === 'completed'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 space-y-3">

            <!-- Language -->
            <div class="flex items-center gap-2 text-xs">
              <span class="text-gray-500 dark:text-gray-400">Language:</span>
              <span class="font-medium text-gray-700 dark:text-gray-300">{{ languageName }}</span>
            </div>

            <!-- Format rows -->
            <div class="space-y-2">
              <div v-for="format in availableFormats" :key="format.key" class="flex items-center justify-between">
                <div>
                  <span class="font-mono text-xs text-gray-700 dark:text-gray-300 uppercase">{{ format.label }}</span>
                  <span v-if="format.description" class="text-xs text-gray-400 dark:text-gray-500 ml-2">{{ format.description }}</span>
                </div>
                <div class="flex items-center gap-1">
                  <ui-button size="xs" variant="ghost" icon="download" icon-only :href="format.url" target="_blank" v-tooltip="'Download'" />
                  <ui-button size="xs" variant="ghost" icon="clipboard" icon-only @click="copyToClipboard(format.url)" v-tooltip="'Copy URL'" />
                </div>
              </div>
            </div>
          </div>

          <!-- Failed: show error -->
          <ui-alert v-if="transcriptionStatus === 'failed'" variant="error" :text="transcriptionError" class="mx-2 mb-2" />

          <!-- Processing -->
          <div v-if="transcriptionStatus === 'processing'" class="border-t border-gray-200 dark:border-gray-700/80 px-3 py-2 text-xs text-gray-400 dark:text-gray-500">
            Transcription is being generated. This may take several minutes depending on video length.
          </div>

        </ui-card>
      </ui-panel>

    </div>
  </div>
</template>

<script>
export default {
  props: {
    value: {},
    meta: { type: Object, default: () => ({}) },
    config: { type: Object, default: () => ({}) },
    handle: { type: String },
  },

  data() {
    return {
      rerunningPresets: [],
      rerunningAll: false,
      statusOverrides: {},
      pollingTimer: null,
      fetchedConversions: null,
      generatingTranscription: false,
      fetchedTranscription: null,
    };
  },

  computed: {
    conversionStatus() {
      return this.meta?.conversion_status?.status ?? null;
    },

    allConversions() {
      return this.fetchedConversions ?? this.meta?.conversion_status?.conversions ?? [];
    },

    shouldPoll() {
      const terminalStatuses = ['completed', 'failed', 'skipped', 'missing', 'not_started'];
      const conversionsPending = this.allConversions.some(c => !terminalStatuses.includes(this.getStatus(c)));
      const transcriptionPending = this.generatingTranscription
        || this.transcriptionStatus === 'processing'
        || (this.transcriptionEnabled && ['not_generated', 'not_started', null].includes(this.transcription?.status ?? null) && conversionsPending);
      return conversionsPending || transcriptionPending;
    },

    regularConversions() {
      return this.allConversions.filter(c => !c.is_hls);
    },

    hlsConversions() {
      return this.allConversions.filter(c => c.is_hls);
    },

    transcriptionEnabled() {
      return this.meta?.config?.transcription?.enabled ?? false;
    },

    transcription() {
      return this.fetchedTranscription ?? this.meta?.video_transcription ?? null;
    },

    transcriptionStatus() {
      if (this.generatingTranscription) return 'processing';
      return this.transcription?.status ?? 'not_generated';
    },

    transcriptionBadgeColor() {
      return {
        completed: 'green',
        processing: 'blue',
        queued: 'blue',
        skipped: 'yellow',
        failed: 'red',
        not_generated: 'default',
      }[this.transcriptionStatus] ?? 'default';
    },

    transcriptionStatusLabel() {
      return {
        completed: 'Completed',
        processing: 'Processing',
        queued: 'Queued',
        skipped: 'Skipped',
        failed: 'Failed',
        not_generated: 'Not Generated',
      }[this.transcriptionStatus] ?? this.transcriptionStatus;
    },

    transcriptionError() {
      return this.transcription?.error || 'Transcription failed.';
    },

    languageName() {
      const code = this.transcription?.language ?? 'unknown';
      const names = {
        en: 'English', es: 'Spanish', fr: 'French', de: 'German', it: 'Italian',
        pt: 'Portuguese', nl: 'Dutch', ru: 'Russian', zh: 'Chinese', ja: 'Japanese',
        ko: 'Korean', ar: 'Arabic', hi: 'Hindi', sv: 'Swedish', da: 'Danish',
        no: 'Norwegian', fi: 'Finnish', pl: 'Polish', tr: 'Turkish', th: 'Thai',
        vi: 'Vietnamese', id: 'Indonesian', cs: 'Czech', uk: 'Ukrainian', he: 'Hebrew',
      };
      return names[code.toLowerCase()] || code.toUpperCase();
    },

    availableFormats() {
      if (!this.transcription) return [];
      const formats = [];
      const formatInfo = {
        vtt: { label: 'VTT', description: 'WebVTT subtitles' },
        srt: { label: 'SRT', description: 'SubRip subtitles' },
        txt: { label: 'TXT', description: 'Plain text' },
        transcript: { label: 'Transcript', description: 'Paragraphs with timestamps' },
        json: { label: 'JSON', description: 'Word-level data' },
      };
      for (const [key, info] of Object.entries(formatInfo)) {
        if (this.transcription[key]?.url) {
          formats.push({ key, ...info, url: this.transcription[key].url });
        }
      }
      return formats;
    },
  },

  methods: {
    getStatus(conversion) {
      return this.statusOverrides[conversion.preset] ?? conversion.status;
    },

    isRerunning(preset) {
      return this.rerunningPresets.includes(preset) || this.rerunningAll;
    },

    async rerunPreset(preset) {
      if (this.isRerunning(preset)) return;
      this.rerunningPresets.push(preset);
      this.statusOverrides[preset] = 'pending';

      try {
        const response = await fetch(this.meta.rerun_url, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': Statamic.$config.get('csrfToken') },
          body: JSON.stringify({ container: this.meta.asset.container, path: this.meta.asset.path, preset }),
        });
        const data = await response.json();
        if (response.ok) {
          Statamic.$toast.success(`Conversion job dispatched for ${preset}`);
          this.startPolling();
        } else {
          delete this.statusOverrides[preset];
          Statamic.$toast.error(data.error || 'Failed to dispatch conversion job');
        }
      } catch {
        delete this.statusOverrides[preset];
        Statamic.$toast.error('Failed to dispatch conversion job');
      } finally {
        this.rerunningPresets = this.rerunningPresets.filter(p => p !== preset);
      }
    },

    async rerunAll() {
      if (this.rerunningAll) return;
      this.rerunningAll = true;
      this.allConversions.forEach(c => { this.statusOverrides[c.preset] = 'pending'; });

      try {
        const response = await fetch(this.meta.rerun_all_url, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': Statamic.$config.get('csrfToken') },
          body: JSON.stringify({ container: this.meta.asset.container, path: this.meta.asset.path }),
        });
        const data = await response.json();
        if (response.ok) {
          Statamic.$toast.success(data.message || 'Conversion jobs dispatched');
          this.startPolling();
        } else {
          this.statusOverrides = {};
          Statamic.$toast.error(data.error || 'Failed to dispatch conversion jobs');
        }
      } catch {
        this.statusOverrides = {};
        Statamic.$toast.error('Failed to dispatch conversion jobs');
      } finally {
        this.rerunningAll = false;
      }
    },

    async generateTranscription() {
      if (this.generatingTranscription) return;
      this.generatingTranscription = true;

      try {
        const response = await fetch(this.meta.generate_transcription_url, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': Statamic.$config.get('csrfToken') },
          body: JSON.stringify({ container: this.meta.asset.container, path: this.meta.asset.path }),
        });
        const data = await response.json();
        if (response.ok) {
          Statamic.$toast.success(data.message || 'Transcription job dispatched');
          this.startPolling();
        } else {
          this.generatingTranscription = false;
          Statamic.$toast.error(data.error || 'Failed to dispatch transcription job');
        }
      } catch {
        this.generatingTranscription = false;
        Statamic.$toast.error('Failed to dispatch transcription job');
      }
    },

    badgeColor(status) {
      return { completed: 'green', pending: 'blue', processing: 'blue', queued: 'blue', not_started: 'default', failed: 'red', skipped: 'yellow', missing: 'orange' }[status] ?? 'default';
    },

    statusLabel(status) {
      return { completed: 'Completed', pending: 'Pending', processing: 'Processing', queued: 'Queued', not_started: 'Not Started', failed: 'Failed', skipped: 'Skipped', missing: 'File Missing' }[status] ?? status;
    },

    streamCount(conversion) {
      return conversion.stream_count ?? (Array.isArray(conversion.streams) ? conversion.streams.length : 0);
    },

    formatFileSize(bytes) {
      if (!bytes || isNaN(bytes)) return null;
      const sizes = ['B', 'KB', 'MB', 'GB'];
      const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), sizes.length - 1);
      return `${(bytes / Math.pow(1024, i)).toFixed(1)} ${sizes[i]}`;
    },

    formatDuration(seconds) {
      if (!seconds) return null;
      const s = Math.round(parseFloat(seconds));
      const m = Math.floor(s / 60);
      return m > 0 ? `${m}m ${s % 60}s` : `${s}s`;
    },

    copyToClipboard(text) {
      navigator.clipboard.writeText(text)
        .then(() => Statamic.$toast.success('URL copied to clipboard'))
        .catch(() => Statamic.$toast.error('Failed to copy URL'));
    },

    startPolling() {
      if (this.pollingTimer || !this.shouldPoll) return;
      this.pollingTimer = setInterval(() => this.pollStatus(), 3000);
    },

    stopPolling() {
      if (this.pollingTimer) { clearInterval(this.pollingTimer); this.pollingTimer = null; }
    },

    async pollStatus() {
      if (!this.meta?.status_url) return;
      try {
        const url = new URL(this.meta.status_url, window.location.origin);
        url.searchParams.set('container', this.meta.asset.container);
        url.searchParams.set('path', this.meta.asset.path);

        const response = await fetch(url.toString(), {
          headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': Statamic.$config.get('csrfToken') },
        });
        if (!response.ok) return;

        const data = await response.json();
        if (data.conversion_status?.conversions) {
          this.fetchedConversions = data.conversion_status.conversions;
          data.conversion_status.conversions.forEach(c => {
            if (c.status && c.status !== 'not_started') delete this.statusOverrides[c.preset];
          });
        }
        // Update transcription data
        if (data.video_transcription !== undefined) {
          this.fetchedTranscription = data.video_transcription;
          // Clear generating flag if transcription is complete or failed
          if (data.video_transcription?.status === 'completed' || data.video_transcription?.status === 'failed') {
            this.generatingTranscription = false;
          }
        }
        if (!this.shouldPoll) this.stopPolling();
      } catch { /* silently ignore network errors */ }
    },
  },

  mounted() {
    if (this.shouldPoll) this.startPolling();
  },

  beforeUnmount() {
    this.stopPolling();
  },

  watch: {
    shouldPoll(val) { val ? this.startPolling() : this.stopPolling(); },
  },
};
</script>
