# Bookboll accounting posting specification

Status: approved for implementation and preview verification under `bookboll-accounting-2026-12-06-v1`. Prepared 6 December 2026, Asia/Qatar. Production cutover and concrete live transfers remain separately gated.

This specification defines the accounting foundation for provider wallets and the Bookboll balance wallet. It preserves booking, membership and event experiences while replacing competing monetary calculations with one journal. Development and isolated Railway preview deployment are approved. Historical adjustments, authoritative cutover and production money movement retain their separate evidence and approval gates.

Read with [acceptance criteria](ACCOUNTING_ACCEPTANCE_CRITERIA.md), [policy decisions](ACCOUNTING_POLICY_DECISIONS.md) and [worked posting examples](accounting-posting-examples.json). The owner approved the remaining recommendations on 6 December 2026. Actual tax/earning mappings and concrete live-test/cutover facts still require evidence. Examples are illustrative amounts, not proposed prices or fee rates.

Source baseline: commit `d1c9890347ffdf2626bf95cbb1f44c7458a7990f`. Current verification boundaries are in [the wallet implementation report](../bookboll-balance-wallet-revamp-plan.md#external-test-boundary). No implementation or external transaction is performed by this specification.

## 1. Authority and preserved rules

| ID | Rule and authority |
| --- | --- |
| C01 | External-provider payments allocate the saved Bookboll fee and the provider's remainder; ownership is frozen at the economic event, not recalculated from today's venue assignment. Preserve explicit zero rates and historical exceptions. |
| C02 | All online money belonging to Bookboll-owned venues belongs in the Bookboll wallet, less applicable costs. An internal venue/commission reporting split must not create an external provider payable or duplicate income. Explicit user instruction. |
| C03 | Marketplace and provider-site receipts follow the same accounting model. Use each receipt's saved commercial terms. The user's unified deposit configuration supersedes older text suggesting independent deposit amounts for the two surfaces. |
| C04 | Full external-provider online bookings and memberships bear their saved provider-paid processing costs. Bookboll bears initial booking-deposit processing costs; an online arrival payment carries its own provider-paid processing cost. Preserve verified exceptions. |
| C05 | Dispute-specific fees and refund/dispute FX gains and losses follow the payment's original processing-fee payer. This was explicitly selected by the user. Actual returned fees alone are restored. |
| C06 | Initial deposits cover the saved booking commission; any surplus belongs to the provider. The arrival balance is separate and does not incur the booking commission again. Provider-direct arrival cash is not Bookboll bank cash. |
| C07 | Stripe's Wednesday automatic payout is a treasury transfer, not a revenue allocation. The system computes shares from saved transaction economics and actual transaction settlement evidence. Pooled payout totals are used only to reconcile cash. |
| C08 | Under approved D06, provider payouts are generated automatically at month-end, approved by superadmin and then executed automatically; no provider manual withdrawal request or extra routine manual send step. Bookboll withdrawals are manually initiated and approved. A Thursday bank confirmation does not cause an immediate provider payout. |
| C09 | Owner's 6 December decision: no additional fixed precautionary refund floor for now; the proposed AUD 3,000 reserve is not adopted. No blanket provider reserve/14-day hold. Actual obligations, in-flight reservations, ownership and cash-coverage checks still apply. Unknown clearing evidence never creates available funds. |
| C10 | Preserve the current customer cancellation eligibility, saved non-refundable terms and refund permissions. Journal coverage of external partial refunds does not grant a new partial-refund UI permission. |
| C11 | Provider-funded discounts reduce their agreed price; Bookboll-funded rewards/discounts preserve the provider's saved share and cannot be counted as additional cash. Saved promotion funding and caps remain authoritative. |
| C12 | A journal, reserve or recovery change must not charge a fee twice, silently change agreed rates, rewrite history or turn a provider debt into withdrawable company cash. |

The owner confirmed no fixed buffer for now (D01), actual funding-receipt conversion for offline-fee collection (D03), cleared same-provider debt recovery without duplicate revenue/global deductions (D04), Wednesday-to-Wise clearing with bank-arrival checks (D06), recipient-paid Wise costs (D08), and any Wise-supported bank destination chosen by superadmin (D09). The subsequent instruction adopts the remaining recommendations, including D02, debt order, freshness thresholds and numerical payout limits. The authoritative approved parameter table is in the policy register. Preserve existing historical evidence throughout implementation.

`rules-v1.json` remains an existing release input; this document does not edit it. Before implementation release, version and reconcile that file against C02/C03, D02/D03/D05 and the new journal. Its historical own-venue split can remain an analytical breakdown. Older statements about unsupported partial refunds, channel-specific deposits, Wise-only fee collection or unconditional legacy holds are not new authority.

## 2. Complete financial flow inventory

Every enabled writer must map to a row below and a posting template. The default for an unclassified writer is durable capture into suspense plus blocked withdrawal, not omission or guessed ownership. API, mobile, marketplace, provider site, admin, support sessions, jobs, imports and direct processor events are origins of the same economic events.

| Flow | Scope and current implementation anchors | Required treatment |
| --- | --- | --- |
| F01 | Full external-provider booking: `PaymentFinancialContext`, `StripeProcessingFees`, `SettlementWalletLedger` | T01–T04: one captured gross, saved commission, provider remainder, actual fee payer. |
| F02 | Deposit and fee-only historical deposit: same services | T01–T04 for deposit only. No online asset for unpaid arrival balance. Preserve saved deposit and commission. |
| F03 | Arrival cash/card/cheque/provider bank collection: `CheckoutPaymentCollection`, `ManualPaymentCollection`, `PaymentBulkService` | T05: provider-direct principal is informational, not platform cash. No second commission/system fee for the same deposit booking. |
| F04 | Online arrival balance and additional verified collections | New distinct receipt with T01–T04, commission zero when already assessed, provider processing cost. Never treat it as a replay of the deposit. |
| F05 | Bookboll-owned booking, full/deposit/arrival | Full captured amount is company-owned under T02. Own till/bank receipts use T05; they are not Wise wallet cash until transferred and reconciled. |
| F06 | Staff-created bookings, recurring/imported bookings, walk-ins | Saved creator/channel and offline-fee acceptance govern T05–T07. An invoice, unpaid reservation or walk-in claim does not prove cash collection. Changing customer identity causes no monetary posting. |
| F07 | Shared/multi-slot charges: `PaymentReportGroups`, `StripeProcessingFees`, `PaymentRefundService` | One processor asset movement; disjoint allocations per booking/provider. Never add display-parent gross to children. Use T03 rounding and T08 allocation-specific refunds. |
| F08 | Current memberships: `MembershipCollections`, `MembershipBillingService`, `MembershipListingInvoice` | T01–T04 once per paid collection/renewal. Monthly, dated, instalment and upfront terms retain their paid-period mapping. Class attendance is not another sale. |
| F09 | Offline memberships: `MembershipOfflineFees`, `ProviderMemberPayment` | T05/T06 per actual collection; fee void uses T07. Preserve the existing difference between voiding an erroneous membership collection and cancelling a valid staff booking. |
| F10 | Legacy class subscriptions: `CustomerProgramService`, `ClassMembershipDashboardService`, `ProviderWallet`, `WalletTransaction` | Explicit adapter to T01–T09. Reconcile paired commission/provider rows to the source invoice/charge. Retire old financial writers and hold-release jobs at cutover. No assumption that these are already in the current wallet. |
| F11 | QR, payment links, automatic renewals, retries, card updates | Use the parent module allocation and saved channel. Retry attempts are not receipts until successful; card updates produce no money entry. Split multi-line invoices and credits before attribution. |
| F12 | Hosted event court booking and event service/seat/publish fee: `CustomerGameService` | Court uses booking templates; actual service fee is separate Bookboll income, with its assigned processing cost. Host ticket-price estimates and attendance create no inferred platform receipt. |
| F13 | Event at host's own spot, bracket/multi-court events | `hosted_game` fee with no booking still posts T01–T04 and reconciles. Shared service fee/loyalty is consumed once for the whole charge. Preserve saved non-refundable terms. |
| F14 | Provider SaaS plan and custom-domain checkout: `ProviderPlanService`, `BusinessSubscription` | Treat successful platform billing as Bookboll-owned receipts with T01–T04/T08/T09. Map invoice lines, credit balances and domain payments explicitly; absence of a `Payment` row must not exclude real bank money. Adapter completeness and recognition approval D11 required. |
| F15 | Promotions, loyalty, comeback offers and free trials | T04. Net real cash only; funding snapshot conserves the provider share. Free/trial/100%-discount events do not fabricate processor receipts. Purchased credits/gift balances, if discovered, require a liability adapter rather than promotion-income logic. |
| F16 | Booking cancellation, historical retained fee, new customer refund and no-show | Eligibility and earning events are separate. T07/T08; preserve old retained-fee policies, do not apply them to new policy-v2 refunds. No new cancellation tariff is introduced. |
| F17 | Full/partial/internal/external/pending/failed refunds | T08 including cumulative principal, FX and actual fee returns; customer/member projections consume the same financial event. |
| F18 | Dispute opened/won/lost/withdrawal/reinstatement and dispute fee returns | T09, independently identifiable processor movements. Block duplicate compensation from a concurrent refund and dispute. |
| F19 | Offline system fees, debt recovery, waiver/write-off, direct provider repayment | T06/T07/T17; receivable lifecycle, no second revenue at collection. Repayment needs payment identity and principal/fee allocation. |
| F20 | Stripe availability and automatic payout to Wise | T10/T11; per-payment membership controls eligibility, statement reconciliation proves bank arrival. |
| F21 | Monthly provider request, quote, reserve, funding, send, failure/return | T12/T13. One monthly eligibility cutoff and one external transfer operation per approved request. |
| F22 | Manual Bookboll withdrawal and internal treasury top-up | T14/T15. Actual ownership, liquidity and reserves govern; manual status is not a bypass. |
| F23 | Unknown deposits, negative Stripe balances, miscellaneous processor/bank fees | T11/T16; suspense and exceptions remain excluded from available balances. Every statement line is included in reconciliation. |
| F24 | Rent/landlord revenue share and other company obligations | T18. Separate company expenses/payables using dated agreements; never deduct twice from a receipt or treat external provider cash as landlord income. |
| F25 | Payment review, bulk correction, ownership transfer, imports, backfill | T19. Reviewed reversal-and-replacement entries with source linkage. A UI reassignment never initiates a processor transfer. |
| F26 | Failed/unpaid/expired/uncaptured/skipped bookings and duplicate attempts | No captured revenue/cash entry. Release only evidenced reservations. Provider offline-fee assessment, if validly earned, remains a distinct event. |

Booking start-time pricing, deposit limits, discount rules and membership offer calculations remain upstream quote responsibilities. The journal checks their saved results; it does not reprice bookings.

## 3. Journal structure and monetary representation

### 3.1 Required journal records

One `journal_event` contains balanced immutable lines, a versioned posting rule and links to immutable external evidence. Store: legal entity, environment, source module/type/id, source event key, processor account, external charge/invoice/refund/dispute/payout/transfer/balance-transaction IDs, source receipt/allocation IDs, occurred/effective/received/posted timestamps, actor or service identity, reason, policy version, approval ID, request/correlation ID, payload hash and reversal/supersession references.

Each line has account, provider/beneficial-owner dimension where relevant, integer amount in currency minor units, debit or credit, receipt/lot/debt/transfer linkage and cash-location dimension. Zero-, two- and three-decimal currencies use explicit currency metadata. Never use binary floating-point arithmetic for money or rely on the current `Payment.amount` decimal precision for every currency. FX rates use exact decimal/rational evidence with explicit major/minor-unit conventions.

For every journal event and currency, debits equal credits. Cross-currency operations are paired balanced currency legs with a conversion-group ID, an approved rate and an FX bridge; they never add QAR and AUD directly. Bridge balances are not cash or available revenue. Foreign-currency statutory valuation/recognition is D11; the current AUD wallet never includes estimated conversions as settled cash.

Enforce uniqueness on environment + processor account + economic movement ID + posting purpose + allocation ID. Webhook event ID alone is insufficient: two different notifications may describe one movement. Replaying a source with different monetary facts raises a conflict, not an UPDATE. External evidence versions can be appended; existing journal lines cannot be edited/deleted by application, admin or migration jobs. Corrections use linked compensating entries. Hashes supplement, not replace, database write restrictions and backups.

### 3.2 Account catalogue

Names below are logical account codes, not application schema changes. A provider dimension is mandatory on every provider liability/receivable. Currency and legal entity are mandatory everywhere.

| Code | Normal balance | Meaning |
| --- | --- | --- |
| A_CAPTURE | Debit | Captured payment awaiting verified settlement amount; original currency, provisional and unspendable. |
| A_STRIPE_PENDING / A_STRIPE_AVAILABLE | Debit | Reconciled cash/processor receivable by Stripe account and settlement currency. |
| A_STRIPE_TRANSIT | Debit | Pooled payout removed from Stripe, not yet confirmed in Wise. |
| A_WISE / A_WISE_RESERVE | Debit | Confirmed Wise cash / company-funded restricted refund reserve. Their sum reconciles to the same external balance. |
| A_OUTBOUND | Debit | Verified Wise funding committed to an identified outgoing transfer, not yet accounted as sent. |
| A_COMPANY_BANK / A_COMPANY_TILL | Debit | Other verified company bank cash / recorded company cash collection. Outside the Wise wallet. |
| D_PROVIDER | Debit | Enforceable provider receivable, with source, principal, fee, FX and provisional-dispute components. |
| A_DISPUTE | Debit | Processor principal under dispute; provisional recovery claim, excluded from liquidity. Loss/impairment must be recorded. |
| A_FX_BRIDGE | Debit or credit | Linked currency conversion legs, excluded from spendable funds. |
| S_COMPANY_DISBURSEMENT | Debit pending classification | Verified company payment to an external beneficiary awaiting expense/payable/equity/intercompany mapping. Excluded from cash and all payout eligibility; not evidence of a recoverable asset. |
| L_CAPTURE_UNKNOWN / L_BANK_UNKNOWN | Credit | Counterpart of real but unclassified captured money / bank receipts. No assumed owner. |
| L_PROVIDER_PENDING | Credit | Provider entitlement awaiting bank-confirmed clearing. |
| L_PROVIDER_AVAILABLE | Credit | Cleared provider entitlement before new reservations and eligible debt offset. |
| L_PROVIDER_RISK | Credit | Contractually held provider-owned reserve. |
| L_PROVIDER_PAYOUT | Credit | Provider claim assigned to an active payout; not available again. |
| L_PROVIDER_DISPUTE | Credit | Conditional provider recovery entitlement associated with A_DISPUTE. |
| L_REFUND | Credit | Authorized customer refund awaiting processor cash movement/outcome. |
| L_COMPANY_DEFERRED | Credit | Bookboll-owned receipts whose approved revenue-earning event has not occurred. |
| L_TAX / L_LANDLORD / L_PROCESSOR / L_OTHER | Credit | Separately supported tax, supplier, processor funding and other obligations. |
| R_COMMISSION / R_SYSTEM / R_OWN / R_EVENT / R_PLAN / R_CANCELLATION | Credit | Distinct earned Bookboll revenue, never a measure of available cash. |
| R_REVERSAL | Debit | Linked reversal of previously earned company revenue; use deferred liability instead if not yet earned. |
| E_PROCESSING / E_DISPUTE / E_FX / E_TRANSFER / E_PROMOTION / E_LANDLORD / E_BAD_DEBT | Debit | Company-borne expenses only. Provider-borne costs debit provider entitlement or receivable instead. |
| R_FX | Credit | Company-borne realized FX gain. Provider gains credit their entitlement/offset their linked debt. |
| EQ_CAPITAL / L_OWNER_LOAN / APPROVED_DISTRIBUTION | By classification | Verified company funding or authorized owner distribution; never classified as customer revenue. D09. |

Revenue labels here express the operational posting category. The earning/deferral event, tax treatment and formal statutory chart require D11 confirmation. A captured receipt is not automatically earned profit. Tables using `R_* or L_COMPANY_DEFERRED` are conditional on that approved earning event, not a developer choice.

### 3.3 Ownership lots and wallet projections

Source allocations are immutable. Cash ownership lots link each journal-backed entitlement to the corresponding Stripe movement, payout membership and bank match. Moving money between Stripe, transit and Wise never changes beneficial ownership. Lot movements and reservations commit with journal events; a detached projection cannot create entitlement.

Provider display: Pending = L_PROVIDER_PENDING; Held = L_PROVIDER_RISK plus separately labelled active payout/dispute holds; Available = L_PROVIDER_AVAILABLE after atomically applied eligible debt offset; Outstanding debt = unpaid D_PROVIDER. Do not show the same deduction as both a reduced liability and another deduction of debt. Provisional disputed debt is separately labelled from a final receivable.

Bookboll display: Earned revenue, collected system fees, outstanding receivables, Under process, Available for payout and Bank transfers are different journal projections. Withdrawable cash is limited to reconciled company-owned cash in the chosen treasury pool after company reserves, active company transfers, tax/refund/supplier obligations and unresolved exposure. It is not revenue minus provider totals, or bank balance plus provider debts. Bookboll-owned service income and external-provider commissions share the company wallet but retain different income dimensions.

Show Owed by providers separately by provider and currency. Because it never enters available cash before funded recovery, do not subtract that same outstanding total again. A previously funded refund advance already reduced cash; its receivable is not another cash deduction. Real obligations and pool funding deficits still constrain dispatch. Debt recovery is an ownership/receivable settlement, not newly earned revenue.

All cash coverage tests use current statement-backed cash. Provider-owned cash, unknown deposits, unconfirmed FX gains and third-party liabilities are excluded from company withdrawal capacity. A provider debt is not an offset against another provider's cash. A negative Stripe balance is a liability/funding requirement, not a reason to hide another owner's claim.

## 4. Posting templates

Notation: `Dr` debit, `Cr` credit. Amounts in one template are in the same currency unless paired FX legs are explicit. `G` = verified settled gross, `K` = saved company allocation converted using the original actual settlement, `F` = actual processing fee. Provider principal before costs is `G-K`; Bookboll-owned receipts use `K=G`. A receipt and its allocation children are not separate captures.

### T01 Authorization and capture awaiting settlement

Authorization, checkout creation, invoices and failed attempts: no cash or earned revenue entry. Financial commitments, if any, are non-cash reservations.

On verified capture with missing settlement evidence: `Dr A_CAPTURE[C] Gc; Cr L_CAPTURE_UNKNOWN[C] Gc`. Show original-currency pending evidence only. When settlement evidence arrives, close exactly that provisional pair: `Dr L_CAPTURE_UNKNOWN[C] Gc; Cr A_CAPTURE[C] Gc`, then T02 in settlement currency S. Link both events through the conversion group. Do not retain the provisional capture as a second asset. A failed or duplicate notification cannot remove an actual capture; fetch and reconcile its authoritative evidence.

### T02 Allocate a verified online receipt

External provider: `Dr A_STRIPE_PENDING G; Cr L_PROVIDER_PENDING (G-K); Cr R_COMMISSION or L_COMPANY_DEFERRED K`.

Bookboll-owned venue, own membership, event service fee or platform billing: `Dr A_STRIPE_PENDING G; Cr the appropriate R_* or L_COMPANY_DEFERRED G`. No provider line. A multi-provider charge has multiple disjoint provider lines and company allocations whose sum is G.

For a booking deposit Gd with commission K already assessed on the booking: provider deposit surplus = Gd-K. Unpaid arrival balance stays outside treasury. Subsequent online arrival receipt Ga uses `K=0`, with a new processing fee. A historical fee-only deposit has no provider entitlement. Offline arrival collections use T05.

### T03 Actual processor fees and cent conservation

Provider pays: `Dr L_PROVIDER_PENDING F; Cr A_STRIPE_PENDING F`, limited to that owner's usable liability. If insufficient, debit the uncovered amount to D_PROVIDER rather than another owner's balance. Bookboll pays: `Dr E_PROCESSING F; Cr A_STRIPE_PENDING F`.

The net posted Stripe movement must equal its balance-transaction amount minus fee. Allocate charge-level settlement gross, commissions, costs and reversals with deterministic integer apportionment and a stable tie-break (frozen allocation ID). Preserve the original allocation algorithm/version. A cumulative refund target minus already-posted amount avoids cumulative rounding drift. Every minor unit has an owner; never silently discard the remainder. A changed actual fee posts a linked delta to the original fee payer, not a rewritten receipt.

### T04 Revenue recognition, offers and non-cash events

At an approved earning event: `Dr L_COMPANY_DEFERRED K; Cr R_* K`. This does not create cash or release a payout hold.

Provider discount: reduced saved gross and commission basis enter T02. Bookboll discount/reward: use saved net company allocation, preserving provider principal. No extra cash for the discount. If gross company commission and marketing expense must be shown, post an additional matched reporting treatment (`Dr E_PROMOTION d; Cr R_COMMISSION d`) exactly once; this is D11, not an automatic addition. Free trials, attendance, card updates and non-purchased points produce no treasury cash. Restoration of points after cancellation follows saved rules, separately from cash refunds. Do not restore both cash and promotional value beyond the authorized allocation.

### T05 Direct/offline customer collections

External provider collects G directly: no Bookboll asset or provider-wallet credit for G. Retain a receipt/dues event, collector and collection method in the commercial subledger. Any valid offline system fee uses T06. An online-deposit booking's arrival collection does not assess a second fee merely because it is recorded by staff.

Bookboll-owned venue collects G directly: `Dr A_COMPANY_TILL or verified A_COMPANY_BANK G; Cr R_OWN or L_COMPANY_DEFERRED G`. Later deposit into Wise: `Dr A_WISE G; Cr the originating cash account G`, supported by matching evidence; no second revenue. Unpaid receivables do not imply a cash collection. Chargebacks of provider-direct cards belong to that collector's records unless Bookboll actually bears or advances money under a documented agreement.

### T06 System-fee assessment, conversion and collection

At the valid fee-earning event, in its original currency: `Dr D_PROVIDER f; Cr R_SYSTEM f` (or deferred category if D11 requires it). Staff-booking assessment follows saved booking acceptance; offline membership assessment follows the actual saved collection. Fee assessment neither adds Wise cash nor proves collection.

Same-currency setoff against cleared eligible funds: `Dr L_PROVIDER_AVAILABLE f; Cr D_PROVIDER f`. Create one collection allocation linking the debt and funding lot; no revenue line. Replays and partial collections cannot exceed the remaining debt. A pending receipt may inform a forecast but cannot settle an unrelated fee debt.

Cross-currency conversion requires D03. At the approved quote, close the original debt with `Dr A_FX_BRIDGE[C] f; Cr D_PROVIDER[C] f`; establish its settlement obligation with `Dr D_PROVIDER[S] d; Cr A_FX_BRIDGE[S] d`. Both currency legs are balanced and share the exact approved conversion evidence. Then perform same-currency setoff in S. Original fee amount remains immutable. Bridge positions are reconciled as an exchange pair, not cash or another earned fee. No invented AUD debt before a valid rate exists; no silent reuse of an unlimited-age payment rate. Statutory valuation of the original foreign receivable is separately governed by D11.

D03's approved collection-time method uses the actual confirmed Stripe settlement of the specific eligible funding receipt, in the debt's original currency, for each portion collected. Gross conversion and processor fees remain separate; currency minor-unit exponents and cumulative rounding must be respected. An old unrelated receipt does not establish the collecting receipt's realized rate. A multi-receipt recovery records each portion/rate and never reprices prior portions; debts already fixed in AUD are not reconverted. Without suitable evidence, retain original-currency debt and resolve the affected collection rather than inventing a rate. No further approval is required for this method itself; alternative collection channels remain out of scope until separately specified.

Repayment from the provider's bank: `Dr confirmed cash f; Cr D_PROVIDER f`. For an online repayment, principal clears debt and any separately authorized collection cost uses T03; never deduct the processing cost and leave the principal marked fully settled unless the agreed payer funds that cost. Do not enable a new collection channel without D04.

### T07 Fee cancellation and unrelated funding refunds

Under approved D02, a legitimate collected system fee stays collected when an unrelated receipt is refunded. Process that refund through T08; recover any resulting provider debt once through T06. No system-fee revenue or collection reversal is generated solely by the funding receipt's refund.

If the fee itself is voided: reverse the earned amount using `Dr R_REVERSAL f`; credit D_PROVIDER for the outstanding portion and credit L_PROVIDER_AVAILABLE for the already collected portion, with clearing provenance. If collected cash is no longer safely backed, the entitlement remains but withdrawal is held. This is not permission to waive valid fees. Erroneous membership collection voids retain their existing linked fee-void treatment. Valid staff-booking fees currently survive cancellation; do not generalize membership void rules to them.

Historical retained cancellation fee: preserve its source policy/version. An enforceable fee charged to a provider is `Dr D_PROVIDER; Cr R_CANCELLATION`; collection is T06. New policy-v2 refunds do not manufacture that old fee. For an authorized customer cancellation deduction, reduce the customer refund payable and recognize only the saved entitled owner's amount; D07 governs allocation of partial/non-refundable items.

### T08 Refunds and FX

Before an external refund request, atomically validate authority, current source facts, remaining refundable principal, overlapping disputes and liquidity; create a durable refund intent and reserve its full obligation. Let original carrying amount of the approved refund be R0 = Rp + Rc, where Rp/Rc are the saved provider/company principal components.

Refund authorization: `Dr provider owner-debit Rp; Dr R_REVERSAL or L_COMPANY_DEFERRED Rc; Cr L_REFUND R0`. The owner-debit consumes only the affected provider's eligible unreserved liability, including the original unremitted receipt being reversed. Any shortfall is D_PROVIDER. Do not steal from an already funded/ambiguous payout; create receivable/exposure and keep that transfer reserved. Record precisely which liability lots and debt lines were affected for later compensation.

Pending, submitting, requires-action and unknown: retain L_REFUND and liquidity reservation; no invented external debit. When Stripe's actual refund movement is verified, let Rs be its settlement principal: `Dr L_REFUND R0; Cr the evidenced Stripe cash account Rs`, plus a debit for FX loss `Rs-R0` or credit for FX gain `R0-Rs`. Apply that FX component to the original fee payer: company E_FX/R_FX, or provider liability/D_PROVIDER. Positive unsettled gains cannot be withdrawn. Distinct extra processor fees use their actual movement, not the FX remainder.

A definitive failure before cash leaves reverses the authorization exactly once. Credit unpaid D_PROVIDER first; if debt was already recovered, restore the corresponding provider entitlement instead of creating a negative receivable. If a posted refund later returns money, first record the evidenced returned cash and its settlement difference, then reverse the obligation according to the original links. Uncertainty is never a failure signal.

Original processing fees remain charged unless a separate actual fee return exists. Partial refunds use approved component-level allocations, not proportional reversal of every cost. Refunded principal plus disputed principal must never compensate the same customer amount twice. Overlapping processor movements beyond remaining principal go to an explicit exception/receivable path while still reconciling all real cash; never clamp away an actual cash loss. Customer and membership paid/access projections consume these same events without reviving cancelled reservations.

### T09 Disputes and chargebacks

Distinguish a notification with no monetary withdrawal from an actual processor debit. Notification can create an exposure hold; it cannot invent an external cash movement. For a verified principal withdrawal, retain an A_DISPUTE recovery claim at original carrying R0: `Dr A_DISPUTE R0; Cr evidenced Stripe cash Rs`, with FX difference assigned as T08. It is not liquid cash.

For provider principal Rp, move the affected unreserved liability into conditional recovery: `Dr L_PROVIDER_* x; Dr D_PROVIDER (Rp-x); Cr L_PROVIDER_DISPUTE Rp`. The debt shortfall is provisional and linked to the dispute. Company cash exposure is restricted immediately; company principal revenue is not reversed a second time on every status notification. Dispute fees independently debit their original fee payer once, keyed by actual fee movement.

Lost: `Dr L_PROVIDER_DISPUTE Rp; Dr R_REVERSAL or L_COMPANY_DEFERRED Rc; Cr A_DISPUTE R0`. The existing provider receivable remains; do not assess it again. Any additional confirmed loss beyond principal uses an explicit expense/receivable rule.

Won: post actual returned cash `Dr A_STRIPE_PENDING returned; Cr A_DISPUTE R0`, allocating the FX difference under C05. Then `Dr L_PROVIDER_DISPUTE Rp; Cr remaining linked D_PROVIDER u; Cr L_PROVIDER_PENDING (Rp-u)`. This restores previously retained or recovered provider money once. A won status without principal return evidence retains the cash hold. A returned dispute fee is a separate recovery of the original cost; winning alone does not imply a fee refund. Later fee-only adjustments must not restore principal again.

### T10 Stripe availability and pooled outbound settlement

When a charge becomes available: `Dr A_STRIPE_AVAILABLE N; Cr A_STRIPE_PENDING N` for its net amount. Provider entitlement is still pending bank settlement. A calendar Wednesday creates no entry.

At the actual Stripe payout debit P: `Dr A_STRIPE_TRANSIT P; Cr A_STRIPE_AVAILABLE P`. Reconcile every balance transaction in every page of that automatic payout: charges, refunds, dispute withdrawals/returns, fees and other adjustments. Unique payment/balance-transaction identity establishes membership; P never determines commission percentages or provider shares.

If the payout fails before bank receipt and Stripe confirms returned cash: `Dr A_STRIPE_AVAILABLE P; Cr A_STRIPE_TRANSIT P`. Revoke eligibility evidence; retain original entitlements and history. A replacement payout is a new treasury movement, not new revenue. If previously confirmed bank money is later removed, record the actual Wise debit and processor return separately, revoke backed lots and block the affected pool if cash is insufficient. Do not manufacture a second bank debit from a status alone. Stripe documents that an initially paid payout may subsequently fail [S1].

### T11 Wise settlement, unknown deposits and clearing

Confirmed matched Wise credit P: `Dr A_WISE P; Cr A_STRIPE_TRANSIT P`. Use destination, currency, reference/trace, amount, dates and statement identity; amount/date coincidence alone is insufficient. Partial/batched settlement requires a complete matched allocation; unexplained differences remain blocked, not rounded away. Bank confirmation cannot itself rewrite a provider allocation.

Unknown credit U: `Dr A_WISE U; Cr L_BANK_UNKNOWN U`. After proving it matches a recorded Stripe transfer: `Dr L_BANK_UNKNOWN U; Cr A_STRIPE_TRANSIT U`; do not debit A_WISE again. Confirmed other capital/loan/repayment uses its actual counterpart. Unknown money is never company income.

Only after charge identity, paid automatic-payout membership, complete itemization, matched bank receipt and policy checks pass: `Dr L_PROVIDER_PENDING p; Cr L_PROVIDER_AVAILABLE p` for the remaining eligible provider entitlement. Apply any approved reserve/debt setoff in the same atomic workflow. Company lot eligibility changes without recognizing revenue again. Freeze affected availability on verified payout failure; preserve already incurred provider debt and unresolved in-flight transfers. Arrival on Thursday makes funds available Thursday, not immediately payable outside the monthly policy.

Under process distinguishes Stripe pending, Stripe available awaiting its scheduled payout, and payout sent awaiting Wise. The next Wednesday label is a forecast and must respect the actual Stripe batch cutoff. A receipt available after that cutoff cannot be added to the missed batch. Bank arrival releases the covered lots once without waiting an extra week. These arrival checks are expressly authorized by D06; shares continue to come from saved payment economics, not from pooled bank amounts.

An automatic payout may net a new provider's receipt against an older refund belonging to another provider. Item membership alone does not prove that every included positive receipt is fully backed in Wise. Reconcile the whole net batch and its ownership deficits before release. Preserve the new provider's full claim and the original provider's debt; do not allocate the old refund to the new provider. Record any company-funded shortfall explicitly. Unbacked claims remain held with a funding-shortfall explanation until verified funding restores coverage; do not misleadingly label the missing money as a pending Stripe charge.

### T12 Holds and reservations

Provider risk reserve: `Dr L_PROVIDER_AVAILABLE h; Cr L_PROVIDER_RISK h`; release is the inverse after its approved conditions. It remains provider-owned. Company-funded cash reserve: `Dr A_WISE_RESERVE h; Cr A_WISE h`; moving it back is not income. Reserve funding may not use another owner's cash.

These templates do not activate a reserve. Current D01 explicitly selects no additional fixed floor; do not configure the previously proposed AUD 3,000 Stripe minimum. Known refund and transfer reservations still apply once, and insufficient cash is never excused by expected future sales or the monthly schedule.

Automatically generated monthly provider payout: `Dr L_PROVIDER_AVAILABLE p; Cr L_PROVIDER_PAYOUT p` reserves the eligible amount once while awaiting superadmin approval. Select lots eligible at the month-end cutoff, then cap against current entitlement, refunds, debt and cash. After approval, the worker automatically executes the approved payout using the existing Wise authorization flow and fresh dispatch checks, without an additional routine manual send action. No external send before superadmin approval. An altered amount/recipient/quote invalidates the approved snapshot and requires renewed approval; later earnings cannot silently replace already consumed prior-month funds. Duplicates for the same cycle/owner/currency reuse the recorded request or require an explicit reviewed replacement. The scheduler never creates a Bookboll company withdrawal.

Reservations are journal-backed encumbrances. Never both subtract the reservation from L_PROVIDER_AVAILABLE and subtract it a second time in the UI. Refund intents, quotes and expiry rules cannot release uncertain externally funded transfers.

### T13 Provider bank payout and returns

Persist an operation ID and quote/recipient fingerprint before any API call. Validate total source debit, source/target currencies, fee payer, fee and receiving amount. D08 selects recipient-paid Wise payout/return costs. The approved UI uses a total withdrawal budget with the fee and net recipient amount displayed before approval. Do not infer Wise cost allocation from card-processing rules. Alternate company-paid templates below cover saved historical terms or an expressly approved exception, not the new default.

If provider pays transfer fee F out of a reserved total T, receiving principal N=T-F. Verified funding: `Dr A_OUTBOUND N; Dr L_PROVIDER_PAYOUT F; Cr A_WISE T`. If Bookboll pays F, reserve provider principal N and company fee capacity separately; funding is `Dr A_OUTBOUND N; Dr E_TRANSFER F; Cr A_WISE (N+F)`.

Verified sent principal N: `Dr L_PROVIDER_PAYOUT N; Cr A_OUTBOUND N`. Label it **Sent**, not confirmed received by the beneficiary; Wise's sent state does not establish beneficiary-bank credit [W1]. A bounced/unknown state does not create available money. An unfunded conclusively cancelled operation reverses its liability reservation once.

For a funded unsent transfer, confirmed returned cash R posts `Dr A_WISE R; Cr A_OUTBOUND R` and restores the matching reserved provider principal by `Dr L_PROVIDER_PAYOUT R; Cr L_PROVIDER_AVAILABLE R`. For an already sent transfer, the confirmed principal return is `Dr A_WISE R; Cr L_PROVIDER_AVAILABLE R`. Returned fees restore only the actual original payer's cost; nonreturned amounts remain a traceable claim or approved loss, never an assumed full return. Where principal/fee separation is unknown, credit L_BANK_UNKNOWN until resolved. Preserve full transfer history and use new reviewed operations for any replacement [W2].

If the verified return explicitly proves principal X, a retained return charge J, and net cash R=X-J, allocate J under D08. With Bookboll bearing J: `Dr A_WISE R; Dr E_TRANSFER J; Cr L_PROVIDER_AVAILABLE X`; cash capacity may remain below the reinstated claim until Bookboll supplies J. With provider bearing J: `Dr A_WISE R; Dr D_PROVIDER J; Cr L_PROVIDER_AVAILABLE X`, followed by one eligible setoff of J; provider net is R. This records the charge explicitly without inventing a bank credit of X. For unsent returns, close the corresponding A_OUTBOUND and reserved liability with the same payer treatment.

### T14 Manual Bookboll withdrawal

Reserve company-owned Wise cash with an immutable operation record; it reduces company withdrawal capacity once without recognizing an expense. Only a superadmin may authorize, subject to the same cash, uncertainty, debt-exposure, reserve and suspension checks as provider sends.

D09 permits any supported external bank account the superadmin adds/selects, through the same Wise quote and authorization flow as provider payouts. No same-entity-only restriction or extra approval actor is inferred. Store the approved beneficiary snapshot and payment purpose. D08 recipient costs are shown within the chosen withdrawal budget; no undisclosed source debit beyond that budget.

If destination belongs to the same company: verified funding `Dr A_OUTBOUND N; Dr E_TRANSFER F; Cr A_WISE (N+F)`. Verified receipt by the destination bank: `Dr A_COMPANY_BANK N; Cr A_OUTBOUND N`. Before destination receipt it remains company cash in transit; it has left the wallet but is not a principal expense. Sent/returned handling uses external evidence and never invents revenue.

For an external beneficiary, a recipient-paid fee F deducted from an approved total budget T leaves principal N=T-F. Where formal classification is pending, verified funding is `Dr A_OUTBOUND N; Dr S_COMPANY_DISBURSEMENT F; Cr A_WISE T`; verified sent principal is `Dr S_COMPANY_DISBURSEMENT N; Cr A_OUTBOUND N`. Reclassify the documented total/components into their approved payable, expense, equity distribution or intercompany accounts under D11, crediting S_COMPANY_DISBURSEMENT once. If the classification is already known, post directly to that counterpart. Never debit A_COMPANY_BANK for a bank account not owned by Bookboll or leave an externally sent amount in available cash. Classification pending is explicitly visible and unspendable; it is not a same-entity destination restriction. Only verified returned money restores wallet cash, with retained costs and any restored payable/distribution traced to the original operation.

For a different destination currency, retain the source-currency reservation and verified quote. At confirmed receipt of target amount Nt, close source principal with `Dr A_FX_BRIDGE[S] N; Cr A_OUTBOUND[S] N` and record `Dr A_COMPANY_BANK[T] Nt; Cr A_FX_BRIDGE[T] Nt`. Link both legs to the executed conversion, with actual fees separate. Do not post Nt into an AUD account or treat the numerical currency difference as a fee. Statutory FX valuation follows D11. Provider payouts retain their source-currency liability discharge and separately record the quoted/actual recipient currency and amount; a payout never changes the original booking currency.

### T15 Liquidity support and reserves

Verified company top-up: `Dr relevant cash account t; Cr EQ_CAPITAL or L_OWNER_LOAN t` under an approved funding classification. Treasury transfers between company bank, Wise and Stripe debit the destination/in-transit asset and credit the source; never revenue. A provider refund advance debits D_PROVIDER only for the provider's contractual responsibility. A liquidity shortfall blocks new outbound payouts and raises an actionable funding alert; it does not erase refund obligations or mark them paid.

### T16 Unknown and negative balances

Import every real processor/bank movement into a supported account or explicit suspense. Unknown debits reduce cash and available capacity immediately, with a matching investigation account; unknown credits remain L_BANK_UNKNOWN. Materiality does not permit silent write-off of a one-cent mismatch. A true Stripe overdraft is L_PROCESSOR or an explicitly presented negative cash control balance and requires funding. Scope quarantines by proven impact; an unallocated pool-level shortfall blocks the pool, not merely the row with a warning.

### T17 Debt recovery and write-off

Debt references its principal/cost/fee event and the original obligor. Recovery uses T06 and allocates against outstanding components with deterministic priority approved in D04. Closing a provider account does not delete the receivable or its audit history. No automatic bank/card debit without a supported authorized collection arrangement.

Approved uncollectible debt: `Dr E_BAD_DEBT d; Cr D_PROVIDER d`, with reason, authority and audit. This is a company loss, not provider money becoming available. If later recovered: `Dr confirmed cash d; Cr approved bad-debt recovery account d`; link the original write-off. Do not also clear a debt already written off or count the original system-fee revenue again.

### T18 Landlord, tax and company obligations

An earned landlord obligation uses its dated agreement: `Dr E_LANDLORD l; Cr L_LANDLORD l`; payment `Dr L_LANDLORD l; Cr verified company cash l`. Forecast rent is not a paid cash movement. Applicable taxes/pass-through amounts are carved out to L_TAX from gross under D11, not treated as company withdrawable revenue. Supplier/landlord amounts belong only to their own contractual source and cannot duplicate provider shares.

### T19 Corrections and migration adjustments

A monetary correction posts a linked inverse of the incorrect event and a replacement with reviewed evidence. Reassignment across legal owners is not an ordinary metadata edit; it needs authority, affected-owner notification policy and processor/contract constraints. Never rerun external money movement while replaying journal corrections. Historical ambiguity remains suspense/blocked. Opening balances require a signed source-to-journal reconciliation, not a balancing plug that makes a dashboard look right.

## 5. Atomicity, idempotency and external operations

Use a durable signed-webhook inbox, database transactions and transactional outbox. Verify signatures/environment/account; retain payload hashes with restricted access. An acknowledged event must already be durably accepted. Polling and webhooks use the same posting key and reconciliation path. Re-fetch authoritative state when delivery order is ambiguous; do not sort correctness by notification arrival time.

One deterministic lock order covers pool/currency, owner wallets, source receipts, debts, reservations and operation records. In a single database transaction, validate projected available funds, journal/lot state, cash coverage, reserve policy and authority, then post and reserve. Serialize concurrent refunds, debts, provider payouts and company withdrawals against the same financial state. A stale quote/recipient/policy/source fingerprint requires renewed review.

Commit the outbox before calling Stripe/Wise. A worker claims an operation with a fencing token and stable external idempotency key. No SQL transaction can include an external bank atomically. A crash after remote success but before local recording is recovered by querying that same operation, never a second new key. On idempotency-key expiry, recover by saved external identity/evidence or manual review; do not assume an old retry is safe. Wise's creation idempotency field is documented in [W3]; the installed API version/account adapter must be tested rather than upgraded by this specification.

Exactly-once economic effect is enforced by uniqueness, locks and linked compensation despite at-least-once delivery. Unknown outcomes keep reservations. Definitive no-effect failures release once. Requests to cancel an already submitted transfer wait for externally verified cancellation/return.

A global server-side suspension mechanism is checked at request creation, confirmation and immediately before external dispatch. It pauses new company/provider payouts and their funding; it cannot recall money already sent. Ingestion, reconciliation and accounting of actual movements continue. Refund sending has a separate emergency control/authority so a payout pause does not silently stop refunds. Any race at the dispatch boundary is logged as already in flight and reconciled. Clearing the switch requires explicit authorized action and a recorded reason.

## 6. Reconciliation and payout eligibility

Per legal entity, processor account, bank balance, environment and currency, reconcile opening balance + every external movement = closing balance. Reconcile Stripe pending/available separately, payout transit separately, and Wise confirmed/outbound separately. Account for actual fees, refunds, disputes, top-ups, bank debits, returned transfers and unidentified activity. No sampling for the authoritative daily balance; every line is mapped exactly once.

The payout engine checks ownership, matched cash, source freshness, reservations, known debts, refund/dispute exposure, approved reserves, bank/recipient validity, policy cutoff, actor permissions, global suspension and affected reconciliation exceptions. A zero unexplained difference is required for the relevant pool; a scoped unaffected pool may operate only with evidence of isolation. Statement freshness, reconciliation cadence and exception escalation are D05.

An inability to fetch fresh evidence cannot be described as successful refresh. Display last verified time, unknown/error state and blocked amount. Stripe status controls receipt inclusion, Wise proof controls cash arrival, journal allocations control ownership, and policy controls timing. Expected Wednesday dates are forecasts. Provider balances released after the previous month cutoff follow D06 rather than an invented backdated cycle.

The treasury view separates native-currency cash by location, provider-owned funds, other liabilities, company reserve, company withdrawable cash, outgoing commitments, outstanding receivables, pending evidence and unexplained differences. Original QAR sales appear separately from AUD settlement; translated analytics are explicitly estimates and never withdrawal capacity.

## 7. Migration, parallel operation and recovery

1. Inventory every financial writer, observer, webhook, command, import and legacy wallet. Record active production cohorts and source IDs. Explicitly include legacy `subscription`, current `membership`, provider SaaS/domain invoices, own-spot events, landlord obligations and manual adjustments.
2. Take a restorable backup and establish a processor/bank/source watermark. Preserve late-arriving evidence using the durable inbox. Export balances by owner/currency/location and outstanding operations, not just a grand total.
3. Build deterministic replay adapters. Do not count legacy gross rows, child allocations and wallet entries as three incomes. Use journal event identities to map all duplicates to one economic movement. Old hold-release and currency-fix jobs must not become second writers.
4. Backfill into a shadow journal with external dispatch disabled. Replay capture, fee, refund, debt and transfer history. Where an opening is necessary, prove assets, liabilities and existing reservations from source evidence; leave unexplained amounts blocked.
5. Compare old and shadow views per receipt, charge, provider, currency, debt, payout and bank movement. Classify differences as approved correction, missing evidence, implementation defect or harmless presentation change. No forced equality through unsupported adjustments. D12 controls approval of historical corrections.
6. Run ongoing events through both readers/journal projections but only the existing authorized dispatcher. Compare monetary deltas, stale evidence, cutoff behavior and access projections. Duration/volume and named sign-off are D12; passing a chosen number of days alone is insufficient.
7. Freeze new outbound initiation, drain/record in-flight operations, ingest up to a fixed watermark, rerun reconciliation and atomically switch the authoritative epoch. Use fencing so only one dispatcher epoch can send. Reuse the same recorded remote operation IDs across cutover.
8. Release read-only journal-backed wallets first, then approved preview money-operation paths. Production requires the acceptance evidence, resolved policies, independent review, fresh rehearsal and explicit controlled-live authorization.
9. Recovery: pause sends first. Do not restore an old database snapshot over external transfers that already happened. Reconcile all external outcomes after the watermark, preserve the new journal, and roll back UI/projections only if their financial source remains consistent. Compensating entries and resumed operation IDs, not deletion/replay of bank sends, repair failures.

Existing release gating in [ENFORCED_RELEASE_CHECKS.md](ENFORCED_RELEASE_CHECKS.md) and [PRODUCTION_ROLLOUT.md](PRODUCTION_ROLLOUT.md) remains in force. A new journal does not bypass it. Preview fixtures, genuine sandbox interactions and authorized live settlement evidence must be labelled separately.

## 8. Implementation boundary and sources

Specification approval permits development against the resolved rules, not approval of money movement. The acceptance document identifies evidence required for each release stage. D01–D12 in the decision register must be answered or the dependent feature remains explicitly blocked. Unknown policy values must not default to zero reserve, maximum withdrawal or fee forgiveness.

Repository anchors: [financial snapshots](../../bookboll-BACKEND/app/Support/PaymentFinancialContext.php), [current settlement](../../bookboll-BACKEND/app/Services/SettlementWalletLedger.php), [fee collection](../../bookboll-BACKEND/app/Services/SystemFeeCollections.php), [membership collection](../../bookboll-BACKEND/app/Services/MembershipCollections.php), [legacy membership](../../bookboll-BACKEND/app/Services/CustomerProgramService.php), [events](../../bookboll-BACKEND/app/Services/CustomerGameService.php), [provider plans and domains](../../bookboll-BACKEND/app/Services/ProviderPlanService.php), [refunds](../../bookboll-BACKEND/app/Services/PaymentRefundService.php), [Stripe clearing](../../bookboll-BACKEND/app/Services/StripeWalletAvailability.php), [provider payouts](../../bookboll-BACKEND/app/Services/ProviderWisePayouts.php), [company treasury](../../bookboll-BACKEND/app/Services/BookbollTreasury.php), [current policy inventory](rules-v1.json).

External API references, checked 6 December 2026:

- S1: [Stripe payout object](https://docs.stripe.com/api/payouts/object), including later failure and reconciliation status.
- S2: [Stripe automatic payout reconciliation](https://docs.stripe.com/payouts/reconciliation), including transaction membership and pagination.
- S3: [Stripe refund guidance](https://docs.stripe.com/refunds) and [refunds and fees](https://docs.stripe.com/connect/marketplace/tasks/refunds-disputes). Connect-specific allocation APIs are not assumed to be Bookboll's implementation.
- W1: [Wise transfer status semantics](https://docs.wise.com/guides/product/send-money/tracking/transfer-statuses).
- W2: [Wise confirmed return credits](https://docs.wise.com/guides/product/send-money/refunds/refund-to-balance).
- W3: [Wise transfer creation and idempotency](https://docs.wise.com/guides/product/send-money/transfers/standard-api-transfers).

These sources establish processor behavior, not Bookboll's commercial terms, statutory revenue-recognition policy or permission to hold pooled funds. Those business/accounting decisions stay explicit in the decision register.
