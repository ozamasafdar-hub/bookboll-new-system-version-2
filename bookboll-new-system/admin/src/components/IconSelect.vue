<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { Check, ChevronDown } from 'lucide-vue-next'

const props = defineProps({
  modelValue: String, label: { type: String, required: true }, ariaLabel: String,
  options: { type: Array, required: true }, placeholder: { type: String, default: 'Choose an option' },
  required: Boolean,
})
const emit = defineEmits(['update:modelValue'])
const id = useId()
const root = ref(null), trigger = ref(null), menu = ref(null)
const open = ref(false), active = ref(0), above = ref(false), height = ref(320)
const selected = computed(() => props.options.find(o => o.value === props.modelValue))
let query = '', lastTyped = 0

function position() {
  if (!trigger.value) return
  const bounds = trigger.value.getBoundingClientRect()
  const scrollArea = root.value.closest('.me-body')?.getBoundingClientRect()
  const below = Math.min(window.innerHeight, scrollArea?.bottom ?? window.innerHeight) - bounds.bottom - 8
  const top = bounds.top - Math.max(0, scrollArea?.top ?? 0) - 8
  above.value = below < Math.min(300, props.options.length * 44) && top > below
  height.value = Math.max(44, Math.min(320, above.value ? top : below))
}
function reveal() {
  nextTick(() => {
    const list = menu.value, row = list?.children[active.value]
    if (!row) return
    const rowBox = row.getBoundingClientRect(), box = list.getBoundingClientRect()
    if (rowBox.top < box.top) list.scrollTop -= box.top - rowBox.top
    else if (rowBox.bottom > box.bottom) list.scrollTop += rowBox.bottom - box.bottom
  })
}
function outside(event) { if (!root.value?.contains(event.target)) close() }
function show() {
  if (open.value || !props.options.length) return
  position()
  active.value = Math.max(0, props.options.findIndex(o => o.value === props.modelValue))
  open.value = true
  document.addEventListener('pointerdown', outside, true)
  window.addEventListener('resize', position)
  document.addEventListener('scroll', position, true)
  reveal()
}
function close() {
  open.value = false
  query = ''
  document.removeEventListener('pointerdown', outside, true)
  window.removeEventListener('resize', position)
  document.removeEventListener('scroll', position, true)
}
function choose(index) {
  const option = props.options[index]
  if (!option) return
  close()
  emit('update:modelValue', option.value)
  trigger.value?.focus({preventScroll:true})
}
function move(index) {
  active.value = Math.max(0, Math.min(props.options.length - 1, index))
  reveal()
}
function keydown(e) {
  if (e.ctrlKey || e.metaKey || e.altKey) return
  if (e.key === 'Tab') { close(); return }
  if (e.key === 'Escape') {
    if (open.value) { e.preventDefault(); e.stopPropagation(); close() }
    return
  }
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault()
    if (open.value) choose(active.value)
    else show()
    return
  }
  if (['ArrowDown','ArrowUp','Home','End'].includes(e.key)) {
    e.preventDefault()
    const wasOpen = open.value
    show()
    if (e.key === 'Home') move(0)
    else if (e.key === 'End') move(props.options.length - 1)
    else if (wasOpen) move(active.value + (e.key === 'ArrowUp' ? -1 : 1))
    return
  }
  if (e.key.length !== 1) return
  e.preventDefault()
  show()
  const now = Date.now(), letter = e.key.toLocaleLowerCase()
  query = now - lastTyped < 700 ? query + letter : letter
  lastTyped = now
  const repeated = [...query].every(c => c === letter)
  const prefix = repeated ? letter : query
  const first = repeated ? active.value + 1 : active.value
  for (let i = 0; i < props.options.length; i++) {
    const index = (first + i) % props.options.length
    if (props.options[index].label.toLocaleLowerCase().startsWith(prefix)) { move(index); break }
  }
}
onBeforeUnmount(close)
</script>

<template>
  <div ref="root" class="icon-field">
    <label :for="id + '-control'">{{ label }}</label>
    <div class="icon-anchor">
      <button :id="id + '-control'" ref="trigger" type="button" role="combobox" aria-haspopup="listbox"
        :aria-label="ariaLabel || label" :aria-expanded="open" :aria-controls="id + '-list'"
        :aria-activedescendant="open ? id + '-' + active : undefined" :aria-required="required || undefined"
        :class="['icon-trigger',{ 'is-placeholder': !selected }]" @click="open ? close() : show()" @keydown="keydown" @blur="close">
        <component v-if="selected?.icon" :is="selected.icon" :size="17" aria-hidden="true" />
        <span>{{ selected?.label || placeholder }}</span><ChevronDown :size="16" aria-hidden="true" />
      </button>
      <div v-show="open" ref="menu" :id="id + '-list'" role="listbox" :aria-label="ariaLabel || label"
        class="icon-options" :class="{'opens-above': above}" :style="{maxHeight:height+'px'}">
        <div v-for="(option,i) in options" :key="option.value" :id="id + '-' + i" role="option"
          :aria-selected="option.value === modelValue" :class="{highlight: i === active}"
          @mousedown.prevent @click="choose(i)">
          <component v-if="option.icon" :is="option.icon" :size="17" aria-hidden="true" />
          <span>{{ option.label }}</span><Check v-if="option.value === modelValue" :size="16" aria-hidden="true" />
        </div>
      </div>
    </div>
    <slot/>
  </div>
</template>

<style scoped>
.icon-field{display:grid;align-content:start;gap:7px;min-width:0}
.icon-field label{font-size:13px;font-weight:600;color:var(--text)}
.icon-anchor{position:relative;min-width:0}
.icon-trigger,.icon-options [role=option]{display:flex;align-items:center;gap:10px;text-align:start;line-height:1.4;cursor:pointer}
.icon-trigger{width:100%;min-height:44px;border:1px solid var(--border);padding:9px 11px;background:var(--surface);color:var(--text);border-radius:7px;font:inherit;font-size:14px}
.icon-trigger:is(:focus-visible,[aria-expanded=true]){outline:2px solid var(--primary);outline-offset:1px}
.icon-trigger.is-placeholder{color:var(--text-muted)}
.icon-trigger>span,.icon-options span{flex:1;min-width:0;overflow-wrap:anywhere}
.icon-field svg{flex:none;color:var(--text-muted)}
.icon-options{position:absolute;z-index:20;inset-inline:0;top:calc(100% + 4px);background:var(--surface);color:var(--text);box-shadow:0 5px 20px #11252a28;border:1px solid var(--border);border-radius:8px;padding:4px;overflow-y:auto;overscroll-behavior:contain}
.icon-options.opens-above{top:auto;bottom:calc(100% + 4px)}
.icon-options [role=option]{min-height:40px;padding:7px 9px;font-size:13px;border-radius:5px}
.icon-options [role=option]:hover,.icon-options .highlight{background:var(--primary-soft,var(--bg));color:var(--primary-ink)}
.icon-options [aria-selected=true]{font-weight:650}
@media(max-width:600px){.icon-options [role=option]{min-height:44px}}
</style>
