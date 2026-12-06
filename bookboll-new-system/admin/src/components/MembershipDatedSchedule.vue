<script setup>
import { computed, ref, watch } from 'vue'
import { CalendarDays, ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { calendarDateLabel, chronologicalSessions, isCalendarDate, classesOnDate, addDatedClasses } from '../lib/membershipSchedule.js'

const props = defineProps({ modelValue: { type:Array, default:()=>[] }, terms:{ type:Object, required:true }, weekly:{type:Array,default:()=>[]}, timezone:String })
const emit = defineEmits(['update:modelValue'])
const open = ref(true)
const min = computed(() => props.terms.access_window === 'fixed' ? props.terms.term_starts_on || '' : '')
const max = computed(() => props.terms.access_window === 'fixed' ? props.terms.term_ends_on || '' : '')
const today = new Date()
const localToday = [today.getFullYear(), String(today.getMonth()+1).padStart(2,'0'), String(today.getDate()).padStart(2,'0')].join('-')
const initialDate = props.modelValue[0]?.date || min.value || localToday
const day = ref(initialDate), month = ref(initialDate.slice(0,7)), selected = ref([initialDate]), anchor = ref(initialDate)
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
const allowed = date => !!date && (!min.value || date>=min.value) && (!max.value || date<=max.value)
const dates = computed(()=>cells.value.filter(allowed))
const occupied = computed(()=>new Set(dates.value.filter(date=>classesOnDate(date,props.modelValue,props.weekly,props.terms).length)))
const agenda = computed(()=>selected.value.slice().sort().map(date=>({date,classes:classesOnDate(date,props.modelValue,props.weekly,props.terms)})))
function selectDate(date,event) {
  discardEdit()
  if(event?.shiftKey && anchor.value) {
    const [first,last]=[anchor.value,date].sort(), next=new Set(selected.value)
    for(let d=new Date(first+'T12:00:00Z');d.toISOString().slice(0,10)<=last;d.setUTCDate(d.getUTCDate()+1)) {
      const value=d.toISOString().slice(0,10);if(allowed(value))next.add(value)
    }
    selected.value=[...next].sort()
  } else selected.value=selected.value.includes(date)?selected.value.filter(d=>d!==date):[...selected.value,date].sort()
  anchor.value=date; day.value=date
}
function selectWeekday(index) {
  const matching=dates.value.filter(date=>(new Date(date+'T12:00:00Z').getUTCDay()+6)%7===index)
  selected.value=matching.every(date=>selected.value.includes(date))?selected.value.filter(date=>!matching.includes(date)):[...new Set([...selected.value,...matching])].sort()
  discardEdit()
}
function dateChanged(value) {if(allowed(value)){selected.value=[value];anchor.value=value}}
watch([min,max],()=>{selected.value=selected.value.filter(allowed);if(min.value && month.value<min.value.slice(0,7))month.value=min.value.slice(0,7);if(max.value && month.value>max.value.slice(0,7))month.value=max.value.slice(0,7)})
const hasDates = computed(()=>!min.value || !max.value || min.value<=max.value)
watch(day, value=>{ if(isCalendarDate(value)) month.value=value.slice(0,7) })
function moveMonth(offset) {
  const date = new Date(month.value+'-01T12:00:00Z')
  date.setUTCMonth(date.getUTCMonth()+offset)
  month.value=date.toISOString().slice(0,7)
}
function edit(row) {
  editing.value=row; selected.value=[row.date]; day.value=row.date; from.value=row.start_time; until.value=row.end_time; error.value=''
}
function discardEdit() { editing.value=null; error.value='' }
function remove(row) {
  if (editing.value===row) discardEdit()
  emit('update:modelValue',props.modelValue.filter(item=>item!==row))
}
function save() {
  const result=addDatedClasses(props.modelValue,editing.value?[day.value]:selected.value,from.value,until.value,props.weekly,props.terms,editing.value)
  error.value=result.error||''
  if(error.value)return
  emit('update:modelValue',result.rows)
  discardEdit()
}
</script>
<template>
  <section class="dated" aria-label="Classes on specific dates">
    <button type="button" class="dated-heading" :aria-expanded="open" @click="open=!open">
      <CalendarDays :size="19" aria-hidden="true"/><span>Schedule calendar</span><small v-if="rows.length">{{ rows.length }} date-specific {{rows.length===1?'class':'classes'}}</small><component :is="open ? ChevronLeft : ChevronRight" :size="16" aria-hidden="true" :class="{expanded:open}"/>
    </button>
    <div v-if="open" class="dated-body">
      <div class="dated-picker"><div class="dated-month"><button type="button" class="icon" aria-label="Previous month" :disabled="min && month<=min.slice(0,7)" @click="moveMonth(-1)"><ChevronLeft :size="17"/></button><strong aria-live="polite">{{monthTitle}}</strong><button type="button" class="icon" aria-label="Next month" :disabled="max && month>=max.slice(0,7)" @click="moveMonth(1)"><ChevronRight :size="17"/></button></div>
        <div class="dated-grid"><button v-for="(d,index) in dayNames" :key="d" type="button" class="dated-weekday" :aria-label="'Select all '+d+' dates this month'" @click="selectWeekday(index)">{{d}}</button>
          <template v-for="(value,index) in cells" :key="value || index"><span v-if="!value"></span><button v-else type="button" :aria-label="calendarDateLabel(value)+(occupied.has(value)?', class scheduled':'')" :aria-pressed="selected.includes(value)" :class="{occupied:occupied.has(value)}" :disabled="!allowed(value)" @click="selectDate(value,$event)">{{Number(value.slice(-2))}}</button></template>
        </div>
        <div class="dated-selection"><span>{{selected.length}} selected</span><button type="button" @click="selected=[];discardEdit()">Clear</button></div>
        <small class="dated-hint">Select dates or a weekday. <span class="dated-desktop-hint">Shift-click to select a range. </span>Dots show scheduled classes.</small>
      </div>
      <div class="dated-entry"><strong>{{editing?'Edit class':'Set times for selected dates'}}</strong><label v-if="selected.length<=1 || editing">Class date<input type="date" v-model="day" @change="dateChanged(day)" :min="min || undefined" :max="max || undefined"/></label>
        <div class="dated-times"><label>Start time<input type="time" v-model="from"/></label><label>End time<input type="time" v-model="until"/></label></div>
        <div class="dated-actions"><button type="button" class="btn btn-primary btn-sm" :disabled="!hasDates || !selected.length" @click="save"><Plus v-if="!editing" :size="15"/>{{editing?'Save class':selected.length>1?'Add to '+selected.length+' dates':'Add class'}}</button><button v-if="editing" type="button" class="btn btn-secondary btn-sm" @click="discardEdit">Cancel edit</button></div>
        <small>{{timezone ? 'Venue time · '+timezone : 'All classes use venue local time.'}}</small><p v-if="error" role="alert" class="dated-error">{{error}}</p>
      </div>
      <div class="dated-agenda" aria-label="Selected dates schedule"><h4>Selected dates <small>{{selected.length}}</small></h4>
        <p v-if="!selected.length" class="dated-hint">Select dates to see their classes and apply times together.</p>
        <section v-for="item in agenda" :key="item.date" class="dated-day"><strong>{{calendarDateLabel(item.date,{weekday:'short',day:'numeric',month:'short',year:'numeric'})}}</strong><p v-if="!item.classes.length" class="dated-hint">No classes scheduled</p>
          <ul><li v-for="row in item.classes" :key="row.start_time+row.end_time+row.weekly"><div><span>{{row.start_time}} – {{row.end_time}}</span><small>{{row.weekly?'Weekly · edit in weekly class times above':'Date-specific'}}</small></div><template v-if="!row.weekly"><button class="icon" type="button" :aria-label="'Edit class on '+row.date+' at '+row.start_time" @click="edit(row.source)"><Pencil :size="15"/></button><button class="icon" type="button" :aria-label="'Remove class on '+row.date+' at '+row.start_time" @click="remove(row.source)"><Trash2 :size="15"/></button></template></li></ul>
        </section>
      </div>
    </div>
  </section>
</template>
<style scoped>
.dated{border-block:1px solid var(--border);width:100%}.dated-heading{display:flex;align-items:center;gap:10px;width:100%;padding:14px 0;background:transparent;border:0;font:inherit;font-size:14px;font-weight:650;color:var(--text);cursor:pointer;text-align:start}.dated-heading>span{flex:1}.dated-heading small,.dated-entry small{color:var(--text-muted);font-size:12px;font-weight:400}.expanded{transform:rotate(-90deg)}
.dated-body{display:grid;grid-template-columns:minmax(220px,1fr) minmax(195px,1fr);gap:18px;padding:4px 0 16px}.dated-picker{align-self:start;border:1px solid var(--border);border-radius:10px;padding:10px}.dated-month,.dated-actions,.dated-agenda li{display:flex;align-items:center;gap:8px}.dated-month{justify-content:space-between;font-size:13px}.icon,.dated-grid button{color:var(--text);background:transparent;border:0;font:inherit;cursor:pointer}.icon{width:32px;height:32px;display:inline-grid;place-items:center;border-radius:6px}.dated-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:1px;text-align:center}.dated-grid small{color:var(--text-muted);font-size:11px;margin:8px 0}.dated-grid button{position:relative;height:32px;font-size:12px;border-radius:6px}.dated-grid button:hover:enabled,.icon:hover:enabled{background:var(--bg)}.dated-grid button[aria-pressed=true],.dated-grid button[aria-pressed=true]:hover{background:var(--primary);color:white}.dated-grid button.occupied:after{content:'';position:absolute;bottom:2px;inset-inline-start:calc(50% - 2px);width:4px;height:4px;border-radius:50%;background:currentColor}.dated button:disabled{opacity:.35;cursor:default}.dated button:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
.dated-entry{display:grid;align-content:start;gap:10px}.dated-entry strong,.dated-agenda strong{font-size:13px}.dated-entry label{display:grid;gap:5px;font-size:12px;font-weight:600}.dated-entry input{width:100%;min-width:0;padding:7px;border-radius:6px;color:var(--text);background:var(--surface);border:1px solid var(--border);font:inherit}.dated-times{display:grid;grid-template-columns:1fr 1fr;gap:8px}.dated-entry p{margin:0}.dated-error{color:var(--danger,#b53b37);font-size:12px}.dated-agenda{grid-column:1/-1;list-style:none;padding:0;margin:0}.dated-agenda li{padding:8px 0;border-top:1px solid var(--border)}.dated-agenda li>div{margin-inline-end:auto;display:flex;align-items:baseline;gap:12px;flex-wrap:wrap}.dated-agenda span{color:var(--text-muted);font-size:12px}
@media(max-width:760px){.dated-body{grid-template-columns:1fr}.dated-picker{max-width:26rem;width:100%}.dated-agenda li>div{gap:4px 10px}}
.dated-selection{display:flex;justify-content:space-between;align-items:center;border-top:1px solid var(--border);margin-top:10px;padding-top:10px;font-size:12px}.dated-selection button{border:0;background:none;color:var(--primary);cursor:pointer}.dated-hint{display:block;font-size:12px;line-height:1.6;color:var(--text-muted);margin:8px 0 0}.dated-grid .dated-weekday{font-size:11px;color:var(--text-muted);height:30px}.dated-agenda h4{margin:0 0 12px;font-size:14px}.dated-agenda h4 small{color:var(--text-muted);font-weight:400}.dated-day{border-top:1px solid var(--border);padding:12px 0}.dated-day ul{list-style:none;margin:0;padding:0}.dated-day li{border:0;padding:6px 0}.dated-day li small{font-size:11px;color:var(--text-muted)}
@media(max-width:540px){
 .dated-heading{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:6px 10px}.dated-heading small{grid-column:2;grid-row:2}.dated-heading>svg:last-child{grid-column:3;grid-row:1}
 .dated-grid button,.dated-grid .dated-weekday{height:40px}.icon{width:44px;height:44px;flex-shrink:0}.dated-selection button{min-width:44px;min-height:44px}.dated-desktop-hint{display:none}.dated-actions{flex-wrap:wrap}.dated-entry input{min-height:44px;font-size:16px}.dated-times{grid-template-columns:repeat(2,minmax(0,1fr))}.dated-agenda li>div{min-width:0}
}
@media(max-width:380px){.dated-times{grid-template-columns:minmax(0,1fr)}}
</style>
