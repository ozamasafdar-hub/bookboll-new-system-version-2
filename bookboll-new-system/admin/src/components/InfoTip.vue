<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { Info } from 'lucide-vue-next'

const props = defineProps({
  text: { type: String, default: '' },
  label: { type: String, default: 'More information' },
  width: { type: Number, default: 250 },
})
const id = useId()
const anchor = ref(null), popup = ref(null), show = ref(false), above = ref(false)
const pos = ref({left:0,top:0,arrow:0})
const style = computed(() => ({left:pos.value.left+'px',top:pos.value.top+'px','--tip-arrow':pos.value.arrow+'px',maxWidth:`min(${props.width}px, calc(100vw - 24px))`}))
let pinned = false, closeTimer

function place() {
  if (!anchor.value || !popup.value) return
  const r = anchor.value.getBoundingClientRect(), box = popup.value.getBoundingClientRect()
  const middle = r.left+r.width/2
  const left = Math.max(12, Math.min(middle-box.width/2, window.innerWidth-box.width-12))
  above.value = r.top >= box.height+16 || window.innerHeight-r.bottom < box.height+16
  pos.value = {left, top:Math.max(8,above.value ? r.top-box.height-8 : r.bottom+8),arrow:Math.max(10,Math.min(box.width-10,middle-left))}
}
function outside(e) {
  if (!anchor.value?.contains(e.target) && !popup.value?.contains(e.target)) close()
}
function escape(e) { if(e.key==='Escape') close() }
function close() {
  clearTimeout(closeTimer)
  pinned=false
  show.value=false
  window.removeEventListener('scroll',close,true)
  window.removeEventListener('resize',place)
  document.removeEventListener('pointerdown',outside,true)
  document.removeEventListener('keydown',escape)
}
async function open() {
  clearTimeout(closeTimer)
  if (show.value) return
  show.value=true
  window.addEventListener('scroll',close,{capture:true,passive:true})
  window.addEventListener('resize',place)
  document.addEventListener('pointerdown',outside,true)
  document.addEventListener('keydown',escape)
  await nextTick()
  place()
}
function toggle() { if(pinned) close(); else {pinned=true;open()} }
function leave() { if(!pinned && document.activeElement!==anchor.value) closeTimer=setTimeout(close,120) }
onBeforeUnmount(close)
</script>

<template>
  <span ref="anchor" class="infotip" role="button" tabindex="0" :aria-label="label" :aria-expanded="show" :aria-describedby="show?id:undefined"
    @pointerenter="e=>{if(e.pointerType==='mouse')open()}" @pointerleave="leave" @focus="open" @blur="close"
    @click.stop.prevent="toggle" @keydown.enter.stop.prevent="toggle" @keydown.space.stop.prevent="toggle">
    <Info :size="15" aria-hidden="true"/>
    <Teleport to="body">
      <span v-if="show" ref="popup" :id="id" role="tooltip" class="infotip-pop" :class="{above}" :style="style"
        @pointerenter="open" @pointerleave="leave"><slot>{{text}}</slot></span>
    </Teleport>
  </span>
</template>

<style scoped>
.infotip { display:inline-flex; align-items:center; justify-content:center; flex:none; color:var(--text-muted); cursor:help; margin-inline-start:4px; vertical-align:middle; border-radius:50%; }
.infotip:hover,.infotip:focus { color:var(--primary-ink); }
.infotip:focus-visible { outline:2px solid currentColor; outline-offset:1px; }
.infotip-pop { position:fixed; z-index:9999; box-sizing:border-box; width:max-content; background:#0f172a; color:#fff; font-size:13px; line-height:1.5; font-weight:400; text-align:start; padding:10px 13px; border-radius:8px; box-shadow:0 5px 20px #0003; }
.infotip-pop::after { content:''; position:absolute; left:var(--tip-arrow); bottom:100%; transform:translateX(-50%); border:5px solid transparent; border-bottom-color:#0f172a; }
.infotip-pop.above::after { bottom:auto; top:100%; border-bottom-color:transparent; border-top-color:#0f172a; }
</style>
