<script setup>
import { inject } from 'vue'
const images = import.meta.glob('./art/*.svg', { eager: true, query: '?url', import: 'default' })
const dark = inject('dark')
defineProps({ scene: { type: String, required: true } })
</script>
<template>
  <img class="spot" alt="" aria-hidden="true" :src="images['./art/' + scene + (dark ? '-dark' : '-light') + '.svg']" />
</template>
