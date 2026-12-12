<script setup>
import { computed } from 'vue'
import { Ticket } from 'lucide-vue-next'
import OfferSwitch from './OfferSwitch.vue'
import './listingOffers.css'
const props = defineProps({ modelValue: Object, currency: String, price: Number, rate: Number, bookbollOwned: Boolean, canAuthorize: Boolean })
const emit = defineEmits(['update:modelValue'])
const offer = computed(() => ({ enabled: false, discount_pct: 10, max_discount: null, ...props.modelValue }))
function change(values) { emit('update:modelValue', { ...offer.value, ...values }) }
const discount = computed(() => Math.min(props.price || 100, (props.price || 100) * Number(offer.value.discount_pct || 0) / 100, offer.value.max_discount || Infinity))
const net = computed(() => (props.price || 100) - discount.value)
const fee = computed(() => props.bookbollOwned ? 0 : net.value * (props.rate || 0) / 100)
const money = v => new Intl.NumberFormat(undefined, { style: 'currency', currency: props.currency || 'QAR' }).format(v)
</script>

<template>
  <section class="section-card listing-offer-card">
    <div class="listing-offer-heading"><span class="listing-offer-icon"><Ticket :size="21"/></span><div><strong>Comeback offer</strong><span class="listing-offer-tag">Recommended</span><p>Invite customers back after their first completed visit.</p></div>
      <OfferSwitch :model-value="!!offer.enabled" label="Enable comeback offer" :disabled="!canAuthorize" @update:model-value="value=>change({enabled:value})"/>
    </div>
    <div v-if="offer.enabled" class="listing-offer-content">
      <div class="listing-offer-fields"><label>Discount (%)<span class="listing-offer-input"><input aria-label="Comeback discount" type="number" min="0.01" max="100" step="0.01" :disabled="!canAuthorize" :value="offer.discount_pct" @input="change({discount_pct:Number($event.target.value)})"><span>%</span></span></label><label>Maximum discount ({{currency}})<span class="listing-offer-input"><input aria-label="Maximum comeback discount" type="number" min="0.001" step="0.001" placeholder="No maximum" :disabled="!canAuthorize" :value="offer.max_discount" @input="change({max_discount:$event.target.value ? Number($event.target.value) : null})"></span></label></div>
      <div class="listing-offer-example"><span>Customer pays <strong>{{money(net)}}</strong></span><span v-if="!bookbollOwned">Bookboll fee <strong>{{money(fee)}}</strong></span><span>{{bookbollOwned ? 'Bookboll receives' : 'Business receives'}} <strong>{{money(net-fee)}}</strong></span></div>
      <p class="listing-offer-note">{{bookbollOwned ? 'Funded by Bookboll.' : 'Your discount reduces the checkout price. Percentage fees use the reduced price.'}} Example before processing costs.</p>
      <p class="listing-offer-note">One use within 7 days, for this listing on Bookboll or your website. Messages follow the customer’s marketing preferences.</p>
    </div>
    <p v-if="!canAuthorize" class="listing-offer-note">The business or a superadmin can authorize this offer.</p>
  </section>
</template>
