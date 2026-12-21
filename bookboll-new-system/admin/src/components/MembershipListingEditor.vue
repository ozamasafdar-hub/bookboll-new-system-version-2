<script setup>
import { computed, ref, watch, nextTick, onMounted } from 'vue'
import { ArrowLeft, MapPin, Save, Search, Clock3, Globe, Pencil, Plus, Store, Trash2, X } from 'lucide-vue-next'
import { askConfirm } from '../lib/confirm.js'
import { MEMBERSHIP_CATEGORIES } from '../lib/membershipCategories.js'
import { SPORTS, subcategoriesFor } from '../lib/venueCategories.js'
import { addPendingType, approvedTypesFor, loadApprovedTypes } from '../lib/customTypes.js'
import PickerSelect from './PickerSelect.vue'
import LocationModal from './LocationModal.vue'
import IconSelect from './IconSelect.vue'
import { BadgePercent, Banknote, BookOpen, CalendarCheck, CalendarDays, CalendarX, CreditCard, Dumbbell, Gift, GraduationCap, Heart, Layers, ListChecks, Mountain, Package, Palette, RefreshCw, Settings2, Shapes, Sprout, Star, Target, Tent, Ticket, Tickets, Trophy, Users, UserRound, Wallet } from 'lucide-vue-next'
import MembershipPhotos from './MembershipPhotos.vue'
import MembershipDatedSchedule from './MembershipDatedSchedule.vue'
import { calendarDateLabel, chronologicalSessions, datedFormats, finalInstalmentDate, termDateLabel } from '../lib/membershipSchedule.js'
import MembershipCoachesEditor from './MembershipCoachesEditor.vue'
import MembershipCoachProfiles from '../../../shared/MembershipCoachProfiles.vue'
import { useListingPaymentPermission } from '../lib/listingPaymentPermission.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { pendingListingContent } from '../lib/approvalState.js'
import SetupListingBar from './SetupListingBar.vue'
import SetupListingScene from './SetupListingScene.vue'
import { setupAvailability } from '../lib/providerSetup.js'
import { membershipFeeRows, membershipFeePayload } from '../lib/membershipFees.js'
import { createProgram, updateProgram, firstError } from '../lib/subscriptions.js'
import { ageGroups, audiences, captureMembershipTerms, changeMembershipFormat, currencyDigits, currentMembershipFormat, editMembership, isDatedCourse, membershipFormats, membershipPayload, percentagePrice, planIntervals, prepaidFormats, stepIssue, steps, venueCurrency, weekdays } from '../lib/membershipPlanEditor.js'

const props = defineProps({ guided:Boolean, program: Object, venues: Array, cities: Array, countries: Array, canManageFees: Boolean })
const emit = defineEmits(['close','saved','venue-created'])
const createVenueOpen = ref(false), addedVenues = ref([])
const availableVenues = computed(() => [...props.venues, ...addedVenues.value.filter(v => !props.venues.some(existing => String(existing.id) === String(v.id)))])
function venueCreated(value) {
  createVenueOpen.value = false
  if (!value?.id) return
  addedVenues.value.push(value)
  form.value.location_id = String(value.id)
  emit('venue-created', value)
}
const calendarColours = ['#10b981','#2563eb','#0891b2','#7c3aed','#d97706','#dc2626','#db2777','#475569']
const { isProviderScoped } = useCurrentUser()
const editingPublished = Boolean(props.program.id && !props.program.is_draft)
const resumeUpdate = Boolean((props.guided || isProviderScoped.value) && pendingListingContent(props.program))
const form = ref(editMembership(props.program, resumeUpdate))
const terms = computed(() => form.value.listing_details)
const format = ref(currentMembershipFormat(form.value))
const originalFormat = format.value
const prepaid = computed(() => prepaidFormats.includes(format.value))
const visitPass = computed(() => ['pack','drop_in'].includes(format.value))
const fixedDates = computed(() => terms.value.access_window === 'fixed')
const cohort = computed(() => isDatedCourse(terms.value))
const datedClasses = computed(() => chronologicalSessions(terms.value.dated_sessions))
const datedCourse = computed(() => ['course','camp'].includes(format.value) && form.value.billing_interval==='term' && (fixedDates.value || Boolean(terms.value.duration_unit)))
const formatLabel = computed(() => membershipFormats[format.value]?.label || 'Existing custom arrangement')
const formatPending = ref('')
const formatCache = new Map()
const discountMethod = ref(terms.value.offer_percent != null ? 'percent' : 'amount')
let percentDraft = terms.value.offer_percent ?? ''
const venue = computed(() => availableVenues.value.find(v => String(v.id) === form.value.location_id))
const feeRows = computed(() => membershipFeeRows(form.value, venue.value))
const feeSummary = computed(() => feeRows.value.map(row => `${row.label} ${row.effective == null ? '—' : row.effective + '%'}`).join(' · '))
const invalidFee = computed(() => props.canManageFees && feeRows.value.some(({ field }) => {
  const value = form.value[field]
  return value != null && value !== '' && (!Number.isFinite(Number(value)) || Number(value) < 0 || Number(value) > 100 || Number(Number(value).toFixed(2)) !== Number(value))
}))
const currency = computed(() => venueCurrency(venue.value, props.countries, props.cities))
const timezone = computed(() => venue.value?.timezone_override || '')
const progress = ref(null), active = ref(0), heading = ref(null), saving = ref(false), discard = ref(false), error = ref('')
const uploads = ref(0)
const busy = computed(() => saving.value || uploads.value > 0)
function photoBusy(started) { uploads.value += started ? 1 : -1 }
const initial = JSON.stringify(form.value)
const step = computed(() => steps[active.value])
const automatic = computed(() => terms.value.billing_mode === 'automatic')
const recurring = computed(() => ['weekly','monthly','yearly'].includes(form.value.billing_interval))
const supportsPackage = computed(() => automatic.value && form.value.billing_interval === 'monthly')
const isPackage = computed(() => terms.value.promotion === 'package')
const termPackage = computed(() => cohort.value && isPackage.value)
const termPayment = computed(() => termPackage.value ? terms.value.package_payments : 'upfront')
const projectedFinalPayment = computed(() => termPackage.value && terms.value.term_ends_on && venue.value
  ? finalInstalmentDate(new Date(), Number(terms.value.package_months), timezone.value || 'Asia/Qatar') : '')
const monthlyOption = computed(() => ['monthly','both'].includes(terms.value.package_payments))
const upfrontOption = computed(() => ['upfront','both'].includes(terms.value.package_payments))
const standardTotal = computed(() => Number(form.value.monthly_price || 0) * (termPackage.value ? 1 : Number(terms.value.package_months || 0)))
const monthlyTotal = computed(() => Math.round(Number(terms.value.package_monthly_price || 0)*100) * Number(terms.value.package_months || 0) / 100)
const packageCancellation = computed(() => {
  if (termPackage.value) {
    if (!monthlyOption.value) return 'Prepaid access continues through the last programme date. Refunds are handled separately.'
    return terms.value.package_cancel==='term_end'
      ? 'The member commits to all instalments. Cancelling early leaves the remaining payments due. Access ends on the last programme date.'
      : 'Members can stop future instalments. Access ends after their paid month or on the last programme date, whichever comes first.'
  }
  if (!monthlyOption.value) return 'Prepaid access continues until the package ends. Refund requests are handled separately.'
  return terms.value.package_cancel === 'term_end'
    ? 'Monthly payments continue until the package ends, even if the member requests cancellation earlier.'
    : 'Members can stop future instalments. Access ends after the month they have paid for.'
})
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
const trialMaximum = computed(() => ({days:90,weeks:12,months:3})[trialUnit.value])
const newActivity = ref(null), activityAdded = ref('')
const catalogActivities = computed(() => [...SPORTS, ...subcategoriesFor('sports'), ...MEMBERSHIP_CATEGORIES.flatMap(c=>c.subcategories), ...approvedTypesFor('venue').filter(t=>t.category==='sports').map(t=>t.name), ...approvedTypesFor('program').map(t=>t.name)])
const sportOptions = computed(() => [...new Set([...catalogActivities.value,form.value.sport_category,activityAdded.value].filter(Boolean))].sort((a,b)=>a.localeCompare(b)).map(name=>({value:name,label:name})))
const canChooseOnline = useListingPaymentPermission(() => form.value.location_id, () => props.canManageFees)
const callToSubscribe = ref(!!props.program.call_to_subscribe)
const subscriptionPhone = ref(props.program.contact_phone || '')
const currentChoices = () => JSON.stringify([limitedVisits.value, hasCommitment.value, includeSchedule.value, callToSubscribe.value, subscriptionPhone.value])
const initialChoices = currentChoices()
watch(() => form.value.location_id, () => { subscriptionPhone.value = venue.value?.phone || '' })
const venueOptions = computed(() => availableVenues.value.map(v=>({value:String(v.id), label:v.name})))
const knownAgeOptions = computed(() => [...new Set([...ageGroups, terms.value.age_group].filter(Boolean))])
const formatIcons = {ongoing:RefreshCw,time_pass:CalendarDays,drop_in:Ticket,pack:Tickets,course:GraduationCap,camp:Tent,fixed_package:Package}
const formatOptions = [
  ...(originalFormat === 'custom' ? [{value:'custom',label:'Existing custom arrangement',icon:Settings2}] : []),
  ...Object.entries(membershipFormats).map(([value,item]) => ({value,label:item.label,icon:formatIcons[value]})),
]
const categoryIcons = {fitness:Dumbbell,wellness:Heart,arts:Palette,education:BookOpen,community:Users,club:Trophy,camp:Tent,coaching:Target,other:Shapes,gym:Dumbbell,class:Users,academy:GraduationCap}
const categoryOptions = MEMBERSHIP_CATEGORIES.map(c => ({value:c.key,label:c.label,icon:categoryIcons[c.key] || Shapes}))
if (form.value.category && !categoryOptions.some(o => o.value === form.value.category)) categoryOptions.push({value:form.value.category,label:form.value.category,icon:Shapes})
const pricingOptions = computed(() => [
  {value:'none',label:'Standard price',icon:Banknote},
  ...(!fixedDates.value && (!prepaid.value || terms.value.promotion === 'trial') ? [{value:'trial',label:'Free trial',icon:Gift}] : []),
  {value:'offer',label:recurring.value && automatic.value ? 'Introductory price' : 'Discounted price',icon:BadgePercent},
])
const packageOptions = [
  {value:'both',label:'Monthly instalments or upfront',icon:Wallet},
  {value:'monthly',label:'Monthly instalments only',icon:CalendarDays},
  {value:'upfront',label:'Upfront only',icon:CreditCard},
]
const termPaymentOptions = [
  {value:'upfront',label:'Pay once for the full term',icon:Banknote},
  {value:'monthly',label:'Monthly instalments',icon:CalendarDays},
  {value:'both',label:'Customer chooses upfront or monthly',icon:Wallet},
]
const packageCancellationOptions = [
  {value:'term_end',label:'Require all monthly payments through the term',icon:ListChecks},
  {value:'period_end',label:'Allow cancellation after any paid month',icon:CalendarX},
]
const audienceOptions = Object.entries(audiences).map(([value,label]) => ({value,label,icon:value.includes('mixed') || value==='everyone' ? Users : UserRound}))
const ageOptions = computed(() => knownAgeOptions.value.map(value => ({value,label:value,icon:CalendarCheck})))
const skillIcons = {'All levels':Layers,Beginner:Sprout,Intermediate:Mountain,Advanced:Star}
const skillOptions = [...new Set([...Object.keys(skillIcons), terms.value.level].filter(Boolean))].map(value => ({value,label:value,icon:skillIcons[value] || Star}))
const intervalLabel = computed(() => planIntervals[form.value.billing_interval]?.toLowerCase() || form.value.billing_interval)
const priceUnit = computed(() => recurring.value ? 'per '+intervalLabel.value : format.value==='time_pass' ? 'for the pass' : format.value==='drop_in' ? 'for one visit' : form.value.billing_interval==='session' ? 'for the pack' : 'for the full term')
const priceLabel = computed(() => {
  if (termPackage.value) return 'Regular full-term price'
  if (isPackage.value) return 'Standard monthly price'
  if (terms.value.promotion==='offer') return 'Regular price '+priceUnit.value
  const base = recurring.value ? 'Price '+priceUnit.value : format.value==='time_pass' ? 'Pass price' : format.value==='drop_in' ? 'Single visit price' : form.value.billing_interval==='session' ? 'Session pack price' : 'Full term price'
  return terms.value.promotion==='trial' ? base+' after trial' : base
})
const offerPriceLabel = computed(() => (automatic.value && recurring.value ? 'Introductory price ' : 'Offer price ')+priceUnit.value)
const offerPrice = computed(() => discountMethod.value==='percent' ? percentagePrice(form.value.monthly_price,terms.value.offer_percent,currency.value) : terms.value.offer_price)
const firstCharge = computed(() => terms.value.promotion==='offer' ? offerPrice.value : form.value.monthly_price)
const trialLabel = computed(() => trialLength.value + ' ' + (Number(trialLength.value)===1 ? trialUnit.value.slice(0,-1) : trialUnit.value))
const visitAllowed = computed(() => !automatic.value && (form.value.billing_interval==='session' || Boolean(terms.value.duration_unit) || fixedDates.value || Boolean(terms.value.session_count)))
const billingHint = computed(() => {
  if (automatic.value) return 'Stripe charges the saved payment method each ' + intervalLabel.value + '.'
  if (recurring.value) return 'The customer pays each new period from My memberships.'
  return 'The customer makes one payment for this membership.'
})
const publishedIn = computed(() => [form.value.show_on_marketplace && 'Bookboll marketplace',form.value.show_on_provider_site && 'your business website'].filter(Boolean).join(' and ') || 'Private member register only')
const prepaidWindow = computed(()=>{
  const t=terms.value
  if (fixedDates.value) return termDateLabel(t)
  const length=t.duration_count && t.duration_unit ? t.duration_count+' '+(Number(t.duration_count)===1?t.duration_unit.slice(0,-1):t.duration_unit) : ''
  if(format.value==='time_pass' || datedCourse.value) return length ? 'Access lasts '+length+' from the start date.' : 'Set the duration for this pass.'
  const visits=Number(t.session_count)
  return (visits===1?'One visit':visits+' visits')+(length?' to use within '+length+' of the start date.':' with no calendar expiry.')
})
const cancellationText = computed(() => {
  if(prepaid.value) {
    if(terms.value.cancel_mode==='immediate') return 'Cancellation ends access immediately.'+(visitPass.value?' Unused visits are forfeited.':'')
    if(visitPass.value) return 'Members can use remaining visits'+(terms.value.duration_unit?' until the pass expires.':'.')
    return 'Members retain access until the pass expires.'
  }
  return automatic.value || terms.value.cancel_mode==='period_end' ? 'Access continues through the paid period.' : 'Access ends immediately.'
})
const eligibleForAutoTrial = computed(() => automatic.value && recurring.value)
const chargesAfterTrial = computed(() => eligibleForAutoTrial.value && terms.value.trial_policy === 'auto_charge')
const trialPayment = computed(() => amount(form.value.monthly_price)+' per '+intervalLabel.value)
const trialOutcome = computed(() => {
  if (chargesAfterTrial.value) return 'Unless the member cancels before the trial ends, Stripe automatically charges their saved card '+amount(form.value.monthly_price)+' at the end of the trial, then '+trialPayment.value+'.'
  if (eligibleForAutoTrial.value) return 'Access ends without a charge. The member must sign up again and authorise '+trialPayment.value+' to continue.'
  if (recurring.value) return 'Access ends without a charge. To continue, the member chooses a paid plan at '+trialPayment.value+' and pays each renewal from their account.'
  return 'Access ends without a charge. The member may buy the plan separately for '+amount(form.value.monthly_price)+'.'
})
const paidCommitment = computed(() => {
  if (!supportsPackage.value || !hasCommitment.value || !(Number(terms.value.commitment_months)>0)) return ''
  const months=Number(terms.value.commitment_months)
  return months+' monthly '+(months===1?'payment':'payments')+' of '+amount(form.value.monthly_price)+' · '+amount(months*Number(form.value.monthly_price))+' total. The commitment starts with the first paid month.'
})
function amount(value) {
  if (!currency.value || value == null || value === '') return 'Set price'
  const digits=currencyDigits(currency.value)
  return new Intl.NumberFormat(undefined,{style:'currency',currency:currency.value,currencyDisplay:'code',minimumFractionDigits:digits,maximumFractionDigits:digits}).format(Number(value))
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
  if (promotion==='package') {
    terms.value.package_months ??= 3
    terms.value.package_payments ??= 'both'
    terms.value.package_cancel ??= 'term_end'
  }
})
// Keep a yearly or session-pack price from becoming a monthly rate when switching plan types.
const intervalPrices = new Map()
let recurringMethod = terms.value.billing_mode
function setInterval(interval) {
  const previous = form.value.billing_interval
  if (previous === interval) return
  if (recurring.value) recurringMethod = terms.value.billing_mode
  intervalPrices.set(previous, { regular: form.value.monthly_price, offer: terms.value.offer_price, percent:terms.value.offer_percent, method:discountMethod.value, cycles: terms.value.offer_cycles })
  const saved = intervalPrices.get(interval)
  form.value.billing_interval = interval
  form.value.monthly_price = saved?.regular ?? ''
  terms.value.offer_price = saved?.offer ?? null
  terms.value.offer_percent = saved?.percent ?? null
  discountMethod.value = saved?.method || 'amount'
  percentDraft = saved?.percent ?? ''
  terms.value.offer_cycles = interval==='weekly' ? 1 : saved?.cycles ?? 1
  terms.value.billing_mode = recurring.value ? recurringMethod : 'manual'
  error.value = ''
}
function requestFormat(value) {
  if (!value || value===format.value) return
  if (format.value && (form.value.monthly_price>0 || format.value===originalFormat && props.program.id)) {
    formatPending.value=value
    return
  }
  applyFormat(value)
}
function applyFormat(value) {
  const old=format.value
  if(old) formatCache.set(old,{state:captureMembershipTerms(form.value), discounts:discountMethod.value, percent:percentDraft, prices:new Map(intervalPrices),trialUnit:trialUnit.value,limitedVisits:limitedVisits.value,commitment:hasCommitment.value})
  const saved=formatCache.get(value)
  changeMembershipFormat(form.value,value,saved?.state)
  format.value=value
  formatPending.value=''
  intervalPrices.clear()
  for (const [k,v] of saved?.prices || []) intervalPrices.set(k,v)
  recurringMethod = terms.value.billing_mode
  discountMethod.value=saved?.discounts || (terms.value.offer_percent!=null?'percent':'amount')
  percentDraft=saved?.percent ?? ''
  limitedVisits.value=saved?.limitedVisits ?? Boolean(terms.value.session_count)
  hasCommitment.value=saved?.commitment ?? Boolean(terms.value.commitment_months)
  trialUnit.value=saved?.trialUnit || 'days'
  error.value=''
}
function setAccessWindow(value) {
  if (value==='rolling' && termPackage.value) setTermPayment('upfront')
  if (value === 'fixed') {
    if (['course','camp','time_pass'].includes(format.value)) setInterval('term')
    if (terms.value.promotion === 'trial') terms.value.promotion='none'
  } else if (format.value==='time_pass' && !terms.value.duration_unit) {
    terms.value.duration_unit='days'
    terms.value.duration_count=1
  }
  terms.value.access_window=value
}
// Changing how a cohort is collected keeps its calendar dates and remembers any
// one-off offer while the provider compares instalment options.
const oneTimeOffers=new Map()
function setTermPayment(option) {
  const t=terms.value
  if (option==='upfront') {
    const previous=oneTimeOffers.get(format.value)
    if (previous) {
      Object.assign(t,previous.terms)
      discountMethod.value=previous.method
    } else if (t.package_upfront_price>0 && Number(t.package_upfront_price)<Number(form.value.monthly_price)) {
      Object.assign(t,{promotion:'offer',offer_price:t.package_upfront_price,offer_percent:null})
      discountMethod.value='amount'
    } else {
      t.promotion='none'
      if (Number(t.package_upfront_price)>Number(form.value.monthly_price)) form.value.monthly_price=t.package_upfront_price
    }
    return
  }
  if (!termPackage.value) {
    const keys=['promotion','offer_price','offer_percent','pause_mode','cancel_mode']
    oneTimeOffers.set(format.value,{terms:Object.fromEntries(keys.map(k=>[k,t[k]])),method:discountMethod.value})
    if (t.package_upfront_price==null && firstCharge.value>0) t.package_upfront_price=firstCharge.value
  }
  Object.assign(t,{promotion:'package',package_payments:option,package_months:t.package_months??3,package_cancel:t.package_cancel??'term_end',pause_mode:'disabled',cancel_mode:'period_end'})
}
function setPromotion(value) {
  terms.value.promotion = value
  error.value = ''
}
function setDiscountMethod(value) {
  if (value==='amount') { percentDraft=terms.value.offer_percent; terms.value.offer_percent=null }
  else terms.value.offer_percent=percentDraft ?? ''
  discountMethod.value=value
}
function addActivity() {
  const name = String(newActivity.value || '').trim()
  if (!name) return
  const existing = sportOptions.value.find(option => option.value.toLowerCase() === name.toLowerCase())
  activityAdded.value = existing ? '' : name
  form.value.sport_category = existing?.value || name
  newActivity.value = null
}
function setPhotos(photos) { form.value.images=photos; form.value.photo_url=photos[0] || '' }
function setTrialUnit(event) {
  const count = Number(trialLength.value) || 1
  trialUnit.value = event.target.value
  trialLength.value = Math.min(Math.max(1,Math.round(count)),trialMaximum.value)
}
function payload(draft) {
  const result = membershipPayload(form.value,currency.value,draft)
  if (!visitAllowed.value || !limitedVisits.value) result.listing_details.session_count=null
  if (!hasCommitment.value) result.listing_details.commitment_months=null
  else if (!draft && supportsPackage.value && !isPackage.value && !terms.value.commitment_months) result.listing_details.commitment_months=0
  if (!includeSchedule.value) result.listing_details.schedule=[]
  if (canChooseOnline.value) {
    result.call_to_subscribe = callToSubscribe.value
    if (callToSubscribe.value) result.subscription_phone = subscriptionPhone.value || venue.value?.phone || ''
  }
  return membershipFeePayload(result, props.program, props.canManageFees)
}
function go(index) {
  if (busy.value) return
  if (index && (!format.value || formatPending.value)) {go(0);showIssue(formatPending.value?'Confirm the format change or keep the current format.':'Choose the membership format before setting up pricing.');return}
  active.value=index; error.value=''
  nextTick(()=>{ if(heading.value){heading.value.closest('.me-body').scrollTop=0;heading.value.focus({preventScroll:true})} if(progress.value && progress.value.scrollWidth>progress.value.clientWidth) progress.value.querySelector('[aria-current=step]')?.scrollIntoView({block:'nearest',inline:'nearest'}) })
}
const errorMessage = ref(null)
function showIssue(message) {
  error.value=message
  nextTick(()=>errorMessage.value?.focus())
}
function next() {
  if (props.guided && !setupAvailability(venue.value,props.cities).membership) {
    showIssue('Memberships are unavailable in this city. Choose another venue.')
    return
  }
  if (step.value.id === 'pricing' && invalidFee.value) { showIssue('Enter a fee from 0 to 100% with up to two decimal places.'); return }
  const issue=stepIssue(step.value.id,payload(false),currency.value)
  if (issue) { showIssue(issue); return }
  if (active.value < steps.length-1) go(active.value+1)
  else save(false)
}
async function close() {
  if (busy.value || discard.value) return
  if (initial===JSON.stringify(form.value) && initialChoices===currentChoices()) emit('close')
  else {
    discard.value=true
    try {
      if (await askConfirm({
        title:'Discard unsaved changes?',
        message:'Your changes to this membership listing will not be saved.',
        danger:true, confirmText:'Discard changes', cancelText:'Keep editing',
      })) emit('close')
    } finally { discard.value=false }
  }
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
async function save(draft) {
  if (busy.value || (draft && editingPublished)) return
  if (formatPending.value) {go(0);showIssue('Confirm the format change or keep the current format.');return}
  if (invalidFee.value) { go(steps.findIndex(item => item.id === 'pricing')); showIssue('Enter a fee from 0 to 100% with up to two decimal places.'); return }
  const body=payload(draft)
  if (!draft) {
    for(const [index,item] of steps.entries()) {
      const issue=stepIssue(item.id,body,currency.value)
      if(issue){go(index);showIssue(issue);return}
    }
  }
  if (!form.value.name.trim()) {go(0);showIssue('Enter a membership name to save this listing.');return}
  saving.value=true;error.value=''
  try {
    if(!draft && (activityAdded.value===body.sport_category || props.program.is_draft) && !catalogActivities.value.some(name=>name.toLowerCase()===body.sport_category.toLowerCase())) {
      await addPendingType({domain:'program',category:body.category,name:body.sport_category})
    }
    const result=form.value.id ? await updateProgram(form.value.id,body) : await createProgram(body)
    if (!result.success) throw Error(firstError(result))
    emit('saved',draft,{...body, id:result.data?.program?.id || form.value.id})
  } catch(e) {showIssue(e.message)} finally {saving.value=false}
}
</script>
<template>
  <Teleport to="body">
    <div class="me-overlay" :class="{'ps-member sl-editor':guided}" @click.self="!guided && close()">
      <section v-dialog="createVenueOpen ? false : close" class="me-dialog" role="dialog" aria-modal="true" aria-labelledby="membership-editor-title">
        <SetupListingBar v-if="guided" :busy="busy" @close="close" />
        <header v-else class="me-title"><div><h2 id="membership-editor-title">{{ form.id ? 'Edit membership listing' : 'New membership listing' }}</h2><p v-if="venue">{{ venue.name }}</p></div><button class="btn btn-secondary btn-icon" type="button" aria-label="Close editor" @click="close"><X :size="17"/></button></header>
        <div class="sl-frame">
        <div class="me-shell">
          <nav v-if="!guided" ref="progress" aria-label="Membership setup steps" class="me-steps">
            <button v-for="(item,index) in steps" :key="item.id" type="button" :aria-current="active===index ? 'step' : undefined" :class="{current:active===index}" @click="go(index)">
              <span class="me-number">{{ index+1 }}</span><span><b>{{ item.title }}</b><small>{{ item.hint }}</small></span>
            </button>
          </nav>
          <form id="membership-form" class="me-body" novalidate @submit.prevent="next">
            <h3 v-if="guided" id="membership-editor-title" ref="heading" class="sl-heading" :class="{ 'sl-intro': step.id==='details' }" tabindex="-1">
              <template v-if="step.id==='details'">
                <span>{{ form.id ? 'Edit your membership' : 'Add your membership' }}</span><SetupListingScene membership />
              </template>
              <template v-else>
                <component :is="({pricing:Banknote,access:Users,schedule:CalendarDays,review:ListChecks})[step.id]" class="sl-icon" :size="22" aria-hidden="true"/>
                <span>{{ step.id==='review' ? 'Review membership' : step.title }}<small v-if="step.id!=='review'">{{ form.name || venue?.name }}</small></span>
              </template>
            </h3>
            <h3 v-else ref="heading" tabindex="-1">{{ step.title }}</h3>
            <p v-if="resumeUpdate && step.id==='details' && program.show_on_marketplace" class="me-review-note">
              <Clock3 :size="16" aria-hidden="true"/>
              <span>You're editing the update in review. Customers see the approved version until Bookboll approves the changes.</span>
            </p>
            <div v-if="step.id==='details'" class="me-fields">
              <section class="wide me-format" aria-label="Membership format and access">
                <IconSelect label="Membership format" :model-value="formatPending || format" :options="formatOptions" required placeholder="Choose what you want to sell" @update:model-value="requestFormat">
                  <small v-if="membershipFormats[format]">{{membershipFormats[format].hint}}</small><small v-else-if="format==='custom'">This listing uses previously saved billing and access terms.</small>
                </IconSelect>
                <div v-if="formatPending" class="me-format-confirm" role="group" aria-label="Confirm membership format change"><p>Switch to {{membershipFormats[formatPending]?.label || 'your previous arrangement'}}? Review the price and access terms for this format before saving. You can switch back to recover your entries.</p><button type="button" class="btn btn-primary btn-sm" @click="applyFormat(formatPending)">Change format</button><button type="button" class="btn btn-secondary btn-sm" @click="formatPending=''">Keep current format</button></div>
                <fieldset v-if="!formatPending && datedFormats.includes(format)" class="me-window">
                  <legend>When can members attend?</legend>
                  <div class="me-window-options"><label><input type="radio" name="access-window" :checked="fixedDates" @change="setAccessWindow('fixed')"/><span><strong>Set calendar dates</strong><small>Everyone joins the same term.<template v-if="['camp','course'].includes(format)"> Choose how they pay in Pricing &amp; policies.</template></small></span></label>
                  <label><input type="radio" name="access-window" :checked="!fixedDates" @change="setAccessWindow('rolling')"/><span><strong>Start when the member joins</strong><small>Access follows each member’s own start date.</small></span></label></div>
                  <div v-if="fixedDates" class="me-fields me-window-dates"><label>First access date<input v-model="terms.term_starts_on" type="date" :max="terms.term_ends_on || undefined" required/></label><label>Last access date<input v-model="terms.term_ends_on" type="date" :min="terms.term_starts_on || undefined" required/></label></div>
                </fieldset>
                <p v-if="!formatPending && format==='fixed_package'" class="me-help">Each member’s package starts at purchase and runs for the number of months set in Pricing &amp; policies. Choose a course or camp for a shared start and end date.</p>
                <div v-if="!formatPending && prepaid" class="me-fields">
                  <label v-if="format==='pack'">Visits in the pack<input v-model.number="terms.session_count" type="number" min="1" max="10000" step="1" required/></label>
                  <label v-if="visitPass && !fixedDates">Visit expiry<select v-model="terms.duration_unit" @change="terms.duration_unit && (terms.duration_count ||= 1)"><option :value="null">No calendar expiry</option><option value="days">After a number of days</option><option value="weeks">After a number of weeks</option><option value="months">After a number of calendar months</option></select></label>
                  <label v-if="!fixedDates && (format==='time_pass' || terms.duration_unit)">Access length<input aria-label="Access length" v-model.number="terms.duration_count" type="number" min="1" max="3650" required step="1"/><small v-if="visitPass">In {{terms.duration_unit}} from the start date.</small></label>
                  <label v-if="format==='time_pass' && !fixedDates">Access unit<select v-model="terms.duration_unit"><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Calendar months</option></select></label>
                  <p class="wide me-help">{{prepaidWindow}} The customer pays once.</p>
                </div>
              </section>
              <label><span>Membership name<span v-if="guided" class="req" aria-hidden="true"> *</span></span><span class="sl-input"><Tickets v-if="guided" :size="18" aria-hidden="true"/><input v-model.trim="form.name" required maxlength="150" placeholder="e.g. Junior tennis academy"/></span></label>
              <div class="me-field"><span>Venue / location<span v-if="guided" class="req" aria-hidden="true"> *</span></span><PickerSelect aria-label="Venue / location" v-model="form.location_id" :options="venueOptions" searchable placeholder="Choose a venue" :create-label="guided ? 'Add venue/location' : 'Create a new venue / location'" @create="createVenueOpen=true"><template v-if="guided" #icon><MapPin :size="18" aria-hidden="true"/></template></PickerSelect></div>
              <div class="me-field"><span>Sport or activity<span v-if="guided" class="req" aria-hidden="true"> *</span></span><PickerSelect aria-label="Sport or activity" v-model="form.sport_category" :options="sportOptions" searchable create-from-query placeholder="Search activities" create-label="Add a new activity" @create="newActivity=$event"><template v-if="guided" #icon><Search :size="18" aria-hidden="true"/></template></PickerSelect>
                <div v-if="newActivity!==null" class="me-inline-add"><label>New activity name<input v-model.trim="newActivity" maxlength="100" @keydown.enter.prevent="addActivity"/></label><button type="button" class="btn btn-primary btn-sm" :disabled="!newActivity" @click="addActivity">Use activity</button><button type="button" class="btn btn-secondary btn-sm" @click="newActivity=null">Cancel</button></div>
              </div>
              <IconSelect label="Category" v-model="form.category" :options="categoryOptions"/>
              <label class="wide">About this membership<textarea v-model.trim="form.description" rows="3" placeholder="What will members do or learn?"/></label>
              <fieldset class="wide me-colours"><legend>Calendar colour</legend><div>
                <button v-for="colour in calendarColours" :key="colour" type="button" :style="{'--swatch':colour}" :aria-label="'Calendar colour ' + colour" :aria-pressed="form.color===colour" @click="form.color=colour"><span v-if="form.color===colour">✓</span></button>
                <label class="me-custom-colour" title="Custom calendar colour"><Palette :size="18"/><input v-model="form.color" type="color" aria-label="Custom calendar colour"/></label>
              </div></fieldset>
              <div class="wide me-field"><span>Listing photos</span><small v-if="!guided && !form.images.length">Choose a cover photo and any additional images.</small><MembershipPhotos :model-value="form.images" @update:model-value="setPhotos" @busy="photoBusy"/></div>
            </div>
            <div v-else-if="step.id==='pricing'" class="me-pricing">
              <fieldset v-if="canChooseOnline" class="me-publish"><legend>Enrolment method</legend>
                <label><input v-model="callToSubscribe" type="checkbox"/>Call to subscribe</label>
                <label v-if="callToSubscribe">Customer contact number<input v-model.trim="subscriptionPhone" type="tel" :placeholder="venue?.phone || '+974…'"/></label>
                <small>{{ callToSubscribe ? 'Both storefronts show a call button for new members.' : 'Customers can join and pay online.' }}</small>
              </fieldset>
              <div class="me-format-line"><b>{{formatLabel}}</b><button type="button" class="btn btn-secondary btn-sm" @click="go(0)">Change format</button></div>
              <div class="me-fields">
                <IconSelect v-if="cohort" class="wide" label="Term payment options" :model-value="termPayment" :options="termPaymentOptions" @update:model-value="setTermPayment"/>
                <IconSelect v-if="!isPackage" label="Pricing type" :model-value="terms.promotion" :options="pricingOptions" @update:model-value="setPromotion"/>
                <label v-if="isPackage && (!termPackage || monthlyOption)">{{ termPackage ? 'Number of monthly instalments' : 'Package length in months' }}<input v-model.number="terms.package_months" type="number" min="2" max="24" step="1" required/></label>
                <p v-else-if="fixedDates" class="me-help">One payment covers the published dates.<br/>{{termDateLabel(terms)}}</p>
                <label v-else-if="!prepaid">Billing period<select aria-label="Billing period" :value="form.billing_interval" @change="setInterval($event.target.value)">
                  <option v-if="['course','camp','custom'].includes(format)" value="term">Once for the full term</option>
                  <option v-if="!planIntervals[form.billing_interval] && !(['course','camp','custom'].includes(format) && form.billing_interval==='term')" :value="form.billing_interval">Current plan · {{ form.billing_interval }}</option>
                  <option v-for="(label,key) in planIntervals" v-show="key!=='session' || format!=='ongoing'" :key="key" :disabled="key==='session' && format==='ongoing'" :value="key">{{ {Week:'Weekly',Month:'Monthly',Year:'Yearly',Session:'Session-based'}[label] }}</option>
                </select></label>

                <p v-if="isPackage && !termPackage && !supportsPackage" class="wide me-note">This draft needs a monthly reference price for its package discount. <button type="button" class="btn btn-secondary btn-sm" @click="setInterval('monthly');terms.billing_mode='automatic'">Set up monthly pricing</button></p>
                <label>{{ priceLabel }}<div class="me-money"><span>{{ currency || '—' }}</span><input :aria-label="priceLabel" v-model.number="form.monthly_price" type="number" min="0" :step="discountMethod==='percent' && terms.promotion==='offer' ? currencyDigits(currency)===0 ? 1 : 0.01 : 'any'" required placeholder="0.00"/></div>
                  <small v-if="!currency">Choose a venue in Listing details to set the currency.</small>
                  <small v-else-if="termPackage">Use the full term’s regular price as the reference for your payment options.</small>
                  <small v-else-if="isPackage">Used to calculate the package discount.</small>
                  <small v-else-if="terms.promotion==='trial'">Members pay {{amount(0)}} during the trial.</small>
                </label>
                <IconSelect v-if="isPackage && !termPackage" label="Payment options" aria-label="Package payment options" v-model="terms.package_payments" :options="packageOptions"/>
                <label v-if="isPackage && upfrontOption">{{termPackage?'Upfront price for the full term':'Upfront price for the whole package'}}<div class="me-money"><span>{{currency || '—'}}</span><input :aria-label="termPackage?'Upfront price for the full term':'Upfront package price'" v-model.number="terms.package_upfront_price" type="number" min="0.01" step="0.01" required placeholder="0.00"/></div><small v-if="standardTotal>0">Regular price for the full term · {{amount(standardTotal)}}</small></label>
                <label v-if="isPackage && monthlyOption">{{termPackage?'Amount per monthly instalment':'Discounted monthly payment'}}<div class="me-money"><span>{{currency || '—'}}</span><input :aria-label="termPackage?'Amount per monthly instalment':'Discounted monthly payment'" v-model.number="terms.package_monthly_price" type="number" min="0.01" step="0.01" required placeholder="0.00"/></div><small v-if="terms.package_monthly_price>0 && terms.package_months>0">{{terms.package_months}} monthly payments · {{amount(monthlyTotal)}} in total<span v-if="termPackage && monthlyTotal<standardTotal"> · {{amount(standardTotal-monthlyTotal)}} off the regular price</span></small></label>
                <p v-if="termPackage && monthlyOption" class="wide me-help">The first instalment is due at enrolment. Stripe schedules the remaining instalments monthly on the saved card. <template v-if="projectedFinalPayment">For someone enrolling today, the last instalment would be due on <strong>{{calendarDateLabel(projectedFinalPayment)}}</strong>. <template v-if="projectedFinalPayment>terms.term_ends_on"><strong>This falls after the programme ends, so customers cannot choose these instalments today.</strong><template v-if="upfrontOption"> They can still pay upfront while enrolment is open.</template></template><template v-else>The programme ends on {{calendarDateLabel(terms.term_ends_on)}}.</template></template><template v-else>All instalments must fall on or before the last programme date.</template></p>
                <template v-if="terms.promotion==='offer'">
                  <label>Discount method<select aria-label="Discount method" :value="discountMethod" @change="setDiscountMethod($event.target.value)"><option value="amount">Set an offer price</option><option value="percent">Percentage off</option></select></label>
                  <label v-if="discountMethod==='percent'">Discount percentage<div class="me-money"><span>%</span><input aria-label="Discount percentage" v-model.number="terms.offer_percent" type="number" min="0.01" max="99.99" step="0.01" required/></div><small v-if="offerPrice!=null">{{offerPriceLabel}} · {{amount(offerPrice)}}</small></label>
                  <label v-else>{{ offerPriceLabel }}<div class="me-money"><span>{{currency || '—'}}</span><input :aria-label="offerPriceLabel" v-model.number="terms.offer_price" type="number" min="0" step="any" required placeholder="0.00"/></div></label>
                </template>
                <fieldset v-if="!isPackage && recurring" class="wide me-choice me-billing"><legend>How customers pay each period</legend>
                  <label :class="{chosen:automatic}"><input v-model="terms.billing_mode" name="billing-mode" type="radio" value="automatic"/><span><b>Automatic card payments</b><small>Stripe charges the saved card each {{ intervalLabel }}.</small></span></label>
                  <label :class="{chosen:!automatic}"><input v-model="terms.billing_mode" name="billing-mode" type="radio" value="manual"/><span><b>Customer pays each renewal</b><small>Members pay from My memberships when each payment is due.</small></span></label>
                </fieldset>
                <template v-if="terms.promotion==='offer'">
                  <label v-if="automatic && form.billing_interval!=='weekly'">Discounted payments<input v-model.number="terms.offer_cycles" type="number" min="1" max="12" step="1" required/></label>
                  <p class="wide me-help" v-if="automatic">{{form.billing_interval==='weekly'?'The discount applies to the first weekly payment.':'The introductory price applies for the selected number of payments.'}}<template v-if="form.monthly_price>0"> Members then pay {{amount(form.monthly_price)}} per {{intervalLabel}}.</template></p>
                  <p v-else class="wide me-help">{{recurring?'Members who join at this price keep it for each renewal.':'Members pay the discounted price once.'}}</p>
                </template>
              </div>

              <section v-if="terms.promotion==='trial'" class="me-price-section" aria-labelledby="me-trial-title">
                <h4 id="me-trial-title">Free trial terms</h4>
                <div class="me-fields">
                  <label>Trial length<input v-model.number="trialLength" type="number" min="1" :max="trialMaximum" step="1" required/></label>
                  <label>Trial unit<select aria-label="Trial unit" :value="trialUnit" @change="setTrialUnit"><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Calendar months</option></select></label>
                  <fieldset v-if="eligibleForAutoTrial" class="wide me-choice"><legend>If the member doesn't cancel before the trial ends, what happens?</legend>
                    <label :class="{chosen:chargesAfterTrial}"><input v-model="terms.trial_policy" type="radio" name="trial-end" value="auto_charge"/><span><b>Start the paid membership and charge the saved card automatically</b><small>{{ form.monthly_price>0 ? 'The customer agrees at signup to pay '+trialPayment+'.' : 'The customer authorises the charge at signup.' }} Stripe takes the first payment when the trial ends unless the customer cancels before then.</small></span></label>
                    <label :class="{chosen:!chargesAfterTrial}"><input v-model="terms.trial_policy" type="radio" name="trial-end" value="expires"/><span><b>End access and let the member choose</b><small>The trial ends without a charge. Members must choose a paid plan to continue.</small></span></label>
                  </fieldset>
                  <p v-else class="wide me-note">Trial access ends automatically. The member must choose a paid plan to continue.</p>
                  <p class="wide me-help">Members can cancel at any point during the free trial without a charge.</p>
                </div>
              </section>

              <section class="me-price-section" aria-labelledby="me-cancel-title">
                <h4 id="me-cancel-title">{{terms.promotion==='trial'?'Cancellation after the trial':'Cancellation policy'}}</h4>
                <div class="me-fields">
                  <template v-if="isPackage">
                    <IconSelect v-if="monthlyOption" class="wide" label="Early cancellation of monthly instalments" aria-label="Package cancellation" v-model="terms.package_cancel" :options="packageCancellationOptions"/>
                    <p class="wide me-help">{{packageCancellation}} {{upfrontOption && monthlyOption?'Upfront purchases include access for the full term. Refund requests are handled separately. ':''}}<template v-if="!termPackage && terms.package_months>0">The package ends after {{terms.package_months}} months.</template></p>
                  </template>
                  <template v-else-if="automatic">
                    <label v-if="form.billing_interval==='monthly'" class="wide me-toggle"><input v-model="hasCommitment" type="checkbox" @change="hasCommitment && (terms.commitment_months ||= 1)"/> Require a minimum monthly commitment</label>
                    <label v-if="form.billing_interval==='monthly' && hasCommitment">Committed monthly payments<input v-model.number="terms.commitment_months" type="number" min="1" max="24" step="1" required/></label>
                    <p class="wide me-help">{{form.billing_interval==='monthly' && hasCommitment?'Cancellation takes effect at the end of the minimum paid term or the current paid period, whichever is later.':'Cancellation takes effect at the end of the current paid period.'}} Members cannot pause automatic payments.</p>
                  </template>
                  <template v-else-if="prepaid">
                    <label class="wide">When a member cancels<select v-model="terms.cancel_mode"><option value="period_end">{{visitPass?'Keep remaining paid visits':'Keep access until the pass expires'}}</option><option value="immediate">End access immediately</option></select><small>{{cancellationText}} Refund requests are handled separately.</small></label>
                  <p v-if="terms.pause_mode==='allowed'" class="wide me-help">Pass validity and unused visits follow the purchase terms.</p>
                  </template>
                  <template v-else>
                    <label>When a member cancels<select v-model="terms.cancel_mode"><option value="immediate">End access immediately</option><option value="period_end">Keep access through the paid period</option></select></label>
                    <label>Pauses<select v-model="terms.pause_mode"><option value="disabled">No member pauses</option><option value="allowed">Allow pause and resume</option></select></label>
                    <p v-if="datedCourse" class="wide me-help">{{prepaidWindow}}<template v-if="terms.pause_mode==='allowed'"> A pause keeps the original last access day.</template> Refund requests are handled separately.</p>
                  </template>
                </div>
              </section>
              <section class="wide me-fees"><h4>Transaction fees</h4>
                <p v-if="!venue">Choose a venue to see the fees for this membership.</p>
                <template v-else><dl><div v-for="row in feeRows" :key="row.key"><dt>{{ row.label }}</dt><dd>{{ row.effective == null ? 'Rate unavailable' : row.effective + '%' }}<span v-if="row.key!=='offline'"> + Stripe fees</span></dd></div></dl>
                <p>Each online sale or renewal uses its channel’s rate. Offline collections are free.</p>
                <details v-if="canManageFees"><summary>Set rates for this listing</summary><p>Leave a field blank to inherit its rate. Enter 0 to waive that Bookboll fee.</p><div class="me-fields"><label v-for="row in feeRows" :key="row.key">{{ row.label }} (%)<input v-model="form[row.field]" type="number" min="0" max="100" step="0.01" :placeholder="row.inherited == null ? 'Inherit' : 'Inherit ' + row.inherited + '%'" /></label></div></details></template>
              </section>
            </div>
            <div v-else-if="step.id==='access'" class="me-fields">
              <IconSelect label="Who can join" v-model="terms.audience_group" :options="audienceOptions"/>
              <IconSelect label="Age group" v-model="terms.age_group" :options="ageOptions"/>
              <IconSelect label="Skill level" v-model="terms.level" :options="skillOptions"/>
              <p v-if="prepaid" class="wide me-help">{{prepaidWindow}} <button type="button" class="btn btn-secondary btn-sm" @click="go(0)">Edit pass access</button></p>
              <template v-else-if="!automatic">
                <p v-if="fixedDates" class="wide me-note">{{prepaidWindow}} <button type="button" class="btn btn-sm me-date-action" @click="go(0)"><Pencil :size="14" aria-hidden="true"/> Edit programme dates</button></p>
                <label v-else>Access duration<select v-model="terms.duration_unit"><option :value="null">Open-ended</option><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Calendar months</option></select></label>
                <label v-if="!fixedDates && terms.duration_unit">Number of {{terms.duration_unit}}<input v-model.number="terms.duration_count" type="number" min="1" max="3650" step="1"/></label>
                <template v-if="visitAllowed"><label v-if="form.billing_interval!=='session'" class="wide me-toggle"><input v-model="limitedVisits" type="checkbox"/> Limit included visits</label><label v-if="limitedVisits">Included visits<input v-model.number="terms.session_count" type="number" min="1" max="10000" step="1"/><small>Attendance counts towards this allowance.</small></label></template>
              </template>
              <p v-else-if="isPackage" class="wide me-note">Access runs for the {{terms.package_months}}-month package, subject to its cancellation policy.</p>
              <p v-else class="wide me-note">Access continues each paid {{ intervalLabel }} until the membership ends.</p>
              <MembershipCoachesEditor class="wide" :terms="terms" :busy="busy" @busy="photoBusy"/>
              <label class="wide">What’s included<textarea v-model.trim="terms.inclusions" rows="2" maxlength="2000"/></label>
              <label v-if="terms.access" class="wide">Access information<textarea v-model.trim="terms.access" rows="2" maxlength="2000"/></label>
              <label class="wide">What members need<textarea v-model.trim="terms.requirements" rows="2" maxlength="2000" placeholder="e.g. Equipment or experience"/></label>
            </div>
            <div v-else-if="step.id==='schedule'" class="me-fields">
              <p v-if="fixedDates" class="wide me-window-summary"><strong>Programme dates</strong> {{termDateLabel(terms)}}<button type="button" class="btn btn-sm me-date-action" @click="go(0)"><Pencil :size="14" aria-hidden="true"/> Edit dates</button></p>
              <label class="wide me-toggle"><input :checked="includeSchedule" type="checkbox" @change="setSchedule($event.target.checked)"/> Set weekly class times</label>
              <p v-if="!includeSchedule" class="wide me-help">Add weekly times when a class repeats on the same day.</p>
              <div v-else class="wide me-timetable"><p class="me-help"><Clock3 :size="15"/> {{ timezone || 'Bookboll calendar timezone' }}</p>
                <div v-for="(row,i) in terms.schedule" :key="i" class="me-session"><label>Weekday<select aria-label="Weekday" v-model.number="row.weekday"><option v-for="(day,d) in weekdays" :key="day" :value="d+1">{{day}}</option></select></label><label>From<input v-model="row.start_time" type="time"/></label><label>Until<input v-model="row.end_time" type="time"/></label><button type="button" class="btn btn-secondary btn-icon" :aria-label="'Remove class '+(i+1)" @click="terms.schedule.splice(i,1)"><Trash2 :size="16"/></button></div>
                <button type="button" class="btn btn-secondary" @click="addSession"><Plus :size="15"/> Add class time</button>
              </div>
              <MembershipDatedSchedule class="wide" v-model="terms.dated_sessions" :terms="terms" :weekly="includeSchedule ? terms.schedule : []" :timezone="timezone"/>
              <label v-if="form.schedule_description" class="wide">Existing schedule notes<textarea v-model.trim="form.schedule_description" rows="2"/></label>
            </div>
            <div v-else class="me-review">
              <div class="me-preview"><img v-if="/^https?:\/\//i.test(form.photo_url||'')" :src="form.photo_url" alt=""/><div><strong>{{ form.name || 'Untitled membership' }}</strong><p>{{ venue?.name || 'Choose a venue' }} · {{ form.sport_category || 'Choose a sport' }}</p><b>{{formatLabel}}</b></div>
                <button v-if="guided" type="button" class="sl-edit" @click="go(0)"><Pencil :size="14" aria-hidden="true"/> Edit details</button>
              </div>
              <h4>Customer payment terms<button v-if="guided" type="button" class="sl-edit" @click="go(1)"><Pencil :size="14" aria-hidden="true"/> Edit pricing</button></h4>
              <dl v-if="callToSubscribe"><div><dt>Enrolment</dt><dd>Call to subscribe · {{ subscriptionPhone || venue?.phone || 'Phone number required' }}</dd></div><div><dt>Membership price</dt><dd>{{ amount(form.monthly_price) }}</dd></div></dl>
              <dl v-else><template v-if="termPackage">
                  <div><dt>Regular full-term price</dt><dd>{{amount(form.monthly_price)}}</dd></div>
                  <div v-if="upfrontOption"><dt>Pay upfront</dt><dd>{{amount(terms.package_upfront_price)}} at enrolment for access through {{calendarDateLabel(terms.term_ends_on) || 'the last programme date'}}. Refunds are handled separately.</dd></div>
                  <div v-if="monthlyOption"><dt>Pay in instalments</dt><dd>{{terms.package_months || '—'}} monthly payments of {{amount(terms.package_monthly_price)}} · {{terms.package_monthly_price>0 && terms.package_months>0 ? amount(monthlyTotal) : 'Set total'}} for the term. The first payment is due at enrolment. The last must fall on or before the last programme date.</dd></div>
                  <div v-if="monthlyOption"><dt>Early cancellation</dt><dd>{{packageCancellation}}</dd></div>
                </template><template v-else-if="isPackage">
                  <div><dt>Standard price</dt><dd>{{amount(form.monthly_price)}} per month · {{amount(standardTotal)}} over {{terms.package_months}} months</dd></div>
                  <div v-if="monthlyOption"><dt>Pay monthly</dt><dd>{{amount(terms.package_monthly_price)}} today, then monthly for {{terms.package_months}} payments in total · {{amount(monthlyTotal)}} for the full term</dd></div>
                  <div v-if="upfrontOption"><dt>Pay upfront</dt><dd>{{amount(terms.package_upfront_price)}} once for {{terms.package_months}} months of access</dd></div>
                  <div><dt>End of package</dt><dd>Access and billing end after {{terms.package_months}} months.</dd></div>
                  <div><dt>Early cancellation</dt><dd>{{packageCancellation}} {{upfrontOption && monthlyOption?'Prepaid access continues through the full term. Refund requests are handled separately.':''}}</dd></div>
                </template><div v-else><dt>Payment today</dt><dd>{{ terms.promotion==='trial'?amount(0)+' · Free for '+trialLabel:amount(firstCharge) }}</dd></div>
                <template v-if="terms.promotion==='trial'">
                  <div><dt>Cancel during the trial</dt><dd>No charge. The paid membership does not start.</dd></div>
                  <div><dt>If the member doesn't cancel</dt><dd>{{trialOutcome}}</dd></div>
                  <div v-if="paidCommitment"><dt>Minimum paid term</dt><dd>{{paidCommitment}}</dd></div>
                </template>
                <div v-if="terms.promotion==='offer'"><dt>Offer</dt><dd><span v-if="discountMethod==='percent'">{{terms.offer_percent}}% off · </span>{{automatic?amount(offerPrice)+' for '+terms.offer_cycles+(Number(terms.offer_cycles)===1?' payment, then ':' payments, then ')+amount(form.monthly_price)+' per '+intervalLabel:amount(offerPrice)+' '+priceUnit}}<span v-if="!automatic"> (regular {{amount(form.monthly_price)}})</span></dd></div>
                <div v-if="prepaid || datedCourse"><dt>Paid access</dt><dd>{{prepaidWindow}} There is no automatic renewal.</dd></div>
                <div v-if="!isPackage && terms.promotion!=='trial'"><dt>Renewal</dt><dd>{{billingHint}}</dd></div><div v-if="!isPackage && terms.promotion!=='trial' && automatic && hasCommitment && form.billing_interval==='monthly'"><dt>Minimum commitment</dt><dd>{{terms.commitment_months}} monthly payments</dd></div>
                <div v-if="!isPackage"><dt>{{terms.promotion==='trial'?'Cancel a paid membership':'Cancellation'}}</dt><dd>{{cancellationText}}{{ automatic && hasCommitment && form.billing_interval==='monthly' ? ' The minimum commitment applies.' : '' }}</dd></div>
                <div><dt>Pauses</dt><dd>{{ !automatic && !prepaid && terms.pause_mode==='allowed' ? 'Members may pause and resume.' : 'Unavailable' }}<template v-if="datedCourse && terms.pause_mode==='allowed'"> The last access day stays the same.</template></dd></div>
                <div><dt>Provider fees</dt><dd>{{ feeSummary }}. Stripe processing fees also apply to online payments.</dd></div>
              </dl>
              <h4>{{ guided ? 'Member access' : 'Access & schedule' }}<button v-if="guided" type="button" class="sl-edit" @click="go(2)"><Pencil :size="14" aria-hidden="true"/> Edit access</button></h4><dl><div><dt>Audience</dt><dd>{{audiences[terms.audience_group]}} · {{terms.age_group}}</dd></div><div><dt>Duration</dt><dd>{{fixedDates?termDateLabel(terms):isPackage?terms.package_months+' calendar months':!automatic && terms.duration_unit?terms.duration_count+' '+terms.duration_unit:'Open-ended'}}<span v-if="visitAllowed && limitedVisits"> · {{terms.session_count}} visits</span></dd></div><div><dt>Skill level</dt><dd>{{terms.level}}</dd></div><div v-if="terms.coach_enabled && terms.coaches.length"><dt>Coaches</dt><dd><MembershipCoachProfiles :profiles="terms.coaches"/></dd></div>
                <div><dt>Class times<button v-if="guided" type="button" class="sl-edit" @click="go(3)"><Pencil :size="14" aria-hidden="true"/> Edit schedule</button></dt><dd><template v-if="includeSchedule && terms.schedule.length"><span v-for="(s,i) in terms.schedule" :key="i" class="me-line">{{weekdays[s.weekday-1]}} {{s.start_time}}–{{s.end_time}}</span></template><span class="me-line" v-for="s in datedClasses" :key="s.date+s.start_time">{{calendarDateLabel(s.date)}} · {{s.start_time}}–{{s.end_time}}</span><span v-if="datedClasses.length || (includeSchedule && terms.schedule.length)" class="me-line">{{timezone || 'Venue local time'}}</span><template v-else>Flexible attendance</template></dd></div></dl>
              <fieldset class="me-publish"><legend>Where customers can join</legend><label><input type="checkbox" v-model="form.show_on_marketplace"/><Globe :size="17"/> Bookboll marketplace</label><label><input type="checkbox" v-model="form.show_on_provider_site"/><Store :size="17"/> Your business website</label><small>{{ publishedIn }}. Marketplace listings go through approval.</small></fieldset>
            </div>
            <p v-if="error && !guided" ref="errorMessage" tabindex="-1" class="me-error" role="alert">{{ error }}</p>
          </form>
        </div>
        <p v-if="guided && error" ref="errorMessage" tabindex="-1" class="me-error" role="alert">{{ error }}</p>
        <footer class="me-footer">
          <!-- Saving an existing membership as a draft would take it offline. -->
          <button v-if="editingPublished" class="btn btn-secondary" type="button" :disabled="busy" @click="close">Cancel</button>
          <button v-else class="btn btn-secondary" type="button" :disabled="busy" @click="save(true)"><Save v-if="guided" :size="16" aria-hidden="true"/>{{ guided ? 'Save draft' : 'Save draft & exit' }}</button><div><button class="btn btn-secondary" v-if="active>0" type="button" :disabled="busy" @click="go(active-1)"><ArrowLeft :size="15"/> Back</button><button type="submit" form="membership-form" class="btn btn-primary" :disabled="busy">{{ busy ? 'Saving…' : step.id==='review' ? (guided && program.id && !program.is_draft ? 'Save changes' : 'Save listing') : active===steps.length-2 ? 'Review listing' : 'Continue' }}</button></div></footer>
        </div><!-- /.sl-frame -->
      </section>
    </div>
  </Teleport>
<Teleport to="body"><LocationModal return-label="Back to listing" :guided="guided" :venue-countries="countries" :open="createVenueOpen" @close="createVenueOpen=false" @saved="venueCreated" /></Teleport>
</template>
<style scoped>
.me-colours{border:0;padding:0;margin:0}.me-colours legend{font-size:13px;font-weight:600;margin-bottom:10px}.me-colours>div{display:flex;gap:9px;flex-wrap:wrap}.me-colours button,.me-custom-colour{position:relative;display:grid;place-items:center;width:32px;height:32px;border-radius:8px;border:2px solid var(--surface);background:var(--swatch);box-shadow:0 0 0 1px var(--border);color:white;cursor:pointer}.me-colours button[aria-pressed=true]{outline:2px solid var(--primary);outline-offset:2px}.me-custom-colour{color:var(--text);background:var(--surface)}.me-custom-colour input{position:absolute;inset:0;opacity:0;width:100%;height:100%;cursor:pointer}

.me-field{display:grid;gap:7px;align-content:start;min-width:0}.me-field>span{font-size:13px;font-weight:600}.me-inline-add{display:flex;flex-wrap:wrap;align-items:end;gap:6px}.me-inline-add label{flex:1 1 160px}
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
.me-review-note { display:flex; gap:9px; margin:0 0 18px; padding:12px 14px; border-radius:9px; background:var(--primary-soft,var(--bg)); color:var(--primary-ink,var(--text)); font-size:13px; line-height:1.5; }
.me-review-note svg { flex-shrink:0; margin-top:2px; }
.me-fields { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:20px; }.wide { grid-column:1/-1; }
.me-body label { min-width:0; display:grid; align-content:start; gap:7px; color:var(--text); font-size:13px; font-weight:600; }
.me-body input:not([type=checkbox]):not([type=radio]),.me-body select,.me-body textarea { width:100%; box-sizing:border-box; min-width:0; font-size:14px; }
.me-money { display:flex; align-items:center; border:1px solid var(--border); border-radius:7px; overflow:hidden; background:var(--surface); }.me-money:focus-within { outline:2px solid var(--primary); outline-offset:1px; }
.me-money span { padding-inline:10px; color:var(--text-muted); font-size:12px; }.me-body .me-money input { border:0; border-inline-start:1px solid var(--border); border-radius:0; outline:none; box-shadow:none; }
.me-body small,.me-help,.me-note { font-size:12px; line-height:1.6; color:var(--text-muted); font-weight:400; }.me-note,.me-help { margin:0; }.me-note { padding:12px 15px; border-inline-start:3px solid var(--primary); background:var(--bg); }
.me-pricing {display:grid;gap:24px}
.me-format {display:grid;gap:15px;padding-bottom:20px;border-bottom:1px solid var(--border)}
.me-window{margin:0;border:0;padding:0}.me-window legend{padding:0;margin:0 0 8px;font-size:13px;font-weight:650}.me-window-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(205px,100%),1fr));gap:8px}.me-window .me-window-options label{display:flex;align-items:flex-start;gap:9px;border:1px solid var(--border);border-radius:8px;padding:10px;cursor:pointer}.me-window-options label:has(:checked){border-color:var(--primary);background:var(--bg)}.me-window .me-window-options input{width:16px;height:16px;flex:none;margin:1px 0 0;accent-color:var(--primary)}.me-window-options strong,.me-window-options small{display:block}.me-window-options small{margin-top:4px;font-weight:400}.me-window .me-window-dates{margin-top:12px}.me-window-summary{display:flex;align-items:center;gap:12px;flex-wrap:wrap;font-size:13px;margin:0}.me-window-summary button{margin-inline-start:auto}
.me-format>label {max-width:28rem}.me-format-line {display:flex;align-items:center;justify-content:space-between;gap:10px;padding-bottom:12px;border-bottom:1px solid var(--border)}
.me-format-confirm {padding:12px 14px;border-inline-start:3px solid var(--primary);background:var(--bg)}
.me-format-confirm p {font-size:13px;margin:0 0 10px}.me-format-confirm button+button {margin-inline-start:7px}
.me-price-section {border-top:1px solid var(--border);padding-top:20px;min-width:0}
.me-price-section h4 {margin:0 0 16px;font-size:15px}
.me-billing {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(215px,100%),1fr));gap:8px;min-width:0}
.me-billing label {margin:0}
.me-error:focus {outline:2px solid currentColor;outline-offset:4px}
.me-cover { width:160px; aspect-ratio:16/10; object-fit:cover; border-radius:6px; }
.me-choice,.me-publish { margin:0; padding:0; border:0; }.me-choice legend,.me-publish legend { margin-bottom:9px; font-size:14px; font-weight:650; }
.me-choice label { display:flex; flex-direction:row; align-items:flex-start; gap:10px; padding:12px 14px; border:1px solid var(--border); border-radius:8px; margin-bottom:7px; cursor:pointer; }.me-choice small { display:block; margin-top:3px; }.me-choice .chosen { border-color:var(--primary); }
.me-body input[type=radio],.me-body input[type=checkbox] { flex:0 0 auto; width:16px; height:16px; margin:0; accent-color:var(--primary); }
.me-choice input[type=radio] { margin-top:2px; }.me-body .me-toggle,.me-publish label { display:flex; align-items:center; gap:9px; flex-direction:row; cursor:pointer; }
.me-timetable { display:grid; gap:14px; }.me-timetable .me-help { display:flex; align-items:center; gap:7px; }.me-timetable>.btn { justify-self:start; }
.me-session { display:grid; grid-template-columns:minmax(100px,1.4fr) repeat(2,minmax(80px,1fr)) auto; align-items:end; gap:10px; }.me-session button { min-height:38px; }
.me-preview { display:flex; align-items:center; gap:14px; border-bottom:1px solid var(--border); padding-bottom:20px; }.me-preview img { width:72px; height:72px; border-radius:8px; object-fit:cover; }.me-preview strong { font-size:18px; }.me-preview p { color:var(--text-muted); margin:4px 0 7px; font-size:13px; }
.me-fees{border-top:1px solid var(--border);padding-top:14px}.me-fees h4,.me-fees dl{margin:0}.me-fees dl>div{display:flex;justify-content:space-between;gap:14px;margin-top:8px;font-size:13px}.me-fees dd{margin:0;font-weight:600;text-align:end}.me-fees p{font-size:13px;color:var(--text-muted);line-height:1.5}.me-fees details summary{cursor:pointer;font-size:13px;font-weight:600}.me-fees details .me-fields{padding:0}
.me-review h4 { font-size:15px; margin:22px 0 8px; }.me-review dl { margin:0; }.me-review dl>div { display:grid; grid-template-columns:30% 1fr; gap:16px; padding:9px 0; border-bottom:1px solid var(--border); font-size:13px; line-height:1.6; }.me-review dt { color:var(--text-muted); }.me-review dd { margin:0; }.me-line { display:block; }
.me-publish { margin-top:22px; }.me-publish label { min-height:36px; }.me-publish small { display:block; margin-top:8px; }
.me-error { font-size:13px; color:var(--danger-ink,#ba3535); margin:16px 0 0; }
.me-date-action { background:var(--primary-soft,#e8f5f2); border:1px solid var(--primary); color:var(--primary-ink,var(--primary)); gap:6px; }
.me-date-action:hover { background:var(--primary); color:#fff; }
.me-date-action:focus-visible { outline:2px solid var(--primary); outline-offset:3px; }
.me-footer { border-top:1px solid var(--border); }.me-footer>div { display:flex; gap:10px; }.me-footer button { white-space:nowrap; }
@media(max-width:760px) {
 .me-shell { display:flex; flex-direction:column; }.me-steps { flex-direction:row; overflow:auto; padding:6px 10px; border:0; border-bottom:1px solid var(--border); }.me-steps button { flex-shrink:0; align-items:center; padding:7px; gap:5px; }.me-steps small { display:none; }.me-body { flex:1; }.me-title,.me-footer { padding:14px 16px; }
}
@media(max-width:540px) {
 .me-fields { grid-template-columns:minmax(0,1fr); gap:16px; }.me-body { padding:18px 16px 30px; }.me-body input:not([type=radio]):not([type=checkbox]),.me-body select,.me-body textarea { min-height:42px; font-size:16px; }.me-session { grid-template-columns:1fr 1fr auto; gap:7px; }.me-session>label:first-child { grid-column:1/-1; }.me-footer .btn { min-height:42px; padding-inline:9px; }
 .me-title { align-items:flex-start; gap:12px; }.me-title>div { min-width:0; overflow-wrap:anywhere; }.me-title>button { flex:none; min-width:44px; min-height:44px; }
 .me-footer { flex-wrap:wrap; gap:8px; padding-bottom:max(12px,env(safe-area-inset-bottom)); }.me-footer>button { flex:1 0 100%; }.me-footer>div { width:100%; gap:8px; }.me-footer>div>.btn { flex:1; }
 .me-session button { min-width:44px; min-height:44px; }
 .me-review dl>div { grid-template-columns:minmax(0,1fr); gap:4px; }.me-preview>div { min-width:0; overflow-wrap:anywhere; }
}
@media(max-width:380px) { .me-session { grid-template-columns:minmax(0,1fr); }.me-session button { justify-self:end; } }
</style>

<style scoped>
.me-overlay:not(.ps-member) :is(.sl-frame,.sl-input) { display:contents }
</style>
