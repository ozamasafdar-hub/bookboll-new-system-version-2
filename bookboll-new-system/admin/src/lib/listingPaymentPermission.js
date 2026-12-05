import { computed, ref, watch } from 'vue'
import { apiFetch } from './api.js'

export function useListingPaymentPermission(venueId, isPlatformAdmin) {
  const delegated = ref(false)
  watch([venueId, isPlatformAdmin], async ([id, admin], _, onCleanup) => {
    let current = true
    onCleanup(() => { current = false })
    delegated.value = false
    if (!id || admin) return
    const result = await apiFetch('/admin/venues/' + encodeURIComponent(id) + '/listing-payment-permission')
    if (current && result.success) delegated.value = result.data?.allowed === true
  }, { immediate: true, flush: 'sync' })
  return computed(() => isPlatformAdmin() || delegated.value)
}
