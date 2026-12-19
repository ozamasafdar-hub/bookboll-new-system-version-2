<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import {
  Wallet, RefreshCw, ChevronDown, ChevronRight, Clock3, LockKeyhole, ReceiptText,
  CalendarCheck, Ticket, Dumbbell, CircleHelp, CircleAlert, ArrowUpRight,
  RotateCcw, Trophy, CreditCard, Check, Copy, ShieldCheck
} from 'lucide-vue-next'
import { useRoute } from 'vue-router'
import PersonalPage from '../components/PersonalPage.vue'
import WalletRefundRequests from '../components/WalletRefundRequests.vue'
import { isWhiteLabel } from '../../lib/brand.js'
import { loadNotifications } from '../notifications.js'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { apiFetch } from '../../lib/api.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
import { isHost, movements, paymentRef, walletFilters, walletMoney, walletRows } from '../../lib/myWallet.js'

useSeo({ title: 'My wallet', path: '/my-credit-wallet', noindex: true })
const balances = ref([]), entries = ref([]), loading = ref(false), error = ref('')
const route = useRoute()
const requests = ref([])
const update = ref(null)
const target = computed(() => /^\d+$/.test(String(route.query.refund)) ? String(route.query.refund) : '')
const totals = computed(() => {
  const t = update.value?.totals
  if (t?.remaining_minor == null || t.card_minor == null) return []
  return [
    ['Returned to card', t.card_minor],
    ['Credit left', t.remaining_minor],
    ['Total refunded', t.total_minor],
  ].map(([label, amount]) => [label, walletMoney(amount, t.currency, t.factor)])
})
const currency = ref(''), filter = ref('all'), limit = ref(15)
const copyResult = ref(null)
let request = 0, copyTimer
const balance = computed(() => balances.value.find(b => b.currency === currency.value))
const rows = computed(() => walletRows(entries.value, currency.value))
const filters = computed(() => walletFilters(rows.value))
const filtered = computed(() => filters.value.find(([key]) => key === filter.value)[2])
const visible = computed(() => filtered.value.slice(0,limit.value))
const money = (minor,code = currency.value) => walletMoney(minor,code,code === currency.value ? balance.value?.factor : null)
const date = value => value ? new Date(value).toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'}) : ''
const shortcuts = [
  [CalendarCheck,'Venues','/facilities'], [Ticket,'Events','/games'], [Dumbbell,'Memberships','/memberships']
]
const holds = computed(() => {
  const b = balance.value
  if (!b) return []
  const decisions = rows.value.filter(r => r.info.held)
  const cardOnly = decisions.length && decisions.every(r => r.decision_state === 'card_requested')
  const choiceOnly = decisions.length && decisions.every(r => r.decision_state === 'awaiting_decision')
  return [
    [CreditCard,cardOnly ? 'Card refund requested' : choiceOnly ? 'Awaiting your choice' : 'Pending refunds',b.decision_minor],
    [RotateCcw,'Refunds in progress',b.refund_pending_minor],
    [Clock3,'Pending credit',b.pending_minor],
    [LockKeyhole,'In checkout',b.reserved_minor],
    [CircleAlert,'Balance to recover',b.debt_minor]
  ].filter(([, ,amount]) => amount > 0)
})
const breakdown = computed(() => {
  let refunds = 0, earnings = 0
  for (const row of rows.value) {
    if (!row.info.available) continue
    if (isHost(row)) earnings += Number(row.remaining_minor)
    else if (row.source_type === 'refund_credit') refunds += Number(row.remaining_minor)
  }
  if (earnings + refunds !== balance.value?.available_minor) return []
  return [['Refund credit',refunds],['Host earnings',earnings]].filter(([,v]) => v)
})
function details(entry) {
  const { returned, returning, spent, restoring, locked, held } = entry.info
  return [
    [isHost(entry) ? 'Host earnings' : 'Original refund',entry.amount_minor],
    ['Returned to card',returned],['Returning to card',returning],['Spent',spent],
    ['In checkout',locked],['Returning to wallet',restoring],['Reversed',entry.reversed_minor],
    [held ? 'Reserved for refund' : 'Credit left',entry.remaining_minor]
  ].filter(([,amount],i,list) => i === 0 || i === list.length - 1 || amount > 0)
}
async function copyReference(entry) {
  const current = request
  let ok = true
  try { await navigator.clipboard.writeText(paymentRef(entry.payment_id)) }
  catch { ok = false }
  if (current !== request) return
  clearTimeout(copyTimer)
  copyResult.value = {id:entry.id,ok}
  copyTimer = setTimeout(() => { copyResult.value = null },3000)
}
async function load() {
  const current = ++request
  error.value = ''
  if (!isCustomer.value) { loading.value = false; return }
  loading.value = true
  try {
    const result = await apiFetch('/customer/booking-credits' + (target.value ? '?refund=' + target.value : ''))
    if (current !== request) return
    if (!result.success) throw new Error(result.message || 'Unable to load your wallet.')
    balances.value = result.data.balances
    entries.value = result.data.entries
    update.value = result.data.refund_update || null
    if (update.value && balances.value.some(b => b.currency === update.value.currency)) currency.value = update.value.currency
    requests.value = result.data.refund_requests || []
    if (!balances.value.some(b => b.currency === currency.value)) {
      const initial = balances.value.find(b => b.decision_minor > 0) || balances.value.find(b => b.available_minor > 0) || balances.value[0]
      currency.value = initial?.currency || ''
    }
  } catch (e) { if (current === request) error.value = e.message || 'Unable to load your wallet.' }
  finally { if (current === request) loading.value = false }
}
const retrying = ref(null), retryError = ref(null)
const recovery = computed(() => update.value?.action && entries.value.find(entry =>
  entry.refund_id === update.value.id && entry.recovery_id))
async function showRecovery() {
  const entry = recovery.value
  if (!entry) return
  currency.value = entry.currency
  filter.value = 'all'
  await nextTick()
  limit.value = Math.max(limit.value, rows.value.findIndex(row => row.id === entry.id) + 1)
  await nextTick()
  const panel = document.getElementById('wallet-entry-' + entry.id)
  if (!panel) return
  panel.open = true
  panel.querySelector('summary')?.focus({ preventScroll:true })
  panel.scrollIntoView({ block:'center' })
}
async function recoverCredit(entry) {
  if (retrying.value || !entry.recovery_id) return
  retrying.value = entry.id
  retryError.value = null
  try {
    const response = await apiFetch('/customer/booking-credits/card-returns/'+entry.recovery_id+'/retry',{
      method:'POST', body:{ confirmed:true, destination:'credit', amount_minor:entry.amount_minor, currency:entry.currency }
    })
    if (!response.success) throw new Error()
  } catch {
    retryError.value = entry.id
  } finally {
    await load()
    loadNotifications(customer.value?.id)
    retrying.value = null
  }
}
function choiceSaved(result) {
  requests.value = requests.value.filter(item => item.id !== result.id)
  currency.value = result.currency
  filter.value = 'all'
  load()
  loadNotifications(customer.value?.id)
}
watch([() => customer.value?.id,target], () => {
  update.value = null
  requests.value = []
  balances.value = []; entries.value = []; currency.value = ''; filter.value = 'all'; copyResult.value = null
  load()
}, { immediate: true })
watch(currency, () => { filter.value = 'all' })
watch([currency,filter], () => { limit.value = 15 })
onBeforeUnmount(() => { request++; clearTimeout(copyTimer) })
</script>

<template>
  <PersonalPage class="wallet-page" title="My wallet">
    <template #actions>
      <button v-if="isCustomer" class="personal-button refresh" aria-label="Refresh" :disabled="loading" @click="load">
        <RefreshCw :size="16" :class="{ spin:loading }" /><span>Refresh</span>
      </button>
    </template>
    <section v-if="!isCustomer" class="personal-empty">
      <Wallet :size="40"/><h2>Your Bookboll credit</h2><p>Sign in to see your balance, refunds and host earnings.</p>
      <button class="personal-button primary" @click="ensureSignedIn()">Sign in</button>
    </section>
    <div v-else class="mw" :aria-busy="loading">
      <WalletRefundRequests :key="customer.id" :requests="requests" :loading="loading" :target="String($route.query.refund || '')"
        @saved="choiceSaved" @reload="load"/>
      <section v-if="update && update.event !== 'refund_choice'" class="refund-update" aria-live="polite">
        <header>
          <CircleAlert v-if="update.action" :size="20" class="attention"/>
          <CreditCard v-else-if="['refund_sent','refund_requested'].includes(update.event)" :size="20"/>
          <Clock3 v-else-if="['refund_delayed','refund_check'].includes(update.event)" :size="20"/>
          <Wallet v-else :size="20"/>
          <h2>{{ update.title }}</h2>
          <strong>{{ walletMoney(update.amount_minor, update.currency) }}</strong>
        </header>
        <small v-if="update.payment_ids?.length">{{ update.payment_ids.map(paymentRef).join(' · ') }}</small>
        <p>{{ update.message }}</p>
        <button v-if="recovery" class="personal-button primary" :disabled="loading" @click="showRecovery">
          Review refund options <ChevronRight :size="16"/>
        </button>
        <dl v-if="totals.length" aria-label="All refunds for this payment">
          <div v-for="[label,amount] in totals" :key="label"><dt>{{ label }}</dt><dd>{{ amount }}</dd></div>
        </dl>
        <small v-if="update.partial">Totals include all refunds for this payment.</small>
      </section>
      <router-link v-if="!isWhiteLabel" class="wallet-rewards" to="/my-wallet/rewards">
        <Trophy :size="21" aria-hidden="true" /><span>My rewards<small>Points and discounts by business</small></span><ChevronRight :size="18" />
      </router-link>
      <div v-if="error" class="notice" role="alert">
        <CircleAlert :size="19"/><div><strong>Couldn’t refresh your wallet</strong>
          <p>{{ balances.length ? 'The amounts below may be out of date.' : error }}</p></div>
        <button class="personal-button" :disabled="loading" @click="load">Try again</button>
      </div>
      <div v-if="loading && !balances.length" class="loading" role="status"><RefreshCw :size="20" class="spin"/>Loading wallet…</div>
      <div v-else-if="!error || balances.length" class="wallet-layout">
        <section class="balance" aria-label="Bookboll credit">
          <div class="pitch">
            <svg class="court" viewBox="0 0 230 280" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <rect x="6" y="6" width="218" height="268" rx="4"/><path d="M6 140h218M61 6v53h108V6M61 274v-53h108v53M88 6v19h54V6M88 274v-19h54v19"/>
              <circle cx="115" cy="140" r="34"/><circle cx="115" cy="140" r="3" fill="currentColor"/>
              <path d="M92 59q23 28 46 0M92 221q23-28 46 0"/>
            </svg>
            <div class="balance-head">
              <Wallet :size="22"/>Bookboll credit
              <label v-if="balances.length > 1" class="currency">
                <span aria-hidden="true">{{ currency }}</span>
                <select v-model="currency" aria-label="Wallet currency">
                  <option v-for="b in balances" :key="b.currency" :value="b.currency">{{ b.currency }}{{ b.decision_minor ? ' · Pending refund' : '' }}</option>
                </select><ChevronDown :size="15"/>
              </label>
            </div>
            <div class="amount" aria-live="polite">
              <span>Available to spend</span>
              <strong>{{ balance ? money(balance.available_minor) : 'No credit yet' }}</strong>
            </div>
            <dl v-if="breakdown.length" class="sources">
              <div v-for="[label,amount] in breakdown" :key="label"><dt>{{ label }}</dt><dd>{{ money(amount) }}</dd></div>
            </dl>
            <p v-else>{{ balance ? 'Use credit at checkout in ' + currency + '.' : 'Refunds and host earnings will appear here.' }}</p>
          </div>
          <dl v-if="holds.length" class="holds">
            <div v-for="[icon,label,amount] in holds" :key="label"><dt><component :is="icon" :size="16"/>{{ label }}</dt><dd>{{ money(amount) }}</dd></div>
          </dl>
          <nav class="shortcuts" aria-label="Use Bookboll credit">
            <router-link v-for="[icon,label,to] in shortcuts" :key="to" :to="to"><component :is="icon" :size="20"/>{{ label }}</router-link>
          </nav>
        </section>
        <section class="activity" aria-labelledby="activity-title">
          <header><h2 id="activity-title">Wallet activity</h2><span v-if="currency">{{ currency }}</span></header>
          <div v-if="rows.length" class="filters" role="group" aria-label="Filter wallet activity">
            <button v-for="[key,label,items] in filters" v-show="key !== 'pending' || items.length || filter === key" :key="key" :aria-pressed="filter === key" @click="filter=key">{{ label }}</button>
          </div>
          <div v-if="!filtered.length" class="empty">
            <ReceiptText :size="30"/><h3>{{ filter === 'all' ? 'No wallet activity yet' : 'No matching activity' }}</h3>
            <p v-if="filter === 'all'">You’ll see refunds, host earnings and how you spend your credit here.</p>
            <button v-else class="personal-button" @click="filter='all'">Show all activity</button>
          </div>
          <details v-for="entry in visible" :key="entry.id" :id="'wallet-entry-' + entry.id" class="entry">
            <summary>
              <span class="origin" :class="{host:isHost(entry)}"><component :is="isHost(entry) ? Trophy : RotateCcw" :size="19"/></span>
              <span class="identity">
                <strong>{{ isHost(entry) ? 'Host earnings' : 'Payment refund' }}</strong>
                <span class="context">{{ isHost(entry) ? entry.title : entry.payment_id ? paymentRef(entry.payment_id) : 'Credit #' + entry.id }}</span>
              </span>
              <span class="value"><strong :class="{ reversed:entry.info.reversed }">{{ money(entry.amount_minor) }}</strong>
                <small v-if="!entry.info.held && entry.remaining_minor > 0 && entry.remaining_minor < entry.amount_minor">{{ money(entry.remaining_minor) }} left</small>
              </span>
              <span class="meta"><span :class="['state',entry.info.tone]">{{ entry.info.label }}</span>{{ date(entry.created_at) }}</span>
              <ChevronDown class="disclose" :size="17"/>
            </summary>
            <div class="expanded">
              <dl>
                <div v-for="[label,amount] in details(entry)" :key="label"><dt>{{ label }}</dt><dd>{{ money(amount) }}</dd></div>
              </dl>
              <p v-if="entry.state==='on_hold' || entry.decision_state==='needs_review'">This credit is on hold while Bookboll reviews it.</p>
              <p v-else-if="entry.decision_state==='awaiting_decision'">This refund is set aside until you choose where it goes.</p>
              <p v-else-if="entry.decision_state==='card_requested'">Reserved for your original card. We’ll send the refund automatically.</p>
              <p v-else-if="entry.decision_state==='card_processing'">Waiting for confirmation from Stripe. Your refund is protected.</p>
              <p v-else-if="entry.decision_state==='card_returned'">Stripe confirmed your refund. Your bank may take a few days to show it.</p>
              <div v-else-if="entry.decision_state==='card_failed'">
                <p>The card refund didn’t go through. Your money is still reserved.</p>
                <template v-if="entry.recovery_id">
                  <p>You can accept Bookboll credit instead. This is final. For help with a card refund, contact support.</p>
                  <button class="personal-button primary" :disabled="!!retrying" @click="recoverCredit(entry)">
                    <Wallet :size="16"/>{{ retrying===entry.id ? 'Checking with Stripe…' : 'Accept Bookboll credit' }}
                  </button>
                </template>
                <p v-else>Contact support with your payment reference for help.</p>
                <p role="alert" v-if="retryError===entry.id">We couldn’t confirm your choice. Refresh your wallet to check its status.</p>
              </div>
              <p v-else-if="entry.decision_state==='credit_accepted'">You chose Bookboll credit. This choice is final.</p>
              <p v-else-if="entry.state==='pending' && !isHost(entry)">Your credit is still processing.</p>
              <p v-if="isHost(entry)">{{ entry.state === 'pending' ? 'Available after the event ends and payments clear. ' : '' }}Host earnings can only be spent on Bookboll.</p>
              <ul v-if="entry.uses?.length || entry.bank_refunds?.length" aria-label="Credit history">
                <li v-for="move in movements(entry)" :key="move.key">
                  <span>{{ move.label }}<small>{{ date(move.created_at) }}{{ move.detail ? ' · ' + move.detail : '' }}</small></span>
                  <b>{{ money(move.amount_minor,move.currency || entry.currency) }}</b>
                </li>
              </ul>
              <footer>
                <span>Credit #{{ entry.id }}</span>
                <button v-if="entry.payment_id" :aria-label="'Copy payment reference ' + paymentRef(entry.payment_id)" @click="copyReference(entry)">
                  {{ paymentRef(entry.payment_id) }}<Check v-if="copyResult?.id === entry.id && copyResult.ok" :size="15"/><Copy v-else :size="15"/>
                </button>
                <router-link v-if="entry.event_id" :to="'/games/'+entry.event_id">View event <ArrowUpRight :size="15"/></router-link>
              </footer>
              <small v-if="copyResult?.id === entry.id" role="status">{{ copyResult.ok ? 'Reference copied' : 'Select the payment reference to copy it manually.' }}</small>
            </div>
          </details>
          <button v-if="visible.length < filtered.length" class="more" @click="limit += 15">Show more activity <ChevronDown :size="16"/></button>
        </section>
        <aside class="help">
          <details>
            <summary><ShieldCheck :size="18"/>How credit works<ChevronRight :size="16"/></summary>
            <p>Choose credit at checkout for bookings, events and memberships in the same currency. Automatic renewals still need a saved card.</p>
            <p>Host earnings become available after the event ends and payments clear. They can’t be withdrawn. Rewards points are separate.</p>
          </details>
          <details>
            <summary><CircleHelp :size="18"/>Refund help<ChevronRight :size="16"/></summary>
            <p>Choose where to receive eligible refunds above. Once accepted, credit stays in your wallet.</p>
            <p>For older unused credit, send support the reference from your refund.</p>
            <a href="https://ig.me/m/bookboll.qa" target="_blank" rel="noopener noreferrer">Contact Bookboll on Instagram <ArrowUpRight :size="15"/></a>
          </details>
        </aside>
      </div>
    </div>
  </PersonalPage>
</template>

<style scoped>
.refund-update { padding:16px; margin-bottom:14px; border-radius:14px; border:1px solid var(--border); background:var(--surface); overflow-wrap:anywhere }
.refund-update header { display:flex; align-items:center; flex-wrap:wrap; gap:8px; color:var(--brand-ink) }
.refund-update header .attention { color:var(--warning-ink) }
.refund-update h2 { font-size:16px; margin:0; flex:1 1 145px; color:var(--text) }
.refund-update p,.refund-update small,.refund-update dt { color:var(--text-muted); font-size:13px }
.refund-update button { margin-top:10px }
.mw .refund-update p { margin:6px 0 0 }
.mw .refund-update dl { display:flex; flex-wrap:wrap; gap:10px 16px; border-top:1px solid var(--border); margin:12px 0 0; padding-top:12px }
.refund-update dl div { flex:1 1 150px; min-width:0 }
.mw .refund-update dd { margin:2px 0 0; font-weight:700; text-align:start }
.refund-update small { display:block; margin-top:8px }
@media(max-width:600px){.refund-update dl div { flex-basis:100%; display:flex; justify-content:space-between; align-items:baseline; gap:10px }}
.wallet-rewards { display:flex; align-items:center; gap:12px; padding:14px 16px; border:1px solid var(--border); border-radius:14px; background:color-mix(in srgb,#f59e0b 8%,transparent); color:inherit; font-weight:700; margin-bottom:14px; }
.wallet-rewards span { flex:1 }
.wallet-rewards > svg:first-child { color:var(--warning-ink,var(--text)); }
.wallet-rewards:focus-visible { outline:3px solid var(--brand-ink); outline-offset:3px; }
.wallet-rewards small { display:block; font-weight:400; margin-top:3px; color:var(--text-muted); }
.wallet-rewards:hover { border-color:currentColor }
.wallet-page :deep(.personal-header) { align-items:center; margin-bottom:16px }
.mw { font-variant-numeric:tabular-nums; line-height:1.45; font-size:14px; color:var(--text) }
.mw :is(h2,h3,p,dl,dd,ul) { margin:0 }
.mw :is(button,select) { font:inherit; cursor:pointer }
.mw :is(button,a,summary,select):focus-visible { outline:2px solid var(--brand-ink); outline-offset:-3px }
.mw :is(a,button) { text-decoration:none }
.mw svg { flex:none }
.mw :is(dt,dd,li,footer,strong,p) { overflow-wrap:anywhere }
.mw summary { list-style:none; cursor:pointer }
.mw summary::-webkit-details-marker { display:none }
.wallet-layout { display:grid; grid-template-columns:minmax(320px,36%) minmax(0,1fr); grid-template-rows:auto 1fr; gap:16px 24px; align-items:start }
.wallet-layout > * { min-width:0; background:var(--surface); border:1px solid var(--border); border-radius:18px; overflow:hidden }
.balance { grid-column:1 }
.pitch { isolation:isolate; overflow:hidden; position:relative; margin:-1px; border-radius:18px 18px 0 0; background:linear-gradient(118deg,#113394,#1548cb 60%,#155bcb); color:white; padding:22px 24px }
.court { position:absolute; z-index:-1; color:#83c5ff; opacity:.32; width:68%; right:-27%; top:50%; transform:translateY(-50%) rotate(28deg); pointer-events:none }
.balance-head,.mw dt,.currency,.holds>div,.expanded dl>div,.expanded footer,.help summary,.expanded li,.activity header,.notice,.loading,.more { display:flex; align-items:center; gap:9px }
.balance-head { font-weight:650; min-height:38px; font-size:15px }
.currency { position:relative; margin-inline-start:auto; flex:none; padding:0 11px; min-height:42px; background:#153d9a; border:1px solid #ffffff80; border-radius:9px; font-size:14px }
.currency select { position:absolute; inset:0; width:100%; height:100%; opacity:0 }
.currency:focus-within { outline:2px solid white; outline-offset:2px }
.currency option { background:var(--surface); color:var(--text) }
.currency svg { pointer-events:none }
.amount { margin:23px 0 14px }
.amount span,.pitch p,.sources dt { color:#e3eeff; font-size:13px }
.amount strong { font-size:clamp(28px,3vw,38px); display:block; line-height:1.2; letter-spacing:-.035em; margin-top:4px }
.sources { display:flex; gap:12px 22px; flex-wrap:wrap; padding-top:12px; border-top:1px solid #ffffff40 }
.sources dd { font-size:15px; font-weight:650 }
.holds { padding:10px 20px; font-size:13px; background:var(--warning-bg); color:var(--warning-ink) }
.holds>div,.expanded dl>div,.expanded li,.activity header { justify-content:space-between }
.holds>div { padding:6px 0 }
.mw dd,.expanded li b { font-weight:650; text-align:end }
.shortcuts { display:grid; grid-template-columns:1fr 1fr 1.25fr; padding:10px 6px }
.shortcuts a { display:grid; justify-items:center; gap:6px; color:var(--text); font-weight:600; font-size:13px; padding:8px 0; border-radius:10px }
.shortcuts svg,.help summary>svg:first-child { color:var(--brand-ink) }
.shortcuts a:hover { background:var(--brand-tint) }
.help details+details,.entry { border-top:1px solid var(--border) }
.help summary { padding:16px 20px; font-weight:600 }
.help summary>svg:last-child { margin-inline-start:auto; color:var(--text-muted) }
.help details[open] summary>svg:last-child { transform:rotate(90deg) }
.help p { font-size:13px; color:var(--text-secondary); padding:0 20px 14px; line-height:1.6 }
.help a,.expanded :is(button,a),.more { display:inline-flex; gap:6px; align-items:center; color:var(--brand-ink); background:transparent; border:none; font-weight:650; min-height:44px; padding:0 }
.help a { margin:-6px 20px 10px; font-size:13px }
.activity { grid-column:2; grid-row:1/3; --pad:22px }
.activity header { padding:20px var(--pad) 12px }
.activity h2 { font-size:19px; letter-spacing:-.02em }
.activity header span { color:var(--text-muted); font-weight:600; font-size:13px }
.filters { display:flex; flex-wrap:wrap; gap:4px; padding:0 var(--pad) 14px }
.filters button { padding:0 14px; min-height:42px; color:var(--text-secondary); background:none; border:0; border-radius:10px; font-size:13px; font-weight:600 }
.filters button[aria-pressed=true] { color:var(--brand-ink); background:var(--brand-tint) }
.entry summary { display:grid; grid-template-columns:40px minmax(0,1fr) auto 18px; align-items:center; gap:6px 13px; padding:18px var(--pad) }
.entry summary:hover,.help summary:hover,.filters button[aria-pressed=false]:hover { background:var(--canvas) }
.origin { align-self:start; grid-row:1/3; display:grid; place-items:center; color:var(--info-ink); background:var(--info-bg); width:40px; aspect-ratio:1; border-radius:50% }
.origin.host { color:var(--violet-ink); background:var(--violet-bg) }
.identity { min-width:0 }
.context,.value small,.expanded li small { display:block; color:var(--text-muted); font-size:12px; margin-top:3px }
.context { white-space:nowrap; overflow:hidden; text-overflow:ellipsis }
.entry[open] .context { white-space:normal; overflow-wrap:anywhere }
.value { text-align:end; align-self:start; max-width:16ch }
.value strong { font-size:15px }
.value .reversed { color:var(--text-muted); text-decoration:line-through }
.meta { grid-column:2/4; display:flex; flex-wrap:wrap; align-items:center; gap:5px 9px; font-size:12px; color:var(--text-muted) }
.state { padding:3px 8px; border-radius:6px; font-weight:600 }
.state.neutral { background:var(--bg); color:var(--text-secondary) }
.state.success { background:var(--success-bg); color:var(--success-ink) }
.state.warning { background:var(--warning-bg); color:var(--warning-ink) }
.state.info { background:var(--info-bg); color:var(--info-ink) }
.disclose { grid-column:4; grid-row:1/3; color:var(--text-muted) }
.entry[open] .disclose { transform:rotate(180deg) }
.expanded { margin:0 var(--pad) 12px; font-size:13px }
.expanded .personal-button.primary { padding:0 16px; min-height:44px; gap:8px }
.expanded dl { padding:14px 16px; background:var(--canvas); border:1px solid var(--border); border-radius:12px }
.expanded dl>div+div { margin-top:8px }
.expanded dl>div:last-child { border-top:1px solid var(--border); padding-top:10px; font-weight:650 }
.expanded p { margin:12px 0 4px; color:var(--text-secondary) }
.expanded ul { list-style:none; padding:0 }
.expanded li { padding:12px 0; border-bottom:1px solid var(--border) }
.expanded footer { color:var(--text-muted); gap:0 16px; flex-wrap:wrap; margin-top:5px }
.expanded footer a { margin-inline-start:auto }
.more { width:100%; min-height:52px; justify-content:center; border-top:1px solid var(--border) }
.empty { padding:32px 18px 42px; text-align:center }
.empty svg { color:var(--text-muted) }
.empty h3 { font-size:16px; margin:12px 0 }
.empty p { max-width:38ch; color:var(--text-secondary); margin:auto }
.loading { justify-content:center; padding:56px 0 }
.notice { flex-wrap:wrap; color:var(--danger-ink); background:var(--danger-bg); border:1px solid var(--danger-border); padding:16px; margin-bottom:16px; border-radius:12px }
.spin { animation:turn 1s linear infinite }
@keyframes turn { to { transform:rotate(360deg) } }
@media(prefers-reduced-motion:reduce) { .spin { animation:none } }
@media(max-width:860px) {
  .wallet-layout { grid-template-columns:minmax(0,1fr); grid-template-rows:auto; gap:16px }
  .activity { grid-area:auto }
  .court { width:260px; right:-86px }
}
@media(max-width:760px) {
  .wallet-page :deep(.personal-header) { flex-direction:row; flex-wrap:wrap; gap:8px; margin-bottom:12px }
  .wallet-page :deep(.personal-actions) { width:auto; gap:6px }
  .wallet-page :deep(.personal-actions button) { padding:8px 10px; font-size:13px }
  .wallet-page :deep(.personal-nav) { margin-bottom:16px; padding-bottom:8px }
  .pitch { padding:14px 18px 19px }
  .amount { margin:13px 0 10px }
  .amount strong { font-size:31px }
  .activity { --pad:15px }
  .activity header { padding-top:16px }
  .filters { gap:2px; padding-bottom:10px }
  .filters button { min-height:44px; font-size:12px; padding:0 9px }
  .entry summary { grid-template-columns:34px minmax(0,1fr) auto 15px; gap:7px 9px; padding-block:15px }
  .origin { width:34px }
  .value { max-width:12ch }
  .value strong { font-size:14px }
  .shortcuts a { font-size:12px }
}
@media(max-width:480px) {
  .wallet-page :deep(.personal-actions .refresh) { min-width:44px; justify-content:center }
  .refresh span { display:none }
}
@media(max-width:360px) {
  .entry summary { grid-template-columns:32px minmax(0,1fr) 16px }
  .origin,.disclose { grid-row:1/4 }
  .disclose { grid-column:3 }
  .value { grid-column:2; display:flex; flex-wrap:wrap; gap:2px 9px; align-items:baseline; max-width:none; text-align:start }
  .value small { margin:0 }
  .meta { grid-column:2 }
}
</style>
