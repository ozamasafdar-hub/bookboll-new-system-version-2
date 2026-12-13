<script setup>
import { computed, ref, watch } from 'vue'
import { CalendarDays, CheckCircle2, Globe2, Building2, PauseCircle } from 'lucide-vue-next'
import WalletDrawer from './WalletDrawer.vue'
import { apiFetch } from '../lib/api.js'

const props = defineProps({business:Object})
const emit = defineEmits(['close','saved'])
const scope = ref(props.business?.id || 0)
const rules = ref(null), error = ref(''), saving = ref(false)
const frequency = ref(''), minimum = ref(0), paused = ref(false)
const path = '/admin/business-wallets/schedule'
const label = value => value === 'twice_monthly' ? 'Twice monthly' : 'Monthly'
const effective = computed(() => new Date(rules.value.effective_month+'-01T12:00:00')
  .toLocaleDateString('en-GB',{day:'numeric',month:'long',year:'numeric'}))

watch(scope, async (id, _, cleanup) => {
  const controller = new AbortController()
  cleanup(() => controller.abort())
  error.value = ''
  rules.value = null
  try {
    const result = await apiFetch(path,{query:{business_id:String(id)},signal:controller.signal})
    if (controller.signal.aborted) return
    if (!result.success) throw Error(result.message)
    const data = result.data
    frequency.value = id && data.next.inherited ? 'inherit' : data.next.frequency
    minimum.value = data.next.minimum_minor / 100
    paused.value = id ? data.business_paused : data.platform_paused
    rules.value = data
  } catch (e) {
    if (!controller.signal.aborted) error.value = e.message
  }
},{immediate:true})

async function save(){
  if (saving.value) return
  saving.value = true
  error.value = ''
  try {
    const result = await apiFetch(path,{method:'PUT',body:{
      business_id:scope.value, frequency:frequency.value, paused:paused.value,
      minimum_minor:frequency.value==='inherit'?0:Math.round(minimum.value*100),
      effective_month:rules.value.effective_month
    }})
    if (!result.success) throw Error(Object.values(result.errors||{}).flat()[0] || result.message)
    emit('saved')
  } catch(e) { error.value = e.message }
  finally { saving.value = false }
}
</script>

<template>
  <WalletDrawer title="Payout schedule" subtitle="Automatic requests · Super Admin" @close="!saving && emit('close')">
    <div class="schedule">
      <div class="scope" v-if="business">
        <button :disabled="saving" :aria-pressed="scope===business.id" @click="scope=business.id"><Building2 :size="16"/>This business</button>
        <button :disabled="saving" :aria-pressed="!scope" @click="scope=0"><Globe2 :size="16"/>Platform</button>
      </div>
      <h3>{{scope ? business.name : 'Platform default'}}</h3>
      <p v-if="error" role="alert">{{error}}</p>
      <p v-else-if="!rules" role="status">Loading schedule…</p>
      <form v-if="rules" @submit.prevent="save">
        <p>Current schedule · {{label(rules.current.frequency)}} · {{rules.timezone}}</p>
        <fieldset :disabled="saving">
          <legend>From {{effective}}</legend>
          <label v-if="scope" class="choice">
            <Globe2 :size="19"/><span>Use platform default<small>Follow the platform frequency and minimum.</small></span>
            <input v-model="frequency" type="radio" value="inherit"/>
          </label>
          <label class="choice">
            <CalendarDays :size="19"/><span>Twice monthly<small>Request on the 1st and 16th of each month.</small></span>
            <input v-model="frequency" type="radio" value="twice_monthly"/>
          </label>
          <label class="choice">
            <CalendarDays :size="19"/><span>Monthly<small>Request on the 1st for the previous month.</small></span>
            <input v-model="frequency" type="radio" value="monthly"/>
          </label>
          <label v-if="frequency!=='inherit'" class="threshold">Minimum payout (AUD)
            <input type="number" v-model.number="minimum" min="0" max="999999.99" step="0.01" inputmode="decimal" required/>
            <small>Smaller balances carry forward. Set to 0 for no minimum.</small>
          </label>
          <label class="choice pause">
            <PauseCircle :size="19"/><span>Pause {{scope?'this business':'all businesses'}}<small>Applies immediately to new requests. Existing requests stay in review.</small></span>
            <input v-model="paused" type="checkbox" role="switch"/>
          </label>
          <p v-if="scope && rules.platform_paused">Platform requests are currently paused for all businesses.</p>
          <p>Bank transfers still require Bookboll approval.</p>
          <button type="submit" class="btn btn-primary"><CheckCircle2 :size="17"/>{{saving?'Saving…':scope?'Save business schedule':'Save platform schedule'}}</button>
        </fieldset>
      </form>
    </div>
  </WalletDrawer>
</template>

<style scoped>
.schedule{font-size:14px;line-height:1.45;color:var(--text)}
.scope{display:flex;gap:4px;padding:4px;border-radius:12px;background:var(--bg);margin-bottom:20px}
.scope button,.choice{display:flex;align-items:center;gap:10px;border:1px solid var(--border);border-radius:10px;background:var(--surface);color:inherit;padding:14px;cursor:pointer;font-weight:600}
.scope button{flex:1;justify-content:center;border-color:transparent;background:none;font-size:13px;padding:10px 3px}
.scope button[aria-pressed=true],.choice:has(:checked){border-color:var(--primary);background:var(--info-bg);color:var(--info-ink)}
.choice:has(:focus-visible){outline:2px solid var(--primary);outline-offset:2px}
.choice span{flex:1}.choice input,.choice svg{flex:none}.choice input{accent-color:var(--primary);width:18px;height:18px}
.pause:has(:checked){background:var(--warning-bg);color:var(--warning-ink);border-color:currentColor}
h3{font-size:19px;margin:0;overflow-wrap:anywhere}p,small{display:block;color:var(--text-muted);font-size:13px;font-weight:400;margin:4px 0 0}
fieldset{padding:0;margin:22px 0 0;display:grid;gap:12px;border:0;min-width:0}
legend,.threshold{font-weight:600}legend{margin-bottom:10px;padding:0}
.threshold{margin:4px 0 10px}.threshold input{display:block;width:100%;min-height:44px;margin:6px 0;padding:10px;border:1px solid var(--border);color:var(--text);background:var(--surface);border-radius:8px;font-size:16px}
[role=alert]{color:var(--danger-ink)}.btn{min-height:46px}
</style>
