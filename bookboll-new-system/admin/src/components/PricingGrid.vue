<script setup>
import { ref, computed } from 'vue'
import { Plus, Trash2, Table2, Clock3 } from 'lucide-vue-next'
import { fmt12, toTimeStr } from '../lib/slots'
import { rebasePrices } from '../lib/pricingSheet.js'
import { groupDays } from '../lib/pricingSetup.js'
import { markDirty } from '../lib/unsavedGuard.js'
import PricingSheet from './PricingSheet.vue'
const props = defineProps({
  groups: { type: Array, required: true }, basePrice: { type: Number, default: 0 },
  pattern: { type: String, default: 'B' }, currency: { type: String, default: '' },
})
const emit = defineEmits(['update:groups', 'update:pattern', 'update:pricing'])
const DAY_NAME = { 0:'Sun', 1:'Mon', 2:'Tue', 3:'Wed', 4:'Thu', 5:'Fri', 6:'Sat' }
const DAY_ORDER = [1,2,3,4,5,6,0]
const ALL_TIMES = Array.from({length:96}, (_,i)=>toTimeStr(i*15))
const activeGroupId = ref(null)
function groupHasDay(g,d){return groupDays(g).includes(d)}
function toggleGroupDay(g,d){
  const days=new Set(groupDays(g));days.has(d)?days.delete(d):days.add(d)
  updateGroup(g.id,{days:[...days].sort((a,b)=>a-b).join(',')})
}
const ladder=computed(()=>[...new Set(props.groups.map(g=>Number(g.price)))].sort((a,b)=>a-b))
function groupColor(g){
  return ['#148572','#b68012','#c96029','#a63a64'][Math.round(Math.max(0,ladder.value.indexOf(Number(g.price)))*3/Math.max(1,ladder.value.length-1))]
}
function addGroup() {
  markDirty()
  const next = [...props.groups, {
    id: `tmp-g-${Date.now()}`,
    name: `Group ${props.groups.length + 1}`,
    price: props.basePrice,
    sort_order: props.groups.length,
    start_time: '18:00',
    end_time: '22:00',
    days: '1,2,3,4,5',
  }]
  emit('update:groups', next)
  activeGroupId.value = next[next.length - 1].id
}
function updateGroup(id, patch) {
  markDirty()
  const base = patch.price > 0 ? Math.min(props.basePrice, Number(patch.price)) : props.basePrice
  const groups = rebasePrices(props.groups, props.basePrice, base).map(g => g.id === id ? { ...g, ...patch } : g)
  emit('update:pricing', {base, groups})
}
function removeGroup(id) {
  markDirty()
  emit('update:groups', props.groups.filter(g => g.id !== id))
  if (activeGroupId.value === id) activeGroupId.value = null
}
</script>
<template>
  <div class="pg">
    <div class="pg-top">
      <div class="view-toggle" role="group" aria-label="Pricing editor view">
        <button type="button" class="vt-btn" :class="{active: pattern==='B'}" :aria-pressed="pattern==='B'" @click="emit('update:pattern','B')"><Table2 :size="18"/><span>Sheet view<small>Edit prices by start time</small></span></button>
        <button type="button" class="vt-btn" :class="{active: pattern==='A'}" :aria-pressed="pattern==='A'" @click="emit('update:pattern','A')"><Clock3 :size="18"/><span>Time group view<small>Set rules for time ranges</small></span></button>
      </div>
      <button v-if="pattern==='A'" type="button" class="btn btn-secondary btn-sm" @click="addGroup"><Plus :size="14" />Add time group</button>
    </div>

    <div v-if="pattern==='A'" class="groups-list">
      <div v-for="g in groups" :key="g.id" class="group-card" :class="{active: activeGroupId===g.id}" @click="activeGroupId = g.id">
        <div class="gc-header">
          <div class="gc-title">
            <span class="gc-dot" :style="{background: groupColor(g)}"></span>
            <input class="gc-name-input" aria-label="Pricing group name" :value="g.name" @input="e => updateGroup(g.id, {name: e.target.value})" />
          </div>
          <button type="button" class="icon-del" :aria-label="`Remove ${g.name}`" @click.stop="removeGroup(g.id)"><Trash2 :size="16" /></button>
        </div>
        <div class="form-group">
          <label class="form-label">Price per booking ({{ currency }})</label>
          <input type="number" aria-label="Group price per booking" min="0" :value="g.price" @change="e => updateGroup(g.id, {price: Number(e.target.value)})" />
        </div>
        <div class="grid grid-2">
          <div class="form-group">
            <label class="form-label">Start Time</label>
            <select aria-label="Group start time" :value="g.start_time" @change="e => updateGroup(g.id, {start_time: e.target.value})">
              <option v-for="t in ALL_TIMES" :key="t" :value="t">{{ fmt12(t) }}</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">End Time</label>
            <select aria-label="Group end time" :value="g.end_time" @change="e => updateGroup(g.id, {end_time: e.target.value})">
              <option v-for="t in ALL_TIMES" :key="t" :value="t">{{ fmt12(t) }}</option>
            </select>
          </div>
        </div>
        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label">Days</label>
          <div class="day-chips">
            <button v-for="d in DAY_ORDER" :key="d" type="button" class="day-chip"
                    :class="{selected: groupHasDay(g, d)}"
                    :aria-pressed="groupHasDay(g, d)"
                    @click="toggleGroupDay(g, d)">{{ DAY_NAME[d] }}</button>
          </div>
        </div>
      </div>
      <div v-if="!groups.length" class="empty-groups">No pricing groups yet. Click Add time group to define time-range pricing.</div>

    </div>

    <PricingSheet v-if="pattern==='B'" :groups="groups" :base-price="basePrice" :currency="currency"
      @update:pricing="emit('update:pricing',$event)"/>
  </div>
</template>
<style scoped>
.pg { border: 1px solid var(--border); border-radius: 8px; padding: 14px; background: var(--surface, #ffffff); }

.pg-top { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 14px; }
.view-toggle { display:flex; gap:6px; background:var(--bg); border:1px solid var(--border); border-radius:10px; padding:5px; flex:1; }
.vt-btn { flex:1; display:flex; align-items:center; gap:10px; text-align:left; padding:12px 14px; font-size:14px; font-weight:600; border-radius:7px; color:var(--text-muted); border:1px solid transparent; }
.vt-btn small { display:block; margin-top:3px; font-size:11px; font-weight:400; }
.vt-btn.active { background:var(--surface); color:var(--primary-ink); border-color:var(--border); box-shadow:var(--shadow-sm); }


.groups-list { display: flex; flex-direction: column; gap: 14px; margin-bottom: 12px; }
.group-card { border: 1px solid var(--border); border-radius: 8px; padding: 18px; background: var(--surface, #ffffff); cursor: pointer; transition: border-color .12s, box-shadow .12s; }
.group-card.active { border-color: var(--primary); box-shadow: 0 0 0 2px rgba(15,118,110,.12); }
.gc-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; }
.gc-title { display: flex; align-items: center; gap: 10px; flex: 1; min-width: 0; }
.gc-dot { width: 12px; height: 12px; border-radius: 50%; flex-shrink: 0; }
.gc-name-input { width: auto; min-width: 0; flex: 1; max-width: 240px; padding: 6px 10px; font-size: 15px; font-weight: 600; border: 1px solid transparent; background: transparent; }
.gc-name-input:hover, .gc-name-input:focus { border-color: var(--border); background: var(--surface, #ffffff); }
.icon-del { padding: 6px; border-radius: 6px; color: var(--error); }
.icon-del:hover { background: var(--danger-bg, #fee2e2); }
.day-chips { display: flex; gap: 8px; flex-wrap: wrap; }
.day-chip { padding: 6px 14px; font-size: 13px; font-weight: 500; border: 1px solid var(--border); border-radius: 999px; background: var(--surface, #ffffff); color: var(--text-muted); transition: all 0.15s; }
.day-chip:hover:not(.selected) { border-color: var(--primary); color: var(--primary-ink); }
.empty-groups { text-align: center; padding: 40px 20px; color: var(--text-muted); font-size: 14px; border: 1px dashed var(--border); border-radius: 8px; }


@media(max-width:760px){.pg{padding:10px}.pg-top{flex-wrap:wrap}.view-toggle{width:100%}.vt-btn{flex:1;padding:10px;gap:8px}.vt-btn small{display:none}.group-card{padding:12px}}
</style>
