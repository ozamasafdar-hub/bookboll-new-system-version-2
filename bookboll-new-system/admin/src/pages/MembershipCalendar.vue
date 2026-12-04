<script setup>
import MembershipWorkspaceNav from '../components/MembershipWorkspaceNav.vue'
import {useRoute,useRouter} from 'vue-router'
import {ref,computed,onMounted,watch,nextTick} from 'vue'
import {ChevronLeft,ChevronRight,CalendarDays,X,Check,RefreshCw} from 'lucide-vue-next'
import {apiFetch} from '../lib/api.js'
import {firstError} from '../lib/subscriptions.js'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import {localDate} from '../lib/memberSuite.js'
import '../styles/membershipSuite.css'
const route=useRoute(), router=useRouter()
const {can}=useCurrentUser(),manage=computed(()=>can(CAP.MANAGE_SUBSCRIPTIONS))
const start=ref(localDate()),mode=ref('day'),program=ref(''),programs=ref([]),sessions=ref([]),loading=ref(true),busy=ref(false),error=ref(''),roster=ref(null),reason=ref(''),changing=ref(false)
const dateLabel=d=>new Date(d+'T12:00:00').toLocaleDateString(undefined,{weekday:'long',day:'numeric',month:'short'})
function shiftDate(d,n){const x=new Date(d+'T12:00:00');x.setDate(x.getDate()+n);return `${x.getFullYear()}-${String(x.getMonth()+1).padStart(2,'0')}-${String(x.getDate()).padStart(2,'0')}`}
const days=computed(()=>Array.from({length:mode.value==='week'?7:1},(_,i)=>shiftDate(start.value,i)))
let seq=0
async function load(){const request=++seq;loading.value=true;error.value='';try{const r=await apiFetch('/admin/membership-calendar',{query:{from:start.value,to:days.value.at(-1),program_id:program.value||undefined}});if(!r.success)throw Error(firstError(r));if(request===seq)sessions.value=r.data.sessions}catch(e){if(request===seq)error.value=e.message}finally{if(request===seq)loading.value=false}}
onMounted(async()=>{
  const r=await apiFetch('/admin/membership-suite')
  if(r.success) programs.value=r.data.programs
})
let rosterRequest=0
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
  if(busy.value)return
  ++rosterRequest; roster.value=null
  if(route.query.class) {
    const query={...route.query}; delete query.class; delete query.member
    router.replace({query})
  }
}
watch(()=>[route.query.date,route.query.program,route.query.class,route.query.member],async ([date,listing,id])=>{
  ++rosterRequest; roster.value=null
  if(/^\d{4}-\d{2}-\d{2}$/.test(date || '')) start.value=date
  program.value=/^\d+$/.test(listing || '')?String(listing):''
  const request=seq+1
  await load()
  if(request!==seq || error.value || !id)return
  const c=sessions.value.find(item=>String(item.id)===String(id) && item.held_on===date)
  if(c)await open(c)
  else error.value='This class is unavailable on the selected date.'
},{immediate:true})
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
async function changeClass(){if(busy.value)return;busy.value=true;error.value='';try{const c=roster.value;const r=await apiFetch(`/admin/membership-classes/${c.class.id}/${c.held_on}/state`,{method:'POST',body:{cancelled:!c.cancelled,reason:reason.value}});if(!r.success)throw Error(firstError(r));await open({id:c.class.id,held_on:c.held_on});await load()}catch(e){error.value=e.message}finally{busy.value=false}}
function move(n){start.value=shiftDate(start.value,n*(mode.value==='week'?7:1));load()}
const attendanceLabels={present:'Present',absent:'Absent',excused:'Excused',cancelled:'Cancelled by member'}
</script>
<template>
  <div class="page mc-page"><header class="mc-heading"><div><h1>Membership class calendar</h1><p>Run today's classes. See who is attending and which fees need collecting.</p></div></header>
    <MembershipWorkspaceNav/>
    <section class="mc-toolbar"><div class="mc-date"><button class="btn btn-secondary btn-icon" aria-label="Previous period" @click="move(-1)"><ChevronLeft :size="18"/></button><label>Date<input v-model="start" type="date" @change="load"/></label><button class="btn btn-secondary btn-icon" aria-label="Next period" @click="move(1)"><ChevronRight :size="18"/></button><button class="btn btn-secondary" @click="start=localDate();load()">Today</button></div><label>Membership<select v-model="program" @change="load"><option value="">All memberships</option><option v-for="p in programs" :key="p.id" :value="p.id">{{p.name}} · {{p.venue_name}}</option></select></label><label>View<select v-model="mode" @change="load"><option value="day">Day</option><option value="week">7 days</option></select></label><button class="btn btn-secondary btn-icon" aria-label="Refresh calendar" :disabled="loading" @click="load"><RefreshCw :size="16"/></button></section>
    <p v-if="error&&!roster" class="ms-error" role="alert">{{error}}</p><p v-if="loading" class="ms-empty">Loading classes…</p><template v-else><section v-for="day in days" :key="day" class="mc-day"><header><h2>{{dateLabel(day)}}</h2><span>{{sessions.filter(c=>c.held_on===day&&!c.cancelled).length}} classes</span></header><div v-if="!sessions.some(c=>c.held_on===day)" class="mc-no-classes">No classes scheduled.</div><button v-for="c in sessions.filter(c=>c.held_on===day)" :key="c.id" class="mc-session" :class="{cancelled:c.cancelled}" @click="open(c)"><span class="mc-time">{{c.starts_at.slice(0,5)}}<small>{{c.ends_at.slice(0,5)}}</small></span><span class="mc-session-info"><strong>{{c.name}}</strong><span>{{c.program?.name}} · {{c.program?.venue?.name}}</span><small>{{c.coach||'No coach assigned'}} · {{c.timezone}}</small></span><span class="mc-session-action">{{c.cancelled?'Cancelled':'Open class register'}}<ChevronRight :size="18"/></span></button></section></template>
    <Teleport to="body"><div v-if="roster" class="ms-overlay" @click.self="closeRoster"><section class="ms-dialog mc-register" role="dialog" aria-modal="true" aria-labelledby="class-register-title" v-dialog="closeRoster"><header><div><h2 id="class-register-title">{{roster.class.name}}</h2><p>{{dateLabel(roster.held_on)}} · {{roster.class.starts_at.slice(0,5)}}–{{roster.class.ends_at.slice(0,5)}} {{roster.timezone}} · {{roster.class.program?.venue?.name}}</p></div><button class="btn btn-secondary btn-icon" aria-label="Close class register" :disabled="busy" @click="closeRoster"><X :size="18"/></button></header><div class="ms-body"><p v-if="error" class="ms-error" role="alert">{{error}}</p><div class="mc-roster-summary">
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
    </div><footer><button class="btn btn-secondary" :disabled="busy" @click="closeRoster">Close</button><button v-if="manage" class="btn btn-secondary" :disabled="busy||!roster.class.active" @click="changing=!changing;reason=''">{{roster.cancelled?'Restore class':'Cancel class'}}</button></footer></section></div></Teleport>
  </div>
</template>
<style scoped>
.mc-heading{display:flex;justify-content:space-between;gap:24px;align-items:center}.mc-heading p{color:var(--text-muted);font-size:14px;margin-top:8px}.mc-toolbar{display:flex;gap:16px;align-items:end;flex-wrap:wrap;background:var(--surface);border:1px solid var(--border);padding:20px;border-radius:12px}.mc-toolbar label{display:flex;flex-direction:column;gap:7px;font-size:12px}.mc-toolbar input,.mc-toolbar select,.mc-cancel input{background:var(--bg);color:var(--text);border:1px solid var(--border);border-radius:7px;padding:10px;font:inherit}.mc-date{display:flex;gap:8px;align-items:end}.mc-day{margin:28px 0}.mc-day>header{display:flex;align-items:center;gap:16px;padding-bottom:14px}.mc-day h2{font-size:18px;margin:0}.mc-day header span,.mc-no-classes{font-size:13px;color:var(--text-muted)}.mc-no-classes{padding:20px;border-top:1px solid var(--border)}.mc-session{display:flex;gap:22px;align-items:center;width:100%;text-align:left;background:var(--surface);color:var(--text);border:1px solid var(--border);border-left:4px solid #27b8a7;border-radius:10px;padding:20px;margin-bottom:10px;cursor:pointer;font:inherit}.mc-session:hover{border-color:var(--primary)}.mc-session.cancelled{border-left-color:var(--text-muted);opacity:.7}.mc-time{font-size:18px;font-weight:700;min-width:65px}.mc-time small{display:block;font-size:13px;font-weight:400;color:var(--text-muted);margin-top:5px}.mc-session-info{display:flex;flex-direction:column;gap:7px;flex:1}.mc-session-info>span,.mc-session-info>small{font-size:12px;color:var(--text-muted)}.mc-session-action{display:flex;align-items:center;gap:8px;font-size:12px;font-weight:600}.mc-register{width:810px}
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
.mc-cancel{border:1px solid var(--border);padding:20px;border-radius:8px;margin-top:24px}.mc-cancel label{display:flex;flex-direction:column;gap:8px;font-size:13px}.mc-cancel h3{font-size:16px}.mc-session:focus-visible{outline:2px solid var(--primary);outline-offset:3px}@media(max-width:700px){.mc-heading{flex-direction:column;align-items:start}.mc-session{gap:14px;flex-wrap:wrap}.mc-session-action{width:100%;justify-content:end}.mc-register .ms-body{padding:16px}.mc-roster-summary>div{padding:8px}.mc-choice{min-height:44px;flex:1 0 40%}.mc-person{flex-wrap:wrap}}
</style>
