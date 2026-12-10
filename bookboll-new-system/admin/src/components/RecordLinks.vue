<script setup>
import { computed, ref, watch } from 'vue'
import { ArrowUpRight } from 'lucide-vue-next'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { apiFetch } from '../lib/api.js'
import { shortPaymentRef } from '../lib/paymentReport.js'
const props=defineProps({bookingId:[String,Number],memberId:[String,Number],bookingRef:String,paymentId:[String,Number],current:String,providerShare:Boolean,hideBooking:Boolean,hideWallet:Boolean,treasuryLabel:{type:String,default:'Bookboll earnings'}})
const emit=defineEmits(['navigate'])
const {can,isSuperAdmin,isProviderScoped}=useCurrentUser(), wallet=ref(null), earnings=ref(false), adjustments=ref([])
const mayBook=computed(()=>[CAP.VIEW_BOOKINGS,CAP.MANAGE_BOOKINGS,CAP.VIEW_CALENDAR].some(can))
const mayMember=computed(()=>[CAP.VIEW_SUBSCRIPTIONS,CAP.MANAGE_SUBSCRIPTIONS].some(can))
const mayPay=computed(()=>can(CAP.ACCEPT_PAYMENTS))
const mayWallet=computed(()=>[CAP.VIEW_WALLET,CAP.MANAGE_PAYOUTS].some(can))
let request=0
watch(()=>[props.bookingId,props.paymentId,mayWallet.value,props.current,props.hideWallet],async()=>{
 const version=++request;wallet.value=null;adjustments.value=[]
 if((!props.bookingId&&!props.paymentId)||!mayWallet.value||props.current==='wallet'||props.hideWallet)return
 try {
   const path=props.paymentId?'/admin/business-wallets/for-payment/'+props.paymentId:'/admin/business-wallets/for-booking/'+props.bookingId
   const result=await apiFetch(path)
   if(version===request && result.success && result.data.wallet?.currency==='AUD') {wallet.value=result.data.wallet;adjustments.value=(result.data.adjustments||[]).filter(row=>row.currency==='AUD')}
 } catch { /* The record stays usable when a related wallet is unavailable. */ }
},{immediate:true})
const paymentTo=computed(()=>({path:'/payments',query:props.paymentId?{payment:String(props.paymentId),share:props.providerShare?'provider':undefined}:{booking:String(props.bookingId),ref:props.bookingRef||undefined}}))
let earningsRequest=0
watch(()=>[props.paymentId,isSuperAdmin.value,isProviderScoped.value,props.current],async()=>{
 const version=++earningsRequest;earnings.value=false
 if(!props.paymentId||!isSuperAdmin.value||isProviderScoped.value||props.current==='treasury')return
 try{const r=await apiFetch('/admin/bookboll-balance/earnings/'+props.paymentId+'/link');if(version===earningsRequest&&r.success)earnings.value=r.data.available}catch{}
},{immediate:true})
</script>
<template><nav class="record-links" aria-label="Related records">
 <router-link @click="emit('navigate')" v-if="memberId&&mayMember&&current!=='membership'" :to="{path:'/subscriptions',query:{member:String(memberId)}}">View membership <ArrowUpRight :size="13"/></router-link>
 <router-link @click="emit('navigate')" v-if="!hideBooking&&current!=='booking'&&bookingId&&mayBook" :to="{path:'/bookings',query:{booking:String(bookingId)}}">View booking <ArrowUpRight :size="13"/></router-link>
 <router-link @click="emit('navigate')" v-if="current!=='payment'&&mayPay&&(paymentId||bookingRef)" :to="paymentTo">{{paymentId?shortPaymentRef({id:paymentId}):'View payments'}} <ArrowUpRight :size="13"/></router-link>
 <router-link @click="emit('navigate')" v-if="!hideWallet&&current!=='wallet'&&wallet" :to="{path:'/payment-setup',query:{business:String(wallet.business_id),wallet:String(wallet.id),entry:wallet.entry||undefined,booking:wallet.entry?undefined:String(bookingId)}}">{{wallet.entry?'Wallet entry #'+wallet.entry:'View wallet activity'}} <ArrowUpRight :size="13"/></router-link>
 <router-link @click="emit('navigate')" v-if="earnings" :to="{path:'/bookboll-balance',query:{payment:String(paymentId)}}">{{treasuryLabel}} <ArrowUpRight :size="13"/></router-link>
 <router-link v-for="adjustment in adjustments" :key="adjustment.entry" @click="emit('navigate')" :to="{path:'/payment-setup',query:{business:String(adjustment.business_id),wallet:String(adjustment.id),entry:String(adjustment.entry)}}">{{adjustment.label}} #{{adjustment.entry}} <ArrowUpRight :size="13"/></router-link>
</nav></template>
<style scoped>.record-links{display:flex;gap:10px 18px;flex-wrap:wrap;margin:14px 0 0}.record-links:empty{display:none}.record-links a{display:inline-flex;gap:5px;align-items:center;color:var(--primary);text-decoration:none;font-size:12px;font-weight:600;min-height:30px}.record-links a:hover{text-decoration:underline}.record-links a:focus-visible{outline:2px solid var(--primary);outline-offset:3px}</style>
