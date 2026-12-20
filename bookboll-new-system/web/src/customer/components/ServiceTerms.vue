<script setup>
import { Clock3 } from 'lucide-vue-next'

defineProps({ text: String })
</script>

<template>
  <div v-if="text" class="service-terms" lang="en" dir="ltr" translate="no" data-no-translate>
    <Clock3 :size="16" aria-hidden="true" />
    <span>{{ text }}</span>
  </div>
</template>

<style scoped>
.service-terms {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin-block: 10px;
  color: var(--text);
  text-align: start;
  font-size: 13px;
  line-height: 1.5;
  white-space: normal;
  overflow-wrap: anywhere;
}
.service-terms svg { flex: none; margin-top: 2px; color: var(--brand-ink, var(--text)); }
</style>
