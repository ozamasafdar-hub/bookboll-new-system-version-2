<script setup>
import { Sun, Moon } from 'lucide-vue-next'
import { setupTheme, toggleSetupTheme } from '../lib/adminTheme.js'
</script>

<template>
  <button class="setup-tone" type="button" :aria-label="setupTheme==='dark'?'Switch to light mode':'Switch to dark mode'"
    :title="setupTheme==='dark'?'Switch to light mode':'Switch to dark mode'" @click="toggleSetupTheme">
    <component :is="setupTheme==='dark'?Sun:Moon" aria-hidden="true" :size="18" />
  </button>
</template>

<style scoped>
button.setup-tone { display:inline-grid; place-items:center; flex:none; width:40px; height:40px; background:transparent;
  border:1px solid var(--border); color:var(--text-secondary); border-radius:50%; cursor:pointer; padding:0; margin-inline-start:auto }
button.setup-tone:hover { color:var(--primary-ink); background:var(--primary-soft) }
button.setup-tone:focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px }
</style>
