<script setup>
import { computed, ref, watch } from 'vue'
import { ArrowUpRight, CalendarCheck, CreditCard, GraduationCap, ReceiptText, Trophy, Users } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { supportSession } from '../lib/businessSupport.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP, canAccessPage } from '../lib/permissions.js'

const { currentUser, role, currentOverrides, can } = useCurrentUser()
const cards = computed(() => {
  const actor = currentUser.value
  if (!actor || !can(CAP.VIEW_ANALYTICS) || !canAccessPage('/admin', role.value, currentOverrides.value)
    || !canAccessPage('/dashboard', role.value, currentOverrides.value)) return []
  // These accounts use the separate aggregate-only dashboard without tab URLs.
  if (role.value === 'platform_viewer' || (['admin', 'country_admin'].includes(role.value) && !actor.platform_scope_all)) {
    return can(CAP.VIEW_BOOKINGS)
      ? [{ tab: 'bookings', label: 'Booking records', icon: CalendarCheck, section: 'aggregate' }]
      : []
  }

  const payments = can(CAP.ACCEPT_PAYMENTS) && can(CAP.VIEW_PAYMENTS)
  const fees = payments && !supportSession() && canAccessPage('/bookboll-fees', role.value, currentOverrides.value)
  return [
    { tab: 'activity', label: 'Bookings', icon: CalendarCheck, show: can(CAP.VIEW_BOOKINGS) },
    { tab: 'customers', label: 'Customers', icon: Users, show: can(CAP.MANAGE_CUSTOMERS) && can(CAP.VIEW_CUSTOMERS) },
    { tab: 'payments', label: 'Paid receipts', icon: CreditCard, show: payments, section: 'payments' },
    { tab: 'fees', label: 'Fee records', icon: ReceiptText, show: fees, section: 'fees' },
    { tab: 'programs', label: 'Enrolments', icon: GraduationCap, show: can(CAP.VIEW_SUBSCRIPTIONS) },
    { tab: 'events', label: 'Events', icon: Trophy, show: !supportSession() && canAccessPage('/moderation', role.value, currentOverrides.value) && can(CAP.VIEW_EVENTS) },
  ].filter(card => card.show)
})

const totals = ref({})
const pending = ref(0)
// A different business or permission set must never see the previous counts.
watch([currentUser, cards], ([, visible], _, onCleanup) => {
  const controller = new AbortController()
  onCleanup(() => controller.abort())
  totals.value = {}
  const sections = new Set(visible.map(card => card.section || 'activity'))
  pending.value = sections.size
  for (const section of sections) {
    const aggregate = section === 'aggregate'
    apiFetch(aggregate ? '/admin/data-room/analytics' : '/admin/dashboard/analytics/home',
      { query: aggregate ? null : { section }, signal: controller.signal, timeout: 45000 })
      .then(result => {
        if (controller.signal.aborted) return
        for (const card of visible) {
          if ((card.section || 'activity') !== section) continue
          const count = result.data?.[card.tab]
          totals.value[card.tab] = result.success && Number.isSafeInteger(count) ? count.toLocaleString() : '—'
        }
        pending.value--
      })
  }
}, { immediate: true, deep: true })
</script>

<template>
  <section v-if="cards.length" class="home-analytics" aria-labelledby="ha-title" :aria-busy="pending > 0">
    <header><h2 id="ha-title">Analytics</h2><span>All time</span></header>
    <div class="ha-row">
      <router-link v-for="card in cards" :key="card.tab" class="ha-card" :data-tab="card.tab"
        :to="card.section === 'aggregate' ? '/dashboard' : { path: '/dashboard', query: { tab: card.tab } }">
        <span class="ha-label"><span class="ha-icon"><component :is="card.icon" :size="18" aria-hidden="true" /></span>{{ card.label }}</span>
        <strong v-if="totals[card.tab] != null" :title="totals[card.tab] === '—' ? 'Total unavailable' : undefined">{{ totals[card.tab] }}</strong>
        <strong v-else class="ha-pending" aria-hidden="true"></strong>
        <span class="ha-link">View all <ArrowUpRight :size="14" aria-hidden="true" /></span>
      </router-link>
    </div>
  </section>
</template>

<style scoped>
.home-analytics { min-width: 0; }
.home-analytics header { display: flex; align-items: baseline; gap: 10px; margin-bottom: 12px; color: var(--text-muted); font-size: 12px; }
.home-analytics h2 { color: var(--text); font-size: 17px; font-weight: 700; margin: 0; }
.ha-row { display: flex; gap: 12px; overflow-x: auto; scroll-snap-type: x proximity; scrollbar-width: thin; padding: 5px; margin: -5px; }
.ha-card {
  flex: 1 0 144px; display: flex; flex-direction: column; gap: 10px; scroll-snap-align: start;
  padding: 14px; border-radius: 14px; background: var(--surface); border: 1px solid var(--border);
  text-decoration: none; color: var(--text);
}
.ha-card:hover, .ha-card:focus-visible { border-color: var(--info-ink); }
.ha-label, .ha-link { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text-secondary); font-weight: 600; }
.ha-icon { display: grid; place-items: center; flex: none; width: 34px; height: 34px; border-radius: 10px; background: var(--info-bg); color: var(--info-ink); }
[data-tab=customers] .ha-icon { background: var(--purple-bg); color: var(--purple-ink); }
[data-tab=payments] .ha-icon { background: var(--positive-bg); color: var(--positive-ink); }
[data-tab=fees] .ha-icon { background: var(--warning-bg); color: var(--warning-ink); }
[data-tab=programs] .ha-icon { background: var(--primary-soft); color: var(--primary-ink); }
[data-tab=events] .ha-icon { background: var(--danger-bg); color: var(--danger-ink); }
.ha-card strong { line-height: 1.14; font-size: 26px; letter-spacing: -.02em; font-variant-numeric: tabular-nums; margin-top: auto; overflow-wrap: anywhere; }
.ha-pending { height: 1.14em; width: 3ch; background: var(--bg-subtle); border-radius: 6px; }
.ha-link { font-size: 12px; color: var(--info-ink); gap: 4px; }
@media (min-width: 500px) {
  .ha-card:only-child { flex-direction: row; align-items: center; gap: 18px; }
  .ha-card:only-child strong { margin-top: 0; }
  .ha-card:only-child .ha-link { margin-inline-start: auto; }
}
</style>
