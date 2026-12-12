<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Wallet, RefreshCw, ArrowDownLeft, ArrowUpRight, ChevronDown, Clock3, LockKeyhole, ReceiptText, Instagram, CalendarCheck, Info, ShieldCheck } from 'lucide-vue-next'
import PersonalPage from '../components/PersonalPage.vue'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { apiFetch } from '../../lib/api.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'

useSeo({ title: 'My credit wallet', path: '/my-credit-wallet', noindex: true })
const balances = ref([]), entries = ref([]), loading = ref(false), error = ref('')
const currency = ref(''), filter = ref('all'), limit = ref(15)
let request = 0
const balance = computed(() => balances.value.find(b => b.currency === currency.value))
const filtered = computed(() => entries.value.filter(e => e.currency === currency.value && (filter.value === 'all' || status(e).key === filter.value)))
const visible = computed(() => filtered.value.slice(0, limit.value))
function money(minor, code = currency.value) {
  const formatter = new Intl.NumberFormat(undefined, { style: 'currency', currency: code || 'AUD', currencyDisplay: 'code' })
  return formatter.format(Number(minor || 0) / 10 ** formatter.resolvedOptions().maximumFractionDigits)
}
function date(value) { return value ? new Date(value).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '' }
function paymentRef(id) { return `PAY-${String(id).padStart(6, '0')}` }
function status(entry) {
  if (entry.state === 'on_hold') return { key: 'pending', label: 'On hold', tone: 'pending' }
  if (entry.state === 'pending') return { key: 'pending', label: 'Under process', tone: 'pending' }
  if (!Number(entry.remaining_minor)) return { key: 'used', label: 'No credit remaining', tone: 'neutral' }
  if (entry.state === 'adjusted') return { key: 'adjusted', label: 'Adjusted', tone: 'neutral' }
  return { key: 'available', label: 'Available', tone: 'available' }
}
const useLabel = state => ({ reserved: 'Reserved in checkout', spent: 'Paid with credit', refund_pending: 'Credit return processing', returned: 'Credit returned', released: 'Checkout reservation released' }[state] || 'Credit activity')
const refundLabel = state => ({ succeeded: 'Refunded to original payment method', failed: 'Refund failed · credit restored', canceled: 'Refund cancelled · credit restored', pending: 'Bank refund pending', processing: 'Bank refund processing' }[state] || 'Bank refund processing')
async function load() {
  const current = ++request
  if (!isCustomer.value) { balances.value = []; entries.value = []; error.value = ''; loading.value = false; return }
  loading.value = true; error.value = ''
  try {
    const result = await apiFetch('/customer/booking-credits')
    if (current !== request) return
    if (!result.success) throw new Error(result.message || 'Your credit wallet could not be loaded.')
    balances.value = result.data?.balances || []
    entries.value = [...(result.data?.entries || [])].sort((a, b) => new Date(b.created_at) - new Date(a.created_at) || b.id - a.id)
    if (!balances.value.some(b => b.currency === currency.value)) currency.value = balances.value[0]?.currency || ''
  } catch (e) { if (current === request) error.value = e.message || 'Your credit wallet could not be loaded.' }
  finally { if (current === request) loading.value = false }
}
watch(() => customer.value?.id, () => { balances.value = []; entries.value = []; currency.value = ''; load() }, { immediate: true })
watch([currency, filter], () => { limit.value = 15 })
onBeforeUnmount(() => { request++ })
</script>

<template>
  <PersonalPage title="My credit wallet" description="Your Bookboll credit, ready for your next visit.">
    <template #actions><button v-if="isCustomer" class="personal-button" :disabled="loading" @click="load"><RefreshCw :size="17" :class="{ 'cw-spin': loading }" />Refresh</button></template>
    <section v-if="!isCustomer" class="personal-empty"><Wallet :size="40" /><h2>Your credit, all in one place</h2><p>Sign in to view your balance and credit activity.</p><button class="personal-button primary" @click="ensureSignedIn()">Sign in</button></section>
    <div v-else class="cw" :aria-busy="loading">
      <div v-if="error" class="cw-error" role="alert"><Info :size="20" /><div><strong>We couldn’t refresh your wallet</strong><p>{{ error }}</p><button class="personal-button" :disabled="loading" @click="load">Try again</button></div></div>
      <div v-if="loading && !balances.length" class="cw-loading" role="status"><RefreshCw :size="22" class="cw-spin" />Loading your credit wallet…</div>
      <template v-else-if="!error || balances.length">
        <div class="cw-overview">
          <section class="cw-balance" aria-label="Credit balance">
            <div class="cw-balance-heading"><span class="cw-wallet-icon"><Wallet :size="23" /></span><strong>Bookboll credit</strong><ShieldCheck :size="20" /></div>
            <div v-if="balances.length > 1" class="cw-currencies" aria-label="Wallet currency"><button v-for="item in balances" :key="item.currency" :aria-pressed="currency === item.currency" @click="currency = item.currency">{{ item.currency }}</button></div>
            <div class="cw-available"><span>Available to spend</span><strong v-if="balance">{{ money(balance.available_minor) }}</strong><strong v-else>No credit yet</strong><p>Refunds and eligible event earnings appear here.</p></div>
            <dl v-if="balance && (balance.pending_minor || balance.reserved_minor || balance.refund_pending_minor || balance.debt_minor)" class="cw-pending">
              <div v-if="balance.pending_minor"><dt><Clock3 :size="15" />Under process</dt><dd>{{ money(balance.pending_minor) }}</dd></div>
              <div v-if="balance.reserved_minor"><dt><LockKeyhole :size="15" />Reserved in checkout</dt><dd>{{ money(balance.reserved_minor) }}</dd></div>
              <div v-if="balance.refund_pending_minor"><dt><RefreshCw :size="15" />Credit return processing</dt><dd>{{ money(balance.refund_pending_minor) }}</dd></div>
              <div v-if="balance.debt_minor"><dt><Info :size="15" />Balance to recover</dt><dd>{{ money(balance.debt_minor) }}</dd></div>
            </dl>
            <router-link to="/facilities" class="cw-spend"><CalendarCheck :size="18" />Find a venue<ArrowUpRight :size="18" /></router-link>
          </section>
          <aside class="cw-guidance">
            <section class="cw-use"><h2><Wallet :size="19" />Using your credit</h2><p>Use credit for bookings, events and memberships. Choose it at checkout in the same currency as your payment.</p><div class="cw-note"><ShieldCheck :size="16" /><span>Automatic memberships also need a saved card for future payments.</span></div></section>
            <details class="cw-help"><summary><Clock3 :size="19" /><span>When is credit available?</span><ChevronDown :size="17" /></summary><div class="cw-help-body"><p>Event earnings become available after the event ends and payment funds clear. Any pending or reserved credit is shown separately from your available balance.</p><p>Money collected on arrival stays with you. Rewards points are separate from credit.</p></div></details>
            <details class="cw-help"><summary><Instagram :size="19" /><span>Need help with a refund?</span><ChevronDown :size="17" /></summary><div class="cw-help-body cw-contact"><div><p>For unused refund credit, send our team your original payment reference. Open a credit activity entry below to find it.</p><a href="https://ig.me/m/bookboll.qa" target="_blank" rel="noopener noreferrer">Contact Bookboll <ArrowUpRight :size="16" /><span class="cw-sr">on Instagram, opens a new tab</span></a><small>@bookboll.qa · Event earnings cannot be withdrawn.</small></div></div></details>
          </aside>
        </div>

        <section class="cw-activity" aria-labelledby="credit-activity-title">
          <header class="cw-activity-heading"><div><h2 id="credit-activity-title">Credit activity</h2><p>Latest first. Open an entry to see how its credit was used.</p></div><span v-if="currency" class="cw-currency-label">{{ currency }}</span></header>
          <div v-if="entries.length" class="cw-filters" aria-label="Credit activity filter"><button v-for="item in [{ key:'all',label:'All activity' },{ key:'available',label:'Available' },{ key:'pending',label:'Under process' }]" :key="item.key" :aria-pressed="filter === item.key" @click="filter = item.key">{{ item.label }}</button></div>
          <div v-if="!filtered.length" class="cw-empty"><ReceiptText :size="32" /><h3>{{ entries.length ? 'No matching credit' : 'Your credit story starts here' }}</h3><p>{{ entries.length ? 'Choose another filter or currency to see more activity.' : 'When credit is added to your wallet, you’ll find the amount, status and payment reference here.' }}</p><button v-if="filter !== 'all'" class="personal-button" @click="filter = 'all'">Show all activity</button></div>
          <div v-else class="cw-entries">
            <details v-for="entry in visible" :key="entry.id" class="cw-entry">
              <summary><span class="cw-entry-icon"><ArrowDownLeft :size="21" /></span><span class="cw-entry-main"><strong>{{ entry.title }}</strong><span>{{ date(entry.created_at) }}<span :class="['cw-status',status(entry).tone]">{{ status(entry).label }}</span></span></span><span class="cw-entry-amount"><strong>{{ money(entry.remaining_minor,entry.currency) }}</strong><small>remaining</small></span><ChevronDown :size="17" class="cw-chevron" /></summary>
              <div class="cw-detail">
                <dl><div><dt>Credit received</dt><dd>{{ money(entry.amount_minor,entry.currency) }}</dd></div><div v-if="entry.reversed_minor"><dt>Adjustment</dt><dd>−{{ money(entry.reversed_minor,entry.currency) }}</dd></div><div><dt>Credit reference</dt><dd>#{{ entry.id }}</dd></div><div v-if="entry.payment_id"><dt>Original payment</dt><dd>{{ paymentRef(entry.payment_id) }}</dd></div></dl>
                <p v-if="entry.state === 'on_hold'" class="cw-detail-note"><LockKeyhole :size="16" />This credit is on hold. Contact Bookboll for help.</p>
                <p v-else-if="entry.state === 'pending'" class="cw-detail-note"><Clock3 :size="16" />{{ entry.banked ? `Available after ${date(entry.available_at)} when eligibility checks are complete.` : 'Waiting for the event to finish and payment funds to clear.' }}</p>
                <div v-if="entry.uses?.length || entry.bank_refunds?.length" class="cw-movements"><h3>Activity for this credit</h3><article v-for="use in entry.uses" :key="`use-${use.id}`"><span><strong>{{ useLabel(use.state) }}</strong><small>{{ date(use.created_at) }}<template v-if="use.booking_id"> · Booking #{{ use.booking_id }}</template><template v-else-if="use.title"> · {{use.title}}</template></small></span><b>{{ money(use.amount_minor,entry.currency) }}</b></article><article v-for="refund in entry.bank_refunds" :key="`refund-${refund.id}`"><span><strong>{{ refundLabel(refund.status) }}</strong><small>{{ date(refund.created_at) }}</small></span><b>{{ money(refund.amount_minor,refund.currency) }}</b></article></div>
                <router-link v-if="entry.event_id" :to="`/games/${entry.event_id}`" class="cw-record-link">View event<ArrowUpRight :size="15" /></router-link>
              </div>
            </details>
          </div>
          <button v-if="visible.length < filtered.length" class="cw-more" @click="limit += 15">Show more activity<ChevronDown :size="17" /></button>
        </section>
      </template>
    </div>
  </PersonalPage>
</template>

<style scoped>
.cw{--wallet-navy:#142b43;--wallet-blue:#1b66ff;--wallet-mint:#b8eddb;min-width:0}.cw-overview{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:28px;margin-bottom:32px}.cw h2{font-size:18px;line-height:1.4;margin:0}.cw p{line-height:1.65}.cw svg{flex-shrink:0}.cw button,.cw a{font:inherit}.cw button:disabled{opacity:.6;cursor:wait}.cw-balance{background:var(--wallet-navy);color:#fff;border-radius:22px;padding:28px;display:flex;flex-direction:column;min-width:0}.cw-balance-heading{display:flex;align-items:center;gap:12px;font-size:16px}.cw-balance-heading>svg{margin-inline-start:auto;color:var(--wallet-mint)}.cw-wallet-icon{width:42px;height:42px;display:grid;place-items:center;background:#ffffff14;border:1px solid #ffffff26;border-radius:13px;color:var(--wallet-mint)}.cw-currencies{display:flex;gap:7px;flex-wrap:wrap;margin-top:22px}.cw-currencies button{border:1px solid #ffffff40;color:#d2dfed;background:transparent;min-height:40px;padding:7px 13px;border-radius:8px;cursor:pointer;font-size:13px;font-weight:650}.cw-currencies button[aria-pressed=true]{background:#fff;color:var(--wallet-navy);border-color:#fff}.cw-available{padding:28px 0 24px}.cw-available>span{display:block;font-size:14px;color:#c8d8e9}.cw-available>strong{display:block;font-size:clamp(28px,4vw,42px);font-variant-numeric:tabular-nums;letter-spacing:-1px;line-height:1.25;margin-top:8px;overflow-wrap:anywhere}.cw-available p{margin:9px 0 0;color:#c8d8e9;font-size:13px}.cw-pending{border-top:1px solid #ffffff26;padding:15px 0;margin:0;display:grid;gap:13px}.cw-pending>div,.cw-detail dl>div{display:flex;justify-content:space-between;gap:16px}.cw-pending dt{display:flex;gap:7px;align-items:center;font-size:13px;color:#d8e4ef}.cw-pending dd{font-size:13px;font-weight:650;margin:0;text-align:end}.cw-spend{margin-top:auto;min-height:46px;display:flex;align-items:center;gap:10px;padding:10px 15px;border-radius:10px;background:#fff;color:var(--wallet-navy);text-decoration:none;font-weight:700!important;font-size:14px!important}.cw-spend>svg:last-child{margin-inline-start:auto}.cw-guidance{display:flex;flex-direction:column;justify-content:center;gap:22px;min-width:0}.cw-use h2{display:flex;align-items:center;gap:9px}.cw-use h2 svg{color:var(--brand-ink)}.cw-use p,.cw-contact p{font-size:14px;color:var(--text-muted);margin:10px 0 14px}.cw-note{display:flex;gap:9px;font-size:12px;line-height:1.6;color:var(--text-muted)}.cw-note svg{margin-top:2px}.cw-contact{display:flex;align-items:flex-start;gap:13px;border-top:1px solid var(--border);padding-top:22px}.cw-instagram{display:grid;place-items:center;width:42px;height:42px;border-radius:13px;background:var(--surface);border:1px solid var(--border);color:var(--brand-ink);flex-shrink:0}.cw-contact a{display:inline-flex;align-items:center;gap:8px;min-height:44px;padding:8px 16px;border-radius:9px;background:var(--brand);color:#fff;font-size:14px;font-weight:650;text-decoration:none}.cw-contact small{display:block;margin-top:10px;font-size:12px;line-height:1.6;color:var(--text-muted)}.cw-activity{border:1px solid var(--border);border-radius:18px;background:var(--surface);overflow:hidden}.cw-activity-heading{padding:22px 24px 14px;display:flex;align-items:center;justify-content:space-between;gap:14px}.cw-activity-heading p{font-size:13px;color:var(--text-muted);margin:6px 0 0}.cw-currency-label{font-weight:650;font-size:12px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:6px 10px}.cw-filters{display:flex;gap:6px;overflow-x:auto;padding:0 24px 17px}.cw-filters button{white-space:nowrap;min-height:42px;border:1px solid transparent;border-radius:9px;background:transparent;color:var(--text-muted);padding:8px 12px;font-size:13px;cursor:pointer}.cw-filters button[aria-pressed=true]{color:var(--brand-ink);background:color-mix(in srgb,var(--brand) 8%,var(--surface));border-color:color-mix(in srgb,var(--brand) 25%,var(--border));font-weight:650}.cw-entry{border-top:1px solid var(--border)}.cw-entry summary{list-style:none;display:flex;align-items:center;gap:13px;padding:20px 24px;cursor:pointer}.cw-entry summary::-webkit-details-marker{display:none}.cw-entry summary:focus-visible{outline:2px solid var(--brand);outline-offset:-3px}.cw-entry-icon{display:grid;place-items:center;width:38px;height:38px;flex-shrink:0;border-radius:50%;background:var(--success-bg,#e8f6ef);color:var(--success-ink,#087450)}.cw-entry-main{min-width:0;flex:1}.cw-entry-main>strong{display:block;font-size:14px;overflow-wrap:anywhere;line-height:1.5}.cw-entry-main>span{display:flex;align-items:center;gap:8px;flex-wrap:wrap;color:var(--text-muted);font-size:12px;margin-top:6px}.cw-status{display:inline-block;padding:3px 7px;border-radius:5px;font-size:11px;font-weight:600}.cw-status.available{background:var(--success-bg,#e7f6ee);color:var(--success-ink,#087450)}.cw-status.pending{background:var(--warning-bg,#fff3d9);color:var(--warning-ink,#8b5600)}.cw-status.neutral{background:var(--bg);color:var(--text-muted)}.cw-entry-amount{text-align:end;flex-shrink:0;max-width:45%;overflow-wrap:anywhere}.cw-entry-amount strong{font-size:14px;font-variant-numeric:tabular-nums}.cw-entry-amount small{display:block;font-size:11px;color:var(--text-muted);margin-top:5px}.cw-chevron{color:var(--text-muted);transition:transform .15s}.cw-entry[open] .cw-chevron{transform:rotate(180deg)}.cw-detail{padding:0 24px 22px 75px}.cw-detail dl{display:grid;gap:12px;margin:0;font-size:13px;padding:17px;background:var(--bg);border-radius:10px}.cw-detail dt{color:var(--text-muted)}.cw-detail dd{margin:0;text-align:end;font-weight:600;overflow-wrap:anywhere}.cw-detail-note{display:flex;gap:8px;color:var(--text-muted);font-size:12px;margin:14px 0}.cw-detail-note svg{margin-top:3px}.cw-movements h3{font-size:13px;margin:20px 0 8px}.cw-movements article{display:flex;gap:14px;justify-content:space-between;padding:12px 0;border-bottom:1px solid var(--border);font-size:12px}.cw-movements strong{font-weight:600;line-height:1.5}.cw-movements small{display:block;color:var(--text-muted);margin-top:5px}.cw-movements b{flex-shrink:0}.cw-record-link{display:inline-flex;align-items:center;gap:7px;min-height:44px;margin-top:10px;color:var(--brand-ink);font-size:13px!important;text-decoration:none;font-weight:650!important}.cw-empty{padding:38px 24px;display:flex;align-items:center;flex-direction:column;text-align:center;gap:12px}.cw-empty>svg{color:var(--text-muted)}.cw-empty h3{margin:0;font-size:17px}.cw-empty p{max-width:44ch;font-size:14px;color:var(--text-muted);margin:0}.cw-more{width:100%;display:flex;align-items:center;justify-content:center;gap:8px;background:transparent;border:0;border-top:1px solid var(--border);padding:16px;color:var(--brand-ink);font-size:14px!important;cursor:pointer}.cw-error{display:flex;gap:12px;border:1px solid var(--border);border-radius:12px;padding:18px;margin-bottom:20px;background:var(--surface)}.cw-error p{font-size:13px;margin:5px 0 12px}.cw-loading{display:flex;align-items:center;justify-content:center;gap:12px;padding:80px 20px;color:var(--text-muted)}.cw-spin{animation:cw-turn 1s linear infinite}.cw-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}@keyframes cw-turn{to{transform:rotate(360deg)}}
@media(max-width:760px){.cw-overview{grid-template-columns:minmax(0,1fr);gap:24px;margin-bottom:24px}.cw-balance{padding:22px;border-radius:18px}.cw-available>strong{font-size:34px}.cw-guidance{gap:20px}.cw-contact{padding-top:20px}.cw-activity-heading{padding:20px 16px 14px}.cw-filters{padding:0 12px 14px}.cw-entry summary{padding:17px 14px;gap:10px;display:grid;grid-template-columns:34px minmax(0,1fr) 16px}.cw-entry-icon{width:34px;height:34px;grid-row:1 / 3;align-self:start}.cw-entry-main{grid-column:2}.cw-chevron{grid-column:3;grid-row:1 / 3}.cw-entry-amount{grid-column:2;max-width:100%;text-align:start;display:flex;align-items:baseline;gap:7px}.cw-entry-amount small{margin:0}.cw-detail{padding:0 14px 18px}.cw-detail dl{padding:14px}.cw-movements article{flex-wrap:wrap}.cw-activity-heading p{font-size:12px}.cw-contact h2{font-size:17px}}
.cw-help{border:1px solid var(--border);border-radius:12px;background:var(--surface);overflow:hidden}.cw-help summary{display:flex;align-items:center;gap:10px;list-style:none;cursor:pointer;min-height:52px;padding:12px 16px;font-size:14px;font-weight:650;box-sizing:border-box}.cw-help summary::-webkit-details-marker{display:none}.cw-help summary>svg:first-child{color:var(--brand-ink)}.cw-help summary>span{flex:1}.cw-help summary>svg:last-child{color:var(--text-muted)}.cw-help[open] summary>svg:last-child{transform:rotate(180deg)}.cw-help-body{padding:0 16px 16px}.cw-help-body p{font-size:13px;color:var(--text-muted);line-height:1.65;margin:0 0 12px}.cw-help-body p:last-child{margin:0}.cw-help-body.cw-contact{border:0;padding-top:0}.cw :is(a,button,summary):focus-visible{outline:3px solid var(--brand-ink);outline-offset:-3px}.cw-guidance{gap:14px}
@media(prefers-reduced-motion:reduce){.cw-spin{animation:none}.cw-chevron{transition:none}}
</style>
