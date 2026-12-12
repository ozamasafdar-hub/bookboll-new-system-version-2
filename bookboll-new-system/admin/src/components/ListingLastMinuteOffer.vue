<script setup>
import { computed, ref, watch } from 'vue'
import { Timer, Info } from 'lucide-vue-next'
import OfferSwitch from './OfferSwitch.vue'
import './listingOffers.css'
const props = defineProps({ modelValue:Object, currency:String, price:Number, minAdvance:Number, canAuthorize:Boolean })
const emit = defineEmits(['update:modelValue'])
const offer = computed(() => ({ enabled:false, discount_pct:10, window_minutes:120, ...props.modelValue }))
const unit = ref(Number(offer.value.window_minutes) % 60 === 0 ? 60 : 1)
let unitChosen = false
watch(() => props.modelValue, () => { if (!unitChosen) unit.value = Number(offer.value.window_minutes) % 60 === 0 ? 60 : 1 })
const duration = computed(() => Number(offer.value.window_minutes) / unit.value)
function change(values) { emit('update:modelValue', {...offer.value, ...values}) }
function changeUnit(value) { unitChosen = true; const count = duration.value; unit.value = Number(value); change({window_minutes:count * unit.value}) }
const valid = computed(() => Number(offer.value.discount_pct)>0 && Number(offer.value.discount_pct)<=100 && Number.isInteger(Number(offer.value.window_minutes)) && Number(offer.value.window_minutes)>=1 && Number(offer.value.window_minutes)<=10080)
const money = value => new Intl.NumberFormat(undefined,{style:'currency',currency:props.currency || 'QAR'}).format(value)
const example = computed(() => Math.max(0, Number(props.price || 0) * (1 - Number(offer.value.discount_pct || 0)/100)))
</script>
<template>
  <section class="section-card listing-offer-card" :class="{'offer-enabled':offer.enabled}">
    <div class="listing-offer-heading"><span class="listing-offer-icon"><Timer :size="21"/></span><div><strong>Last-minute offer</strong><span class="listing-offer-tag">Recommended</span><p>Fill available times with a discount close to the start.</p></div><OfferSwitch :model-value="!!offer.enabled" label="Enable last-minute offer" :disabled="!canAuthorize" @update:model-value="value=>change({enabled:value})"/></div>
    <div v-if="offer.enabled" class="listing-offer-content">
      <div class="listing-offer-fields">
        <label>Discount<span class="listing-offer-input"><input aria-label="Last-minute discount" type="number" min="0.01" max="100" step="0.01" :disabled="!canAuthorize" :value="offer.discount_pct" @input="change({discount_pct:$event.target.value === '' ? null : Number($event.target.value)})"><span>%</span></span></label>
        <label>Before the session starts<span class="listing-offer-input"><input aria-label="Last-minute window" type="number" min="1" :max="10080/unit" step="1" :disabled="!canAuthorize" :value="duration" @input="change({window_minutes:$event.target.value === '' ? null : Number($event.target.value)*unit})"><select aria-label="Last-minute window unit" :value="unit" :disabled="!canAuthorize" @change="changeUnit($event.target.value)"><option :value="1">Minutes</option><option :value="60">Hours</option></select></span></label>
      </div>
      <p v-if="!valid" role="alert" class="listing-offer-error">Enter a discount above 0% up to 100%, and a window from 1 minute to 168 hours.</p>
      <p v-else-if="Number(minAdvance)>=Number(offer.window_minutes)" class="listing-offer-warning"><Info :size="16"/>Your minimum booking notice is {{ minAdvance }} minutes. Use a longer offer window so customers can book before that cutoff.</p>
      <div v-if="valid" class="listing-offer-preview"><div><span>Example for one booking</span><strong>{{ money(example) }} <s>{{ money(price || 0) }}</s></strong></div><span class="listing-offer-saving">{{ offer.discount_pct }}% off</span></div>
      <p class="listing-offer-note">Applies automatically to available sessions within {{ duration }} {{ unit===60 ? 'hours' : 'minutes' }} of starting, in the venue’s time zone. Add-ons keep their price.</p>
      <details class="listing-offer-details"><summary>How discounts work together</summary><p>Uses the session’s current price, including peak-day prices. Extension discounts and valid promo codes can still apply. Percentage fees use the reduced checkout price.</p></details>
    </div>
    <p v-if="!canAuthorize" class="listing-offer-note">The business or a superadmin can authorize this offer.</p>
  </section>
</template>
