import { computed, ref, watch } from 'vue'
import { apiFetch, getCustomerToken } from '../lib/api.js'
import { customer } from '../lib/customerSession.js'
import { isWhiteLabel } from '../lib/brand.js'

// All cards in a rail share one public catalogue. Never cache a customer's balance here.
const directory = ref([])
let loading = false, refreshed = 0
export function useProgrammes() {
  if (!isWhiteLabel.value && !loading && Date.now() - refreshed > 60000) {
    loading = true
    apiFetch('/marketplace/provider-rewards').then(res => {
      if (res.success) {
        directory.value = res.data.programmes
        refreshed = Date.now()
      }
    }).catch(() => {}).finally(() => { loading = false })
  }
  return computed(() => isWhiteLabel.value ? [] : directory.value)
}

export const programmeKey = item => item.business_id + '-' + item.currency
export function saving(rules, points) {
  return rules ? Math.floor((points || 0) / rules.redeem_points) * rules.discount_units : 0
}

export function useRewardData(query) {
  const data = ref(null)
  watch([() => customer.value?.id, isWhiteLabel, query], async ([id, branded, filters], _, invalidate) => {
    data.value = null
    if (!id || branded || !filters || !getCustomerToken()) return
    let stale = false
    invalidate(() => { stale = true })
    const res = await apiFetch('/customer/provider-rewards', { query: filters }).catch(() => null)
    if (!stale && res?.success) data.value = res.data
  }, { immediate: true })
  return data
}

export function useBookingRewards(ready = () => true) {
  const activity = useRewardData(() => ready() && { booking_activity: 1 })
  return id => {
    const row = activity.value?.entries?.[id]
    if (!row) return ''
    return [row.earned && row.earned + ' pts earned', row.pending && row.pending + ' pts pending'].filter(Boolean).join(' · ')
  }
}
