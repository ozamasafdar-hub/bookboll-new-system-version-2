export const reviewFields = {
  name:['Name','overview'], description:['Description','overview'], sport_category:['Sport','overview'], category:['Category','overview'],
  business_types:['Business types','overview'], username:['Business username','overview'], country_name:['Country','location'], city_name:['City','location'],
  phone:['Phone','contact'], contact_phone:['Contact number','contact'], coach_name:['Coach','contact'], address:['Address','location'], venue_name:['Venue','location'],
  maps_url:['Map','location'], timezone:['Time zone','location'], currency:['Currency','pricing'], base_price:['Price per booking','pricing'],
  monthly_price:['Membership price','pricing'], joining_fee:['Joining fee','pricing'], billing_interval:['Billing interval','pricing'],
  slot_duration:['Booking length','schedule'], buffer_time:['Time between bookings','schedule'], start_time_mode:['Start times','schedule'],
  fixed_start_times:['Fixed start times','schedule'], custom_slots:['Custom times','schedule'], capacity:['Capacity','overview'],
  max_bookings_per_slot:['Bookings per time slot','overview'], listing_type:['Booking type','overview'],
  schedule_description:['Schedule','schedule'], day_of_week_mask:['Class days','schedule'], session_time:['Class time','schedule'],
  session_duration_minutes:['Class duration','schedule'], sessions_per_week:['Classes per week','schedule'], start_date:['Start date','schedule'], end_date:['End date','schedule'],
  program_type:['Membership type','overview'], free_trial_days:['Trial days','pricing'], free_trial_sessions:['Trial classes','pricing'], discount_months:['Discount months','pricing'],
  audience:['Audience','overview'], gender_policy:['Eligibility','overview'], listing_details:['Membership terms','overview'],
  show_on_marketplace:['Bookboll marketplace','publishing'], show_on_provider_site:['Provider website','publishing'],
  photo_url:['Cover image','photos'], photos:['Gallery','photos'], images:['Gallery','photos'],
  extension_pricing:['Session extension discount','pricing'], extension_value:['Extension discount value','pricing'],
  brand_name:['Brand name','website'], brand_tagline:['Tagline','website'], brand_logo_url:['Logo','photos'], brand_enabled:['Website enabled','website'],
  brand_subdomain:['Website subdomain','website'], brand_custom_domain:['Custom domain','website'], brand_domain_status:['Domain status','website'],
  brand_languages:['Languages','website'], plan:['Business plan','overview'], brand_show_venues:['Venues on website','website'],
  brand_show_events:['Events on website','website'], brand_show_programs:['Memberships on website','website'],
}
export const groupLabels={overview:'Overview',contact:'Contact',location:'Location',pricing:'Pricing & trials',schedule:'Schedule',publishing:'Where it appears',website:'Website & branding',photos:'Photos'}
const hasData=o=>o&&typeof o==='object'&&!Array.isArray(o)&&Object.keys(o).length>0
export const submissionKind=item=>hasData(item?.pending_content)?'edit':hasData(item?.previous_snapshot)?'resubmission':'new'
export const submissionLabel=item=>({edit:'Content update',resubmission:'Resubmission',new:'New submission'}[submissionKind(item)])
export const humanLabel=key=>reviewFields[key]?.[0]||String(key).replaceAll('_',' ').replace(/^./,s=>s.toUpperCase())
function normalized(value){
  if(value===null||value===undefined||value==='')return null
  if(Array.isArray(value))return value.map(normalized)
  if(typeof value==='object')return Object.fromEntries(Object.keys(value).sort().map(k=>[k,normalized(value[k])]))
  if(typeof value==='number')return String(value)
  return value
}
export const sameReviewValue=(a,b)=>JSON.stringify(normalized(a))===JSON.stringify(normalized(b))
export function reviewComparison(item){
  if(!item)return []
  const pc=hasData(item.pending_content)?item.pending_content:{}
  const previous=hasData(item.previous_snapshot)?item.previous_snapshot:{}
  const keys=[...new Set([...Object.keys(reviewFields),...Object.keys(pc)])]
  return keys.filter(k=>Object.hasOwn(item,k)||Object.hasOwn(pc,k)).map(key=>{
    const staged=Object.hasOwn(pc,key), baseline=Object.hasOwn(previous,key)
    const before=staged?item[key]:baseline?previous[key]:item[key]
    const after=staged?pc[key]:item[key]
    return {key,label:humanLabel(key),group:reviewFields[key]?.[1]||'overview',before,after,
      changed:(staged||baseline)&&!sameReviewValue(before,after)}
  })
}
export function safeReviewUrl(value){
  if(typeof value!=='string')return ''
  if(/^\/(?!\/)/.test(value))return value
  try{const url=new URL(value);return ['https:','http:'].includes(url.protocol)?url.href:''}catch{return ''}
}
export function reviewText(value,key='',currency=''){
  if(value==null||value==='')return 'Not provided'
  if(typeof value==='boolean')return value?'Enabled':'Disabled'
  if(['base_price','monthly_price','joining_fee'].includes(key)&&Number.isFinite(Number(value)))
    return `${currency?currency+' ':''}${Number(value).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}`
  if(['slot_duration','buffer_time','session_duration_minutes'].includes(key))return `${value} minutes`
  return String(value).replaceAll('_',' ')
}
