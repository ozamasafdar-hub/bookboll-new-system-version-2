<script setup>
import { Navigation } from 'lucide-vue-next'

defineProps({ url: String })
</script>

<template>
  <a v-if="url?.startsWith('https://www.google.com/maps/')" class="venue-directions"
    :href="url" target="_blank" rel="noopener noreferrer" aria-label="Get directions in Google Maps (opens in a new tab)">
    <Navigation :size="15" aria-hidden="true" /> Get directions
  </a>
</template>

<style scoped>
.venue-directions {
  display:inline-flex; align-items:center; gap:6px; min-height:44px;
  color:var(--brand-ink, var(--brand)); font-size:14px; font-weight:600; text-underline-offset:3px;
}
.venue-directions:hover, .venue-directions:focus-visible { text-decoration:underline }
</style>
