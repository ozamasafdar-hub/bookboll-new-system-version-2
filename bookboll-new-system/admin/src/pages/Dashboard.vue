<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DataRoomAnalytics from '../components/DataRoomAnalytics.vue'
import PaymentAnalytics from '../components/PaymentAnalytics.vue'
import ProgramActivity from '../components/ProgramActivity.vue'
import Bookings from './Bookings.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP, canAccessPage } from '../lib/permissions.js'
import { supportSession } from '../lib/businessSupport.js'
const { can, currentUser, currentOwnerUserId }=useCurrentUser()
const route=useRoute(), router=useRouter()
function calendarDay(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false
  const date = new Date(value + 'T00:00:00Z')
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0,10) === value
}
// Home links seed a report once. A new range in the URL remounts the report,
// while edits to its own controls stay local to that report.
const initialDates = computed(() => {
  const { from_date:from, to_date:to } = route.query
  return calendarDay(from) && calendarDay(to) && from <= to ? { from, to } : null
})
const dateKey = computed(() => initialDates.value ? initialDates.value.from + '/' + initialDates.value.to : 'all')
const canViewFees = computed(() => !supportSession() && canAccessPage('/bookboll-fees', currentUser.value?.role, currentUser.value?.custom_permissions))
const canViewEvents = computed(() => !supportSession() && can(CAP.VIEW_EVENTS)
  && canAccessPage('/moderation', currentUser.value?.role, currentUser.value?.custom_permissions))
const analyticsTab = computed(() => {
  const tab = route.query.tab
  if (tab === 'customers' && can(CAP.MANAGE_CUSTOMERS)) return 'customers'
  if (tab === 'fees' && canViewFees.value) return 'fees'
  if (tab === 'payments' && can(CAP.ACCEPT_PAYMENTS)) return 'payments'
  if (tab === 'events' && canViewEvents.value) return 'events'
  return tab === 'programs' ? 'programs' : 'activity'
})
function setAnalyticsTab(tab){ router.replace({query:{...route.query,tab:tab==='activity' ? undefined : tab}}) }
</script>
<template>
  <DataRoomAnalytics v-if="['data_room','platform_viewer'].includes(currentUser?.role) || (['admin','country_admin'].includes(currentUser?.role) && !currentUser?.platform_scope_all)"
    :key="[currentUser?.id,dateKey].join('-')" :initial-dates="initialDates" />
  <div v-else class="page" :key="dateKey">
    <div class="page-header"><div><h1 class="page-title">Business analytics</h1><div class="page-subtitle">{{ canViewEvents ? 'Bookings, payments, memberships and events across your business.' : 'Bookings, payments and memberships across your business.' }}</div></div></div>
    <nav class="analytics-tabs" aria-label="Analytics views"><button :aria-pressed="analyticsTab==='activity'" :class="{active:analyticsTab==='activity'}" @click="setAnalyticsTab('activity')">Bookings &amp; activity</button><button v-if="can(CAP.MANAGE_CUSTOMERS)" :aria-pressed="analyticsTab==='customers'" :class="{active:analyticsTab==='customers'}" @click="setAnalyticsTab('customers')">Customers</button><button v-if="can(CAP.ACCEPT_PAYMENTS)" :aria-pressed="analyticsTab==='payments'" :class="{active:analyticsTab==='payments'}" @click="setAnalyticsTab('payments')">Payments &amp; revenue</button>
      <button v-if="canViewFees" :aria-pressed="analyticsTab==='fees'" :class="{active:analyticsTab==='fees'}" @click="setAnalyticsTab('fees')">Bookboll fees</button>
      <button :aria-pressed="analyticsTab==='programs'" :class="{active:analyticsTab==='programs'}" @click="setAnalyticsTab('programs')">Memberships</button><button v-if="canViewEvents" :aria-pressed="analyticsTab==='events'" :class="{active:analyticsTab==='events'}" @click="setAnalyticsTab('events')">Events</button></nav>
    <PaymentAnalytics v-if="analyticsTab==='fees' || analyticsTab==='payments'" :key="[analyticsTab,currentUser?.id,currentOwnerUserId].join('-')" :fee-register="analyticsTab==='fees'" :initial-dates="initialDates" />
    <Bookings v-else-if="['activity','customers'].includes(analyticsTab)" analytics :customer-analytics="analyticsTab==='customers'" :key="[analyticsTab,currentUser?.id,currentOwnerUserId].join('-')" :initial-dates="initialDates" />
    <ProgramActivity v-else :key="[analyticsTab,currentOwnerUserId].join('-')" :section="analyticsTab" :initial-dates="initialDates" />
  </div>
</template>
<style scoped>
.analytics-tabs{display:flex;gap:4px;flex-wrap:wrap;border-bottom:1px solid var(--border);margin-bottom:24px}.analytics-tabs button{padding:13px 16px;border:0;border-bottom:2px solid transparent;background:none;color:var(--muted);font:inherit;font-size:14px;font-weight:600;cursor:pointer}.analytics-tabs button.active{color:var(--primary);border-bottom-color:var(--primary)}.analytics-tabs button:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
</style>
<style scoped>
@media(max-width:700px){
 .analytics-tabs{flex-wrap:nowrap;overflow-x:auto;overscroll-behavior-x:contain;gap:4px;margin-bottom:20px;scrollbar-width:thin}
 .analytics-tabs button{flex:0 0 auto;white-space:nowrap;min-height:46px;padding:12px}
}
</style>
