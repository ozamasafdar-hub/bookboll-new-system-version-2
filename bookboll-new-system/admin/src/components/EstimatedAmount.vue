<script setup>
import { computed } from 'vue'
import { equivalentLabel } from '../lib/settlementEstimates.js'

const props = defineProps({
  minor: [Number, String],
  quote: Object,
  recordedMinor: [Number, String],
  allocatedMinor: [Number, String],
})
const label = computed(() => equivalentLabel(props.minor, props.quote, props.recordedMinor, props.allocatedMinor))
const explanation = computed(() => props.recordedMinor != null
  ? 'Recorded in the original transaction currency'
  : 'Estimated using this transaction’s recorded conversion')
</script>
<template>
  <small v-if="label" class="aud-equivalent" :title="explanation"
    :aria-label="explanation + ', ' + label">{{ label }}</small>
</template>
<style scoped>
.aud-equivalent {
  display: block;
  margin-top: 2px;
  color: var(--text-muted);
  font-size: 12px;
  font-weight: 450;
  line-height: 1.45;
  letter-spacing: normal;
  font-variant-numeric: tabular-nums;
}
</style>
