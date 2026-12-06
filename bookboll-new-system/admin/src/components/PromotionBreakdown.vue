<script setup>
import { computed } from 'vue'
import { money } from '../lib/paymentReport.js'
const props=defineProps({promotion:Object,currency:String})
const unit=computed(()=>props.promotion?.currency||props.currency||'QAR')
const amount=v=>money(Number(v)/10**new Intl.NumberFormat('en',{style:'currency',currency:unit.value}).resolvedOptions().maximumFractionDigits,unit.value)
const funder=computed(()=>props.promotion?.funded_by==='bookboll'||props.promotion?.recipient==='bookboll'||props.promotion?.platform_funded?'Bookboll':props.promotion?.funding_name||'Provider')
</script>
<template><section v-if="promotion && (promotion.discount_minor>0 || promotion.discount>0)" class="promo-breakdown" aria-label="Discount funding">
 <header><b>{{promotion.code||'Discount'}}</b><span>Funded by {{funder}}</span></header>
 <dl v-if="promotion.original_minor!=null"><div><dt>Original price</dt><dd>{{amount(promotion.original_minor)}}</dd></div><div><dt>Discount</dt><dd>−{{amount(promotion.discount_minor)}}</dd></div><div><dt>Customer total</dt><dd>{{amount(promotion.customer_minor)}}</dd></div></dl>
 <p v-else>Discount {{money(promotion.discount,unit)}} · saved offer terms</p>
 <p v-if="promotion.fee_basis_minor!=null && promotion.fee_rate>0">The {{promotion.fee_rate}}% {{promotion.fee_type==='system_fee'?'system fee':'Bookboll fee'}} {{promotion.fee_type==='system_fee'?'was previously assessed on':'uses'}} {{amount(promotion.offline_fee_basis_minor??promotion.fee_basis_minor)}}. The amounts below already include this discount.</p>
 <p v-if="promotion.provider_minor===0 && promotion.bookboll_minor===promotion.customer_minor">Bookboll-owned sale: Bookboll receives the collected amount, after its actual costs.</p>
</section></template>
<style scoped>.promo-breakdown{padding:14px;background:var(--bg);border:1px solid var(--border);border-radius:10px;margin:12px 0;font-size:12px}.promo-breakdown header,.promo-breakdown dl>div{display:flex;justify-content:space-between;gap:16px}.promo-breakdown header{flex-wrap:wrap}.promo-breakdown header span,.promo-breakdown p,.promo-breakdown dt{color:var(--text-secondary)}.promo-breakdown dl{display:grid;gap:6px;margin:12px 0 0}.promo-breakdown dd{margin:0;font-weight:600}.promo-breakdown p{margin:10px 0 0;line-height:1.5}</style>
