<script setup>
import { nextTick, ref } from 'vue'
import { Plus, Trash2 } from 'lucide-vue-next'
import MembershipPhotos from './MembershipPhotos.vue'

const props = defineProps({ terms: { type: Object, required: true }, busy: Boolean })
const emit = defineEmits(['busy'])
const group = ref(null)
const keys = new WeakMap()
let sequence = 0
function rowKey(coach) {
  if (!keys.has(coach)) keys.set(coach, ++sequence)
  return keys.get(coach)
}
async function addCoach() {
  props.terms.coaches.push({ name: '', message: '', photo_url: '' })
  await nextTick()
  group.value?.querySelector('fieldset:last-of-type input[type=text]')?.focus()
}
function showCoaches(enabled) {
  props.terms.coach_enabled = enabled
  if (enabled && !props.terms.coaches.length) addCoach()
}
function removeCoach(index) {
  props.terms.coaches.splice(index, 1)
  if (!props.terms.coaches.length) {
    props.terms.coach_enabled = false
    nextTick(() => group.value?.querySelector('input[type=checkbox]')?.focus())
  } else {
    nextTick(() => group.value?.querySelectorAll('fieldset input[type=text]')[Math.min(index, props.terms.coaches.length - 1)]?.focus())
  }
}
</script>

<template>
  <div ref="group" class="coach-editor">
    <label class="coach-toggle"><input type="checkbox" :disabled="busy" :checked="terms.coach_enabled" @change="showCoaches($event.target.checked)"/> Show coach profiles</label>
    <template v-if="terms.coach_enabled">
      <p class="coach-hint">Add a name, photo or introduction for each coach you want members to see.</p>
      <fieldset v-for="(coach, index) in terms.coaches" :key="rowKey(coach)" class="coach-fields">
        <legend>Coach {{ index+1 }}</legend>
        <button class="btn btn-secondary btn-sm coach-remove" type="button" :disabled="busy" :aria-label="'Remove coach '+(index+1)" @click="removeCoach(index)"><Trash2 :size="14"/> Remove</button>
        <label>Coach name<input type="text" v-model.trim="coach.name" maxlength="150"/></label>
        <label>Message to members<textarea v-model.trim="coach.message" maxlength="1000" rows="2"/></label>
        <MembershipPhotos single :model-value="coach.photo_url ? [coach.photo_url] : []" @update:model-value="coach.photo_url = $event[0] || ''" @busy="emit('busy', $event)"/>
      </fieldset>
      <button type="button" class="btn btn-secondary coach-add" @click="addCoach"><Plus :size="15"/> Add coach</button>
    </template>
  </div>
</template>

<style scoped>
.coach-editor{display:grid;gap:12px;min-width:0}
.coach-toggle{display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600}
.coach-hint{margin:0;color:var(--text-muted);font-size:13px;line-height:1.5}
.coach-fields{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;min-width:0;margin:0;padding:12px 14px 14px;border:1px solid var(--border);border-radius:8px}
.coach-fields legend{padding:0 4px;color:var(--text-muted);font-size:13px;font-weight:600}
.coach-fields label{display:grid;gap:5px;min-width:0;font-size:13px;font-weight:600}
.coach-fields input,.coach-fields textarea{width:100%;box-sizing:border-box}
.coach-remove{grid-column:2;grid-row:1;align-self:end}
.coach-fields label:first-of-type{grid-column:1;grid-row:1}
.coach-fields label:nth-of-type(2),.coach-fields :deep(.mp-gallery){grid-column:1/-1}
.coach-add{justify-self:start}
</style>
