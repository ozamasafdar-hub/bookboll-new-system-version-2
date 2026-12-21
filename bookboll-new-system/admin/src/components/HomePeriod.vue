<script setup>
import { nextTick, ref, watch } from 'vue'
import { ArrowLeft, CalendarDays, CalendarRange, Check, ChevronDown, ChevronRight, Infinity as AllTime } from 'lucide-vue-next'
import { homeDateLabel, homePeriods } from '../lib/homePeriods.js'

const props = defineProps({ modelValue: { type: Object, required: true } })
const emit = defineEmits(['update:modelValue'])
const root = ref(null)
const trigger = ref(null)
const menu = ref(null)
const open = ref(false)
const custom = ref(false)
const periods = ref([])
const from = ref('')
const to = ref('')

function close() {
  open.value = false
  trigger.value?.focus({ preventScroll: true })
}

async function showPresets() {
  periods.value = homePeriods()
  custom.value = false
  open.value = true
  await nextTick()
  menu.value?.querySelector('[aria-pressed="true"]')?.focus({ preventScroll: true })
  menu.value?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}

async function editRange() {
  from.value = props.modelValue.from
  to.value = props.modelValue.to
  custom.value = true
  await nextTick()
  menu.value?.querySelector('input')?.focus({ preventScroll: true })
  menu.value?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}

function select(period) {
  emit('update:modelValue', period)
  close()
}

function move(event) {
  if (custom.value || !['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return
  event.preventDefault()
  const buttons = [...menu.value.querySelectorAll('button')]
  const index = buttons.indexOf(document.activeElement)
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
    : (index + (event.key === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length
  buttons[next]?.focus()
}

watch(open, (active, _, cleanup) => {
  if (!active) return
  const dismiss = event => { if (!root.value?.contains(event.target)) open.value = false }
  document.addEventListener('pointerdown', dismiss)
  document.addEventListener('focusin', dismiss)
  cleanup(() => {
    document.removeEventListener('pointerdown', dismiss)
    document.removeEventListener('focusin', dismiss)
  })
})
</script>

<template>
  <div ref="root" class="home-period" @keydown.esc.stop="close">
    <button ref="trigger" type="button" class="period-trigger" :aria-expanded="open" aria-haspopup="dialog"
      :aria-label="'Analytics period, ' + modelValue.label" @click="open ? close() : showPresets()" @keydown.down.prevent="showPresets">
      <CalendarDays :size="16" aria-hidden="true" />{{ modelValue.label }}
      <ChevronDown class="caret" :size="15" aria-hidden="true" />
    </button>
    <div v-if="open" ref="menu" class="period-menu" role="dialog" aria-label="Analytics period" @keydown="move">
      <template v-if="!custom">
        <button v-for="p in periods" :key="p.key" type="button" class="choice"
          :aria-pressed="p.key === modelValue.key" @click="select(p)">
          <component :is="p.key === 'all' ? AllTime : p.key.includes('week') ? CalendarDays : CalendarRange" :size="16" aria-hidden="true"/>
          {{ p.label }}<small>{{ homeDateLabel(p.from, p.to) }}</small>
          <Check v-if="p.key === modelValue.key" :size="16" aria-hidden="true" />
        </button>
        <div class="rule"></div>
        <button type="button" class="choice" :aria-pressed="modelValue.key === 'custom'" @click="editRange">
          <CalendarRange :size="16" aria-hidden="true" />Custom dates<small></small><ChevronRight :size="16" aria-hidden="true" />
        </button>
      </template>
      <form v-else @submit.prevent="select({ key: 'custom', label: homeDateLabel(from, to, true), from, to })">
        <button class="back" type="button" @click="showPresets"><ArrowLeft :size="16" />Custom dates</button>
        <label>Start date<input v-model="from" type="date" required min="0001-01-01" max="9999-12-31" /></label>
        <label>End date<input v-model="to" type="date" required :min="from || '0001-01-01'" max="9999-12-31" /></label>
        <p v-if="from && to && to < from" role="alert">Choose an end date on or after the start date.</p>
        <div class="period-actions">
          <button type="button" @click="close">Cancel</button>
          <button type="submit" :disabled="!from || !to || to < from">Apply dates</button>
        </div>
      </form>
    </div>
  </div>
</template>

<style scoped>
.home-period { position:relative; max-width:100%; }
button { cursor:pointer; font:inherit; font-weight:600; color:var(--text); background:transparent; border:0; border-radius:9px; display:flex; align-items:center; gap:9px; padding:9px 11px; }
svg { flex:none; }
.period-trigger { min-height:36px; font-size:13px; background:var(--surface); border:1px solid var(--border); color:var(--text-secondary); }
.period-trigger svg:first-child, .back { color:var(--primary-ink); }
.period-trigger[aria-expanded=true] { color:var(--primary-ink); border-color:var(--primary-ink); background:var(--primary-soft); }
[aria-expanded=true] .caret { transform:rotate(180deg); }
.period-menu { position:absolute; z-index:15; inset-inline-start:0; top:calc(100% + 7px); width:min(324px, calc(100vw - 44px)); padding:6px; font-size:13px; background:var(--surface); border:1px solid var(--border); border-radius:15px; box-shadow:0 14px 36px #0b214225,0 3px 8px #0618360a; scroll-margin-block:90px 20px; }
.choice { display:grid; width:100%; min-height:43px; grid-template-columns:16px auto 1fr 16px; text-align:start; }
.choice svg, small { color:var(--text-muted); }
small { text-align:end; font-size:12px; font-weight:500; }
button:hover { background:var(--bg-subtle); }
button:focus-visible, input:focus-visible { outline:2px solid var(--primary-ink); outline-offset:-2px; }
.choice[aria-pressed=true] { background:var(--primary-soft); color:var(--primary-ink); }
.choice[aria-pressed=true] :is(svg,small) { color:inherit; }
.rule { margin:5px 8px; border-top:1px solid var(--border); }
form { display:grid; gap:13px; padding:6px 10px 10px; }
.back { justify-self:start; margin-inline-start:-8px; }
label { display:grid; gap:6px; font-size:12px; font-weight:600; color:var(--text-secondary); }
input { min-width:0; width:100%; height:42px; font:inherit; font-weight:500; font-size:14px; padding:8px 10px; color:var(--text); background:var(--surface); border:1px solid var(--border); border-radius:9px; }
p { font-size:12px; color:var(--danger-ink); margin:0; }
.period-actions { display:flex; gap:8px; justify-content:end; margin-top:3px; }
.period-actions button { min-height:40px; padding-inline:16px; }
button[type=submit] { color:white; background:var(--primary); }
button:disabled { opacity:.52; cursor:default; }
@media(max-width:640px) {
  .home-period { margin-inline-start:auto; }
  .period-menu { inset-inline-start:auto; inset-inline-end:0; width:min(320px,calc(100vw - 40px)); }
  .period-trigger { min-height:40px; font-size:12px; gap:6px; }
  input { font-size:16px; }
}
</style>
