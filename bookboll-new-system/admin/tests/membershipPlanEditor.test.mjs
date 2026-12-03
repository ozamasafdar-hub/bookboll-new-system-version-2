import {test} from 'node:test'
import assert from 'node:assert/strict'
import {captureMembershipTerms, changeMembershipFormat, currentMembershipFormat, editMembership, membershipPayload, percentagePrice, venueCurrency, scheduleIssue, stepIssue, steps} from '../src/lib/membershipPlanEditor.js'
import {packageEndsOn, passActions, passCancellation, passEndsOn} from '../src/lib/memberSuite.js'

test('new fixed-term packages require all instalments while a saved or duplicated package keeps its cancellation policy', () => {
  const fresh = editMembership()
  changeMembershipFormat(fresh,'fixed_package')
  assert.equal(fresh.listing_details.package_cancel,'term_end')
  for (const id of [null,51]) {
    for (const [stored,expected] of [[undefined,'period_end'],['period_end','period_end'],['term_end','term_end']]) {
      const existing = editMembership({id, billing_interval:'monthly', listing_details:{type:'ongoing',billing_mode:'automatic',promotion:'package',package_payments:'monthly',package_cancel:stored}})
      assert.equal(existing.listing_details.package_cancel,expected)
      const old = captureMembershipTerms(existing)
      changeMembershipFormat(existing,'ongoing')
      changeMembershipFormat(existing,'fixed_package',old)
      assert.equal(membershipPayload(existing,'QAR',true).listing_details.package_cancel,expected)
    }
  }
})
test('manual package dates use calendar months and include the final paid day',()=>{
  assert.equal(packageEndsOn('2026-12-03',6),'2027-06-02')
  assert.equal(packageEndsOn('2027-01-31',1),'2027-02-27')
  assert.equal(packageEndsOn('2028-01-31',1),'2028-02-28')
  assert.equal(packageEndsOn('',6),'')
})
test('dated camps and courses keep their format, whole-term prices, dates and finite instalments through edit and duplication',()=>{
  for (const type of ['course','camp']) {
    for (const id of [undefined,31]) {
      const stored={id,name:'February cohort',monthly_price:'300.00',billing_interval:'term',listing_details:{
        type,access_window:'fixed',term_starts_on:'2027-02-01',term_ends_on:'2027-04-15',billing_mode:'manual',
        promotion:'package',package_payments:'both',package_months:3,package_monthly_price:'90.00',package_upfront_price:'275.00',
        dated_sessions:[{date:'2027-02-05',start_time:'09:00',end_time:'10:00'}]}}
      const form=editMembership(stored)
      assert.equal(currentMembershipFormat(form),type)
      assert.equal(form.listing_details.package_cancel,'term_end')
      const payload=membershipPayload(form,'QAR',false)
      assert.equal(stepIssue('pricing',payload,'QAR'),'')
      assert.equal(payload.monthly_price,300)
      assert.equal(payload.listing_details.billing_mode,'manual')
      assert.equal(payload.billing_interval,'term')
      assert.deepEqual(payload.listing_details.dated_sessions,stored.listing_details.dated_sessions)
      form.listing_details.package_cancel='period_end'
      for (const key of ['monthly','upfront','both']) {
        form.listing_details.package_payments=key
        const saved=membershipPayload(form,'QAR',false)
        assert.equal(saved.listing_details.package_upfront_price,key==='monthly'?null:'275.00')
        assert.equal(saved.listing_details.package_monthly_price,key==='upfront'?null:'90.00')
        assert.equal(saved.listing_details.package_cancel,key==='upfront'?'term_end':'period_end')
        assert.equal(currentMembershipFormat(editMembership(saved)),type)
        assert.equal(stepIssue('pricing',saved,'QAR'),'')
      }
      form.listing_details.promotion='none'
      const oneTime=membershipPayload(form,'QAR',false)
      assert.equal(stepIssue('pricing',oneTime,'QAR'),'')
      assert.equal(oneTime.monthly_price,300)
      assert.ok(!Object.hasOwn(oneTime.listing_details,'package_months'))
    }
  }
})
test('dated instalments allow equal prices and presale and validate each payable option only on completion',()=>{
  const form=editMembership({monthly_price:300,billing_interval:'term',listing_details:{
    type:'camp',access_window:'fixed',term_starts_on:'2027-03-01',term_ends_on:'2027-03-15',
    billing_mode:'manual',promotion:'package',package_payments:'both',package_months:3,
    package_monthly_price:100,package_upfront_price:300,package_cancel:'term_end'}})
  const issue=(currency='QAR')=>stepIssue('pricing',membershipPayload(form,currency,false),currency)
  assert.equal(issue(),'')
  form.listing_details.package_months=1
  assert.match(issue(),/2 and 24/)
  form.listing_details.package_months=''
  const draft=membershipPayload(form,'',true)
  assert.equal(draft.listing_details.package_months,'')
  assert.equal(currentMembershipFormat(editMembership(draft)),'camp')
  form.listing_details.package_months=3
  form.listing_details.package_monthly_price=0
  assert.match(issue(),/each monthly instalment/)
  form.listing_details.package_monthly_price=99.5
  assert.match(issue('JPY'),/each monthly instalment/)
  form.listing_details.package_monthly_price=120
  form.listing_details.package_upfront_price=250.001
  assert.match(issue(),/upfront price/)
  form.listing_details.package_payments='monthly'
  assert.equal(issue(),'')
})
test('source currency comes from the chosen venue or its country and never defaults to a previous venue', () => {
  const countries=[{id:1,currency_code:'QAR'},{id:2,currency_code:'AUD'}],cities=[{id:8,country_id:2,currency_override:'NZD'}]
  assert.equal(venueCurrency({currency_override:'JPY',country_id:1},countries,cities),'JPY')
  assert.equal(venueCurrency({city_id:'8'},countries,cities),'AUD')
  assert.equal(venueCurrency({country_id:1},countries,cities),'QAR')
  assert.equal(venueCurrency({},countries,cities),'')
})
test('automatic terms clear conflicting manual settings and use bounded introductory periods', () => {
  const form=editMembership({name:'Academy',monthly_price:100,contact_phone:'old',listing_details:{billing_mode:'automatic',duration_unit:'days',duration_count:10,session_count:5,pause_mode:'allowed',cancel_mode:'immediate',promotion:'offer',offer_price:60,offer_cycles:3,commitment_months:12}})
  let p=membershipPayload(form,'QAR',false)
  assert.ok(!Object.hasOwn(p,'contact_phone'))
  assert.equal(p.listing_details.pause_mode,'disabled')
  assert.equal(p.listing_details.cancel_mode,'period_end')
  assert.equal(p.listing_details.duration_unit,null)
  assert.equal(p.listing_details.session_count,null)
  assert.equal(p.listing_details.commitment_months,12)
  assert.equal(stepIssue('pricing',p,'QAR'),'')
  form.billing_interval='weekly'
  p=membershipPayload(form,'QAR',false)
  assert.equal(p.listing_details.commitment_months,null)
  assert.match(stepIssue('pricing',p,'QAR'),/how many/)
})
test('free calendar months stay calendar months, manual trials expire and old offers retain their fee', () => {
  const form=editMembership({monthly_price:100,listing_details:{promotion:'trial',trial_months:1,trial_policy:'auto_charge',age_group:'Ages 4–5'}})
  const t=membershipPayload(form,'AUD',false).listing_details
  assert.equal(t.trial_months,1)
  assert.equal(t.trial_policy,'expires')
  const automatic=editMembership({listing_details:{billing_mode:'automatic',promotion:'trial',trial_months:2,trial_policy:'expires'}})
  assert.equal(membershipPayload(automatic,'AUD',false).listing_details.trial_policy,'expires')
  automatic.listing_details.trial_policy='auto_charge'
  assert.equal(membershipPayload(automatic,'AUD',false).listing_details.trial_policy,'auto_charge')
  assert.equal(t.age_group,'Ages 4–5')
  form.listing_details={...form.listing_details,promotion:'offer',offer_price:75}
  const offer=membershipPayload(form,'AUD',false)
  assert.equal(offer.listing_details.offer_price,75)
  assert.equal(offer.listing_details.offer_cycles,null)
  assert.equal(offer.listing_details.trial_months,null)
  assert.equal(stepIssue('pricing',offer,'AUD'),'')
})
test('class timetable rejects overlaps on the same day and allows back-to-back sessions', () => {
 const monday={weekday:1,start_time:'09:00',end_time:'10:00'}
 assert.equal(scheduleIssue([monday,{...monday,start_time:'10:00',end_time:'11:00'}]),'')
 assert.match(scheduleIssue([monday,{...monday,start_time:'09:30'}]),/overlap on Monday/)
 assert.equal(scheduleIssue([monday,{...monday,weekday:2}]),'')
})
test('seven structured audiences continue to populate the existing age and gender filters', () => {
 const f=editMembership({audience:'kids',gender_policy:'women'})
 assert.equal(f.listing_details.audience_group,'kids_female')
 f.listing_details.audience_group='adults_male'
 const p=membershipPayload(f,'GBP',false)
 assert.equal(p.audience,'adults')
 assert.equal(p.gender_policy,'men')
})
test('new listings choose the product before pricing and may save an unselected draft',()=>{
  const f=editMembership({location_id:24})
  assert.equal(currentMembershipFormat(f),'')
  assert.match(stepIssue('details',f,'QAR'),/format/)
  const draft=membershipPayload(f,'QAR',true)
  assert.equal(currentMembershipFormat(editMembership({...draft,id:1})), '')
  const examples=[
    ['time_pass','term','manual','days',1,null],
    ['drop_in','session','manual',null,null,1],
    ['pack','session','manual',null,null,5],
    ['course','term','manual','weeks',8,null],
    ['camp','term','manual','weeks',1,null],
    ['ongoing','monthly','automatic',null,null,null],
    ['fixed_package','monthly','automatic',null,null,null],
  ]
  for (const [format,interval,mode,unit,length,visits] of examples) {
    changeMembershipFormat(f,format)
    const t=f.listing_details
    assert.equal(currentMembershipFormat(f),format)
    assert.deepEqual([f.billing_interval,t.billing_mode,t.duration_unit,t.duration_count,t.session_count],
      [interval,mode,unit,length,visits])
    assert.equal(t.cancel_mode,'period_end')
    assert.equal(t.pause_mode,'disabled')
    assert.equal(t.promotion,format==='fixed_package'?'package':'none')
  }
})
test('changing product never reuses a recurring price and restoring recovers all prior payment terms',()=>{
  const f=editMembership({id:4,monthly_price:1199,billing_interval:'yearly',listing_details:{
    type:'course',billing_mode:'automatic',promotion:'trial',trial_days:14,trial_policy:'expires',audience_group:'adults_female'}})
  const snapshot=captureMembershipTerms(f)
  changeMembershipFormat(f,'time_pass')
  assert.equal(f.monthly_price,'')
  assert.equal(f.listing_details.promotion,'none')
  f.monthly_price=35
  f.listing_details.duration_count=14
  const pass=captureMembershipTerms(f)
  changeMembershipFormat(f,'course',snapshot)
  assert.equal(f.monthly_price,1199)
  assert.equal(f.billing_interval,'yearly')
  assert.equal(f.listing_details.trial_days,14)
  assert.equal(f.listing_details.trial_policy,'expires')
  assert.equal(f.listing_details.audience_group,'adults_female')
  changeMembershipFormat(f,'time_pass',pass)
  assert.equal(f.monthly_price,35)
  assert.equal(f.listing_details.duration_count,14)
  f.listing_details.cancel_mode='immediate'
  assert.equal(membershipPayload(f,'QAR',false).listing_details.cancel_mode,'immediate')
})
test('each prepaid pass has valid access, old descriptive types preserve their intervals and fees',()=>{
  const f=editMembership({id:8,location_id:24,name:'Court',sport_category:'Padel',billing_interval:'monthly',monthly_price:80,listing_details:{type:'pack',billing_mode:'manual'}})
  assert.equal(currentMembershipFormat(f),'custom')
  assert.equal(stepIssue('details',f,'QAR'),'')
  assert.equal(membershipPayload(f,'QAR',false).billing_interval,'monthly')
  changeMembershipFormat(f,'time_pass')
  for(const unit of ['days','weeks','months']) {
    Object.assign(f.listing_details,{duration_unit:unit,duration_count:14})
    assert.equal(stepIssue('details',f,'QAR'),'')
  }
  f.listing_details.duration_count=null
  assert.match(stepIssue('details',f,'QAR'),/access length/)
  changeMembershipFormat(f,'drop_in')
  f.listing_details.session_count=2
  assert.match(stepIssue('details',f,'QAR'),/one admission/)
  changeMembershipFormat(f,'pack')
  f.listing_details.session_count=0
  assert.match(stepIssue('details',f,'QAR'),/visits/)
})
test('percentage offers derive each checkout price in collectible units and survive reopening',()=>{
  assert.equal(percentagePrice(20.02,25,'QAR'),15.01)
  assert.equal(percentagePrice(101,50,'JPY'),50)
  assert.equal(percentagePrice(1.01,50,'KWD'),0.50)
  for(const pct of [0,100,-1,12.345,'']) assert.equal(percentagePrice(100,pct,'AUD'),null)
  const f=editMembership({monthly_price:200,billing_interval:'monthly',listing_details:{
    billing_mode:'automatic',promotion:'offer',offer_percent:25,offer_price:5,offer_cycles:2}})
  const body=()=>membershipPayload(f,'QAR',false)
  assert.equal(body().listing_details.offer_price,150)
  assert.equal(stepIssue('pricing',body(),'QAR'),'')
  f.monthly_price=120
  assert.equal(body().listing_details.offer_price,90)
  assert.equal(editMembership(body()).listing_details.offer_percent,25)
  f.listing_details.offer_percent=null
  assert.equal(body().listing_details.offer_price,5)
  f.listing_details.offer_percent=110
  assert.match(stepIssue('pricing',body(),'QAR'),/discount/)
  f.listing_details.promotion='none'
  assert.equal(body().listing_details.offer_percent,null)
})
test('the staff register calculates the inclusive access date and keeps open-ended visits available',()=>{
  const end=(start,count,unit)=>passEndsOn(start,{duration_count:count,duration_unit:unit})
  assert.equal(end('2026-12-03',1,'days'),'2026-12-03')
  assert.equal(end('2026-12-03',14,'days'),'2026-12-16')
  assert.equal(end('2026-12-03',2,'weeks'),'2026-12-16')
  assert.equal(end('2028-01-31',1,'months'),'2028-02-28')
  assert.equal(end('2026-12-03',null,null),'')
  assert.equal(end('',1,'months'),'')
  assert.match(passCancellation({cancel_mode:'immediate',session_count:3}),/forfeits unused visits/)
  assert.match(passCancellation({cancel_mode:'period_end',session_count:3}),/keep all unused visits/)
  assert.match(passCancellation({cancel_mode:'period_end',session_count:3,duration_unit:'days'}),/until the pass expires/)
})
test('a draft may retain the specified discount before the venue and base price are chosen',()=>{
  const f=editMembership({name:'Unfinished'})
  changeMembershipFormat(f,'ongoing')
  Object.assign(f.listing_details,{promotion:'offer',offer_percent:25})
  const draft=membershipPayload(f,'',true)
  assert.equal(draft.monthly_price,0)
  assert.equal(draft.listing_details.offer_price,null)
  assert.equal(draft.listing_details.offer_percent,25)
  assert.equal(draft.currency,'')
})
test('staff actions preserve the access and pause policies that were sold for a fixed course or pass',()=>{
  const m={status:'active',effective_status:'active',ends_on:'2027-01-31',access_terms:{access_type:'course_pass',pause_mode:'allowed',cancel_mode:'immediate'}}
  const day='2027-01-15'
  assert.deepEqual(passActions(m,day),{pause:true,resume:false,cancel:true})
  m.status=m.effective_status='paused'
  assert.deepEqual(passActions(m,day),{pause:false,resume:true,cancel:true})
  assert.deepEqual(passActions(m,'2027-02-01'),{})
  m.status=m.effective_status='active'
  m.access_terms.access_type='session_pack'
  m.access_terms.cancel_mode='period_end'
  assert.deepEqual(passActions(m,day),{pause:false,resume:false,cancel:false})
  m.effective_status='exhausted'
  assert.deepEqual(passActions(m,day),{})
})

test('new listings start with automatic renewal and All levels, while existing manual plans keep their terms',()=>{
  assert.equal(editMembership({location_id:24}).listing_details.billing_mode,'automatic')
  assert.equal(editMembership().listing_details.level,'All levels')
  assert.equal(editMembership({id:10,billing_interval:'monthly'}).listing_details.billing_mode,'manual')
  assert.equal(editMembership({id:11,listing_details:{level:'Advanced'}}).listing_details.level,'Advanced')
})

test('new automatic trials default to a saved-card renewal, even on a listing that previously had no trial',()=>{
  for (const source of [{}, {id:1,billing_interval:'weekly',listing_details:{promotion:'none',billing_mode:'automatic',trial_policy:'expires'}}]) {
    const f=editMembership(source)
    assert.equal(membershipPayload(f,'QAR',true).listing_details.trial_policy,'expires')
    f.listing_details.promotion='trial'
    assert.equal(membershipPayload(f,'QAR',false).listing_details.trial_policy,'auto_charge')
    f.listing_details.trial_policy='expires'
    assert.equal(editMembership(membershipPayload(f,'QAR',true)).listing_details.trial_policy,'expires')
  }
})

test('editing or duplicating saved trial terms preserves both explicit choices and historic opt-in defaults',()=>{
  for(const [stored,expected] of [[undefined,'expires'],[null,'expires'],['expires','expires'],['auto_charge','auto_charge']]){
    for(const id of [8,null]){
      const f=editMembership({id,billing_interval:'yearly',listing_details:{billing_mode:'automatic',promotion:'trial',trial_days:7,trial_policy:stored}})
      assert.equal(f.listing_details.trial_policy,expected)
      assert.equal(membershipPayload(f,'QAR',false).listing_details.trial_policy,expected)
    }
  }
})

test('manual or session billing never submits a trial conversion, including unfinished drafts',()=>{
  const f=editMembership({})
  f.listing_details.promotion='trial'
  f.listing_details.billing_mode='manual'
  assert.equal(membershipPayload(f,'QAR',true).listing_details.trial_policy,'expires')
  f.listing_details.billing_mode='automatic'
  assert.equal(membershipPayload(f,'QAR',true).listing_details.trial_policy,'auto_charge')
  f.billing_interval='session'
  assert.equal(membershipPayload(f,'QAR',false).listing_details.trial_policy,'expires')
})

test('coach profiles and reordered cover photos preserve existing data, while an explicit off clears the profile',()=>{
  const f=editMembership({id:7,coach_name:'Amal',photo_url:'cover',images:[{url:'pool'},{url:'cover'},'pool',null,{}],listing_details:{coach_photo_url:'portrait',coach_message:'Welcome'}})
  assert.equal(f.listing_details.coach_enabled,true)
  assert.deepEqual(f.images,['cover','pool'])
  assert.equal(membershipPayload(f,'QAR',true).coach_name,'Amal')
  f.listing_details.coach_enabled=false
  const hidden=membershipPayload(f,'QAR',false)
  assert.equal(hidden.coach_name,'')
  assert.equal(hidden.listing_details.coach_photo_url,null)
  assert.equal(hidden.listing_details.coach_message,null)
})

test('fixed-term package validates each payable price, end policy and active payment choices',()=>{
 const f=editMembership({id:3,billing_interval:'monthly',monthly_price:100,listing_details:{
    billing_mode:'automatic',promotion:'package',package_payments:'both',package_months:4,package_monthly_price:85,package_upfront_price:300,package_cancel:'period_end',commitment_months:6}})
 const terms=f.listing_details
 const body=()=>membershipPayload(f,'QAR',false)
 const issue=()=>stepIssue('pricing',body(),'QAR')
 assert.equal(issue(),'')
 assert.equal(body().listing_details.commitment_months,null)
 terms.package_monthly_price=100
 assert.match(issue(),/discounted monthly payment/)
 terms.package_monthly_price=85
 terms.package_upfront_price=399.995
 assert.match(issue(),/upfront price/)
 terms.package_upfront_price=400
 assert.match(issue(),/upfront price/)
 terms.package_payments='monthly'
 assert.equal(issue(),'')
 assert.equal(body().listing_details.package_upfront_price,null)
 terms.package_upfront_price=320
 terms.package_payments='upfront'
 assert.equal(body().listing_details.package_cancel,'term_end')
 assert.equal(body().listing_details.package_monthly_price,null)
 terms.promotion='none'
 assert.ok(!Object.hasOwn(body().listing_details,'package_months'))
})

test('the pricing step checks the regular price, selected offer and cancellation terms before leaving the same page', () => {
  assert.deepEqual(steps.map(step => step.id), ['details','pricing','access','schedule','review'])
  assert.equal(steps.find(step => step.id === 'pricing').title, 'Pricing & policies')
  const form = editMembership({monthly_price:100, listing_details:{billing_mode:'automatic', promotion:'none',
    offer_price:150, trial_days:100, package_months:40, commitment_months:3}})
  const issue = () => stepIssue('pricing', membershipPayload(form,'QAR',false),'QAR')
  assert.equal(issue(), '')
  form.listing_details.promotion = 'trial'
  assert.match(issue(), /trial/)
  form.listing_details.trial_days = 7
  assert.equal(issue(), '')
  form.listing_details.promotion = 'offer'
  assert.match(issue(), /offer price/)
  form.listing_details.offer_price = 70
  form.listing_details.offer_cycles = 3
  assert.equal(issue(), '')
  form.listing_details.commitment_months = 25
  assert.match(issue(), /commitment/)
  form.listing_details.commitment_months = 3
  form.monthly_price = ''
  assert.match(issue(), /regular price/)
})

test('saved session and calendar-month trial drafts keep their displayed access and trial terms', () => {
  const form = editMembership({id:5, monthly_price:80, billing_interval:'session', listing_details:{
    billing_mode:'automatic', promotion:'trial', trial_months:1, trial_days:14, trial_policy:'expires', session_count:8}})
  const payload = membershipPayload(form,'QAR',true)
  assert.equal(payload.listing_details.billing_mode,'manual')
  assert.equal(payload.listing_details.session_count,8)
  assert.equal(payload.listing_details.trial_days,null)
  assert.equal(payload.listing_details.trial_months,1)
  assert.equal(payload.listing_details.trial_policy,'expires')
  assert.equal(stepIssue('pricing',payload,'QAR'),'')
  assert.equal(form.listing_details.trial_days,14)
})

test('legacy zero commitments mean no minimum, while an explicitly enabled commitment needs a count', () => {
  const source = {id:7,monthly_price:90,billing_interval:'monthly',listing_details:{billing_mode:'automatic',promotion:'offer',offer_price:70,commitment_months:'0'}}
  const form = editMembership(source)
  const terms = form.listing_details
  assert.equal(terms.commitment_months,null)
  assert.equal(terms.offer_cycles,1)
  assert.equal(stepIssue('pricing',form,'QAR'),'')
  for (const incomplete of ['',0,'0']) {
    terms.commitment_months = incomplete
    assert.match(stepIssue('pricing',membershipPayload(form,'QAR',false),'QAR'), /commitment/)
  }
  terms.commitment_months = 1
  assert.equal(stepIssue('pricing',form,'QAR'),'')
})
test('preserves optional ordered coach profiles, supports removing the first, and detects empty published rows', () => {
  const profiles = [
    {name:'Dana', message:'Welcome', photo_url:''},
    {name:'', message:'Check in at reception.', photo_url:''},
    {name:'', message:'', photo_url:'https://example.org/portrait.jpg'},
  ]
  const form = editMembership({id:1, coach_name:'Legacy name', listing_details:{coach_enabled:true, coaches:profiles}})
  assert.deepEqual(form.listing_details.coaches, profiles)
  assert.equal(stepIssue('access', form, 'QAR'), '')
  form.listing_details.coaches.shift()
  const payload = membershipPayload(form, 'QAR', false)
  assert.equal(payload.coach_name, '')
  assert.equal(payload.listing_details.coach_message, 'Check in at reception.')
  assert.deepEqual(payload.listing_details.coaches, profiles.slice(1))
  form.listing_details.coaches.push({name:'', message:' ', photo_url:''})
  assert.match(stepIssue('access', form, 'QAR'), /coach 3/)
  form.listing_details.coach_enabled=false
  assert.deepEqual(membershipPayload(form, 'QAR', false).listing_details.coaches, [])
})
