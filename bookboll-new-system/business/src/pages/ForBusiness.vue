<script setup>
/**
 * ForBusiness.vue — the "Bookboll for Business" recruitment landing page.
 *
 * Entry point of the provider funnel: recruitment banner → THIS PAGE → /signup (account
 * creation) → website setup → first location + listing/program → provider dashboard.
 *
 * Rendered bare (meta.area = 'auth'), indexable, own useSeo (keyword-targeted at sports
 * facility owners: "booking software", "free booking website", court/padel/gym/academy terms).
 * Structured data: SoftwareApplication + FAQPage JSON-LD (passed to useSeo as an array —
 * stringified into one script tag). One keyword-rich h1; h2 per section; FAQ
 * accordion mirrored 1:1 in the FAQPage LD; crawl-links row (/venues /memberships /terms
 * /signup) above the footer. Colours are FIXED to the recruit-banner teal theme — do NOT
 * swap for --brand vars.
 *
 * Copy stays audited-accurate: loyalty is marketplace-only, deposits, wallet payouts and
 * online memberships are disclosed, steps mirror the real funnel,
 * and CTAs are auth-aware (signed-in providers see "Open my dashboard").
 */
import { ref, computed } from 'vue'
import { useSeo, faqLd } from '../lib/seo.js'
import { BRAND_APEX } from '../lib/brand.js'
import { authUser } from '../lib/auth.js'
import { adminLoginUrl, adminDashboardUrl } from '../lib/crossApp.js'
import { webBaseUrl } from '../lib/appBase.js'
import { formatFee } from '../lib/publicFeeTypes.js'
import { useBookingFees } from '../lib/bookingFees.js'
import BusinessHeader from '../components/BusinessHeader.vue'
import ListingHomes from '../components/ListingHomes.vue'
import {
  Store, Globe, Check, ArrowRight, CalendarCheck, CreditCard, Repeat, UserPlus, MapPin, Wallet, Search, ChevronDown, Palette, Link2, Smartphone, CheckCircle2,
} from 'lucide-vue-next'

// Booking percentages are live global defaults from the public settings API.
// Country/city rates can differ. Premium $588/year (lib/premium.js PREMIUM_YEARLY_TOTAL),
// custom domain = one-time fee (Brand.vue DOMAIN_FEE; price not quoted here).
// Never promise refunds; commission applies to marketplace and own-website bookings.
const { feeRates, feeLoading, feeError, loadFees } = useBookingFees()
const FAQS = [
  { q: 'How much does Bookboll cost for a sports facility?',
    a: 'Free has no setup or monthly subscription fee. Premium costs $588 per year and adds marketing and website tools. Both plans use the same transaction fee schedule for bookings and membership sales. A custom domain has a separate one-time fee.' },
  { q: 'Are booking fees the same in every country?',
    a: 'Your venue’s city or country may have its own rate. Your dashboard shows any agreed business, venue or listing override. The public fee guide shows geographic rates for online and offline transactions.', link: '/booking-fees', linkLabel: 'Check your country & city rates' },
  { q: 'What is the Bookboll 2-in-1?',
    a: 'One free account gives you two sales channels: your own branded booking website (yourclub.bookboll.com) where you can welcome your own customers, plus a listing on the Bookboll marketplace where players searching near you can discover and book your facility. Both channels share one dashboard, one calendar and shared payment records.' },
  { q: 'Do I need my own website to use Bookboll?',
    a: 'No. Bookboll gives every business a free branded booking website on its own subdomain — with hourly court booking, live availability and online payments built in. Membership listings are included free on your website. Already have a website? Embed the Bookboll booking widget or add a booking button to it instead.' },
  { q: 'Can I use my own custom domain?',
    a: 'Yes. Your free site lives at yourbrand.bookboll.com, and you can connect a custom domain like yourclub.com at any time for a one-time fee — your logo, colours and languages stay yours either way.' },
  { q: 'How do payouts work?',
    a: 'Full online booking and membership payments credit your online wallet after Bookboll’s fee and the actual Stripe processing fee. Earnings that complete the 14-day hold are eligible for a month-end payout to your bank account.' },
  { q: 'How do online deposits work?',
    a: 'The customer pays the deposit online as part of the booking price. Bookboll keeps that deposit as its fee and covers the Stripe charge. You collect the remaining balance at the venue. Your listing settings show the percentage or fixed deposit for each channel.' },
  { q: 'What can I list on Bookboll?',
    a: 'Courts and pitches for hourly rental (padel, football, tennis, basketball, badminton, volleyball and more), full venues, gyms, classes and academy memberships, activity venues like escape rooms, billiards and bowling — plus games, hangouts and tournaments hosted at your venue.' },
  { q: 'Does Bookboll support gym memberships and subscriptions?',
    a: 'Yes. Set your membership price, billing period and optional offer or trial. Membership listings are free on the Bookboll marketplace and your own website, on every plan. Manage plans, fees, classes and attendance from your dashboard. Customers join online, and their payments appear in your member register.' },
  { q: 'Does Bookboll include marketing tools?',
    a: 'Yes. You can run WhatsApp and email campaigns to customers who opted in to marketing, customise notification templates, and add your own tracking (Meta Pixel, GA4, Google Tag Manager) to your branded website. Some advanced tools — like email campaigns, promo codes and homepage banners — are part of the Premium plan ($588/year, billed annually with no free trial).' },
  { q: 'Can my team have their own accounts?',
    a: 'Yes. Invite staff with Owner, Manager or Staff roles, grant or revoke individual permissions, and scope each person to specific locations, listings or programs — so the front desk can run the calendar without touching payouts.' },
  { q: 'How long does it take to set up?',
    a: 'Create your account, verify your email, add your venue and listings in the dashboard, choose your payment methods and share your link. Online payments settle through your wallet. Customers can enrol in your memberships from the marketplace or your website.' },
  { q: 'Do my customers need to download an app?',
    a: 'No. Your booking site and the Bookboll marketplace both run in the browser on any phone or computer — customers book in a few taps.' },
]

// SoftwareApplication JSON-LD — describes the product itself; served alongside the FAQPage
// LD (useSeo stringifies the array into one valid JSON-LD script tag).
const APP_LD = {
  '@context': 'https://schema.org',
  '@type': 'SoftwareApplication',
  name: 'Bookboll for Business',
  applicationCategory: 'BusinessApplication',
  operatingSystem: 'Web',
  url: `https://business.${BRAND_APEX}/`,
  description: 'Booking software and a free branded website for sports venues, gyms and academies: hourly court rental, academy memberships, online payments, marketing tools and marketplace exposure.',
  offers: {
    '@type': 'Offer',
    price: '0',
    priceCurrency: 'USD',
    description: 'No monthly subscription on Free. Booking commissions vary by country and city. The same transaction rates apply on Free and Premium.',
  },
  publisher: { '@type': 'Organization', name: 'Bookboll', url: `https://${BRAND_APEX}/` },
}

useSeo({
  exactTitle: 'Booking Software & Free Website for Sports Venues, Gyms & Academies | Bookboll for Business',
  description: 'Free booking software for sports venues, gyms and academies: your own branded booking website, memberships, online payments and marketing tools. Booking commissions apply; Premium adds marketing and website tools.',
  path: '/',
  jsonLd: [APP_LD, faqLd(FAQS)],
})

const YEAR = new Date().getFullYear()
// Mirrors the REAL funnel: signup wizard (account → optional website) → dashboard
// (location + listing/program) → payment options → live.
const steps = [
  { icon: UserPlus, title: 'Create your account', sub: 'Choose your business address and verify your email.' },
  { icon: Globe, title: 'Set up your website', sub: 'Logo & colours — your address is already reserved. Skippable.', opt: true },
  { icon: MapPin, title: 'Add your first listing', sub: 'Venue, courts or programs — in your dashboard.' },
  { icon: Wallet, title: 'Choose payments & go live', sub: 'Set your payment options and share your link.' },
]

const siteThemes = [{name:'Ocean',color:'#245fce',pale:'#e8f0ff'},{name:'Forest',color:'#177455',pale:'#e7f4ed'},{name:'Plum',color:'#88486f',pale:'#f4eaf0'}]
const siteTheme = ref(siteThemes[0])
const activeWorkflow = ref('bookings')
const workflows = [
  { key: 'bookings', icon: CalendarCheck, title: 'Run your bookings', description: 'See availability, add walk-ins and keep every court or room on the same calendar.', items: ['Set opening hours and booking lengths', 'Offer peak-time prices and session extensions', 'Give your team access to the right locations'] },
  { key: 'payments', icon: CreditCard, title: 'Keep payments clear', description: 'Let customers pay online or pay a deposit and settle the rest when they arrive.', items: ['Show the full price before confirmation', 'Track payment status beside each booking', 'Track net earnings and monthly payouts in your online wallet'] },
  { key: 'memberships', icon: Repeat, title: 'Sell memberships online', description: 'Customers choose a subscription, pass or class pack on the marketplace or your website.', items: ['Offer free trials, introductory prices or a fixed-term package', 'Show members their payment schedule before they join', 'Track attendance and payments in your dashboard', 'Collect online by link or QR code, or record a payment collected in person'] },
]
function moveWorkflow(event,key) {
  if (!['ArrowRight','ArrowLeft','ArrowUp','ArrowDown','Home','End'].includes(event.key)) return
  event.preventDefault()
  const index = workflows.findIndex(w => w.key === key)
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? workflows.length - 1 : (index + (['ArrowRight','ArrowDown'].includes(event.key) ? 1 : -1) + workflows.length) % workflows.length
  activeWorkflow.value = workflows[next].key
  event.currentTarget.parentElement.querySelector(`#tab-${activeWorkflow.value}`)?.focus()
}
const workflow = computed(() => workflows.find(w => w.key === activeWorkflow.value))
</script>

<template>
  <div class="biz">
    <BusinessHeader how-it-works />

    <main>
      <section class="biz-hero-wrap">
        <div class="biz-hero biz-container">
          <div class="biz-hero-copy">
            <p class="biz-intro"><Store :size="18" /> Bookboll for venues, gyms &amp; academies</p>
            <h1>Your brand.<br />Your own<br />booking website.</h1>
            <p class="biz-lead">Give your business a place to call its own. Your logo, your colours and your web address — with venue bookings and payments built in.</p>
            <div class="biz-hero-actions"><a v-if="authUser" :href="adminDashboardUrl()" class="biz-button">Open dashboard <ArrowRight :size="17" /></a><router-link v-else to="/signup" class="biz-button">Create your website <ArrowRight :size="17" /></router-link><a href="#your-website" class="biz-text-link">See what you can make</a></div>
            <p class="biz-fee-note"><Check :size="15" /><span>No setup or monthly fee on Free. Find your local transaction fees. <router-link to="/booking-fees">Check local fees</router-link></span></p>
            <div class="biz-hero-benefits"><span><Globe :size="17" /> Your own website</span><span><Search :size="17" /> Marketplace reach</span><span><CalendarCheck :size="17" /> One dashboard</span></div>
          </div>
          <div class="biz-website-stage" :style="{'--site-accent':siteTheme.color,'--site-pale':siteTheme.pale}">
            <div class="biz-browser" aria-label="Example branded booking website">
              <div class="biz-browser-bar"><span class="biz-browser-dots"><i></i><i></i><i></i></span><span><Globe :size="12" /> harbourclub.bookboll.com</span><small>Example</small></div>
              <div class="biz-demo-nav"><strong><span>H</span> Harbour Club</strong><div><span>Courts</span><span>Memberships</span></div></div>
              <div class="biz-demo-hero"><div><span>A place for your next game</span><h2>Make time<br />for the court.</h2><span class="biz-demo-button">Find your next session <ArrowRight :size="13" /></span></div>
                <svg class="biz-court-art" viewBox="0 0 280 270" role="img" aria-label="Illustrated padel court"><rect width="280" height="270" fill="currentColor"/><path d="M0 230L280 150V270H0" fill="#ffffff" opacity=".06"/><g transform="translate(18 20) rotate(18 130 140)"><rect x="43" y="5" width="156" height="260" rx="2" fill="#173d4c"/><rect x="51" y="13" width="140" height="244" fill="#80cab7"/><path d="M51 74H191M51 196H191M121 13V257M51 135H191" stroke="white" stroke-width="2" fill="none"/><path d="M43 135H200" stroke="#103b40" stroke-width="8"/><path d="M43 131H200" stroke="white" stroke-width="2"/><circle cx="75" cy="104" r="7" fill="#ffe688"/><circle cx="147" cy="182" r="7" fill="white"/><circle cx="114" cy="157" r="3" fill="#d6f364"/></g></svg>
              </div>
              <div class="biz-demo-booking"><div><span class="biz-demo-date"><CalendarCheck :size="17" /></span><span><strong>Your next session</strong><small>Choose a court and a time</small></span></div><span class="biz-demo-live"><i></i> Live availability</span></div>
              <div class="biz-demo-slots"><span>9:00 AM</span><span class="chosen">10:00 AM <Check :size="12" /></span><span>11:00 AM</span><span>12:00 PM</span></div>
              <div class="biz-demo-footer"><span><CheckCircle2 :size="13" /> Online booking built in</span><span><Smartphone :size="13" /> Ready for mobile</span></div>
            </div>
            <div class="biz-theme-picker"><div><Palette :size="18" /><span>Make it yours.<small>Try a colour for this example.</small></span></div><div role="group" aria-label="Example website colour"><button v-for="theme in siteThemes" :key="theme.name" type="button" :style="{background:theme.color}" :aria-label="theme.name+' website colour'" :aria-pressed="siteTheme.name === theme.name" @click="siteTheme = theme"><Check v-if="siteTheme.name === theme.name" :size="17" /></button></div></div>
          </div>
        </div>
      </section>

      <section id="your-website" class="biz-site-section biz-container">
        <div class="biz-section-head"><div><p class="biz-section-kicker"><Globe :size="18" /> Your business, online</p><h2>A website that does<br />more than look good.</h2></div><p>Give customers one link to explore your spaces, find an available time and book with you.</p></div>
        <div class="biz-site-features"><article><Palette :size="25" /><h3>Looks like you</h3><p>Add your logo, photos and brand colours. Tell your story and show what makes your venue worth a visit.</p></article><article><Link2 :size="25" /><h3>A link of your own</h3><p>Start at <strong>yourclub.bookboll.com</strong>. Connect your own domain for a one-time fee, or embed booking on a site you already have.</p></article><article><CalendarCheck :size="25" /><h3>Open for bookings</h3><p>Customers see live availability, reserve a court or join an academy online, and choose from your enabled payment options.</p></article><article><Smartphone :size="25" /><h3>Made for every screen</h3><p>Share your link on social media or WhatsApp. Customers can book from their phone, with no app required.</p></article></div>
      </section>

      <ListingHomes :rates="feeRates" :loading="feeLoading" :error="feeError" @retry="loadFees" />

      <section id="tools" class="biz-tools biz-container">
        <div class="biz-section-head"><h2>Less admin.<br />More time for your customers.</h2><p>From the first reservation to the last check-in, keep the daily details together.</p></div>
        <div class="biz-workspace"><div class="biz-tabs" role="tablist" aria-label="Business tools"><button v-for="w in workflows" :key="w.key" :id="`tab-${w.key}`" role="tab" :aria-selected="activeWorkflow === w.key" :tabindex="activeWorkflow === w.key ? 0 : -1" @keydown="moveWorkflow($event,w.key)" :aria-controls="`panel-${w.key}`" @click="activeWorkflow = w.key"><component :is="w.icon" :size="22" /><span>{{ w.title }}</span><ArrowRight :size="17" /></button></div>
          <div :id="`panel-${workflow.key}`" class="biz-tool-detail" role="tabpanel" :aria-labelledby="`tab-${workflow.key}`"><h3>{{ workflow.title }}</h3><p>{{ workflow.description }}</p><ul><li v-for="item in workflow.items" :key="item"><Check :size="17" />{{ item }}</li></ul></div></div>
      </section>

      <section class="biz-plan-section"><div class="biz-container">
        <div class="biz-section-head"><div><p class="biz-section-kicker"><CreditCard :size="18" /> Simple plans. Clear fees.</p><h2>Start with Free.<br />Grow on your terms.</h2></div><p>Your website, marketplace presence and booking dashboard come together. Choose the plan that fits your business.</p></div>
        <aside class="biz-local-rates" aria-labelledby="local-rates-heading"><MapPin :size="24" /><div><h3 id="local-rates-heading">Booking fees vary by country and city</h3><p>Check the booking, membership and offline rates for your venue’s country and city. The same rates apply on Free and Premium.</p></div><router-link to="/booking-fees">Find your local rates <ArrowRight :size="17" /></router-link></aside>
        <p v-if="feeLoading" role="status">Loading current fees…</p><p v-if="feeError" role="alert">{{ feeError }} <button class="biz-text-link" @click="loadFees">Retry rates</button></p><div class="biz-plan-grid">
          <article class="biz-plan-card"><div class="biz-plan-top"><span class="biz-plan-label">FREE</span><span class="biz-plan-audience">For getting started</span></div><h3>$0 <small>/ month</small></h3><p class="biz-plan-description">The essentials to get online and start taking bookings.</p><ul><li><Check :size="17" />Your branded booking website</li><li><Check :size="17" />Venue bookings &amp; a shared calendar</li><li><Check :size="17" />A presence on the Bookboll marketplace</li></ul><a v-if="authUser" :href="adminDashboardUrl()" class="biz-button">Open dashboard <ArrowRight :size="17" /></a><router-link v-else to="/signup" class="biz-button">Start with Free <ArrowRight :size="17" /></router-link><small class="biz-plan-billing">No setup fee. Booking commissions apply.</small></article>
          <article class="biz-plan-card biz-plan-premium"><div class="biz-plan-top"><span class="biz-plan-label">PREMIUM</span><span class="biz-plan-audience">For your next stage</span></div><h3>$588 <small>USD / year</small></h3><p class="biz-plan-description">More tools for growing relationships and repeat bookings.</p><ul><li><Check :size="17" />Everything in Free</li><li><Check :size="17" />Website blog, exports &amp; branding tools</li><li><Check :size="17" />Promo codes, campaigns &amp; website banners</li></ul><router-link to="/pricing" class="biz-button">Explore Premium <ArrowRight :size="17" /></router-link><small class="biz-plan-billing">Billed annually. No free trial.</small></article>
        </div>
        <div class="biz-pricing-footnote"><p>Your dashboard shows any agreed business, venue or listing rates and fixed booking deposits. A custom domain has a separate one-time fee.</p><router-link to="/booking-fees" class="biz-text-link">Country &amp; city fees <ArrowRight :size="16" /></router-link><router-link to="/pricing" class="biz-text-link">Compare all features <ArrowRight :size="16" /></router-link></div>
        <details class="biz-payment-explainer"><summary><span><Wallet :size="19" /> How deposits and payouts work</span><ChevronDown :size="18" /></summary><p>Bookboll keeps the online deposit and covers its Stripe fee. You collect the rest at the venue. Full online bookings and memberships credit your wallet after Bookboll and Stripe fees.</p><p>The standard offline fee<span v-if="feeRates"> of {{ formatFee(feeRates.booking_offline) }}</span> applies when staff create an offline booking or record a membership collection. <router-link to="/booking-fees">See the transaction fee guide</router-link>.</p></details>
      </div></section>

      <section class="biz-launch-section"><div class="biz-container biz-launch-layout">
        <div class="biz-launch-intro"><p class="biz-section-kicker"><Globe :size="18" /> From idea to online</p><h2>Your business.<br />Ready for its<br /><em>next chapter.</em></h2><p>Start with the essentials. Add more locations, listings and team members whenever you need them.</p><a v-if="authUser" :href="adminDashboardUrl()" class="biz-button">Continue in your dashboard <ArrowRight :size="17" /></a><router-link v-else to="/signup" class="biz-button">Let's build your website <ArrowRight :size="17" /></router-link><small>No setup fee. Booking commissions apply.</small></div>
        <ol class="biz-launch-steps"><li v-for="(s,i) in steps" :key="s.title"><span class="biz-launch-number">0{{ i + 1 }}</span><div><span class="biz-launch-icon"><component :is="s.icon" :size="21" /></span><h3>{{ s.title }}</h3><p>{{ s.sub }}</p><span v-if="s.opt" class="biz-optional">You can personalise this later</span></div></li></ol>
      </div></section>

      <section class="biz-container biz-faq"><div><h2>A few things<br />you might be wondering.</h2><p>Details for venue owners, operators and front-desk teams.</p><router-link to="/terms" class="biz-text-link">Read provider terms</router-link></div><div><details v-for="f in FAQS" :key="f.q"><summary>{{ f.q }}<ChevronDown :size="17" /></summary><p>{{ f.a }}</p><router-link v-if="f.link" :to="f.link" class="biz-text-link biz-faq-rate-link">{{ f.linkLabel }} <ArrowRight :size="16" /></router-link></details></div></section>
      <section class="biz-final biz-container"><div><h2>Put your business on the map.</h2><p>Create your branded website. Reach new customers. Run it all with Bookboll.</p></div><a v-if="authUser" :href="adminDashboardUrl()" class="biz-button">Open dashboard</a><router-link v-else to="/signup" class="biz-button">Get started free <ArrowRight :size="17" /></router-link></section>
    </main>
    <footer class="biz-footer biz-container"><span>© {{ YEAR }} Bookboll</span><nav aria-label="Footer"><a :href="webBaseUrl()">Marketplace</a><a :href="adminLoginUrl()">Business sign in</a><router-link to="/pricing">Pricing</router-link><router-link to="/booking-fees">Country &amp; city fees</router-link><router-link to="/blog">Guides</router-link><router-link to="/terms">Provider terms</router-link></nav></footer>
  </div>
</template>

<style scoped>
.biz{--biz-ink:#12332f;--biz-green:#075e54;--biz-muted:#526762;background:#fff;color:var(--biz-ink);font-family:inherit;line-height:1.55}.biz *{box-sizing:border-box}.biz a{text-decoration:none}.biz button,.biz a{ -webkit-tap-highlight-color:transparent}.biz :is(a,button,summary):focus-visible{outline:3px solid #1a6afd;outline-offset:4px}.biz h1,.biz h2,.biz h3,.biz p{margin:0;color:inherit}.biz-container{width:min(1160px,calc(100% - 64px));margin-inline:auto}.biz .biz-button{display:inline-flex;align-items:center;justify-content:center;gap:10px;background:var(--biz-green);color:white;padding:14px 23px;border-radius:9px;font-size:15px;font-weight:700;min-height:48px}.biz .biz-button:hover{background:#044b43}.biz-hero{display:grid;grid-template-columns:1fr 1fr;gap:64px;align-items:center;padding-block:80px 72px}.biz-intro{display:flex;align-items:center;gap:8px;font-weight:600;font-size:14px;color:var(--biz-green)!important;margin-bottom:22px!important}.biz h1{font-size:clamp(36px,4.5vw,58px);line-height:1.06;letter-spacing:-1.9px;max-width:520px;font-weight:750}.biz-lead{font-size:18px;color:var(--biz-muted)!important;margin-top:24px!important;max-width:490px}.biz-hero-actions{display:flex;align-items:center;gap:24px;flex-wrap:wrap;margin-top:30px}.biz-text-link{color:var(--biz-green);display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:14px;text-decoration:underline!important;text-underline-offset:4px}.biz-fee-note{font-size:12px;color:var(--biz-muted)!important;margin-top:16px!important;display:flex;gap:7px;align-items:flex-start;max-width:380px}.biz-fee-note svg{flex-shrink:0;margin-top:2px}.biz-section-head{display:flex;align-items:flex-end;justify-content:space-between;gap:40px;margin-bottom:32px}.biz h2{font-size:32px;letter-spacing:-.8px;line-height:1.18;font-weight:750}.biz-section-head>p{max-width:360px;font-size:15px;color:var(--biz-muted)}.biz-tools{padding-block:40px 72px;scroll-margin-top:24px}.biz-workspace{display:grid;grid-template-columns:1fr 1.6fr;background:#f4f7f7;border-radius:16px;padding:10px;gap:10px}.biz-tabs{display:flex;flex-direction:column;gap:8px}.biz-tabs button{display:flex;align-items:center;gap:12px;padding:24px 18px;font:inherit;font-size:16px;font-weight:650;text-align:start;border:0;border-radius:10px;background:transparent;color:var(--biz-muted);cursor:pointer}.biz-tabs button>svg:last-child{margin-left:auto}.biz-tabs button[aria-selected=true]{background:var(--biz-green);color:#fff}.biz-tool-detail{background:white;border-radius:10px;padding:32px 36px}.biz h3{font-size:22px;letter-spacing:-.35px}.biz-tool-detail p{max-width:530px;color:var(--biz-muted);margin-top:8px}.biz ul{padding:0;list-style:none;margin:22px 0 0}.biz li{display:flex;gap:9px;align-items:flex-start;font-size:14px;margin-top:12px}.biz li svg{flex-shrink:0;margin-top:3px;color:var(--biz-green)}.biz-channels{background:#f4f7f7;padding:64px 0}.biz-channel-grid{display:grid;grid-template-columns:1fr 1fr;gap:60px}.biz-channel-grid article+article{border-left:1px solid #cadbd5;padding-left:60px}.biz-channel-icon{display:grid;place-items:center;width:50px;height:50px;border-radius:13px;background:#d9f0e7;color:var(--biz-green);margin-bottom:18px}.biz-channel-icon.blue{color:#215eab;background:#e0eaff}.biz-channel-grid p{color:var(--biz-muted);margin-top:8px;max-width:420px}.biz-channel-grid small{display:block;color:var(--biz-muted);font-size:12px;margin-top:24px}.biz-pricing{display:grid;grid-template-columns:1fr 1.25fr;gap:80px;padding-block:72px}.biz-pricing>div>p{color:var(--biz-muted);font-size:15px;max-width:350px;margin:18px 0}.biz-fees>div{padding:0 0 20px;margin-bottom:20px;border-bottom:1px solid #dfe8e5;display:grid;gap:5px}.biz-fees span{font-size:13px;color:var(--biz-green);font-weight:700}.biz-fees strong{font-size:19px}.biz-fees small{color:var(--biz-muted);font-size:13px}.biz details summary{display:flex;align-items:center;justify-content:space-between;gap:12px;list-style:none;cursor:pointer;font-weight:650}.biz details summary::-webkit-details-marker{display:none}.biz details[open] summary svg{transform:rotate(180deg)}.biz details p{font-size:14px;color:var(--biz-muted);margin:14px 0 0;max-width:68ch}.biz-setup{padding:48px 0 68px;border-top:1px solid #dfe8e5}.biz-steps{display:grid;grid-template-columns:repeat(4,1fr);gap:30px;margin:0;padding:0;list-style:none;counter-reset:step}.biz-steps li{display:block;margin:0;border-top:2px solid #d5e7df;padding-top:20px}.biz-steps li>span{display:grid;place-items:center;width:30px;height:30px;background:#dcf5ec;color:var(--biz-green);border-radius:50%;font-weight:700;margin-bottom:16px}.biz-steps h3{font-size:17px;line-height:1.3}.biz-steps p{font-size:13px;color:var(--biz-muted);margin-top:8px}.biz-faq{display:grid;grid-template-columns:1fr 1.6fr;gap:70px;padding-block:32px 72px}.biz-faq>div>p{color:var(--biz-muted);font-size:14px;margin:16px 0}.biz-faq details{padding:20px 0;border-bottom:1px solid #dfe8e5}.biz-faq details:first-child{padding-top:0}.biz-faq summary{font-size:15px}.biz-faq summary svg{flex-shrink:0}.biz-final{display:flex;align-items:center;justify-content:space-between;gap:30px;background:#075e54;color:#fff;border-radius:16px;padding:38px 42px}.biz-final p{font-size:15px;color:#d5ebe5;margin-top:8px}.biz-final .biz-button{background:white;color:var(--biz-green);flex-shrink:0}.biz-final .biz-button:hover{background:#dcf5ec}.biz-footer{display:flex;justify-content:space-between;gap:24px;padding-block:30px;font-size:13px;color:var(--biz-muted)}.biz-footer nav{display:flex;gap:22px;flex-wrap:wrap}.biz-footer a{color:var(--biz-muted)}
@media(max-width:1000px){.biz-hero{gap:30px;padding-block:54px}.biz h1{font-size:44px}.biz-lead{font-size:16px}.biz-section-head{display:block;margin-bottom:24px}.biz h2{font-size:28px}.biz-section-head>p{margin-top:14px;max-width:520px}.biz-tools{padding-block:24px 44px}.biz-workspace{grid-template-columns:1fr}.biz-tabs{flex-direction:row;gap:4px}.biz-tabs button{padding:12px 8px;flex:1;flex-direction:column;text-align:center;font-size:12px;gap:8px}.biz-tabs button>svg:last-child{display:none}.biz-tool-detail{padding:24px 20px}.biz-channel-grid{grid-template-columns:1fr;gap:28px}.biz-channel-grid article+article{border-left:0;padding:28px 0 0;border-top:1px solid #cadbd5}.biz-channels{padding:40px 0}.biz-pricing,.biz-faq{grid-template-columns:1fr;padding-block:40px;gap:28px}.biz-pricing>div>p{max-width:none}.biz-steps{grid-template-columns:1fr 1fr;gap:24px}.biz-setup{padding-block:32px 20px}.biz-final{align-items:flex-start;flex-direction:column;padding:28px 24px}.biz-footer{flex-direction:column;gap:12px}.biz-footer nav{gap:16px}}

/* Website-first composition: the product is visible, with a working brand-colour preview. */
.biz-hero-wrap{background:#064e45;color:white;overflow:hidden}.biz-hero-wrap .biz-hero{grid-template-columns:1fr 1.13fr;gap:52px;padding-block:62px 54px}.biz-hero-wrap h1{font-size:clamp(42px,4.6vw,62px);line-height:1.02;letter-spacing:-2px;color:white;max-width:540px}.biz-hero-wrap .biz-intro{color:#c4f1dd!important;font-size:13px;margin-bottom:25px!important}.biz-hero-wrap .biz-lead{color:#d8eae4!important;font-size:17px;line-height:1.65;max-width:450px;margin-top:24px!important}.biz-hero-wrap .biz-button{background:#c4f1dd;color:#064e45}.biz-hero-wrap .biz-button:hover{background:white}.biz-hero-wrap .biz-text-link{color:white;font-size:13px}.biz-hero-wrap .biz-fee-note{color:#bed6cd!important;font-size:11px;max-width:430px}.biz-hero-benefits{display:flex;flex-wrap:wrap;gap:17px;border-top:1px solid #ffffff30;padding-top:22px;margin-top:28px}.biz-hero-benefits span{display:flex;align-items:center;gap:7px;font-size:11px;color:#d8eae4}.biz-hero-benefits svg{color:#b4e5cf}.biz-website-stage{min-width:0;padding-top:8px}.biz-browser{background:white;color:#16302e;border-radius:13px;box-shadow:0 24px 45px #001d1c44;overflow:hidden;border:1px solid #ffffff88;transform:rotate(-1deg)}.biz-browser-bar{display:flex;align-items:center;gap:12px;padding:12px 15px;border-bottom:1px solid #e4eae7;background:#f6f8f7}.biz-browser-bar>span:nth-child(2){display:flex;align-items:center;justify-content:center;gap:6px;flex:1;border-radius:4px;background:white;font-size:10px;color:#566d66;padding:4px}.biz-browser-bar small{font-size:9px;color:#6e807a}.biz-browser-dots{display:flex;gap:4px}.biz-browser-dots i{height:5px;width:5px;background:#b7c9c0;border-radius:50%}.biz-demo-nav{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 20px;font-size:10px}.biz-demo-nav strong{font-size:15px;display:flex;align-items:center;gap:7px}.biz-demo-nav strong>span{display:grid;place-items:center;width:28px;height:28px;background:var(--site-accent);color:white;font-size:17px;border-radius:50%}.biz-demo-nav>div{display:flex;gap:15px;color:#5a6d65}.biz-demo-hero{display:grid;grid-template-columns:1fr 1fr;min-height:250px;background:var(--site-pale);overflow:hidden}.biz-demo-hero>div{padding:30px 0 30px 24px;z-index:1}.biz-demo-hero>div>span:first-child{font-size:10px;color:var(--site-accent);font-weight:650}.biz-demo-hero h2{font-size:36px;line-height:1.05;letter-spacing:-1px;margin:12px 0 21px;color:#14342e}.biz-demo-button{display:inline-flex;align-items:center;gap:8px;font-size:10px;background:var(--site-accent);color:white;border-radius:5px;padding:11px 13px;white-space:nowrap}.biz-court-art{width:100%;height:100%;min-height:250px;object-fit:cover;color:var(--site-accent)}.biz-demo-booking{padding:21px 22px 10px;display:flex;align-items:center;justify-content:space-between;gap:10px}.biz-demo-booking>div{display:flex;align-items:center;gap:9px}.biz-demo-date{display:grid;place-items:center;width:34px;height:34px;background:var(--site-pale);color:var(--site-accent);border-radius:7px}.biz-demo-booking strong{display:block;font-size:13px}.biz-demo-booking small{display:block;font-size:10px;color:#76897f;margin-top:3px}.biz-demo-live{font-size:9px;color:#267858;white-space:nowrap;display:flex;align-items:center;gap:4px}.biz-demo-live i{width:5px;height:5px;border-radius:50%;background:#26835f}.biz-demo-slots{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;padding:5px 22px 18px}.biz-demo-slots>span{font-size:10px;border:1px solid #d7e1db;border-radius:6px;padding:11px 7px;text-align:center;display:flex;justify-content:center;align-items:center;gap:5px}.biz-demo-slots .chosen{background:var(--site-accent);border-color:var(--site-accent);color:white}.biz-demo-footer{display:flex;gap:18px;padding:13px 22px;background:#f6f8f7;border-top:1px solid #e4eae7;font-size:10px;color:#60776a}.biz-demo-footer>span{display:flex;gap:6px;align-items:center}.biz-theme-picker{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-top:24px;padding:0 9px;color:white}.biz-theme-picker>div:first-child{display:flex;align-items:center;gap:9px}.biz-theme-picker span{font-size:13px;font-weight:650}.biz-theme-picker small{display:block;font-size:11px;font-weight:400;color:#bed6cd;margin-top:3px}.biz-theme-picker>div:last-child{display:flex;gap:9px}.biz-theme-picker button{width:32px;height:32px;border:2px solid #ffffff66;border-radius:50%;display:grid;place-items:center;cursor:pointer;color:white;outline-offset:4px}.biz-theme-picker button[aria-pressed=true]{border-color:white;box-shadow:0 0 0 3px #ffffff28}.biz-theme-picker button:focus-visible{outline:3px solid white}.biz-site-section{padding-block:65px 56px;scroll-margin-top:20px}.biz-section-kicker{display:flex;align-items:center;gap:9px;color:#087f77;font-size:13px;font-weight:700;margin-bottom:16px!important}.biz-site-features{display:grid;grid-template-columns:repeat(4,1fr);gap:28px}.biz-site-features article{padding-top:20px;border-top:2px solid #b9ded0}.biz-site-features article>svg{color:#087f77;margin-bottom:14px}.biz-site-features h3{font-size:17px;line-height:1.3}.biz-site-features p{font-size:13px;color:#61796f;line-height:1.65;margin-top:10px}.biz-site-features strong{font-weight:650;color:#254e40;overflow-wrap:anywhere}.biz-tools{border-top:1px solid #dfe8e5;padding-block:52px}.biz-channels{background:#edf7f2}.biz-channel-grid article{padding:24px 26px;background:white;border-radius:12px;border:1px solid #d5e8de}.biz-channel-grid{gap:22px}.biz-channel-grid article+article{border:1px solid #d5e8de;padding:24px 26px}.biz-steps li{border-color:#0b8270}
@media(max-width:1000px){.biz-hero-wrap .biz-hero{gap:30px}.biz-hero-wrap h1{font-size:46px}.biz-demo-hero h2{font-size:29px}.biz-demo-nav>div{gap:9px}.biz-demo-hero{grid-template-columns:1.1fr 1fr}.biz-demo-hero>div{padding:24px 0 24px 18px}.biz-demo-live{display:none}.biz-hero-wrap .biz-lead{font-size:15px}.biz-hero-actions{gap:17px}.biz-site-features{grid-template-columns:1fr 1fr;gap:26px}}
@media(max-width:760px){.biz-hero-wrap .biz-hero{grid-template-columns:1fr;padding-block:36px;gap:32px}.biz-hero-wrap h1{font-size:49px;max-width:520px}.biz-hero-wrap .biz-intro{font-size:11px;margin-bottom:22px!important}.biz-hero-wrap .biz-lead{font-size:16px}.biz-hero-benefits{gap:14px;margin-top:22px;padding-top:18px}.biz-hero-benefits span{font-size:10px}.biz-website-stage{max-width:580px;width:100%;padding:0}.biz-browser{transform:none}.biz-demo-nav{padding:13px 14px}.biz-demo-nav strong{font-size:13px}.biz-demo-nav>div{font-size:8px;gap:10px}.biz-demo-hero h2{font-size:30px}.biz-demo-hero{min-height:225px}.biz-court-art{min-height:225px}.biz-demo-button{font-size:9px;padding:10px}.biz-demo-booking{padding:15px 14px 9px}.biz-demo-slots{padding:4px 14px 14px;gap:5px}.biz-demo-slots>span{font-size:9px;padding:10px 3px}.biz-demo-footer{gap:12px;padding:11px 14px;font-size:9px}.biz-theme-picker{margin-top:17px;padding:0}.biz-theme-picker>div:first-child>svg{display:none}.biz-theme-picker span{font-size:12px}.biz-theme-picker small{font-size:10px}.biz-site-section{padding-block:38px}.biz-site-features{gap:23px 18px}.biz-site-features h3{font-size:16px}.biz-site-features p{font-size:12px}.biz-tools{padding-block:36px}.biz-channel-grid article,.biz-channel-grid article+article{padding:24px}.biz-hero-wrap .biz-hero-actions{align-items:flex-start;flex-direction:column}.biz-hero-wrap .biz-fee-note{font-size:10px;line-height:1.6}}
@media(prefers-reduced-motion:no-preference){.biz-demo-hero,.biz-demo-button,.biz-demo-date,.biz-demo-slots .chosen,.biz-demo-nav strong>span{transition:background-color .2s}.biz-court-art{transition:color .2s}}

/* Clear conversion points, followed by a contrasting plan comparison and launch path. */
.biz-channel-grid article{display:flex;flex-direction:column;align-items:flex-start}.biz-channel-grid article small{margin-bottom:22px}.biz-channel-cta{margin-top:auto}.biz .biz-button-blue{background:#245fce}.biz .biz-button-blue:hover{background:#174aa9}.biz-plan-section{padding:66px 0;background:#f5f6f0}.biz-plan-section .biz-section-head>p{max-width:390px}.biz-plan-grid{display:grid;grid-template-columns:1fr 1fr;gap:24px}.biz-plan-card{display:flex;flex-direction:column;align-items:stretch;min-width:0;padding:32px;background:white;border:1px solid #dbe2d7;border-radius:18px}.biz-plan-top{min-height:31px;display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:21px}.biz-plan-label{font-size:12px;font-weight:800;letter-spacing:1.5px;color:#075e54}.biz-plan-audience{font-size:12px;color:#617368}.biz-plan-card h3{font-size:49px;letter-spacing:-1.5px;line-height:1.15}.biz-plan-card h3 small{font-size:14px;font-weight:500;color:#64786c;letter-spacing:0}.biz-plan-description{font-size:14px;line-height:1.6;color:#5c7367;margin-top:14px!important;max-width:390px;min-height:45px}.biz-plan-card ul{list-style:none;padding:0;margin:25px 0;display:grid;gap:14px;font-size:14px}.biz-plan-card li{display:flex;gap:10px;align-items:flex-start;line-height:1.5}.biz-plan-card li svg{flex-shrink:0;color:#0c7965;margin-top:2px}.biz-commission-note{border-top:1px solid #dce8e0;padding-top:21px;margin-bottom:23px;margin-top:auto;min-height:104px}.biz-commission-note strong{display:block;font-size:18px;line-height:1.35}.biz-commission-note span{display:block;font-size:12px;line-height:1.6;color:#60776b;margin-top:8px}.biz-plan-card .biz-button{align-self:flex-start;min-width:180px;margin-top:auto}.biz-plan-premium{background:#073f36;border-color:#073f36;color:white;position:relative;overflow:hidden}.biz-plan-premium .biz-plan-label{background:#d8ed8c;padding:7px 10px;border-radius:5px;color:#1d3e21}.biz-plan-premium .biz-plan-audience,.biz-plan-premium h3 small,.biz-plan-premium .biz-plan-description,.biz-plan-premium .biz-commission-note span{color:#c9dfd4}.biz-plan-premium li svg{color:#d8ed8c}.biz-plan-premium .biz-commission-note{border-color:#ffffff30}.biz-plan-premium .biz-button{background:#d8ed8c;color:#183e27}.biz-plan-premium .biz-button:hover{background:#e5f5b1}.biz-plan-billing{font-size:11px;color:#64786c;margin-top:10px}.biz-plan-premium .biz-plan-billing{color:#c9dfd4}.biz-pricing-footnote{display:flex;flex-wrap:wrap;justify-content:space-between;gap:30px;align-items:center;margin:22px 0}.biz-pricing-footnote p{font-size:12px;color:#64786c;max-width:650px;line-height:1.7}.biz-pricing-footnote a{font-size:13px;flex-shrink:0}.biz-payment-explainer{padding:21px 24px;background:#e9eee4;border-radius:10px;border:1px solid #dce4d5}.biz-payment-explainer summary{display:flex;justify-content:space-between;align-items:center;gap:15px;cursor:pointer;list-style:none;font-size:14px;font-weight:700}.biz-payment-explainer summary>span{display:flex;gap:10px;align-items:center}.biz-payment-explainer summary::-webkit-details-marker{display:none}.biz-payment-explainer p{margin-top:16px;font-size:14px;line-height:1.75;color:#4e695b;max-width:970px}.biz-launch-section{padding:76px 0;background:#fff}.biz-launch-layout{display:grid;grid-template-columns:.85fr 1.15fr;gap:72px;align-items:start}.biz-launch-intro h2{font-size:43px;line-height:1.13;letter-spacing:-1px}.biz-launch-intro h2 em{font-style:normal;color:#17846b}.biz-launch-intro>p:not(.biz-section-kicker){font-size:15px;line-height:1.75;color:#60776b;max-width:330px;margin:22px 0 28px}.biz-launch-intro>small{display:block;font-size:11px;color:#64786c;margin-top:14px}.biz-launch-steps{margin:0;padding:0;list-style:none}.biz-launch-steps li{display:flex;gap:22px;position:relative;padding-bottom:26px}.biz-launch-steps li:last-child{padding-bottom:0}.biz-launch-steps li:not(:last-child):before{content:'';position:absolute;left:24px;top:52px;bottom:2px;width:1px;background:#b7d7c8}.biz-launch-number{display:grid;place-items:center;width:49px;height:49px;border-radius:50%;flex-shrink:0;background:#edf6ee;border:1px solid #bfdbc9;font-size:14px;font-weight:750;color:#0b715c}.biz-launch-steps li>div{flex:1;border:1px solid #dce7de;border-radius:13px;padding:20px 22px;background:#f8faf7;position:relative}.biz-launch-icon{float:right;color:#237f67;margin-left:18px}.biz-launch-steps h3{font-size:17px;line-height:1.45;margin:0}.biz-launch-steps p{font-size:13px;color:#61776b;line-height:1.65;margin-top:7px;max-width:330px}.biz-optional{display:inline-block;margin-top:10px;font-size:10px;font-weight:650;background:#e5eee3;color:#496646;border-radius:4px;padding:4px 7px}
@media(max-width:760px){.biz-plan-section{padding:38px 0}.biz-plan-grid{grid-template-columns:1fr;gap:18px}.biz-plan-card{padding:25px}.biz-plan-card h3{font-size:43px}.biz-commission-note{min-height:0}.biz-plan-description{min-height:0}.biz-pricing-footnote{flex-direction:column;align-items:flex-start;gap:12px}.biz-launch-section{padding:42px 0}.biz-launch-layout{grid-template-columns:1fr;gap:30px}.biz-launch-intro h2{font-size:36px}.biz-launch-intro>p:not(.biz-section-kicker){max-width:none}.biz-launch-steps li{gap:14px}.biz-launch-steps li>div{padding:19px 16px}.biz-launch-number{width:37px;height:37px;font-size:12px}.biz-launch-steps li:not(:last-child):before{left:18px;top:41px}.biz-launch-steps h3{font-size:16px}.biz-launch-icon{margin-left:9px}.biz-launch-icon svg{width:19px}.biz-channel-cta{font-size:13px}}
@media(max-width:760px){}
/* Narrow screens keep the real website demo and all calls to action readable. */
@media (max-width: 760px) {
  .biz-container { width: 100%; padding-inline: 20px; min-width: 0; }
  
  .biz-hero-wrap h1 { font-size: clamp(35px, 9.4vw, 49px); letter-spacing: -1.4px; line-height: 1.07; }
  .biz-hero-wrap .biz-hero { gap: 28px; padding-block: 32px; }
  .biz-hero-wrap .biz-lead { font-size: 15px; line-height: 1.7; }
  .biz-hero-wrap .biz-hero-actions { gap: 18px; }.biz-hero-actions .biz-button { min-height: 48px; }
  .biz-hero-benefits { display: grid; grid-template-columns: 1fr; gap: 12px; }.biz-hero-benefits span { font-size: 12px; }
  .biz-demo-hero h2 { font-size: clamp(24px,7vw,30px); }.biz-demo-hero { min-height: 205px; }.biz-court-art { min-height: 205px; }
  .biz-demo-nav > div { gap: 7px; }.biz-demo-nav strong { font-size: 12px; }
  .biz-demo-slots { grid-template-columns: repeat(2,minmax(0,1fr)); }
  .biz-demo-footer { flex-wrap: wrap; gap: 9px; }.biz-browser-bar small { display: none; }
  .biz-theme-picker { gap: 12px; flex-wrap: wrap; }.biz-theme-picker button { width: 40px; height: 40px; }
  .biz-plan-card { padding: 23px; }.biz-plan-top { align-items: flex-start; flex-wrap: wrap; gap: 10px; }
  .biz-plan-card .biz-button, .biz-channel-cta { width: 100%; justify-content: center; white-space: normal; min-height: 48px; }
  .biz-launch-intro h2 { font-size: 33px; }.biz-launch-steps li > div { min-width: 0; }.biz-launch-icon { display: none; }
  .biz-payment-explainer { padding: 18px; }.biz-payment-explainer summary > span { min-width: 0; }
  .biz-footer nav { flex-wrap: wrap; }.biz-faq summary { line-height: 1.6; gap: 15px; }
}
@media (max-width: 360px) {
  .biz-container { padding-inline: 16px; }
  
  .biz-site-features { grid-template-columns: 1fr; gap: 20px; }
  .biz-tabs button { font-size: 11px; }.biz-plan-card { padding: 20px; }.biz-channel-grid article,.biz-channel-grid article+article { padding: 20px; }
}
.biz-fee-note svg{flex-shrink:0;margin-top:2px}.biz-fee-note a{color:inherit;text-decoration:underline;text-underline-offset:3px;white-space:nowrap}.biz-local-rates{display:flex;align-items:center;gap:18px;padding:22px 0;margin-bottom:26px;border-block:1px solid #c5d9c8}.biz-local-rates>svg{flex-shrink:0;color:#075e54}.biz-local-rates>div{flex:1}.biz-local-rates h3{font-size:18px;line-height:1.4;color:#143e33;margin:0}.biz-local-rates p{font-size:13px;line-height:1.6;color:#526e60;margin:6px 0 0;max-width:530px}.biz-local-rates>a{display:inline-flex;align-items:center;gap:9px;font-size:13px;font-weight:700;color:#075e54;text-underline-offset:4px;flex-shrink:0}.biz-commission-note small{display:block;font-size:12px;color:#60776b;margin-top:8px}.biz-plan-premium .biz-commission-note small{color:#c9dfd4}.biz-payment-explainer a{color:#075e54;text-decoration:underline;text-underline-offset:3px}.biz-faq-rate-link{display:inline-flex;align-items:center;gap:7px;margin:0 0 18px}.biz-local-rates a:focus-visible,.biz-fee-note a:focus-visible,.biz-faq-rate-link:focus-visible{outline:2px solid currentColor;outline-offset:4px}@media(max-width:760px){.biz-local-rates{flex-wrap:wrap;align-items:flex-start;gap:12px}.biz-local-rates>div{flex-basis:calc(100% - 36px)}.biz-local-rates>a{margin-left:36px}.biz-local-rates h3{font-size:17px}}
</style>
