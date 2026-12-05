<script setup>
import {computed, nextTick, ref, watch} from 'vue'
import {useRoute} from 'vue-router'
import {Check, ChevronRight, X} from 'lucide-vue-next'
import {apiFetch} from '../lib/api.js'
import {firstError} from '../lib/subscriptions.js'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import '../styles/membershipSuite.css'

const props = defineProps({session: {type: Object, required: true}})
const emit = defineEmits(['close', 'changed'])
const route = useRoute()
const {can} = useCurrentUser()
const manage = computed(() => can(CAP.MANAGE_SUBSCRIPTIONS))
const busy = ref(false), error = ref(''), roster = ref(null), reason = ref(''), changing = ref(false)
const dateLabel = d => new Date(d+'T12:00:00').toLocaleDateString(undefined,{weekday:'long',day:'numeric',month:'short'})
let rosterRequest = 0
async function open(c) {
  const request=++rosterRequest
  error.value=''; changing.value=false
  try {
    const r=await apiFetch('/admin/membership-classes/'+c.id+'/'+c.held_on)
    if(request!==rosterRequest)return
    if(!r.success)throw Error(firstError(r))
    roster.value={...r.data, timezone:c.timezone || r.data.class.program?.venue?.timezone_override}
    if(route.query.member) {
      await nextTick()
      document.querySelector('.mc-roster .mc-target')?.scrollIntoView({block:'nearest'})
    }
  } catch(e) { if(request===rosterRequest)error.value=e.message }
}
function closeRoster() {
  if (busy.value) return
  ++rosterRequest
  emit('close')
}
watch(() => props.session, session => {
  roster.value = null
  open(session)
}, {immediate: true})

async function mark(m,status) {
  if(busy.value)return
  busy.value=true; error.value=''
  try {
    const c=roster.value
    const body={member_id:m.id,status}
    if(m.editingNote) body.note=m.draftNote
    const r=await apiFetch('/admin/membership-classes/'+c.class.id+'/'+c.held_on+'/attendance',{method:'POST',body})
    if(!r.success)throw Error(firstError(r))
    m.attendance=r.data.attendance.status; m.note=r.data.attendance.note; m.editingNote=false
  } catch(e) { error.value=e.message }
  finally { busy.value=false }
}
async function changeClass() {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const c = roster.value
    const result = await apiFetch('/admin/membership-classes/' + c.class.id + '/' + c.held_on + '/state', {
      method: 'POST', body: {cancelled: !c.cancelled, reason: reason.value},
    })
    if (!result.success) throw Error(firstError(result))
    await open(props.session)
    emit('changed')
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
const attendanceLabels={present:'Present',absent:'Absent',excused:'Excused',cancelled:'Cancelled by member'}
</script>
<template>
    <Teleport to="body"><div class="ms-overlay" @click.self="closeRoster"><section class="ms-dialog mc-register" role="dialog" aria-modal="true" aria-labelledby="class-register-title" v-dialog="closeRoster"><template v-if="roster"><header><div><h2 id="class-register-title">{{roster.class.name}}</h2><p>{{dateLabel(roster.held_on)}} · {{roster.class.starts_at.slice(0,5)}}–{{roster.class.ends_at.slice(0,5)}} {{roster.timezone}} · {{roster.class.program?.venue?.name}}</p></div><button class="btn btn-secondary btn-icon" aria-label="Close class register" :disabled="busy" @click="closeRoster"><X :size="18"/></button></header><div class="ms-body"><p v-if="error" class="ms-error" role="alert">{{error}}</p><div class="mc-roster-summary">
        <div><span>Enrolled</span><strong>{{roster.members.length}}</strong></div>
        <div class="mc-count-present"><span>Present</span><strong>{{roster.members.filter(m=>m.attendance==='present').length}}</strong></div>
        <div><span>Unmarked</span><strong>{{roster.members.filter(m=>!m.attendance).length}}</strong></div>
        <div><span>Fees due</span><strong>{{roster.members.filter(m=>m.balance>0).length}}</strong></div>
      </div>
      <p v-if="roster.cancelled" class="ms-error">Class cancelled. {{roster.reason}}</p>
      <p v-else-if="roster.held_on>roster.today" class="ms-help">Attendance opens on the class date. You can record a member’s cancellation now.</p>
      <div v-if="roster.members.length" class="mc-roster">
        <article v-for="m in roster.members" :key="m.id" :class="{'mc-target':String(route.query.member)===String(m.id)}">
          <div class="mc-person">
            <div><router-link :to="{path:'/subscriptions',query:{member:m.id,program:roster.class.program_id,tab:'profile'}}">{{m.name}}</router-link>
              <small>Member #{{m.id}} · {{m.status}}<template v-if="m.phone"> · {{m.phone}}</template></small>
            </div>
            <span class="mc-badge" :class="m.attendance" aria-live="polite">{{attendanceLabels[m.attendance]||'Unmarked'}}</span>
          </div>
          <router-link v-if="m.balance>0" class="mc-due" :to="{path:'/subscriptions',query:{member:m.id,tab:'payments'}}">{{m.currency}} {{Number(m.balance).toFixed(2)}} due <ChevronRight :size="14"/></router-link>
          <div v-if="manage" class="mc-mark" :aria-label="'Attendance for '+m.name" role="group">
            <button v-for="(label,status) in attendanceLabels" :key="status" type="button" :class="['mc-choice',status]" :aria-pressed="m.attendance===status"
              :disabled="busy||roster.cancelled||(status!=='cancelled'&&roster.held_on>roster.today)||(status==='present'&&m.status!=='active')" @click="m.attendance!==status && mark(m,status)">
              <Check v-if="m.attendance===status" :size="15"/>{{status==='cancelled'?'Member cancelled':label}}
            </button>
          </div>
          <p v-if="m.note && !m.editingNote" class="mc-note">{{m.note}}</p>
          <button v-if="manage && !m.editingNote && !roster.cancelled" class="mc-note-action" @click="m.draftNote=m.note || '';m.editingNote=true">{{m.note?'Edit note':'Add note'}}</button>
          <div v-if="m.editingNote" class="mc-note-editor">
            <label>Attendance note<input v-model.trim="m.draftNote" maxlength="500"/></label>
            <button v-if="m.attendance" class="btn btn-primary btn-sm" :disabled="busy" @click="mark(m,m.attendance)">Save note</button>
            <small v-else>Choose an attendance status to save this note.</small>
            <button type="button" class="mc-note-action" :disabled="busy" @click="m.editingNote=false">Discard note edit</button>
          </div>
        </article>
      </div>
      <p v-else class="ms-empty">No members enrolled for this class date and plan.</p>
      <form v-if="changing" class="mc-cancel" @submit.prevent="changeClass"><h3>{{roster.cancelled?'Restore this class':'Cancel this class only'}}</h3><label>Reason *<input v-model="reason" required maxlength="500"/></label><p class="ms-help">The remaining schedule and membership fees are unchanged. Existing attendance remains in the audit history.</p><button class="btn btn-primary" :disabled="busy">{{roster.cancelled?'Restore class':'Confirm cancellation'}}</button> <button type="button" class="btn btn-secondary" @click="changing=false">Back</button></form>
    </div><footer><button class="btn btn-secondary" :disabled="busy" @click="closeRoster">Close</button><button v-if="manage" class="btn btn-secondary" :disabled="busy||!roster.class.active" @click="changing=!changing;reason=''">{{roster.cancelled?'Restore class':'Cancel class'}}</button></footer></template>
      <template v-else>
        <header><h2 id="class-register-title">Class register</h2><button class="btn btn-icon" aria-label="Close class register" @click="closeRoster"><X :size="18"/></button></header>
        <div class="ms-body"><p v-if="error" role="alert" class="ms-error">{{error}}</p><p v-else role="status">Loading register…</p></div>
        <footer v-if="error"><button class="btn btn-secondary" @click="open(session)">Try again</button></footer>
      </template>
    </section></div></Teleport>
</template>
<style scoped>
.mc-register{width:810px}
.mc-cancel input{border:1px solid var(--border);border-radius:7px;padding:10px;font:inherit;background:var(--bg);color:var(--text)}
.mc-roster-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));border:1px solid var(--border);border-radius:10px;background:var(--bg);margin:0 0 16px;overflow:hidden}
.mc-roster-summary>div{padding:14px;border-inline-end:1px solid var(--border)}
.mc-roster-summary>div:last-child{border:0}.mc-roster-summary span,.mc-roster small{display:block;color:var(--text-secondary);font-size:12px}
.mc-roster-summary strong{display:block;font-size:24px;margin-top:3px}.mc-roster-summary .mc-count-present{background:var(--positive-bg);color:var(--positive-ink)}
.mc-roster-summary .mc-count-present span{color:inherit}
.mc-roster article{border:1px solid var(--border);border-radius:10px;padding:16px;background:var(--surface);margin-top:10px}
.mc-roster .mc-target{border-inline-start:4px solid #3868d7}
.mc-person{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}.mc-person a{font-weight:650;color:var(--text);text-decoration:underline;text-decoration-color:var(--border);text-underline-offset:3px}
.mc-person small{margin-top:4px}.mc-badge{background:var(--bg);color:var(--text-secondary);font-size:12px;font-weight:650;padding:5px 8px;border-radius:5px}
.mc-mark{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.mc-choice{display:inline-flex;align-items:center;justify-content:center;gap:4px;border:1px solid currentColor;border-radius:7px;min-height:38px;padding:5px 12px;font:inherit;font-weight:600;font-size:13px;cursor:pointer}
.mc-choice.present,.mc-badge.present{color:var(--positive-ink);background:var(--positive-bg)}.mc-choice.absent,.mc-badge.absent{color:var(--danger-ink);background:var(--danger-bg)}.mc-choice.excused,.mc-badge.excused{color:var(--warning-ink);background:var(--warning-bg)}.mc-choice.cancelled,.mc-badge.cancelled{color:var(--text-secondary);background:var(--bg-subtle)}
.mc-choice[aria-pressed=true]{box-shadow:inset 0 0 0 1px currentColor}.mc-choice:disabled{opacity:.5;cursor:default}
.mc-choice:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
.mc-due{display:inline-flex;align-items:center;gap:4px;margin-top:8px;font-size:13px;color:var(--info-ink)}
.mc-note-action{background:transparent;border:0;padding:7px 0;font:inherit;font-size:12px;color:var(--info-ink);cursor:pointer}.mc-note{font-size:13px;overflow-wrap:anywhere}
.mc-note-editor{display:flex;flex-wrap:wrap;align-items:end;gap:8px}.mc-note-editor label{display:grid;gap:5px;font-size:12px;flex:1 0 100%}.mc-note-editor input{padding:8px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text)}
.mc-cancel{border:1px solid var(--border);padding:20px;border-radius:8px;margin-top:24px}.mc-cancel label{display:flex;flex-direction:column;gap:8px;font-size:13px}.mc-cancel h3{font-size:16px}@media(max-width:700px){.mc-register .ms-body{padding:16px}.mc-roster-summary>div{padding:8px}.mc-choice{min-height:44px;flex:1 0 40%}.mc-person{flex-wrap:wrap}}
</style>
