<script setup>
import { computed, ref } from 'vue'
import { ChevronDown, Coffee, Trash2, Grid2X2, List, Copy, X as XIcon, Sun, Plus as PlusIcon, Pencil, TriangleAlert as AlertTriangle, CalendarClock, CalendarPlus } from 'lucide-vue-next'
import { fmt12, fmtRange12 } from '../lib/slots'
import { markDirty } from '../lib/unsavedGuard.js'
import { askConfirm } from '../lib/confirm.js'

const props = defineProps({
  modelValue: { type: Array, required: true },
  parentHours: { type: Array, default: () => [] },
  guided: Boolean,
  venue: Boolean,
  showInherit: { type: Boolean, default: false },
  slotDuration: { type: Number, default: 30 },
})
const emit = defineEmits(['update:modelValue', 'edit-location-schedule', 'create-special-day'])

const view = ref('hours')

const DAY_ORDER = [1, 2, 3, 4, 5, 6, 0]
const DAY_LABELS = { 0: 'Sunday', 1: 'Monday', 2: 'Tuesday', 3: 'Wednesday', 4: 'Thursday', 5: 'Friday', 6: 'Saturday' }
const DAY_SHORT  = { 0: 'SUN', 1: 'MON', 2: 'TUE', 3: 'WED', 4: 'THU', 5: 'FRI', 6: 'SAT' }

// Open/close time dropdowns: 15-minute increments so schedules can align to
// 15 / 30 / 45 / 60-minute slot boundaries.
const TIMES = Array.from({ length: 96 }, (_, i) => {
  const h = Math.floor(i / 4), m = (i % 4) * 15
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`
})

// ── Slots-grid granularity (paint open/closed at 15/30/60-min resolution) ─────
const GRID_STEPS = [
  { label: '1 hour', step: 60 },
  { label: '30 min', step: 30 },
  { label: '15 min', step: 15 },
]
const gridStep = ref(60)
const gridSlots = computed(() => TIMES.filter((_, i) => i * 15 % gridStep.value === 0))

// A coarser grid must never hide a break or a partially open venue.
const gridInterval = computed(() => {
  const boundaries = [...rows.value, ...props.parentHours].filter(r => r.is_open)
    .flatMap(r => normRow(r).periods.flatMap(p => [minutesOf(p.open_time), endMin(p.close_time)]))
  return GRID_STEPS.find(g => boundaries.every(m => m % g.step === 0))?.step || 15
})
function showGrid() {
  gridStep.value = gridInterval.value
  view.value = 'grid'
}

// ── helpers ──────────────────────────────────────────────────────────────────
function minutesOf(t) { const [h, m] = t.split(':').map(Number); return h * 60 + m }
// Close/END times: midnight means end-of-day, so '00:00' (or '24:00') = 1440.
// Without this, a 12:00 PM → 12:00 AM day computes as an empty window and the
// whole day reads closed.
function endMin(t) { const m = minutesOf(t); return m === 0 ? 24 * 60 : m }
function toStr(mins) {
  return `${String(Math.floor(mins / 60)).padStart(2, '0')}:${String(mins % 60).padStart(2, '0')}`
}
// Write-back for END times: 1440 round-trips to '00:00' so the value stays a
// valid option in the time dropdowns (shown as 12:00 AM).
function toEndStr(mins) { return mins >= 24 * 60 ? '00:00' : toStr(mins) }

/** Normalise a raw DB row (single open/close) into the periods model */
function normRow(r) {
  if (r && r.periods) return r
  const periods = (r && r.is_open) ? [{ open_time: r.open_time || '09:00', close_time: r.close_time || '23:00' }] : []
  return { ...r, periods }
}

// ── reactive rows ─────────────────────────────────────────────────────────────
const rows = computed(() => DAY_ORDER.map(i => {
  const raw = props.modelValue.find(r => r.day_of_week === i)
  if (raw) return normRow(raw)
  return { day_of_week: i, is_open: false, periods: [] }
}))

function parentFor(dayIndex) {
  const raw = props.parentHours.find(r => r.day_of_week === dayIndex)
  return raw ? normRow(raw) : null
}

// True only when the parent (location) actually has at least one open day configured.
const parentHasSchedule = computed(() =>
  props.parentHours.some(r => { const n = normRow(r); return n.is_open && n.periods?.length })
)

/** The day's own row. Listings keep their own hours — they are no longer synced to
 *  the location; the location only restricts which slots can be opened. */
function effectiveRow(dayIndex) {
  return rows.value.find(x => x.day_of_week === dayIndex) || null
}

// The editor starts with a compact readout of the entire week.
// Expanding a day is navigation only. All edits use the same period model as the grid.
const expandedDay = ref(null)
const openDays = computed(() => rows.value.filter(row => row.is_open).length)
const weekSummary = computed(() => {
  if (!openDays.value) return 'Closed all week'
  if (openDays.value === 7) return 'Open every day'
  return `Open ${openDays.value} ${openDays.value === 1 ? 'day' : 'days'} a week`
})
function fullDay(row) {
  return row.is_open && row.periods.length === 1 &&
    minutesOf(row.periods[0].open_time) === 0 && endMin(row.periods[0].close_time) === 1440
}

// A listing can offer fewer hours than its venue, never more. Keep the
// permitted windows separate so a booking cannot span a lunch break.
const allDay = [{ open_time:'00:00', close_time:'00:00' }]
function windows(day) {
  if (!props.showInherit) return allDay
  const parent = parentFor(day)
  return parent?.is_open ? parent.periods : []
}
function fits(periods, start, end) {
  return start < end && periods.some(p => minutesOf(p.open_time) <= start && end <= endMin(p.close_time))
}
function withinVenue(row) {
  return row.periods.every(p => fits(windows(row.day_of_week), minutesOf(p.open_time), endMin(p.close_time)))
}
function matchesVenue(row) {
  const allowed = windows(row.day_of_week)
  return allowed.length === row.periods.length && allowed.every((p, i) =>
    minutesOf(p.open_time) === minutesOf(row.periods[i].open_time) &&
    endMin(p.close_time) === endMin(row.periods[i].close_time))
}

function venueTimes(row, index, closing) {
  const current = row.periods[index]
  const previous = row.periods[index - 1]
  const next = row.periods[index + 1]
  const allowed = windows(row.day_of_week)
  const value = closing ? current.close_time : current.open_time
  const minute = closing ? endMin : minutesOf
  // Include non-quarter-hour venue boundaries and preserve existing imports.
  const boundary = allowed.map(p => closing ? p.close_time : p.open_time)
  const times = [...new Set([...TIMES, ...boundary])].filter(t => {
    const start = minutesOf(closing ? current.open_time : t)
    const end = endMin(closing ? t : current.close_time)
    return (!previous || start > endMin(previous.close_time)) &&
      (!next || end < minutesOf(next.open_time)) && fits(allowed, start, end)
  })
  const byMinute = new Map(times.map(t => [minute(t), t]))
  byMinute.set(minute(value), value)
  return [...byMinute.values()].sort((a,b) => minute(a) - minute(b))
}

// Prefer a later opening, then offer any earlier space left in the day.
// Leave a real gap from adjacent ranges, even for imported times.
function nextRange(row) {
  const periods = row.periods
  for (let index = periods.length; index >= 0; index--) {
    const after = index ? endMin(periods[index - 1].close_time) + 15 : 0
    const before = periods[index] ? minutesOf(periods[index].open_time) - 15 : 1440
    for (const p of windows(row.day_of_week)) {
      const start = Math.ceil(Math.max(after, minutesOf(p.open_time)) / 15) * 15
      const end = Math.min(start + 60, before, endMin(p.close_time))
      if (end - start >= 15) return { index, open_time:toStr(start), close_time:toEndStr(end) }
    }
  }
  return null
}
function addVenueRange(row) {
  const range = nextRange(row)
  if (!range) return
  const { index, open_time, close_time } = range
  updateDay(row.day_of_week, day => {
    day.periods.splice(index, 0, { open_time, close_time })
    return day
  })
}

// Split the longest opening. The gap can be adjusted with the adjacent selects.
function breakIndex(row) {
  let best = -1, longest = 0
  row.periods.forEach((p, i) => {
    const length = endMin(p.close_time) - minutesOf(p.open_time)
    if (length >= 60 && length > longest) { best = i; longest = length }
  })
  return best
}
function addBreak(row) {
  const index = breakIndex(row)
  if (index < 0) return
  updateDay(row.day_of_week, day => {
    const p = day.periods[index]
    const split = Math.floor((minutesOf(p.open_time) + endMin(p.close_time)) / 30) * 15
    day.periods.splice(index, 1, { ...p, close_time:toStr(split) }, { ...p, open_time:toStr(split + 15) })
    return day
  })
}
function breakLabel(row, index) {
  const gap = minutesOf(row.periods[index].open_time) - endMin(row.periods[index - 1].close_time)
  if (gap <= 0) return gap ? 'Overlapping hours' : 'Back to back'
  const hours = Math.floor(gap / 60), minutes = gap % 60
  return [hours && hours + 'h', minutes && minutes + ' min', 'break'].filter(Boolean).join(' ')
}

// ── mutations ─────────────────────────────────────────────────────────────────
function updateDay(dayIndex, fn) {
  // Grid cells and the 24h/Clone/Clear buttons mutate via clicks — no native
  // input/change event bubbles to the form root, so flag the edit here.
  markDirty()
  const next = rows.value.map(r =>
    r.day_of_week === dayIndex ? fn({ ...r, periods: r.periods.map(p => ({ ...p })) }) : r
  )
  emit('update:modelValue', next)
}

function toggleOpen(dayIndex, checked) {
  if (checked && !windows(dayIndex).length) { lockModal.value = true; return }
  expandedDay.value = checked ? dayIndex : null
  const defaults = props.showInherit ? windows(dayIndex) : [{ open_time:'09:00', close_time:'23:00' }]
  updateDay(dayIndex, row => ({
    ...row, is_open:checked, periods:checked ? defaults.map(p => ({ ...p })) : [],
  }))
}

function useAllHours(dayIndex) {
  const periods = windows(dayIndex).map(p => ({ ...p }))
  updateDay(dayIndex, row => ({ ...row, is_open:!!periods.length, periods }))
}

function removePeriod(dayIndex, index) {
  updateDay(dayIndex, row => {
    row.periods.splice(index, 1)
    return { ...row, is_open:!!row.periods.length }
  })
}

function updatePeriod(dayIndex, index, key, value) {
  updateDay(dayIndex, row => {
    row.periods[index][key] = value
    return row
  })
}

async function clone(dayIndex) {
  const src = effectiveRow(dayIndex)
  if (!src || !await askConfirm({
    title: `Copy ${DAY_LABELS[dayIndex]} to all days?`,
    message: props.showInherit
      ? 'This replaces the other six days. Only hours inside each day’s venue schedule will be copied. Days without matching hours will close.'
      : 'This replaces the hours for the other six days in this form. Changes apply when you save.',
    confirmText: 'Copy to all days', cancelText: 'Keep current hours', danger: false,
  })) return
  markDirty()
  emit('update:modelValue', rows.value.map(row => {
    if (row.day_of_week === dayIndex) return row
    const periods = []
    for (const p of src.periods) {
      for (const w of windows(row.day_of_week)) {
        const start = Math.max(minutesOf(w.open_time), minutesOf(p.open_time))
        const end = Math.min(endMin(w.close_time), endMin(p.close_time))
        if (start < end) periods.push({ open_time:toStr(start), close_time:toEndStr(end) })
      }
    }
    return { ...row, is_open:!!periods.length, periods }
  }))
}

// The grid only opens complete cells. A smaller interval or the day editor
// can be used for venue boundaries partway through a cell.
function slotIsOpen(dayIndex, slot) {
  const row = effectiveRow(dayIndex)
  const m = minutesOf(slot)
  return row.is_open && fits(row.periods, m, m + gridStep.value)
}
function slotLocked(dayIndex, slot) {
  const m = minutesOf(slot)
  return props.showInherit && !fits(windows(dayIndex), m, m + gridStep.value)
}
// Clicking a location-closed slot opens this explainer modal (with both fixes).
const lockModal = ref(false)
function requestEditLocation() { lockModal.value = false; emit('edit-location-schedule') }
function requestSpecialDay()   { lockModal.value = false; emit('create-special-day') }

function toggleSlot(dayIndex, slot) {
  // Can't open a listing while its location is closed — explain the two ways to
  // fix it (location schedule / special day) instead of toggling the slot.
  if (slotLocked(dayIndex, slot)) { lockModal.value = true; return }

  const m      = minutesOf(slot)
  const slotEnd = m + gridStep.value
  const wasOpen = slotIsOpen(dayIndex, slot)

  updateDay(dayIndex, row => {
    const periods = row.periods

    if (wasOpen) {
      // Remove this window from periods
      const next = []
      for (const p of periods) {
        const pS = minutesOf(p.open_time), pE = endMin(p.close_time)
        if (m >= pE || slotEnd <= pS)              next.push(p)
        else if (m <= pS && slotEnd >= pE)         { /* fully removed */ }
        else if (m <= pS)                          next.push({ open_time: toStr(slotEnd), close_time: p.close_time })
        else if (slotEnd >= pE)                    next.push({ open_time: p.open_time, close_time: toStr(m) })
        else { next.push({ open_time: p.open_time, close_time: toStr(m) }); next.push({ open_time: toStr(slotEnd), close_time: p.close_time }) }
      }
      const clean = next.filter(p => endMin(p.close_time) > minutesOf(p.open_time))
      return { ...row, is_open: clean.length > 0, periods: clean }
    } else {
      // Add slot and merge adjacent periods
      const all = [...periods, { open_time: toStr(m), close_time: toEndStr(slotEnd) }]
      all.sort((a, b) => minutesOf(a.open_time) - minutesOf(b.open_time))
      const merged = []
      for (const p of all) {
        const prev = merged.at(-1)
        if (!prev || minutesOf(p.open_time) > endMin(prev.close_time) ||
            !fits(windows(dayIndex), minutesOf(prev.open_time), endMin(p.close_time))) {
          merged.push({ ...p })
        } else {
          prev.close_time = toEndStr(Math.max(endMin(prev.close_time), endMin(p.close_time)))
        }
      }
      return { ...row, is_open: true, periods: merged }
    }
  })
}

// ── display helpers ───────────────────────────────────────────────────────────
function dayTimesSummary(row) {
  const eff = effectiveRow(row.day_of_week)
  if (!eff || !eff.is_open || !eff.periods?.length) return 'Closed'
  if (eff.periods.length > 1) return `${eff.periods.length} time ranges`
  return fmtRange12(eff.periods[0].open_time, eff.periods[0].close_time)
}
</script>

<template>
  <div class="wh-shell" :class="{ 'wh-venue': venue }">
    <!-- Warn when this listing's location has no schedule yet -->
    <div v-if="showInherit && !parentHasSchedule" class="wh-no-parent">
      <AlertTriangle :size="15" />
      <div class="wh-np-body">
        <span>Set venue opening hours to choose booking times.</span>
        <button type="button" class="wh-lock-edit" @click="$emit('edit-location-schedule')"><Pencil :size="12" />Edit location schedule</button>
      </div>
    </div>

    <div class="vh-toolbar">
      <span class="vh-count" role="status"><CalendarClock :size="17" aria-hidden="true" />{{ weekSummary }}</span>
      <div class="vh-views" role="group" aria-label="Schedule view">
        <button type="button" :aria-pressed="view === 'hours'" @click="view = 'hours'">
          <List :size="16" aria-hidden="true" />By day
        </button>
        <button type="button" :aria-pressed="view === 'grid'" @click="showGrid">
          <Grid2X2 :size="15" aria-hidden="true" />Time grid
        </button>
      </div>
    </div>
    <div v-if="view === 'hours'" class="vh-week">
      <div v-for="row in rows" :key="row.day_of_week" class="vh-day"
        :class="{ expanded: row.is_open && expandedDay === row.day_of_week }">
        <div class="vh-top">
          <button type="button" class="vh-switch" role="switch" :aria-checked="!!row.is_open"
            :aria-label="`${DAY_LABELS[row.day_of_week]} open`"
            :disabled="!row.is_open && !windows(row.day_of_week).length"
            @click="toggleOpen(row.day_of_week, !row.is_open)">
            <span aria-hidden="true"></span>
          </button>
          <button type="button" class="vh-summary" :disabled="!row.is_open"
            :aria-expanded="row.is_open ? expandedDay === row.day_of_week : undefined"
            :aria-label="row.is_open ? `Edit ${DAY_LABELS[row.day_of_week]} hours` : undefined"
            :aria-description="fullDay(row) ? 'Open 24 hours' : dayTimesSummary(row)"
            @click="expandedDay = expandedDay === row.day_of_week ? null : row.day_of_week">
            <span class="vh-name">{{ DAY_LABELS[row.day_of_week] }}</span>
            <span v-if="!row.is_open" class="vh-closed">{{ !windows(row.day_of_week).length ? 'Venue closed' : 'Closed' }}</span>
            <span v-else-if="!withinVenue(row)" class="vh-warning">Check hours</span>
            <span v-else-if="fullDay(row)" class="vh-full">Open 24 hours</span>
            <span v-else-if="row.periods.length > 1" class="vh-count-ranges">{{ dayTimesSummary(row) }}</span>
            <span v-else class="vh-times">{{ dayTimesSummary(row) }}</span>
            <ChevronDown v-if="row.is_open" :size="17" aria-hidden="true" />
          </button>
        </div>
        <div v-if="row.is_open && expandedDay === row.day_of_week" class="vh-edit" :class="{ multi: row.periods.length > 1 }">
          <div v-if="row.periods.length" class="vh-labels" aria-hidden="true">
            <span>Opens</span><span>Closes</span>
          </div>
          <template v-for="(period, index) in row.periods" :key="index">
            <div v-if="index" class="vh-break"><Coffee :size="14" aria-hidden="true" />{{ breakLabel(row, index) }}</div>
            <div class="vh-period">
              <select :aria-label="`${DAY_LABELS[row.day_of_week]} opening time ${index + 1}`" :value="period.open_time"
                @change="updatePeriod(row.day_of_week, index, 'open_time', $event.target.value)">
                <option v-for="value in venueTimes(row,index,false)" :key="value" :value="value">{{ fmt12(value) }}</option>
              </select>
              <select :aria-label="`${DAY_LABELS[row.day_of_week]} closing time ${index + 1}`" :value="period.close_time"
                @change="updatePeriod(row.day_of_week, index, 'close_time', $event.target.value)">
                <option v-for="value in venueTimes(row,index,true)" :key="value" :value="value">{{ endMin(value) === 1440 ? 'Midnight' : fmt12(value) }}</option>
              </select>
              <button v-if="row.periods.length > 1" type="button" class="vh-remove"
                :aria-label="`Remove ${DAY_LABELS[row.day_of_week]} time range ${index + 1}`"
                @click="removePeriod(row.day_of_week, index)"><Trash2 :size="16" /></button>
            </div>
          </template>
          <div class="vh-actions">
            <button v-if="withinVenue(row) && breakIndex(row) >= 0" type="button" class="vh-add" @click="addBreak(row)">
              <Coffee :size="16" aria-hidden="true" />Add a break
            </button>
            <button v-if="withinVenue(row) && nextRange(row)" type="button" class="vh-more" @click="addVenueRange(row)">
              <PlusIcon :size="16" aria-hidden="true" />Add hours
            </button>
            <button v-if="!matchesVenue(row)" type="button" class="vh-all-day" @click="useAllHours(row.day_of_week)">
              <Sun :size="16" aria-hidden="true" />{{ showInherit ? 'Use venue hours' : 'Open 24 hours' }}
            </button>
            <button v-if="withinVenue(row)" type="button" class="vh-copy" :aria-label="`Copy ${DAY_LABELS[row.day_of_week]} to all days`" @click="clone(row.day_of_week)">
              <Copy :size="16" aria-hidden="true" />Copy to all
            </button>
          </div>
        </div>
      </div>
    </div>

    <template v-else>
      <div class="grid-step-bar">
        <span>Time interval</span>
        <div class="vh-views" role="group" aria-label="Time interval">
          <button v-for="g in GRID_STEPS" :key="g.step" type="button"
            :disabled="g.step > gridInterval" :title="g.step > gridInterval ? 'Use a smaller interval to keep split hours visible' : undefined"
            :aria-pressed="gridStep === g.step" @click="gridStep = g.step">{{ g.label }}</button>
        </div>
      </div>
      <div class="grid-scroll-wrap">
        <div class="grid-head">
          <div class="grid-corner" />
          <span v-for="r in rows" :key="r.day_of_week" :title="dayTimesSummary(r)">{{ DAY_SHORT[r.day_of_week] }}</span>
        </div>
        <div v-for="slot in gridSlots" :key="slot" class="slot-row">
          <div class="time-label">{{ fmt12(slot) }}</div>
          <button v-for="r in rows" :key="r.day_of_week" type="button" class="slot-cell"
            :aria-label="`${DAY_LABELS[r.day_of_week]} ${fmt12(slot)}${slotLocked(r.day_of_week, slot) ? ', venue closed' : ''}`"
            :aria-pressed="slotIsOpen(r.day_of_week, slot) && !slotLocked(r.day_of_week, slot)"
            :class="{ locked: slotLocked(r.day_of_week, slot) }"
            :title="slotLocked(r.day_of_week, slot) ? 'Outside venue hours' : `${DAY_LABELS[r.day_of_week]} ${fmt12(slot)}`"
            @click="toggleSlot(r.day_of_week, slot)"
          />
        </div>
      </div>
      <div class="grid-legend">
        <span><i class="dot open"></i>Open</span>
        <span><i class="dot avail"></i>{{ showInherit ? 'Available' : 'Closed' }}</span>
        <span v-if="showInherit"><i class="dot locked"></i>Venue closed</span>
      </div>
    </template>

    <!-- Location-closed slot → explain the two ways to make it bookable -->
    <Teleport to="body">
    <div v-if="lockModal" class="wh-modal-backdrop" @click.self="lockModal = false">
      <div class="wh-modal" v-dialog="() => lockModal = false" role="dialog" aria-modal="true">
        <button type="button" class="wh-modal-x" @click="lockModal = false" aria-label="Close"><XIcon :size="18" /></button>
        <div class="wh-modal-ic"><CalendarClock :size="24" /></div>
        <h3 class="wh-modal-title">That time is outside the location's hours</h3>
        <p v-if="guided" class="wh-modal-text">Extend the venue’s opening hours to offer this time.</p>
        <p v-else class="wh-modal-text">A listing can only take bookings while its location is open. To use this time, either extend the location's weekly schedule, or add a one-off Special Day for a specific date.</p>
        <div class="wh-modal-actions">
          <button type="button" class="wh-modal-btn primary" @click="requestEditLocation"><Pencil :size="15" />Edit location schedule</button>
          <button v-if="!guided" type="button" class="wh-modal-btn" @click="requestSpecialDay"><CalendarPlus :size="15" />Add a Special Day</button>
        </div>
      </div>
    </div>
    </Teleport>
  </div>
</template>

<style scoped>
.wh-shell { display: flex; flex-direction: column; gap: 14px; }
.wh-no-parent { display: flex; align-items: flex-start; gap: 8px; padding: 10px 12px; background: var(--warning-bg, #fff7ed); border: 1px solid var(--warning-border, #fed7aa); border-radius: 9px; font-size: 12.5px; color: var(--warning-ink, #9a3412); line-height: 1.5; }
.wh-no-parent svg { flex-shrink: 0; margin-top: 1px; }
.wh-np-body { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }

/* "Edit location schedule" button on the no-parent banner */
.wh-lock-edit { display: inline-flex; align-items: center; gap: 5px; padding: 5px 11px; font-size: 12px; font-weight: 600; border: 1px solid var(--primary); color: var(--primary-ink); background: var(--primary-soft, #f0fdfa); border-radius: 7px; white-space: nowrap; cursor: pointer; }
.wh-lock-edit:hover { background: var(--primary); color: #fff; }

/* Location-closed slot explainer modal */
.wh-modal-backdrop { position: fixed; inset: 0; z-index: 5000; background: rgba(15, 23, 42, .5); display: flex; align-items: center; justify-content: center; padding: 20px; }
.wh-modal { position: relative; width: 100%; max-width: 420px; background: var(--surface, #ffffff); border-radius: 16px; padding: 26px 24px 22px; box-shadow: 0 24px 60px rgba(0, 0, 0, .28); text-align: center; }
.wh-modal-x { position: absolute; top: 12px; right: 12px; display: inline-flex; padding: 5px; border-radius: 7px; color: var(--text-muted); background: none; border: none; cursor: pointer; }
.wh-modal-x:hover { background: var(--bg, #f1f5f9); color: var(--text); }
.wh-modal-ic { width: 52px; height: 52px; border-radius: 14px; background: var(--primary-soft, #f0fdfa); color: var(--primary-ink); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 14px; }
.wh-modal-title { font-size: 17px; font-weight: 700; margin: 0 0 8px; color: var(--text); }
.wh-modal-text { font-size: 13.5px; line-height: 1.55; color: var(--text-muted); margin: 0 0 20px; }
.wh-modal-actions { display: flex; flex-direction: column; gap: 9px; }
.wh-modal-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 11px 16px; font-size: 13.5px; font-weight: 600; border-radius: 10px; border: 1px solid var(--border); background: var(--surface, #ffffff); color: var(--text); cursor: pointer; transition: all .15s; }
.wh-modal-btn:hover { background: var(--surface-hover, #f8fafc); border-color: var(--border-strong, #cbd5e1); }
.wh-modal-btn.primary { background: var(--primary); border-color: var(--primary); color: #fff; }
.wh-modal-btn.primary:hover { background: var(--primary-dark, #0d9488); }

/* Time runs down the page. All seven days stay together at any interval. */
.wh-shell { container-type:inline-size; min-width:0 }
.grid-step-bar, .grid-legend, .grid-legend span { display:flex; align-items:center; gap:8px }
.grid-step-bar, .grid-legend { flex-wrap:wrap; font-size:13px; color:var(--text-secondary) }
.grid-step-bar { justify-content:space-between; font-weight:550 }
.grid-scroll-wrap {
  overflow:auto; max-height:min(54dvh, 480px); border-radius:14px;
  border:1px solid var(--border); background:var(--surface);
}
.grid-head, .slot-row { display:grid; grid-template-columns:70px repeat(7, minmax(32px,1fr)); min-width:294px }
.grid-head {
  position:sticky; top:0; z-index:2; text-align:center; background:var(--bg-subtle);
  font-size:12px; font-weight:650; color:var(--text-secondary);
}
.grid-head span { padding-block:12px }
.time-label, .grid-corner { position:sticky; inset-inline-start:0; background:var(--bg-subtle) }
.time-label {
  display:flex; align-items:center; justify-content:flex-end; padding-inline:5px;
  font-size:12px; font-variant-numeric:tabular-nums; color:var(--text-secondary); white-space:nowrap;
}
.slot-cell {
  min-height:36px; border:0; border-inline-start:1px solid var(--border);
  border-block-start:1px solid var(--border); background:var(--surface);
  border-radius:0; padding:0; cursor:pointer;
}
.slot-cell[aria-pressed=true], .dot.open { background:var(--primary) }
.slot-cell[aria-pressed=true] { border-color:#ffffff4d }
.slot-cell.locked, .dot.locked {
  background:repeating-linear-gradient(45deg, transparent 0 4px, var(--border) 4px 6px) var(--bg-subtle);
}
.slot-cell:hover { box-shadow:inset 0 0 0 2px var(--primary-ink) }
.grid-legend { gap:8px 16px }
.dot { width:12px; height:12px; border-radius:3px }
.dot.avail { background:var(--surface); border:1px solid var(--border-strong) }
.wh-modal { max-height:calc(100dvh - 32px); overflow-y:auto }
.wh-modal-x { min-width:44px; min-height:44px }

/* Venue opening hours and booking availability share one day editor. */
.vh-toolbar, .vh-views, .vh-views button, .vh-count, .vh-top, .vh-actions, .vh-actions button {
  display:flex; align-items:center; gap:8px;
}
.vh-toolbar { justify-content:space-between; flex-wrap:wrap }
.vh-count { color:var(--text-secondary); font-size:14px; font-weight:550 }
.vh-count svg { color:var(--primary-ink) }
.vh-views { background:var(--bg-subtle); border-radius:12px; padding:4px; gap:2px }
.vh-views button {
  min-height:36px; padding:0 14px; border-radius:9px; color:var(--text-muted);
  font-size:13px; font-weight:600; justify-content:center;
}
.vh-views button[aria-pressed=true] { background:var(--surface); color:var(--primary-ink); box-shadow:var(--shadow-sm) }
.vh-views button:disabled { opacity:.55; cursor:not-allowed }
.vh-week { border:1px solid var(--border); border-radius:16px }
.vh-day:first-child { border-start-start-radius:15px; border-start-end-radius:15px }
.vh-day:last-child { border-end-start-radius:15px; border-end-end-radius:15px }
.vh-day + .vh-day { border-block-start:1px solid var(--border) }
.vh-day.expanded { background:var(--bg-subtle) }
.vh-top { gap:10px; padding-inline:14px 20px }
.vh-switch { width:44px; height:48px; padding:0; flex:none; display:grid; place-items:center }
.vh-switch span {
  width:36px; height:22px; padding:3px; border-radius:16px; display:flex;
  background:var(--text-light); align-items:center;
}
.vh-switch span::before { content:""; width:16px; height:16px; border-radius:50%; background:#fff; box-shadow:0 1px 2px #10234030 }
.vh-switch[aria-checked=true] span { background:var(--primary); justify-content:flex-end }
.vh-summary {
  flex:1; min-width:0; padding-block:9px; min-height:60px; display:grid; align-items:center;
  grid-template-columns:auto minmax(0,1fr) 17px; gap:14px; font-size:14px; text-align:end;
  color:var(--text-secondary); font-variant-numeric:tabular-nums;
}
.vh-summary:disabled { opacity:1; cursor:default }
.vh-name { color:var(--text); font-weight:600; text-align:start }
.vh-full { color:var(--positive-ink); font-weight:550 }
.vh-closed { color:var(--text-muted) }
.vh-times { overflow-wrap:anywhere }
.vh-count-ranges { justify-self:end; color:var(--primary-ink); font-weight:600; font-size:13px }
.vh-warning { color:var(--warning-ink) }
.vh-switch:disabled { opacity:.55; cursor:not-allowed }
.vh-summary svg { color:var(--text-muted) }
.vh-summary[aria-expanded=true] svg { transform:rotate(180deg); color:var(--primary-ink) }
.vh-summary:enabled:hover .vh-name, .vh-summary[aria-expanded=true] .vh-name { color:var(--primary-ink) }
.vh-edit {
  --action-size:40px; display:grid; gap:8px; padding:0 18px 16px;
  --columns:repeat(2, minmax(0, 1fr)); --space:12px;
}
.vh-edit.multi { --columns:repeat(2, minmax(0, 1fr)) var(--action-size) }
.vh-labels, .vh-period { display:grid; grid-template-columns:var(--columns); gap:var(--space) }
.vh-labels { font-size:13px; color:var(--text-secondary); font-weight:600 }
.vh-period select {
  width:100%; min-width:0; height:44px; padding-inline:12px; border-radius:10px;
  background-color:var(--surface); color:var(--text); font-size:15px; font-weight:500;
  border:1px solid var(--border-strong); cursor:pointer; font-variant-numeric:tabular-nums;
}
.vh-break {
  display:flex; align-items:center; gap:6px; font-size:12px; font-weight:500;
  color:var(--text-secondary); margin-inline-end:calc(var(--action-size) + var(--space));
}
.vh-break::before, .vh-break::after { content:""; height:1px; flex:1; background:var(--border) }
.vh-break svg { color:var(--primary-ink) }
.vh-remove { display:grid; place-items:center; height:44px; color:var(--text-muted); border-radius:9px }
.vh-remove:hover { background:var(--danger-bg); color:var(--danger-ink) }
.vh-actions { flex-wrap:wrap; gap:6px; margin-block-start:6px }
.vh-actions button {
  justify-content:center; gap:5px; padding-inline:10px; min-height:38px;
  font-size:13px; font-weight:600; color:var(--primary-ink); border-radius:9px;
}
.vh-actions :is(.vh-add, .vh-more) { background:var(--surface); border:1px solid var(--border) }
.vh-actions button:hover { background:var(--primary-soft); border-color:var(--primary) }
.vh-copy { margin-inline-start:auto }
.wh-shell :is(button,select):focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px }
.wh-shell .slot-cell:focus-visible { outline-color:var(--text); outline-offset:-3px }
@container (max-width:560px) {
  .vh-top { padding-inline:9px 14px; gap:7px }
  .vh-edit { padding-inline:12px; --space:8px }
  .vh-period select { font-size:16px; padding-inline:8px }
  .vh-summary { gap:8px }
  .vh-actions { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)) }
  .vh-actions button { min-height:44px; padding-inline:3px; font-size:12.5px; margin:0 }
  .vh-views button { min-height:40px; padding-inline:10px }
  .vh-count { font-size:13px }
  .slot-cell { min-height:44px }
  .grid-head { font-size:10px }
}
@container (max-width:405px) {
  .vh-count, .grid-step-bar > span { display:none }
  .vh-views { width:100% }
  .vh-views button { flex:1; min-height:40px; white-space:nowrap }
  .vh-summary { min-height:59px; font-size:13px }
  .vh-name { font-size:14px }
  .vh-top { padding-inline:8px 12px; gap:6px }
  .vh-times { grid-column:1 / 3; text-align:start; font-size:13px }
  .vh-summary:has(.vh-times) svg { grid-column:3; grid-row:1 / 3; align-self:center }
  .vh-summary:has(.vh-times) { gap:4px 8px }
  .grid-legend { gap:6px 10px; font-size:12px }
}
@container (max-width:345px) {
  .vh-period select { padding-inline:4px; font-size:14px }
  .vh-top { gap:3px }
  .vh-edit { --action-size:32px; --space:5px; padding-inline:8px }
  .vh-actions button { font-size:12px }
}
</style>
