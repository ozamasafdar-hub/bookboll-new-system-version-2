<script setup>
import { computed } from 'vue'

const props = defineProps({ membership: { type: Object, required: true }, busy: Boolean, opening: Boolean })
defineEmits(['pay', 'manage'])

const member = computed(() => props.membership)
const action = computed(() => member.value.payment_action)
const renewal = computed(() => action.value?.kind === 'renew')
const canConvert = computed(() => action.value?.kind === 'convert_trial')
const canManage = computed(() => ['active', 'paused'].includes(member.value.status))
const listing = computed(() => ({
  path: '/programs/' + member.value.program,
  query: member.value.plan_id ? { plan: member.value.plan_id } : {},
}))

const status = computed(() => {
  if (renewal.value) return 'Payment due'
  if (member.value.trial) {
    if (member.value.status === 'expired') return 'Trial ended'
    if (member.value.status === 'converted') return 'Converted to paid'
    if (member.value.status === 'active') return 'Free trial'
  }
  return { active: 'Active', upcoming: 'Upcoming', expired: 'Expired', cancelled: 'Cancelled', paused: 'Paused' }[member.value.status] || member.value.status
})

function money(amount, currency) {
  return new Intl.NumberFormat(undefined, {style: 'currency', currency, currencyDisplay: 'code'}).format(amount)
}
function date(value) {
  if (!value) return ''
  return new Date(String(value).slice(0, 10) + 'T12:00:00').toLocaleDateString(undefined, {month:'short', day:'numeric', year:'numeric'})
}
</script>

<template>
  <article :id="'membership-' + member.id" class="online-plan" :class="{ 'needs-payment': renewal }">
    <header>
      <div><h3>{{ member.title }}</h3><p v-if="member.plan && !member.trial && !member.title.endsWith(member.plan)">{{ member.plan }}</p></div>
      <strong class="plan-state" :class="{ due: renewal }">{{ status }}</strong>
    </header>
    <div v-if="renewal" class="plan-billing">
      <strong>{{ money(action.amount, action.currency) }} due <time v-if="action.due_on" :datetime="action.due_on">{{ date(action.due_on) }}</time></strong>
      <p v-if="action.period_start && action.period_end">Billing period {{ date(action.period_start) }} – {{ date(action.period_end) }}</p>
    </div>
    <div v-else-if="member.trial && member.status === 'expired'" class="plan-billing">
      <p>Your free trial ended <time v-if="member.ends_on" :datetime="member.ends_on">{{ date(member.ends_on) }}</time>. No payment was taken.</p>
    </div>
    <div v-else-if="member.trial && member.status === 'active'" class="plan-billing">
      <p>Trial access through <time :datetime="member.ends_on">{{ date(member.ends_on) }}</time>. Choose a paid plan to continue afterwards.</p>
    </div>
    <div v-else-if="member.next_due_on" class="plan-billing">
      <p>Next payment<span v-if="member.next_amount != null && member.currency"> of <b>{{ money(member.next_amount, member.currency) }}</b></span> due <time :datetime="member.next_due_on">{{ date(member.next_due_on) }}</time>.</p>
    </div>
    <p v-if="member.ends_on && !member.trial && ['active','paused','upcoming','expired'].includes(member.status)" class="access-end">
      {{ member.status === 'expired' ? 'Access ended' : 'Access through' }} <time :datetime="member.ends_on">{{ date(member.ends_on) }}</time>
    </p>
    <footer>
      <button v-if="renewal" type="button" class="personal-button primary" :disabled="busy" @click="$emit('pay', member)">{{ opening ? 'Opening checkout…' : 'Pay ' + money(action.amount, action.currency) }}</button>
      <router-link v-if="canConvert" :to="listing" class="personal-button primary">Choose a paid plan</router-link>
      <router-link v-else-if="member.listing_visible !== false" :to="listing" class="plan-link">View plan</router-link>
      <button v-if="member.can_pause && canManage" type="button" class="plan-link" :disabled="busy" @click="$emit('manage', member, member.status === 'active' ? 'pause' : 'resume')">{{ member.status === 'active' ? 'Pause' : 'Resume' }}</button>
      <button v-if="canManage" type="button" class="plan-link" :disabled="busy" @click="$emit('manage', member, 'cancel')">Cancel membership</button>
    </footer>
  </article>
</template>

<style scoped>
.online-plan { padding: 18px 20px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); scroll-margin-top: 100px; }
.online-plan.needs-payment { border-inline-start: 3px solid var(--brand); }
.online-plan header, .online-plan footer { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.online-plan h3 { margin: 0; font-size: 17px; line-height: 1.4; overflow-wrap: anywhere; }
.online-plan p { margin: 0; line-height: 1.55; color: var(--text-muted); font-size: 14px; }
.plan-state { flex-shrink: 0; font-size: 12px; padding: 4px 9px; border-radius: 16px; background: var(--canvas); color: var(--text); }
.plan-state.due { background: var(--warning-bg); color: var(--warning-ink); }
.plan-billing, .online-plan .access-end { margin-top: 10px; }
.plan-billing strong { font-size: 15px; }
.online-plan footer { margin-top: 14px; justify-content: flex-start; align-items: center; flex-wrap: wrap; gap: 4px 16px; }
.plan-link { display: inline-flex; align-items: center; min-height: 40px; color: var(--brand-ink, var(--brand)); background: none; border: 0; padding: 0; font: inherit; font-size: 14px; text-decoration: underline; cursor: pointer; }
.online-plan button:disabled { opacity: .6; cursor: wait; }
</style>
