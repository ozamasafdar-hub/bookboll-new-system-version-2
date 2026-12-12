<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { ArrowLeft, ArrowRight, Check, CheckCheck, ChevronRight, Crown, Eye, Info, LockKeyhole, Mail, MapPin, ShieldCheck, UserRound, Users, Wallet, Download, Building2, CalendarDays, GraduationCap, CircleCheck } from 'lucide-vue-next'
import { X } from 'lucide-vue-next'
import MultiSelect from './MultiSelect.vue'
import BusinessPhoneInput from './BusinessPhoneInput.vue'
import PermissionScopeEditor from './PermissionScopeEditor.vue'
import { ROLE_INFO, CAP_INFO, effectiveCaps } from '../lib/permissions.js'
import { businessPhoneError } from '../lib/businessPhone.js'
const props=defineProps({modelValue:Object,editing:Object,roles:{type:Array,default:()=>[]},locations:{type:Array,default:()=>[]},listings:{type:Array,default:()=>[]},programs:{type:Array,default:()=>[]},actorCaps:Array,businessName:String,defaultIso:String,warning:String,error:String,saving:Boolean,loading:Boolean,allowWholeBusiness:{type:Boolean,default:true},requiredListingIds:{type:Array,default:()=>[]},requiredProgramIds:{type:Array,default:()=>[]},result:Object})
const emit=defineEmits(['update:modelValue','close','save','retry'])
const form=computed(()=>props.modelValue),step=ref(0),attempted=ref(false),body=ref(null),title=ref(null)
const steps=['Account & role','Access scope','Permissions','Review']
const icons={provider_admin:Crown,facility_admin:ShieldCheck,provider_supervisor:Users,staff:UserRound,provider_viewer:Eye}
const notes={provider_admin:'Full business access, team and bank settings',facility_admin:'Manage operations, team and credit refunds',provider_supervisor:'Manage operations, listings and promotions',staff:'Bookings, memberships and payment collection',provider_viewer:'Read-only records within assigned access'}
const locked=computed(()=>!!props.warning),owner=computed(()=>form.value.role==='provider_admin')
const roles=computed(()=>[...new Set([...props.roles,...(props.editing?[form.value.role]:[])])])
const caps=computed(()=>effectiveCaps(form.value.role,form.value.custom_permissions))
const customCount=computed(()=>(form.value.custom_permissions?.grant?.length||0)+(form.value.custom_permissions?.revoke?.length||0))
const invalidName=computed(()=>!form.value.full_name?.trim()),invalidEmail=computed(()=>! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email?.trim()||'')),phoneError=computed(()=>businessPhoneError(form.value.phone,false))
const keys=['assigned_location_ids','assigned_listing_ids','assigned_program_ids']
const ids=key=>form.value[key]||[]
const hasPins=computed(()=>keys.some(k=>ids(k).length))
const filtered=items=>items.filter(i=>!ids(keys[0]).length||ids(keys[0]).some(id=>String(id)===String(i.location_id??i.venue_id)))
const scopeListings=computed(()=>filtered(props.listings)),scopePrograms=computed(()=>filtered(props.programs))
const options=items=>items.map(i=>({value:Number(i.id),label:i.name}))
const scopeRows=computed(()=>[['Venues',keys[0],props.locations],['Booking listings',keys[1],props.listings],['Membership programs',keys[2],props.programs]].filter(([,key])=>ids(key).length).map(([label,key,items])=>({label,names:ids(key).map(id=>items.find(i=>String(i.id)===String(id))?.name||`Record #${id}`)})))
const scopeError=computed(()=>{
 if(owner.value||locked.value)return ''
 if(!props.allowWholeBusiness&&!ids(keys[0]).length)return 'Choose at least one venue within your access.'
 for(const [key,required] of [[keys[1],props.requiredListingIds],[keys[2],props.requiredProgramIds]])if(required.length&&!ids(key).length)return `Choose at least one ${key===keys[1]?'booking listing':'membership program'} within your access.`
 for(const [key,items] of [[keys[1],scopeListings.value],[keys[2],scopePrograms.value]])if(ids(key).some(id=>!items.some(i=>String(i.id)===String(id))))return 'A selected listing or program is outside these venues. Update that selection to continue.'
 return ''
})
const keyAccess=computed(()=>[
 {label:'Bookboll credit refunds',allowed:caps.value.includes('refund_credit'),icon:Wallet},
 {label:'Data exports',allowed:caps.value.some(c=>c.startsWith('export_')),icon:Download},
 {label:'Business wallet',allowed:caps.value.includes('view_wallet')&&!hasPins.value,icon:Wallet,note:hasPins.value?'Requires whole-business access':null},
 {label:'Bank settings',allowed:owner.value&&caps.value.includes('manage_payouts'),icon:Building2},
 {label:'Stripe refunds',allowed:false,icon:LockKeyhole,note:'Platform team only'},
])
const groups=computed(()=>{const result={};for(const c of caps.value){const info=CAP_INFO[c];if(info&&!info.retired)(result[info.group]||=[]).push(info.label)}return Object.entries(result)})
function update(key,value){emit('update:modelValue',{...form.value,[key]:value})}
function chooseRole(role){if(locked.value||role===form.value.role)return;emit('update:modelValue',{...form.value,role,custom_permissions:{grant:[],revoke:[]},...(role==='provider_admin'?{assigned_location_ids:[],assigned_listing_ids:[],assigned_program_ids:[],...(!props.editing?{status:'active'}:{})}:{})})}
async function go(index){step.value=index;attempted.value=false;await nextTick();body.value?.scrollTo({top:0});title.value?.focus({preventScroll:true})}
async function next(){attempted.value=true;if(step.value===0&&(invalidName.value||invalidEmail.value||phoneError.value)){await nextTick();body.value?.querySelector('[aria-invalid="true"]')?.focus();return}if(step.value===1&&scopeError.value)return;go(step.value+1)}
watch(()=>props.error,async value=>{if(value){await nextTick();body.value?.scrollTo({top:0})}})
</script>
<template>
 <div class="pve-backdrop" @click.self="!saving&&emit('close')">
  <section class="pve" v-dialog="()=>!saving&&emit('close')" aria-labelledby="pve-title">
   <header class="pve-header"><span class="pve-mark"><Users :size="23"/></span><div><h2 id="pve-title">{{result?'Team access saved':editing?'Edit team access':'Add team member'}}</h2><p>{{businessName||'Your business team'}}</p></div><button class="pve-close" aria-label="Close team editor" :disabled="saving" @click="emit('close')"><X :size="20"/></button></header>
   <nav v-if="!result" class="pve-steps" aria-label="Team setup progress"><button v-for="(label,i) in steps" :key="label" :disabled="i>step||saving||loading" :aria-current="i===step?'step':undefined" @click="go(i)"><span :class="{current:i===step,done:i<step}"><Check v-if="i<step" :size="14"/><template v-else>{{i+1}}</template></span><small>{{label}}</small></button></nav>
   <div ref="body" class="pve-body" :aria-busy="loading||saving">
    <p v-if="error" class="pve-notice danger" role="alert"><Info :size="18"/><span>{{error}} <button v-if="loading" class="pve-text-btn" @click="emit('retry')">Try again</button></span></p>
    <div v-if="result" class="pve-success" role="status"><CircleCheck :size="42"/><h3>{{form.full_name}} is on the team</h3><p>{{result.delivery==='preview'?'Access saved. Invitation emails are disabled in this preview.':result.delivery==='sent'?'Invitation sent. They can set up their password to sign in.':'Access saved. Ask them to use Forgot password on the sign-in page to finish setting up their account.'}}</p><span class="pve-review-role">{{ROLE_INFO[form.role]?.label||form.role}}</span></div>
    <template v-else-if="loading"><p class="pve-hint" role="status">Loading business access settings…</p></template>
    <template v-else>
     <p v-if="warning" class="pve-notice"><LockKeyhole :size="18"/><span>{{warning}} Contact details remain editable.</span></p>
     <h3 ref="title" tabindex="-1">{{steps[step]}}</h3>
     <template v-if="step===0">
      <div class="pve-fields"><label for="pve-name">Full name <span>*</span><div class="pve-input"><UserRound :size="18"/><input id="pve-name" :value="form.full_name" @input="update('full_name',$event.target.value)" autocomplete="name" :aria-invalid="attempted&&invalidName" aria-describedby="pve-name-error"/></div><small v-if="attempted&&invalidName" id="pve-name-error" class="pve-error">Enter a full name.</small></label><label for="pve-email">Email address <span>*</span><div class="pve-input"><Mail :size="18"/><input id="pve-email" :value="form.email" @input="update('email',$event.target.value)" type="email" autocomplete="email" :aria-invalid="attempted&&invalidEmail" aria-describedby="pve-email-error"/></div><small v-if="attempted&&invalidEmail" id="pve-email-error" class="pve-error">Enter a valid email address.</small></label></div>
      <div class="pve-phone"><label for="pve-phone">Phone <small>Optional</small></label><BusinessPhoneInput input-id="pve-phone" :model-value="form.phone||''" :default-iso="defaultIso" :invalid="attempted&&!!phoneError" described-by="pve-phone-error" @update:model-value="update('phone',$event)"/><small v-if="attempted&&phoneError" id="pve-phone-error" class="pve-error">{{phoneError}}</small></div>
      <fieldset class="pve-roles"><legend>Choose a role</legend><label v-for="role in roles" :key="role" class="pve-role" :class="{selected:form.role===role}" :data-role="role"><input type="radio" name="provider-role" :checked="form.role===role" :disabled="locked||!props.roles.includes(role)" @change="chooseRole(role)"/><span class="pve-role-icon"><component :is="icons[role]||Users" :size="21"/></span><span class="pve-role-copy"><strong>{{ROLE_INFO[role]?.label||role}}</strong><small>{{notes[role]||ROLE_INFO[role]?.tagline}}</small></span><Check v-if="form.role===role" :size="17" class="pve-selected"/></label></fieldset>
      <p class="pve-hint">Changing the role restores its default permissions.</p>
      <fieldset class="pve-status" :disabled="locked||(!editing&&owner)"><legend>Sign-in access</legend><label><input type="radio" name="provider-status" :checked="form.status==='active'" @change="update('status','active')"/>Active</label><label><input type="radio" name="provider-status" :checked="form.status==='inactive'" @change="update('status','inactive')"/>Inactive</label><small>{{!editing&&owner?'New owners start active with full business access.':'Inactive accounts cannot sign in. Their history is kept.'}}</small></fieldset>
     </template>
     <template v-else-if="step===1">
      <div v-if="owner" class="pve-notice"><Crown :size="22"/><div><strong>Whole business</strong><p>Owners can access every venue, listing and membership program in this business.</p></div></div>
      <template v-else>
       <p class="pve-hint">{{allowWholeBusiness?'Leave selections empty for the whole business, or choose specific records below.':'Choose records within your own assigned access.'}}</p>
       <div class="pve-scope-grid">
        <div><label id="pve-venues"><MapPin :size="17"/>Venues</label><MultiSelect aria-labelledby="pve-venues" :disabled="locked" :model-value="ids(keys[0])" :options="options(locations)" :placeholder="allowWholeBusiness?'All business venues':'Choose venues'" @update:model-value="update(keys[0],$event)"/></div>
        <div><label id="pve-listings"><CalendarDays :size="17"/>Booking listings</label><MultiSelect aria-labelledby="pve-listings" :disabled="locked" :model-value="ids(keys[1])" :options="options(scopeListings)" :placeholder="requiredListingIds.length?'Choose listings':'All listings in scope'" @update:model-value="update(keys[1],$event)"/></div>
        <div><label id="pve-programs"><GraduationCap :size="17"/>Membership programs</label><MultiSelect aria-labelledby="pve-programs" :disabled="locked" :model-value="ids(keys[2])" :options="options(scopePrograms)" :placeholder="requiredProgramIds.length?'Choose programs':'All programs in scope'" @update:model-value="update(keys[2],$event)"/></div>
       </div>
       <p v-if="attempted&&scopeError" class="pve-notice danger" role="alert"><Info :size="18"/>{{scopeError}}</p>
       <div class="pve-scope-result"><Building2 :size="21"/><div><strong>{{hasPins?'Selected business records':'Whole business'}}</strong><p>{{hasPins?'Venue, listing and program selections narrow access together.':'All current and future records in this business. Role permissions still apply.'}}</p></div></div>
       <p v-if="hasPins&&caps.includes('view_wallet')" class="pve-policy"><Wallet :size="18"/>Business wallet totals are hidden when access is limited to selected records.</p>
      </template>
     </template>
     <template v-else-if="step===2">
      <p class="pve-hint">Start with {{ROLE_INFO[form.role]?.label||'role'}} defaults. Change only what this person needs.</p>
      <div class="pve-access-list pve-quick-access"><div v-for="item in keyAccess.slice(0,3)" :key="item.label"><component :is="item.icon" :size="17"/><span>{{item.label}}</span><b :class="{allowed:item.allowed}">{{item.allowed?'Allowed':'Off'}}</b></div></div>
      <p class="pve-policy"><LockKeyhole :size="18"/>{{form.role==='provider_viewer'?'Viewers cannot edit, collect payments, refund or export.':'Stripe refunds are platform-only. Bank settings stay with the business owners.'}}</p>
      <div v-if="owner||locked" class="pve-notice"><ShieldCheck :size="20"/>{{locked?'These permissions are managed by another administrator.':'Owner access covers the whole business. Keep at least one active owner.'}}</div>
      <PermissionScopeEditor v-else :role="form.role" permissions-only :editable-capabilities="actorCaps" :permissions="form.custom_permissions" @update:permissions="update('custom_permissions',$event)"/>
     </template>
     <template v-else>
      <section class="pve-review-person" :data-role="form.role"><span class="pve-role-icon"><component :is="icons[form.role]||Users" :size="24"/></span><div><h4>{{form.full_name}}</h4><p>{{form.email}}</p><span class="pve-review-role">{{ROLE_INFO[form.role]?.label||form.role}} · {{form.status==='active'?'Active':'Inactive'}}</span></div><button class="pve-text-btn" @click="go(0)">Edit</button></section>
      <section class="pve-review-section"><div class="pve-section-head"><h4><MapPin :size="18"/>Access scope</h4><button class="pve-text-btn" @click="go(1)">Edit</button></div><p v-if="owner||!hasPins">Whole business</p><dl v-else><template v-for="row in scopeRows" :key="row.label"><dt>{{row.label}}</dt><dd>{{row.names.join(', ')}}</dd></template></dl></section>
      <section class="pve-review-section"><div class="pve-section-head"><h4><ShieldCheck :size="18"/>Permissions</h4><button class="pve-text-btn" @click="go(2)">Edit</button></div><p class="pve-hint">{{customCount?`${customCount} changes from role defaults`:'Using role defaults'}}</p><div class="pve-access-list"><div v-for="item in keyAccess" :key="item.label"><component :is="item.icon" :size="16"/><span>{{item.label}}<small v-if="item.note">{{item.note}}</small></span><b :class="{allowed:item.allowed}"><Check v-if="item.allowed" :size="13"/><LockKeyhole v-else :size="13"/>{{item.allowed?'Allowed':'Blocked'}}</b></div></div><details class="pve-effective"><summary>View all effective permissions <ChevronRight :size="16"/></summary><div v-for="[group,labels] in groups" :key="group"><h5>{{group}}</h5><ul><li v-for="label in labels" :key="label"><Check :size="13"/>{{label}}</li></ul></div></details></section>
      <p v-if="editing&&!locked" class="pve-hint"><LockKeyhole :size="16"/>Access changes sign this person out so the new permissions apply.</p>
     </template>
    </template>
   </div>
   <footer class="pve-footer"><button v-if="result" class="btn btn-primary" @click="emit('close')">Done<Check :size="18"/></button><template v-else><button class="btn btn-secondary" :disabled="saving" @click="step?go(step-1):emit('close')"><ArrowLeft v-if="step" :size="17"/>{{step?'Back':'Cancel'}}</button><button v-if="step<3" class="btn btn-primary" :disabled="saving||loading" @click="next">{{step===2?'Review access':'Continue'}}<ArrowRight :size="17"/></button><button v-else class="btn btn-primary" :disabled="saving||loading" @click="emit('save')"><CheckCheck :size="18"/>{{saving?'Saving…':editing?'Save access':'Add team member'}}</button></template></footer>
  </section>
 </div>
</template>
<style scoped src="./providerAccess.css"></style>
