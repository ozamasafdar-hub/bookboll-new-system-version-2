<script setup>
import { computed } from 'vue'
import { CalendarDays, CalendarRange, ChevronDown, ChevronLeft, ChevronRight, Columns3, GraduationCap, Grid3X3, MapPin, Square } from 'lucide-vue-next'
import MultiSelect from './MultiSelect.vue'
import { localCalendarDate, stepCalendarDate } from '../lib/calendarDate.js'
import { adminPrimary } from '../lib/adminBrand.js'
import { contrastText } from '../lib/siteDesign.js'

const props = defineProps({
  weekDates: { type: Array, required: true },
  venueOptions: { type: Array, required: true },
  memberships: { type: Array, required: true },
  membershipOnly: Boolean,
})
const date = defineModel('date', { type: String, required: true })
const view = defineModel('view', { type: String, required: true })
const venues = defineModel('venues', { type: Array, required: true })
const program = defineModel('program', { type: String, required: true })
const modes = [
  { id: 'day', label: 'Day', icon: Square },
  { id: 'week', label: 'Week', icon: Columns3 },
  { id: 'month', label: 'Month', icon: Grid3X3 },
]
const showVenues = computed(() => props.venueOptions.length > 1 || venues.value.length > 0)
const day = computed(() => new Date(date.value + 'T12:00:00'))
const title = computed(() => {
  if (view.value === 'week') {
    const start = new Date(props.weekDates[0] + 'T12:00:00')
    const end = new Date(props.weekDates.at(-1) + 'T12:00:00')
    const range = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' }).formatRange(start, end)
    const years = [...new Set([start.getFullYear(), end.getFullYear()])].join(' – ')
    return [range, years]
  }
  if (view.value === 'month') {
    return [day.value.toLocaleDateString('en-US', { month: 'long' }), day.value.getFullYear()]
  }
  return [
    day.value.toLocaleDateString('en-US', { weekday: 'long' }),
    day.value.toLocaleDateString('en-US', { month: 'long', year: 'numeric' }),
  ]
})

function openPicker(event) {
  if (event.currentTarget.showPicker) {
    event.preventDefault()
    event.currentTarget.showPicker()
  }
}
</script>

<template>
  <div class="cal-toolbar" :class="{ 'with-program': membershipOnly }" role="group" aria-label="Calendar controls">
    <div class="date-nav">
      <label class="date-picker" title="Jump to a date" aria-live="polite" aria-atomic="true">
        <span v-if="view === 'day'" class="date-leaf">{{ day.getDate() }}</span>
        <span v-else class="range-icon" aria-hidden="true">
          <component :is="view === 'week' ? CalendarRange : CalendarDays" :size="22" />
        </span>
        <span class="date-copy">
          <strong>{{ title[0] }} <ChevronDown :size="15" aria-hidden="true" /></strong>
          <span>{{ title[1] }}</span>
        </span>
        <input class="date-picker-input" type="date" aria-label="Calendar date" :value="date"
          @change="date = $event.target.value || localCalendarDate()"
          @keydown.enter="openPicker" @keydown.space="openPicker" />
      </label>
      <div class="date-step">
        <button type="button" :aria-label="'Previous ' + view" @click="date = stepCalendarDate(date, view, -1)">
          <ChevronLeft :size="18" />
        </button>
        <button type="button" :aria-label="'Next ' + view" @click="date = stepCalendarDate(date, view, 1)">
          <ChevronRight :size="18" />
        </button>
      </div>
      <button type="button" class="today" @click="date = localCalendarDate()">Today</button>
    </div>

    <div v-if="membershipOnly || showVenues" class="cal-filters">
      <label v-if="membershipOnly" class="filter">
        <GraduationCap class="filter-icon" :size="16" aria-hidden="true" />
        <select v-model="program" class="cal-membership-filter" aria-label="Membership">
          <option value="">All memberships</option>
          <option v-for="p in memberships" :key="p.id" :value="String(p.id)">{{ p.name }} · {{ p.venue_name || 'Unassigned venue' }}</option>
        </select>
      </label>
      <div v-if="showVenues" class="filter">
        <MapPin class="filter-icon" :size="16" aria-hidden="true" />
        <MultiSelect v-model="venues" placeholder="All venues" :max-display="1" :options="venueOptions" class="cal-venue-filter" />
      </div>
    </div>

    <div class="view-toggle" role="group" aria-label="Calendar view" :style="{ '--active-label': contrastText(adminPrimary) }">
      <button type="button" v-for="mode in modes" :key="mode.id" :aria-pressed="view === mode.id"
        :class="{ active: view === mode.id }" @click="view = mode.id">
        <component :is="mode.icon" :size="15" aria-hidden="true" />{{ mode.label }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.cal-toolbar {
  --control: 40px;
  display: flex; align-items: center; gap: 16px;
  padding: 16px 20px; border-bottom: 1px solid var(--border);
  font-size: 13px; color: var(--text);
}
.date-nav, .date-picker, .date-step, .view-toggle, .cal-filters, .date-copy strong {
  display: flex; align-items: center;
}
.date-nav { gap: 10px; margin-inline-end: auto; }
.date-picker {
  position: relative; gap: 12px; min-inline-size: 182px;
  border-radius: 9px; cursor: pointer;
}
.date-picker:focus-within { outline: 2px solid var(--primary-ink); outline-offset: 4px; }
.date-picker input.date-picker-input {
  position: absolute; inset: 0; width: 100%; height: 100%;
  opacity: 0; cursor: pointer; padding: 0; border: 0; font-size: 16px;
}
.date-picker-input::-webkit-calendar-picker-indicator {
  position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; cursor: pointer;
}
.date-leaf, .range-icon {
  display: grid; place-items: center; width: 42px; height: 43px; flex: none;
  border-radius: 10px; background: var(--primary-soft); color: var(--primary-ink);
}
.date-leaf {
  position: relative; padding-block-start: 9px; font-size: 21px; font-weight: 750;
  letter-spacing: -.04em; line-height: 1; font-variant-numeric: tabular-nums;
  background: linear-gradient(var(--primary) 11px, var(--primary-soft) 11px);
  box-shadow: inset 0 -1px 0 var(--primary-border);
}
.date-leaf::before, .date-leaf::after {
  content: ""; position: absolute; inset-block-start: -2px; width: 4px; height: 8px;
  background: var(--primary-dark); border-radius: 4px; box-shadow: 0 1px 0 #ffffff80;
}
.date-leaf::before { left: 10px; }
.date-leaf::after { right: 10px; }
.date-copy { display: grid; gap: 2px; color: var(--text-muted); font-size: 12.5px; line-height: 1.35; }
.date-copy strong { gap: 6px; color: var(--text); font-size: 17px; letter-spacing: -.025em; }
.date-picker:hover strong, .date-copy svg, .filter-icon { color: var(--primary-ink); }
.date-step { border: 1px solid var(--border); border-radius: 10px; }
.date-step button, .today, .view-toggle button {
  display: inline-flex; justify-content: center; align-items: center; gap: 7px;
  color: var(--text-secondary); font: inherit; font-weight: 600; border-radius: 8px;
}
.date-step button { height: calc(var(--control) - 2px); width: 38px; }
.date-step button + button { border-inline-start: 1px solid var(--border); border-start-start-radius: 0; border-end-start-radius: 0; }
.date-step:dir(rtl) svg { transform: scaleX(-1); }
.today { height: var(--control); padding: 0 15px; color: var(--primary-ink); background: var(--primary-soft); }
.today:hover { box-shadow: inset 0 0 0 1px var(--primary-border); }
.date-step button:hover, .view-toggle button:not(.active):hover { background: var(--surface-hover); color: var(--primary-ink); }
.cal-filters { gap: 10px; min-width: 0; flex: 0 1 215px; }
.with-program .cal-filters { flex-basis: 420px; }
.filter { flex: 1; min-width: 0; position: relative; }
.filter-icon {
  position: absolute; z-index: 1; inset-inline-start: 12px; top: 50%;
  transform: translateY(-50%); pointer-events: none;
}
.filter :deep(.ms-trigger), .cal-membership-filter {
  width: 100%; min-width: 0; height: var(--control); min-height: var(--control);
  padding-inline-start: 36px; border-radius: 9px; font-size: 13px; font-weight: 550;
  text-overflow: ellipsis; color: var(--text);
}
.view-toggle {
  background: var(--bg); padding: 3px; gap: 2px; border: 1px solid var(--border); border-radius: 11px;
}
.view-toggle button { height: calc(var(--control) - 8px); padding: 0 14px; }
.view-toggle button.active { color: var(--active-label); background: var(--primary); box-shadow: var(--shadow-sm); }
@container calendar (max-width: 1020px) {
  .cal-toolbar { padding: 14px 16px; gap: 12px; }
  .view-toggle button { padding: 0 10px; }
  .date-picker { min-inline-size: 168px; }
  .with-program { flex-wrap: wrap; }
  .with-program .cal-filters { order: 1; flex: 1 0 100%; }
}
@container calendar (max-width: 835px) {
  .cal-toolbar { flex-wrap: wrap; --control: 44px; }
  .date-nav { width: 100%; }
  .date-picker { margin-inline-end: auto; }
  .cal-filters { flex: 1; }
  .view-toggle { flex: 1; }
  .view-toggle button { flex: 1; }
  .date-step button { width: 42px; }
}
@container calendar (max-width: 565px) {
  .cal-toolbar { padding: 12px; gap: 12px 8px; }
  .date-nav { gap: 7px; }
  .date-picker { gap: 9px; min-inline-size: 0; }
  .date-copy strong { font-size: 15px; gap: 3px; }
  .date-copy { font-size: 12px; }
  .today { padding-inline: 11px; }
  .view-toggle { flex: 0 0 auto; }
  .with-program .view-toggle, .date-nav + .view-toggle { flex: 1; }
  .view-toggle button { padding: 0 9px; font-size: 12px; }
  .view-toggle svg { display: none; }
  .filter-icon { inset-inline-start: 9px; }
  .filter :deep(.ms-trigger), .cal-membership-filter {
    padding-inline-start: 29px; padding-inline-end: 7px; gap: 3px; font-size: 12px;
  }
}
@container calendar (max-width: 355px) {
  .cal-toolbar { padding-inline: 9px; }
  .date-leaf, .range-icon { width: 34px; height: 38px; font-size: 18px; }
  .date-leaf::before { left: 7px; }
  .date-leaf::after { right: 7px; }
  .date-picker { gap: 6px; }
  .date-step button { width: 35px; }
  .today { padding-inline: 8px; font-size: 12px; }
  .date-copy { font-size: 11px; }
  .date-copy strong { font-size: 13px; }
  .view-toggle button { padding-inline: 7px; }
}
@container calendar (max-width: 304px) {
  .filter-icon { display: none; }
  .filter :deep(.ms-trigger), .cal-membership-filter { padding-inline-start: 6px; }
  .date-nav { gap: 4px; }
  .date-copy strong svg { display: none; }
}
</style>
