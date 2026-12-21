<script setup>
import { computed, ref } from 'vue'
import { ChevronDown, Grid2X2, List, Copy, X as XIcon, Sun, Plus as PlusIcon, Pencil, TriangleAlert as AlertTriangle, CalendarClock, CalendarPlus } from 'lucide-vue-next'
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
const colsPerHour = computed(() => Math.round(60 / gridStep.value)) // 1 | 2 | 4

// 24 hour rows; each has `colsPerHour` slot cells (e.g. :00,:15,:30,:45)
const hourGroups = computed(() =>
  Array.from({ length: 24 }, (_, h) => ({
    label: `${String(h).padStart(2, '0')}:00`,
    slots: Array.from({ length: colsPerHour.value }, (_, c) => {
      const mins = h * 60 + c * gridStep.value
      return `${String(Math.floor(mins / 60)).padStart(2, '0')}:${String(mins % 60).padStart(2, '0')}`
    }),
  }))
)
// Minute labels shown in the sub-header (e.g. :00 :15 :30 :45)
const subLabels = computed(() =>
  Array.from({ length: colsPerHour.value }, (_, c) => `:${String(c * gridStep.value).padStart(2, '0')}`)
)
// CSS column template shared by header / sub-header / body
const gridColsStyle = computed(() => ({
  gridTemplateColumns: `56px repeat(${7 * colsPerHour.value}, minmax(0, 1fr))`,
}))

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

// The venue editor starts with a compact readout of the entire week.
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

function venueTimes(row, index, closing) {
  const periods = row.periods
  const current = periods[index]
  const previous = periods[index - 1]
  const next = periods[index + 1]
  // End-of-day midnight is the last option. Preserve non-quarter-hour imports.
  const value = closing ? current.close_time : current.open_time
  const minute = closing ? endMin : minutesOf
  const lower = closing ? minutesOf(current.open_time) : previous ? endMin(previous.close_time) : -1
  const upper = closing ? next ? minutesOf(next.open_time) : 1441 : endMin(current.close_time)
  const times = TIMES.filter(t => minute(t) > lower && minute(t) < upper)
  if (!times.includes(value)) times.push(value)
  return times.sort((a,b) => minute(a) - minute(b))
}

// If the day already ends at midnight, split a long shift to make room
// for a break instead of appending a zero-length or overlapping period.
function nextRange(row) {
  const periods = row.periods
  const lastEnd = endMin(periods.at(-1).close_time)
  const start = Math.ceil(lastEnd / 15) * 15 + 15
  if (start < 1440) {
    return { index:periods.length, start, end:Math.min(start + 60, 1440) }
  }
  const index = periods.findLastIndex(p => endMin(p.close_time) - minutesOf(p.open_time) >= 60)
  if (index < 0) return null
  const p = periods[index]
  const mid = Math.floor((minutesOf(p.open_time) + endMin(p.close_time)) / 30) * 15
  return { index, start:mid, end:mid + 15 }
}
function addVenueRange(row) {
  const range = nextRange(row)
  if (!range) return
  updateDay(row.day_of_week, day => {
    const { index, start, end } = range
    const target = day.periods[index]
    if (target) {
      day.periods.splice(index, 1, { ...target, close_time:toStr(start) }, { ...target, open_time:toStr(end) })
    } else {
      day.periods.push({ open_time:toStr(start), close_time:toEndStr(end) })
    }
    return day
  })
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
  if (props.venue) expandedDay.value = checked ? dayIndex : null
  updateDay(dayIndex, r => ({
    ...r,
    is_open: checked,
    periods: checked ? (r.periods.length ? r.periods : [{ open_time: '09:00', close_time: '23:00' }]) : [],
  }))
}

function addPeriod(dayIndex) {
  updateDay(dayIndex, r => {
    const last = r.periods[r.periods.length - 1]
    const newStart = last ? Math.min(endMin(last.close_time) + 30, 23 * 60 + 30) : 9 * 60
    const newEnd   = Math.min(newStart + 60, 24 * 60 - 30)
    return { ...r, is_open: true, periods: [...r.periods, { open_time: toStr(newStart), close_time: toStr(newEnd) }] }
  })
}

function removePeriod(dayIndex, pIdx) {
  updateDay(dayIndex, r => {
    const periods = r.periods.filter((_, i) => i !== pIdx)
    return { ...r, is_open: periods.length > 0, periods }
  })
}

function updatePeriod(dayIndex, pIdx, key, value) {
  updateDay(dayIndex, r => ({
    ...r,
    periods: r.periods.map((p, i) => i === pIdx ? { ...p, [key]: value } : p),
  }))
}

async function clone(dayIndex) {
  const src = rows.value.find(r => r.day_of_week === dayIndex)
  if (!src) return
  if (!await askConfirm({
    title: `Copy ${DAY_LABELS[dayIndex]} to all days?`,
    message: 'This replaces the hours for the other six days in this form. Your venue or listing is updated only when you save.',
    confirmText: 'Copy to all days', cancelText: 'Keep current hours', danger: false,
  })) return
  markDirty()
  emit('update:modelValue', DAY_ORDER.map(i => ({
    ...src, day_of_week: i, periods: src.periods.map(p => ({ ...p })),
  })))
}

function setTwentyFour(dayIndex) {
  // close '00:00' = midnight at the END of the day → a true 24-hour window
  updateDay(dayIndex, r => ({ ...r, is_open: true, periods: [{ open_time: '00:00', close_time: '00:00' }] }))
}

function clearDay(dayIndex) {
  updateDay(dayIndex, r => ({ ...r, is_open: false, periods: [] }))
}

// ── grid helpers ──────────────────────────────────────────────────────────────
function slotIsOpen(dayIndex, slot) {
  const row = effectiveRow(dayIndex)
  if (!row || !row.is_open || !row.periods?.length) return false
  const m = minutesOf(slot)
  return row.periods.some(p => m >= minutesOf(p.open_time) && m < endMin(p.close_time))
}

// Is the LOCATION open at this slot? Only meaningful when the listing inherits a
// parent (location) schedule; with no parent context nothing is location-locked.
function slotLocationOpen(dayIndex, slot) {
  if (!props.showInherit) return true
  const p = parentFor(dayIndex)
  if (!p || !p.is_open || !p.periods?.length) return false
  const m = minutesOf(slot)
  return p.periods.some(per => m >= minutesOf(per.open_time) && m < endMin(per.close_time))
}
// A slot the listing can't use because its location is closed then.
function slotLocked(dayIndex, slot) {
  return props.showInherit && !slotLocationOpen(dayIndex, slot)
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
    let periods = row.periods.map(p => ({ ...p }))
    const base  = { ...row }

    if (wasOpen) {
      // Remove this 30-min window from periods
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
      return { ...base, is_open: clean.length > 0, periods: clean }
    } else {
      // Add slot and merge adjacent periods
      const all = [...periods, { open_time: toStr(m), close_time: toStr(slotEnd) }]
      all.sort((a, b) => minutesOf(a.open_time) - minutesOf(b.open_time))
      const merged = []
      for (const p of all) {
        if (!merged.length || minutesOf(p.open_time) > endMin(merged[merged.length - 1].close_time)) {
          merged.push({ ...p })
        } else {
          merged[merged.length - 1].close_time = toEndStr(Math.max(
            endMin(merged[merged.length - 1].close_time),
            endMin(p.close_time),
          ))
        }
      }
      return { ...base, is_open: true, periods: merged }
    }
  })
}

// ── display helpers ───────────────────────────────────────────────────────────
function dayTimesSummary(row) {
  const eff = effectiveRow(row.day_of_week)
  if (!eff || !eff.is_open || !eff.periods?.length) return 'Closed'
  if (eff.periods.length > 1) return `${eff.periods.length} periods`
  return fmtRange12(eff.periods[0].open_time, eff.periods[0].close_time)
}
</script>

<template>
  <div class="wh-shell" :class="{ 'wh-venue': venue }">
    <!-- Warn when this listing's location has no schedule yet -->
    <div v-if="showInherit && !parentHasSchedule" class="wh-no-parent">
      <AlertTriangle :size="15" />
      <div class="wh-np-body">
        <span>This location has no weekly schedule yet, so every time is locked. Set the location's opening hours first, then paint this listing's hours inside them.</span>
        <button type="button" class="wh-lock-edit" @click="$emit('edit-location-schedule')"><Pencil :size="12" />Edit location schedule</button>
      </div>
    </div>

    <div v-if="venue" class="vh-toolbar">
      <span class="vh-count" role="status"><CalendarClock :size="17" aria-hidden="true" />{{ weekSummary }}</span>
      <div class="vh-views" role="group" aria-label="Schedule view">
        <button type="button" :aria-pressed="view === 'hours'" @click="view = 'hours'">
          <List :size="16" aria-hidden="true" />By day
        </button>
        <button type="button" :aria-pressed="view === 'grid'" @click="view = 'grid'">
          <Grid2X2 :size="15" aria-hidden="true" />Time grid
        </button>
      </div>
    </div>
    <div v-else class="view-toggle">
      <button type="button" class="vt-btn" :class="{ active: view === 'hours' }" @click="view = 'hours'">Hours</button>
      <button type="button" class="vt-btn" :class="{ active: view === 'grid' }"  @click="view = 'grid'">Slots Grid</button>
    </div>

    <!-- ═══════════════════════════════  HOURS VIEW  ════════════════════════════ -->
    <div v-if="venue && view === 'hours'" class="vh-week">
      <div v-for="row in rows" :key="row.day_of_week" class="vh-day"
        :class="{ expanded: row.is_open && expandedDay === row.day_of_week }">
        <div class="vh-top">
          <button type="button" class="vh-switch" role="switch" :aria-checked="!!row.is_open"
            :aria-label="`${DAY_LABELS[row.day_of_week]} open`"
            @click="toggleOpen(row.day_of_week, !row.is_open)">
            <span aria-hidden="true"></span>
          </button>
          <button type="button" class="vh-summary" :disabled="!row.is_open"
            :aria-expanded="row.is_open ? expandedDay === row.day_of_week : undefined"
            :aria-label="row.is_open ? `Edit ${DAY_LABELS[row.day_of_week]} hours` : undefined"
            :aria-description="fullDay(row) ? 'Open 24 hours' : dayTimesSummary(row)"
            @click="expandedDay = expandedDay === row.day_of_week ? null : row.day_of_week">
            <span class="vh-name">{{ DAY_LABELS[row.day_of_week] }}</span>
            <span v-if="!row.is_open" class="vh-closed">Closed</span>
            <span v-else-if="fullDay(row)" class="vh-full">Open 24 hours</span>
            <span v-else class="vh-times">
              <span v-for="(period, i) in row.periods" :key="i">{{ fmtRange12(period.open_time, period.close_time) }}</span>
            </span>
            <ChevronDown v-if="row.is_open" :size="17" aria-hidden="true" />
          </button>
        </div>
        <div v-if="row.is_open && expandedDay === row.day_of_week" class="vh-edit">
          <div v-for="(period, index) in row.periods" :key="index" class="vh-period">
            <label>Opens
              <select :aria-label="`${DAY_LABELS[row.day_of_week]} opening time ${index + 1}`" :value="period.open_time"
                @change="updatePeriod(row.day_of_week, index, 'open_time', $event.target.value)">
                <option v-for="value in venueTimes(row,index,false)" :key="value" :value="value">{{ fmt12(value) }}</option>
              </select>
            </label>
            <label>Closes
              <select :aria-label="`${DAY_LABELS[row.day_of_week]} closing time ${index + 1}`" :value="period.close_time"
                @change="updatePeriod(row.day_of_week, index, 'close_time', $event.target.value)">
                <option v-for="value in venueTimes(row,index,true)" :key="value" :value="value">{{ endMin(value) === 1440 ? 'Midnight' : fmt12(value) }}</option>
              </select>
            </label>
            <button v-if="row.periods.length > 1" type="button" class="vh-remove"
              :aria-label="`Remove ${DAY_LABELS[row.day_of_week]} time range ${index + 1}`"
              @click="removePeriod(row.day_of_week, index)"><XIcon :size="16" /></button>
          </div>
          <div class="vh-actions">
            <button v-if="nextRange(row)" type="button" class="vh-add" @click="addVenueRange(row)">
              <PlusIcon :size="16" aria-hidden="true" />{{ nextRange(row).index === row.periods.length ? 'Add hours' : 'Add a break' }}
            </button>
            <button v-if="!fullDay(row)" type="button" class="vh-all-day" @click="setTwentyFour(row.day_of_week)">
              <Sun :size="16" aria-hidden="true" />Open 24 hours
            </button>
            <button type="button" class="vh-copy" :aria-label="`Copy ${DAY_LABELS[row.day_of_week]} to all days`" @click="clone(row.day_of_week)">
              <Copy :size="16" aria-hidden="true" />Copy to all
            </button>
          </div>
        </div>
      </div>
    </div>
    <div v-else-if="view === 'hours'" class="hours-list">
      <div v-for="r in rows" :key="r.day_of_week" class="hour-row" :class="{ closed: !effectiveRow(r.day_of_week)?.is_open }">

        <!-- Row head -->
        <div class="hour-row-head">
          <label class="day-check">
            <input type="checkbox"
              :checked="effectiveRow(r.day_of_week)?.is_open"
              @change="e => toggleOpen(r.day_of_week, e.target.checked)" />
            <span class="day-name">{{ DAY_LABELS[r.day_of_week] }}</span>
          </label>

          <div class="row-head-right">
            <div class="row-actions">
              <button type="button" class="mini-btn" :aria-label="`Open ${DAY_LABELS[r.day_of_week]} for 24 hours`" @click="setTwentyFour(r.day_of_week)"><Sun :size="12" />24h</button>
              <button type="button" class="mini-btn" :aria-label="`Copy ${DAY_LABELS[r.day_of_week]} to all days`" @click="clone(r.day_of_week)"><Copy :size="12" />Copy to all</button>
            </div>
          </div>
        </div>

        <!-- Open day → period editor -->
        <div v-if="effectiveRow(r.day_of_week)?.is_open" class="periods-list">
          <div v-for="(p, pIdx) in r.periods" :key="pIdx" class="period-row">
            <select :aria-label="`${DAY_LABELS[r.day_of_week]} opening time ${pIdx + 1}`" :value="p.open_time" @change="e => updatePeriod(r.day_of_week, pIdx, 'open_time', e.target.value)">
              <option v-for="t in TIMES" :key="t" :value="t">{{ fmt12(t) }}</option>
            </select>
            <span class="to">to</span>
            <select :aria-label="`${DAY_LABELS[r.day_of_week]} closing time ${pIdx + 1}`" :value="p.close_time" @change="e => updatePeriod(r.day_of_week, pIdx, 'close_time', e.target.value)">
              <option v-for="t in TIMES" :key="t" :value="t">{{ fmt12(t) }}</option>
            </select>
            <button v-if="r.periods.length > 1" type="button" class="period-remove" @click="removePeriod(r.day_of_week, pIdx)" title="Remove this period">
              <XIcon :size="13" />
            </button>
          </div>

          <!-- Adds another OPEN time range to the same day (the gap between two
               ranges acts as the break, e.g. 9 AM–12 PM and 4 PM–11 PM). -->
          <button type="button" class="add-period-btn" @click="addPeriod(r.day_of_week)" title="e.g. open 9 AM–12 PM and again 4 PM–11 PM">
            <PlusIcon :size="13" />Add another time range
          </button>
        </div>

        <div v-else class="closed-label">Closed</div>
      </div>
    </div>

    <!-- ═══════════════════════════════  GRID VIEW  ═════════════════════════════ -->
    <div v-else class="grid-scroll-wrap">
      <p class="grid-mobile-hint">Swipe across to see every day. Tap a cell to change its availability.</p>

      <!-- Grid resolution selector -->
      <div class="grid-step-bar">
        <span class="grid-step-label">Slot resolution</span>
        <div class="grid-step-toggle">
          <button v-for="g in GRID_STEPS" :key="g.step" type="button"
            :class="{ active: gridStep === g.step }" @click="gridStep = g.step">{{ g.label }}</button>
        </div>
      </div>

    <div class="grid-view" :style="{ minWidth: `${Math.max(900, 56 + 7 * colsPerHour * 44)}px` }">

      <!-- Day headers (each spans colsPerHour slot columns) -->
      <div class="grid-head" :style="gridColsStyle">
        <div class="grid-corner"></div>
        <!-- Kept intentionally light: just the on/off switch + day name. The exact hours are
             already visible in the grid itself, and the three per-day actions are icon-only,
             fading in on hover (tooltips carry the labels). -->
        <div v-for="r in rows" :key="r.day_of_week" class="grid-day-head" :style="{ gridColumn: `span ${colsPerHour}` }">
          <div class="day-toggle">
            <label class="switch">
              <input type="checkbox"
                :aria-label="`${DAY_LABELS[r.day_of_week]} open`"
                :checked="effectiveRow(r.day_of_week)?.is_open"
                @change="e => toggleOpen(r.day_of_week, e.target.checked)" />
              <span class="slider"></span>
            </label>
            <div class="day-short" :title="dayTimesSummary(r)">{{ DAY_SHORT[r.day_of_week] }}</div>
          </div>
          <div class="day-actions">
            <button type="button" class="tiny" @click="setTwentyFour(r.day_of_week)" title="Open 24 hours"><Sun :size="11" /></button>
            <button type="button" class="tiny" @click="clone(r.day_of_week)" title="Copy this day to all days"><Copy :size="11" /></button>
            <button type="button" class="tiny" @click="clearDay(r.day_of_week)" title="Clear this day"><XIcon :size="11" /></button>
          </div>
        </div>
      </div>

      <!-- Sub-header: minute labels (:00 :15 :30 :45 depending on resolution) -->
      <div class="grid-sub-head" :style="gridColsStyle">
        <div class="grid-corner-sm"></div>
        <template v-for="r in rows" :key="r.day_of_week">
          <div v-for="(lbl, ci) in subLabels" :key="r.day_of_week + lbl" class="sub-label" :class="{ 'sub-half': ci > 0 }">{{ lbl }}</div>
        </template>
      </div>

      <!-- Body: 24 hour rows × 7 days × colsPerHour cells -->
      <div class="grid-body">
        <div v-for="group in hourGroups" :key="group.label" class="slot-row" :style="gridColsStyle">
          <div class="time-label">{{ fmt12(group.label) }}</div>
          <template v-for="r in rows" :key="r.day_of_week">
            <button type="button"
              v-for="(slot, ci) in group.slots" :key="r.day_of_week + slot"
              class="slot-cell"
              :aria-label="`${DAY_LABELS[r.day_of_week]} ${fmt12(slot)}${slotLocked(r.day_of_week, slot) ? ', venue closed' : ''}`"
              :aria-pressed="slotIsOpen(r.day_of_week, slot) && !slotLocked(r.day_of_week, slot)"
              :class="{
                'slot-half': ci > 0,
                open:        slotIsOpen(r.day_of_week, slot),
                locked:      slotLocked(r.day_of_week, slot),
              }"
              :title="slotLocked(r.day_of_week, slot) ? 'Location is closed at this time — edit the location schedule to open it' : ''"
              @click="toggleSlot(r.day_of_week, slot)"
            ></button>
          </template>
        </div>
      </div>

      <div class="grid-legend">
        <span class="dot open"></span> Open
        <span class="dot avail"></span> {{ showInherit ? 'Available' : 'Closed' }}
        <template v-if="showInherit">
          <span class="dot locked"></span> Location closed
        </template>
        <span class="grid-hint">Click to toggle. Syncs with Hours view.</span>
      </div>
    </div><!-- end grid-view -->
    </div><!-- end grid-scroll-wrap -->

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
.view-toggle { align-self: flex-end; display: inline-flex; background: var(--bg, #f1f5f9); border-radius: 8px; padding: 3px; }
.vt-btn { padding: 6px 14px; font-size: 13px; font-weight: 500; border-radius: 6px; color: var(--text-muted); }
.vt-btn.active { background: var(--surface, #ffffff); color: var(--text); box-shadow: var(--shadow-sm); }

/* ── HOURS VIEW ─────────────────────────────────────────────────── */
.hours-list { display: flex; flex-direction: column; gap: 8px; }
.hour-row { background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; transition: box-shadow 0.15s; }
.hour-row:not(.closed):hover { box-shadow: 0 1px 6px rgba(0,0,0,.06); }
.hour-row.closed { background: var(--surface-hover, #f8fafc); }

.hour-row-head { display: flex; align-items: center; justify-content: space-between; padding: 11px 14px; gap: 10px; }
.row-head-right { display: flex; align-items: center; gap: 10px; }
.day-check { display: flex; align-items: center; gap: 10px; cursor: pointer; }
.day-check input { width: auto; accent-color: var(--primary); }
.day-name { font-weight: 600; font-size: 14px; }
.inherit-badge { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; color: var(--info-ink, #0369a1); background: var(--info-bg, #e0f2fe); border: 1px solid var(--info-border, #bae6fd); border-radius: 5px; padding: 2px 8px; }
.row-actions { display: flex; gap: 6px; }
.mini-btn { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; font-size: 12px; border: 1px solid var(--border); border-radius: 6px; background: var(--surface, #ffffff); color: var(--text); white-space: nowrap; }
.mini-btn:hover { background: var(--bg); }

.inherit-body { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 0 14px 12px; }
.inherit-hint { display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--info-ink, #0369a1); }
.inherit-hint strong { font-family: 'SF Mono', Monaco, monospace; font-size: 12px; }
.customize-btn { display: inline-flex; align-items: center; gap: 5px; padding: 5px 12px; font-size: 12px; font-weight: 500; border: 1px solid var(--primary); color: var(--primary-ink); border-radius: 7px; background: var(--primary-soft, #f0fdfa); }
.customize-btn:hover { background: var(--primary); color: #fff; }

.periods-list { padding: 0 14px 14px; display: flex; flex-direction: column; gap: 8px; }
.reset-inherit-row { display: flex; }
.reset-inherit-btn { font-size: 12px; color: var(--text-muted); text-decoration: underline; background: none; border: none; padding: 2px 0; cursor: pointer; }
.reset-inherit-btn:hover { color: var(--primary-ink); }

.period-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.period-row select { width: 100px; padding: 7px 10px; font-size: 13px; }
.to { color: var(--text-muted); font-size: 13px; flex-shrink: 0; }
.period-remove { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 6px; background: var(--danger-bg, #fef2f2); color: var(--danger-ink, #dc2626); border: 1px solid var(--danger-border, #fecaca); flex-shrink: 0; }
.period-remove:hover { background: var(--danger-bg, #fee2e2); }
.add-period-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; font-size: 12px; border: 1px dashed var(--border); border-radius: 6px; color: var(--primary-ink); background: transparent; align-self: flex-start; margin-top: 2px; }
.add-period-btn:hover { background: var(--primary-soft, #f0fdfa); border-color: var(--primary); }
.closed-label { padding: 8px 14px 12px; font-size: 13px; color: var(--text-muted); font-style: italic; }

/* ── GRID VIEW ──────────────────────────────────────────────────── */
.grid-scroll-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 10px; }
.grid-view { border: 1px solid var(--border); border-radius: 10px; background: var(--surface, #ffffff); overflow: hidden; min-width: 760px; }

/* Resolution selector */
.grid-step-bar { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.grid-step-label { font-size: 12px; font-weight: 600; color: var(--text-muted); }
.grid-step-toggle { display: inline-flex; background: var(--bg, #f1f5f9); border-radius: 8px; padding: 3px; }
.grid-step-toggle button { padding: 5px 12px; border-radius: 6px; font-size: 12.5px; font-weight: 500; color: var(--text-muted); border: none; background: none; cursor: pointer; }
.grid-step-toggle button.active { background: var(--surface, #ffffff); color: var(--primary-ink); box-shadow: var(--shadow-sm); }

/* Header + sub-header + body share a column template (set inline per resolution) */
.grid-head, .grid-sub-head, .slot-row {
  display: grid;
  grid-template-columns: 56px repeat(14, minmax(0, 1fr));
}

.grid-head { border-bottom: 1px solid var(--border); }
.grid-corner { background: var(--surface-hover, #fafafa); border-right: 1px solid var(--border); }
.grid-day-head {
  grid-column: span 2;
  padding: 9px 6px;
  border-left: 2px solid var(--border);
  display: flex; flex-direction: column; gap: 6px; align-items: center; text-align: center;
  background: var(--surface, #ffffff);
}
.day-toggle { display: flex; align-items: center; gap: 6px; }
.day-short { font-size: 11.5px; font-weight: 800; letter-spacing: .06em; color: var(--primary-ink); }
.day-actions { display: flex; gap: 2px; justify-content: center; opacity: .35; transition: opacity .12s; }
.grid-day-head:hover .day-actions { opacity: 1; }
.tiny { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 18px; border-radius: 4px; background: transparent; color: var(--text-muted); }
.tiny:hover { background: var(--bg); color: var(--text); }

.switch { position: relative; width: 28px; height: 16px; flex-shrink: 0; }
.switch input { opacity: 0; width: 0; height: 0; }
.switch .slider { position: absolute; inset: 0; background: #cbd5e1; border-radius: 999px; transition: .2s; cursor: pointer; }
.switch .slider::before { content: ''; position: absolute; width: 12px; height: 12px; top: 2px; left: 2px; background: #fff; border-radius: 50%; transition: .2s; }
.switch input:checked + .slider { background: var(--primary); }
.switch input:checked + .slider::before { transform: translateX(12px); }

/* Sub-header */
.grid-sub-head { border-bottom: 1px solid var(--border); background: var(--surface-hover, #fafafa); }
.grid-corner-sm { border-right: 1px solid var(--border); background: var(--surface-hover, #fafafa); }
.sub-label { padding: 3px 0; font-size: 9px; font-weight: 600; color: var(--text-muted); text-align: center; letter-spacing: .04em; border-left: 2px solid var(--border); }
.sub-half { border-left: 1px dashed var(--border-strong, #d1d5db); }

/* Body */
.grid-body { max-height: 440px; overflow-y: auto; }
.slot-row { border-bottom: 1px solid var(--border); }
.slot-row:last-child { border-bottom: none; }
.time-label {
  padding: 0 6px; font-size: 10px; font-family: 'SF Mono', Monaco, monospace;
  color: var(--text-muted); text-align: right; border-right: 1px solid var(--border);
  display: flex; align-items: center; justify-content: flex-end; min-height: 20px; white-space: nowrap;
}
.slot-cell {
  min-height: 28px; border: 0; border-left: 2px solid var(--border); border-radius: 0; padding: 0; cursor: pointer; transition: background .1s;
  background: var(--surface-hover, #f8fafc);
}
.slot-cell.slot-half { border-left: 1px dashed var(--border-strong, #d1d5db); }
.slot-cell.open { background: var(--primary); }
.slot-cell.open:hover { background: var(--primary-dark, #0d9488); }
.slot-cell:not(.open):not(.locked):hover { background: var(--primary-soft); }
/* Location is closed at this time → same base as Available, with diagonal
   stripes to read as "blocked". Still clickable (opens the explainer modal).
   Listed after .open so out-of-bounds open slots also read as blocked. */
.slot-cell.locked {
  background-color: var(--surface-hover, #f8fafc);
  background-image: repeating-linear-gradient(45deg, transparent 0, transparent 5px, rgba(100, 116, 139, .28) 5px, rgba(100, 116, 139, .28) 7px);
  cursor: pointer;
}
.slot-cell.locked:hover { background-color: var(--surface-hover); }

/* Legend */
.grid-legend { display: flex; align-items: center; gap: 10px; padding: 9px 14px; border-top: 1px solid var(--border); background: var(--surface-hover, #fafafa); font-size: 12px; color: var(--text-muted); flex-wrap: wrap; }
.dot { width: 12px; height: 12px; border-radius: 3px; flex-shrink: 0; }
.dot.open { background: var(--primary); }
.dot.avail { background: var(--border, #e2e8f0); }
.dot.locked { background-color: var(--border, #e2e8f0); background-image: repeating-linear-gradient(45deg, transparent 0, transparent 2px, rgba(100, 116, 139, .55) 2px, rgba(100, 116, 139, .55) 3px); }
.grid-hint { margin-left: auto; color: var(--text-light); font-size: 11px; }

@media (max-width: 900px) {
  .hour-row-head { flex-wrap: wrap; }
  .grid-day-head { padding: 6px 3px; }
  .day-times { display: none; }
}
.wh-shell { container-type: inline-size; }
@container (min-width: 620px) {
  .hour-row { display: grid; grid-template-columns: 138px minmax(0,1fr) auto; align-items: start; gap: 14px; padding: 14px; }
  .hour-row-head { display: contents; }
  .day-check { grid-column: 1; grid-row: 1; min-height: 34px; }
  .row-head-right { grid-column: 3; grid-row: 1; }
  .periods-list, .closed-label { grid-column: 2; grid-row: 1; padding: 0; }
  .closed-label { align-self: center; }
}
@media (max-width: 760px) {
  .mini-btn, .add-period-btn, .vt-btn, .period-row select { min-height: 44px; }
  .period-row select { flex: 1; min-width: 0; width: 110px; }
  .hour-row-head { padding: 10px; gap: 6px; }
  .day-check { gap: 6px; min-height: 44px; }
  .day-check input { width: 18px; height: 18px; }
  .row-head-right { margin-inline-start: auto; }
  .mini-btn { padding: 5px 8px; }
  .periods-list { padding: 0 10px 10px; }
  .period-remove { width: 44px; height: 44px; }
  .period-row:has(.period-remove) .period-remove { margin-inline-start: auto; }
  .slot-cell { min-height: 44px; }
  .day-actions { opacity: 1; }
  .tiny { width: 36px; height: 40px; }
  .grid-step-bar { flex-wrap: wrap; }
  .grid-step-toggle button { min-height: 44px; }
}
.grid-mobile-hint { margin: 0 0 12px; color: var(--text-muted); font-size: 12px; line-height: 1.6; }
.wh-modal { max-height: calc(100dvh - 32px); overflow-y: auto; }
.wh-modal-x { min-width: 44px; min-height: 44px; }
.slot-cell:focus-visible { outline: 3px solid var(--text); outline-offset: -3px; }

/* Compact venue week. A single row opens in place for more detailed changes. */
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
.vh-times { display:grid; gap:4px }
.vh-summary svg { color:var(--text-muted) }
.vh-summary[aria-expanded=true] svg { transform:rotate(180deg); color:var(--primary-ink) }
.vh-summary:enabled:hover .vh-name, .vh-summary[aria-expanded=true] .vh-name { color:var(--primary-ink) }
.vh-edit { display:grid; gap:12px; padding:0 20px 14px 68px }
.vh-period { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)) auto; align-items:end; gap:12px }
.vh-period label { display:grid; gap:6px; min-width:0; color:var(--text-secondary); font-size:13px; font-weight:550 }
.vh-period select {
  width:100%; min-width:0; height:44px; padding-inline:12px; border-radius:10px;
  background-color:var(--surface); color:var(--text); font-size:15px; font-weight:400;
  border:1px solid var(--border-strong); cursor:pointer;
}
.vh-remove { display:grid; place-items:center; width:40px; height:44px; color:var(--danger-ink); border-radius:9px }
.vh-remove:hover { background:var(--danger-bg) }
.vh-actions { flex-wrap:wrap; gap:4px 16px }
.vh-actions button { color:var(--primary-ink); font-size:13px; min-height:36px; font-weight:600; gap:6px }
.vh-actions button:hover { text-decoration:underline }
.vh-copy { margin-inline-start:auto }
.wh-venue :is(button,select):focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px }
.wh-venue .slot-cell:focus-visible { outline-color:var(--text); outline-offset:-3px }
.wh-venue .grid-step-bar, .wh-venue .grid-mobile-hint { position:sticky; inset-inline-start:0; flex-wrap:wrap }
.wh-venue .grid-step-toggle button { min-height:36px }
.wh-venue .day-actions { opacity:1 }
.wh-venue .day-actions button { width:32px; height:32px }
.wh-venue .switch input:focus-visible + .slider { outline:2px solid var(--primary-ink); outline-offset:3px }
.wh-venue .time-label { position:sticky; inset-inline-start:0; background:var(--surface) }
@container (max-width:560px) {
  .vh-top { padding-inline:9px 14px; gap:7px }
  .vh-edit { padding-inline:14px }
  .vh-period { gap:8px }
  .vh-period select { font-size:16px; padding-inline:8px }
  .vh-summary { gap:8px }
  .vh-actions { gap:2px 12px }
  .vh-actions button { min-height:44px }
  .vh-views button { min-height:40px; padding-inline:10px }
  .vh-count { font-size:13px }
}
@container (max-width:405px) {
  .vh-count { display:none }
  .vh-views { width:100% }
  .vh-views button { flex:1; min-height:40px }
  .vh-summary { min-height:59px; font-size:13px }
  .vh-name { font-size:14px }
  .vh-top { padding-inline:8px 12px; gap:6px }
  .vh-times { grid-column:1 / 3; text-align:start; font-size:13px }
  .vh-summary:has(.vh-times) svg { grid-column:3; grid-row:1 / 3; align-self:center }
  .vh-summary:has(.vh-times) { gap:4px 8px }
  .vh-copy { margin-inline-start:0 }
}
@container (max-width:345px) {
  .vh-period { gap:6px }
  .vh-period select { padding-inline:4px; font-size:14px }
  .vh-top { gap:3px }
  .vh-edit { padding-inline:9px }
  .vh-remove { width:34px }
}
</style>
