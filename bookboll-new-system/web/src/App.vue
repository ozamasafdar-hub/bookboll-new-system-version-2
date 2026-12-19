<script setup>
const railwayWorkspace = import.meta.env.VITE_BOOKBOLL_WORKSPACE === 'true'
import { onMounted, ref } from 'vue'
import PolicyAgreement from '../../shared/PolicyAgreement.vue'
import { customer, customerSignOut } from './lib/customerSession.js'
import { apiFetch, getCustomerToken } from './lib/api.js'
import { isWhiteLabel } from './lib/brand.js'
import { appLang } from './lib/autoTranslate.js'
import CustomerLayout from './customer/CustomerLayout.vue'
import ToastHost from './components/ToastHost.vue'
import ConfirmDialog from './components/ConfirmDialog.vue'
import InputDialog from './components/InputDialog.vue'

// A first visit should show a single prompt. The city selector stays available in the header.
const waitForAgreement = ref(!!customer.value?.id && !!getCustomerToken())

onMounted(() => {
  document.documentElement.classList.remove('adm-shell')
})
</script>

<template>
  <div v-if="railwayWorkspace" class="railway-workspace-notice" role="status">Railway workspace · Shared database copy · Real payments and messages disabled</div>
  <CustomerLayout :wait-for-agreement="waitForAgreement" />
  <PolicyAgreement v-if="customer?.id && getCustomerToken()" :identity="customer.id"
    :surface="isWhiteLabel?'provider_site':'marketplace'" :api="apiFetch" :locale="appLang"
    :quiet="/\/(terms|privacy-policy)\/?$/.test($route.path)" @signout="customerSignOut" @checked="waitForAgreement = $event" />
  <ToastHost />
  <ConfirmDialog />
  <InputDialog />
</template>

<style>
.railway-workspace-notice { padding: 8px 16px; background: #fff4d6; color: #684a12; text-align: center; font-size: 12px; line-height: 1.4; }
[data-theme="dark"] .railway-workspace-notice { background: #352b1c; color: #ffcf72; }
</style>
