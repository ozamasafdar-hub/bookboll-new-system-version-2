<script setup>
import { computed } from 'vue'
const props=defineProps({form:Object,countryFirst:Boolean,countries:{type:Array,default:()=>[]}})
const mode=computed(()=>props.countries.find(c=>(c.code||c.iso2)===props.form.country)?.mode||'local')
</script>
<template><div class="bank-fields">
 <label :class="{wide:countryFirst}">Bank country<select v-model="form.country" required><option value="">Select country</option><option v-for="c in countries" :key="c.code||c.iso2" :value="c.code||c.iso2">{{ c.name }}</option></select></label>
 <template v-if="!countryFirst || form.country">
 <label :class="{wide:countryFirst}">Bank name<input v-model="form.bank_name" required maxlength="150"/></label>
 <label class="wide">Account holder’s legal name<input v-model="form.holder" required maxlength="150"/></label>
 <label v-if="mode==='iban'" class="wide">IBAN<input v-model="form.iban" required maxlength="42" spellcheck="false"/></label>
 <template v-else><label>Account number<input v-model="form.account" required maxlength="40"/></label><label>{{mode==='us'?'ABA routing number':mode==='au'?'BSB':'Routing / branch code (if required)'}}<input v-model="form.routing" :required="mode==='us'||mode==='au'" maxlength="30"/></label></template>
 <label>SWIFT / BIC (optional)<input v-model="form.swift" maxlength="11" spellcheck="false"/></label>
 </template>
</div></template>
<style scoped>.bank-fields{display:grid;grid-template-columns:1fr 1fr;gap:18px}.bank-fields label{display:flex;flex-direction:column;gap:7px;font-size:13px;font-weight:600}.bank-fields input,.bank-fields select{width:100%;min-width:0;padding:11px;border:1px solid var(--border,#cbd5e1);border-radius:7px;background:var(--surface,#fff);color:var(--text,#142d38);font:inherit;box-sizing:border-box}.wide{grid-column:1/-1}@media(max-width:550px){.bank-fields{grid-template-columns:1fr}.bank-fields input,.bank-fields select{font-size:16px}}</style>
