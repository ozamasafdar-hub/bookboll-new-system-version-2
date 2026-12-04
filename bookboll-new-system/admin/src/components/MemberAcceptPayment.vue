<script setup>
import { computed, ref } from 'vue'
import { X, Check, CreditCard, Banknote, Landmark, Ellipsis, QrCode, Copy } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
const p = defineProps({
  member: Object,
  charge: Object,
  maxDate: String,
  receipt: Object,
  busy: Boolean,
  url: String,
  qr: String,
  error: String,
})
const emit = defineEmits(['close', 'record', 'online', 'disable-link', 'copy'])
const more = ref(false)
const methods = [
  ['cash', 'Cash', Banknote],
  ['card_terminal', 'Card terminal', CreditCard],
  ['bank_transfer', 'Bank transfer', Landmark],
  ['other', 'Other', Ellipsis],
]
const currency = (value) =>
  new Intl.NumberFormat(undefined, { style: 'currency', currency: p.member.currency }).format(value)
const date = (iso) =>
  new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric' }).format(
    new Date(iso.slice(0, 10) + 'T12:00:00'),
  )
const rate = computed(() => p.member.fee_rates?.offline)
const valid = computed(
  () => p.receipt.method && +p.receipt.amount > 0 && +p.receipt.amount <= +p.charge.balance,
)
function close() {
  if (!p.busy) emit('close')
}
</script>
<template>
  <Teleport to="body"
    ><div class="mac-backdrop" @click.self="close">
      <section
        v-dialog-focus="close"
        class="mac-sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="accept-due-title"
      >
        <header>
          <div>
            <h2 id="accept-due-title">Accept payment</h2>
            <span>{{ member.name }} · {{ member.program_name }}</span>
          </div>
          <button class="btn" @click="close" aria-label="Close payment collection" :disabled="busy">
            <X :size="18" />
          </button>
        </header>
        <div class="mac-body">
          <div class="mac-amount">
            <span>Amount to collect</span><strong>{{ currency(charge.balance) }}</strong
            ><small
              >Payment period {{ date(charge.period_start)
              }}<template v-if="charge.period_end"> – {{ date(charge.period_end) }}</template></small
            >
          </div>
          <p v-if="error" role="alert" class="mac-error">{{ error }}</p>
          <form v-if="!charge.online_link_open" @submit.prevent="valid && emit('record')">
            <fieldset :disabled="busy">
              <legend>How is the member paying?</legend>
              <div class="mac-methods">
                <label
                  v-for="[value, label, icon] in methods"
                  :key="value"
                  :class="{ chosen: receipt.method === value }"
                  ><input
                    type="radio"
                    v-model="receipt.method"
                    :value="value"
                    name="member-method" /><component :is="icon" :size="16" />{{ label
                  }}<Check v-if="receipt.method === value" :size="14"
                /></label>
              </div>
            </fieldset>
            <button class="mac-text" type="button" @click="more = !more" :aria-expanded="more">
              Payment amount, date and reference
            </button>
            <div v-if="more" class="mac-fields">
              <label
                >Amount ({{ member.currency }})<input
                  type="number"
                  v-model="receipt.amount"
                  min="0.01"
                  :max="charge.balance"
                  step="0.01"
                  required /></label
              ><label
                >Received on<input type="date" v-model="receipt.paid_on" required :max="maxDate" /></label
              ><label>Reference (optional)<input v-model="receipt.reference" maxlength="150" /></label
              ><label>Staff note (optional)<input v-model="receipt.note" maxlength="500" /></label>
            </div>
            <p v-if="rate != null" class="mac-fee">
              Offline system fee {{ rate }}% · {{ currency(((+receipt.amount || 0) * rate) / 100) }} from your
              wallet.
            </p>
            <button class="btn btn-primary mac-confirm" :disabled="busy || !valid">
              {{
                busy
                  ? 'Saving…'
                  : receipt.method
                    ? 'Confirm ' + currency(receipt.amount) + ' received'
                    : 'Select a payment method'
              }}
            </button>
          </form>
          <section class="mac-online">
            <h3><QrCode :size="17" />Pay online</h3>
            <p>
              {{ charge.online_link_fee_rate ?? member.fee_rates?.website }}% platform fee plus payment
              processing.
            </p>
            <template v-if="url"
              ><img
                v-if="qr"
                :src="qr"
                width="172"
                height="172"
                alt="Scan to pay this membership period"
              /><label>Payment link<input readonly :value="url" @focus="$event.target.select()" /></label>
              <div class="mac-links">
                <a class="btn" :href="url" target="_blank" rel="noopener">Open link</a
                ><button class="btn" @click="emit('copy')"><Copy :size="14" />Copy link</button>
              </div></template
            >
            <button v-else class="btn" :disabled="busy" @click="emit('online')">
              {{ charge.online_link_open ? 'Show QR code and link' : 'Create QR code and payment link' }}
            </button>
            <div v-if="charge.online_link_open" class="mac-fee">
              This period has an active payment link. Close it to accept an offline payment.
              <button class="mac-text" :disabled="busy" @click="emit('disable-link')">
                Close payment link
              </button>
            </div>
          </section>
        </div>
      </section>
    </div></Teleport
  >
</template>
<style scoped>
.mac-backdrop {
  position: fixed;
  inset: 0;
  background: #10233380;
  display: grid;
  place-items: center;
  z-index: 2200;
  padding: 16px;
}
.mac-sheet {
  width: min(480px, 100%);
  max-height: 92dvh;
  display: flex;
  flex-direction: column;
  border-radius: 14px;
  background: var(--surface);
  color: var(--text);
  box-shadow: 0 14px 55px #10233330;
}
.mac-sheet > header {
  padding: 19px 22px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-bottom: 1px solid var(--border);
  gap: 10px;
}
.mac-sheet h2 {
  font-size: 20px;
  margin: 0 0 4px;
}
.mac-sheet header span,
.mac-sheet small,
.mac-fee,
.mac-online p {
  font-size: 12px;
  line-height: 1.6;
  color: var(--text-muted);
}
.mac-body {
  overflow: auto;
  padding: 20px 22px;
}
.mac-amount {
  display: grid;
  gap: 4px;
  margin-bottom: 18px;
}
.mac-amount strong {
  font-size: 28px;
}
.mac-amount span,
.mac-sheet legend,
.mac-fields label,
.mac-online label {
  font-size: 13px;
  font-weight: 600;
}
.mac-sheet fieldset {
  border: 0;
  padding: 0;
  margin: 0;
}
.mac-sheet legend {
  padding: 0;
  margin-bottom: 8px;
}
.mac-methods,
.mac-links {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
}
.mac-methods label {
  cursor: pointer;
  position: relative;
  display: flex;
  align-items: center;
  gap: 6px;
  border: 1px solid var(--border);
  border-radius: 6px;
  padding: 9px;
  font-size: 12px;
}
.mac-methods input {
  position: absolute;
  opacity: 0;
}
.mac-methods label:focus-within {
  outline: 2px solid var(--primary);
}
.mac-methods .chosen {
  border-color: var(--primary);
  color: var(--primary);
  background: var(--primary-soft);
}
.mac-text {
  background: transparent;
  border: 0;
  color: var(--primary);
  padding: 7px 0;
  cursor: pointer;
  text-decoration: underline;
  font-size: 12px;
}
.mac-fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.mac-fields input,
.mac-online input {
  width: 100%;
  min-width: 0;
  margin: 4px 0 8px;
}
.mac-confirm {
  width: 100%;
  justify-content: center;
}
.mac-confirm:disabled {
  background: var(--bg);
  color: var(--text-muted);
  border-color: var(--border);
  cursor: not-allowed;
}
.mac-text,
.mac-methods .chosen {
  color: var(--primary-ink, var(--text));
}
.mac-online {
  border-top: 1px solid var(--border);
  margin-top: 18px;
  padding-top: 15px;
}
.mac-online h3 {
  display: flex;
  align-items: center;
  gap: 7px;
  font-size: 14px;
  margin: 0;
}
.mac-online img {
  display: block;
  margin: 8px auto;
}
.mac-error {
  color: var(--danger-ink);
}
@media (max-width: 550px) {
  .mac-backdrop {
    padding: 0;
    align-items: end;
  }
  .mac-sheet {
    width: 100%;
    border-radius: 14px 14px 0 0;
  }
  .mac-body {
    padding-bottom: max(20px, env(safe-area-inset-bottom));
  }
}
</style>
