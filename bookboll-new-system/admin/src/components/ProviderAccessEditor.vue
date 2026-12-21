<script setup>
import { computed } from 'vue'
import { Building2, CalendarDays, Download, GraduationCap, LockKeyhole, MapPin, Wallet } from 'lucide-vue-next'
import StaffAccessDrawer from './StaffAccessDrawer.vue'
import { effectiveCaps } from '../lib/permissions.js'

const props = defineProps({
  modelValue: Object, editing: Object, roles: { type: Array, default: () => [] },
  locations: { type: Array, default: () => [] }, listings: { type: Array, default: () => [] },
  programs: { type: Array, default: () => [] }, actorCaps: Array, businessName: String, defaultIso: String,
  warning: String, error: String, saving: Boolean, loading: Boolean, result: Object,
  allowWholeBusiness: { type: Boolean, default: true }, requiredListingIds: { type: Array, default: () => [] },
  requiredProgramIds: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue', 'close', 'save', 'retry'])
const form = computed(() => props.modelValue)
const owner = computed(() => form.value.role === 'provider_admin')
const caps = computed(() => effectiveCaps(form.value.role, form.value.custom_permissions))
function withinVenues(items) {
  const venues = form.value.assigned_location_ids
  return items.filter(i => !venues?.length || venues.some(id => String(id) === String(i.location_id ?? i.venue_id)))
}
const fields = computed(() => [
  { key: 'assigned_location_ids', label: 'Venues', icon: MapPin, items: props.locations, required: !props.allowWholeBusiness },
  { key: 'assigned_listing_ids', label: 'Booking listings', icon: CalendarDays,
    items: props.listings, choices: withinVenues(props.listings), required: !!props.requiredListingIds.length },
  { key: 'assigned_program_ids', label: 'Membership programs', icon: GraduationCap,
    items: props.programs, choices: withinVenues(props.programs), required: !!props.requiredProgramIds.length },
])
const limited = computed(() => !owner.value && fields.value.some(field => form.value[field.key]?.length))
const keyAccess = computed(() => [
  { label: 'Data exports', allowed: caps.value.some(c => c.startsWith('export_')), icon: Download },
  { label: 'Business wallet', allowed: caps.value.includes('view_wallet') && !limited.value, icon: Wallet,
    note: limited.value ? 'Requires whole-business access' : null },
  { label: 'Bank settings', allowed: owner.value && caps.value.includes('manage_payouts'), icon: Building2 },
  { label: 'Stripe refunds', allowed: false, icon: LockKeyhole, note: 'Bookboll only' },
])
</script>

<template>
  <StaffAccessDrawer :model-value="form" :editing="editing" :roles="roles" :actor-caps="actorCaps"
    :business-name="businessName" :default-iso="defaultIso" :warning="warning" :error="error"
    :saving="saving" :loading="loading" :result="result" :fields="fields" :unrestricted="owner"
    :caps="caps" :key-access="keyAccess" @update:model-value="emit('update:modelValue', $event)"
    @retry="emit('retry')" @close="emit('close')" @save="emit('save')" />
</template>
