<script setup>
import { ref, computed, watch } from 'vue'
import { isCustomer, customer, loadCustomerRewards } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { apiFetch, getCustomerToken } from '../../lib/api.js'
import RewardStatement from '../../../../shared/RewardStatement.vue'
import { useProgrammes, programmeKey, saving } from '../providerRewards.js'
import { Trophy, ArrowLeft, ArrowRight, History, Store } from 'lucide-vue-next'

const countries = ref([])
const countryId = ref(null)
const loy = ref(null)
const error = ref('')
const loading = ref(false)
const showAll = ref(false)
const signedIn = computed(() => isCustomer.value && !!getCustomerToken())
const providers = ref([])
const programmes = useProgrammes()
const directory = computed(() => new Map(programmes.value.map(p => [programmeKey(p),p])))
const balances = computed(() => {
  const owned = new Set(providers.value.map(programmeKey))
  const discovery = programmes.value.filter(p => !owned.has(programmeKey(p))).map(p => ({
    ...p, published:true, points:0, entries:[], discovery:true,
  }))
  return [...providers.value,...discovery]
})
const guide = item => item.published && directory.value.get(programmeKey(item))
const worth = item => saving(guide(item)?.rules, item.points)
const loadingPoints = ref(false), pointsError = ref(false), reloadPoints = ref(0)
watch([() => signedIn.value && customer.value?.id, reloadPoints], async ([id], _, invalidate) => {
  let stale = false
  invalidate(() => { stale = true })
  providers.value = []
  countries.value = []
  countryId.value = null
  pointsError.value = false
  loadingPoints.value = !!id
  if (!id) return
  const result = await apiFetch('/customer/provider-rewards').catch(() => null)
  if (stale) return
  loadingPoints.value = false
  if (result?.success) {
    providers.value = result.data.accounts
    countries.value = result.data.previous_countries || []
  }
  else pointsError.value = true
}, { immediate: true })
async function older(item) {
  if (item.busy) return
  item.busy = true
  item.error = ''
  const page = (item.page || 1) + 1
  const res = await apiFetch('/customer/provider-rewards', {query:{business_id:item.business_id,currency:item.currency,page}}).catch(() => null)
  item.busy = false
  const next = res?.data?.accounts?.[0]
  if (!next) { item.error = 'Couldn’t load older activity. Try again.'; return }
  const entries = [...new Map([...item.entries,...next.entries].map(row => [row.id,row])).values()]
  Object.assign(item,next,{entries,page})
}
const ledger = computed(() => loy.value?.ledger || [])
const shownLedger = computed(() => showAll.value ? ledger.value : ledger.value.slice(0,5))
const n = value => Number(value || 0).toLocaleString()
function activityLabel(entry) { return entry.description || entry.reason || (entry.booking_id ? 'Venue booking' : Number(entry.points) < 0 ? 'Points used or adjusted' : 'Points earned') }
function date(value) { const d = new Date(value); return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'}) }
watch([countryId, () => customer.value?.id], async ([id], _, invalidate) => {
  let stale = false
  invalidate(() => { stale = true })
  loy.value = null
  showAll.value = false
  error.value = ''
  loading.value = !!id
  if (!id) return
  const result = await loadCustomerRewards(id).catch(() => null)
  if (stale) return
  loading.value = false
  if (!result || result.error || result.countryUnavailable) error.value = 'Couldn’t load previous points. Close and reopen to retry.'
  else loy.value = result
})
function archive(event) {
  countryId.value = event.target.open ? countries.value[0]?.id : null
}
</script>

<template>
  <div class="rewards">
    <router-link v-if="signedIn" class="wallet-back" to="/my-wallet"><ArrowLeft :size="16" /> My wallet</router-link>
    <header>
      <div class="medal"><Trophy :size="24" /></div>
      <div><h1>My rewards</h1><p>Earn and use points with the same business in the same currency.</p></div>
    </header>
    <button v-if="!signedIn" type="button" class="sign" @click="ensureSignedIn()">Sign in to see your points</button>
    <section v-if="signedIn || programmes.length" class="provider-balances" aria-label="Provider points">
      <p v-if="loadingPoints" role="status">Loading points…</p>
      <p v-else-if="pointsError" role="alert">Couldn’t load your points. <button type="button" @click="reloadPoints++">Retry</button></p>
      <p v-else-if="!balances.length">Earn points on eligible bookings and memberships. Look for rewards at checkout.</p>
      <details v-for="item in balances" :key="programmeKey(item)" :open="$route.query.provider === programmeKey(item)">
        <summary>
          <i><Store :size="19" /></i>
          <span><strong>{{ item.name }}</strong>
            <small v-if="worth(item)">Save up to {{ item.currency }} {{ n(worth(item)) }}</small>
            <small v-else-if="guide(item) && !item.discovery && item.points < guide(item).rules.redeem_points">{{ n(guide(item).rules.redeem_points - item.points) }} pts to {{ item.currency }} {{ n(guide(item).rules.discount_units) }} off</small>
            <small v-else>{{ item.currency }} · {{ !item.published ? 'Rewards paused' : item.discovery ? 'Explore rewards' : 'Available points' }}</small>
            <small v-if="item.pending">{{ n(item.pending) }} pts pending</small>
          </span>
          <b v-if="!item.discovery">{{ n(item.points) }} pts</b><ArrowRight :size="17" />
        </summary>
        <div v-if="guide(item)" class="provider-guide">
          <p>Earn {{ n(guide(item).rules.earn_points) }} {{ guide(item).rules.earn_points === 1 ? 'point' : 'points' }} per {{ item.currency }} {{ n(guide(item).rules.spend_units) }} spent.</p>
          <p>Use {{ n(guide(item).rules.redeem_points) }} points for {{ item.currency }} {{ n(guide(item).rules.discount_units) }} off, up to {{ guide(item).rules.max_percent }}% at checkout.</p>
          <p v-if="guide(item).rules.expiry_months">Points expire after {{ guide(item).rules.expiry_months }} months.</p>
          <details>
            <summary>Eligible bookings and memberships ({{ guide(item).services.length }}) <ArrowRight :size="16" /></summary>
            <router-link v-for="service in guide(item).services" :key="service.kind + service.id" :to="(service.kind === 'bookings' ? '/listings/' : '/programs/') + service.id">
              <span>{{ service.name }}<small>{{ service.kind === 'bookings' ? 'Booking' : 'Membership' }} · {{ service.venue || item.name }}</small></span><ArrowRight :size="15" />
            </router-link>
          </details>
        </div>
        <RewardStatement v-if="!item.discovery" :account="item" :currency="item.currency" :factor="item.factor" :busy="item.busy" :error="item.error" @more="older(item)" />
      </details>
    </section>
    <details v-if="signedIn && countries.length" class="archive" @toggle="archive">
      <summary><History :size="17" /> Previous Bookboll rewards</summary>
      <select v-if="countries.length > 1" v-model="countryId" aria-label="Previous rewards country">
        <option v-for="c in countries" :key="c.id" :value="c.id">{{ c.name }}</option>
      </select>
      <p v-else>{{ countries[0].name }}</p>
      <p v-if="loading" role="status">Loading…</p>
      <p v-else-if="error" role="alert">{{ error }}</p>
      <template v-else-if="loy">
        <strong>{{ n(loy.points) }} pts</strong>
        <p>Original redemption rules apply at eligible checkouts.</p>
        <div v-for="row in shownLedger" :key="row.id" class="previous">
          <span>{{ activityLabel(row) }}<small>{{ date(row.created_at) }}</small></span>
          <b>{{ n(row.points) }} pts</b>
        </div>
        <button v-if="ledger.length > 5" @click="showAll = !showAll">{{ showAll ? 'Show less' : 'Show more' }}</button>
      </template>
    </details>
  </div>
</template>

<style scoped>
.provider-balances { padding:18px; border:1px solid var(--border); border-radius:16px; margin-bottom:20px; }
.provider-balances h2 { font-size:18px; margin:0; }
.provider-balances p { font-size:14px; color:var(--text-muted); }
.rewards .provider-balances h2 { display:flex; gap:8px; align-items:center; margin-bottom:6px; }
.provider-balances details { border-top:1px solid var(--border); margin-top:12px; }
.provider-balances summary { display:flex; gap:10px; align-items:center; min-height:60px; padding:10px 0; cursor:pointer; overflow-wrap:anywhere; }
.provider-balances summary::-webkit-details-marker { display:none }
.provider-balances summary span { flex:1; min-width:0; }
.provider-balances summary small { display:block; color:var(--text-muted); margin-top:3px; }
.provider-balances summary b { font-size:17px; font-variant-numeric:tabular-nums; max-width:42%; }
.provider-balances details[open] > summary svg { transform:rotate(90deg); }
.wallet-back { display:inline-flex; align-items:center; min-height:44px; color:inherit; font-weight:600; }
.provider-guide { padding:12px 14px; border-radius:12px; background:color-mix(in srgb,#4586ff 8%,transparent); font-size:14px; }
.provider-guide p { margin:3px 0; line-height:1.5; }
.provider-guide summary, .provider-guide a { display:flex; align-items:center; justify-content:space-between; min-height:44px; padding:6px 0; gap:10px; font-weight:600; color:inherit; overflow-wrap:anywhere; }
.provider-guide small { display:block; margin-top:3px; font-weight:400; color:var(--text-muted); }
.provider-guide svg { flex-shrink:0; }
.provider-balances button { background:none; border:none; color:inherit; text-decoration:underline; cursor:pointer; min-height:44px; }
.rewards { max-width:850px; margin:0 auto; padding-bottom:36px; color:var(--text); }
.wallet-back, header, .archive summary { display:flex; gap:10px; align-items:center; }
.wallet-back { width:fit-content; color:var(--brand-ink); font-size:14px; }
header { margin:18px 0 24px; gap:14px; }
h1 { font-size:clamp(24px,4vw,32px); letter-spacing:-.03em; margin:0; }
p,small { margin:5px 0; color:var(--text-muted); font-size:14px; line-height:1.5; }
.medal,i { display:grid; place-items:center; width:48px; height:48px; border-radius:14px; background:color-mix(in srgb,#e9a810 14%,transparent); color:var(--warning-ink,var(--text)); flex:none; }
i { width:36px; height:36px; border-radius:11px; color:var(--brand-ink); background:color-mix(in srgb,#4586ff 12%,transparent); }
.provider-balances { background:var(--surface); padding:0 18px; }
.provider-balances > p { padding:18px 0; }
.provider-balances > details { margin:0; padding:6px 0; }
.provider-balances > details:first-child { border:0; }
.provider-balances > details[open] { padding-bottom:16px; }
.provider-balances summary b { color:var(--brand-ink); }
.provider-balances summary small, .previous small { display:block; font-size:13px; }
.archive summary { cursor:pointer; min-height:44px; font-weight:600; }
.previous { display:flex; justify-content:space-between; gap:12px; padding:12px 0; border-top:1px solid var(--border); overflow-wrap:anywhere; }
.previous b { flex:none; }
.sign, .archive button, select { margin:10px 0; border-radius:10px; padding:10px 14px; min-height:44px; background:var(--surface); border:1px solid var(--border); color:inherit; cursor:pointer; }
.sign { background:var(--brand); color:white; }
@media(max-width:480px){.provider-balances {padding:0 12px} .provider-balances summary b {font-size:15px} header {align-items:flex-start}}
</style>
