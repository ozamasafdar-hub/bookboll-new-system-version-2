<script setup>
import { Clock3 } from 'lucide-vue-next'
import PickerSelect from './PickerSelect.vue'
defineProps({modelValue:{default:0},disabled:Boolean})
defineEmits(['update:modelValue'])
const options=[{value:10,label:'10 minutes'},{value:30,label:'30 minutes'},{value:60,label:'1 hour'},{value:0,label:'Never',sub:'Keep the link open until paid or closed'}]
</script>
<template>
<section class="member-timeout">
<label><Clock3 :size="17"/>Payment link timeout</label>
<PickerSelect :model-value="modelValue" @update:model-value="$emit('update:modelValue',Number($event))" :options="options" :disabled="disabled" aria-label="Payment link timeout"/>
<p>Only the link expires. Existing access stays unchanged; members awaiting payment stay pending.</p>
</section>
</template>
<style scoped>
.member-timeout{padding:16px;border:1px solid var(--border);border-radius:12px;margin-top:18px;background:var(--surface)}
.member-timeout label{display:flex;gap:8px;align-items:center;font-size:13px;font-weight:650;margin-bottom:10px}
.member-timeout p{font-size:12px;color:var(--text-muted);line-height:1.5;margin:10px 0 0}
</style>
