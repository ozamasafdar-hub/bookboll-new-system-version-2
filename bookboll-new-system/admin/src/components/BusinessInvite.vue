<script setup>
import { ref } from 'vue'
import ProviderAccessEditor from './ProviderAccessEditor.vue'
import { apiFetch } from '../lib/api.js'
import { askConfirm } from '../lib/confirm.js'
const props=defineProps({business:{type:Object,required:true}})
const emit=defineEmits(['close','saved'])
const options=ref(null),loading=ref(true),busy=ref(false),error=ref(''),result=ref(null),dirty=ref(false)
const form=ref({full_name:'',email:'',phone:'',role:'staff',status:'active',assigned_location_ids:[],assigned_listing_ids:[],assigned_program_ids:[],custom_permissions:{grant:[],revoke:[]}})
const endpoint='/admin/businesses/'+(props.business.business_id||props.business.id)
async function load(){loading.value=true;error.value='';try{const r=await apiFetch(endpoint+'/invitation-options');if(!r.success)throw Error(r.message||'Could not load business access settings.');options.value=r.data;form.value.role=r.data.has_owner&&r.data.roles?.includes('facility_admin')?'facility_admin':r.data.roles?.[0]||''}catch(e){error.value=e.message}finally{loading.value=false}}
async function close(){if(busy.value)return;if(!dirty.value||result.value||await askConfirm({title:'Discard this invitation?',message:'Your unsaved team access choices will be lost.',confirmText:'Discard'}))emit('close')}
async function save(){if(busy.value||!options.value)return;busy.value=true;error.value='';try{const f=form.value;const r=await apiFetch(endpoint+'/invitations',{method:'POST',body:{name:f.full_name,email:f.email,phone:f.phone||null,role:f.role,status:f.status,location_ids:f.assigned_location_ids,assigned_listing_ids:f.assigned_listing_ids,assigned_program_ids:f.assigned_program_ids,permissions:f.custom_permissions}});if(!r.success)throw Error(Object.values(r.errors||{}).flat()[0]||r.message||'Could not save this invitation.');result.value=r.data;emit('saved')}catch(e){error.value=e.message}finally{busy.value=false}}
load()
</script>
<template><ProviderAccessEditor :model-value="form" @update:model-value="form=$event;dirty=true" :roles="options?.roles||[]" :locations="options?.venues||[]" :listings="options?.listings||[]" :programs="options?.programs||[]" :actor-caps="options?.capabilities" :allow-whole-business="options?.all_venues_allowed!==false" :business-name="business.business_name||business.name" :loading="loading||!options" :saving="busy" :error="error" :result="result" @retry="load" @close="close" @save="save"/></template>
