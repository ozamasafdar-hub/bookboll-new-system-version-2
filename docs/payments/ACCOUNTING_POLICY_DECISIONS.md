# Bookboll accounting policy decisions

Prepared 6 December 2026. Policy version: `bookboll-accounting-2026-12-06-v1`. Status: approved for implementation and preview verification by the owner's instruction to proceed with finalized decisions and adopt the remaining recommendations.

This register accompanies the [posting specification](ACCOUNTING_POSTING_SPEC.md) and [acceptance criteria](ACCOUNTING_ACCEPTANCE_CRITERIA.md). The owner explicitly approved the remaining recommendations on 6 December 2026. The approved settings below supersede the earlier proposal wording retained in the detailed discussion. This is prospective implementation authority, not historical restatement or production money-movement authority.

## Approved implementation settings

| Policy | Approved setting |
| --- | --- |
| D01 | No additional fixed refund floor, Stripe minimum balance or blanket provider hold. Known liabilities, cash deficits and reservations still constrain payout capacity. No automatic top-up. |
| D02 | A valid collected system fee survives refund of its unrelated funding receipt; account for the refund separately. Historical differences require a reviewed correction batch. |
| D03 | Each offline-fee collection uses its specific same-provider, same-original-currency eligible receipt's actual gross Stripe settlement ratio. Preserve each portion, rounding and evidence; do not reprice history or invent an AUD rate. |
| D04 | Recover oldest finalized due debt first, stable source-event order for ties, from that provider's cleared unreserved entitlement only. Provisional disputed debt stays held separately. Owed amounts are excluded from company available funds, with no second deduction or revenue posting. No new direct debit, penalty or automatic write-off. |
| D05 | Verification within 15 minutes of dispatch and a complete daily reconciliation; zero unexplained differences in the affected pool. Immediate superadmin dashboard alert and same-business-day review. Independently reconciled pools may continue. |
| D06 | Automatically generate provider payouts at month-end using the saved wallet timezone, including eligible funds before 00:00 on the first day of the following month. Superadmin approves the actual request; the worker then executes automatically. Late clearing rolls forward. Changed financial/recipient/quote facts need reapproval. Unknown outcomes retain reservations. |
| D06 / D09 limits | AUD 50 minimum provider principal; AUD 1,000 standard provider source debit per monthly cycle; AUD 2,500 company source debit per request; AUD 5,000 combined rolling-24-hour source debit. Ceilings include Wise fees. Exact reviewed exceptions cover the whole request; splitting cannot bypass limits. |
| D07 | Record an unidentified partial refund's actual cash immediately and hold its ownership allocation for superadmin review. Preserve customer terms; no expanded refund UI or guessed allocation. |
| D08 | Recipient pays Wise/return costs. Entered withdrawal is total source debit, including fees; display fee and beneficiary net before approval. Restore only evidenced returned cash/fees once. |
| D09 | Bookboll withdrawals alone are manually initiated and approved by superadmin, to any supported chosen bank account via existing Wise authorization. Preserve provider ownership; externally paid money is not company bank cash. |
| D10 | Preserve existing access and membership-period behavior. |
| D11 | Keep advance receipts deferred and unresolved categories unclassified until actual earning/tax/valuation/supplier mappings are approved by the accounting reviewer. No invented tax rules. This does not block shadow development. |
| D12 | Superadmin approves historical corrections and cutover. At least 30 days of parallel shadow operation including a real month-end, full scenario coverage, zero unexplained owner/currency differences and a recovery rehearsal. Existing accounting remains the sole money dispatcher until separately approved cutover. Exact live tests require later explicit authorization. |

Effective scope: new journal events under this version; historical backfill remains shadow-only. Approval actor: Bookboll owner through this chat. Concrete accounting-reviewer mappings, real funding actions, historical adjustments, exact live test recipients/amounts and the cutover window remain later gates, not permission to infer missing facts.

## Already settled

- Provider and Bookboll funds remain separate within one journal and a pooled treasury.
- Bookboll-owned venue online receipts belong wholly to Bookboll; there is no external provider split.
- The saved payment allocation and fee agreement govern; cash pooled in Stripe/Wise does not determine ownership percentages.
- Dispute-specific fees and refund/dispute FX gains or losses follow the original processing-fee payer: provider where it pays processing costs, otherwise Bookboll.
- Wednesday is Stripe's pooled transfer schedule. Eligibility follows verified settlement; provider payouts remain monthly and Bookboll withdrawals manual and superadmin-only.
- No additional blanket 14-day hold has been approved.
- Existing booking experiences, membership terms, deposit rules, price calculation and customer refund eligibility remain in place unless specifically changed.
- Unknown external outcomes retain reservations. Unknown deposits and uncollected provider debts are not withdrawable income.
- Development and preview verification do not authorize unrestricted production payouts. Controlled live tests need separate explicit authorization.

## Owner responses recorded on 6 December 2026

These are specification decisions for future implementation, not live settings changes or permission to restate history.

| Decision | Recorded outcome |
| --- | --- |
| D01 | No fixed precautionary refund buffer for now. The proposed AUD 3,000 floor is not adopted; do not configure a Stripe minimum balance from that proposal. Actual obligations, ownership and cash-coverage checks remain. |
| D03 | APPROVED: keep offline debt in its original currency, then convert each collected portion at the actual Stripe settlement of its specific eligible funding receipt. Fees separate; no unrelated old rate or guessed conversion. |
| D04 | APPROVED: owed amounts stay outside company available cash; recover once from the same provider's cleared, unreserved eligible funds, reduce debt and reclassify ownership atomically without new revenue or a second global deduction. Recovery order and provisional-dispute handling are approved in the settings above. |
| D06 | APPROVED flow: verify Wednesday settlement into Wise; generate provider payouts automatically at month-end, obtain superadmin approval, then execute automatically. Providers do not submit manual withdrawal requests. Bookboll withdrawals alone are manually initiated and approved. |
| D08 | The recipient bears Wise payout and returned-transfer costs. |
| D09 | Superadmin may add/select any external bank account supported by Wise, using the same Wise approval flow as provider payouts. No same-entity-only destination restriction. |

The subsequent instruction to adopt all remaining recommendations approves the AUD 50 minimum, AUD 1,000 provider ceiling, AUD 2,500 company ceiling and AUD 5,000 aggregate limit, subject to the exact scope in the approved settings above.

## Decision definitions

### D01 Refund liquidity

Approved: no additional fixed refund floor or blanket provider hold. Known liabilities, uncertainty and liquidity deficits remain constraints. Any actual top-up or new contractual reserve needs its own concrete authorization.

### D02 System fees and unrelated refunds

Approved: retain a valid collected system fee when its unrelated funding receipt is refunded. Record the refund separately. Cancelling the fee itself is a separate event; historical corrections remain reviewed batches.

### D03 Offline-fee conversion

Approved: an offline payment has no Stripe exchange rate of its own. Keep its fee in the original currency, then convert each collected portion using its specific same-provider, same-original-currency eligible online receipt's confirmed gross settlement ratio. QAR 100 settling gross AUD 40 means QAR 10 collected is AUD 4; a separate AUD 2 processing fee does not change that rate. Preserve every portion and its rounding; no unrelated prior rate and no reconversion of a fixed AUD debt.

### D04 Provider debt recovery

Approved: show owed amounts separately and exclude them from company available cash until recovery. Recover oldest finalized due debt first from the same provider's cleared, unreserved eligible entitlement. Stable original-event order breaks ties. No second income or global deduction. Provisional dispute exposure is separate; preserve debt on closure. No new direct debit, collection penalty or automatic write-off.

### D05 Freshness and reconciliation

Approved: verification no older than 15 minutes at dispatch, a complete daily reconciliation and zero unexplained differences in the affected pool. The timestamp means the evidence check, not the last transaction date. Alert superadmin in the dashboard immediately; review within the same business day. Independently reconciled pools can continue. No stale-evidence fallback invents bank arrival.

### D06 Monthly provider payouts

Approved: use Stripe transaction and automatic payout membership/status plus a uniquely matched Wise credit to release saved ownership shares. Wednesday is the expected transfer schedule; a delayed Thursday arrival releases on Thursday. Amounts reconcile pooled cash, never determine provider/company percentages. Automatically generate provider requests after month-end using the saved wallet timezone and the exclusive first-of-next-month cutoff. Superadmin approves the actual request, then the worker executes automatically. Late funds roll forward; changed facts need reapproval; unknown outcomes stay reserved. Apply the limits in the approved table, with documented exact whole-request exceptions.

### D07 Partial refunds

Approved: use saved contractual item allocations, not automatic proportional reversal of every fee. Record unidentified external refund cash immediately and hold unresolved ownership for superadmin review. Preserve current customer terms and refund permissions; do not add a new partial-refund UI in this migration.

### D08 Wise fees and returns

Approved: the recipient bears payout/return costs. The entered amount is the total source-debit budget including fees, with fee and beneficiary net shown before approval. Restore only evidenced returned cash and actual returned fees once. Preserve saved historical payer terms.

### D09 Bookboll withdrawals

Approved: manually initiated and approved by superadmin, to any supported chosen bank account via the existing Wise authorization flow. No mandatory second approver or company-owned-bank-only restriction. Preserve beneficiary snapshot and purpose. An external bank payment is excluded from Bookboll cash; use disbursement clearing pending formal classification rather than inventing an owned bank balance.

### D10 Membership access

Approved: preserve existing affected-period access rules. No new grace period or cancellation policy; access never recreates money or pauses unrelated fully paid periods.

### D11 Earning, tax and classification

Owner update, 6 December 2026: tax and earned-income reporting are deferred ("just ignore it for now"). Do not request these mappings again or block wallet development on them. Existing cash ownership, fee-payer rules, refunds, settlement and payout policy continue unchanged. Unclassified receipts must not be presented as earned profit, and no new tax rules are inferred.

Approved approach: source cash ownership remains distinct from earned revenue. Keep advance receipts deferred and unresolved classifications explicit until the accounting reviewer supplies actual per-product earning/tax rules, foreign-debt valuation and supplier/disbursement mappings. No invented tax rate, non-refundability term or rent rule. These facts remain a reporting/cutover gate, not a block on shadow development.

### D12 Migration and cutover

Approved: superadmin signs off on historical corrections and cutover. Require at least 30 days of complete parallel shadow operation including a real month-end, the full scenario matrix, zero unexplained owner/currency differences and a successful recovery rehearsal. Existing accounting alone dispatches until the separately approved switch. Actual external test amounts, recipients, funding and production activation still require concrete authorization.

## Recommendation checklist accepted by the owner's subsequent approval

The following recommendations were accepted by the owner's subsequent instruction to proceed. D11 still requires real accounting mappings, and D12 retains the concrete historical-correction/live-test/cutover gates; a blanket implementation approval does not supply those facts.

| Item | Accepted operating detail | Approved initial choice |
| --- | --- | --- |
| D02 | Does a valid collected system fee survive refund of a different payment used to collect it? | Yes. Retain the valid fee, account for the new refund separately, and propose historical corrections as an approval batch instead of changing old balances silently. |
| D04 operating details | Recovery order and handling of provisional disputes | Oldest finalized due debt first, stable original-event order for ties. Keep disputed exposure separately held and unavailable; do not convert it into a final collection before resolution. Preserve debt on closure. No new automatic bank/card debits, penalties or write-offs; exceptional repayment/write-off actions require superadmin review. |
| D05 | When stale evidence or differences stop dispatch, and who investigates | Refresh external state before dispatch; verification no older than 15 minutes plus a complete daily reconciliation. The timestamp is the evidence check, not the last transaction date. Block the affected shared pool when cash is uncertain; unaffected isolated pools may continue. Alert superadmin in the dashboard immediately, with same-business-day review. No external notification integration is enabled by this proposal. |
| D06 / D09 | Remaining month-end timing and monetary limits; the workflow is already approved | Preserve each wallet's saved timezone: include eligible funds before 00:00 on the first day of the next month; create payouts at the first scheduled run afterward. Late clearing goes into the next cycle. Approved flow: automatic provider payout generation, superadmin approval, then automatic execution; Bookboll withdrawals remain manually initiated/approved. Approved standard limits: AUD 50 minimum eligible provider principal, AUD 1,000 provider payout per cycle, AUD 2,500 company withdrawal per request, AUD 5,000 combined rolling-24-hour source debit. Ceilings include Wise fees; review the whole above-limit request with a documented exact exception, never split to bypass. Failed/canceled requests need reviewed replacement; unknown outcomes retain reservations. No provider payout is sent without its superadmin approval. |
| D07 | Partial refund whose affected booking/items are unidentified | Record actual processor cash immediately, hold the affected allocation for superadmin review, and never guess which provider/items paid it. Preserve current customer refund terms; no new partial-refund UI in this migration. |
| D08 presentation | Is the entered withdrawal amount the total leaving the wallet or the net reaching the bank? | Total leaving the wallet, including Wise costs. Show total debit, fee and net received before approval: AUD 1,000 total minus AUD 10 fee gives AUD 990 received. Recipient-paid costs already approved. |
| D11 | Who confirms when income is earned, taxes and external-payment categories? | Nominate the accounting owner/reviewer to approve the per-product earning events, tax rules, foreign-receivable valuation, landlord/supplier liabilities and expense/distribution/intercompany mappings. Until then keep advance receipts and unresolved classifications distinct from earned profit; invent no tax or fee rule. This blocks authoritative statutory mapping/reporting, not shadow journal development. |
| D12 | Historical corrections and switch to the new journal | Superadmin approves every balance-changing correction and the cutover. Approved minimum: 30 days of parallel shadow operation including a real month-end, full acceptance-flow coverage/replays, zero unexplained owner/currency differences and a successful recovery rehearsal. Only one system sends money. Controlled live tests and production activation remain separately approved after concrete evidence is ready. |

D01's fixed-buffer choice remains settled as no additional fixed floor. A real funding shortage is handled by an alert/affected-capacity block and a separately authorized funding action; no automatic top-up mechanism is introduced. Future contractual provider reserves and additional debt-repayment channels are deferred rather than blockers to the agreed initial scope. D10 needs no further approval while preserving existing membership access rules. Formal D11 answers require the named reviewer's actual rules; approving a general recommendation does not invent them. D12's exact live test amounts/recipients and cutover window will be presented later, when reviewable.

## Decision recording and implementation gate

For each answer record decision ID, exact chosen rule/parameters, effective date, treatment of existing records, approver and policy version. Changes to answers create a new version. An acceptance example using a fee or reserve amount is never implicit approval of that amount in production.

The journal schema, immutable evidence storage, adapters and shadow-only tests can be developed from the approved technical design. Approved monetary policies may now be implemented in shadow mode; authoritative activation still requires the recorded release evidence. D10 is optional if current access rules remain unchanged. No unanswered question is permission to widen existing customer charges or payout capabilities.
