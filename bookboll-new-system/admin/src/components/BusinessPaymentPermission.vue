<script setup>
import { ref, watch } from 'vue'
import { apiFetch } from '../lib/api.js'

const props = defineProps({ businessId: { type: [String, Number], required: true } })
const allowed = ref(false), ready = ref(false), busy = ref(false), message = ref('')
async function load(id) {
  ready.value = false
  message.value = ''
  const response = await apiFetch('/admin/businesses/' + id + '/listing-payment-permission')
  if (id !== props.businessId) return
  if (!response.success) { message.value = response.message; return }
  allowed.value = response.data.allowed
  ready.value = true
}
watch(() => props.businessId, load, { immediate: true })
async function change(event) {
  const id = props.businessId, selected = event.target.checked
  event.target.checked = allowed.value
  busy.value = true
  const response = await apiFetch('/admin/businesses/' + id + '/listing-payment-permission', { method: 'PUT', body: { allowed: selected } })
  busy.value = false
  if (id !== props.businessId) return
  if (response.success) allowed.value = response.data.allowed
  message.value = response.success ? 'Payment permission saved.' : response.message
}
</script>
<template>
  <fieldset class="payment-permission">
    <legend>Listing payment options</legend>
    <label><input type="checkbox" :checked="allowed" :disabled="!ready || busy" @change="change" />Let this business choose whether full online payment is required</label>
    <small>Business admins can turn off full online booking payments and offer memberships by phone. Turning this off restores online payment for listings the business changed.</small>
    <span role="status">{{ message }}</span>
    <button v-if="message && !ready" type="button" class="btn btn-secondary btn-sm" @click="load(businessId)">Retry</button>
  </fieldset>
</template>
<style scoped>
.payment-permission{margin:12px 0 0;padding:12px 14px;border:1px solid var(--border);border-radius:8px;display:grid;gap:6px}
legend,label{font-weight:600}label{display:flex;gap:8px;align-items:center}input{accent-color:var(--primary)}
small{color:var(--text-muted)}span:empty{display:none}
</style>
