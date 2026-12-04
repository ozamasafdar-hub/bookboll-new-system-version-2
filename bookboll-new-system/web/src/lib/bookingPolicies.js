import { onMounted, ref } from 'vue'
import { apiFetch } from './api.js'

// Share concurrent reads. A new checkout or terms visit fetches the current policy.
let pending
function fetchPolicies() {
  if (!pending) {
    pending = apiFetch('/marketplace/booking-policies')
      .then(result => {
        if (!result.success || !result.data) throw new Error('Could not load booking policies.')
        return result.data
      }).finally(() => { pending = null })
  }
  return pending
}

export function useBookingPolicies() {
  const policies = ref(null)
  const failed = ref(false)
  async function reload() {
    failed.value = false
    try { policies.value = await fetchPolicies() }
    catch { failed.value = true }
  }
  onMounted(reload)
  return { policies, failed, reload }
}
