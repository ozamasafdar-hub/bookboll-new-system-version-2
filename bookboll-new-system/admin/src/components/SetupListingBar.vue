<script setup>
import { ArrowLeft } from 'lucide-vue-next'
import { adminBrand, adminLogoSquareStyle } from '../lib/adminBrand.js'
import BrandMark from './BrandMark.vue'
import SetupThemeToggle from './SetupThemeToggle.vue'
import '../styles/setupListing.css'

defineProps({ busy: Boolean })
defineEmits(['close'])
</script>

<template>
  <header class="sl-bar">
    <div class="ps-mark">
      <span :style="adminLogoSquareStyle"><img v-if="adminBrand.logo" :src="adminBrand.logo" alt="" /><BrandMark v-else /></span>
      Bookboll <small>for Business</small>
    </div>
    <SetupThemeToggle />
    <button type="button" class="sl-return" :disabled="busy" @click="$emit('close')">
      <ArrowLeft :size="17" aria-hidden="true" /> Back to listings
    </button>
  </header>
</template>
