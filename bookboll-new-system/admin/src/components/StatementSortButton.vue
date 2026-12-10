<script setup>
import { ArrowUp, ArrowDown, ArrowUpDown } from 'lucide-vue-next'
defineProps({field:String,sort:String,direction:String,label:String})
defineEmits(['sort'])
</script>
<template><button type="button" class="statement-sort" :aria-label="'Sort by '+label" :title="sort===field?(direction==='asc'?'Ascending — click for descending':'Descending — click for ascending'):'Sort by '+label" @click="$emit('sort',field)">{{label}}<ArrowDown v-if="sort===field&&direction==='desc'" :size="13"/><ArrowUp v-else-if="sort===field" :size="13"/><ArrowUpDown v-else :size="13"/></button></template>
<style scoped>.statement-sort{display:inline-flex;align-items:center;gap:6px;border:0;padding:4px 0;background:none;color:inherit;font:inherit;cursor:pointer;white-space:nowrap}.statement-sort:hover{color:var(--primary,#2463eb)}.statement-sort:focus-visible{outline:2px solid var(--primary,#2463eb);outline-offset:4px}.statement-sort svg{flex:none}</style>
