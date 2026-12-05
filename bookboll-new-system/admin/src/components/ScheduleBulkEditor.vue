<script setup>
import { computed, ref } from 'vue'
import { CalendarClock, Plus, Trash2, X, Layers } from 'lucide-vue-next'
import PickerSelect from './PickerSelect.vue'
import { adminBrandVars } from '../lib/adminBrand.js'
import { updateSpecialDays, firstError } from '../lib/specialDays.js'
import { toMinutes, endMinutes } from '../lib/slots.js'
const props = defineProps({ rows: { type:Array, required:true } })
const emit = defineEmits(['close','saved'])
const schedule = ref('keep'), changeLabel = ref(false), label = ref('')
const windows = ref([{open_time:'09:00',close_time:'17:00'}])
const priceMode = ref('none'), price = ref(''), percent = ref('')
const saving = ref(false), error = ref('')
const problem = computed(() => {
  if (schedule.value === 'keep' && !changeLabel.value) return 'Choose what to change.'
  if (schedule.value !== 'custom') return ''
  const sorted = [...windows.value].sort((a,b) => a.open_time.localeCompare(b.open_time))
  if (!sorted.length || sorted.some((w,i) => !w.open_time || !w.close_time || endMinutes(w.close_time) <= toMinutes(w.open_time) || i > 0 && endMinutes(sorted[i-1].close_time) > toMinutes(w.open_time))) return 'Add valid opening hours without overlaps.'
  if (priceMode.value === 'flat' && (price.value === '' || !Number.isFinite(Number(price.value)) || Number(price.value) < 0)) return 'Enter a price of 0 or more.'
  if (priceMode.value === 'percent' && (percent.value === '' || !Number.isFinite(Number(percent.value)) || Number(percent.value) < -99)) return 'Enter a percentage of −99 or more.'
  return ''
})
function close() { if (!saving.value) emit('close') }
async function save() {
  if (saving.value || problem.value) return
  const changes = {}
  if (changeLabel.value) changes.name = label.value.trim()
  if (schedule.value !== 'keep') {
    changes.type = schedule.value
    if (schedule.value === 'custom') {
      changes.windows = windows.value
      changes.custom_price = priceMode.value === 'flat' ? Number(price.value) : null
      changes.price_multiplier = priceMode.value === 'percent' ? 1 + Number(percent.value)/100 : 1
    }
  }
  saving.value = true; error.value = ''
  try {
    const result = await updateSpecialDays(props.rows.map(row => row.id), changes)
    if (!result.success) throw new Error(firstError(result, 'Could not update the selected changes.'))
    emit('saved', props.rows.length)
  } catch (e) { error.value = e.message } finally { saving.value = false }
}
</script>
<template>
  <Teleport to="body">
    <div class="modal-backdrop" @click.self="close">
      <section class="modal bulk-editor" :style="adminBrandVars" v-dialog="close" aria-labelledby="bulk-schedule-title">
        <header class="bulk-head"><div class="bulk-icon"><Layers :size="22"/></div><div><h2 id="bulk-schedule-title">Edit {{rows.length}} schedule {{rows.length===1 ? 'change' : 'changes'}}</h2><p>Dates, venues and listings stay the same.</p></div><button class="btn btn-secondary btn-icon" aria-label="Close bulk edit" :disabled="saving" @click="close"><X :size="18"/></button></header>
        <form id="schedule-bulk-form" class="bulk-body" @submit.prevent="save">
          <fieldset :disabled="saving">
            <section><h3>Hours &amp; pricing</h3>
              <PickerSelect v-model="schedule" aria-label="Bulk schedule change" :options="[{value:'keep',label:'Keep current hours & pricing'},{value:'holiday',label:'Close all selected dates'},{value:'custom',label:'Set custom hours & pricing'}]" />
              <template v-if="schedule==='custom'">
                <div v-for="(w,i) in windows" :key="i" class="bulk-window">
                  <label>Opens at<input v-model="w.open_time" type="time" required :aria-label="'Window '+(i+1)+' opens at'"/></label>
                  <label>Closes at<input v-model="w.close_time" type="time" required :aria-label="'Window '+(i+1)+' closes at'"/></label>
                  <button class="btn btn-secondary btn-icon" type="button" :disabled="windows.length===1" :aria-label="'Remove window '+(i+1)" @click="windows.splice(i,1)"><Trash2 :size="15"/></button>
                </div>
                <button class="bulk-link" type="button" :disabled="windows.length>=24" @click="windows.push({open_time:'',close_time:''})"><Plus :size="14"/> Add time window</button>
                <label class="bulk-price-label">Slot pricing<PickerSelect v-model="priceMode" aria-label="Bulk slot pricing" :options="[{value:'none',label:'Use listing prices'},{value:'flat',label:'Fixed price per slot'},{value:'percent',label:'Adjust listing prices by a percentage'}]"/></label>
                <label v-if="priceMode==='flat'">Price per slot<input v-model="price" type="number" min="0" step="any" required/><small>Uses each venue’s currency.</small></label>
                <label v-if="priceMode==='percent'">Price adjustment (%)<input v-model="percent" type="number" min="-99" step="any" required/><small>For example, 20 adds 20%; −10 gives 10% off.</small></label>
                <p class="bulk-note">Replaces the current hours and special-day prices on all selected rows. Existing bookings are kept.</p>
              </template>
              <p v-if="schedule==='holiday'" class="bulk-note">Closes the selected venues or listings for the day. Existing bookings are kept. Listing-specific rules still take priority over venue-wide changes.</p>
            </section>
            <section><label class="bulk-check"><input v-model="changeLabel" type="checkbox"/> Change calendar label</label><input v-if="changeLabel" v-model="label" maxlength="500" aria-label="New calendar label" placeholder="New label (leave blank to remove)"/></section>
            <details class="bulk-selection"><summary>{{rows.length}} selected {{rows.length===1 ? 'change' : 'changes'}}</summary><ul><li v-for="row in rows" :key="row.id"><CalendarClock :size="15"/><span><strong>{{row.target}}</strong><small>{{row.date}} · {{row.place}}</small></span></li></ul></details>
          </fieldset>
          <p v-if="error" class="bulk-error" role="alert">{{error}}</p>
        </form>
        <footer class="bulk-footer"><span aria-live="polite">{{problem || 'Only the chosen settings will change.'}}</span><button class="btn btn-secondary" :disabled="saving" @click="close">Cancel</button><button type="submit" form="schedule-bulk-form" class="btn btn-primary" :disabled="saving || !!problem">{{saving ? 'Saving…' : 'Save '+rows.length+(rows.length===1 ? ' change' : ' changes')}}</button></footer>
      </section>
    </div>
  </Teleport>
</template>
<style scoped>
.bulk-editor { width:min(620px,calc(100vw - 24px)); max-height:calc(100dvh - 32px); padding:0; display:flex; flex-direction:column; overflow:hidden; }
.bulk-head,.bulk-footer { display:flex; gap:12px; align-items:center; padding:20px 24px; flex:none; }
.bulk-head { border-bottom:1px solid var(--border); }.bulk-head>div:nth-child(2){flex:1}
.bulk-head h2{font-size:19px;margin:0}.bulk-head p,.bulk-note{font-size:12px;color:var(--text-muted);line-height:1.6;margin:6px 0 0}
.bulk-icon{display:grid;place-items:center;flex:none;width:40px;height:40px;border-radius:10px;color:var(--primary);background:var(--primary-soft)}
.bulk-body{overflow:auto;padding:0 24px 20px}.bulk-body fieldset{padding:0;border:0;margin:0;min-width:0}.bulk-body section{padding:20px 0;border-bottom:1px solid var(--border)}
.bulk-body h3{font-size:14px;margin:0 0 12px}.bulk-body label{display:grid;gap:6px;font-size:12px;font-weight:600}.bulk-body small{font-weight:400;color:var(--text-muted)}
.bulk-window{display:flex;gap:10px;align-items:end;margin:12px 0}.bulk-window label{flex:1;min-width:0}.bulk-window input{width:100%;min-width:0}.bulk-price-label{margin:16px 0 12px}
.bulk-link{background:none;border:0;color:var(--primary);display:inline-flex;align-items:center;gap:5px;font-size:12px;padding:5px 0;cursor:pointer}
.bulk-body .bulk-check{display:flex;align-items:center;gap:8px;margin-bottom:10px}.bulk-check input{width:16px;height:16px;accent-color:var(--primary)}
.bulk-selection{margin-top:18px;font-size:12px}.bulk-selection summary{cursor:pointer;color:var(--primary);font-weight:600}.bulk-selection ul{list-style:none;margin:12px 0 0;padding:0;max-height:180px;overflow:auto}.bulk-selection li{display:flex;gap:10px;padding:8px 0;border-bottom:1px solid var(--border)}.bulk-selection span{display:grid;gap:4px}.bulk-selection svg{flex:none;color:var(--text-muted)}
.bulk-footer{border-top:1px solid var(--border);background:var(--bg);flex-wrap:wrap}.bulk-footer>span{flex:1;font-size:12px;color:var(--text-muted)}.bulk-error{color:var(--danger-ink,#b32636);font-size:13px}
@media(max-width:560px){.bulk-head,.bulk-footer{padding:16px}.bulk-body{padding:0 16px 16px}.bulk-footer>span{flex-basis:100%}.bulk-footer .btn{flex:1}.bulk-head h2{font-size:17px}}
</style>
