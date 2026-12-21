<script setup>
import { X } from 'lucide-vue-next'
import { adminBrand, adminLogoSquareStyle } from '../lib/adminBrand.js'
import BrandMark from './BrandMark.vue'
import SetupThemeToggle from './SetupThemeToggle.vue'
import '../styles/setupListing.css'

defineProps({ busy: Boolean, closeLabel: { type: String, required: true } })
defineEmits(['close'])
</script>

<template>
  <header class="sl-bar">
    <div class="ps-mark">
      <span :style="adminLogoSquareStyle"><img v-if="adminBrand.logo" :src="adminBrand.logo" alt="" /><BrandMark v-else /></span>
      Bookboll <small>for Business</small>
    </div>
    <SetupThemeToggle />
    <button type="button" class="bb-drawer-close" :aria-label="closeLabel" :disabled="busy" @click="$emit('close')">
      <X :size="18" aria-hidden="true" />
    </button>
  </header>
</template>
