<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { CalendarDays, GraduationCap, Trophy, LockKeyhole, RefreshCw, ShieldCheck } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { updateSettings } from '../lib/settings.js'
import { serviceRules, changesFor, validateRule } from '../lib/serviceRules.js'
import { markDirty, clearDirty } from '../lib/unsavedGuard.js'
import { askConfirm } from '../lib/confirm.js'
import { pushToast } from '../lib/toast.js'
import BookingPolicyEditor from '../components/BookingPolicyEditor.vue'

const icons = { bookings: CalendarDays, memberships: GraduationCap, events: Trophy }
const active = ref('bookings')
const live = ref(null), draft = ref({}), editable = ref(false)
const loading = ref(true), saving = ref(false), error = ref('')
const module = computed(() => serviceRules[active.value])
const fields = computed(() => module.value.fields.filter(f => editable.value || !f.staff))
const changes = computed(() => live.value ? changesFor(fields.value, draft.value, live.value) : [])
const dirty = computed(() => editable.value && changes.value.length > 0)
const invalid = computed(() => fields.value.some(f => validateRule(f, draft.value[f.key])))
watch(dirty, changed => changed ? markDirty() : clearDirty())
onUnmounted(() => { if (dirty.value) clearDirty() })

function reset() {
  draft.value = { ...live.value }
  error.value = ''
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const result = await apiFetch('/admin/service-rules')
    if (!result.success || !result.data?.rules) throw new Error()
    editable.value = result.data.can_edit === true
    live.value = result.data.rules
    reset()
  } catch {
    error.value = 'Could not load service rules. Check your connection and try again.'
  } finally { loading.value = false }
}
onMounted(load)

async function choose(key) {
  if (saving.value || active.value === key) return
  if (dirty.value && !await askConfirm({ title: 'Discard changes?', message: 'Your edits have not been saved.', confirmText: 'Discard changes', cancelText: 'Keep editing' })) return
  reset()
  active.value = key
}

async function save() {
  if (!dirty.value || invalid.value || saving.value) return
  const rows = changes.value
  const review = rows.map(row => {
    const field = fields.value.find(f => f.key === row.key)
    return field.unit ? field.label + ' ' + live.value[row.key] + ' → ' + row.value + ' ' + field.unit
      : field.label + (row.value ? ' updated' : ' removed')
  })
  if (!await askConfirm({
    title: 'Apply changes across Bookboll?',
    message: review.join(' · ') + '. Signed terms stay unchanged.',
    danger: false, confirmText: 'Save rules', cancelText: 'Keep editing',
  })) return
  saving.value = true
  error.value = ''
  try {
    const result = await updateSettings(rows)
    if (!result.success) throw new Error()
    live.value = { ...live.value, ...Object.fromEntries(rows.map(({key,value}) => [key, typeof draft.value[key] === 'number' ? Number(value) : value])) }
    reset()
    pushToast('Service rules saved', 'success')
  } catch {
    error.value = 'Could not save these rules. Your edits are still here. Try again.'
  } finally { saving.value = false }
}
</script>

<template>
  <div class="page rules-page">
    <header class="rules-title">
      <div><h1>Service rules</h1><p>Bookings, memberships and events across Bookboll.</p></div>
      <span v-if="live"><component :is="editable ? ShieldCheck : LockKeyhole" :size="16" />{{ editable ? 'Platform controls' : 'Set by Bookboll · Read only' }}</span>
    </header>
    <p v-if="loading" role="status">Loading service rules…</p>
    <div v-else-if="!live" role="alert">{{ error }} <button class="btn btn-secondary" @click="load"><RefreshCw :size="16" />Retry</button></div>
    <template v-else>
      <div class="rule-tabs" role="group" aria-label="Service">
        <button v-for="(item,key) in serviceRules" :key="key" type="button" :aria-pressed="active===key" :disabled="saving" @click="choose(key)">
          <component :is="icons[key]" :size="18" />{{ item.title }}
        </button>
      </div>
      <BookingPolicyEditor :key="active" v-model="draft" :service="active" :fields="fields" :editable="editable"
        :saving="saving" :dirty="dirty" :invalid="invalid" :error="error" @reset="reset" @save="save" />
    </template>
  </div>
</template>

<style scoped>
.rules-page { max-width:1160px; margin-inline:auto; }
.rules-title,.rules-title span,.rule-tabs,.rule-tabs button { display:flex;align-items:center;gap:8px }
.rules-title {justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px}
.rules-title h1 {font-size:clamp(23px,3vw,28px);letter-spacing:-.025em;margin:0;color:var(--text)}
.rules-title p {margin:5px 0 0;color:var(--text-muted);font-size:14px;line-height:1.5}
.rules-title span {font-size:13px;font-weight:600;color:var(--primary-ink);padding:7px 11px;background:var(--primary-soft);border-radius:8px}
.rule-tabs {border-bottom:1px solid var(--border);gap:20px;margin-bottom:20px}
.rule-tabs button {justify-content:center;min-height:48px;padding:8px 6px;color:var(--text-muted);border-bottom:3px solid transparent;font-size:14px;font-weight:600}
.rule-tabs button[aria-pressed=true] {border-color:var(--primary);color:var(--primary-ink)}
.rule-tabs button:focus-visible {outline:2px solid var(--primary);outline-offset:2px}
@media(max-width:600px) {
  .rule-tabs {display:grid;grid-template-columns:1fr 1.3fr 1fr;gap:0;margin-bottom:14px}
  .rule-tabs button {flex-direction:column;gap:5px;font-size:clamp(11.5px,3.2vw,14px);padding:8px 0}
  .rules-title {margin-bottom:12px}
}
</style>
