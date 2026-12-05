<script setup>
import { ref, watch } from 'vue'
import { Clock, TrendingUp, ArrowRight, X } from 'lucide-vue-next'
import { adminBrandVars } from '../lib/adminBrand.js'
import { pricingRecommendations } from '../lib/pricingSetup.js'
const props = defineProps({ features: { type: Array, default: () => [] }, editing: Boolean, removesPrices: Boolean })
const emit = defineEmits(['setup','skip','close'])
const selected = ref('')
watch(() => props.features, features => { selected.value = features[0] || '' }, { immediate: true })
</script>
<template>
  <Teleport to="body"><div v-if="features.length" class="pricing-reminder-overlay" @click.self="emit('close')">
    <section v-dialog="() => emit('close')" class="pricing-reminder" :style="adminBrandVars" aria-labelledby="pricing-reminder-title">
      <header><div><h2 id="pricing-reminder-title">Pricing recommendations</h2><p>Choose a tool to set up, or save your current pricing.</p></div><button type="button" class="btn btn-icon" aria-label="Close recommendations" @click="emit('close')"><X :size="18"/></button></header>
      <fieldset><legend class="sr-only">Choose a recommendation</legend>
        <label v-for="key in features" :key="key" :class="{chosen:selected===key}">
          <component :is="key==='dynamic'?TrendingUp:Clock" :size="20"/>
          <span><strong>{{ pricingRecommendations[key].title }}</strong><small>{{ pricingRecommendations[key].description }}</small></span>
          <input v-model="selected" type="radio" name="pricing-recommendation" :value="key"/>
        </label>
      </fieldset>
      <p v-if="removesPrices" class="removal">Saving with dynamic pricing off removes the saved time-based prices.</p>
      <footer><button type="button" class="btn btn-secondary" @click="emit('skip')">{{ editing ? 'Skip and save changes' : 'Skip and create listing' }}</button><button type="button" class="btn btn-primary" @click="emit('setup',selected)">Set up recommendation <ArrowRight :size="15"/></button></footer>
    </section>
  </div></Teleport>
</template>
<style scoped>
.pricing-reminder-overlay{position:fixed;inset:0;z-index:16000;background:#132a42a8;display:grid;place-items:center;padding:16px}
.pricing-reminder{width:min(100%,520px);max-height:90dvh;overflow:auto;background:var(--surface,#fff);color:var(--text);border-radius:14px;box-shadow:0 20px 80px #12233840}
header,footer{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:20px}h2{font-size:20px;margin:0}p,small{color:var(--text-muted);font-size:13px;line-height:1.5}header p{margin:6px 0 0}fieldset{display:grid;gap:8px;margin:0;padding:0 20px 20px;border:0}label{display:flex;align-items:center;gap:12px;border:1px solid var(--border);border-radius:8px;padding:14px;cursor:pointer}label.chosen{background:var(--primary-soft);border-color:var(--primary)}label svg{color:var(--primary)}label span{flex:1}small{display:block;margin-top:3px}input{accent-color:var(--primary)}footer{border-top:1px solid var(--border);align-items:center;flex-wrap:wrap}.removal{margin:0 20px 14px;color:var(--warning-ink,#92550c)}.sr-only{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}
</style>
