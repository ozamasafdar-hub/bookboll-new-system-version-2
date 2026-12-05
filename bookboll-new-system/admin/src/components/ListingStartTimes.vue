<script setup>
import { ref } from 'vue'
import MultiSelect from './MultiSelect.vue'
import { fmt12 } from '../lib/slots.js'

const times = defineModel({ type: Array, required: true })
const hours = Array.from({ length: 24 }, (_, i) => String(i).padStart(2, '0'))
const minutes = ['00', '15', '30', '45']
const hourOptions = hours.map(value => ({ value, label: fmt12(value + ':00') }))
const minuteOptions = minutes.map(value => ({ value, label: ':' + value }))
const activeHours = ref(hours.filter(hour => times.value.some(t => t.startsWith(hour + ':'))))
const activeMinutes = ref(minutes.filter(minute => times.value.some(t => t.endsWith(':' + minute))))

function updateSelection(nextHours, nextMinutes) {
  const previous = new Set(times.value)
  const result = []
  for (const hour of nextHours) {
    for (const minute of nextMinutes) {
      const time = hour + ':' + minute
      if (previous.has(time) || !activeHours.value.includes(hour) || !activeMinutes.value.includes(minute)) result.push(time)
    }
  }
  activeHours.value = [...nextHours].sort()
  activeMinutes.value = [...nextMinutes].sort()
  times.value = result.sort()
}
function toggle(time) {
  times.value = times.value.includes(time) ? times.value.filter(t => t !== time) : [...times.value, time].sort()
}
</script>
<template>
  <div class="starts">
    <div class="start-selectors">
      <div><strong>Hours</strong><MultiSelect :model-value="activeHours" :options="hourOptions" placeholder="Choose hours" @update:model-value="updateSelection($event, activeMinutes)" /></div>
      <div><strong>Minutes past the hour</strong><MultiSelect :model-value="activeMinutes" :options="minuteOptions" placeholder="Choose minutes" @update:model-value="updateSelection(activeHours, $event)" /></div>
    </div>
    <details open class="start-preview">
      <summary>Start times <span>{{ times.length }} selected</span></summary>
      <p>Tap a time to include or exclude it. The full booking must fit within opening hours.</p>
      <div v-if="activeHours.length && activeMinutes.length" class="start-grid">
        <div v-for="hour in activeHours" :key="hour" class="hour-row">
          <button v-for="minute in activeMinutes" :key="minute" type="button" :aria-pressed="times.includes(hour + ':' + minute)" @click="toggle(hour + ':' + minute)">{{ fmt12(hour + ':' + minute) }}</button>
        </div>
      </div>
      <p v-if="!times.length" role="status">Select at least one start time to continue.</p>
    </details>
  </div>
</template>
<style scoped>
.starts { display: grid; gap: 14px; }
.start-selectors { display: grid; gap: 12px; grid-template-columns: repeat(2,minmax(0,1fr)); }
.start-selectors > div { min-width: 0; }
.start-selectors strong { display: block; font-size: 12px; margin-bottom: 5px; }
.start-selectors :deep(.ms-trigger) { width: 100%; }
.start-preview { border: 1px solid var(--border); border-radius: 8px; padding: 12px; }
.start-preview summary { cursor: pointer; font-weight: 650; }
.start-preview summary span { margin-inline-start: 8px; font-size: 12px; color: var(--primary-ink); }
.start-preview p { margin: 8px 0; font-size: 12px; color: var(--text-muted); }
.start-grid { max-height: 235px; overflow: auto; padding: 3px; }
.hour-row { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 5px; margin: 3px 0; }
.hour-row button { font: inherit; font-size: 12px; font-variant-numeric: tabular-nums; border: 1px solid var(--border); border-radius: 5px; color: var(--text-muted); background: var(--surface); padding: 7px 2px; }
.hour-row button[aria-pressed=true] { color: var(--primary-ink); background: var(--primary-soft); border-color: color-mix(in srgb,var(--primary) 35%,var(--border)); font-weight: 600; }
@media(max-width:500px) { .start-selectors { grid-template-columns:1fr; } }
</style>
