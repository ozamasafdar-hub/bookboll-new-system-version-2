<script setup>
import { computed, ref, watch } from 'vue'
import { CalendarDays, ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { calendarDateLabel, chronologicalSessions, datedScheduleIssue, isCalendarDate } from '../lib/membershipSchedule.js'

const props = defineProps({ modelValue: { type:Array, default:()=>[] }, terms:{ type:Object, required:true }, weekly:{type:Array,default:()=>[]}, timezone:String })
const emit = defineEmits(['update:modelValue'])
const open = ref(props.modelValue.length > 0 || props.terms.access_window === 'fixed')
const min = computed(() => props.terms.access_window === 'fixed' ? props.terms.term_starts_on || '' : '')
const max = computed(() => props.terms.access_window === 'fixed' ? props.terms.term_ends_on || '' : '')
const today = new Date()
const localToday = [today.getFullYear(), String(today.getMonth()+1).padStart(2,'0'), String(today.getDate()).padStart(2,'0')].join('-')
const initialDate = props.modelValue[0]?.date || min.value || localToday
const day = ref(initialDate), month = ref(initialDate.slice(0,7))
const from = ref('09:00'), until = ref('10:00'), editing = ref(null), error = ref('')
const rows = computed(() => chronologicalSessions(props.modelValue))
const monthTitle = computed(() => calendarDateLabel(month.value+'-01',{month:'long',year:'numeric'}))
const dayNames = Array.from({length:7}, (_,i)=>calendarDateLabel('2024-01-0'+(i+1), {weekday:'short'}))
const cells = computed(() => {
  const start = new Date(month.value+'-01T12:00:00Z')
  const blanks = (start.getUTCDay()+6)%7
  const end = new Date(start)
  end.setUTCMonth(end.getUTCMonth()+1,0)
  return [...Array(blanks).fill(null), ...Array.from({length:end.getUTCDate()}, (_,i)=>month.value+'-'+String(i+1).padStart(2,'0'))]
})
const occupied = computed(()=>new Set(props.modelValue.map(row=>row.date)))
const hasDates = computed(()=>!min.value || !max.value || min.value<=max.value)
watch(day, value=>{ if(isCalendarDate(value)) month.value=value.slice(0,7) })
function moveMonth(offset) {
  const date = new Date(month.value+'-01T12:00:00Z')
  date.setUTCMonth(date.getUTCMonth()+offset)
  month.value=date.toISOString().slice(0,7)
}
function edit(row) {
  editing.value=row; day.value=row.date; from.value=row.start_time; until.value=row.end_time; error.value=''
}
function discardEdit() { editing.value=null; error.value='' }
function remove(row) {
  if (editing.value===row) discardEdit()
  emit('update:modelValue',props.modelValue.filter(item=>item!==row))
}
function save() {
  const next = { date:day.value, start_time:from.value, end_time:until.value }
  const others = props.modelValue.filter(row=>row!==editing.value)
  if (others.length>=60) { error.value='A listing can have up to 60 individual classes.'; return }
  error.value=datedScheduleIssue([...others,next],props.weekly,props.terms)
  if(error.value) return
  emit('update:modelValue',chronologicalSessions([...others,next]))
  discardEdit()
}
</script>
<template>
  <section class="dated" aria-label="Classes on specific dates">
    <button type="button" class="dated-heading" :aria-expanded="open" @click="open=!open">
      <CalendarDays :size="19" aria-hidden="true"/><span>Classes on specific dates</span><small v-if="rows.length">{{ rows.length }} scheduled</small><component :is="open ? ChevronLeft : ChevronRight" :size="16" aria-hidden="true" :class="{expanded:open}"/>
    </button>
    <div v-if="open" class="dated-body">
      <div class="dated-picker"><div class="dated-month"><button type="button" class="icon" aria-label="Previous month" :disabled="min && month<=min.slice(0,7)" @click="moveMonth(-1)"><ChevronLeft :size="17"/></button><strong aria-live="polite">{{monthTitle}}</strong><button type="button" class="icon" aria-label="Next month" :disabled="max && month>=max.slice(0,7)" @click="moveMonth(1)"><ChevronRight :size="17"/></button></div>
        <div class="dated-grid"><small v-for="d in dayNames" :key="d">{{d}}</small>
          <template v-for="(value,index) in cells" :key="value || index"><span v-if="!value"></span><button v-else type="button" :aria-label="calendarDateLabel(value)+(occupied.has(value)?', class scheduled':'')" :aria-pressed="day===value" :class="{occupied:occupied.has(value)}" :disabled="(min && value<min) || (max && value>max)" @click="day=value">{{Number(value.slice(-2))}}</button></template>
        </div>
      </div>
      <div class="dated-entry"><strong>{{editing?'Edit class':'Add a class'}}</strong><label>Class date<input type="date" v-model="day" :min="min || undefined" :max="max || undefined"/></label>
        <div class="dated-times"><label>Start time<input type="time" v-model="from"/></label><label>End time<input type="time" v-model="until"/></label></div>
        <div class="dated-actions"><button type="button" class="btn btn-secondary btn-sm" :disabled="!hasDates" @click="save"><Plus v-if="!editing" :size="15"/>{{editing?'Save class':'Add class'}}</button><button v-if="editing" type="button" class="btn btn-secondary btn-sm" @click="discardEdit">Cancel edit</button></div>
        <small>{{timezone ? 'Venue time · '+timezone : 'All classes use venue local time.'}}</small><p v-if="error" role="alert" class="dated-error">{{error}}</p>
      </div>
      <ul v-if="rows.length" class="dated-agenda" aria-label="Scheduled dates"><li v-for="row in rows" :key="row.date+row.start_time"><div><strong>{{calendarDateLabel(row.date,{weekday:'short',day:'numeric',month:'short',year:'numeric'})}}</strong><span>{{row.start_time}} – {{row.end_time}}</span></div><button class="icon" type="button" :aria-label="'Edit class on '+row.date+' at '+row.start_time" @click="edit(row)"><Pencil :size="15"/></button><button class="icon" type="button" :aria-label="'Remove class on '+row.date+' at '+row.start_time" @click="remove(row)"><Trash2 :size="15"/></button></li></ul>
    </div>
  </section>
</template>
<style scoped>
.dated{border-block:1px solid var(--border);width:100%}.dated-heading{display:flex;align-items:center;gap:10px;width:100%;padding:14px 0;background:transparent;border:0;font:inherit;font-size:14px;font-weight:650;color:var(--text);cursor:pointer;text-align:start}.dated-heading>span{flex:1}.dated-heading small,.dated-entry small{color:var(--text-muted);font-size:12px;font-weight:400}.expanded{transform:rotate(-90deg)}
.dated-body{display:grid;grid-template-columns:minmax(220px,1fr) minmax(195px,1fr);gap:18px;padding:4px 0 16px}.dated-picker{align-self:start;border:1px solid var(--border);border-radius:10px;padding:10px}.dated-month,.dated-actions,.dated-agenda li{display:flex;align-items:center;gap:8px}.dated-month{justify-content:space-between;font-size:13px}.icon,.dated-grid button{color:var(--text);background:transparent;border:0;font:inherit;cursor:pointer}.icon{width:32px;height:32px;display:inline-grid;place-items:center;border-radius:6px}.dated-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:1px;text-align:center}.dated-grid small{color:var(--text-muted);font-size:11px;margin:8px 0}.dated-grid button{position:relative;height:32px;font-size:12px;border-radius:6px}.dated-grid button:hover:enabled,.icon:hover:enabled{background:var(--bg)}.dated-grid button[aria-pressed=true],.dated-grid button[aria-pressed=true]:hover{background:var(--primary);color:white}.dated-grid button.occupied:after{content:'';position:absolute;bottom:2px;inset-inline-start:calc(50% - 2px);width:4px;height:4px;border-radius:50%;background:currentColor}.dated button:disabled{opacity:.35;cursor:default}.dated button:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
.dated-entry{display:grid;align-content:start;gap:10px}.dated-entry strong,.dated-agenda strong{font-size:13px}.dated-entry label{display:grid;gap:5px;font-size:12px;font-weight:600}.dated-entry input{width:100%;min-width:0;padding:7px;border-radius:6px;color:var(--text);background:var(--surface);border:1px solid var(--border);font:inherit}.dated-times{display:grid;grid-template-columns:1fr 1fr;gap:8px}.dated-entry p{margin:0}.dated-error{color:var(--danger,#b53b37);font-size:12px}.dated-agenda{grid-column:1/-1;list-style:none;padding:0;margin:0}.dated-agenda li{padding:8px 0;border-top:1px solid var(--border)}.dated-agenda li>div{margin-inline-end:auto;display:flex;align-items:baseline;gap:12px;flex-wrap:wrap}.dated-agenda span{color:var(--text-muted);font-size:12px}
@media(max-width:760px){.dated-body{grid-template-columns:1fr}.dated-picker{max-width:26rem;width:100%}.dated-agenda li>div{gap:4px 10px}}
</style>
