<script setup>
import { computed, ref } from 'vue'
import { Eye, Info, Save, ShieldCheck, Undo2 } from 'lucide-vue-next'
import { timeLabel, scopes } from '../lib/ruleScopes.js'
import { serviceRules, validateRule, customerPreview } from '../lib/serviceRules.js'

const policy = defineModel({ type: Object, required: true })
const props = defineProps({
  current:Object, scoped:Boolean, chosen:Object,
  service: String, fields: Array, editable: Boolean, saving: Boolean,
  dirty: Boolean, invalid: Boolean, error: String,
})
defineEmits(['save', 'reset', 'toggle'])
const writable = key => props.editable && (!props.scoped || !!props.chosen[key])
const approval = key => props.current.approvals?.find(a => a.id === props.current.own?.[key])
function source(key) {
  const area = props.scoped ? props.current.parentSources[key] : props.current.sources?.[key]
  return props.current.labels?.[area] || scopes[area]
}
const definition = computed(() => serviceRules[props.service])
const scenario = ref(definition.value.options[0][0])
const lines = computed(() => customerPreview(props.service, policy.value, scenario.value))
const errors = computed(() => Object.fromEntries(props.fields.map(f => [f.key,validateRule(f,policy.value[f.key])])))
const visible = computed(() => props.fields.filter(f => props.editable || !f.limit || policy.value[f.key]))
const trial = computed(() => ['autoTrial','freeTrial'].includes(scenario.value))
function focusNotice(key) {
  if (key === 'trial_cancel_policy' && !trial.value) scenario.value = 'autoTrial'
  if (key === 'membership_checkout_notice' && trial.value) scenario.value = 'recurring'
  if (key === 'event_join_notice' && scenario.value === 'private') scenario.value = 'full'
  if (key === 'deposit_payment_timeout_minutes') scenario.value = 'online'
}
</script>

<template>
  <form class="rule-workspace" novalidate @submit.prevent="$emit('save')">
    <section class="rule-body">
      <h2>{{ definition.heading }}</h2>
      <p class="explain">{{ definition.note }}</p>

      <div v-for="f in visible" :key="f.key" class="rule-line" :class="{wide:f.limit}">
        <div>
          <component :is="writable(f.key) ? 'label' : 'strong'" :for="writable(f.key) ? f.key : undefined">{{ f.label }}</component>
          <small v-if="!f.limit || editable" :id="f.key+'-hint'">{{ f.hint }}</small>
        </div>
        <template v-if="writable(f.key)">
          <div v-if="!f.limit" class="number">
            <input :id="f.key" type="number" v-model.number="policy[f.key]" step="1" required inputmode="numeric"
              :min="f.min" :max="f.max" :disabled="saving" @focus="focusNotice(f.key)"
              :aria-describedby="f.key+'-hint '+f.key+'-unit'" :aria-invalid="!!errors[f.key]" :aria-errormessage="f.key+'-error'" />
            <span :id="f.key+'-unit'">{{ f.unit }}</span>
          </div>
          <textarea v-else :id="f.key" v-model.trim="policy[f.key]" rows="2" :maxlength="f.limit" placeholder="Optional message in English"
            :disabled="saving" dir="ltr" lang="en" @focus="focusNotice(f.key)" :aria-describedby="f.key+'-hint'"
            :aria-invalid="!!errors[f.key]" :aria-errormessage="f.key+'-error'" />
          <small v-if="errors[f.key]" :id="f.key+'-error'" class="rule-error" role="alert">{{ errors[f.key] }}</small>
        </template>
        <p v-else-if="f.limit" class="read-note" dir="ltr" lang="en" translate="no" data-no-translate>{{ policy[f.key] || 'No additional notice' }}</p>
        <strong v-else class="read-value">{{ policy[f.key] }} {{ f.unit }}</strong>
        <div v-if="scoped" class="rule-origin">
          <div>
            <small v-if="chosen[f.key] && approval(f.key)">From {{ timeLabel(approval(f.key).start) }}{{ approval(f.key).end ? ' until '+timeLabel(approval(f.key).end) : '' }} · Approved by {{ approval(f.key).by }}</small>
            <small v-else>{{ chosen[f.key] ? 'Overrides' : 'Inherited from' }} {{ source(f.key) }}</small>
          </div>
          <button type="button" :data-rule="f.key" :aria-pressed="!!chosen[f.key]" :disabled="saving" @click="$emit('toggle',f.key)">
            {{ chosen[f.key] ? 'Use inherited' : 'Override' }}
          </button>
        </div>
        <small v-else-if="!editable && current.sources?.[f.key]" class="provider-source">Set by Bookboll · {{ source(f.key) }}</small>
      </div>
      <slot />

      <div class="fixed-rule">
        <ShieldCheck :size="18" />
        <p v-if="service==='events'">Players who paid in full can leave at least <b>{{ policy.event_credit_hours }} hours</b> before the start for a refund. Deposits are retained if a player leaves. The host’s venue booking follows the booking rules.</p>
        <p v-else>{{ definition.fixed }}</p>
      </div>
    </section>

    <aside class="customer-view" aria-label="Customer preview">
      <header><Eye :size="18" /><h2>Customer preview</h2></header>
      <select v-model="scenario" aria-label="Preview scenario">
        <option v-for="[id,label] in definition.options" :key="id" :value="id">{{ label }}</option>
      </select>
      <small v-if="service==='memberships'" class="example"><Info :size="15" />Example only. Actual dates and terms depend on the plan.</small>
      <p v-if="invalid" role="status">Fix the highlighted fields to see the preview.</p>
      <div v-else class="customer-copy" dir="ltr" lang="en" translate="no" data-no-translate>
        <p v-for="(line,index) in lines" :key="index">{{ line }}</p>
      </div>
    </aside>
    <footer v-if="editable" class="rule-actions">
      <span v-if="error" class="rule-error" role="alert">{{ error }}</span>
      <span v-else role="status">{{ dirty ? 'Unsaved changes' : 'Current rules' }}</span>
      <button v-if="dirty" class="btn btn-secondary" type="button" :disabled="saving" @click="$emit('reset')"><Undo2 :size="16" />Reset</button>
      <button type="submit" class="btn btn-primary" :disabled="saving || !dirty || invalid"><Save :size="16" />{{ saving ? 'Saving…' : 'Save rules' }}</button>
    </footer>
  </form>
</template>

<style scoped>
.rule-workspace {
  display:grid;grid-template-columns:minmax(0,1.45fr) minmax(300px,1fr);
  grid-template-areas:"fields preview" "actions preview";grid-template-rows:max-content 1fr;
  column-gap:22px;align-items:start;color:var(--text);
}
.rule-body,.rule-actions,.customer-view {min-width:0;background:var(--surface);border:1px solid var(--border);padding:22px 24px;border-radius:14px}
.rule-body {grid-area:fields}
.rule-workspace:has(.rule-actions) .rule-body {border-radius:14px 14px 0 0;border-bottom:none}
.rule-workspace h2 {font-size:18px;font-weight:700;letter-spacing:-.015em;margin:0;line-height:1.4}
.rule-workspace p {font-size:14px;line-height:1.55;margin:0}
.rule-body .explain {margin:6px 0 16px;color:var(--text-muted)}
.rule-line {display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:8px 18px;border-top:1px solid var(--border);padding:15px 0}
.rule-line.wide {grid-template-columns:minmax(0,1fr)}
.rule-line label,.rule-line strong {display:block;margin:0;font-size:14px;font-weight:650}
.rule-line small,.customer-view small {color:var(--text-muted);font-size:13px;line-height:1.45}
.rule-line small {display:block;margin-top:3px}
.rule-line .read-value {font-variant-numeric:tabular-nums;color:var(--primary-ink)}
.rule-workspace .rule-error {color:var(--danger-ink);grid-column:1/-1}
.number {display:flex;align-items:center;background:var(--bg);border:1px solid var(--border);border-radius:9px}
.number input {width:76px;background:transparent;color:var(--text);border:0;box-shadow:none;font-variant-numeric:tabular-nums;font-weight:650;text-align:center}
.number span {font-size:13px;min-width:36px;color:var(--text-muted)}
.rule-workspace input,.rule-workspace select,.rule-workspace textarea {min-height:44px;font-size:15px}
.rule-workspace textarea,.rule-workspace select {background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:9px;width:100%;padding:10px 12px;line-height:1.5}
.rule-workspace textarea {resize:vertical}
.rule-workspace :is(input,textarea,select,button):focus-visible {outline:2px solid var(--primary);outline-offset:2px}
.rule-workspace [aria-invalid=true] {outline:2px solid var(--danger-ink)}
.fixed-rule {display:flex;gap:10px;align-items:flex-start;margin-top:6px;color:var(--text-muted)}
.fixed-rule p,.rule-actions span {font-size:13px}
.fixed-rule svg,.example svg {flex-shrink:0;margin-top:1px}
.customer-view {grid-area:preview;position:sticky;top:98px;background:var(--primary-soft);border-color:var(--border)}
.customer-view header,.customer-view .example,.rule-actions {display:flex;align-items:center;gap:9px}
.customer-view header,.fixed-rule svg {color:var(--primary-ink)}
.customer-view h2 {font-size:16px}
.customer-view select {margin:14px 0}
.customer-view .example {align-items:flex-start;margin-bottom:14px;color:var(--text)}
.customer-copy p,.rule-line .read-note {white-space:pre-line;overflow-wrap:anywhere;text-align:start}
.customer-copy p+p {margin-top:12px}
.rule-actions {grid-area:actions;flex-wrap:wrap;border-radius:0 0 14px 14px;padding-block:15px;color:var(--text-muted)}
.rule-actions span {margin-inline-end:auto}
.rule-actions button {min-height:44px}
@media(max-width:1020px) {
  .rule-workspace {grid-template-columns:minmax(0,1fr);grid-template-areas:"fields" "preview" "actions";grid-template-rows:auto auto auto;gap:14px}
  .rule-workspace:has(.rule-actions) .rule-body {border-radius:14px;border:1px solid var(--border)}
  .customer-view {position:static}
  .rule-actions {border-radius:12px}
}
@media(max-width:600px) {
  .rule-body,.customer-view,.rule-actions {padding:16px}
  .rule-workspace input,.rule-workspace select,.rule-workspace textarea {font-size:16px}
  .rule-line {column-gap:8px}
  .number input {width:65px;padding-inline:4px}
  .number span {min-width:30px}
  .rule-actions span {width:100%}
  .rule-actions button {flex:1;padding:8px;white-space:nowrap}
}
.rule-origin,.provider-source {grid-column:1/-1}
.rule-origin {display:flex;gap:8px;align-items:center;justify-content:space-between;overflow-wrap:anywhere}
.rule-origin button {color:var(--primary-ink);background:var(--primary-soft);border:0;border-radius:9px;font-size:13px;font-weight:650;min-height:44px;cursor:pointer;flex-shrink:0;padding:8px 12px}
.rule-origin button[aria-pressed=true] {background:var(--surface);border:1px solid var(--border)}
.rule-line .read-note {font-size:14px}
</style>
