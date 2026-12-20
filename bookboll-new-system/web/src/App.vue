<script setup>
const railwayWorkspace = import.meta.env.VITE_BOOKBOLL_WORKSPACE === 'true'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import PolicyAgreement from '../../shared/PolicyAgreement.vue'
import { customer, customerSignOut } from './lib/customerSession.js'
import { apiFetch, getCustomerToken } from './lib/api.js'
import { isWhiteLabel } from './lib/brand.js'
import { appLang } from './lib/autoTranslate.js'
import CustomerLayout from './customer/CustomerLayout.vue'
import ToastHost from './components/ToastHost.vue'
import ConfirmDialog from './components/ConfirmDialog.vue'
import InputDialog from './components/InputDialog.vue'

const route = useRoute()
const publicPolicy = computed(() => /^\/(?:ar\/)?(terms|privacy-policy)\/?$/.test(route.path))
// Read the reactive user first so signing in on a guest page triggers the gate.
const identity = computed(() => customer.value?.id && getCustomerToken() ? customer.value.id : null)
const cleared = ref(null)
watch([identity, publicPolicy], () => { cleared.value = null }, {flush:'sync'})

onMounted(() => {
  document.documentElement.classList.remove('adm-shell')
  document.documentElement.classList.add('cust-shell')
})
onUnmounted(() => document.documentElement.classList.remove('cust-shell'))
</script>

<template>
  <div v-if="railwayWorkspace" class="railway-workspace-notice" role="status">Railway workspace · Shared database copy · Real payments and messages disabled</div>
  <router-view v-if="identity && publicPolicy" />
  <CustomerLayout v-else-if="!identity || cleared===identity" />
  <PolicyAgreement :router="$router" v-if="identity" :identity="identity"
    :surface="isWhiteLabel?'provider_site':'marketplace'" :api="apiFetch" :locale="appLang"
    :quiet="publicPolicy" @signout="customerSignOut" @checked="cleared = $event ? null : identity" />
  <ToastHost />
  <ConfirmDialog />
  <InputDialog />
</template>

<style>
.railway-workspace-notice { padding: 8px 16px; background: #fff4d6; color: #684a12; text-align: center; font-size: 12px; line-height: 1.4; }
[data-theme="dark"] .railway-workspace-notice { background: #352b1c; color: #ffcf72; }
</style>
