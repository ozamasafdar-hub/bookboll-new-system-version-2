<script setup>
import { computed, nextTick, ref } from 'vue'
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import { calendarMonth, localCalendarDate } from '../lib/calendarDate.js'

const props = defineProps({ initialDate: { type: String, required: true } })
const dates = defineModel({ type: Array, required: true })
const pickingRange = defineModel('pickingRange', { type: Boolean, required: true })
const cursor = ref(props.initialDate)
const rangeStart = ref('')
const rangeError = ref('')
const grid = ref(null)
const today = localCalendarDate()
const weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
const parse = iso => new Date(iso + 'T12:00:00')
const fullDate = iso => parse(iso).toLocaleDateString('en-US', { dateStyle: 'full' })
const current = computed(() => parse(cursor.value))
const month = computed(() => current.value.toLocaleDateString('en-US', { month: 'long', year: 'numeric' }))
const cells = computed(() => calendarMonth(current.value.getFullYear(), current.value.getMonth()))
const selected = computed(() => new Set(dates.value))
const monthWeekdays = computed(() => weekdays.map((_, index) =>
  cells.value.filter((cell, i) => cell.inMonth && i % 7 === index).map(cell => cell.date)))

function toggleDates(group) {
  const next = new Set(selected.value)
  const remove = group.every(date => next.has(date))
  for (const date of group) {
    if (remove) next.delete(date)
    else next.add(date)
  }
  dates.value = [...next].sort()
}
function toggleRange() {
  rangeStart.value = ''
  rangeError.value = ''
  pickingRange.value = !pickingRange.value
}
function selectDay(date) {
  cursor.value = date
  if (!pickingRange.value) {
    toggleDates([date])
    return
  }
  if (!rangeStart.value) {
    rangeStart.value = date
    return
  }
  const [first, last] = [rangeStart.value, date].sort()
  const next = new Set(selected.value)
  const day = parse(first)
  const end = parse(last)
  for (let count = 0; day <= end; count++, day.setDate(day.getDate() + 1)) {
    if (count === 366) {
      rangeError.value = 'Choose an end date within 366 days of the start.'
      return
    }
    next.add(localCalendarDate(day))
  }
  dates.value = [...next].sort()
  toggleRange()
}
function moveMonth(offset) {
  const day = current.value
  const last = new Date(day.getFullYear(), day.getMonth() + offset + 1, 0)
  cursor.value = localCalendarDate(new Date(last.getFullYear(), last.getMonth(), Math.min(last.getDate(), day.getDate())))
}
async function moveFocus(event, iso) {
  const day = parse(iso)
  const offsets = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -day.getDay(), End: 6 - day.getDay() }
  if (event.key === 'PageUp' || event.key === 'PageDown') {
    moveMonth(event.key === 'PageUp' ? -1 : 1)
  } else if (Object.hasOwn(offsets, event.key)) {
    day.setDate(day.getDate() + offsets[event.key])
    cursor.value = localCalendarDate(day)
  } else return
  event.preventDefault()
  await nextTick()
  grid.value?.querySelector('[tabindex="0"]')?.focus()
}
</script>

<template>
  <div class="date-picker" role="group" aria-label="Choose schedule dates">
    <div class="picker-head">
      <strong aria-live="polite">{{ month }}</strong>
      <div class="month-nav">
        <button type="button" aria-label="Previous month" @click="moveMonth(-1)"><ChevronLeft :size="17"/></button>
        <button type="button" aria-label="Next month" @click="moveMonth(1)"><ChevronRight :size="17"/></button>
      </div>
    </div>
    <div ref="grid" class="picker-grid">
      <button v-for="(name, index) in weekdays" :key="name" type="button" class="weekday"
        :aria-label="name + ' dates in ' + month" :title="'Select or clear all ' + name + 's in ' + month"
        :disabled="pickingRange" :aria-pressed="monthWeekdays[index].every(date => selected.has(date))"
        @click="toggleDates(monthWeekdays[index])">{{ name.slice(0, 3) }}</button>
      <template v-for="cell in cells" :key="cell.date">
        <button v-if="cell.inMonth" type="button" class="day" :class="{ anchor: rangeStart === cell.date }"
          :aria-label="fullDate(cell.date)" :aria-current="cell.date === today ? 'date' : undefined"
          :aria-pressed="selected.has(cell.date)" :tabindex="cursor === cell.date ? 0 : -1"
          @focus="cursor = cell.date" @keydown="moveFocus($event, cell.date)" @click="selectDay(cell.date)">
          {{ Number(cell.date.slice(-2)) }}
        </button>
        <span v-else aria-hidden="true"></span>
      </template>
    </div>
    <div class="picker-tools">
      <button type="button" :aria-pressed="pickingRange" @click="toggleRange">{{ pickingRange ? 'Cancel range' : 'Select a range' }}</button>
      <button v-if="dates.length && !pickingRange" type="button" @click="dates = []">Clear selection</button>
    </div>
    <p aria-live="polite">{{ rangeError || (pickingRange
      ? rangeStart ? 'From ' + fullDate(rangeStart) + '. Select the other end of the range.' : 'Select the first day of the range.'
      : 'Select individual dates, or a weekday heading to select that weekday for the month.') }}</p>
  </div>
</template>

<style scoped>
.date-picker { border:1px solid var(--border); border-radius:10px; padding:10px 12px; min-width:0; }
.picker-head,.month-nav,.picker-tools { display:flex; align-items:center; gap:6px; }
.picker-head,.picker-tools { justify-content:space-between; }
.picker-head strong { font-size:15px; }
.date-picker button { font:inherit; cursor:pointer; border:0; background:transparent; color:var(--text); border-radius:6px; }
.date-picker button:focus-visible { outline:2px solid var(--primary); outline-offset:1px; }
.month-nav button { display:grid; place-items:center; width:34px; height:34px; border:1px solid var(--border); }
.picker-grid { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:3px; margin:4px 0 8px; }
.picker-grid button { min-width:0; padding:0; font-variant-numeric:tabular-nums; }
.picker-grid .weekday { height:28px; color:var(--text-muted); font-size:12px; font-weight:600; }
.picker-grid .day { position:relative; min-height:34px; font-size:14px; }
.day[aria-current=date]::after { content:''; position:absolute; bottom:3px; left:calc(50% - 2px); width:4px; height:4px; border-radius:50%; background:currentColor; }
.date-picker button:hover:not(:disabled),.weekday[aria-pressed=true] { background:var(--primary-soft); color:var(--primary-ink); }
.picker-grid .day[aria-pressed=true] { background:var(--primary); color:white; font-weight:700; }
.picker-grid .day.anchor { outline:2px dashed var(--primary-ink); outline-offset:-2px; }
.picker-tools { border-top:1px solid var(--border); padding-top:5px; }
.picker-tools button { color:var(--primary-ink); font-size:12px; font-weight:600; min-height:32px; padding:3px 6px; }
.date-picker p { margin:3px 4px 1px; color:var(--text-muted); font-size:12px; line-height:1.45; }
@media(max-width:700px) {
  .date-picker { padding:8px; }
  .picker-grid .day,.month-nav button { min-height:40px; }
}
</style>
