# Bookboll · My Wallet and provider loyalty

This is the implementation roadmap supplied by the project owner on 18 December 2026. Use its ten batch numbers for this project. The earlier wallet simplification and payout projects have their own numbering.

## Resume work here

- **Batch 7 is the customer rewards experience.** Check My Wallet, provider details, expiry and history, eligible services, marketplace discovery, confirmation and completed bookings. Provider reporting alone does not complete this batch.
- **Batch 8 is checkout, commission and payment integration.** Prior work called “Batch 6” shipped part of this scope for marketplace bookings and membership purchases. Check remaining channels and safeguards individually.
- **Batch 9 is refunds, reconciliation, permissions and analytics. Batch 10 is testing, migration and release.** Keep permissions and programmes at their existing settings until the relevant change is implemented and verified.
- Compare the current preview branch with the acceptance criteria before starting the next batch. Record what was tested, what remains and the preview commit when handing off. The check marks in the planned test matrix indicate required coverage.

## Preview checkpoint · 18 December 2026

Preview commit 928473d2 includes customer reward history and provider activity. The customer and owner views passed desktop and mobile checks in both themes. Check the rest of Batch 7 against the criteria below before advancing to Batch 8.

## Historical evidence

The Batch 1 preview report recorded AUD 388.05 cleared and AUD 190.35 pending, totalling AUD 578.40 protected credit. The reconciliation difference was AUD 0.00, with zero unverified reserves. Three provider transfers reserved another AUD 246.20 separately. The report counted 835 backend and 467 frontend tests, wallet and refund simulations, and desktop and mobile checks in light and dark mode. Existing balances were preserved. No real money moved and no test records were retained in that run.

At that milestone customer choices were disabled pending the later screens and card automation. Manual payouts required verified bank coverage whenever protected funds existed. These are historical observations. Check the latest deployment and settings for current behaviour.

## Original implementation plan

The original proposal follows. Its opening and closing statements describe the planning stage. The proposed deadlines, permissions and test matrix are targets, not evidence of deployment.

---

# Bookboll — My Wallet & Provider Loyalty
## Complete implementation plan

I recommend treating this as one connected project with **10 implementation batches**, divided into three phases.

| Phase | Scope | Batches |
|---|---|---|
| **Phase 1** | Customer wallet and simplified refunds | 1–4 |
| **Phase 2** | Provider-managed loyalty programmes | 5–8 |
| **Phase 3** | Financial reconciliation and final verification | 9–10 |

The goal is to give customers one wallet, give providers control over customer retention, minimize administrative work and keep Bookboll's financial accounting straightforward.

---

# The proposed financial model

Before implementing anything, I would establish these permanent rules.

| Type of value | Funded by | Can be spent | Can be withdrawn |
|---|---|---|---|
| Accepted refund credit | Original payment | Across Bookboll | No |
| Host earnings | Event joiners | Across Bookboll | No |
| Provider loyalty points | Provider discount | Issuing provider only | No |
| Pending refund decision | Reserved original funds | Awaiting decision | Original card only |
| Provider earnings | Completed sales | Provider payout | Yes |
| Bookboll earnings | Commissions and owned sales | Company payout | Yes |

Customer credit remains fully protected from company and provider payouts.

Provider loyalty points are applied as discounts before calculating commissions and never enter the protected cash pool.

---

# PHASE 1 — My Wallet and automated refunds

## Batch 1 — Refund infrastructure and protected funds

**Objective:** Establish the new financial mechanics before changing the customer experience.

### New refund lifecycle

```text
Approved refund
       │
       ▼
Reserve funds immediately
       │
       ▼
Awaiting customer decision
       │
       ├── Accept Bookboll credit
       │         │
       │         ▼
       │    Permanent wallet credit
       │
       └── Refund to original card
                 │
                 ▼
           Stripe processing
                 │
                 ▼
           Refund completed
```

### Implementation

- Introduce a pending refund decision record.
- Reserve the full eligible refund amount upon approval.
- Reverse the original seller's financial allocation once.
- Preserve the existing provider versus Bookboll fee responsibility.
- Protect pending decisions from all payouts.
- Maintain original checkout currency and recorded AUD backing.
- Prevent simultaneous acceptance and card refunds.
- Preserve existing refund and transaction history.

### Protected funds structure

Within the existing protected customer funds ledger:

| Category | Purpose |
|---|---|
| Awaiting customer decision | Approved refunds awaiting selection |
| Available credit | Accepted refunds and cleared host earnings |
| Pending credit | Earnings awaiting clearance |
| In checkout | Credit reserved during payment |
| Returning to card | Stripe refunds in progress |

No additional standalone wallet is necessary.

**Completion requirement:** Every refund remains fully accounted for throughout its lifecycle, without duplicate seller deductions.

---

## Batch 2 — Redesigned My Wallet

**Objective:** Replace the separate customer credit wallet and rewards experiences with one modern, mobile-friendly destination.

I checked the current navigation. We currently have separate `/my-credit-wallet` and `/rewards` destinations. I recommend consolidating these into `/my-wallet` while preserving existing links through redirects.

### Navigation changes

- Personal account navigation
- Desktop profile dropdown
- Mobile hamburger menu
- Account settings
- Booking and membership checkout
- Event joining
- Refund notifications
- Provider websites where applicable

Use one consistent **Wallet** icon throughout.

### Proposed My Wallet design

> ## My wallet
>
> **Overview**　 Activity　 Rewards　 Refunds
>
> ---
>
> **Available to spend**
>
> # QAR 150.00
>
> Refund credit QAR 100.00 · Host earnings QAR 50.00
>
> 🕒 QAR 30.00 pending clearance
>
> ---
>
> 🟠 **Choose your refund method**
>
> Football booking · QAR 80.00
> Respond by 25 December
>
> **Choose refund method →**
>
> ---
>
> **My rewards**　　　　　　　　　View all →
>
> 🎾 Doha Padel Club
> **1,250 points** · Up to QAR 62.50 in savings
>
> ---
>
> **Recent activity**
>
> ↙ Booking refund　　　　　　 **+QAR 100.00**
> ↗ Membership payment　　　 **−QAR 30.00**
> ↙ Event earnings　　　　　　 **+QAR 50.00**

### Four wallet tabs

| Tab | Contents |
|---|---|
| Overview | Available balances, pending actions and recent activity |
| Activity | All credit transactions, earnings and spending |
| Rewards | Individual provider loyalty programmes |
| Refunds | Pending decisions, processing refunds and history |

### Design standards

- Separate balances by currency.
- Green incoming transactions and red deductions.
- Amber pending actions.
- Consistent icons and status badges.
- Expandable transaction details.
- Mobile-friendly drawers.
- Proper light and dark modes.
- Clear empty states.
- Minimal explanatory text.

**Completion requirement:** Customers can understand their available money, pending actions and rewards within a few seconds.

---

## Batch 3 — Customer-selected refunds

**Objective:** Eliminate routine customer support requests for card refunds.

### Customer cancellation experience

When a customer cancels an eligible purchase, present the refund choice directly inside the cancellation confirmation.

For refunds initiated by Bookboll or resulting from an event cancellation, send the customer a wallet notification and email.

### Proposed refund screen

> ## Your refund is ready
>
> **QAR 100.00**
>
> Football booking · 20 December
>
> ---
>
> 💼 **Bookboll credit**
> Available immediately after acceptance.
>
> Use for bookings, memberships and events.
> Cannot be withdrawn once accepted.
>
> **Accept QAR 100 credit**
>
> ---
>
> 💳 **Original payment method**
> Visa ending 4242
>
> Returned through Stripe.
>
> **Refund QAR 100 to card**
>
> ---
>
> Your selection is final once confirmed.

Both options should have equal visibility. Neither should be preselected.

### Recommended response deadline

| When | Action |
|---|---|
| Immediately | Email and in-app notification |
| After 24 hours | First reminder |
| After 5 days | Final reminder |
| After 7 days | Automatic eligible card refund |

The seven-day default should be configurable by Bookboll and validated against applicable refund requirements before launch.

### Refund eligibility

| Scenario | Treatment |
|---|---|
| Eligible booking cancellation | Customer chooses |
| Eligible membership refund | Customer chooses |
| Fully paid player cancels at least 48 hours before event | Customer chooses |
| Voluntary cancellation of event deposit | Non-refundable |
| Entire event cancelled | Customer chooses, including deposits |
| Wallet-funded purchase | Restore wallet credit |
| Mixed card and wallet payment | Restore credit and offer choice for eligible card amount |
| Loyalty-funded discount | Restore eligible points |
| Offline payment | Offline settlement |

### Permanent credit protection

Once credit is accepted:

- No subsequent card conversion.
- No partial cash withdrawals.
- No conversion through another booking cancellation.
- No transfers between customers.
- No conversion of host earnings into cash.

Existing customers' previously issued refundable credit will retain its original rights.

**Completion requirement:** Customers can handle ordinary eligible refunds independently.

---

## Batch 4 — Stripe automation and admin simplification

**Objective:** Make refund processing automatic and leave administrators responsible for exceptions.

### Automated processing

- Customer-selected Stripe refunds.
- Automatic processing of expired decisions.
- Verified Stripe webhook handling.
- Duplicate refund prevention.
- Failed refund recovery.
- Original payment and currency validation.
- Automatic refund receipts and notifications.
- Scheduled checks for unresolved refunds.
- Stripe liquidity monitoring.

### Redesigned admin Customer Wallets

**Payments → Customer wallets**

| Tab | Purpose |
|---|---|
| Customer balances | Customer credit and activity |
| Refund requests | Awaiting decisions and processing |
| Protected funds | Reserved funds and reconciliation |
| Needs attention | Failed or exceptional transactions |

### Admin refund workflow

When an administrator approves an eligible refund, show:

> **Refund summary**
>
> Customer refund　　　　　 QAR 100.00
> Provider deduction　　　　 QAR 90.00
> Bookboll share reversed　　 QAR 10.00
>
> **Who covers applicable refund costs?**
>
> ○ Provider
> ○ Bookboll
>
> **Approve and notify customer →**

Actual amounts will reflect the original sale, processing costs and selected fee responsibility.

Platform Admins and Super Admins retain exceptional refund management permissions. Providers remain unable to issue online wallet or card refunds.

### Update the shared transaction drawer

Extend the refund breakdown we just implemented with:

- Awaiting customer decision
- Accepted as permanent credit
- Returned to card
- Remaining credit
- Credit spent
- Total refunded
- Provider deduction
- Fee responsibility
- Refund timeline

**Completion requirement:** Routine refunds require no administrator intervention after approval.

---

# PHASE 2 — Provider-based loyalty rewards

## Batch 5 — Loyalty programme infrastructure

**Objective:** Transition from marketplace-funded loyalty to provider-managed loyalty.

Each programme belongs to a provider business, with appropriate currency restrictions.

### Programme ownership

```text
Provider business
       │
       ├── Loyalty programme
       │       ├── Earning rules
       │       ├── Redemption rules
       │       ├── Eligible venues
       │       ├── Eligible listings
       │       └── Eligible memberships
       │
       └── Customer points balances
               ├── Available
               ├── Pending
               ├── Reserved
               ├── Redeemed
               └── Expired
```

### Core accounting principles

- Points are promotional discounts.
- Points have no cash withdrawal value.
- Points cannot be exchanged between providers.
- Points do not enter the Bookboll balance.
- Points do not enter the protected credit pool.
- Commission is calculated after eligible loyalty discounts.
- Every earning and redemption has a traceable source.

### Historical marketplace rewards

I recommend retiring the existing marketplace-wide programme gradually.

- Stop issuing new marketplace points at the agreed transition.
- Preserve existing customer points and redemption promises.
- Show them separately as **Bookboll rewards**.
- Continue supporting eligible redemption under the old rules.
- Retire the legacy programme when its obligations have been fulfilled.

We should avoid automatically transferring existing points to providers who never agreed to fund them.

**Completion requirement:** Existing and new loyalty programmes can coexist without affecting historical balances.

---

## Batch 6 — Provider loyalty management dashboard

**Objective:** Allow providers to launch and manage their own loyalty programmes without technical knowledge.

### New dashboard navigation

**Marketing → Loyalty rewards**

### Dashboard tabs

| Tab | Purpose |
|---|---|
| Overview | Performance and programme status |
| Programme settings | Earning and redemption configuration |
| Customers | Individual points balances |
| Activity | All points movements |
| Analytics | Retention and financial performance |

### Programme creation workflow

#### Step 1 — Choose your programme

| Template | Effective reward | Maximum redemption |
|---|---:|---:|
| 🌱 Starter | 2% | 15% |
| ⭐ Recommended | 5% | 25% |
| 🚀 Growth | 10% | 30% |
| ⚙️ Custom | Configurable | Configurable |

#### Step 2 — Define earning rules

- Programme name
- Points earned per currency unit
- Minimum purchase amount
- Points validity
- Eligible payment channels
- When points become available

#### Step 3 — Define redemption rules

- Points required per currency unit of discount
- Minimum redemption
- Maximum percentage per purchase
- Whether promotional offers can be combined
- Eligible products and services

#### Step 4 — Choose where it applies

- All venues
- Selected venues
- Selected listings
- Membership programmes
- Marketplace
- Provider website
- Dashboard payment links

#### Step 5 — Review and activate

The provider should see a live financial simulation.

| Example sale | Amount |
|---|---:|
| Original price | QAR 100.00 |
| Loyalty discount | −QAR 20.00 |
| Customer pays | **QAR 80.00** |
| Bookboll fee at 10% | −QAR 8.00 |
| Provider earnings before processing | **QAR 72.00** |

### Programme safeguards

- Prevent unreasonable configurations.
- Show the effective reward percentage automatically.
- Warn providers about excessive combined discounts.
- Protect previously earned points when settings change.
- Allow pausing new earnings while honoring existing balances.
- Require authorized approval for manual points adjustments.

**Completion requirement:** A provider can create and understand a loyalty programme using a simple guided workflow.

---

## Batch 7 — Customer rewards experience

**Objective:** Make loyalty visible and useful throughout the customer journey.

### My Wallet → Rewards

> ## My rewards
>
> ### 🎾 Doha Padel Club
>
> **1,250 points**
>
> Worth up to **QAR 62.50**
>
> 200 points expire on 31 March
>
> **Explore eligible listings →**
>
> ---
>
> ### ⚽ Aspire Football Academy
>
> **600 points**
>
> Worth up to **QAR 30.00**
>
> **View membership plans →**

### Individual provider rewards page

- Available points
- Pending points
- Estimated discount value
- Upcoming expirations
- How to earn
- How to redeem
- Eligible venues and services
- Transaction history

### Marketplace improvements

Display concise rewards information where it helps customers make decisions.

| Location | Example |
|---|---|
| Venue page | ⭐ Earn rewards at this venue |
| Listing card | Earn up to 100 points |
| Listing details | You have QAR 20 in available rewards |
| Membership details | Earn rewards with each eligible payment |
| Checkout | Use 400 points to save QAR 20 |
| Confirmation | 80 points pending |
| Completed booking | 80 points earned |

Customers should automatically participate in eligible programmes where permitted, without an additional registration workflow.

**Completion requirement:** Customers can discover, understand and redeem provider rewards without contacting support.

---

## Batch 8 — Checkout, commission and payment integration

**Objective:** Apply rewards consistently across eligible sales without introducing wallet accounting complexity.

### Universal calculation order

```text
Original selling price
          ↓
Eligible promotional discounts
          ↓
Provider loyalty discount
          ↓
Discounted selling price
          ↓
Applicable commission calculation
          ↓
Bookboll credit payment
          ↓
Remaining payment collection
```

### Example customer checkout

| Item | Amount |
|---|---:|
| Football booking | QAR 100.00 |
| 🎁 Loyalty rewards | −QAR 20.00 |
| **Discounted total** | **QAR 80.00** |
| 💼 Bookboll credit | −QAR 30.00 |
| **Pay by card** | **QAR 50.00** |

⭐ Earn 80 points after completing your booking.

### Commission calculation

For a standard 10% marketplace sale:

| Distribution | Amount |
|---|---:|
| Discounted sale | QAR 80.00 |
| Bookboll commission | QAR 8.00 |
| Provider share | QAR 72.00 |

Processing costs are recorded separately based on actual payment processing.

Existing dashboard collection rules remain respected, including charging the applicable dashboard online fee only on its eligible online collection and maintaining zero offline platform fees.

### Supported channels

| Channel | Earn | Redeem |
|---|:---:|:---:|
| Marketplace bookings | ✅ | ✅ |
| Provider website bookings | ✅ | ✅ |
| Dashboard online payment links | ✅ | ✅ |
| Provider memberships | ✅ | ✅ |
| Membership renewals | ✅ | Optional |
| Offline collections | Optional later | Optional later |
| Customer-hosted event joining | ❌ | ❌ |
| Bookboll-owned sales | Own programme | Own programme |

### Additional considerations

- Multiple-slot bookings.
- Combined membership periods.
- Advance payments.
- Deposit and arrival payments.
- Last-minute offers.
- Comeback offers.
- Promotional codes.
- Expired payment links.
- Failed payments and abandoned checkouts.
- Automatic release of reserved rewards.
- Explicit customer consent before applying rewards to recurring payments.

I recommend disabling discount stacking by default until each provider explicitly enables it.

**Completion requirement:** Discounts, credit, commissions and payment processing reconcile correctly across every supported checkout.

---

# PHASE 3 — Reconciliation and verification

## Batch 9 — Refunds, reconciliation, permissions and analytics

**Objective:** Connect the new wallet and loyalty systems to all financial and administrative workflows.

### Mixed payment refund example

A customer originally paid for a QAR 100 booking using:

| Contribution | Amount |
|---|---:|
| Provider rewards | QAR 20 |
| Bookboll credit | QAR 30 |
| Card payment | QAR 50 |

For a fully refundable cancellation:

| Action | Result |
|---|---:|
| Restore provider loyalty points | QAR 20 equivalent |
| Restore permanent Bookboll credit | QAR 30 |
| Offer customer refund choice | QAR 50 |
| Reverse newly earned points | Applicable amount |

The maximum amount eligible for a card refund is QAR 50.

For partial cancellations, the system uses the contribution assigned to each original item.

### Update all financial screens

- Bookboll balance
- Provider wallets
- Customer wallets
- Protected funds
- Payment details
- Booking details
- Membership details
- Event payment details
- Receipts and invoices
- Financial exports
- Payout reconciliation

Every relevant transaction should separately identify:

- Original selling price
- Promotional discount
- Loyalty discount
- Net selling price
- Wallet payment
- Card payment
- Platform commission
- Processing cost
- Refund outcome

### Provider permissions

| Permission | Owner | Manager | Supervisor | Staff | Viewer |
|---|:---:|:---:|:---:|:---:|:---:|
| View loyalty programme | ✅ | ✅ | ✅ | ✅ | ✅ |
| Configure programme | ✅ | ✅ | Custom | — | — |
| View customer points | ✅ | ✅ | ✅ | Scoped | Scoped |
| Adjust points manually | ✅ | Custom | — | — | — |
| Export loyalty data | ✅ | Custom | — | — | — |
| Pause programme | ✅ | Custom | — | — | — |

These are proposed defaults, with existing venue, listing, membership and business access restrictions enforced.

### Provider analytics

- Enrolled customers
- Active returning customers
- Points earned and redeemed
- Points outstanding
- Expiring rewards
- Discounts issued
- Repeat purchase rate
- Sales involving loyalty discounts
- Average purchase value
- Programme performance over time

### Financial safeguards

- No payout of protected customer funds.
- No cash withdrawal of loyalty rewards.
- No double redemption.
- No duplicate seller deduction.
- No accidental commission on pre-discount prices.
- No customer access to another provider's points.
- No duplicate reward issuance from repeated payment notifications.

---

## Batch 10 — Full testing, migration and release

**Objective:** Verify the complete system with actual preview accounts and sandbox transactions.

### Customer wallet testing

- Accept permanent credit.
- Refund directly to the original card.
- Allow refund decision to expire.
- Retry failed Stripe refunds.
- Spend accepted credit.
- Cancel purchases made with credit.
- Spend event host earnings.
- Verify permanent credit remains non-withdrawable.
- Verify multiple checkout currencies.

### Loyalty testing

- Create multiple provider programmes.
- Earn and redeem points.
- Verify provider isolation.
- Change programme rules.
- Test points expiration.
- Cancel discounted purchases.
- Restore redeemed rewards.
- Reverse previously earned rewards.
- Test concurrent checkouts.
- Test disabled programmes and historical balances.

### Financial testing

Use fresh sandbox payments covering:

- Marketplace bookings
- Provider website bookings
- Dashboard online payments
- Membership purchases and renewals
- Customer-hosted events
- Deposits
- Combined bookings
- Mixed credit and loyalty purchases
- Partial cancellations
- Stripe webhook retries
- Provider wallet shortfalls
- Company and provider payout safeguards

### Design verification

| Screen | Desktop light | Desktop dark | Mobile light | Mobile dark |
|---|:---:|:---:|:---:|:---:|
| My Wallet | ✓ | ✓ | ✓ | ✓ |
| My Rewards | ✓ | ✓ | ✓ | ✓ |
| Refund decisions | ✓ | ✓ | ✓ | ✓ |
| Customer checkout | ✓ | ✓ | ✓ | ✓ |
| Provider loyalty setup | ✓ | ✓ | ✓ | ✓ |
| Provider analytics | ✓ | ✓ | ✓ | ✓ |
| Customer wallets | ✓ | ✓ | ✓ | ✓ |
| Provider wallets | ✓ | ✓ | ✓ | ✓ |
| Bookboll balance | ✓ | ✓ | ✓ | ✓ |
| Payment details | ✓ | ✓ | ✓ | ✓ |

These are planned acceptance checks. Each batch will also have its own automated and preview verification before proceeding.

### Migration and release

- Preserve all historical financial transactions.
- Preserve existing receipt and invoice links.
- Preserve historical customer credit rights.
- Preserve previously earned marketplace points.
- Maintain existing customer URLs through redirects.
- Enable features progressively using configuration controls.
- Pilot loyalty with selected preview providers.
- Clean up temporary sandbox fixtures while preserving required financial audit records.
- Prepare a final reconciliation and release report.

---

# Recommended implementation priorities

| Batch | Deliverable | Priority |
|---|---|---|
| **1** | Refund infrastructure and protected funds | Critical |
| **2** | Redesigned My Wallet | High |
| **3** | Customer refund choices | Critical |
| **4** | Automated Stripe refunds and admin simplification | Critical |
| **5** | Provider loyalty infrastructure | Critical |
| **6** | Provider loyalty dashboard | High |
| **7** | Customer rewards experience | High |
| **8** | Checkout and commission integration | Critical |
| **9** | Reconciliation, permissions and analytics | Critical |
| **10** | Full testing and migration | Critical |

## My final recommendation

I would implement this in two independently releasable stages.

**Release 1 — Batches 1–4**

Customers receive the redesigned wallet, self-service refund decisions and automated card refunds. Existing loyalty continues operating during this stage.

**Release 2 — Batches 5–10**

Providers receive their own loyalty programmes, customers receive unified rewards management, and Bookboll transitions away from marketplace-funded loyalty.

This allows us to deliver the refund simplification earlier without waiting for the entire loyalty system.

The result should be a considerably simpler financial system for Bookboll, less support work, clearer customer choices and a valuable new retention feature for providers.

**No implementation changes have been made yet. This is the complete proposed roadmap, starting with Batch 1.**
