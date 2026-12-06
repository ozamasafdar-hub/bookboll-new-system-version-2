<script setup>
import { computed } from 'vue'
import { Ticket } from 'lucide-vue-next'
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
  <section class="section-card comeback-card">
    <div class="comeback-heading"><Ticket :size="20"/><div><strong>Comeback offer</strong><span class="comeback-recommended">Recommended</span><p>Invite customers back after their first completed visit.</p></div>
      <label class="comeback-toggle"><input type="checkbox" :checked="offer.enabled" :disabled="!canAuthorize" @change="change({enabled:$event.target.checked})" aria-label="Enable comeback offer"><span>{{offer.enabled ? 'On' : 'Off'}}</span></label>
    </div>
    <div v-if="offer.enabled" class="comeback-content">
      <div class="comeback-fields"><label>Discount (%)<input type="number" min="0.01" max="100" step="0.01" :disabled="!canAuthorize" :value="offer.discount_pct" @input="change({discount_pct:Number($event.target.value)})"></label><label>Maximum discount ({{currency}})<input type="number" min="0.001" step="0.001" placeholder="No maximum" :disabled="!canAuthorize" :value="offer.max_discount" @input="change({max_discount:$event.target.value ? Number($event.target.value) : null})"></label></div>
      <div class="comeback-example"><span>Customer pays <strong>{{money(net)}}</strong></span><span v-if="!bookbollOwned">Bookboll fee <strong>{{money(fee)}}</strong></span><span>{{bookbollOwned ? 'Bookboll receives' : 'Business receives'}} <strong>{{money(net-fee)}}</strong></span></div>
      <p class="comeback-note">{{bookbollOwned ? 'Funded by Bookboll.' : 'Your discount reduces the checkout price. Percentage fees use the reduced price.'}} Example before processing costs.</p>
      <p class="comeback-note">One use within 7 days, for this listing on Bookboll or your website. Messages follow the customer’s marketing preferences.</p>
    </div>
    <p v-if="!canAuthorize" class="comeback-note">The business or a superadmin can authorize this offer.</p>
  </section>
</template>

<style scoped>
.comeback-card{padding:20px}.comeback-heading{display:flex;align-items:flex-start;gap:12px}.comeback-heading>svg{color:var(--brand,#245df6);flex-shrink:0}.comeback-heading>div{flex:1}.comeback-heading p,.comeback-note{color:var(--muted,#5a7284);font-size:12px;line-height:1.6;margin:6px 0 0}.comeback-heading strong{font-size:14px}.comeback-recommended{display:inline-block;margin-left:8px;padding:2px 7px;border-radius:4px;background:#edf2ff;color:#245df6;font-size:11px}.comeback-toggle{display:flex;gap:7px;align-items:center;font-size:12px}.comeback-toggle input{accent-color:var(--brand,#245df6)}.comeback-content{margin-top:18px}.comeback-fields{display:grid;grid-template-columns:1fr 1fr;gap:16px}.comeback-fields label{font-size:12px;font-weight:600}.comeback-fields input{display:block;width:100%;margin-top:6px;padding:9px 10px;border:1px solid var(--border,#dce5ea);border-radius:6px;background:var(--surface,#fff);color:inherit;box-sizing:border-box}.comeback-example{display:flex;gap:16px;flex-wrap:wrap;padding:13px 0;border-bottom:1px solid var(--border,#dce5ea);font-size:12px}.comeback-example span{display:flex;flex-direction:column;gap:4px}.comeback-example strong{font-size:15px}@media(max-width:600px){.comeback-fields{grid-template-columns:1fr}.comeback-recommended{margin-left:0;display:table;margin-top:4px}}
</style>
