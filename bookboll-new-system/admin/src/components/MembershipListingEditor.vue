<script setup>
import { computed, ref, watch, nextTick, onMounted } from 'vue'
import { ArrowLeft, Clock3, Globe, Plus, Store, Trash2, X } from 'lucide-vue-next'
import { MEMBERSHIP_CATEGORIES } from '../lib/membershipCategories.js'
import { SPORTS, subcategoriesFor } from '../lib/venueCategories.js'
import { approvedTypesFor, loadApprovedTypes } from '../lib/customTypes.js'
import { uploadImage } from '../lib/imageUpload.js'
import { createProgram, updateProgram, firstError } from '../lib/subscriptions.js'
import { ageGroups, audiences, editMembership, membershipPayload, planIntervals, stepIssue, steps, venueCurrency, weekdays } from '../lib/membershipPlanEditor.js'

const props = defineProps({ program: Object, venues: Array, cities: Array, countries: Array })
const emit = defineEmits(['close','saved'])
const form = ref(editMembership(props.program))
const terms = computed(() => form.value.listing_details)
const venue = computed(() => props.venues.find(v => String(v.id) === form.value.location_id))
const currency = computed(() => venueCurrency(venue.value, props.countries, props.cities))
const timezone = computed(() => venue.value?.timezone_override || '')
const progress = ref(null), active = ref(0), heading = ref(null), busy = ref(false), discard = ref(false), error = ref('')
const initial = JSON.stringify(form.value)
const step = computed(() => steps[active.value])
const automatic = computed(() => terms.value.billing_mode === 'automatic')
const recurring = computed(() => ['weekly','monthly','yearly'].includes(form.value.billing_interval))
const trialUnit = ref(terms.value.trial_months ? 'months' : terms.value.trial_days && terms.value.trial_days % 7 === 0 ? 'weeks' : 'days')
const trialLength = computed({
  get: () => trialUnit.value === 'months' ? terms.value.trial_months : terms.value.trial_days ? terms.value.trial_days / (trialUnit.value === 'weeks' ? 7 : 1) : '',
  set(value) {
    terms.value.trial_months = trialUnit.value === 'months' && value ? Number(value) : null
    terms.value.trial_days = trialUnit.value !== 'months' && value ? Number(value) * (trialUnit.value === 'weeks' ? 7 : 1) : null
  },
})
const limitedVisits = ref(Boolean(terms.value.session_count) || form.value.billing_interval === 'session')
const hasCommitment = ref(Boolean(terms.value.commitment_months))
const includeSchedule = ref(terms.value.schedule.length > 0)
const initialChoices = [limitedVisits.value, hasCommitment.value, includeSchedule.value].join()
const trialMaximum = computed(() => ({days:90,weeks:12,months:3})[trialUnit.value])
const sports = computed(() => [...new Set([...SPORTS, ...subcategoriesFor('sports'), ...approvedTypesFor('venue').filter(t=>t.category==='sports').map(t=>t.name), ...approvedTypesFor('program').map(t=>t.name), props.program.sport_category].filter(Boolean))].sort((a,b)=>a.localeCompare(b)))
const knownAgeOptions = computed(() => [...new Set([...ageGroups, props.program.listing_details?.age_group].filter(Boolean))])
const intervalLabel = computed(() => planIntervals[form.value.billing_interval]?.toLowerCase() || form.value.billing_interval)
const priceLabel = computed(() => form.value.billing_interval === 'session' ? 'Session pack price' : 'Price per '+intervalLabel.value)
const firstCharge = computed(() => terms.value.promotion==='offer' ? terms.value.offer_price : form.value.monthly_price)
const trialLabel = computed(() => trialLength.value + ' ' + (Number(trialLength.value)===1 ? trialUnit.value.slice(0,-1) : trialUnit.value))
const visitAllowed = computed(() => !automatic.value && (form.value.billing_interval==='session' || Boolean(terms.value.duration_unit) || Boolean(props.program.listing_details?.session_count)))
const billingHint = computed(() => {
  if (automatic.value) return 'Stripe charges the saved payment method each ' + intervalLabel.value + '.'
  if (recurring.value) return 'The customer pays each new period from My memberships.'
  return 'The customer makes one payment for this membership.'
})
const publishedIn = computed(() => [form.value.show_on_marketplace && 'Bookboll marketplace',form.value.show_on_provider_site && 'your business website'].filter(Boolean).join(' and ') || 'Private member register only')
const cancellationText = computed(() => automatic.value || terms.value.cancel_mode==='period_end' ? 'Access continues through the paid period.' : 'Access ends immediately.')
const rawTrial = computed(() => terms.value.trial_policy==='auto_charge' && automatic.value)
function amount(value) {
  if (!currency.value || value == null || value === '') return 'Set price'
  return new Intl.NumberFormat(undefined,{style:'currency',currency:currency.value,currencyDisplay:'code'}).format(Number(value))
}
onMounted(loadApprovedTypes)
watch(() => form.value.billing_interval, value => {
  if (!recurring.value) terms.value.billing_mode = 'manual'
  if (value === 'weekly' && automatic.value && terms.value.promotion === 'offer') terms.value.offer_cycles = 1
  if (value === 'session') { limitedVisits.value=true; terms.value.session_count ||= 1 }
})
watch(() => [terms.value.promotion,automatic.value], ([promotion,auto]) => {
  if (promotion==='offer' && auto) terms.value.offer_cycles = form.value.billing_interval === 'weekly' ? 1 : terms.value.offer_cycles || 1
  if (promotion==='trial' && !trialLength.value) trialLength.value = trialUnit.value === 'days' ? 7 : 1
})
function setTrialUnit(event) {
  const count = Number(trialLength.value) || 1
  trialUnit.value = event.target.value
  trialLength.value = Math.min(Math.max(1,Math.round(count)),trialMaximum.value)
}
function payload(draft) {
  const result = membershipPayload(form.value,currency.value,draft)
  if (!visitAllowed.value || !limitedVisits.value) result.listing_details.session_count=null
  if (!hasCommitment.value) result.listing_details.commitment_months=null
  if (!includeSchedule.value) result.listing_details.schedule=[]
  return result
}
function go(index) {
  active.value=index; error.value=''; discard.value=false
  nextTick(()=>{ if(heading.value){heading.value.closest('.me-body').scrollTop=0;heading.value.focus({preventScroll:true})} if(progress.value && progress.value.scrollWidth>progress.value.clientWidth) progress.value.querySelector('[aria-current=step]')?.scrollIntoView({block:'nearest',inline:'nearest'}) })
}
function next() {
  const issue=stepIssue(step.value.id,payload(false),currency.value)
  if (issue) { error.value=issue; return }
  if (active.value < steps.length-1) go(active.value+1)
  else save(false)
}
function close() {
  if (busy.value) return
  if (initial===JSON.stringify(form.value) && initialChoices===[limitedVisits.value,hasCommitment.value,includeSchedule.value].join()) emit('close')
  else discard.value=true
}
function addSession() {
  const used=new Set(terms.value.schedule.map(s=>s.weekday))
  const day=weekdays.findIndex((_,index)=>!used.has(index+1))
  terms.value.schedule.push({weekday:day<0?1:day+1,start_time:'09:00',end_time:'10:00'})
}
function setSchedule(enabled) {
  includeSchedule.value=enabled
  if (enabled && !terms.value.schedule.length) addSession()
}
async function upload(event) {
  const file=event.target.files?.[0]
  if (!file) return
  busy.value=true; error.value=''
  try {
    const result=await uploadImage(file,'memberships')
    if (result.error) throw Error(result.error)
    form.value.photo_url=result.url; form.value.images=[result.url,...form.value.images.filter(x=>x!==result.url)].slice(0,12)
  } catch(e) { error.value=e.message } finally { busy.value=false }
}
async function save(draft) {
  if (busy.value) return
  const body=payload(draft)
  if (!draft) {
    for(const [index,item] of steps.entries()) {
      const issue=stepIssue(item.id,body,currency.value)
      if(issue){go(index);error.value=issue;return}
    }
  }
  if (!form.value.name.trim()) {go(0);error.value='Enter a membership name to save this listing.';return}
  busy.value=true;error.value=''
  try {
    const result=form.value.id ? await updateProgram(form.value.id,body) : await createProgram(body)
    if (!result.success) throw Error(firstError(result))
    emit('saved',draft)
  } catch(e) {error.value=e.message} finally {busy.value=false}
}
</script>
<template>
  <Teleport to="body">
    <div class="me-overlay" @click.self="close">
      <section v-dialog="close" class="me-dialog" role="dialog" aria-modal="true" aria-labelledby="membership-editor-title">
        <header class="me-title"><div><h2 id="membership-editor-title">{{ form.id ? 'Edit membership listing' : 'New membership listing' }}</h2><p v-if="venue">{{ venue.name }}</p></div><button class="btn btn-secondary btn-icon" type="button" aria-label="Close editor" @click="close"><X :size="17"/></button></header>
        <div class="me-shell">
          <nav ref="progress" aria-label="Membership setup steps" class="me-steps">
            <button v-for="(item,index) in steps" :key="item.id" type="button" :aria-current="active===index ? 'step' : undefined" :class="{current:active===index}" @click="go(index)">
              <span class="me-number">{{ index+1 }}</span><span><b>{{ item.title }}</b><small>{{ item.hint }}</small></span>
            </button>
          </nav>
          <form id="membership-form" class="me-body" novalidate @submit.prevent="next">
            <h3 ref="heading" tabindex="-1">{{ step.title }}</h3>
            <div v-if="step.id==='details'" class="me-fields">
              <label>Membership name<input v-model.trim="form.name" required maxlength="150" placeholder="e.g. Junior tennis academy"/></label>
              <label>Venue<select aria-label="Venue" v-model="form.location_id" required><option value="">Choose a venue</option><option v-for="v in venues" :value="String(v.id)" :key="v.id">{{ v.name }}</option></select></label>
              <label>Sport or activity<select aria-label="Sport or activity" v-model="form.sport_category" required><option value="">Choose a sport or activity</option><option v-for="sport in sports" :key="sport">{{ sport }}</option></select></label>
              <label>Category<select aria-label="Category" v-model="form.category"><option v-for="c in MEMBERSHIP_CATEGORIES" :key="c.key" :value="c.key">{{ c.label }}</option></select></label>
              <label class="wide">About this membership<textarea v-model.trim="form.description" rows="3" placeholder="What will members do or learn?"/></label>
              <label class="wide">Cover image<input type="file" accept="image/*" :disabled="busy" @change="upload"/><img v-if="/^https?:\/\//i.test(form.photo_url||'')" :src="form.photo_url" class="me-cover" alt="Membership cover"/></label>
            </div>
            <div v-else-if="step.id==='pricing'" class="me-fields">
              <label>Billing period<select aria-label="Billing period" v-model="form.billing_interval"><option v-if="!planIntervals[form.billing_interval]" :value="form.billing_interval">Current plan · {{ form.billing_interval }}</option><option v-for="(label,key) in planIntervals" :key="key" :value="key">{{ {Week:'Weekly',Month:'Monthly',Year:'Yearly',Session:'Session-based'}[label] }}</option></select></label>
              <label>{{ priceLabel }}<div class="me-money"><span>{{ currency || '—' }}</span><input :aria-label="priceLabel" v-model.number="form.monthly_price" type="number" min="0" step="any" required placeholder="0.00"/></div><small>{{ currency ? 'Currency set by '+venue.name+'.' : 'Set the venue location to price this membership.' }}</small></label>
              <fieldset v-if="recurring" class="wide me-choice"><legend>How customers pay each period</legend>
                <label :class="{chosen:!automatic}"><input v-model="terms.billing_mode" type="radio" value="manual"/><span><b>Customer pays each renewal</b><small>Members pay the next instalment from their account.</small></span></label>
                <label :class="{chosen:automatic}"><input v-model="terms.billing_mode" type="radio" value="automatic"/><span><b>Automatic card payments</b><small>Members authorise Stripe to charge their card each {{ intervalLabel }} at checkout.</small></span></label>
              </fieldset>
              <p class="wide me-note">Online payments carry a 10% Bookboll fee plus gateway fees. Your team can also record offline payments in the member register for a 4% fee.</p>
            </div>
            <div v-else-if="step.id==='access'" class="me-fields">
              <label>Membership format<select v-model="terms.type"><option value="ongoing">Ongoing access</option><option value="course">Course or academy term</option><option value="pack">Class or lesson pack</option><option value="camp">Camp or seasonal programme</option><option value="drop_in">Single session</option></select></label>
              <label>Who can join<select aria-label="Who can join" v-model="terms.audience_group"><option v-for="(label,key) in audiences" :value="key" :key="key">{{ label }}</option></select></label>
              <label>Age group<select aria-label="Age group" v-model="terms.age_group"><option v-for="age in knownAgeOptions" :key="age">{{age}}</option></select></label>
              <label>Skill level<select v-model="terms.level"><option :value="undefined">All levels</option><option v-if="terms.level && !['Beginner','Intermediate','Advanced'].includes(terms.level)">{{terms.level}}</option><option>Beginner</option><option>Intermediate</option><option>Advanced</option></select></label>
              <template v-if="!automatic">
                <label>Access duration<select v-model="terms.duration_unit"><option :value="null">Open-ended</option><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Calendar months</option></select></label>
                <label v-if="terms.duration_unit">Number of {{terms.duration_unit}}<input v-model.number="terms.duration_count" type="number" min="1" max="3650" step="1"/></label>
                <template v-if="visitAllowed"><label v-if="form.billing_interval!=='session'" class="wide me-toggle"><input v-model="limitedVisits" type="checkbox"/> Limit included visits</label><label v-if="limitedVisits">Included visits<input v-model.number="terms.session_count" type="number" min="1" max="10000" step="1"/><small>Attendance counts towards this allowance.</small></label></template>
              </template>
              <p v-else class="wide me-note">Access continues each paid {{ intervalLabel }} until the membership ends.</p>
              <label>Coach or instructor<input v-model.trim="form.coach_name" maxlength="150"/></label>
              <label class="wide">What’s included<textarea v-model.trim="terms.inclusions" rows="2" maxlength="2000"/></label>
              <label v-if="terms.access" class="wide">Access information<textarea v-model.trim="terms.access" rows="2" maxlength="2000"/></label>
              <label class="wide">What members need<textarea v-model.trim="terms.requirements" rows="2" maxlength="2000" placeholder="e.g. Equipment or experience"/></label>
            </div>
            <div v-else-if="step.id==='schedule'" class="me-fields">
              <label class="wide me-toggle"><input :checked="includeSchedule" type="checkbox" @change="setSchedule($event.target.checked)"/> Set weekly class times</label>
              <p v-if="!includeSchedule" class="wide me-help">Leave this off for memberships with flexible attendance.</p>
              <div v-else class="wide me-timetable"><p class="me-help"><Clock3 :size="15"/> {{ timezone || 'Bookboll calendar timezone' }}</p>
                <div v-for="(row,i) in terms.schedule" :key="i" class="me-session"><label>Weekday<select aria-label="Weekday" v-model.number="row.weekday"><option v-for="(day,d) in weekdays" :key="day" :value="d+1">{{day}}</option></select></label><label>From<input v-model="row.start_time" type="time"/></label><label>Until<input v-model="row.end_time" type="time"/></label><button type="button" class="btn btn-secondary btn-icon" :aria-label="'Remove class '+(i+1)" @click="terms.schedule.splice(i,1)"><Trash2 :size="16"/></button></div>
                <button type="button" class="btn btn-secondary" @click="addSession"><Plus :size="15"/> Add class time</button>
              </div>
              <label v-if="form.schedule_description" class="wide">Existing schedule notes<textarea v-model.trim="form.schedule_description" rows="2"/></label>
            </div>
            <div v-else-if="step.id==='offers'" class="me-fields">
              <label class="wide">Offer<select aria-label="Offer" v-model="terms.promotion"><option value="none">Standard price</option><option value="trial">Free trial</option><option value="offer">{{ automatic ? 'Introductory price' : 'Offer price' }}</option></select></label>
              <template v-if="terms.promotion==='trial'">
                <label>Trial length<input v-model.number="trialLength" type="number" min="1" :max="trialMaximum" step="1"/></label>
                <label>Trial unit<select aria-label="Trial unit" :value="trialUnit" @change="setTrialUnit"><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Calendar months</option></select></label>
                <label v-if="automatic" class="wide">When the trial ends<select aria-label="When the trial ends" v-model="terms.trial_policy"><option value="expires">End the trial and let the member choose a paid plan</option><option value="auto_charge">Charge the saved card and start the paid plan</option></select></label>
                <p class="wide me-note">{{ rawTrial ? 'Stripe collects a payment method and consent at signup. The first '+amount(form.monthly_price)+' charge is due after '+trialLabel+'.' : 'The trial ends with no charge. To continue, the member must sign up for a paid plan'+(automatic ? ' and authorise future card payments.' : '.') }}</p>
              </template>
              <template v-if="terms.promotion==='offer'">
                <label>{{form.billing_interval==='session'?'Offer price for the pack':'Offer price per '+intervalLabel}}<div class="me-money"><span>{{ currency || '—' }}</span><input v-model.number="terms.offer_price" type="number" min="0" step="any"/></div></label>
                <label v-if="automatic">Discounted payments<input v-model.number="terms.offer_cycles" type="number" min="1" :max="form.billing_interval==='weekly'?1:12" step="1" :readonly="form.billing_interval==='weekly'"/></label>
                <p class="wide me-note">{{ automatic ? 'After the introductory payments, Stripe charges '+amount(form.monthly_price)+' each '+intervalLabel+'.' : 'Customers who join during the offer keep this price for each period of this membership.' }}</p>
              </template>
              <template v-if="automatic && form.billing_interval==='monthly'"><label class="wide me-toggle"><input v-model="hasCommitment" type="checkbox" @change="hasCommitment && (terms.commitment_months ||= 1)"/> Require a minimum monthly commitment</label><label v-if="hasCommitment">Committed monthly payments<input v-model.number="terms.commitment_months" type="number" min="1" max="24" step="1"/></label><p v-if="hasCommitment" class="wide me-help">Members pay monthly. Cancellation takes effect after the commitment ends.</p></template>
              <template v-if="!automatic"><label>When a member cancels<select v-model="terms.cancel_mode"><option value="immediate">End access immediately</option><option value="period_end">Keep access through the paid period</option></select></label><label>Pauses<select v-model="terms.pause_mode"><option value="disabled">No member pauses</option><option value="allowed">Allow pause and resume</option></select></label></template>
              <p v-else class="wide me-note">Automatic memberships end at a paid-period boundary after any minimum commitment. Pauses are unavailable.</p>
            </div>
            <div v-else class="me-review">
              <div class="me-preview"><img v-if="/^https?:\/\//i.test(form.photo_url||'')" :src="form.photo_url" alt=""/><div><strong>{{ form.name || 'Untitled membership' }}</strong><p>{{ venue?.name || 'Choose a venue' }} · {{ form.sport_category || 'Choose a sport' }}</p><b>{{ amount(form.monthly_price) }} <small>{{form.billing_interval==='session'?'for the pack':'/ '+intervalLabel}}</small></b></div></div>
              <h4>Customer payment terms</h4>
              <dl><div><dt>Payment today</dt><dd>{{ terms.promotion==='trial'?'Free for '+trialLabel:amount(firstCharge) }}</dd></div>
                <div v-if="terms.promotion==='trial'"><dt>After the trial</dt><dd>{{ rawTrial ? 'Automatic first payment of '+amount(form.monthly_price) : 'No charge. A separate paid signup is required'+(automatic ? ', with consent to future card payments.' : '.') }}</dd></div>
                <div v-if="terms.promotion==='offer'"><dt>Offer</dt><dd>{{automatic?amount(terms.offer_price)+' for '+terms.offer_cycles+(Number(terms.offer_cycles)===1?' payment, then ':' payments, then ')+amount(form.monthly_price):amount(terms.offer_price)+(form.billing_interval==='session'?' for the pack':' per '+intervalLabel)}}</dd></div>
                <div><dt>Renewal</dt><dd>{{billingHint}}</dd></div><div v-if="automatic && hasCommitment && form.billing_interval==='monthly'"><dt>Minimum commitment</dt><dd>{{terms.commitment_months}} monthly payments</dd></div>
                <div><dt>Cancellation</dt><dd>{{cancellationText}}{{ automatic && hasCommitment && form.billing_interval==='monthly' ? ' The minimum commitment applies.' : '' }}</dd></div>
                <div><dt>Pauses</dt><dd>{{ !automatic && terms.pause_mode==='allowed' ? 'Members may pause and resume.' : 'Unavailable' }}</dd></div>
                <div><dt>Provider fees</dt><dd>10% plus gateway fees on online payments. 4% on collections recorded offline.</dd></div>
              </dl>
              <h4>Access & schedule</h4><dl><div><dt>Audience</dt><dd>{{audiences[terms.audience_group]}} · {{terms.age_group}}</dd></div><div><dt>Duration</dt><dd>{{!automatic && terms.duration_unit?terms.duration_count+' '+terms.duration_unit:'Open-ended'}}<span v-if="visitAllowed && limitedVisits"> · {{terms.session_count}} visits</span></dd></div><div><dt>Class times</dt><dd><template v-if="includeSchedule && terms.schedule.length"><span v-for="(s,i) in terms.schedule" :key="i" class="me-line">{{weekdays[s.weekday-1]}} {{s.start_time}}–{{s.end_time}}</span>{{timezone || 'Bookboll calendar timezone'}}</template><template v-else>Flexible attendance</template></dd></div></dl>
              <fieldset class="me-publish"><legend>Where customers can join</legend><label><input type="checkbox" v-model="form.show_on_marketplace"/><Globe :size="17"/> Bookboll marketplace</label><label><input type="checkbox" v-model="form.show_on_provider_site"/><Store :size="17"/> Your business website</label><small>{{ publishedIn }}. Marketplace listings go through approval.</small></fieldset>
            </div>
            <p v-if="error" class="me-error" role="alert">{{ error }}</p>
            <div v-if="discard" class="me-discard" role="alert"><b>Discard unsaved changes?</b><button class="btn btn-secondary" type="button" @click="discard=false">Keep editing</button><button class="btn btn-secondary" type="button" @click="emit('close')">Discard</button></div>
          </form>
        </div>
        <footer class="me-footer"><button class="btn btn-secondary" type="button" :disabled="busy" @click="save(true)">Save draft &amp; exit</button><div><button class="btn btn-secondary" v-if="active>0" type="button" :disabled="busy" @click="go(active-1)"><ArrowLeft :size="15"/> Back</button><button type="submit" form="membership-form" class="btn btn-primary" :disabled="busy">{{ busy ? 'Saving…' : step.id==='review' ? 'Save listing' : active===steps.length-2 ? 'Review listing' : 'Continue' }}</button></div></footer>
      </section>
    </div>
  </Teleport>
</template>
<style scoped>
.me-overlay { position:fixed; inset:0; z-index:1200; display:flex; justify-content:flex-end; background:#08132470; }
.me-dialog { width:min(1100px,100%); height:100dvh; display:flex; flex-direction:column; background:var(--surface); color:var(--text); box-shadow:-8px 0 40px #11182726; }
.me-title,.me-footer { display:flex; justify-content:space-between; align-items:center; gap:16px; padding:19px 24px; flex-shrink:0; }
.me-title { border-bottom:1px solid var(--border); }.me-title h2 { font-size:20px; margin:0; }.me-title p { margin:4px 0 0; color:var(--text-muted); font-size:13px; }
.me-shell { flex:1; min-height:0; display:grid; grid-template-columns:210px minmax(0,1fr); }
.me-steps { padding:20px 12px; display:flex; flex-direction:column; gap:5px; background:var(--surface); border-inline-end:1px solid var(--border); }
.me-steps button { display:flex; align-items:flex-start; gap:10px; padding:12px 10px; text-align:start; border:0; border-radius:7px; color:var(--text-muted); background:none; font:inherit; cursor:pointer; }
.me-steps button.current { background:var(--primary-soft,var(--bg)); color:var(--primary-ink,var(--primary)); }.me-steps button:hover { background:var(--bg); }
.me-number { flex-shrink:0; width:22px; height:22px; display:grid; place-items:center; border:1px solid var(--border); border-radius:50%; font-size:12px; font-weight:650; }.current .me-number { background:var(--primary); color:white; border-color:var(--primary); }
.me-steps b { display:block; font-size:13px; line-height:1.5; }.me-steps small { display:block; font-size:11px; line-height:1.5; }
.me-body { padding:26px clamp(16px,3vw,40px) 48px; margin:0; overflow-y:auto; color:var(--text); min-width:0; }
.me-body h3 { margin:0 0 24px; font-size:21px; letter-spacing:-.02em; }.me-body h3:focus { outline:none; }
.me-fields { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:20px; }.wide { grid-column:1/-1; }
.me-body label { min-width:0; display:grid; align-content:start; gap:7px; color:var(--text); font-size:13px; font-weight:600; }
.me-body input:not([type=checkbox]):not([type=radio]),.me-body select,.me-body textarea { width:100%; box-sizing:border-box; min-width:0; font-size:14px; }
.me-money { display:flex; align-items:center; border:1px solid var(--border); border-radius:7px; overflow:hidden; background:var(--surface); }.me-money:focus-within { outline:2px solid var(--primary); outline-offset:1px; }
.me-money span { padding-inline:10px; color:var(--text-muted); font-size:12px; }.me-body .me-money input { border:0; border-inline-start:1px solid var(--border); border-radius:0; outline:none; box-shadow:none; }
.me-body small,.me-help,.me-note { font-size:12px; line-height:1.6; color:var(--text-muted); font-weight:400; }.me-note,.me-help { margin:0; }.me-note { padding:12px 15px; border-inline-start:3px solid var(--primary); background:var(--bg); }
.me-cover { width:160px; aspect-ratio:16/10; object-fit:cover; border-radius:6px; }
.me-choice,.me-publish { margin:0; padding:0; border:0; }.me-choice legend,.me-publish legend { margin-bottom:9px; font-size:14px; font-weight:650; }
.me-choice label { display:flex; flex-direction:row; align-items:flex-start; gap:10px; padding:12px 14px; border:1px solid var(--border); border-radius:8px; margin-bottom:7px; cursor:pointer; }.me-choice small { display:block; margin-top:3px; }.me-choice .chosen { border-color:var(--primary); }
.me-body input[type=radio],.me-body input[type=checkbox] { flex:0 0 auto; width:16px; height:16px; margin:0; accent-color:var(--primary); }
.me-choice input[type=radio] { margin-top:2px; }.me-body .me-toggle,.me-publish label { display:flex; align-items:center; gap:9px; flex-direction:row; cursor:pointer; }
.me-timetable { display:grid; gap:14px; }.me-timetable .me-help { display:flex; align-items:center; gap:7px; }.me-timetable>.btn { justify-self:start; }
.me-session { display:grid; grid-template-columns:minmax(100px,1.4fr) repeat(2,minmax(80px,1fr)) auto; align-items:end; gap:10px; }.me-session button { min-height:38px; }
.me-preview { display:flex; align-items:center; gap:14px; border-bottom:1px solid var(--border); padding-bottom:20px; }.me-preview img { width:72px; height:72px; border-radius:8px; object-fit:cover; }.me-preview strong { font-size:18px; }.me-preview p { color:var(--text-muted); margin:4px 0 7px; font-size:13px; }
.me-review h4 { font-size:15px; margin:22px 0 8px; }.me-review dl { margin:0; }.me-review dl>div { display:grid; grid-template-columns:30% 1fr; gap:16px; padding:9px 0; border-bottom:1px solid var(--border); font-size:13px; line-height:1.6; }.me-review dt { color:var(--text-muted); }.me-review dd { margin:0; }.me-line { display:block; }
.me-publish { margin-top:22px; }.me-publish label { min-height:36px; }.me-publish small { display:block; margin-top:8px; }
.me-error { font-size:13px; color:var(--danger-ink,#ba3535); margin:16px 0 0; }.me-discard { position:sticky; bottom:0; background:var(--surface); border:1px solid var(--border); border-radius:8px; display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding:14px; margin-top:16px; }
.me-footer { border-top:1px solid var(--border); }.me-footer>div { display:flex; gap:10px; }.me-footer button { white-space:nowrap; }
@media(max-width:760px) {
 .me-shell { display:flex; flex-direction:column; }.me-steps { flex-direction:row; overflow:auto; padding:6px 10px; border:0; border-bottom:1px solid var(--border); }.me-steps button { flex-shrink:0; align-items:center; padding:7px; gap:5px; }.me-steps small { display:none; }.me-body { flex:1; }.me-title,.me-footer { padding:14px 16px; }
}
@media(max-width:540px) {
 .me-fields { grid-template-columns:minmax(0,1fr); gap:16px; }.me-body { padding:18px 16px 30px; }.me-body input:not([type=radio]):not([type=checkbox]),.me-body select,.me-body textarea { min-height:42px; font-size:16px; }.me-session { grid-template-columns:1fr 1fr auto; gap:7px; }.me-session>label:first-child { grid-column:1/-1; }.me-footer .btn { min-height:42px; padding-inline:9px; }
}
</style>
