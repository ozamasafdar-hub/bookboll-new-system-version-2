<script setup>
import { onMounted, ref } from 'vue'
import { ArrowLeft, ChevronRight, Search, Users } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import RewardsPerformance from './RewardsPerformance.vue'
import RewardStatement from '../../../shared/RewardStatement.vue'

const props = defineProps({currency:String, factor:Number, access:Object})
const results = ref([]), search = ref(''), term = ref(''), account = ref(null)
const page = ref(1), hasMore = ref(false), busy = ref(false), error = ref('')
async function read(query) {
  busy.value = true
  error.value = ''
  try {
    const response = await apiFetch('/admin/provider-rewards/activity',{query:{...query,currency:props.currency}})
    if (!response.success) throw Error()
    return response.data
  } catch {
    error.value = 'Couldn’t load rewards activity. Try again.'
  } finally { busy.value = false }
}
async function accounts(number = 1) {
  if (busy.value) return
  const query = number === 1 ? search.value.trim() : term.value
  const data = await read({page:number,search:query})
  if (!data) return
  term.value = query
  results.value = number === 1 ? data.accounts : results.value.concat(data.accounts)
  hasMore.value = data.has_more
  page.value = number
}
async function open(item, number = 1) {
  if (busy.value) return
  const data = await read({customer:item.id,page:number})
  if (!data) return
  const entries = number === 1 ? data.entries : [...new Map([...item.entries,...data.entries].map(row => [row.id,row])).values()]
  account.value = {...item,...data,entries,page:number}
}
const change=ref(null), notice=ref('')
function startAdjustment(){
  notice.value=''
  change.value={points:null,reason:'',request_id:crypto.randomUUID()}
}
async function adjust(){
  if (!change.value || busy.value) return
  busy.value=true
  error.value=''
  const r = await apiFetch('/admin/provider-rewards/adjust',{method:'POST',body:{
    currency:props.currency, customer:account.value.id, ...change.value
  }})
  busy.value=false
  if (!r.success) { error.value=r.message || 'Check the amount and try again.'; return }
  account.value={...account.value,...r.data,page:1}
  change.value=null
  notice.value='Points updated. Wallet credit is unchanged.'
  await accounts()
}
onMounted(() => accounts())
</script>

<template>
  <article class="ra" :aria-busy="busy">
    <template v-if="!account">
      <RewardsPerformance v-bind="props"/>
      <h2><Users :size="19"/> Customer points · {{ currency }}</h2>
      <form @submit.prevent="accounts()">
        <input v-model="search" aria-label="Customer name or ID" placeholder="Customer name or ID" type="search" maxlength="80" />
        <button type="submit" class="btn btn-primary" :disabled="busy"><Search :size="16"/> Search</button>
      </form>
      <p v-if="error" role="alert">{{ error }}</p>
      <p v-if="busy" role="status">Loading activity…</p>
      <p v-else-if="!results.length && !error">{{ term ? 'No matching customers.' : 'Points will appear here after the first eligible checkout.' }}</p>
      <button v-for="row in results" :key="row.id" type="button" class="ra-account" :disabled="busy" @click="open(row)">
        <span><strong>{{ row.name || 'Customer' }} · #{{ row.id }}</strong>
          <small>{{ row.earned.toLocaleString() }} earned · {{ row.used.toLocaleString() }} used · {{ row.held.toLocaleString() }} on hold</small>
        </span>
        <b v-if="row.points!=null">{{ row.points.toLocaleString() }} pts</b><ChevronRight :size="18"/>
      </button>
      <button v-if="hasMore" type="button" class="btn" :disabled="busy" @click="accounts(page+1)">More customers</button>
    </template>
    <template v-else>
      <button class="ra-back" type="button" :disabled="busy" @click="account=null;change=null;notice='';error=''"><ArrowLeft :size="16"/> All customers</button>
      <h2>{{ account.name || 'Customer' }} · #{{ account.id }}</h2>
      <p v-if="account.points!=null" class="ra-total">{{ account.points.toLocaleString() }} pts · {{ currency }}</p>
      <p v-if="notice" role="status">{{ notice }}</p>
      <button v-if="access.adjust && !change" type="button" class="btn" @click="startAdjustment">Adjust points</button>
      <form v-if="change" class="correction" @submit.prevent="adjust">
        <label>Points to add or deduct<input type="number" required min="-1000000" max="1000000" placeholder="50 or -50" v-model.number="change.points"></label>
        <label>Reason for the record<input required minlength="4" maxlength="200" v-model.trim="change.reason"></label>
        <strong>New balance · {{ account.points + Number(change.points) }} pts</strong>
        <button type="button" class="btn" :disabled="busy" @click="change=null">Cancel</button>
        <button type="submit" class="btn btn-primary" :disabled="busy || !change.points || account.points + change.points < 0">Apply correction</button>
      </form>
      <RewardStatement :account="account" :factor="factor" :currency="currency" :busy="busy" :error="error" @more="open(account,account.page+1)"/>
    </template>
  </article>
</template>

<style scoped>
.ra form.correction{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.ra form.correction label{display:grid;gap:6px;min-width:0;flex:1 1 220px}
.ra form.correction strong{flex:1 0 100%}
.ra form.correction input{width:100%}
.ra { background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:clamp(14px,3vw,24px); overflow-wrap:anywhere; }
.ra h2,.ra form,.ra-account,.ra-back { display:flex; gap:8px; align-items:center; }
.ra form { margin:16px 0; flex-wrap:wrap; }
.ra input { min-width:0; flex:1 1 150px; border:1px solid var(--border); border-radius:10px; padding:0 12px; background:var(--bg); color:var(--text); min-height:44px; font-size:16px; }
.ra-account,.ra-back { font:inherit; color:inherit; background:transparent; border:0; padding:0; cursor:pointer; text-align:start; min-height:44px; }
.ra-account { width:100%; padding:16px 0; border-top:1px solid var(--border); }
.ra-account span { flex:1; min-width:0; }
.ra-account small { display:block; margin-top:5px; color:var(--muted); line-height:1.5; }
.ra-account b { max-width:38%; font-variant-numeric:tabular-nums; }
.ra-account:hover,.ra-back { color:var(--primary-ink); }
.ra-back { margin-bottom:10px; }
.ra .ra-total { font-size:20px; color:var(--text); font-weight:700; margin-bottom:16px; }
</style>
