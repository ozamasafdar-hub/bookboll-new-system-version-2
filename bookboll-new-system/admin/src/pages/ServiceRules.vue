<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { CalendarDays, GraduationCap, Trophy, LockKeyhole, RefreshCw, ShieldCheck } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { updateSettings } from '../lib/settings.js'
import { serviceRules, changesFor, validateRule } from '../lib/serviceRules.js'
import { markDirty, clearDirty } from '../lib/unsavedGuard.js'
import { askConfirm } from '../lib/confirm.js'
import { pushToast } from '../lib/toast.js'
import RuleScope from '../components/RuleScope.vue'
import { scopeQuery, overrideChanges, timeLabel, utcStamp, scheduleError } from '../lib/ruleScopes.js'
import BookingPolicyEditor from '../components/BookingPolicyEditor.vue'

const icons = { bookings: CalendarDays, memberships: GraduationCap, events: Trophy }
const active = ref('bookings')
const current = ref(null), draft = ref({}), chosen = ref({})
const editable = computed(() => current.value?.can_edit === true)
const scoped = computed(() => editable.value && current.value.scope !== 'platform')
const loading = ref(true), saving = ref(false), error = ref('')
const start = ref(''), end = ref('')
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone
const module = computed(() => serviceRules[active.value])
const fields = computed(() => module.value.fields.filter(f => !f.staff || (editable.value && !scoped.value)))
const changes = computed(() => {
  if (!current.value || !editable.value) return []
  return scoped.value ? overrideChanges(fields.value, draft.value, chosen.value, current.value)
    : changesFor(fields.value, draft.value, current.value.rules)
})
const dirty = computed(() => changes.value.length > 0)
const timed = computed(() => scoped.value && changes.value.some(c => c.action === 'set'))
const canDelay = computed(() => changes.value.every(c => !c.expected))
const invalid = computed(() => fields.value.some(f => validateRule(f, draft.value[f.key])))
const upcoming = computed(() => (current.value?.approvals || []).filter(a =>
  current.value.own[a.key] !== a.id && fields.value.some(f => f.key === a.key)))
watch(dirty, changed => changed ? markDirty() : clearDirty())
onUnmounted(() => { if (dirty.value) clearDirty() })

function reset() {
  draft.value = { ...current.value.rules }
  chosen.value = { ...current.value.own }
  start.value = end.value = error.value = ''
}

async function load(context = {}) {
  loading.value = true
  error.value = ''
  try {
    const result = await apiFetch(scopeQuery(context))
    if (!result.success || !result.data?.rules) throw new Error()
    current.value = result.data
    reset()
  } catch {
    current.value = null
    error.value = 'Could not load service rules. Check your connection and try again.'
  } finally { loading.value = false }
}
onMounted(() => load())

async function leave() {
  return !dirty.value || await askConfirm({ title: 'Discard changes?', message: 'Your edits have not been saved.', confirmText: 'Discard changes', cancelText: 'Keep editing' })
}

async function choose(key) {
  if (saving.value || active.value === key || !await leave()) return
  reset()
  active.value = key
}

async function selectScope(context) {
  if (!saving.value && await leave()) {
    reset()
    await load(context)
  }
}

function toggle(key) {
  chosen.value[key] = !chosen.value[key]
  draft.value[key] = chosen.value[key] ? current.value.rules[key] : current.value.parents[key]
  error.value = ''
}

const fieldFor = key => fields.value.find(f => f.key === key)
async function submitRules(rows, dates = {}) {
  saving.value = true
  error.value = ''
  const {scope, target} = current.value
  try {
    const result = scoped.value
      ? await apiFetch('/admin/service-rules', { method:'POST', body:{ scope,target,changes:rows,...dates } })
      : await updateSettings(rows)
    if (!result.success) {
      error.value = result.status === 409 ? result.message : 'Changes were not saved. Check the fields and dates, then try again.'
      return
    }
    if (scoped.value) await load(current.value)
    else {
      for (const row of rows) current.value.rules[row.key] = draft.value[row.key]
      reset()
    }
    pushToast(dates.start ? 'Override scheduled' : 'Service rules saved', 'success')
  } catch {
    error.value = 'Could not save these rules. Your edits are still here. Try again.'
  } finally { saving.value = false }
}

async function cancelSchedule(item) {
  if (saving.value || dirty.value) return
  if (await askConfirm({title:'Cancel scheduled override?',message:fieldFor(item.key).label+' · '+timeLabel(item.start),confirmText:'Cancel override',cancelText:'Keep schedule'})) {
    await submitRules([{key:item.key,action:'cancel',expected:item.id}])
  }
}

async function save() {
  if (!dirty.value || invalid.value || saving.value) return
  const rows = changes.value
  const from = canDelay.value && timed.value ? start.value : ''
  const until = timed.value ? end.value : ''
  error.value = scheduleError(from, until)
  if (error.value) return
  const review = rows.map(row => {
    const field = fieldFor(row.key)
    if (row.action === 'inherit') return field.label + ' will use the inherited value'
    return field.unit ? field.label + ' ' + current.value.rules[row.key] + ' → ' + row.value + ' ' + field.unit
      : field.label + (row.value ? ' updated' : ' cleared')
  })
  const dates = { start:utcStamp(from), end:utcStamp(until) }
  if (timed.value) review.push((from ? 'From '+timeLabel(dates.start) : 'Effective now') + (until ? ' until '+timeLabel(dates.end) : ' with no expiry'))
  if (!await askConfirm({
    title: scoped.value ? 'Apply changes to '+current.value.labels[current.value.scope]+'?' : 'Apply changes across Bookboll?',
    message: review.join(' · ') + '. Signed terms stay unchanged.',
    danger: false, confirmText: from ? 'Schedule' : 'Save rules', cancelText: 'Keep editing',
  })) return
  await submitRules(rows, dates)
}
</script>

<template>
  <div class="page rules-page">
    <header class="rules-title">
      <div><h1>Service rules</h1><p>Bookings, memberships and events across Bookboll.</p></div>
      <span v-if="current"><component :is="editable ? ShieldCheck : LockKeyhole" :size="16" />{{ editable ? 'Platform controls' : 'Set by Bookboll · Read only' }}</span>
    </header>
    <p v-if="loading" role="status">Loading service rules…</p>
    <div v-else-if="!current" role="alert">{{ error }} <button class="btn btn-secondary" @click="load()"><RefreshCw :size="16" />Retry</button></div>
    <template v-else>
      <RuleScope :current="current" :disabled="saving" @choose="selectScope" />
      <div class="rule-tabs" role="group" aria-label="Service">
        <button v-for="(item,key) in serviceRules" :key="key" type="button" :aria-pressed="active===key" :disabled="saving" @click="choose(key)">
          <component :is="icons[key]" :size="18" />{{ item.title }}
        </button>
      </div>
      <BookingPolicyEditor :key="active" v-model="draft" :service="active" :fields="fields" :editable="editable"
        :current="current" :chosen="chosen" :scoped="scoped" @toggle="toggle"
        :saving="saving" :dirty="dirty" :invalid="invalid" :error="error" @reset="reset" @save="save">
        <div v-if="timed" class="schedule">
          <small>Times in {{ zone }}. Leave blank to apply now with no expiry.</small>
          <label v-if="canDelay">Starts <input type="datetime-local" v-model="start" :disabled="saving"></label>
          <label>Ends <input type="datetime-local" v-model="end" :disabled="saving"></label>
        </div>
        <div v-for="item in upcoming" :key="item.id" class="scheduled">
          <strong>{{ fieldFor(item.key).label }} · Scheduled</strong>
          <p>{{ item.value || 'Empty notice' }} {{ fieldFor(item.key).unit }}</p>
          <small>{{ timeLabel(item.start) }}{{ item.end ? ' – '+timeLabel(item.end) : '' }} · {{ zone }} · Approved by {{ item.by }}</small>
          <button type="button" class="btn btn-secondary" :disabled="dirty || saving" @click="cancelSchedule(item)">Cancel override</button>
        </div>
      </BookingPolicyEditor>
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
.schedule,.scheduled {display:flex;flex-wrap:wrap;gap:10px;margin-top:18px;border-top:1px solid var(--border);padding-top:14px;font-size:14px}
.schedule small,.scheduled small {width:100%;color:var(--text-muted);line-height:1.5;font-size:13px}
.schedule label {display:grid;gap:5px;min-width:0;flex:1 1 205px}
.schedule input {max-width:100%;min-width:0;width:100%;padding:8px;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--text);min-height:44px}
.scheduled p {margin:0;width:100%;overflow-wrap:anywhere}
.scheduled button {min-height:44px}
</style>
