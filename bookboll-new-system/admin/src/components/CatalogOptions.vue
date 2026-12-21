<script setup>
import { nextTick, ref } from 'vue'
import { Ellipsis } from 'lucide-vue-next'

defineProps({ label: {type: String, required: true} })
const trigger = ref(null)
const open = ref(false)
const above = ref(false)

function toggle() {
  trigger.value.focus()
  const {top, bottom} = trigger.value.getBoundingClientRect()
  above.value = window.innerHeight - bottom < 190 && top > 190
  open.value = !open.value
}
function dismiss() {
  open.value = false
  trigger.value?.focus()
}
function leave({currentTarget}) {
  nextTick(() => { if (!currentTarget.contains(document.activeElement)) open.value = false })
}
</script>
<template>
  <div class="options" @focusout="leave" @keydown.esc.stop="dismiss">
    <button ref="trigger" class="options-trigger" type="button" :aria-expanded="open" :aria-label="label" :title="label" @click="toggle">
      <Ellipsis :size="18"/>
    </button>
    <div v-if="open" @mousedown.prevent class="options-panel" :class="{above}" @click="open = false">
      <slot/>
    </div>
  </div>
</template>
<style scoped>
.options {position:relative;flex:none}
.options-trigger {display:grid;place-items:center;width:36px;height:36px;border-radius:9px;color:var(--text-muted);background:var(--surface);border:1px solid var(--border);cursor:pointer}
.options-trigger:is(:hover,[aria-expanded=true]) {color:var(--primary-ink);border-color:currentColor}
.options-panel {position:absolute;inset-inline-end:0;top:calc(100% + 5px);padding:6px;border-radius:12px;border:1px solid var(--border);box-shadow:var(--shadow-lg);background:var(--surface);z-index:60;width:210px}
.options-panel.above {bottom:calc(100% + 5px);top:auto}
.options-panel :deep(button) {font:inherit;font-size:13px;font-weight:550;display:flex;align-items:center;gap:10px;width:100%;padding:10px;background:none;color:var(--text);border:0;border-radius:7px;cursor:pointer;text-align:start}
.options-panel :deep(button:hover) {background:var(--bg)}
.options-panel :deep(.danger) {color:var(--danger-ink)}
.options-panel :deep(.danger:hover) {background:var(--danger-bg)}
.options-panel :deep(svg) {flex:none}
@media(max-width:700px){.options-trigger{width:40px;height:40px}.options-panel :deep(button){min-height:44px}}
</style>
