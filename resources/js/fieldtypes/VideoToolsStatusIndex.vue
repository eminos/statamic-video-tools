<template>
  <div v-if="value && value.conversions && value.conversions.length">
    <ui-popover side="bottom" align="start">
      <template #trigger>
        <button class="flex items-center justify-center size-6 rounded cursor-pointer hover:bg-black/5 dark:hover:bg-white/10 transition-colors">
          <ui-icon :name="overallIcon" :class="['size-4', overallColor]" />
        </button>
      </template>

      <div class="py-1">
        <div
          v-for="c in conversions"
          :key="c.preset"
          class="flex items-center justify-between gap-4 px-3 py-1.5"
        >
          <span class="font-mono text-xs text-gray-700 dark:text-gray-300 flex items-center gap-1.5">
            {{ c.preset }}
            <ui-badge v-if="c.is_hls" size="sm" color="blue" text="HLS" />
          </span>
          <ui-badge size="sm" pill :color="badgeColor(c.status)" :text="statusLabel(c.status)" />
        </div>
      </div>
    </ui-popover>
  </div>
  <span v-else class="text-gray-400 dark:text-gray-500 text-xs">—</span>
</template>

<script>
export default {
  props: {
    handle: { type: String, required: true },
    value: { required: true },
    values: { required: true },
  },

  computed: {
    conversions() {
      return this.value?.conversions ?? [];
    },

    overallState() {
      const statuses = this.conversions.map(c => c.status);
      if (statuses.some(s => s === 'failed'))                                   return 'failed';
      if (statuses.some(s => ['pending', 'processing', 'queued'].includes(s))) return 'active';
      if (statuses.every(s => s === 'not_started'))                             return 'not_started';
      return 'done';
    },

    overallIcon() {
      return {
        failed:      'alert-warning-exclamation-mark',
        active:      'loading',
        not_started: 'dots',
        done:        'checkmark',
      }[this.overallState];
    },

    overallColor() {
      return {
        failed:      'text-red-500',
        active:      'text-blue-500 animate-spin',
        not_started: 'text-gray-400 dark:text-gray-500',
        done:        'text-green-500',
      }[this.overallState];
    },
  },

  methods: {
    badgeColor(status) {
      return {
        completed:   'green',
        pending:     'blue',
        processing:  'blue',
        queued:      'blue',
        failed:      'red',
        skipped:     'yellow',
        missing:     'orange',
        not_started: 'default',
      }[status] ?? 'default';
    },

    statusLabel(status) {
      return {
        completed:   'Completed',
        pending:     'Pending',
        processing:  'Processing',
        queued:      'Queued',
        failed:      'Failed',
        skipped:     'Skipped',
        missing:     'File Missing',
        not_started: 'Not Started',
      }[status] ?? status;
    },
  },
};
</script>
