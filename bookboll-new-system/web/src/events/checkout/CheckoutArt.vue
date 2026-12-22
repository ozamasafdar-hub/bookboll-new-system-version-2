<script setup>
defineProps({ scene: { type: String, required: true } })
const artwork = import.meta.glob('./art/*.svg', { eager: true, query: '?url', import: 'default' })
</script>

<template>
  <span class="checkout-art" aria-hidden="true">
    <img v-for="theme in ['light', 'dark']" :key="theme" :class="theme"
      :src="artwork['./art/' + scene + '-' + theme + '.svg']" alt="" width="122" height="82" />
  </span>
</template>

<style scoped>
.checkout-art { display: block; aspect-ratio: 122/82; }
img { display: block; width: 100%; height: 100%; object-fit: contain; }
.dark { display: none; }
:global(html.cust-dark .checkout-art img.light) { display: none; }
:global(html.cust-dark .checkout-art img.dark) { display: block; }
</style>
