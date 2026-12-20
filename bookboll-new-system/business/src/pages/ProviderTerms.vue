<script setup>
import { appLang } from '../lib/autoTranslate.js'
import PublishedPolicy from '../../../shared/PublishedPolicy.vue'
/** Provider terms: the booking wallet applies only to new bookings after rollout. */
import { webBaseUrl } from '../lib/appBase.js'
import { useSeo } from '../lib/seo.js'
import BusinessHeader from '../components/BusinessHeader.vue'
import { ScrollText } from 'lucide-vue-next'

useSeo({
  exactTitle: 'Provider Terms & Conditions | Bookboll for Business',
  description: 'The terms that apply to businesses listing on Bookboll: fees and deposits, marketplace and own-website bookings, payout wallets, membership programs, cancellations and provider responsibilities.',
  path: '/terms',
})

const UPDATED = '16 December 2026'

const SECTIONS = [
  { id: 'who', n: 1, title: 'Who we are & what these terms cover' },
  { id: 'account', n: 2, title: 'Your provider account & team' },
  { id: 'services', n: 3, title: 'The services: your website + the marketplace' },
  { id: 'listings', n: 4, title: 'Listings, review & placement' },
  { id: 'fees', n: 5, title: 'Fees, payments & deposits' },
  { id: 'wallets', n: 6, title: 'Wallets, payouts & payout reviews' },
  { id: 'memberships', n: 7, title: 'Membership listings and payments' },
  { id: 'premium', n: 8, title: 'Premium subscription & paid add-ons' },
  { id: 'events', n: 9, title: 'Community events hosted at your venues' },
  { id: 'website', n: 10, title: 'Your website, white-label & connected channels' },
  { id: 'marketing', n: 11, title: 'Marketing to customers' },
  { id: 'cancellations', n: 12, title: 'Cancellations, no-shows & refunds' },
  { id: 'responsibilities', n: 13, title: 'Your responsibilities' },
  { id: 'data', n: 14, title: 'Customer data' },
  { id: 'termination', n: 15, title: 'Suspension & termination' },
  { id: 'liability', n: 16, title: 'Liability & disclaimers' },
  { id: 'changes', n: 17, title: 'Changes to these terms' },
]
</script>

<template>
  <div class="pt">
    <!-- ── Top bar (matches the For Business landing) ─────────────────────── -->
    <BusinessHeader />
  <PublishedPolicy policy="provider">

    <!-- ── Header ─────────────────────────────────────────────────────────── -->
    <section class="pt-hero">
      <div class="pt-hero-in">
        <div class="pt-badge"><ScrollText :size="15" /> Provider agreement</div>
        <h1>Terms &amp; Conditions for Providers</h1>
        <p>These terms apply to businesses that create a provider account, list venues, courts, classes or membership programs on Bookboll, or run a booking website powered by Bookboll.</p>
        <div class="pt-updated">Last updated: {{ UPDATED }}</div>
      </div>
    </section>

    <div class="pt-body">
      <!-- Contents -->
      <nav class="pt-toc" aria-label="Contents">
        <div class="pt-toc-h">Contents</div>
        <a v-for="s in SECTIONS" :key="s.id" :href="'#' + s.id">{{ s.n }}. {{ s.title }}</a>
      </nav>

      <article class="pt-doc">
        <section id="who">
          <h2>1. Who we are &amp; what these terms cover</h2>
          <p>Bookboll ("Bookboll", "we", "us") operates (a) the <b>Bookboll marketplace</b> — the public website where customers discover and book sports venues, classes and membership programs — and (b) <b>provider booking websites</b> — branded storefronts we host for each provider (e.g. <i>yourclub.bookboll.com</i>), including embed widgets for a provider's own external website.</p>
          <p v-if="appLang === 'ar'" data-no-translate>تنظّم هذه الشروط استخدام منشأتك لبوكبول. يقبل مالك مخوّل شروط مقدمي الخدمة نيابةً عن المنشأة. تسري شروط مستقلة على العملاء الذين يجرون الحجوزات.</p>
          <p v-else>These terms govern your business’s use of Bookboll. An authorised business owner accepts the provider terms on behalf of the business. Customers who book have separate terms.</p>
        </section>

        <section id="account">
          <h2>2. Your provider account &amp; team</h2>
          <ul>
            <li>You must provide accurate business information and keep it up to date, and you confirm you are authorised to act for the business you register.</li>
            <li>You are responsible for activity under your account and for the team members you invite. Team roles, permissions and scopes you assign in your dashboard determine what your staff can do; <b>the account owner remains responsible for staff actions</b>.</li>
            <li>Keep your credentials confidential. Tell us promptly if you suspect unauthorised use.</li>
          </ul>
        </section>

        <section id="services">
          <h2>3. The services: your website + the marketplace</h2>
          <ul>
            <li><b>Starting is free.</b> Your booking website and the core booking tools carry no setup or monthly fee. Certain advanced features require the optional Premium subscription (section 8), and a custom domain is a paid add-on.</li>
            <li><b>Your booking website</b> runs on a Bookboll subdomain (your permanently locked business username); you may optionally connect a custom domain for a one-time setup fee shown in your dashboard.</li>
            <li><b>Marketplace placement</b> is optional per listing: you choose whether each venue listing or membership program appears on the Bookboll marketplace, on your own website, or both.</li>
            <li>Some features are marketplace-only for customers (for example Bookboll loyalty rewards, community events and player profiles) and are funded and operated by Bookboll — they do not run on provider websites. Loyalty redemptions are funded from Bookboll's fee; your payout is never reduced by them.</li>
          </ul>
        </section>

        <section id="listings">
          <h2>4. Listings, review &amp; placement</h2>
          <ul>
            <li>Listings and programs you place on the <b>marketplace</b> are subject to Bookboll's review and approval before going live, and may be removed if they breach these terms or our content standards.</li>
            <li>Listings shown only on <b>your own website</b> do not require marketplace approval.</li>
            <li>You must own or be authorised to offer every venue, court, class or program you list, and your listing details (photos, prices, schedules, availability) must be accurate and kept current.</li>
          </ul>
        </section>

        <section id="fees">
          <h2>5. Fees, payments &amp; deposits</h2>
          <p class="pt-callout">The standard platform fee is <b>10% for online bookings and memberships</b> on your website and the marketplace, on Free and Premium. Current geographic rates are available in the <router-link to="/booking-fees">transaction fee guide</router-link>. Your dashboard shows your agreed business, venue or listing terms, including fixed booking deposits.</p>
          <ul>
            <li><b>Full online payment is available by default.</b> Customers pay Bookboll through Stripe. The gross payment, Bookboll fee and actual Stripe processing cost are recorded separately in your business wallet, leaving your net share.</li>
            <li><b>Deposit + on arrival</b> is enabled by default and can be turned off. The deposit counts towards the booking price. Bookboll deducts the agreed booking fee from the deposit and pays its Stripe processing cost. The rest of the deposit goes to your wallet. You may collect the outstanding balance in person or online. An online balance payment carries the gateway charge.</li>
            <li><b>Customer cash-on-arrival exceptions</b> require superadmin approval for the marketplace, your website or both. These customer bookings carry no platform fee.</li>
            <li><b>Offline dashboard bookings are free.</b> Creating a booking or recording an offline payment adds no platform fee. If a customer pays through a dashboard link, the applicable online collection rate and payment processing fees apply only to the online amount.</li>
            <li><b>Block availability without a booking fee.</b> Use venue schedules, listing schedules or special days and closures instead of creating a booking to block hours.</li>
            <li>Provider promo codes reduce the booking price before percentage fees are calculated; configured fixed fees remain fixed. Bookboll promo codes are funded from Bookboll’s available share.</li>
            <li>Custom domains may carry a separate setup fee, shown before confirmation. You remain responsible for taxes on your sales.</li>
          </ul>
        </section>

        <section id="wallets">
          <h2>6. Business wallets &amp; monthly payouts</h2>
          <ul>
            <li>Your business has one shared wallet per Stripe settlement currency. New credits use Stripe’s actual settled amount and processing cost, with the original booking currency shown for reference. Online earnings are held for <b>14 days from payment</b>. Pending refunds and chargebacks may reduce the balance.</li>
            <li>Previously assessed offline charges remain on your statement under their original terms. New offline bookings and collections do not create a wallet deduction.</li>
            <li><b>Automatic month-end payout requests are enabled by default.</b> Only funds that have completed the hold by month-end are included. Funds still on hold carry forward. A request reserves its amount until paid or cancelled.</li>
            <li>Once a payout is approved, Bookboll sends it to the bank account saved with that request. The dashboard shows pending and completed transfers, notes and any receipt. A completed payout reduces your wallet balance.</li>
            <li><b>Only active business owners can change bank details.</b> Keep them accurate and able to receive the wallet currency. Changing details does not redirect existing payout requests; contact Bookboll to cancel and replace a pending request if necessary.</li>
            <li>Negative balances are permitted and recovered from future earnings. Payouts cannot proceed while charges or refunds leave the reserved funds insufficient.</li>
            <li>For new full online payments, the provider pays the actual Stripe processing cost in addition to the agreed Bookboll fee. Bookboll covers processing on deposits. See section 12 for fee allocation when a refund is issued. Stripe cost details and a statement are available in the dashboard. Separate dispute fees are not charged to the provider. Earlier bookings keep their recorded terms.</li>
            <li>This wallet policy applies to <b>new bookings after rollout</b>. Earlier bookings, recorded fees and paid transactions retain their previous arrangements; the new wallet starts at zero.</li>
          </ul>
        </section>

        <section id="memberships">
          <h2>7. Membership listings and payments</h2>
          <ul><li>Customers join and pay for memberships on the marketplace or the provider’s website. Staff can also register members and record offline collections in the provider dashboard.</li>
          <li>Membership listings are free on the Bookboll marketplace and on the provider’s website on both Free and Premium plans.</li>
          <li>Providers may use the free dashboard tools for member plans, fee periods, offline receipts, cancellations and class attendance.</li>
          <li>Marketplace visibility requires approval and a complete, active listing. Providers control where the listing appears.</li>
          <li>Online membership enrolments, pass purchases and renewals use the applicable marketplace or website rate, plus actual Stripe fees. Dashboard payment links and QR codes use the membership collection rate plus processing fees on the amount paid online. Adding members and recording offline membership payments are free.</li></ul>
        </section>

        <section id="premium">
          <h2>8. Premium subscription &amp; paid add-ons</h2>
          <ul>
            <li>Certain advanced dashboard features (for example data exports, the marketing email composer, your blog, promo codes, hero banners and embed widgets) require the optional <b>Premium subscription</b> — US$588 per year, billed annually with no free trial. The price and any applicable promotion are shown before you subscribe. Cancelling stops the next annual renewal; access continues until the end of the paid period.</li>
            <li>Premium renews automatically until cancelled. Cancelling stops future renewals; access to gated features ends with the paid period. Amounts already billed are not returned.</li>
            <li>Bookboll may adjust the Premium price or the set of gated features with notice in your dashboard.</li>
            <li>The <b>custom domain</b> connection is a separate one-time paid add-on (section 5).</li>
          </ul>
        </section>

        <section id="events">
          <h2>9. Community events hosted at your venues</h2>
          <ul>
            <li>Customers ("hosts") can book your courts to run community games, hangouts and tournaments. <b>A host's court reservation reaches you as a normal booking</b> — same pricing, deposit and payout rules as any other booking — and you must honour it like any other booking.</li>
            <li>The event itself (participants, entry fees, brackets, results, prizes) is organised by the host, not by you and not by Bookboll — unless you separately agree something with the host directly.</li>
            <li v-if="appLang === 'ar'" data-no-translate><b>مدفوعات اللاعبين.</b> تعالج بوكبول الدفعات الإلكترونية الكاملة والعربون الإلكتروني للفعاليات المدفوعة الجديدة. يدفع اللاعبون أي مبلغ متبقٍ للمضيف مباشرةً عند الوصول. يقتصر المبلغ المحوّل إليك على حجز المكان.</li>
            <li v-else><b>Player payments.</b> Bookboll processes full online payments and online deposits for new paid events. Players pay any balance on arrival directly to the host. Your venue payout covers the venue booking only.</li>
            <li v-if="appLang === 'ar'" data-no-translate><b>رصيد المضيف.</b> بعد خصم رسومها من الدفعة الإلكترونية، تضيف بوكبول أي مبلغ متبقٍ إلى محفظة المضيف بعملة الفعالية. يمكن للمضيف استخدام الرصيد للحجوزات المؤهلة بالعملة نفسها بعد انتهاء الفعالية وتحقّق بوكبول من توفر الأموال. للمدفوعات بالبطاقة، يلزم تأكيد وصول الأموال إلى Wise. لا يمكن سحب الرصيد أو تحويله أو استبداله بنقود. قد تؤدي عمليات الاسترداد والنزاعات إلى إلغاء الرصيد.</li>
            <li v-else><b>Host credit.</b> After deducting its fee from the online payment, Bookboll credits any remainder to the host’s wallet in the event currency. The host can use it for eligible same-currency bookings after the event ends and Bookboll verifies the funds. For card payments, this requires confirmed receipt in Wise. The credit cannot be withdrawn, transferred or exchanged for cash. Refunds and disputes may reverse it.</li>
            <li v-if="appLang === 'ar'" data-no-translate>يمول المضيف الجوائز ويدفعها وحده. لا تحتفظ بوكبول ولا المنشأة بأموال الجوائز ولا تضمنان دفعها. تظل شروط الدفع والإلغاء المسجّلة للفعاليات السابقة سارية عليها.</li>
            <li v-else>The host alone funds and pays prizes. Neither Bookboll nor the venue holds or guarantees them. Earlier events retain their recorded payment and cancellation terms.</li>
            <li>Your normal venue rules apply to event attendees, and you may refuse entry on the same grounds as for any customer (section 13).</li>
          </ul>
        </section>

        <section id="website">
          <h2>10. Your website, white-label &amp; connected channels</h2>
          <ul>
            <li><b>You are the merchant of record on your own website.</b> Sales made through your white-label storefront (or embeds on your external site) are contracts between you and your customer: you are responsible for your own customer terms, receipts, taxes and consumer-law compliance in your market. Bookboll provides the software.</li>
            <li>You are responsible for the content you publish on your storefront (name, logo, images, banners, blog posts) and must hold the rights to use it. Bookboll may remove content that is unlawful or breaches these terms.</li>
            <li>Analytics and marketing tags you connect (e.g. Meta Pixel, Google Analytics, Tag Manager, custom code) run on <b>your storefront only</b>. You are solely responsible for that code and for complying with privacy and cookie laws that apply to your visitors. Bookboll's own analytics run on the Bookboll marketplace only.</li>
            <li><b>Connected sending channels are yours.</b> If you connect your own email (SMTP) sender, your own WhatsApp Business number or other channels, those accounts, their provider fees and their terms are your responsibility, and messages sent through them are sent by you.</li>
          </ul>
        </section>

        <section id="marketing">
          <h2>11. Marketing to customers</h2>
          <ul>
            <li>You may only send marketing messages to customers who have opted in to that channel — consent is <b>per channel</b> (email, SMS or WhatsApp). Every marketing email must carry the built-in unsubscribe link, and opt-outs must be honoured immediately.</li>
            <li>Service messages about a customer's own booking or membership (confirmations, reminders, changes) are not marketing and may always be sent.</li>
            <li>You are responsible for the content of your campaigns and for complying with the marketing and messaging laws of your customers' countries — including the rules of any channel you connect yourself (section 10).</li>
          </ul>
        </section>

        <section id="cancellations">
          <h2>12. Cancellations, no-shows &amp; refunds</h2>
          <ul>
            <li>Publish and honour your customer cancellation policy. The <a :href="webBaseUrl() + '/terms#refunds'">customer booking terms</a> show the current checkout deadlines and cancellation notices for both storefronts. Customers can cancel pending and confirmed reservations in My bookings. Cancellations by the displayed refundable deadline automatically start a refund of eligible online payments. Online deposits are retained on customer cancellation, and a late customer cancellation receives no refund.</li>
            <li><b>Direct refunds.</b> Provider accounts cannot issue Bookboll credit or card refunds. Check the payment and wallet history, then contact the customer to arrange any direct repayment offline. Keep a record of the repayment. If a platform refund is pending, contact Bookboll before paying again.</li>
            <li><b>Platform refunds.</b> Eligible payments return to the customer as Bookboll credit. Only Platform Admins and Super Admins can return eligible unused credit to the original card. This does not reverse your sale a second time.</li>
            <li><b>Who pays.</b> A platform refund reverses the original seller’s share. For an online provider sale, a platform administrator can assign the platform and processing fees to the provider or Bookboll. Any provider shortfall is recovered from future earnings. Earlier refunds keep their recorded terms.</li>
          </ul>
        </section>

        <section id="responsibilities">
          <h2>13. Your responsibilities</h2>
          <ul>
            <li>Operate your venue and services safely, lawfully and with the licences your activity requires.</li>
            <li>Keep schedules, prices and availability accurate so customers are never sold a slot you cannot honour.</li>
            <li>Treat customers fairly — misleading listings, discriminatory refusals or repeated no-shows on your side may lead to removal from the marketplace.</li>
            <li><b>Verifying members &amp; refusing entry.</b> Your staff may add offline enrolments, record attendance, and manage membership dates or cancellations in the dashboard. You are responsible for verifying the member’s identity and eligibility. Record money collected in person against the member’s payment period. You may refuse entry to a person without a valid membership, and you may ban a specific customer from your venues for documented abuse, repeated no-shows, unpaid balances, pass-sharing or safety risks — but not on discriminatory grounds. A ban you apply covers your business only; platform-wide action is Bookboll's decision.</li>
            <li>Do not use the services for anything unlawful, or attempt to take marketplace-originated customers off-platform specifically to avoid the platform fee on their marketplace bookings.</li>
          </ul>
        </section>

        <section id="data">
          <h2>14. Customer data</h2>
          <ul>
            <li>Customer data you access through Bookboll (contact details, bookings, passes, form answers) may be used only to serve those customers and — with the customer's per-channel consent — for marketing. It must not be sold or shared with third parties.</li>
            <li>Protect the customer data you handle, limit your team's access to what their role needs, and comply with the data-protection laws that apply to you as the business your customers deal with.</li>
            <li>If your account closes, stop using data on customers who reached you through the marketplace, except as needed for legal or accounting duties.</li>
          </ul>
        </section>

        <section id="termination">
          <h2>15. Suspension &amp; termination</h2>
          <ul>
            <li>You can stop using the services at any time; wallet balances remain withdrawable subject to verification.</li>
            <li>Bookboll may suspend or remove listings, pause payout methods, or suspend or close a provider account, for breach of these terms, suspected fraud, safety concerns, or legal requirement. Where practical we will tell you why and give you a chance to fix the issue.</li>
            <li>Obligations that by nature survive (outstanding payments, liability, data duties) survive termination.</li>
          </ul>
        </section>

        <section id="liability">
          <h2>16. Liability &amp; disclaimers</h2>
          <ul>
            <li>The services are provided "as is". We work to keep them available and accurate but do not guarantee uninterrupted or error-free operation, or any particular volume of bookings or customers.</li>
            <li>You contract with your customers directly for the services you provide at your venue; Bookboll is not a party to that relationship and is not liable for what happens at your premises.</li>
            <li v-if="appLang === 'ar'" data-no-translate>يتحمل المضيف مسؤولية نتائج الفعالية والجوائز وأي مدفوعات يتفق عليها مباشرةً مع اللاعبين. يوضح القسم 9 كيفية معالجة بوكبول لمدفوعات المشاركة الإلكترونية.</li>
            <li v-else>The host is responsible for event results, prizes and any payments arranged directly with players. Section 9 explains how Bookboll handles online spot payments.</li>
            <li>To the fullest extent permitted by law, Bookboll's total liability to you under these terms is limited to the platform fees Bookboll earned from your bookings in the 12 months before the claim. Nothing in these terms excludes liability that cannot lawfully be excluded.</li>
          </ul>
        </section>

        <section id="changes">
          <h2>17. Changes to these terms</h2>
          <p v-if="appLang === 'ar'" data-no-translate>نعلن عن التغييرات الجوهرية في لوحة التحكم قبل سريانها بمهلة معقولة. عند سريان الشروط المحدّثة، يجب على مالك مخوّل اختيار «الموافقة والمتابعة» مرة واحدة نيابةً عن المنشأة لقبول النسخة الحالية. لا يُعد تسجيل الدخول أو استخدام لوحة التحكم موافقةً. نطلب منه ذلك عند تسجيل الدخول التالي أو قبل إجراء يتطلب الموافقة. لا يمكن لبقية أعضاء الفريق القبول نيابةً عن المالك. إلى حين القبول، يمكن للفريق الاطلاع على السجلات الحالية واستخدام خيارات الإلغاء والاسترداد المسموح بها. يلزم القبول لإجراءات مثل إنشاء الحجوزات أو تعديل العروض.</p>
          <p v-else>We announce material changes in your dashboard with reasonable notice. When updated terms take effect, an authorised owner must select “Accept and continue” once for the business. Signing in or using the dashboard does not count as acceptance. We prompt the owner at the next sign-in or before an action that requires acceptance. Other team members cannot accept on the owner’s behalf. Until then, the team can view existing records and use permitted cancellation and refund options. Actions such as creating bookings or editing listings require acceptance.</p>
          <p class="pt-contact">Questions about these terms? Contact Bookboll support from your dashboard.</p>
        </section>
      </article>
    </div>

  </PublishedPolicy>
    <footer class="pt-foot">
      <span>© {{ new Date().getFullYear() }} Bookboll</span>
      <div class="pt-foot-links">
        <router-link to="/">Bookboll for Business</router-link>
        <router-link to="/">Marketplace</router-link>
      </div>
    </footer>
  </div>
</template>

<style scoped>
/* Fixed teal theme — matches the /for-business landing (NOT the marketplace brand). */
.pt { --ink:#0f172a; --teal:#14b8a6; --teal-lite:#5eead4; background:var(--surface, #ffffff); color:var(--ink); min-height:100vh;
  font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; -webkit-font-smoothing:antialiased; }

/* Nav */
/* Language switcher, restyled for the dark sticky nav */

/* Hero */
.pt-hero { background:linear-gradient(135deg,#0f172a,#134e4a); color:#fff; padding:46px 22px 40px; }
.pt-hero-in { max-width:1020px; margin:0 auto; }
.pt-badge { display:inline-flex; align-items:center; gap:7px; font-size:12.5px; font-weight:800; color:var(--teal-lite); background:rgba(20,184,166,.16); padding:6px 13px; border-radius:999px; }
.pt-hero h1 { color:#fff; font-size:32px; font-weight:900; letter-spacing:-.02em; margin:14px 0 10px; }
.pt-hero p { color:#cbd5e1; font-size:15px; line-height:1.6; max-width:680px; margin:0; }
.pt-updated { margin-top:14px; font-size:12.5px; font-weight:700; color:var(--text-light, #94a3b8); }

/* Body: TOC + doc */
.pt-body { max-width:1020px; margin:0 auto; padding:36px 22px 60px; display:grid; grid-template-columns:250px minmax(0,1fr); gap:36px; align-items:start; }
.pt-toc { position:sticky; top:76px; border:1px solid var(--border, #e2e8f0); border-radius:14px; padding:14px 16px; display:flex; flex-direction:column; gap:7px; }
.pt-toc-h { font-size:11px; font-weight:900; text-transform:uppercase; letter-spacing:.07em; color:var(--text-light, #94a3b8); margin-bottom:3px; }
.pt-toc a { font-size:12.5px; font-weight:600; color:#475569; text-decoration:none; line-height:1.4; }
.pt-toc a:hover { color:#0f766e; }

.pt-doc section { scroll-margin-top:80px; margin-bottom:30px; }
.pt-doc h2 { font-size:19px; font-weight:900; color:var(--ink); margin:0 0 10px; padding-bottom:8px; border-bottom:1px solid #eef2f6; }
.pt-doc p { font-size:14.5px; color:#334155; line-height:1.7; margin:0 0 10px; }
.pt-doc ul { margin:0 0 10px; padding-inline-start:20px; display:flex; flex-direction:column; gap:8px; }
.pt-doc li { font-size:14.5px; color:#334155; line-height:1.65; }
.pt-doc li ul { margin-top:8px; }
.pt-doc b { color:var(--ink); }
.pt-callout { background:#f0fdfa; border:1px solid #99f6e4; border-radius:12px; padding:12px 15px; color:#134e4a; }
.pt-contact { color:var(--text-muted, #64748b); font-size:13.5px; }

/* Footer */
.pt-foot { background:#0b1220; color:var(--text-light, #94a3b8); padding:20px 22px; display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; font-size:13px; }
.pt-foot-links { display:flex; gap:18px; }
.pt-foot-links a { color:#cbd5e1; text-decoration:none; font-weight:700; }
.pt-foot-links a:hover { color:#fff; }

@media (max-width:800px) {
  .pt-body { grid-template-columns:1fr; gap:22px; }
  .pt-toc { position:static; }
  .pt-hero h1 { font-size:26px; }
}

/* Narrow phones (360px-class) */
@media (max-width:600px) {
  /* Hero: cap h1 at phone size, tighten gutters */
  .pt-hero { padding:32px 16px 28px; }
  .pt-hero h1 { font-size:22px; }

  /* Gutters + nested list indents */
  .pt-body { padding:24px 16px 48px; }
  .pt-foot { padding:18px 16px; }
  .pt-doc ul { padding-inline-start:18px; }
  .pt-doc li ul { padding-inline-start:16px; }

  /* TOC: comfortable tap spacing */
  .pt-toc { gap:10px; }
  .pt-toc a { padding:2px 0; }
}
/* The public business site has no dashboard theme switch. */
@media (prefers-color-scheme: dark) {
  .pt {
    color-scheme:dark;
    --ink:#f1f5fb;
    --surface:#0e1522;
    --text:#e2e8f0;
    --border:#334155;
    --text-muted:#b2c2d5;
    --primary-ink:#71e1cf;
  }
  .pt :deep(.bh) {
    --bh-ink:var(--ink);
    --bh-muted:var(--text-muted);
    background:#172233;
    border-color:var(--border);
  }
  .pt :deep(.lang) { --brand:var(--primary-ink); --danger-ink:#fda4af }
  .pt :deep(.lang-trigger), .pt :deep(.lang-opt) { color:var(--text) }
  .pt :deep(.lang-opt.sel), .pt :deep(.lang-opt:hover), .pt :deep(.lang-trigger:hover) {
    background:#133631;
    color:var(--primary-ink);
  }
  .pt-doc section :is(p, li), .pt-toc a { color:var(--text) }
  .pt-doc section a, .pt-toc a:hover { color:var(--primary-ink) }
  .pt-doc h2 { border-color:var(--border) }
  .pt-callout { background:#133631; border-color:#256c61 }
}
</style>
