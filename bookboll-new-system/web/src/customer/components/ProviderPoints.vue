<script setup>
import { ref, watch, onBeforeUnmount } from 'vue'
import { Gift } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { toMajor, toMinor } from '../../lib/money.js'
import { customer, isCustomer } from '../../lib/customerSession.js'

const props = defineProps({ subject: String, currency: String, total: Number, kind: String, disabled: Boolean, busy: Boolean })
const emit = defineEmits(['update:modelValue', 'active'])
const offer = ref(null), used = ref(false), failed = ref(false), refresh = ref(0)
let version = 0, timer
function select(apply) {
  used.value = apply
  emit('update:modelValue', apply ? { proof: offer.value.proof, amount: toMajor(offer.value.discount_minor, props.currency) } : null)
}
function reset() {
  ++version
  clearTimeout(timer)
  offer.value = null
  failed.value = false
  select(false)
  emit('active', false)
}
watch(() => [customer.value?.id, isCustomer.value, props.subject, props.kind, props.currency, props.total, props.disabled, refresh.value], () => {
  reset()
  if (!isCustomer.value || !props.subject || !props.currency || !(props.total > 0)) return
  const request = version
  timer = setTimeout(async () => {
    try {
      const result = await apiFetch('/customer/provider-rewards/quote', { method: 'POST', body: {
        subject: props.subject, kind: props.kind, currency: props.currency, subtotal_minor: toMinor(props.total, props.currency),
      } })
      if (request !== version) return
      if (!result.success) throw Error()
      offer.value = result.data.offer
      emit('active', !!offer.value)
    } catch { if (request === version) failed.value = true }
  }, 180)
}, { immediate: true })
onBeforeUnmount(reset)
</script>

<template>
  <section v-if="offer" class="provider-points" aria-label="Provider rewards">
    <div class="pp-header">
      <Gift :size="20" aria-hidden="true" />
      <strong>{{ offer.business }} rewards</strong>
      <b>{{ offer.available.toLocaleString() }} pts</b>
    </div>
    <label v-if="offer.points_used && !disabled">
      <input type="checkbox" :checked="used" :disabled="busy" @change="select($event.target.checked)" />
      <span>Use {{ offer.points_used.toLocaleString() }} points to save <strong>{{ currency }} {{ toMajor(offer.discount_minor, currency).toLocaleString() }}</strong>{{ kind === 'memberships' ? ' today' : '' }}</span>
    </label>
    <small v-else-if="disabled && offer.points_used">Points can’t be combined with this offer.</small>
    <small aria-live="polite">Earn {{ (used ? offer.points_earned : offer.earn_without).toLocaleString() }} points after payment.</small>
  </section>
  <button v-else-if="failed" type="button" class="pp-retry" @click="refresh++">Retry loading provider rewards</button>
</template>

<style scoped>
.provider-points { margin-block:16px; padding:14px; color:var(--text); border:1px solid var(--border); border-radius:14px; background:color-mix(in srgb, #16b594 7%, transparent); font-size:14px; line-height:1.45; }
.pp-header, .provider-points label { display:flex; align-items:center; gap:9px; }
.pp-header { flex-wrap:wrap; }
.pp-header strong { flex:1 1 9rem; overflow-wrap:anywhere; }
.pp-header svg { color:var(--text); }
.provider-points label { min-height:44px; cursor:pointer; margin-top:6px; }
.provider-points input { flex:none; width:19px; height:19px; accent-color:#09775e; }
.provider-points small { display:block; color:var(--muted); font-size:13px; margin-top:5px; }
.pp-retry { color:inherit; background:none; border:0; text-decoration:underline; min-height:44px; }
</style>
