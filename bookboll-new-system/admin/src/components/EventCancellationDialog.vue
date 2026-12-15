<script setup>
import { computed, onMounted, ref } from 'vue'
import { AlertTriangle, Building2, CalendarX, Users, X } from 'lucide-vue-next'
import { firstError, previewCancellation, removeEvent } from '../lib/moderationEvents.js'
import { eventMoney } from '../lib/eventPayments.js'

const props = defineProps({ event: { type: Object, required: true } })
const emit = defineEmits(['close', 'done'])
const dialog = ref(null)
const estimate = ref(null)
const reason = ref('')
const scope = ref('event')
const both = computed(() => scope.value === 'event_and_booking')
const booking = computed(() => estimate.value?.booking)
const submitting = ref(false)
const error = ref('')
const money = (minor, currency) => eventMoney(minor, currency, true)
const groups = computed(() => {
  const totals = new Map()
  for (const player of estimate.value?.players || []) {
    const currency = player.currency
    if (!totals.has(currency)) totals.set(currency, { currency, paid:0, restored:0, arrival:0, earnings:0, rows:[] })
    const group = totals.get(currency)
    group.paid += player.refund_minor
    group.restored += player.restored_minor
    group.arrival += player.arrival_minor
    group.earnings += player.earnings_minor
    group.rows.push(player)
  }
  return [...totals.values()]
})

async function review() {
  error.value = ''
  scope.value = 'event'
  try {
    const res = await previewCancellation(props.event.id)
    if (!res.success) throw new Error(firstError(res))
    estimate.value = res.data
  } catch (err) {
    error.value = err.message || 'Could not load refunds.'
  }
}
async function submit() {
  const fingerprint = estimate.value?.fingerprints[scope.value]
  if (!fingerprint || !reason.value.trim() || submitting.value) return
  submitting.value = true
  try {
    const res = await removeEvent(props.event.id, reason.value.trim(), { scope: scope.value, fingerprint })
    if (!res.success) throw new Error(firstError(res))
    emit('done', res.data, both.value)
  } catch (err) {
    estimate.value = null
    error.value = err.message || 'Check the event status before trying again.'
  } finally {
    submitting.value = false
  }
}
onMounted(() => { dialog.value.showModal(); review() })
</script>

<template>
  <Teleport to="body">
    <dialog ref="dialog" aria-labelledby="cancel-title" class="event-cancel" @cancel.prevent="!submitting && emit('close')">
      <form @submit.prevent="submit">
        <header>
          <div><h2 id="cancel-title">Cancel event</h2><p>{{ estimate?.title || event.title }}</p></div>
          <button type="button" aria-label="Close" :disabled="submitting" @click="emit('close')"><X :size="18"/></button>
        </header>
        <div v-if="error" class="content"><p role="alert">{{ error }}</p><button type="button" @click="review">Reload breakdown</button></div>
        <div v-else-if="!estimate" class="content" role="status">Checking payments and venue booking…</div>
        <div v-else class="content">
          <fieldset :disabled="submitting">
            <legend>What should be cancelled?</legend>
            <label class="option" :class="{ selected: !both }">
              <input type="radio" v-model="scope" value="event" name="scope" />
              <CalendarX :size="19"/><span><b>Event only</b>
                <small v-if="['confirmed','pending'].includes(booking.status)">Keep {{ booking.reference }} for the host.</small>
                <small v-else>Leave venue records unchanged.</small>
              </span>
            </label>
            <label class="option" :class="{ selected: both, blocked: booking.blocked }">
              <input type="radio" v-model="scope" value="event_and_booking" name="scope" :disabled="!!booking.blocked" />
              <Building2 :size="19"/><span><b>Event and venue booking</b>
                <small v-if="booking.reference">{{ booking.venue }} · {{ booking.reference }}</small>
                <small>{{ booking.blocked || 'Release the booked time at the venue.' }}</small>
              </span>
            </label>
          </fieldset>
          <section>
            <h3><Users :size="17"/> Estimated refunds</h3>
            <p>Refunds go to Bookboll wallets as credit.</p>
            <div v-if="!groups.length" class="line">Player refunds <b>None</b></div>
            <div v-for="group in groups" :key="group.currency">
              <details>
                <summary><span>Players ({{ group.rows.length }})</span><b>{{ money(group.paid,group.currency) }}</b></summary>
                <div class="line" v-for="(r,i) in group.rows" :key="i"><span>{{ r.name }}</span><span>{{ money(r.refund_minor, r.currency) }}</span></div>
              </details>
              <small v-if="group.restored">Includes {{ money(group.restored,group.currency) }} in restored credit.</small>
              <div v-if="group.arrival" class="line">Unpaid on arrival · waived <span>{{ money(group.arrival,group.currency) }}</span></div>
              <div v-if="group.earnings" class="line">Host earnings to reverse <span>−{{ money(group.earnings,group.currency) }}</span></div>
            </div>
            <small v-if="estimate.excluded">{{ estimate.excluded }} without a new refund</small>
            <div class="line venue"><span>Venue refund to host</span>
              <b>{{ both ? money(booking.refund_minor + booking.booking_credit_refund_minor, booking.currency) : 'None' }}</b>
            </div>
            <template v-if="both">
              <small v-if="booking.booking_credit_refund_minor">Includes {{ money(booking.booking_credit_refund_minor,booking.currency) }} in restored credit.</small>
              <small v-if="!booking.early">The venue refund window has closed.</small>
              <small v-if="booking.deposit_paid">Venue deposit is non-refundable<span v-if="booking.deposit_amount"> · {{ eventMoney(booking.deposit_amount,booking.currency) }}</span></small>
            </template>
          </section>
          <label class="reason">Cancellation reason
            <textarea required rows="2" v-model="reason" :disabled="submitting" maxlength="255" placeholder="Explain why you’re cancelling"></textarea>
          </label>
          <small class="warning"><AlertTriangle :size="16"/> This action can’t be undone.</small>
        </div>
        <footer v-if="estimate">
          <button type="button" :disabled="submitting" @click="emit('close')">Go back</button>
          <button class="confirm" type="submit" :disabled="submitting || !reason.trim() || !estimate.fingerprints[scope]">
            {{ submitting ? 'Cancelling…' : both ? 'Cancel event and booking' : 'Cancel event only' }}
          </button>
        </footer>
      </form>
    </dialog>
  </Teleport>
</template>

<style scoped>
.event-cancel{padding:0;margin:auto;width:min(520px,calc(100vw - 24px));max-height:92dvh;background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:18px;box-shadow:0 24px 72px #0003;font-size:14px;line-height:1.45}
.event-cancel::backdrop{background:#08142699}
form{display:flex;flex-direction:column;max-height:91dvh}
header,footer,.line,summary{display:flex;align-items:center;justify-content:space-between;gap:10px}
header,footer{padding:16px 20px;border-bottom:1px solid var(--border)}
footer{border:none;border-top:1px solid var(--border)}
.content{overflow:auto;overscroll-behavior:contain;display:grid;gap:16px;padding:20px;overflow-wrap:anywhere}
h2,h3,fieldset,legend,p{margin:0;padding:0;border:0}
h2{font-size:20px}h3,legend,.reason{font-size:14px;font-weight:700}
p,small,.line{font-size:13px;color:var(--muted)}
p,small{display:block;margin-top:3px}
header div,fieldset{min-width:0;overflow-wrap:anywhere}
.option,h3,.warning,button{display:flex;align-items:center;gap:9px}
.option,section,textarea,button{border:1px solid var(--border);border-radius:11px;padding:12px;background:var(--surface);color:inherit}
.option{margin-top:8px;cursor:pointer}
svg,input{flex-shrink:0}
input{accent-color:var(--primary);width:17px;height:17px;margin:0}
.selected{border-color:var(--primary);background:color-mix(in srgb,var(--primary) 7%,var(--surface))}
.selected svg,h3 svg{color:var(--primary-ink)}
.blocked{cursor:default;color:var(--muted)}
section{font-variant-numeric:tabular-nums}
.line,summary{padding-top:8px}
summary{cursor:pointer;font-weight:650}
summary span::before{content:'▸ ';color:var(--primary-ink)}
details[open] summary span::before{content:'▾ '}
.venue{border-top:1px solid var(--border);margin-top:12px;color:var(--text);font-weight:650}
.line>:last-child,summary b{text-align:end;flex-shrink:0;max-width:60%}
textarea{margin-top:6px;display:block;width:100%;resize:vertical;font:inherit;font-weight:400}
.warning,[role=alert]{color:var(--warning-ink);margin:0}
button{justify-content:center;cursor:pointer;min-height:42px;padding:9px 12px;font-weight:650}
.confirm{background:#bc303f;color:white;border-color:transparent}
button:disabled{opacity:.55;cursor:default}
@media(max-width:520px){.content,header,footer{padding:14px}.option{padding:10px}footer button{font-size:13px}textarea{font-size:16px}}
</style>
