<script setup>
import { ArrowLeft, ArrowRight, Loader } from 'lucide-vue-next'
defineProps({ bottom:Boolean, label:String, context:String, busy:Boolean, showNext:{type:Boolean,default:true} })
defineEmits(['back','next'])
</script>
<template>
  <nav class="host-flow-actions" :class="{'host-flow-bottom':bottom}" :aria-label="bottom ? 'Bottom step navigation' : 'Top step navigation'">
    <span v-if="bottom" class="host-flow-context">{{ context }}</span>
    <div class="host-flow-buttons">
      <button type="button" class="host-flow-back" :disabled="busy" @click="$emit('back')"><ArrowLeft :size="17"/> Back</button>
      <button v-if="showNext" type="button" class="host-flow-next" :disabled="busy" :aria-busy="busy" @click="$emit('next')"><Loader v-if="busy" :size="17" class="host-flow-spinner"/><span>{{ label }}</span><ArrowRight v-if="!busy" :size="17"/></button>
    </div>
  </nav>
</template>
<style scoped>
.host-flow-actions{margin:0 0 24px}.host-flow-buttons{display:flex;align-items:stretch;gap:12px;justify-content:space-between;width:100%}.host-flow-actions button{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:48px;padding:12px 18px;border-radius:10px;font:inherit;font-size:14px;font-weight:650;cursor:pointer}.host-flow-actions svg{flex-shrink:0}.host-flow-back{border:1px solid var(--border);background:var(--surface);color:var(--text)}.host-flow-next{border:1px solid transparent;background:var(--brand,#1765ef);color:var(--brand-on,#fff);max-width:75%}.host-flow-actions button:disabled{opacity:.6;cursor:wait}.host-flow-actions button:focus-visible{outline:3px solid var(--brand-ink);outline-offset:3px}.host-flow-bottom{position:sticky;bottom:12px;z-index:40;display:flex;align-items:center;gap:24px;margin:24px 0 0;padding:14px 16px;border:1px solid var(--border);border-radius:12px;background:var(--surface);box-shadow:0 -4px 20px #0000000c}.host-flow-bottom .host-flow-buttons{width:auto;flex:1}.host-flow-context{font-size:13px;line-height:1.5;color:var(--text-muted);max-width:40%}.host-flow-spinner{animation:flow-spin 1s linear infinite}@keyframes flow-spin{to{transform:rotate(360deg)}}
@media(max-width:760px){.host-flow-bottom{position:fixed;left:0;right:0;bottom:0;border-radius:0;margin:0;padding:10px 16px calc(10px + env(safe-area-inset-bottom,0px));display:block}.host-flow-context{display:block;max-width:none;font-size:12px;margin-bottom:8px}.host-flow-next{flex:1;min-width:0;max-width:none}.host-flow-actions button{padding:12px;font-size:14px}.host-flow-actions:not(.host-flow-bottom){margin-bottom:20px}}
@media(prefers-reduced-motion:reduce){.host-flow-spinner{animation:none}}
</style>
