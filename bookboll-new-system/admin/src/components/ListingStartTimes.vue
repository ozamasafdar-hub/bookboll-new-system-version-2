<script setup>
import { computed, ref } from 'vue'
import { Check } from 'lucide-vue-next'
import MultiSelect from './MultiSelect.vue'
import { fmt12 } from '../lib/slots.js'

const times = defineModel({ type: Array, required: true })
const hours = Array.from({ length: 24 }, (_, i) => String(i).padStart(2, '0'))
const minutes = ['00', '15', '30', '45']
const hourOptions = hours.map(value => ({ value, label: fmt12(value + ':00') }))
const minuteOptions = minutes.map(value => ({ value, label: ':' + value }))
const activeHours = ref(hours.filter(hour => times.value.some(t => t.startsWith(hour + ':'))))
const activeMinutes = ref(minutes.filter(minute => times.value.some(t => t.endsWith(':' + minute))))

const previewTimes = computed(() => activeHours.value.flatMap(hour => activeMinutes.value.map(minute => hour + ':' + minute)))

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
      <div role="group" aria-labelledby="start-hours-label"><span class="start-label" id="start-hours-label">Hours</span><MultiSelect :model-value="activeHours" :options="hourOptions" placeholder="Choose hours" @update:model-value="updateSelection($event, activeMinutes)" /></div>
      <div role="group" aria-labelledby="start-minutes-label"><span class="start-label" id="start-minutes-label">Minutes past the hour</span><MultiSelect :model-value="activeMinutes" :options="minuteOptions" placeholder="Choose minutes" @update:model-value="updateSelection(activeHours, $event)" /></div>
    </div>
    <section class="start-preview" aria-label="Start times preview">
      <div class="start-preview-heading"><strong>Start times</strong><span aria-live="polite">{{ times.length }} selected</span></div>
      <p>Tap a time to include or remove it.</p>
      <div v-if="previewTimes.length" class="start-grid" role="group" aria-label="Offered start times">
        <button v-for="time in previewTimes" :key="time" type="button" :aria-pressed="times.includes(time)" @click="toggle(time)">
          <span>{{ fmt12(time) }}</span><Check v-if="times.includes(time)" :size="13" aria-hidden="true"/>
        </button>
      </div>
      <p v-if="!times.length" class="start-empty" role="status">Select at least one start time to continue.</p>
      <p class="start-footnote">Customers see starts that fit the opening hours and booking duration.</p>
    </section>
  </div>
</template>
<style scoped>
.starts { display:grid; gap:20px; padding:16px; border-top:1px solid var(--border); }
.start-selectors { display:grid; gap:16px; grid-template-columns:repeat(2,minmax(0,1fr)); }
.start-selectors > div { min-width:0; }
.start-label { display:block; font-size:13px; font-weight:600; margin-bottom:7px; color:var(--text-secondary); }
.start-selectors :deep(.ms-trigger.active) { border-color:var(--border); }
.start-selectors :deep(.ms-trigger.open) { border-color:var(--primary); }
.start-preview-heading { display:flex; align-items:center; justify-content:space-between; gap:12px; font-size:13px; }
.start-preview-heading span { color:var(--primary-ink); font-size:12px; font-weight:600; }
.start-preview p { margin:5px 0 12px; font-size:12px; color:var(--text-muted); line-height:1.5; }
.start-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(110px,1fr)); gap:8px; max-height:256px; overflow:auto; overscroll-behavior:contain; padding:3px; margin:-3px; }
.start-grid button { display:flex; align-items:center; justify-content:center; gap:6px; min-height:38px; font:inherit; font-size:12px; font-variant-numeric:tabular-nums; border:1px solid var(--border); border-radius:7px; color:var(--text-muted); background:var(--surface); cursor:pointer; }
.start-grid button[aria-pressed=true] { color:var(--primary-ink); background:var(--primary-soft); border-color:color-mix(in srgb,var(--primary) 28%,var(--border)); font-weight:600; }
.start-grid button:hover { border-color:var(--primary); }
.start-grid button:focus-visible { outline:2px solid var(--primary); outline-offset:1px; }
.start-preview .start-footnote { margin:12px 0 0; }
.start-preview .start-empty { margin:12px 0 0; color:var(--warning-ink); }
@media(max-width:600px) {
  .start-selectors { grid-template-columns:1fr; gap:12px; }
  .start-grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
  .start-grid button { min-height:44px; gap:3px; }
}
</style>
