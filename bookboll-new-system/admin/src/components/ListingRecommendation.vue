<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { Clock, Timer, Ticket, TrendingUp, ArrowRight } from 'lucide-vue-next'
import { adminBrandVars } from '../lib/adminBrand.js'
import { pricingRecommendations } from '../lib/pricingSetup.js'
defineProps({ features: Array })
const emit=defineEmits(['setup'])
const panel=ref(null), trigger=ref(null), open=ref(false), position=ref({})
let timer
function show() {
  clearTimeout(timer)
  const box=trigger.value.getBoundingClientRect()
  const below=window.innerHeight-box.bottom-14, above=box.top-14
  const opensBelow=below>=360 || below>=above
  const height=Math.min(360,Math.max(80,opensBelow?below:above))
  position.value={left:Math.max(8, Math.min(window.innerWidth-304,box.left))+'px',top:(opensBelow?box.bottom+6:Math.max(8,box.top-height-6))+'px',maxHeight:height+'px'}
  open.value=true
}
function focusFirst(){show();requestAnimationFrame(()=>panel.value?.querySelector('button')?.focus())}
function hide() {clearTimeout(timer);open.value=false}
function stay(){clearTimeout(timer)}
function later() {stay();timer=setTimeout(()=>{if (!panel.value?.contains(document.activeElement) && document.activeElement!==trigger.value) hide()},140)}
function escape(){ hide();trigger.value?.focus();hide() }
onBeforeUnmount(()=>clearTimeout(timer))
</script>
<template>
  <button v-if="features.length" ref="trigger" class="recommend-tag" type="button" :aria-expanded="open" aria-haspopup="dialog" @mouseenter="show" @mouseleave="later" @focus="show" @blur="later" @click.stop="show" @keydown.esc.stop="escape" @keydown.down.prevent="focusFirst" @keydown.tab="if(open && !$event.shiftKey){$event.preventDefault(); focusFirst()}"><TrendingUp :size="14" aria-hidden="true"/>Recommendations to increase sales</button>
  <Teleport to="body"><div v-if="open" ref="panel" role="dialog" aria-label="Listing recommendations" class="recommend-pop" :style="[adminBrandVars,position]" @mouseenter="stay" @mouseleave="later" @focusin="stay" @focusout="later" @keydown.esc.stop="escape">
    <button v-for="key in features" :key="key" type="button" @click="hide(); emit('setup',key)"><component :is="({dynamic:TrendingUp,extension:Clock,last_minute:Timer,comeback:Ticket})[key]" :size="18"/><span><strong>{{ pricingRecommendations[key].title }}</strong><small>{{ pricingRecommendations[key].description }}</small></span><ArrowRight :size="16"/></button>
    <button class="dismiss" type="button" @click="escape">Close</button>
  </div></Teleport>
</template>
<style scoped>
.recommend-tag {
  display:inline-flex; align-items:center; gap:6px; max-width:100%;
  margin:0; padding:5px 8px; border-radius:6px; cursor:pointer;
  font:inherit; font-size:12px; font-weight:600; line-height:1.4; text-align:start;
  color:#1648ba; background:#edf4ff; border:1px solid #b9d2ff;
}
html.adm-dark .recommend-tag { color:#a9ceff; background:#192f50; border-color:#355b91; }
.recommend-tag:hover, .recommend-tag[aria-expanded="true"] { border-color:currentColor; }
.recommend-tag:focus-visible { outline:2px solid currentColor; outline-offset:2px; }
.recommend-tag svg { flex-shrink:0; }
@media (max-width:640px) { .recommend-tag { min-height:40px; } }
.recommend-pop{position:fixed;z-index:12000;width:min(296px,94vw);max-height:calc(100dvh - 24px);overflow-y:auto;box-sizing:border-box;padding:8px;background:var(--surface,#fff);color:var(--text);box-shadow:0 8px 30px #14314a25;border:1px solid var(--border);border-radius:9px}.recommend-pop button{display:flex;align-items:center;width:100%;gap:10px;padding:8px;background:none;border:0;text-align:left;color:var(--primary-ink);font:inherit;cursor:pointer}.recommend-pop button:hover,.recommend-pop button:focus-visible{background:var(--primary-soft)}.recommend-pop svg{flex-shrink:0}.recommend-pop button>span{flex:1}.recommend-pop small{display:block;color:var(--text-muted);font-size:12px}.recommend-pop .dismiss{justify-content:flex-end;font-size:12px}
</style>
