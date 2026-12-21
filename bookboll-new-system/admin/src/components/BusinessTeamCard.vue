<script setup>
import { computed, ref } from 'vue'
import { Globe, MapPin, ArrowUpRight, Percent, Layers, LogIn, Ellipsis, ChevronDown, Plus, Phone, MessageCircle, Pencil, KeyRound, Trash2, Crown, Copy, UsersRound } from 'lucide-vue-next'
import BusinessPaymentPermission from './BusinessPaymentPermission.vue'
import { roleLabel } from '../lib/permissions.js'
import { ownerAccessWarning } from '../lib/businessTeam.js'
const props=defineProps({ group:Object, expanded:Boolean, superadmin:Boolean, currentUserId:[Number,String], website:String, country:String, premium:Boolean, scopeLabel:Function, lastSeen:Function })
defineEmits(['toggle','invite','assign','edit','security','remove','plan','fees','contact','copyWebsite','copyPhone','support'])
const initials = name => (name || '?').split(' ').map(s=>s[0]).slice(0,2).join('').toUpperCase()
const blocked = member => ownerAccessWarning(member,props.group.staff,props.currentUserId)
const businessStatus = status => ({active:'Active',approved:'Active',pending:'Pending',suspended:'Suspended',rejected:'Not approved',inactive:'Inactive'}[status] || 'Unknown')
const p = computed(() => props.group.provider)
const name = computed(() => p.value.business_name || p.value.full_name || 'Unnamed business')
const siteLabel = computed(() => p.value.brand_enabled ? 'Open website' : 'Preview draft site')
const cityNames = computed(() => p.value.cities.map(c => c.name).join(', '))
const joined = computed(() => {
  const date = new Date(p.value.created_at)
  if (!p.value.created_at || Number.isNaN(date.getTime())) return ''
  return date.toLocaleDateString('en-GB', {day:'numeric',month:'short',year:'numeric',timeZone:'UTC'})
})
const listingBreakdown = computed(() => {
  const {venue_count, venue_listing_count, membership_listing_count, listing_count} = p.value
  if (listing_count == null) return 'Listing count unavailable'
  return [venue_count+' venue'+(venue_count===1?'':'s'), venue_listing_count+' booking listing'+(venue_listing_count===1?'':'s'),
    membership_listing_count+' membership listing'+(membership_listing_count===1?'':'s')].join(' · ')
})
// Imported businesses keep their public URLs. Preview has its own copy of the uploads.
const logo = computed(() => {
  const url = p.value.brand_logo_url || ''
  return import.meta.env.VITE_PAYMENTS_PREVIEW === 'true'
    ? url.replace(/^https:\/\/backend\.bookboll\.com\/storage\/uploads\//i, '/storage/uploads/')
    : url
})
const failedLogo = ref('')
const more = ref(false)
</script>
<template>
  <article class="business-entry" :class="{expanded}" :aria-label="group.provider.business_name">
    <div class="business-summary">
      <button class="business-heading" :aria-expanded="expanded" :aria-controls="'business-team-'+p.business_id" @click="$emit('toggle')">
        <span class="business-symbol" :data-tone="p.business_id % 4">
          <img v-if="logo && failedLogo !== logo" :key="logo" :src="logo" alt="" referrerpolicy="no-referrer" @error="failedLogo=logo" />
          <span v-else>{{ initials(name) }}</span>
        </span>
        <span class="identity"><strong>{{ name }}</strong><small>{{ p.username ? '@'+p.username : 'Business #'+p.business_id }}</small></span>
      </button>
      <div class="biz-location">
        <MapPin :size="14" aria-hidden="true" />
        <span v-if="p.cities.length">{{ p.cities[0].name }}<b v-if="p.cities.length>1" :title="cityNames"> +{{ p.cities.length-1 }}</b></span>
        <span v-else>{{ country || 'Location unknown' }}</span>
        <small v-if="p.cities.length && country">{{ country }}</small>
      </div>
      <div class="biz-listings" :title="listingBreakdown">
        <strong>{{ p.listing_count ?? '—' }}</strong><small class="listing-label">Listings</small>
        <small class="venue-count" v-if="p.venue_count!=null">{{ p.venue_count }} {{ p.venue_count===1?'venue':'venues' }}</small>
      </div>
      <div class="biz-team">
        <strong>{{ group.staff.length }}</strong>
        <small class="team-label">Team</small>
        <button v-if="superadmin && !p.owner_count" class="add-owner" @click="$emit('invite')">Add owner</button>
        <small v-else class="owner-count" :class="{warn:!p.active_owner_count}">{{ p.active_owner_count ? p.owner_count + (p.owner_count===1?' owner':' owners') : 'Needs owner' }}</small>
      </div>
      <div class="biz-joined"><time :datetime="joined ? p.created_at : undefined">{{ joined || '—' }}</time><small>Joined</small></div>
      <div class="biz-status">
        <router-link v-if="superadmin && p.business_status==='pending'" :to="{path:'/approvals',query:{type:'business',review:p.business_id}}" class="state pending" :aria-label="'Review business '+name">Review <ArrowUpRight :size="13"/></router-link>
        <span v-else class="state" :class="p.business_status">{{ businessStatus(p.business_status) }}</span>
        <small :class="{premium}" :title="premium && p.plan_override_expires_on ? 'Premium through '+p.plan_override_expires_on : ''">
          <Crown v-if="premium" :size="13"/>{{ premium ? 'Premium' : 'Free' }}
        </small>
      </div>
      <div class="business-actions">
        <button class="team-toggle" :aria-expanded="expanded" :aria-controls="'business-team-'+p.business_id" :aria-label="(expanded?'Close':'Manage')+' team for '+name" @click="$emit('toggle')">
          <UsersRound :size="16"/>{{ expanded ? 'Close' : 'Team' }}<ChevronDown :size="14" :class="{rotated:expanded}" />
        </button>
        <a v-if="website" :href="website" target="_blank" rel="noopener" :aria-label="siteLabel+' for '+name" :title="siteLabel"><Globe :size="17"/><span class="site-dot" v-if="p.brand_enabled"></span><span class="tool-name">{{p.brand_enabled?'Site':'Preview'}}</span></a>
        <button v-if="superadmin" :aria-label="'Log in as business '+name" title="Log in as business" @click="$emit('support')"><LogIn :size="17"/><span class="tool-name">Log in</span></button>
        <button :aria-expanded="more" :aria-controls="'business-options-'+p.business_id" :aria-label="'More actions for '+name" title="More actions" @click="more=!more"><Ellipsis :size="18"/></button>
      </div>
    </div>
    <section v-if="more" :id="'business-options-'+p.business_id" class="business-options" aria-label="Business options" @keydown.esc="more=false">
      <div class="more-info">
        <span v-if="p.cities.length>1"><MapPin :size="14"/>{{ cityNames }}</span>
        <span v-if="p.listing_count || p.venue_count"><Layers :size="15"/>{{ listingBreakdown }}</span>
        <span v-if="website"><Globe :size="14"/>Website {{ p.brand_enabled?'published':'draft' }}</span>
        <span v-if="premium && p.plan_override==='premium'">Complimentary plan {{ p.plan_override_expires_on ? 'through '+p.plan_override_expires_on : '' }}</span>
      </div>
      <div class="more-tools">
        <template v-if="p.contact">
          <a :href="p.contact.call"><Phone :size="14" /><span dir="ltr">{{ p.contact.phone }}</span></a>
          <button aria-label="Copy phone" title="Copy phone" @click="$emit('copyPhone')"><Copy :size="14"/></button>
          <a :href="p.contact.whatsapp" target="_blank" rel="noopener"><MessageCircle :size="14"/>WhatsApp</a>
        </template>
        <button v-if="superadmin" @click="$emit('contact')"><Phone :size="14"/>{{p.contact?'Edit phone':p.phone?'Fix phone number':'Add business phone'}}</button>
        <button v-if="website" @click="$emit('copyWebsite')"><Copy :size="14"/>Copy website link</button>
        <button v-if="superadmin" @click="$emit('plan')"><Crown :size="14"/>Manage plan</button>
        <button v-if="superadmin" @click="$emit('fees')"><Percent :size="14"/>Transaction fees</button>
        <button @click="$emit('assign')"><UsersRound :size="14"/>Move platform account here</button>
      </div>
      <BusinessPaymentPermission v-if="superadmin && p.business_id" :business-id="p.business_id" />
    </section>
    <section v-if="expanded" :id="`business-team-${group.provider.business_id}`" class="business-team-panel">
      <div class="business-team-toolbar"><div><h3>Owners &amp; staff</h3><p>Owners share full access. Staff follow their assigned permissions.</p></div><button v-if="superadmin || group.provider.owner_count" class="btn btn-sm btn-primary" @click="$emit('invite')"><Plus :size="14" />{{ superadmin ? 'Add owner or staff' : 'Add staff' }}</button></div>
      <div v-if="!group.provider.active_owner_count" class="owner-attention">This business needs an active owner to manage its team and website.</div>
      <table v-if="group.staff.length" class="business-members">
        <thead><tr><th>Person</th><th>Venue access</th><th>Sign-in</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody><tr v-for="member in group.staff" :key="member.id">
          <td><div class="member-person"><span class="member-avatar" :class="{owner:member.role==='provider_admin'}">{{ initials(member.full_name) }}</span><div><strong>{{ member.full_name }}<small v-if="String(member.id)===String(currentUserId)" class="you-label">You</small></strong><span class="member-email">{{ member.email }}</span><div class="member-labels"><span class="badge" :class="member.role==='provider_admin'?'badge-info':'badge-neutral'">{{ roleLabel(member.role) }}</span><small v-if="member.is_primary_owner" title="Contact label only. Every owner has the same access.">Primary contact</small></div></div></div></td>
          <td class="member-scope" data-label="Venue access">{{ scopeLabel(member) }}</td>
          <td data-label="Sign-in"><span class="badge" :class="member.status==='active'?'badge-success':'badge-neutral'">{{member.status==='active'?'Active':member.status==='blocked'?'Blocked':'Inactive'}}</span><small class="member-last-seen">{{ member.last_login ? lastSeen(member.last_login) : 'Never signed in' }}</small></td>
          <td class="member-actions"><button v-if="member.role !== 'provider_admin' || superadmin" class="btn btn-sm btn-secondary" :aria-label="'Edit access for '+member.full_name" @click="$emit('edit',member)"><Pencil :size="13" />Edit access</button>
            <details v-if="superadmin || member.role!=='provider_admin'" class="member-more"><summary :aria-label="'More actions for '+member.full_name">More<ChevronDown :size="13" /></summary><div>
              <button v-if="superadmin && String(member.id)!==String(currentUserId)" @click="$emit('security',member)"><KeyRound :size="14" />Password &amp; security</button>
              <button v-if="member.role!=='provider_admin' || superadmin" :disabled="!!blocked(member)" :title="blocked(member)" @click="$emit('remove',member)"><Trash2 :size="14" />Remove team access</button>
              <small v-if="blocked(member)">{{blocked(member)}}</small>
            </div></details>
          </td>
        </tr></tbody>
      </table>
      <p v-else class="business-team-empty">Start by adding an owner. You can add managers and staff afterward.</p>
    </section>
  </article>
</template>
<style scoped>
.business-entry { border-top:1px solid var(--border); color:var(--text); font-size:13px; line-height:1.45; min-width:0; }
.business-entry:last-child { border-radius:0 0 14px 14px; }
.business-entry:hover { background:color-mix(in srgb,var(--surface-hover) 50%,var(--surface)); }
.business-entry.expanded { background:color-mix(in srgb,var(--primary-soft) 55%,var(--surface)); box-shadow:inset 3px 0 var(--primary); }
.business-summary > * { min-width:0; }
.business-summary button,.business-options button {
  font:inherit; padding:0; border:0; background:none; color:inherit; cursor:pointer;
}
.business-heading { display:flex; align-items:center; gap:12px; text-align:start; }
.business-heading:hover strong { color:var(--primary-ink); }
.identity,.biz-location { min-width:0; overflow-wrap:anywhere; }
.identity strong { font-size:14px; line-height:1.4; font-weight:650; }
.business-summary small { display:block; font-size:12px; color:var(--text-muted); margin-top:3px; }
.business-symbol {
  flex:none; width:42px; height:42px; border-radius:12px; color:var(--info-ink); background:var(--info-bg);
  display:grid; place-items:center; font-size:14px; font-weight:700; overflow:hidden;
}
.business-symbol[data-tone="1"] { color:var(--purple-ink); background:var(--purple-bg); }
.business-symbol[data-tone="2"] { color:var(--positive-ink); background:var(--positive-bg); }
.business-symbol[data-tone="3"] { color:var(--warning-ink); background:var(--warning-bg); }
.business-symbol img { width:42px; height:42px; object-fit:contain; background:#fff; border:1px solid var(--border); border-radius:inherit; padding:2px; }
.biz-location svg,.biz-listings .listing-label,.tool-name,.biz-team .team-label,.biz-joined small { display:none; }
.biz-location b,.business-summary .add-owner { font-size:12px; color:var(--primary-ink); font-weight:600; }
.biz-listings strong,.biz-team strong { font-variant-numeric:tabular-nums; font-size:14px; display:block; }
.biz-status .state,.biz-status small { display:flex; align-items:center; gap:5px; width:fit-content; }
.biz-status .state { padding:3px 8px; font-size:11.5px; font-weight:600; border-radius:7px; color:var(--text-secondary); background:var(--surface-hover); text-decoration:none; }
.biz-status .active,.biz-status .approved { color:var(--positive-ink); background:var(--positive-bg); }
.biz-status .active:before,.biz-status .approved:before { content:''; height:6px; width:6px; background:currentColor; border-radius:50%; }
.biz-status .pending { color:var(--warning-ink); background:var(--warning-bg); }
.biz-status a:hover,.business-summary .add-owner:hover { text-decoration:underline; }
.biz-status .suspended,.biz-status .rejected { color:var(--danger-ink); background:var(--danger-bg); }
.biz-status small { padding-inline:4px; }
.biz-status .premium { color:var(--purple-ink); }
.biz-team .warn { color:var(--warning-ink); }
.business-actions,.more-tools,.more-info { display:flex; align-items:center; gap:6px; }
.business-actions { justify-content:flex-end; }
.business-actions > :is(button,a),.more-tools > :is(button,a) {
  display:inline-flex; align-items:center; justify-content:center; gap:6px; border-radius:8px;
  min-width:32px; min-height:34px; color:var(--text-secondary); text-decoration:none; position:relative;
}
.business-actions .team-toggle,.business-actions > button[aria-expanded=true] {
  padding-inline:8px; background:var(--primary-soft); color:var(--primary-ink); font-size:12px; font-weight:600;
}
.business-actions .team-toggle { gap:5px; flex:none; }
.business-actions > :is(button,a):hover,.more-tools > :is(button,a):hover { background:var(--surface-hover); color:var(--primary-ink); }
.business-actions .team-toggle:hover,.business-actions .team-toggle[aria-expanded=true] { background:var(--primary); color:white; }
.site-dot { width:8px; height:8px; background:var(--positive-ink); border:1px solid var(--surface); position:absolute; top:6px; right:6px; border-radius:50%; }
.rotated { transform:rotate(180deg); }
.business-options { padding:16px 18px; border-block-start:1px dashed var(--border-strong); background:var(--bg); }
.more-info,.more-tools { flex-wrap:wrap; }
.more-info { font-size:12px; color:var(--text-secondary); gap:8px 18px; margin-bottom:12px; }
.more-info span { display:inline-flex; align-items:center; gap:6px; overflow-wrap:anywhere; }
.more-tools > :is(button,a) { border:1px solid var(--border); background:var(--surface); padding:7px 10px; font-size:12px; font-weight:550; }
@container directory (max-width:965px) {
  .business-entry,.business-entry:last-child { border:1px solid var(--border); background:var(--surface); border-radius:12px; }
  .business-heading { grid-area:name; }
  .biz-status { grid-area:status; justify-self:end; }
  .biz-status > * { margin-inline-start:auto; }
  .biz-location { grid-area:location; display:flex; gap:5px; align-items:center; color:var(--text-muted); font-size:12px; }
  .biz-location svg { display:block; flex:none; }
  .biz-location small { display:inline; margin:0; }
  .biz-location small:before { content:'· '; }
  .biz-listings { grid-area:listings; }
  .biz-team { grid-area:team; }
  .biz-joined { grid-area:joined; }
  .biz-listings .listing-label,.biz-team .team-label,.biz-joined small { display:block; }
  .biz-listings .venue-count,.site-dot { display:none; }
  .tool-name { display:inline; font-size:12px; }
  .biz-team .owner-count:not(.warn) { display:none; }
  .biz-team:has(.warn,.add-owner) .team-label { display:none; }
  .business-actions { grid-area:actions; border-top:1px solid var(--border); padding-top:10px; gap:12px; }
  .business-actions > :is(button,a),.more-tools > :is(button,a) { min-width:40px; min-height:40px; }
  .business-actions .team-toggle { margin-inline-end:auto; gap:8px; padding-inline:16px; }
}
@container directory (min-width:706px) and (max-width:965px) {
  .business-actions { border:0; padding:0; }
  .business-actions .team-toggle { margin:0; }
  .biz-location { padding-inline-start:54px; }
}
@container directory (max-width:705px) {
  .business-heading { gap:9px; }
  .business-actions { gap:12px; }
  .business-actions .team-toggle { padding-inline:10px; }
  .biz-joined { text-align:end; }
  .biz-listings small,.biz-team small,.biz-joined small { font-size:11px; }
  .biz-location { flex-wrap:wrap; }
}
.business-team-panel{border-top:1px solid var(--border);background:var(--bg);border-radius:0 0 12px 12px}.business-team-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 20px}.business-team-toolbar h3{font-size:14px;margin:0}.business-team-toolbar p{font-size:12px;color:var(--text-muted);margin:5px 0 0}.owner-attention{margin:0 20px 16px;padding:12px;background:var(--warning-bg);color:var(--warning-ink);border-radius:8px;font-size:13px}.business-members{width:100%;border-collapse:collapse;table-layout:auto}.business-members th{text-align:left;font-size:12px;font-weight:500;padding:10px 20px;border-block:1px solid var(--border);color:var(--text-muted);text-transform:none;letter-spacing:normal}.business-members td{padding:16px 20px;border-bottom:1px solid var(--border);vertical-align:middle}.member-person{display:flex;align-items:flex-start;gap:10px;min-width:180px}.member-person strong{display:block;font-size:13px;line-height:1.5;overflow-wrap:anywhere}.member-avatar{width:28px;height:28px;flex-shrink:0;display:grid;place-items:center;font-size:10px;border-radius:50%;background:var(--surface-hover);color:var(--text-muted)}.member-avatar.owner{background:var(--primary-soft);color:var(--primary-ink)}.member-email{display:block;font-size:12px;color:var(--text-muted);overflow-wrap:anywhere;max-width:300px}.member-labels{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:8px}.member-labels small,.member-last-seen{font-size:11px;color:var(--text-muted)}.you-label{font-size:11px;color:var(--text-muted);font-weight:400;margin-left:8px}.member-last-seen{display:block;margin-top:6px;white-space:nowrap}.member-scope{font-size:12px;color:var(--text-muted);max-width:190px}.member-actions{width:145px}.member-actions>.btn{white-space:nowrap}.member-more{margin-top:7px;position:relative;font-size:12px}.member-more summary{display:inline-flex;gap:5px;align-items:center;cursor:pointer;color:var(--text-muted);padding:4px}.member-more>div{position:absolute;right:0;top:100%;z-index:8;min-width:225px;max-width:270px;padding:8px;background:var(--surface);border:1px solid var(--border);border-radius:8px;box-shadow:0 6px 18px #0002}.member-more button{display:flex;align-items:center;gap:8px;width:100%;border:0;background:none;color:var(--text);padding:10px;text-align:left;font-size:12px;border-radius:5px;cursor:pointer}.member-more button:hover{background:var(--surface-hover)}.member-more button:disabled{opacity:.5;cursor:not-allowed}.member-more small{display:block;padding:4px 10px;color:var(--text-muted);line-height:1.5}.business-team-empty{padding:16px 20px;margin:0;color:var(--text-muted);font-size:13px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}button:focus-visible,a:focus-visible,summary:focus-visible{outline:2px solid var(--primary);outline-offset:3px}
@container directory (max-width:355px) {
  .tool-name { display:none; }
}
@container directory (max-width:780px){.business-team-toolbar{padding:16px;align-items:flex-start;flex-direction:column}.business-members,.business-members tbody,.business-members tr,.business-members td{display:block;width:auto}.business-members thead{display:none}.business-members tr{padding:14px 16px;border-top:1px solid var(--border)}.business-members td{border:0;padding:5px 0}.member-person{min-width:0}.member-scope{max-width:none}.member-email{max-width:none}.member-actions{display:flex!important;align-items:center;gap:14px;position:relative}.member-more{margin-top:0;position:static}.member-more>div{right:0;left:auto}.member-last-seen{display:inline-block;margin-left:9px}.business-members td[data-label]::before{content:attr(data-label) ': ';color:var(--text-muted);font-size:12px}.business-team-toolbar p{max-width:40ch}}
</style>
