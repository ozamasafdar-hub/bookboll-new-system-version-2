<script setup>
/**
 * PickerSelect — a custom (non-native) select dropdown.
 *  • v-model holds the chosen option's `value`.
 *  • options: [{ value, label, sub?, right?, disabled? }]
 *  • Shows a "Create new…" action INSIDE the menu (footer) when `createLabel` is set,
 *    so creating a new item lives with the choices rather than as an outside button.
 *
 *  <PickerSelect v-model="x" :options="opts" placeholder="Select…"
 *                create-label="Create a new add-on" @create="openModal" />
 */
import { ref, computed, nextTick, onMounted, onUnmounted } from 'vue'
import { ChevronDown, Check, Plus, Pencil, Trash2, Search } from 'lucide-vue-next'

import { adminBrandVars } from '../lib/adminBrand.js'

const props = defineProps({
  disabled: Boolean,
  inputId: String,
  modelValue: { default: '' },
  options:    { type: Array, default: () => [] },   // [{ value, label, sub, right, disabled }]
  placeholder:{ type: String, default: 'Select…' },
  createLabel:{ type: String, default: '' },
  ariaLabel:  { type: String, default: '' },
  searchable: { type: Boolean, default: false },
  createFromQuery: { type: Boolean, default: false },
  emptyText:  { type: String, default: 'Nothing here yet' },
  editable:   { type: Boolean, default: false },    // show a pencil to edit each option
  deletable:  { type: Boolean, default: false },    // show a trash to delete each option
})
const emit = defineEmits(['update:modelValue', 'create', 'edit', 'delete'])

const open = ref(false)
const root = ref(null)
const panel = ref(null), dropdownStyle = ref({})
const uid = 'picker-' + Math.random().toString(36).slice(2)
const trigger = ref(null)
const searchInput = ref(null)
const query = ref('')
const filtered = computed(() => props.options.filter(o => `${o.label} ${o.sub || ''}`.toLowerCase().includes(query.value.trim().toLowerCase())))
/* Option values are ints from the catalogue endpoints (/admin/resources,
   /admin/add-ons) but strings from the listing dashboard, which casts ids on
   the way out. A strict === left already-attached items looking unselected, so
   match on string form instead. */
const sameValue = (a, b) => a != null && b != null && String(a) === String(b)
const selected = computed(() => props.options.find(o => sameValue(o.value, props.modelValue)) || null)

function positionDropdown() {
  if (!open.value || !trigger.value) return
  const r = trigger.value.getBoundingClientRect()
  const viewport = window.visualViewport
  const topEdge = (viewport?.offsetTop || 0) + 12
  const leftEdge = (viewport?.offsetLeft || 0) + 12
  const height = Math.max(1, (viewport?.height || window.innerHeight) - 24)
  const availableWidth = Math.max(1, (viewport?.width || window.innerWidth) - 24)
  const width = Math.min(Math.max(r.width, 260), availableWidth)
  const bottomEdge = topEdge + height
  const below = bottomEdge - Math.max(topEdge, r.bottom + 4)
  const above = Math.min(bottomEdge, r.top - 4) - topEdge
  const opensAbove = below < 280 && above > below
  // A mobile keyboard can leave too little space on either side of the field.
  const useViewport = Math.max(above, below) < 240
  const maxHeight = Math.min(360, useViewport ? height : opensAbove ? above : below)
  const placement = opensAbove && !useViewport
    ? { bottom: (window.innerHeight - Math.min(bottomEdge, r.top - 4)) + 'px' }
    : { top: (useViewport ? topEdge : Math.max(topEdge, r.bottom + 4)) + 'px' }
  dropdownStyle.value = {
    width: width + 'px', left: Math.max(leftEdge, Math.min(r.left, leftEdge + availableWidth - width)) + 'px',
    maxHeight: maxHeight + 'px', ...placement,
  }
}
async function toggle(event) {
  if (props.disabled) return
  if (open.value) { close(); return }
  open.value = true
  query.value = ''
  await nextTick(); positionDropdown()
  await nextTick()
  const touch = event?.detail > 0 && window.matchMedia('(pointer: coarse)').matches
  ;(touch ? panel.value : searchInput.value || panel.value)?.focus({ preventScroll: true })
}
function close(focus = true) { open.value = false; if (focus) trigger.value?.focus({ preventScroll: true }) }
function pick(o) { if (o.disabled) return; emit('update:modelValue', o.value); close() }
function onCreate() { close(); if (props.createFromQuery) emit('create', query.value.trim()); else emit('create') }
function onEdit(o) { close(); emit('edit', o.value) }
function onDelete(o) { close(); emit('delete', o.value) }
function onDoc(e) { if (open.value && !root.value?.contains(e.target) && !panel.value?.contains(e.target)) close(false) }
function onKey(e) {
  if (e.key === 'Escape' && open.value) { e.preventDefault(); e.stopPropagation(); close() }
  if (['ArrowDown', 'ArrowUp'].includes(e.key) && open.value) {
    e.preventDefault()
    const items = [...panel.value.querySelectorAll('button:not([disabled])')]
    const index = items.indexOf(document.activeElement)
    const next = index < 0 ? (e.key === 'ArrowDown' ? 0 : items.length - 1) : (index + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length
    items[next]?.focus()
  }
  if (e.key === 'Tab' && open.value) {
    const items = [...panel.value.querySelectorAll('input,button:not([disabled])')]
    if ((e.shiftKey && document.activeElement === items[0]) || (!e.shiftKey && document.activeElement === items.at(-1))) {
      e.preventDefault(); close()
    }
  }
}
onMounted(() => {
  document.addEventListener('pointerdown', onDoc); document.addEventListener('focusin', onDoc)
  window.addEventListener('scroll', positionDropdown, true); window.addEventListener('resize', positionDropdown)
  window.visualViewport?.addEventListener('resize', positionDropdown); window.visualViewport?.addEventListener('scroll', positionDropdown)
})
onUnmounted(() => {
  document.removeEventListener('pointerdown', onDoc); document.removeEventListener('focusin', onDoc)
  window.removeEventListener('scroll', positionDropdown, true); window.removeEventListener('resize', positionDropdown)
  window.visualViewport?.removeEventListener('resize', positionDropdown); window.visualViewport?.removeEventListener('scroll', positionDropdown)
})
</script>

<template>
  <div class="psel" ref="root" @keydown="onKey">
    <button ref="trigger" :id="inputId" type="button" :disabled="disabled" :aria-controls="uid" aria-haspopup="true" class="psel-trigger" :aria-expanded="open" :aria-label="ariaLabel || undefined" :class="{ open, empty: !selected }" @click.stop="toggle" @keydown.down.stop.prevent="!open && toggle()">
      <slot name="icon" />
      <span class="psel-value">{{ selected ? selected.label : placeholder }}</span>
      <ChevronDown :size="16" class="psel-caret" :class="{ rot: open }" />
    </button>

    <Teleport to="body">
    <div v-if="open" :id="uid" ref="panel" class="psel-menu" role="group" tabindex="-1" :aria-label="ariaLabel || placeholder" :style="[adminBrandVars, dropdownStyle]" data-picker-panel @keydown="onKey">
      <label v-if="searchable || options.length > 5" class="psel-search"><Search :size="16" /><input ref="searchInput" v-model="query" type="search" aria-label="Search available options" placeholder="Search options…" /></label>
      <div class="psel-scroll">
        <div
          v-for="o in filtered" :key="o.value"
          class="psel-opt-row"
          :class="{ sel: sameValue(o.value, modelValue), disabled: o.disabled }"
        >
          <button type="button" class="psel-opt" :disabled="o.disabled" @click="pick(o)">
            <span class="psel-opt-main">
              <span class="psel-opt-label">{{ o.label }}</span>
              <span v-if="o.sub" class="psel-opt-sub">{{ o.sub }}</span>
            </span>
            <span v-if="o.right" class="psel-opt-right">{{ o.right }}</span>
            <Check v-if="sameValue(o.value, modelValue)" :size="15" class="psel-opt-check" />
          </button>
          <button v-if="editable" type="button" class="psel-opt-edit" :aria-label="`Edit ${o.label}`" title="Edit" @click.stop="onEdit(o)">
            <Pencil :size="14" />
          </button>
          <button v-if="deletable" type="button" class="psel-opt-del" :aria-label="`Delete ${o.label}`" title="Delete" @click.stop="onDelete(o)">
            <Trash2 :size="14" />
          </button>
        </div>
        <div v-if="!filtered.length" class="psel-empty">{{ query ? 'No matching options.' : emptyText }}</div>
      </div>
      <button v-if="createLabel" type="button" class="psel-create" @click="onCreate">
        <span class="psel-create-ico"><Plus :size="15" /></span>{{ createLabel }}
      </button>
    </div>
    </Teleport>
  </div>
</template>

<style scoped>
.psel { position: relative; width: 100%; }
.psel-trigger {
  display: flex; align-items: center; gap: 8px; width: 100%; height: 38px;
  padding: 0 10px 0 12px; border: 1px solid var(--border); border-radius: 8px;
  background: var(--surface, #ffffff); color: var(--text); font-size: 13.5px; cursor: pointer; text-align: left;
}
.psel-trigger:hover { border-color: var(--border-strong, #cbd5e1); }
.psel-trigger.open { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(15,118,110,.12); }
.psel-trigger.empty .psel-value { color: var(--text-muted); }
.psel-value { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.psel-caret { color: var(--text-muted); flex-shrink: 0; transition: transform .15s; }
.psel-caret.rot { transform: rotate(180deg); }

.psel-menu {
  position: fixed; z-index: 10050; display:flex; flex-direction:column; color:var(--text);
  background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 12px;
  box-shadow: var(--shadow-lg); overflow: hidden; animation: pselIn .12s ease;
}
@keyframes pselIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }
.psel-scroll { min-height:0; overflow-y:auto; overscroll-behavior:contain; padding:5px; }
.psel-search,.psel-create { flex-shrink:0; }
.psel-trigger:disabled { opacity:.5; cursor:not-allowed; }
.psel-trigger:focus-visible,.psel-opt:focus-visible { outline:2px solid var(--primary); outline-offset:2px; }
.psel-opt-row { display: flex; align-items: stretch; gap: 2px; border-radius: 8px; }
.psel-opt-row.sel { background: var(--primary-soft, #f0fdfa); }
.psel-opt-row.disabled { opacity: .4; }
.psel-opt {
  flex: 1; min-width: 0;
  display: flex; align-items: center; gap: 10px;
  padding: 9px 10px; border-radius: 8px; background: none; border: none;
  text-align: left; cursor: pointer; transition: background .1s;
}
.psel-opt-row:not(.sel) .psel-opt:hover:not(:disabled) { background: var(--bg); }
.psel-opt:disabled { cursor: not-allowed; }
.psel-opt-edit {
  flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
  width: 32px; border: none; background: none; color: var(--text-muted);
  border-radius: 8px; cursor: pointer; transition: background .1s, color .1s;
}
.psel-opt-edit:hover { background: var(--bg); color: var(--primary-ink); }
.psel-opt-del {
  flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
  width: 32px; border: none; background: none; color: var(--text-muted);
  border-radius: 8px; cursor: pointer; transition: background .1s, color .1s;
}
.psel-opt-del:hover { background: var(--danger-bg, #fee2e2); color: var(--error, #dc2626); }
.psel-opt-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 1px; }
.psel-opt-label { font-size: 13.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.psel-opt-sub { font-size: 11.5px; color: var(--text-muted); text-transform: capitalize; }
.psel-opt-right { font-size: 12.5px; font-weight: 700; color: var(--primary-ink, #0f766e); flex-shrink: 0; }
.psel-opt-check { color: var(--primary-ink); flex-shrink: 0; }
.psel-empty { padding: 14px 12px; text-align: center; font-size: 12.5px; color: var(--text-muted); }

.psel-create {
  display: flex; align-items: center; gap: 9px; width: 100%;
  padding: 11px 12px; border: none; border-top: 1px solid var(--border);
  background: var(--surface-hover, #f8fafc); color: var(--primary-ink); font-size: 13.5px; font-weight: 700;
  cursor: pointer; transition: background .12s;
}
.psel-create:hover { background: var(--primary-soft, #f0fdfa); }
.psel-create-ico { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 7px; background: var(--primary-soft, #ccfbf1); }
.psel-search { display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--border); color: var(--text-muted); }
.psel-search input { min-width: 0; width: 100%; border: 0; background: transparent; color: var(--text); }
@media (max-width: 760px) {
  .psel-trigger { min-height: 44px; height: auto; padding-block: 10px; }
  .psel-opt { flex-wrap: wrap; gap: 4px; min-height: 44px; }
  .psel-opt-main { flex-basis: 100%; }
  .psel-opt-label, .psel-opt-sub { white-space: normal; overflow-wrap: anywhere; }
  .psel-opt-edit, .psel-opt-del { width: 40px; min-height: 44px; align-self: center; }
  .psel-create { min-height: 44px; }
}
</style>
