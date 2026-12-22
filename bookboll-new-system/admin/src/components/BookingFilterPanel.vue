<script setup>
import { computed, ref } from 'vue'
import { CalendarDays, CalendarClock, TicketCheck, MapPin, CreditCard, ListFilterPlus, Plus, Trash2 } from 'lucide-vue-next'
import { periods, periodDates } from '../lib/bookingActivity.js'
import { choices, filterKind, newRule, operators } from '../lib/bookingFilters.js'
import MultiSelect from './MultiSelect.vue'

const props = defineProps({
  sections: { type:Object, required:true },
  groups: { type:Object, required:true },
  analytics: Boolean,
  error: String,
})
const emit = defineEmits(['change'])
const tab = defineModel('tab', {required:true})
const rules = defineModel('rules', {required:true})
const from = defineModel('from', {required:true})
const to = defineModel('to', {required:true})
const createdFrom = defineModel('createdFrom', {required:true})
const createdTo = defineModel('createdTo', {required:true})
const period = defineModel('period', {required:true})
const recordPeriod = defineModel('recordPeriod', {required:true})

const selected = ref('')
const fieldNames = computed(() => Object.assign({}, ...Object.values(props.groups)))
const tabs = computed(() => [
  {key:'dates', name:'Dates', icon:CalendarDays, count:Number(!!(from.value || to.value)) + Number(!!(createdFrom.value || createdTo.value))},
  ...Object.entries(props.sections).map(([key,section]) => ({
    key,name:section.name,icon:({booking:TicketCheck,venue:MapPin,payment:CreditCard})[key],
    count:section.fields.filter(f => f.value.length).length,
  })),
  {key:'fields', name:'All fields', icon:ListFilterPlus, count:rules.value.filter(r => String(r.value ?? '').trim()).length},
])
const ranges = computed(() => [
  ...(!props.analytics ? [{name:'Booking date', sub:'When the booking takes place', icon:CalendarDays, from, to, period}] : []),
  {name:'Record date', sub:'When the record was created', icon:CalendarClock, from:createdFrom, to:createdTo, period:recordPeriod},
])

function preset(range, key) {
  range.period.value = key
  if (key === 'custom') return
  const [start, end] = periodDates(key)
  range.from.value = start
  range.to.value = end
}
function setDay(range, key, date) {
  range[key].value = date
  range.period.value = (range.from.value || range.to.value) ? 'custom' : 'all'
}
function add() {
  if (!selected.value || rules.value.length >= 48) return
  rules.value = [...rules.value, newRule(selected.value)]
  selected.value = ''
}
function change(index, changes) {
  rules.value = rules.value.map((rule, i) => i === index ? {...rule, ...changes} : rule)
}
function label(value) { return value.charAt(0).toUpperCase() + value.slice(1).replaceAll('_', ' ') }
</script>

<template>
  <div class="bf">
    <nav class="bf-tabs" aria-label="Booking filter groups">
      <button v-for="item in tabs" type="button" :key="item.key" :aria-pressed="tab === item.key"
        :data-tab="item.key" @click="tab = item.key">
        <component :is="item.icon" :size="16" />{{ item.name }}<span v-if="item.count">{{ item.count }}</span>
      </button>
    </nav>
    <div v-if="tab === 'dates'" class="bf-dates">
      <section v-for="range in ranges" :key="range.name" class="bf-range">
        <header><component :is="range.icon" :size="19" /><div><h3>{{ range.name }}</h3><p>{{ range.sub }}</p></div></header>
        <div class="bf-grid">
          <label class="bf-period">Period
            <select :value="range.period.value" :aria-label="range.name + ' period'" @change="preset(range,$event.target.value)">
              <option v-for="[value,name] in periods" :key="value" :value="value">{{ name }}</option>
            </select>
          </label>
          <label>From<input type="date" :value="range.from.value" :aria-label="range.name + ' from'" @input="setDay(range,'from',$event.target.value)" /></label>
          <label>To<input type="date" :value="range.to.value" :min="range.from.value || undefined" :aria-label="range.name + ' to'" @input="setDay(range,'to',$event.target.value)" /></label>
        </div>
      </section>
    </div>
    <div v-else-if="sections[tab]" class="bf-selections">
      <div class="bf-field" v-for="field in sections[tab].fields" :key="field.key">
        <span>{{ field.name }}</span>
        <MultiSelect :model-value="field.value" :options="field.options" :placeholder="field.placeholder"
          @update:model-value="emit('change',field.key,$event)" />
      </div>
    </div>
    <div v-else class="bf-advanced">
      <div class="bf-pick">
        <label>Filter by export field
          <select v-model="selected" aria-label="Report field" :disabled="!Object.keys(groups).length || rules.length >= 48">
            <option value="">Choose a field</option>
            <optgroup v-for="(fields,group) in groups" :key="group" :label="group">
              <option v-for="(name,key) in fields" :key="key" :value="key">{{ name }}</option>
            </optgroup>
          </select>
        </label>
        <button class="btn btn-primary" type="button" @click="add" :disabled="!selected || rules.length >= 48"><Plus :size="16" />Add filter</button>
      </div>
      <p v-if="rules.length">Records must match every filled filter.</p>
      <div v-for="(rule,index) in rules" :key="index + rule.field" class="bf-rule">
        <strong>{{ fieldNames[rule.field] || rule.field }}</strong>
        <select :value="rule.op" :aria-label="rule.field + ' comparison'" @change="change(index,{op:$event.target.value})">
          <option v-for="(name,op) in operators(rule.field)" :key="op" :value="op">{{ name }}</option>
        </select>
        <select v-if="choices[rule.field]" :value="rule.value" :aria-label="fieldNames[rule.field]" @change="change(index,{value:$event.target.value})">
          <option value="">Choose a value</option>
          <option v-for="entry in choices[rule.field]" :key="entry" :value="entry">{{ label(entry) }}</option>
        </select>
        <input v-else :type="filterKind(rule.field)==='id'?'text':filterKind(rule.field)"
          :inputmode="filterKind(rule.field)==='id'?'numeric':undefined" :aria-label="fieldNames[rule.field]"
          :step="filterKind(rule.field)==='number'?'any':rule.field==='created_time'?1:undefined" maxlength="200"
          :placeholder="rule.field === 'zone' ? 'e.g. Asia/Qatar' : 'Enter value'" :value="rule.value"
          @input="change(index,{value:$event.target.value})" />
        <button class="bf-remove" type="button" :aria-label="'Remove '+fieldNames[rule.field]+' filter'" @click="rules = rules.filter((_,i)=>i!==index)"><Trash2 :size="16" /></button>
      </div>
    </div>
    <p v-if="error" role="alert" class="bf-error">{{ error }}</p>
  </div>
</template>

<style scoped>
.bf { container-type:inline-size; min-width:0; }
.bf-tabs,.bf-tabs button,.bf-range header,.bf-pick { display:flex; align-items:center; gap:8px; }
.bf-tabs { flex-wrap:wrap; border-bottom:1px solid var(--border); padding-bottom:14px; margin-bottom:18px; }
.bf-tabs button,.bf-remove { font:inherit; font-size:13px; font-weight:600; min-height:39px; border:1px solid transparent; background:none; color:var(--text-muted); cursor:pointer; border-radius:9px; padding:7px 13px; }
.bf-tabs button:hover,.bf-remove:hover { background:var(--bg); color:var(--text); }
.bf-tabs button[aria-pressed=true] { background:color-mix(in srgb,var(--primary) 10%,var(--surface)); color:var(--primary-ink); border-color:color-mix(in srgb,var(--primary) 22%,var(--surface)); }
.bf-tabs button span { display:grid; place-items:center; padding:0 4px; min-width:18px; height:18px; background:var(--primary); color:white; font-weight:650; font-size:11px; border-radius:9px; }
.bf-dates { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,418px),1fr)); gap:18px; }
.bf-range { min-width:0; }
.bf-range header { margin-bottom:13px; gap:10px; }
.bf-range header svg { width:38px; height:38px; padding:9px; color:var(--primary-ink); background:color-mix(in srgb,var(--primary) 10%,var(--surface)); border-radius:11px; }
.bf-range:last-child header svg { color:var(--purple-ink); background:var(--purple-bg); }
.bf-range h3 { margin:0; letter-spacing:-.015em; font-size:15px; }
.bf p { margin:2px 0 0; font-size:12px; color:var(--text-muted); line-height:1.5; }
.bf .bf-error { margin-top:15px; color:var(--danger-ink); }
.bf-grid,.bf-selections,.bf-rule { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; }
.bf-selections { row-gap:16px; }
.bf label,.bf-field { display:flex; flex-direction:column; gap:7px; font-size:13px; color:var(--text); font-weight:600; min-width:0; }
.bf input,.bf select { color:var(--text); font:inherit; font-size:13px; font-weight:450; height:42px; min-width:0; width:100%; padding:8px 9px; background:var(--surface); border:1px solid var(--border); border-radius:8px; }
.bf input { box-sizing:border-box; }
.bf :deep(.ms-trigger) { font-weight:450; min-height:42px; font-size:13px; }
.bf-pick { align-items:flex-end; flex-wrap:wrap; }
.bf-pick label { flex:1; max-width:390px; }
.bf-pick button { min-height:42px; }
.bf-advanced p { margin-top:15px; }
.bf-rule { margin-top:10px; grid-template-columns:minmax(0,1fr) minmax(0,1fr) minmax(0,1.5fr) 40px; align-items:center; font-size:13px; }
.bf-remove { display:grid; place-items:center; padding:0; }
.bf-remove:hover { background:var(--danger-bg); color:var(--danger-ink); }
@container (min-width:855px) {
  .bf-dates { gap:32px; }
  .bf-range + .bf-range { position:relative; }
  .bf-range + .bf-range:before { content:""; position:absolute; inset-block:0; inset-inline-start:-16px; border-inline-start:1px solid var(--border); }
}
@container (max-width:760px) {
  .bf-selections { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .bf-tabs { gap:4px; }
  .bf-tabs button { padding:6px 9px; }
}
@container (max-width:535px) {
  .bf-tabs { display:grid; grid-template-columns:repeat(6,minmax(0,1fr)); }
  .bf-tabs button { grid-column:span 2; }
  .bf-tabs button:nth-last-child(-n+2) { grid-column:span 3; }
  .bf-tabs button { font-size:12px; padding:6px 0; justify-content:center; flex-direction:column; gap:4px; position:relative; }
  .bf-tabs button span { position:absolute; top:2px; inset-inline-end:2px; }
  .bf-grid { grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
  .bf-period { grid-column:1/-1; }
  .bf-selections { grid-template-columns:minmax(0,1fr); }
  .bf input,.bf select { font-size:16px; height:44px; }
  .bf input[type=date] { font-size:14px; padding-inline:6px; }
  .bf-rule { grid-template-columns:minmax(0,1fr) 42px; gap:7px; border-top:1px solid var(--border); padding-top:5px; }
  .bf-remove { grid-area:1/2; }
  .bf-rule :is(input,select) { grid-column:1/-1; }
  .bf-pick label { flex-basis:100%; max-width:none; }
}
@container (max-width:310px) { .bf-grid { grid-template-columns:minmax(0,1fr); } }
</style>
