<script setup>
import { computed } from 'vue'
import { BarChart3, Building2, Globe2, Landmark, MapPin, Shield, Wallet } from 'lucide-vue-next'
import StaffAccessDrawer from './StaffAccessDrawer.vue'
import { effectiveCaps } from '../lib/permissions.js'

const props = defineProps({
  modelValue: Object, editing: Object, scopedActor: Boolean, roles: Array, countries: Array, cities: Array,
  businesses: Array, locations: Array, actorCaps: Array, warning: String, error: String, saving: Boolean,
})
const emit = defineEmits(['update:modelValue', 'close', 'save'])
const form = computed(() => props.modelValue)
const unrestricted = computed(() => form.value.role === 'super_admin' || form.value.platform_scope_all)
const selected = (key, id) => !form.value[key]?.length || form.value[key].some(v => String(v) === String(id))
const fields = computed(() => [
  { key: 'assigned_country_ids', label: 'Countries', icon: Globe2, items: props.countries, required: form.value.role === 'country_admin' },
  { key: 'assigned_city_ids', label: 'Cities', icon: Landmark, items: props.cities,
    choices: props.cities.filter(c => selected('assigned_country_ids', c.country_id)) },
  { key: 'assigned_business_ids', label: 'Businesses', icon: Building2, items: props.businesses },
  { key: 'assigned_location_ids', label: 'Venues', icon: MapPin, items: props.locations },
])
const matches = computed(() => props.locations.filter(v => {
  const cityCountry = props.cities.find(c => String(c.id) === String(v.city_id))?.country_id
  const business = v.business_id || props.businesses.find(b => b.owner_user_id && String(b.owner_user_id) === String(v.owner_user_id))?.id
  return (selected('assigned_country_ids', v.country_id) || selected('assigned_country_ids', cityCountry)) && selected('assigned_city_ids', v.city_id)
    && selected('assigned_business_ids', business) && selected('assigned_location_ids', v.id)
}))
const caps = computed(() => effectiveCaps(form.value.role, form.value.custom_permissions))
const keyAccess = computed(() => [
  { label: 'Bookboll credit refunds', allowed: caps.value.includes('refund_credit'), icon: Wallet },
  { label: 'Stripe refunds', allowed: caps.value.includes('refund_stripe'), icon: Shield },
  { label: 'Customer wallets', allowed: caps.value.includes('view_customer_wallets'), icon: Wallet },
  { label: 'Data exports', allowed: caps.value.some(c => c.startsWith('export_')), icon: BarChart3 },
])
</script>

<template>
  <StaffAccessDrawer platform :model-value="form" :editing="editing" :roles="roles" :actor-caps="actorCaps"
    :warning="warning" :error="error" :saving="saving" :fields="fields" :matches="matches"
    :scoped-actor="scopedActor" :unrestricted="unrestricted" :caps="caps" :key-access="keyAccess"
    @update:model-value="emit('update:modelValue', $event)" @close="emit('close')" @save="emit('save')" />
</template>
