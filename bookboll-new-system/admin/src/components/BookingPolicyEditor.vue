<script setup>
import { ref } from 'vue'
import { CalendarDays, Clock3, GraduationCap } from 'lucide-vue-next'
import { cancellationNotice, cancellationRule, paymentDeadline, refundFeeRule, trialRule } from '../../../shared/bookingPolicies.js'

const policy = defineModel({ type: Object, required: true })
defineProps({ busy: Boolean, dirty: Boolean, saved: Boolean, error: String })
defineEmits(['save'])
const preview = ref('booking')
</script>

<template>
  <form class="policy-editor" @submit.prevent="$emit('save')">
    <header><h3>Booking policies</h3><p>Bookboll sets these rules for the marketplace and provider websites. Changes to the refund window apply to new bookings.</p></header>
    <fieldset :disabled="busy">
      <legend><Clock3 /> Checkout timing</legend>
      <div class="timers">
        <label>Slot hold <span><input v-model.number="policy.booking_hold_minutes" required type="number" min="1" max="120" /> min</span><small>Reserves selected slots during checkout.</small></label>
        <label>Online payment deadline <span><input v-model.number="policy.deposit_payment_timeout_minutes" required type="number" min="1" max="1440" /> min</span><small>Time to pay a deposit or full online booking.</small></label>
        <label>Processing grace period <span><input v-model.number="policy.payment_timeout_grace_minutes" required type="number" min="0" max="120" /> min</span><small>Extra time for payment confirmation before automatic cancellation. Staff only.</small></label>
      </div>
    </fieldset>
    <fieldset :disabled="busy">
      <legend><CalendarDays /> Cancellations and no-shows</legend>
      <label>Refundable window <span><input v-model.number="policy.cancellation_hours" required type="number" min="0" max="720" /> hours</span></label>
      <small>Minimum notice for a refund of eligible online payments. Zero allows cancellation with a refund up to the start time.</small>
      <label class="note">Additional no-show notice <textarea v-model.trim="policy.noshow_policy" rows="2" maxlength="2000" placeholder="Optional instructions for customers who miss a booking" /></label>
    </fieldset>
    <fieldset :disabled="busy">
      <legend><GraduationCap /> Membership trials</legend>
      <p>Each membership listing sets its trial length and whether it expires or converts to paid billing.</p>
      <label class="note">Additional trial notice <textarea v-model.trim="policy.trial_cancel_policy" rows="2" maxlength="2000" placeholder="Optional guidance that applies to every trial" /></label>
      <RouterLink to="/listings?type=membership">Manage membership listings ↗</RouterLink>
    </fieldset>
    <section class="policy-preview" aria-label="Customer preview">
      <div class="preview-head"><strong>Customer preview</strong><div class="switch"><button v-for="item in ['booking','trial']" :key="item" type="button" :aria-pressed="preview === item" @click="preview = item">{{ item === 'booking' ? 'Venue booking' : 'Membership trial' }}</button></div></div>
      <template v-if="preview === 'booking'"><p>At checkout, selected slots are held for {{ policy.booking_hold_minutes }} {{ policy.booking_hold_minutes === 1 ? 'minute' : 'minutes' }}.</p><p>{{ cancellationRule }}</p><p>{{ refundFeeRule }}</p><p v-if="policy.cancellation_hours !== ''">{{ cancellationNotice(policy.cancellation_hours) }}</p><p>{{ paymentDeadline(policy.deposit_payment_timeout_minutes) }}</p><p v-if="policy.noshow_policy">{{ policy.noshow_policy }}</p></template>
      <template v-else><p>{{ trialRule }}</p><p v-if="policy.trial_cancel_policy">{{ policy.trial_cancel_policy }}</p></template>
    </section>
    <p v-if="error" class="policy-error" role="alert">{{ error }}</p>
    <footer><button class="btn btn-primary" :disabled="busy || !dirty || !!error">{{ busy ? 'Saving…' : 'Save policies' }}</button><span role="status">{{ dirty ? 'Unsaved changes' : saved ? 'Policies saved' : '' }}</span></footer>
  </form>
</template>

<style scoped>
.policy-editor { display:grid; gap:22px; max-width:960px; }
.policy-editor h3 { margin:0; }.policy-editor p,.policy-editor small { margin:5px 0 0; color:var(--text-muted); line-height:1.5; }
.policy-editor fieldset { min-width:0; margin:0; padding:12px 0 0; border:0; border-top:1px solid var(--border); }
.policy-editor legend { font-weight:700; padding:0 10px 0 0; }.policy-editor legend svg { width:16px; height:16px; vertical-align:middle; color:var(--primary); margin-inline-end:4px; }
.timers { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(160px,100%),1fr)); gap:16px; }
.policy-editor label { display:grid; gap:6px; font-weight:600; font-size:13px; }.policy-editor label span { color:var(--text-muted); font-weight:400; }
.policy-editor input { width:5.5rem; margin-inline-end:4px; }.policy-editor small { display:block; font-weight:400; font-size:12px; }
.policy-editor .note { margin:14px 0 8px; }.policy-editor textarea { resize:vertical; }.policy-editor a { color:var(--primary-ink); font-size:13px; }
.policy-preview { background:var(--bg); border-inline-start:3px solid var(--primary); padding:16px 18px; border-radius:6px; }
.preview-head,.switch,.policy-editor footer { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }.preview-head { justify-content:space-between; }
.switch button { font-size:12px; border:1px solid var(--border); padding:6px 10px; border-radius:6px; background:var(--surface); color:var(--text); }.switch button[aria-pressed=true] { background:var(--primary); color:white; }
.policy-preview p { font-size:13px; white-space:pre-line; overflow-wrap:anywhere; }.policy-editor footer span { color:var(--text-muted); font-size:13px; }.policy-editor .policy-error { color:var(--danger-ink); }
</style>
