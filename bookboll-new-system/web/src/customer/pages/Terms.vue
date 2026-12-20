<script setup>
import { appLang } from '../../lib/autoTranslate.js'
import PublishedPolicy from '../../../../shared/PublishedPolicy.vue'
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { cancellationNotice, cancellationRule, paymentDeadline, refundFeeRule, trialRule } from '../../../../shared/bookingPolicies.js'
import { useSeo } from '../../lib/seo.js'
import { businessHomeUrl } from '../../lib/crossApp.js'
import { ScrollText } from 'lucide-vue-next'

useSeo({
  exactTitle: 'Terms & Conditions | Bookboll',
  description: 'The terms for booking venues, joining membership programs and community events on Bookboll: payments and deposits, refunds and cancellations, entry passes, fair-use and account rules.',
  path: '/terms',
})

const { policies, failed, reload } = useBookingPolicies()
const UPDATED = '16 December 2026'

const SECTIONS = [
  { id: 'about', n: 1, title: 'About these terms' },
  { id: 'account', n: 2, title: 'Your account & identity' },
  { id: 'bookings', n: 3, title: 'Bookings & slot holds' },
  { id: 'payments', n: 4, title: 'Payments & deposits' },
  { id: 'refunds', n: 5, title: 'Cancellations, refunds & no-shows' },
  { id: 'memberships', n: 6, title: 'Academy and membership listings' },
  { id: 'offers', n: 7, title: 'Promo codes & loyalty points' },
  { id: 'events', n: 8, title: 'Community games, hangouts & tournaments' },
  { id: 'prizes', n: 9, title: 'Prize pots & event money' },
  { id: 'entry', n: 10, title: 'Entry passes & check-in at the venue' },
  { id: 'social', n: 11, title: 'Profiles, posts & messages' },
  { id: 'conduct', n: 12, title: 'Fair use, conduct & bans' },
  { id: 'marketing', n: 13, title: 'Messages & marketing' },
  { id: 'data', n: 14, title: 'Your data' },
  { id: 'liability', n: 15, title: 'Liability' },
  { id: 'changes', n: 16, title: 'Changes & contact' },
]
</script>

<template>
  <PublishedPolicy policy="customer">
    <template #links="{ar}"><a :href="businessHomeUrl('/terms')">{{ar?'شروط مقدمي الخدمة':'Provider terms'}}</a></template>
  <div class="tc">
    <header class="tc-hero">
      <div class="tc-badge"><ScrollText :size="14" /> Customer agreement</div>
      <h1>Terms &amp; Conditions</h1>
      <p class="tc-sub">The short, honest rules for booking venues, joining memberships and playing in community events.</p>
      <div class="tc-updated">Last updated: {{ UPDATED }}</div>
    </header>

    <nav class="tc-toc" aria-label="Contents">
      <a v-for="s in SECTIONS" :key="s.id" :href="'#' + s.id">{{ s.n }}. {{ s.title }}</a>
    </nav>

    <article class="tc-doc">
      <section id="about">
        <h2>1. About these terms</h2>
        <p>These terms are an agreement between you (the customer) and Bookboll for using the Bookboll marketplace and the provider booking websites Bookboll powers. When you book a venue, join a membership or event, you also enter a direct relationship with that <b>provider</b> (the business running the venue or program) — they deliver the service; Bookboll runs the booking platform.</p>
      </section>

      <section id="account">
        <h2>2. Your account &amp; identity</h2>
        <ul>
          <li>You need an account to complete a booking or event signup. Keep your name, email and phone number accurate — they are used for confirmations and for identifying you at the venue.</li>
          <li>Your phone number may be verified with a one-time code (WhatsApp or SMS). One person per account; don't share accounts or impersonate others.</li>
          <li>You must be legally able to enter this agreement, or have a parent/guardian book on your behalf.</li>
        </ul>
      </section>

      <section id="bookings">
        <h2>3. Bookings &amp; slot holds</h2>
        <ul>
          <li>When you select time slots, we reserve them <template v-if="policies">for <b>{{ policies.booking_hold_minutes }} {{ policies.booking_hold_minutes === 1 ? 'minute' : 'minutes' }}</b> </template>while you complete checkout. If the timer runs out, the slots are released for other customers and you'll need to pick again.</li>
          <li v-if="policies?.deposit_payment_timeout_minutes > 0">{{ paymentDeadline(policies.deposit_payment_timeout_minutes) }}</li>
          <li v-if="failed" role="status">Current booking notices could not be loaded. <button type="button" @click="reload">Retry</button></li>
          <li>A booking exists only when checkout completes and you see the confirmation. Prices, availability and any venue rules shown at checkout are the ones that apply.</li>
          <li>Booked time is for the activity, capacity and duration shown on the listing.</li>
        </ul>
      </section>

      <section id="payments">
        <h2>4. Payments &amp; deposits</h2>
        <p class="tc-callout"><b>Your deposit counts toward the booking price.</b> It secures your slot. If you cancel or miss the session, your online deposit is non-refundable, including inside the refundable window. Your statutory rights are unaffected. Your booking shows the balance due on arrival.</p>
        <ul>
          <li>Payment options vary per venue. Depending on the venue and where you book, you'll pay one of: an <b>online deposit</b> (rest on arrival, in person), the <b>full amount online</b> (some venues allow this), or — on some providers' own websites — <b>everything at the venue</b>.</li>
          <li>What you pay now vs. at the venue is always itemised at checkout before you confirm. No hidden charges are added afterwards.</li>
          <li>Amounts are charged in the venue's local currency shown at checkout. Any card or bank fees your issuer charges are yours.</li>
        </ul>
      </section>

      <section id="refunds">
        <h2>5. Cancellations, refunds &amp; no-shows</h2>
        <p v-if="$route.query.cancellation === 'late'" class="tc-callout" role="status"><b>Booking cancelled.</b> The refundable window had closed, so no refund is due. <RouterLink to="/my-bookings">Return to My bookings</RouterLink></p>
        <ul>
          <li>{{ cancellationRule }}</li>
          <li v-if="policies">{{ cancellationNotice(policies.cancellation_hours) }}</li>
          <li><b>Bank charges and online payment gateway fees.</b> {{ refundFeeRule }} Your card issuer may apply its own exchange rate if your account currency differs from the checkout currency.</li>
          <li>My bookings shows the deadline for your booking in the venue’s time zone. Within the refundable window, you can request a refund of your full online payment or any separately paid online balance. The venue handles money paid directly to it. Contact the venue or Bookboll if a payment needs reconciliation.</li>
          <li v-if="policies?.noshow_policy" class="public-notice">{{ policies.noshow_policy }}</li>
          <li><b>Refund choices.</b> For eligible refunds, choose Bookboll credit or the original payment method in My Wallet. If a deadline is shown and you haven’t chosen by then, we’ll return eligible funds to your original card. Accepted credit stays in your wallet and cannot be withdrawn. Contact support about older unused refund credit. Host earnings and points cannot be withdrawn.</li>
          <li><b>Direct refunds.</b> Providers cannot issue credits or card refunds through Bookboll. If you arrange a refund directly with a provider, check your wallet and payment history first to avoid a duplicate refund.</li>
          <li><b>Refund timing.</b> Refunds to the original payment method usually arrive within 5–10 business days after issue. Your bank may take longer. Credit does not change whether a booking is refundable.</li>
          <li><b>If the provider cancels on you</b> (court closed, class cancelled), contact the provider: rebooking, credit or any money back for amounts they hold is handled by them under their own policy and the law that applies to them.</li>
          <li>Refunds use the discounted price. Eligible points are restored and points earned on the refunded portion are reversed.</li>
          <li>Repeated no-shows can lead to booking restrictions or a ban (see section 12).</li>
        </ul>
      </section>

      <section id="memberships">
        <h2>6. Academy and membership listings</h2>
        <p>Your selected plan sets the price, access dates, payment schedule and cancellation terms. These are shown before you join. Your existing membership follows the terms agreed at enrolment.</p>
        <p>{{ trialRule }}</p>
        <p v-if="policies?.trial_cancel_policy" class="public-notice">{{ policies.trial_cancel_policy }}</p>
      </section>

      <section id="offers">
        <h2>7. Promo codes &amp; loyalty points</h2>
        <ul>
          <li>Promo codes apply to the payment being made today, respect their published limits (audience, usage caps, expiry) and can't be exchanged for cash.</li>
          <li>Participating businesses set their own earning, expiry and discount rules. Use points with the same business in the same currency. See My rewards for details.</li>
          <li>Checkout shows your discount before you pay. Points have no cash value. Previous Bookboll points keep their original country and redemption rules.</li>
          <li>Abusing offers (fake accounts, card cycling, code sharing outside the rules) forfeits the benefit and can lead to a ban.</li>
        </ul>
      </section>

      <section id="events">
        <h2>8. Hosted games &amp; community events</h2>
        <p class="tc-callout" v-if="appLang === 'ar'" data-no-translate>ينظّم المضيف الفعالية ويديرها. تعرض بوكبول الفعالية وتدير طلبات الانضمام وتعالج مدفوعات المشاركة الإلكترونية عند الدفع. حجز المضيف للمكان عملية شراء مستقلة.</p>
        <p class="tc-callout" v-else>The host organises and runs the event. Bookboll lists it, manages join requests and processes online spot payments at checkout. The host’s venue booking is a separate purchase.</p>
        <ul>
          <li><b>Hosting.</b> When a host books a venue for an event, that court reservation is a normal booking — the deposit the host pays is <b>non-refundable</b>, like any booking deposit, including if the event doesn't fill and the host cancels.</li>
          <li><b>Joining.</b> New games confirm your spot when payment succeeds. Community events require accepted community membership first. Existing events may retain their original joining arrangements. Hosts may set a <b>joining deadline</b>; no more joins are accepted after it passes.</li>
          <li><b>Spot payments.</b> New paid events offer either full online payment or a host-selected online deposit that covers the Bookboll fee. The default fee is 10% of the spot price for either option; country or city rates may differ and the exact rate is shown before publishing and payment. Any deposit above that fee becomes host booking credit; the remaining spot price is paid directly to the host on arrival. Processing costs are paid from Bookboll’s fee. The event and checkout show your exact payment plan before you agree.</li>
          <li><b>Leaving an event.</b> If you paid in full online, leave through your account at least 48 hours before the scheduled start to get the payment back as Bookboll credit in the same currency. Later cancellations and no-shows receive no refund. If you chose a deposit, it is non-refundable whenever you leave.</li>
          <li><b>Cancelled events.</b> If the host or Bookboll cancels the entire event, players still booked receive their online payment, including any deposit, as a refund. Check My wallet for delivery options. The corresponding host earnings are reversed. Your statutory rights are unaffected.</li>
          <li v-if="appLang === 'ar'" data-no-translate><b>رصيد الحجز للمضيف.</b> تخصم بوكبول رسومها من المبلغ المدفوع إلكترونيًا، سواء كان كامل سعر المشاركة أو عربونًا. يُضاف أي مبلغ متبقٍ إلى رصيد حجز المضيف بعملة الفعالية. يمكن للمضيف استخدامه للحجوزات المؤهلة بالعملة نفسها بعد انتهاء الفعالية وتحقّق بوكبول من توفر الأموال. للمدفوعات بالبطاقة، يلزم تأكيد وصول الأموال إلى Wise. عند استرداد قيمة حجز، يُعاد الرصيد المؤهل بعملته الأصلية. تغطي بوكبول أي عجز إذا سبق صرف الأموال. رصيد المضيف منفصل عن نقاط الولاء ولا يمكن سحبه أو تحويله أو استبداله بنقود. قد يؤدي الاسترداد أو النزاع إلى إلغاء الرصيد المرتبط بالدفعة.</li>
          <li v-else><b>Host booking credit.</b> Bookboll deducts its fee from the amount paid online, whether a full payment or a deposit. Any remainder becomes booking credit in the event currency. The host can use it after the event ends and Bookboll verifies the funds. For card payments, this requires confirmed receipt in Wise. It can pay for eligible bookings in the same currency. Refunding a booking restores the eligible credit in its original currency. Bookboll covers any shortfall if funds have already been paid out. Host credit is separate from loyalty points and cannot be withdrawn, transferred or exchanged for cash. A refund or dispute may reverse the related credit.</li>
          <li><b>Hosting price.</b> No per-spot platform fee is charged to the host upfront. A venue-linked event’s spot price must be at least one tenth of the listing’s base price. Online payment minimums may also apply. New games require a venue reservation and guests are confirmed after payment succeeds. Private groups can organise games through a community; guests must join that community first. Venue reservations remain separate purchases.</li>
          <li><b>Earlier events.</b> Events created under an earlier payment model retain the payment and cancellation terms recorded for that event; the new split does not rewrite earlier transactions.</li>
          <li><b>Player changes.</b> Hosts can remove unpaid players. Paid players must cancel their own spot through their account.</li>
          <li><b>Tournaments.</b> Brackets, match scheduling, scoring and results are managed by the host. Bookboll displays what the host enters; it does not referee, verify results or adjudicate disputes between players and hosts.</li>
          <li><b>No attendance guarantee.</b> Bookboll doesn't guarantee that an event takes place, fills up, or that everyone shows — the host and the joiners are responsible to each other.</li>
          <li><b>Moderation.</b> Events are public group activities. Bookboll may flag or remove unsafe, misleading or rule-breaking events at any time, and hosts who break the rules can be banned.</li>
          <li><b>Own risk.</b> You join events at your own risk — see section 15. What happens at an event is between you, the host and the venue.</li>
        </ul>
      </section>

      <section id="prizes">
        <h2>9. Prize pots &amp; event money</h2>
        <p class="tc-callout"><b>Bookboll is not involved in prize money — at all.</b> A prize pot advertised on an event is offered, funded and paid <b>entirely by the host</b>.</p>
        <ul>
          <li>Bookboll never holds, collects, guarantees, processes or pays out prize money. An advertised pot is the host's promise to the players — not Bookboll's.</li>
          <li>How and when winners are paid is agreed between the players and the host. Bookboll does not arbitrate prize or result disputes.</li>
          <li>The same goes for any other money arranged around an event (side bets, gear, transport): it is between the people involved, at their own risk.</li>
          <li>If a host advertises prizes they don't honour, report it — Bookboll can remove their events and ban them (section 12), but cannot recover or pay the prize.</li>
        </ul>
      </section>

      <section id="entry">
        <h2>10. Entry passes &amp; check-in at the venue</h2>
        <ul>
          <li>Your bookings come with an <b>entry pass</b>: a QR code and a short text code in your account.</li>
          <li>Providers may ask to scan or read your pass on each visit to confirm the booking is really yours and to record attendance. Showing it is part of the service — someone who cannot present a valid pass can be refused entry, and the deposit stays non-refundable.</li>
          <li>Passes, bookings and memberships are personal and <b>non-transferable</b>. Sharing your account or pass so someone else can play or train on your plan counts as abuse and can lead to refusal of entry or a ban (section 12).</li>
        </ul>
      </section>

      <section id="social">
        <h2>11. Profiles, posts &amp; messages</h2>
        <ul>
          <li>Bookboll includes social features on the marketplace: player profiles, posts, follows and direct messages. Using them is optional.</li>
          <li><b>You are responsible for what you post and send.</b> Only share content you have the right to share, and keep it lawful and respectful — no harassment, spam, impersonation or adult/illegal content. Bookboll may remove content and restrict social features for breaches.</li>
          <li>You give Bookboll permission to display the content you post within the platform (that's what posting is). You can delete your posts at any time.</li>
          <li>Setting your profile to private limits who sees it inside the app — treat it as a preference, not a vault. Don't post anything that must stay secret, and never share payment details in messages.</li>
        </ul>
      </section>

      <section id="conduct">
        <h2>12. Fair use, conduct &amp; bans</h2>
        <ul>
          <li>Treat venues, staff, hosts and other players with respect, follow venue rules, and use bookings/memberships only for yourself (and guests where the listing allows).</li>
          <li><b>Providers may refuse entry or ban you from their venue</b> for abuse, repeated no-shows, unpaid balances, safety risks or pass-sharing. A provider ban applies to that provider's venues and programs.</li>
          <li><b>Bookboll may restrict, suspend or close accounts</b> platform-wide for fraud, offer abuse, harassment, fake accounts, prize/event abuse or repeated breaches. Where reasonable, we'll warn you first.</li>
          <li>Bans don't erase money owed, and deposits already paid stay non-refundable.</li>
        </ul>
      </section>

      <section id="marketing">
        <h2>13. Messages &amp; marketing</h2>
        <ul>
          <li>We and your providers send <b>service messages</b> about your bookings and events (confirmations, reminders, changes, one-time sign-in codes) by email, SMS or WhatsApp — these are part of the service.</li>
          <li><b>Marketing</b> (offers &amp; news) is sent only on channels you opted in to — consent is per channel (email, SMS, WhatsApp) — and every marketing email has an unsubscribe link. You can change consent anytime in Account settings or via the unsubscribe page.</li>
          <li>Marketing from a provider you've used is sent by that provider under their own responsibility; unsubscribing from them doesn't affect your Bookboll service messages.</li>
        </ul>
      </section>

      <section id="data">
        <h2>14. Your data</h2>
        <ul>
          <li>Bookboll stores your account details, bookings, memberships, event activity and communication preferences to run the service.</li>
          <li>When you book or join something, the details needed to serve you (name, contact, booking/pass info, form answers) are shared with that provider or host. They may only use them to serve you — and for marketing only with your consent.</li>
          <li>Your data is not sold. You can update your details in Account settings and ask support to close your account; closing it forfeits remaining loyalty points.</li>
        </ul>
      </section>

      <section id="liability">
        <h2>15. Liability</h2>
        <ul>
          <li>Sport carries inherent risk — play within your ability and follow safety instructions. Some activities may require you to accept the venue's or host's waiver before participating.</li>
          <li>The provider is responsible for the venue, equipment and services they deliver; the host is responsible for the event they run; Bookboll is responsible for the booking platform. Bookboll isn't liable for what happens on a provider's premises or at a host's event.</li>
          <li v-if="appLang === 'ar'" data-no-translate>لا تتحمل بوكبول مسؤولية الترتيبات المنفصلة التي تتفق عليها مباشرةً مع مقدمي الخدمات أو المضيفين، مثل الجوائز أو الدفع عند الوصول. تسري قواعد الدفع والاسترداد أعلاه على المبالغ التي تعالجها بوكبول.</li>
          <li v-else>Bookboll is not responsible for separate arrangements you make directly with providers or hosts, such as prizes or payments on arrival. The payment and refund rules above apply to amounts processed by Bookboll.</li>
          <li>Nothing in these terms limits liability that can't lawfully be limited.</li>
        </ul>
      </section>

      <section id="changes">
        <h2>16. Changes &amp; contact</h2>
        <p v-if="appLang === 'ar'" data-no-translate>نعلن عن التغييرات الجوهرية على الموقع. عند سريان الشروط المحدّثة، نطلب منك مراجعة النسخة الحالية وقبولها عند تسجيل الدخول التالي أو قبل إجراء يتطلب الموافقة. للقبول، اختر «الموافقة والمتابعة». لا يُعد تسجيل الدخول أو استخدام بوكبول موافقةً. إذا اخترت «لاحقًا»، يمكنك الاطلاع على سجلاتك الحالية واستخدام خيارات الإلغاء والاسترداد المتاحة. يلزم قبول الشروط قبل إجراء حجز جديد أو شراء عضوية أو استضافة فعالية أو الانضمام إليها. للمساعدة، تواصل مع الدعم من حسابك.</p>
        <p v-else>We announce material changes on the site. When updated terms take effect, we ask you to review and accept the current version at your next sign-in or before an action that requires it. Select “Accept and continue” to agree. Signing in or using Bookboll does not count as acceptance. If you choose “Not now”, you can still view existing records and use available cancellation and refund options. You must accept before making a new booking, buying a membership or hosting or joining an event. For help, contact support from your account.</p>
        <p class="tc-note">Businesses listing on Bookboll are covered by the separate <a :href="businessHomeUrl('/terms')">Provider Terms &amp; Conditions</a>.</p>
      </section>
    </article>
  </div>
  </PublishedPolicy>
</template>

<style scoped>
.public-notice { white-space:pre-line; overflow-wrap:anywhere; }
.tc { max-width: 760px; margin: 0 auto; }
.tc-hero { padding: 6px 0 4px; }
.tc-badge { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 800; color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 12%, var(--surface, white)); padding: 5px 12px; border-radius: 999px; }
.tc h1 { font-size: 30px; font-weight: 900; color: var(--text, #0f172a); margin: 12px 0 8px; }
.tc-sub { font-size: 15px; color: var(--text-secondary, #475569); line-height: 1.6; margin: 0; }
.tc-updated { margin-top: 10px; font-size: 12.5px; font-weight: 700; color: var(--text-light, #94a3b8); }

.tc-toc { display: flex; flex-wrap: wrap; gap: 8px; margin: 20px 0 26px; }
.tc-toc a { font-size: 12.5px; font-weight: 700; color: var(--text-secondary, #475569); text-decoration: none; background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 999px; padding: 7px 12px; }
.tc-toc a:hover { color: var(--brand-ink, var(--brand)); border-color: var(--brand-accent); }

.tc-doc section { scroll-margin-top: 80px; margin-bottom: 26px; }
.tc-doc h2 { font-size: 18px; font-weight: 800; color: var(--text, #0f172a); margin: 0 0 10px; padding-bottom: 8px; border-bottom: 1px solid var(--border, #eef2f6); }
.tc-doc p { font-size: 14.5px; color: var(--text-secondary, #334155); line-height: 1.7; margin: 0 0 10px; }
.tc-doc ul { margin: 0 0 10px; padding-inline-start: 20px; display: flex; flex-direction: column; gap: 8px; }
.tc-doc li { font-size: 14.5px; color: var(--text-secondary, #334155); line-height: 1.65; }
.tc-doc b { color: var(--text, #0f172a); }
.tc-callout { background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 12px; padding: 12px 15px; color: var(--warning-ink, #92400e); }
.tc-note { color: var(--text-muted, #64748b); font-size: 13.5px; }
.tc-note a { color: var(--brand-ink, var(--brand)); font-weight: 700; }

@media (max-width: 760px) {
  .tc h1 { font-size: 22px; }
  .tc-sub { font-size: 14px; }
  .tc-doc h2 { font-size: 16.5px; }
  .tc-doc p, .tc-doc li { font-size: 14px; }
  .tc-toc { gap: 6px; margin: 16px 0 20px; }
  .tc-toc a { padding: 8px 12px; font-size: 12px; }
}
</style>
