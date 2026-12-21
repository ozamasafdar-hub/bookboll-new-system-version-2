<script setup>
import { computed, ref, watch } from 'vue'
import { ArrowRight, CalendarDays, Clock3, Landmark } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { supportSession } from '../lib/businessSupport.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { walletMoney } from '../lib/walletDirectory.js'

const { currentUser, isSuperAdmin, isProviderScoped, hasScopeRestriction, can } = useCurrentUser()
const destination = computed(() => {
  const user = currentUser.value
  if (!user?.id || user.status !== 'active' || !can(CAP.VIEW_WALLET)) return null
  const support = supportSession()
  // During a support handoff, wait for the scoped owner from /me. Never
  // request Bookboll's balance or reuse another business's wallet.
  if (support && (support.invalid || user.role !== 'provider_admin' ||
      String(support.effective_user_id) !== user.id || String(support.business_id) !== user.business_id)) return null
  if (isSuperAdmin.value) return { path: '/bookboll-balance', endpoint: '/admin/bookboll-balance/home', label: 'Bookboll balance' }
  if (!isProviderScoped.value || (user.role !== 'provider_admin' && hasScopeRestriction.value)) return null
  return { path: '/payment-setup', endpoint: '/admin/business-wallets/home', label: support ? 'View wallet' : 'Open wallet' }
})

// Let the currency code wrap before a large amount on narrow screens.
const displayMoney = minor => walletMoney(minor).replace(/\u00a0/g, ' ')
const summary = ref(null)
const state = ref('hidden')
const requestDate = computed(() => {
  // The wallet supplies a local calendar day. Never shift it to the browser's time zone.
  const day = summary.value?.request_date
  if (!day) return null
  const date = new Date(day + 'T00:00:00Z')
  if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== day) return null
  return date.toLocaleDateString('en-GB', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' })
})

watch([currentUser, destination], ([, target], _, onCleanup) => {
  summary.value = null
  state.value = 'hidden'
  if (!target) return
  const controller = new AbortController()
  let lastRead = 0
  async function refresh() {
    if (state.value === 'loading') return
    state.value = 'loading'
    const result = await apiFetch(target.endpoint, { signal: controller.signal, timeout: 45000 })
    if (controller.signal.aborted) return
    const data = result.data
    lastRead = Date.now()
    if (result.success && data?.currency === 'AUD' && Number.isSafeInteger(data.available_minor)
        && Number.isSafeInteger(data.under_process_minor)) {
      summary.value = data
      state.value = 'ready'
    } else {
      summary.value = null
      state.value = [401, 403, 428].includes(result.status) ? 'hidden' : 'error'
    }
  }
  function onVisible() {
    if (!document.hidden && Date.now() - lastRead >= 60000) refresh()
  }
  onCleanup(() => {
    controller.abort()
    document.removeEventListener('visibilitychange', onVisible)
  })
  document.addEventListener('visibilitychange', onVisible)
  refresh()
}, { immediate: true, deep: true })
</script>

<template>
  <section v-if="destination && state !== 'hidden'" class="home-wallet" aria-label="Wallet and payouts">
    <router-link :to="destination.path" class="payout" :aria-busy="state === 'loading'">
      <div class="available">
        <svg class="wallet-art" viewBox="0 0 98 84" fill="none" aria-hidden="true">
          <ellipse cx="51" cy="75" rx="38" ry="4" fill="#109980" opacity=".14"/>
          <path d="M14 32Q14 25 21 23L71 11Q80 9 80 18V50H14Z" fill="#035D59"/>
          <g transform="rotate(-15 48 32)">
            <rect x="26" y="13" width="49" height="34" rx="5" fill="#4788FF"/>
            <path d="M26 20H75V25H26Z" fill="#1E4EBB"/>
          </g>
          <g transform="rotate(8 50 33)">
            <rect x="32" y="16" width="49" height="32" rx="5" fill="#B9F2D9"/>
            <path d="M39 22H74V42H39Z" stroke="#67C7AB" stroke-width="2"/>
            <circle cx="56" cy="32" r="7" fill="#42B996"/>
          </g>
          <path d="M14 29Q14 34 21 34H76Q84 34 84 42V66Q84 74 76 74H23Q14 74 14 65Z" fill="#056458"/>
          <rect x="14" y="31" width="70" height="40" rx="8" fill="#07977D"/>
          <path d="M17 34Q19 31 24 31H76Q83 31 84 39H14Q14 36 17 34Z" fill="#1CB598"/>
          <path d="M22 43V60Q22 64 27 64H74" stroke="#8DE6C9" stroke-dasharray="2 4" stroke-linecap="round"/>
          <path d="M72 43H85Q89 43 89 47V55Q89 59 85 59H72A8 8 0 0 1 72 43" fill="#064F50"/>
          <circle cx="73" cy="51" r="3" fill="#DDF86C"/>
          <g transform="rotate(-25 24 59)">
            <circle cx="24" cy="59" r="15" fill="#9CCC34"/>
            <circle cx="25" cy="58" r="14" fill="#D9F960"/>
            <path d="M17 47Q30 58 17 71M33 47Q20 58 33 71" stroke="#FAFFDB" stroke-width="2"/>
          </g>
        </svg>
        <div v-if="state === 'error'" class="unavailable" role="status">Wallet balance unavailable</div>
        <div v-else class="amount">
          <span>Available for payout</span>
          <strong v-if="summary" dir="ltr" translate="no">{{ displayMoney(summary.available_minor) }}</strong>
          <i v-else aria-hidden="true"/>
        </div>
      </div>
      <template v-if="state !== 'error'">
        <div class="processing">
          <span><Clock3 :size="16" aria-hidden="true"/>Under process</span>
          <strong v-if="summary" dir="ltr" translate="no">{{ displayMoney(summary.under_process_minor) }}</strong>
          <i v-else aria-hidden="true"/>
        </div>
        <div class="schedule">
          <span v-if="isSuperAdmin"><Landmark :size="16" aria-hidden="true"/>Next payout</span>
          <span v-else><CalendarDays :size="16" aria-hidden="true"/>Next payout request</span>
          <strong v-if="isSuperAdmin">On request</strong>
          <i v-else-if="!summary" aria-hidden="true"/>
          <time v-else-if="requestDate" :datetime="summary.request_date">{{ requestDate }}</time>
          <strong v-else>No date yet</strong>
          <small v-if="summary?.reason">{{ summary.reason }}</small>
        </div>
      </template>
      <span class="open">{{ destination.label }} <ArrowRight :size="17" aria-hidden="true"/></span>
    </router-link>
  </section>
</template>

<style scoped>
.home-wallet { container-type:inline-size; min-width:0; }
.payout {
  display:grid; grid-template-columns:1.35fr 1fr 1.15fr auto; align-items:center;
  padding:18px 24px 18px 16px; border:1px solid var(--border); border-radius:16px;
  color:var(--text); text-decoration:none; font-size:13px; font-weight:550;
  background:linear-gradient(105deg,var(--positive-bg),var(--surface) 35%);
  font-variant-numeric:tabular-nums; line-height:1.4;
}
.payout:dir(rtl) { background:linear-gradient(-105deg,var(--positive-bg),var(--surface) 35%); }
.payout:hover { border-color:var(--positive-border); }
.payout:focus-visible { outline:3px solid var(--primary-ink); outline-offset:3px; }
.available { display:flex; align-items:center; gap:12px; min-width:0; padding-inline-end:12px; }
.wallet-art { width:clamp(62px,7.8cqi,90px); flex:none; }
.amount,.processing,.schedule { display:grid; gap:5px; min-width:0; overflow-wrap:anywhere; }
.processing,.schedule { padding-inline:clamp(14px,2.5cqi,34px); border-inline-start:1px solid var(--border); }
.payout span { display:flex; align-items:center; gap:7px; color:var(--text-secondary); }
.payout span svg { flex:none; }
.processing svg { color:var(--warning-ink); }
.schedule svg { color:var(--primary-ink); }
.payout strong,.payout time { font-size:clamp(17px,2cqi,22px); font-weight:650; letter-spacing:-.025em; line-height:1.22; }
.payout strong { text-align:match-parent; }
.amount strong { font-size:clamp(20px,2.4cqi,28px); font-weight:720; color:var(--positive-ink); }
.schedule small { font-size:12px; color:var(--warning-ink); }
.unavailable { color:var(--text-secondary); }
.available:has(.unavailable) { grid-column:1/-2; }
.payout i { height:1.35em; border-radius:5px; background:var(--border); width:min(112px,85%); }
.payout .open {
  grid-column:-2; min-height:42px; padding:10px 15px; border-radius:10px; justify-content:center;
  font-weight:650; color:var(--primary-ink); background:var(--primary-soft); gap:10px;
}
.payout:hover .open,.payout:focus-visible .open { background:var(--primary-ink); color:var(--surface); }
.open:dir(rtl) svg { transform:scaleX(-1); }
@container (max-width:895px) {
  .payout { grid-template-columns:1fr 1fr; gap:16px 0; padding:14px 18px 18px; background:var(--surface); }
  .available { grid-area:1/1/2/-1; padding-inline-end:165px; }
  .payout .open { grid-area:1/1/2/-1; justify-self:end; }
  .processing,.schedule { align-self:start; border:none; padding-block-start:15px; border-top:1px solid var(--border); }
  .processing { padding-inline:0 12px; }
  .schedule { padding-inline:6px 0; }
}
@container (max-width:485px) {
  .payout { padding:16px; gap:14px 0; font-size:12px; border-radius:14px; }
  .available { padding:0; gap:10px; }
  .amount strong { font-size:clamp(18px,6.5cqi,23px); }
  .processing strong { font-size:clamp(14px,5cqi,17px); }
  .payout span { gap:5px; }
  .payout .open { grid-area:auto/1/auto/-1; justify-self:stretch; min-height:44px; font-size:13px; }
  .schedule,.processing { padding-block-start:13px; }
  .schedule>span,.processing>span { min-height:2.8em; align-items:center; }
}
@container (min-width:345px) and (max-width:485px) {
  .schedule>span,.processing>span { min-height:0; }
}
</style>
