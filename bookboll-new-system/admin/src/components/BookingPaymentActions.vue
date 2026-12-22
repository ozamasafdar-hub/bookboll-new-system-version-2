<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { Check, Clock, Copy, ExternalLink, Link2, Mail, MessageCircle, Share2, X } from 'lucide-vue-next'
import { paymentRequest } from '../lib/bookingPaymentShare.js'

const props = defineProps({
  payment: { type: Object, required: true },
  collect: Boolean,
})
const now = ref(Date.now())
const request = computed(() => paymentRequest(props.payment, now.value))
const expanded = ref(false)
const notice = ref('')
const copied = ref('')
const linkInput = ref(null)
const messageInput = ref(null)
const shareButton = ref(null)
let deadlineTimer, feedbackTimer

// Recheck at the actual deadline, including after the browser has gone to sleep.
watch(() => request.value.cutoff, cutoff => {
  clearTimeout(deadlineTimer)
  if (Number.isFinite(cutoff)) {
    deadlineTimer = setTimeout(() => { now.value = Date.now() }, Math.max(0, cutoff - Date.now() + 1))
  }
}, { immediate: true })
watch(() => props.payment.link, () => {
  now.value = Date.now()
  expanded.value = false
  notice.value = copied.value = ''
})
onBeforeUnmount(() => {
  clearTimeout(deadlineTimer)
  clearTimeout(feedbackTimer)
})

function active(event) {
  now.value = Date.now()
  if (request.value.error) event?.preventDefault()
  return !request.value.error
}

async function copy(kind) {
  if (!active()) return
  const message = kind === 'message'
  clearTimeout(feedbackTimer)
  try {
    await navigator.clipboard.writeText(message ? request.value.message : request.value.url)
    copied.value = kind
    notice.value = message ? 'Message copied with the payment link.' : 'Link copied.'
  } catch {
    const input = message ? messageInput.value : linkInput.value
    input?.focus()
    input?.select()
    notice.value = 'Copy the selected text using your device’s Copy command.'
  }
  feedbackTimer = setTimeout(() => { copied.value = notice.value = '' }, 3500)
}

async function share() {
  if (!active()) return
  if (expanded.value) { expanded.value = false; return }
  const { title, message } = request.value
  // Include the full URL in text so apps accepting just a message retain the token.
  const payload = { title, text: message }
  try {
    if (navigator.share && (!navigator.canShare || navigator.canShare(payload))) {
      await navigator.share(payload)
      return
    }
  } catch (error) {
    if (error.name === 'AbortError') return
  }
  expanded.value = true
  await nextTick()
  messageInput.value?.scrollIntoView({ block: 'nearest' })
}

function closePreview() {
  expanded.value = false
  shareButton.value?.focus()
}
</script>

<template>
  <div class="pay-actions">
    <p v-if="request.error" class="pay-deadline timed" role="status"><Clock :size="16"/>{{request.error}}</p>
    <template v-else>
      <div v-if="collect && request.count > 1" class="pay-combined">
        <span>Combined link · {{request.count}} bookings</span><strong>{{request.price}} total</strong>
      </div>
      <label class="pay-field">
        <span><Link2 :size="15"/>{{collect ? 'Customer payment link' : 'Payment link'}}</span>
        <input ref="linkInput" readonly aria-label="Payment link" :value="request.url" dir="ltr" @focus="$event.target.select()"/>
      </label>
      <p v-if="request.deadlines.length" class="pay-deadline" :class="{timed:request.timed}">
        <Clock :size="15"/><span>{{request.deadlines.join(' ')}}</span>
      </p>
      <div class="pay-buttons">
        <button ref="shareButton" type="button" class="share" :aria-expanded="expanded" @click="share">
          <Share2 :size="16"/> Share link
        </button>
        <button type="button" @click="copy('link')">
          <Check v-if="copied==='link'" :size="16"/><Copy v-else :size="16"/>{{copied==='link'?'Copied':'Copy link'}}
        </button>
        <a :href="request.url" target="_blank" rel="noopener noreferrer" @click="active">
          <ExternalLink :size="16"/>{{collect ? 'Open payment' : 'Open'}}
        </a>
      </div>
      <section v-if="expanded" class="pay-preview" aria-label="Share payment message" @keydown.esc.stop="closePreview">
        <div class="pay-heading">
          <strong>Message for your customer</strong>
          <button type="button" aria-label="Close message preview" @click="closePreview"><X :size="16"/></button>
        </div>
        <textarea ref="messageInput" :value="request.message" readonly rows="7" dir="ltr"
          aria-label="Payment message" @focus="$event.target.select()"></textarea>
        <div class="pay-buttons">
          <button type="button" @click="copy('message')">
            <Check v-if="copied==='message'" :size="16"/><Copy v-else :size="16"/>{{copied==='message'?'Copied':'Copy message'}}
          </button>
          <a class="whatsapp" :href="'https://wa.me/?text='+encodeURIComponent(request.message)"
            target="_blank" rel="noopener noreferrer" @click="active"><MessageCircle :size="16"/>WhatsApp</a>
          <a :href="'mailto:?subject='+encodeURIComponent(request.title)+'&body='+encodeURIComponent(request.message)" @click="active">
            <Mail :size="16"/>Email
          </a>
        </div>
      </section>
      <p v-if="notice" class="pay-notice" role="status">{{notice}}</p>
      <slot/>
    </template>
  </div>
</template>

<style scoped>
.pay-actions {
  container-type: inline-size;
  margin: 16px 0;
  display: grid;
  gap: 10px;
  min-width: 0;
  color: var(--text);
}
.pay-field, .pay-field span { display: flex; gap: 7px; }
.pay-field { flex-direction: column; min-width: 0; }
.pay-field span { align-items: center; color: var(--text-secondary); font-size: 13px; font-weight: 600; }
.pay-field svg { color: var(--primary-ink); }
.pay-field input, .pay-preview textarea {
  box-sizing: border-box; min-width: 0; width: 100%; padding: 11px 12px;
  font: inherit; font-size: 13px; color: var(--text); text-overflow: ellipsis;
  border: 1px solid var(--border-strong); border-radius: 9px; background: var(--bg);
}
.pay-deadline, .pay-notice, .pay-combined {
  display: flex; align-items: flex-start; gap: 7px; margin: 0;
  font-size: 12.5px; line-height: 1.5; color: var(--text-secondary);
}
.pay-deadline svg { margin-top: 2px; flex: none; }
.pay-deadline.timed {
  padding: 10px; border-radius: 9px; color: var(--warning-ink);
  border: 1px solid var(--warning-border); background: var(--warning-bg);
}
.pay-combined { justify-content: space-between; flex-wrap: wrap; font-size: 14px; }
.pay-combined strong { color: var(--primary-ink); }
.pay-buttons { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.pay-buttons > * {
  min-width: 0; min-height: 44px; padding: 8px 5px; font-size: 13px; font-weight: 600;
  background: var(--primary-soft); color: var(--primary-ink);
  border: 1px solid var(--primary-border); border-radius: 9px;
  display: flex; gap: 6px; justify-content: center; align-items: center;
  text-align: center; cursor: pointer; text-decoration: none;
}
.pay-buttons svg { flex: none; }
.pay-buttons .share { background: #215de1; color: #fff; border-color: #215de1; }
.pay-buttons .whatsapp { color: var(--positive-ink); background: var(--positive-bg); border-color: var(--positive-border); }
.pay-buttons > *:hover { border-color: var(--primary-ink); }
.pay-buttons .share:hover { background: #1649be; }
.pay-actions :is(button, a, input, textarea):focus-visible { outline: 3px solid var(--primary-ink); outline-offset: 2px; }
.pay-preview {
  display: grid; gap: 8px; min-width: 0; padding: 8px 12px 12px;
  background: var(--bg); border: 1px solid var(--border); border-radius: 12px;
}
.pay-heading { display: flex; align-items: center; justify-content: space-between; font-size: 13px; }
.pay-heading button {
  width: 36px; height: 36px; background: transparent; border: none; cursor: pointer;
  display: grid; place-items: center; color: var(--text-secondary);
}
.pay-preview textarea { background: var(--surface); line-height: 1.5; resize: vertical; overflow-wrap: anywhere; }
@container (max-width: 420px) {
  .pay-buttons { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .pay-buttons > :first-child { grid-column: 1 / -1; }
}
@container (max-width: 340px) {
  .pay-field input, .pay-preview textarea { font-size: 16px; }
  .pay-buttons { gap: 6px; }
  .pay-buttons > * { font-size: 12px; gap: 4px; }
}
</style>
