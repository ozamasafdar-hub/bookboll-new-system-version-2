<script setup>
import { onMounted } from 'vue'
import { adminDashboardUrl } from '../lib/crossApp.js'

// Start on the dashboard origin so registration, agreements and all the editors
// share one session. No credentials or registration details cross domains.
const destination = adminDashboardUrl('/get-started')
onMounted(() => window.location.replace(destination))
</script>
<template>
  <main class="signup-redirect"><a :href="destination">Continue to business setup</a></main>
</template>
<style scoped>
.signup-redirect { min-height:70vh; display:grid; place-items:center }
</style>

