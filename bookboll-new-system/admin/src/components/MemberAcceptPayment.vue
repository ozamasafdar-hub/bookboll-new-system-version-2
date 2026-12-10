<script setup>
import { computed, ref } from 'vue'
import { X, Check, CreditCard, Banknote, Landmark, ReceiptText, QrCode, Copy, Link, Clock3, ChevronDown, ArrowUpRight } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import MemberPaymentTimeout from './MemberPaymentTimeout.vue'
const p = defineProps({ member:Object, charge:Object, maxDate:String, receipt:Object, busy:Boolean, url:String, qr:String, error:String, initialMode:{type:String,default:'offline'} })
const emit = defineEmits(['close','record','online','disable-link','copy'])
const mode = ref(p.charge.online_link_open ? 'online' : p.initialMode)
const more = ref(false)
const methods = [['cash','Cash',Banknote],['card_terminal','Card at venue',CreditCard],['cheque','Cheque',ReceiptText],['bank_transfer','Bank transfer',Landmark]]
const currency = v => new Intl.NumberFormat(undefined,{style:'currency',currency:p.member.currency}).format(Number(v)||0)
const date = iso => new Date(iso.slice(0,10)+'T12:00:00').toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'})
const amountValid = computed(()=>Number(p.receipt.amount)>0 && Number(p.receipt.amount)<=Number(p.charge.balance))
const remaining = computed(()=>Math.max(0,Number(p.charge.balance)-(Number(p.receipt.amount)||0)))
const onlineRate = computed(()=>p.charge.online_link_fee_rate ?? p.member.fee_rates?.collection ?? 5)
function close(){if(!p.busy)emit('close')}
</script>
<template>
<Teleport to="body">
<div class="mac-backdrop" @click.self="close">
<section v-dialog-focus="close" class="mac-sheet" role="dialog" aria-modal="true" aria-labelledby="accept-due-title">
<header>
<span class="mac-header-icon">
<CreditCard :size="21"/>
</span>
<div>
<h2 id="accept-due-title">Collect membership payment</h2>
<p>{{member.name}}</p>
</div>
<button class="btn btn-icon" @click="close" aria-label="Close payment collection" :disabled="busy">
<X :size="19"/>
</button>
</header>
<form @submit.prevent="mode==='online' ? emit('online') : emit('record')">
<div class="mac-body">
<div class="mac-period">
<div>
<strong>{{member.program_name}}</strong>
<small>{{date(charge.period_start)}}<template v-if="charge.period_end"> – {{date(charge.period_end)}}</template>
</small>
</div>
<div>
<small>Outstanding</small>
<b>{{currency(charge.balance)}}</b>
</div>
</div>
<p v-if="error" role="alert" class="mac-error">{{error}}</p>
<div class="mac-choices" role="group" aria-label="Collection method">
<button type="button" :aria-pressed="mode==='offline'" :class="{chosen:mode==='offline'}" :disabled="busy||charge.online_link_open" @click="mode='offline'">
<Banknote :size="21"/>
<strong>Mark as paid</strong>
<span>Money received offline</span>
</button>
<button type="button" :aria-pressed="mode==='online'" :class="{chosen:mode==='online'}" :disabled="busy" @click="mode='online'">
<Link :size="21"/>
<strong>Online payment</strong>
<span class="mac-fee-tag">{{onlineRate}}% Bookboll fee</span>
<small>+ payment gateway fees</small>
</button>
</div>
<template v-if="!charge.online_link_open">
<label class="mac-amount">Amount to collect <span>{{member.currency}}</span>
<input aria-label="Amount to collect" v-model="receipt.amount" inputmode="decimal" type="number" min="0.01" :max="charge.balance" step="0.01" required :disabled="busy"/>
</label>
<p v-if="receipt.amount!==''&&!amountValid" class="mac-error">Enter an amount between {{currency(0.01)}} and {{currency(charge.balance)}}.</p>
<div v-if="remaining>0&&amountValid" class="mac-remaining">
<Clock3 :size="16"/>
<span>Still outstanding</span>
<strong>{{currency(remaining)}}</strong>
</div>
<fieldset v-if="mode==='offline'" :disabled="busy">
<legend>How was it paid?</legend>
<div class="mac-methods">
<label v-for="[value,label,icon] in methods" :key="value" :class="{chosen:receipt.method===value}">
<input v-model="receipt.method" type="radio" name="member-method" :value="value" required/>
<component :is="icon" :size="18"/>
<span>{{label}}</span>
<Check v-if="receipt.method===value" :size="16"/>
</label>
</div>
</fieldset>
<template v-if="mode==='offline'">
<button class="mac-more" type="button" :aria-expanded="more" @click="more=!more">
<ReceiptText :size="16"/>Date, reference and note<ChevronDown :size="15"/>
</button>
<div v-if="more" class="mac-fields">
<label>Received on<input type="date" v-model="receipt.paid_on" :max="maxDate" required/>
</label>
<label>Reference (optional)<input v-model="receipt.reference" maxlength="150"/>
</label>
<label class="mac-wide">Staff note (optional)<input v-model="receipt.note" maxlength="500"/>
</label>
</div>
<p class="mac-help" v-if="member.fee_rates?.offline!=null">{{member.fee_rates.offline}}% offline system fee · {{currency((Number(receipt.amount)||0)*member.fee_rates.offline/100)}} charged to your wallet.</p>
</template>
<template v-else><MemberPaymentTimeout v-model="receipt.timeout_minutes" :disabled="busy"/><p class="mac-help">Fees apply only when this amount is paid online.</p></template>
</template>
<section v-if="charge.online_link_open" class="mac-online">
<div class="mac-link-state">
<QrCode :size="19"/>
<div>
<strong>Payment link · {{currency(charge.online_link_amount ?? receipt.amount)}}</strong>
<small v-if="charge.online_link_periods>1">Combined link · {{charge.online_link_periods}} periods</small>
<small v-if="charge.online_link_expires_at">Expires {{new Date(charge.online_link_expires_at).toLocaleString()}}</small>
<small>The membership updates automatically after payment.</small>
</div>
</div>
<template v-if="url">
<img v-if="qr" :src="qr" width="172" height="172" alt="Scan to pay this membership period"/>
<label>Payment link<div class="mac-link-field">
<input readonly :value="url" @focus="$event.target.select()"/>
<button type="button" class="btn" @click="emit('copy')" aria-label="Copy payment link">
<Copy :size="17"/>
</button>
</div>
</label>
<a class="mac-open" :href="url" target="_blank" rel="noopener">Open payment page<ArrowUpRight :size="16"/>
</a>
</template>
<button v-else class="btn btn-primary" type="button" :disabled="busy" @click="emit('online')">
<QrCode :size="17"/>Show payment link & QR</button>
<p class="mac-help">Close this link before changing the amount or recording an offline payment.</p>
<button type="button" class="mac-more" :disabled="busy" @click="emit('disable-link')">Close payment link</button>
</section>
</div>
<footer>
<button class="btn btn-secondary" type="button" :disabled="busy" @click="close">{{charge.online_link_open?'Done':'Cancel'}}</button>
<button v-if="!charge.online_link_open" class="btn btn-primary" :disabled="busy||!amountValid||(mode==='offline'&&!receipt.method)">
<component :is="mode==='online'?Link:Check" :size="17"/>{{busy?'Please wait…':mode==='online'?'Create payment link':'Confirm payment received'}}</button>
</footer>
</form>
</section>
</div>
</Teleport>
</template>
<style scoped>
.mac-backdrop{position:fixed;inset:0;background:#10233380;display:grid;place-items:center;z-index:2200;padding:20px}
.mac-sheet{width:min(540px,100%);max-height:92dvh;display:flex;flex-direction:column;border-radius:18px;background:var(--surface);color:var(--text);box-shadow:0 18px 60px #10233330;overflow:hidden}
.mac-sheet>header{padding:20px 24px;display:flex;align-items:center;gap:12px;border-bottom:1px solid var(--border)}
.mac-sheet header>div{flex:1;min-width:0}
.mac-header-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:var(--primary-soft);color:var(--primary);flex:none}
.mac-sheet h2{font-size:18px;margin:0 0 4px}
.mac-sheet header p{margin:0;font-size:13px;color:var(--text-muted)}
.mac-sheet form{display:flex;flex-direction:column;min-height:0}
.mac-body{overflow:auto;overscroll-behavior:contain;padding:24px}
.mac-period{display:flex;gap:18px;justify-content:space-between;padding-bottom:20px}
.mac-period>div{min-width:0}
.mac-period>div:last-child{text-align:end;flex:none}
.mac-period strong{font-size:14px;overflow-wrap:anywhere}
.mac-period small{display:block;font-size:12px;color:var(--text-muted);margin:5px 0}
.mac-period b{font-size:18px}
.mac-choices{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:22px}
.mac-choices button{display:flex;align-items:flex-start;flex-direction:column;gap:8px;text-align:start;border:1px solid var(--border);border-radius:12px;padding:16px;background:var(--surface);color:var(--text);cursor:pointer;min-width:0}
.mac-choices strong{font-size:14px}
.mac-choices span,.mac-choices small{font-size:12px}
.mac-choices button.chosen{border-color:var(--primary);background:var(--primary-soft);box-shadow:inset 0 0 0 1px var(--primary)}
.mac-fee-tag{padding:4px 7px;background:#fff0c2;color:#875500;border-radius:5px;font-weight:650}
.mac-amount{display:block;font-size:13px;font-weight:650;margin:0 0 14px}
.mac-amount>span{float:right;color:var(--text-muted)}
.mac-amount input{width:100%;margin-top:8px;min-height:54px;font-size:24px;font-weight:650;border-radius:10px}
.mac-remaining{display:flex;align-items:center;gap:8px;background:#fff7df;color:#8a5700;padding:12px;border-radius:8px;font-size:12px;margin-bottom:20px}
.mac-remaining strong{margin-left:auto}
.mac-sheet fieldset{border:0;padding:0;margin:0 0 16px}
.mac-sheet legend{font-size:13px;font-weight:650;margin-bottom:10px}
.mac-methods{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.mac-methods label{position:relative;display:flex;align-items:center;gap:8px;border:1px solid var(--border);border-radius:8px;padding:12px;font-size:13px;cursor:pointer;min-height:46px}
.mac-methods input{position:absolute;opacity:0}
.mac-methods span{flex:1}
.mac-methods .chosen{border-color:var(--primary);background:var(--primary-soft)}
.mac-methods label:focus-within,.mac-sheet button:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
.mac-more{display:flex;align-items:center;gap:8px;border:0;background:none;color:var(--primary-ink,var(--primary));padding:10px 0;font-size:13px;cursor:pointer;min-height:44px}
.mac-fields{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.mac-wide{grid-column:1/-1}
.mac-fields label,.mac-online label{font-size:13px;font-weight:600;min-width:0}
.mac-fields input{width:100%;margin-top:6px;min-height:44px}
.mac-help{font-size:12px;line-height:1.6;color:var(--text-muted);margin:12px 0 0}
.mac-error{font-size:13px;padding:12px;background:#fff0f1;color:#b5223b;border-radius:8px;line-height:1.5}
.mac-link-state{display:flex;align-items:center;gap:10px;font-size:14px;color:var(--primary-ink,var(--text))}
.mac-link-state small{display:block;font-size:12px;font-weight:400;margin-top:4px}
.mac-online img{display:block;margin:16px auto}
.mac-link-field{display:flex;margin-top:6px;border:1px solid var(--border);border-radius:9px;overflow:hidden}
.mac-link-field input{flex:1;min-width:0;border:0;border-radius:0;font-size:13px}
.mac-link-field button{min-width:44px;border-radius:0}
.mac-open{display:flex;align-items:center;justify-content:center;gap:6px;margin-top:8px;min-height:44px;font-size:13px}
.mac-sheet footer{padding:16px 24px max(16px,env(safe-area-inset-bottom));border-top:1px solid var(--border);display:flex;gap:10px}
.mac-sheet footer .btn-primary{flex:1;justify-content:center}
.mac-sheet .btn{min-height:44px}
.mac-sheet button:disabled{cursor:not-allowed;opacity:.6}
@media(max-width:550px){.mac-backdrop{padding:0;align-items:end}
.mac-sheet{width:100%;max-height:96dvh;border-radius:18px 18px 0 0}
.mac-body{padding:18px}
.mac-sheet>header{padding:18px}
.mac-header-icon{display:none}
.mac-sheet footer{padding-inline:18px}
.mac-choices button{padding:12px}
.mac-fields{grid-template-columns:1fr}
.mac-methods label{padding:10px}
.mac-sheet footer .btn{font-size:12px}
.mac-period{gap:10px}}
</style>
