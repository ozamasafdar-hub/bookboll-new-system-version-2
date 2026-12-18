<script setup>
import { computed } from 'vue'
import { Gift } from 'lucide-vue-next'
import { useProgrammes, useRewardData, saving, programmeKey } from '../providerRewards.js'

const props = defineProps({ subject: [Number, String], kind: String, detail: Boolean })
const programmes = useProgrammes()
const programme = computed(() => programmes.value.find(p => p.services.some(s =>
  props.subject && (props.kind === 'venue' ? String(s.venue_id) === String(props.subject)
    : s.kind === props.kind && String(s.id) === String(props.subject)))))
const balance = props.detail ? useRewardData(() => {
  const p = programme.value
  return p && { business_id: p.business_id, currency: p.currency }
}) : null
const value = computed(() => saving(programme.value?.rules, balance?.value?.accounts?.[0]?.points))
</script>

<template>
  <component v-if="programme" :is="detail ? 'router-link' : 'span'" class="reward-hint"
    :to="detail ? '/my-wallet/rewards?provider=' + programmeKey(programme) : undefined">
    <Gift :size="15" aria-hidden="true" />
    <template v-if="value">Save up to {{ programme.currency }} {{ value }} with points</template>
    <template v-else-if="kind === 'venue'">Earn rewards here</template>
    <template v-else>Earn {{ programme.rules.earn_points }} {{ programme.rules.earn_points === 1 ? 'pt' : 'pts' }} per {{ programme.currency }} {{ programme.rules.spend_units }}</template>
  </component>
</template>

<style scoped>
.reward-hint { display:inline-flex; align-items:center; gap:6px; padding:5px 9px; margin:5px 0; align-self:flex-start; border-radius:9px; background:color-mix(in srgb,#10b981 12%,transparent); color:var(--text); font-size:12px; font-weight:650; line-height:1.45; }
.reward-hint svg { flex-shrink:0 }
a.reward-hint:hover { text-decoration:underline }
</style>
