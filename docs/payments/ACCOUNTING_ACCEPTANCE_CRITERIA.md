# Bookboll accounting acceptance criteria

Prepared 6 December 2026. Status: specification, not an executed test report.

These criteria validate [the posting specification](ACCOUNTING_POSTING_SPEC.md). Every run must identify code/policy/schema/database fingerprints, environment, fixture or external source identities, observed results, evidence links, verifier and run time. Policy-dependent tests must bind the approved [decision version](ACCOUNTING_POLICY_DECISIONS.md). An unanswered policy produces **blocked**, not **passed**.

## 1. Required invariants

| ID | Invariant and objective pass condition |
| --- | --- |
| I01 | Each event balances debits and credits exactly in every native currency. Every FX group has complete linked currency legs and verified conversion evidence. No unexplained minor-unit residual. |
| I02 | Every real external money movement maps once to a journal purpose or named suspense. Multiple notifications and allocation children cannot create duplicate cash. |
| I03 | Provider plus company principal allocations equal the original captured gross; explicit processing costs, refunds, FX and other external adjustments reconcile to processor net. Holds and cash transfers create no revenue. |
| I04 | At reservation and dispatch, a payout is bounded by that owner's eligible entitlement, uncommitted bank-backed cash and policy limits. A cached page balance cannot authorize payment. |
| I05 | Company withdrawals never consume another owner's cash, unknown deposits, uncollected provider debts, reserved refunds or provider reserves. Provider A's debt cannot reduce Provider B's claim. |
| I06 | Every debt assessment, recovery, waiver, reversal and write-off has one source chain. Recovery reduces the receivable once and is not a new fee/revenue. A closed account retains financial history. |
| I07 | Original earning, fee payer, rate and owner snapshots survive ownership changes, policy edits, migration and correction. Actual new external facts append deltas. |
| I08 | Stripe, transit, Wise and outgoing cash accounts reconcile independently per account/entity/environment/currency, including all statement movements and opening/closing balances. |
| I09 | Ambiguous external operations keep reservations. Only verified no-effect failure or recorded return can release them; no timeout-driven double spend. |
| I10 | Journal, debt and transfer histories are immutable; access controls and reversal links are enforced by the write path/database, not just the UI. |
| I11 | Cutover has one financial authority epoch and one dispatcher. A replay, retry, failover or UI rollback cannot initiate an old external operation again. |
| I12 | Refunds, disputes and actual losses remain visible even after payout. No clamp-to-zero can discard an external loss or erase the corresponding obligation. |

Randomized tests must generate valid sequences across multiple owners, currencies, shared charges, partial refunds, disputes, fee changes and duplicate/out-of-order deliveries. Compare against an independently specified account model using literal expected allocations, not the same production calculation helper. Use fixed recorded seeds and minimize failing sequences. Balance alone does not pass I03–I09.

## 2. Scenario acceptance matrix

Each scenario below must assert exact journal lines, source identities, debt components, ownership lots, cash location, wallet projection and payout eligibility, including the absence of forbidden entries. Unless stated otherwise run both first execution and replay, then rebuild the projections from the journal and compare.

| ID | Scenario | Required result |
| --- | --- | --- |
| AC01 | Authorization/pending/failed/expired payment, unpaid reservation and skipped block | No captured/available cash or fictitious revenue; saved valid offline-fee event remains independently classified. |
| AC02 | Captured QAR payment without settlement BT, then verified AUD settlement | Original-currency provisional capture is closed once; one AUD receipt appears; before proof AUD availability is unknown/zero, not estimated. |
| AC03 | Full external online booking | EX01: AUD 100 gross, 10 commission, 3 provider fee yields 87 provider pending and 10 company cash entitlement; Stripe net 97. Availability stays zero until bank match. |
| AC04 | Marketplace versus provider site with identical saved terms | Identical accounting output except origin metadata. Differing approved saved rates produce only the corresponding fee difference; no second accounting policy. |
| AC05 | Shared deposit plus offline arrival | EX02: 20 deposit on 100 booking, 10 commission, 1 Bookboll fee gives provider online 10 and company online net 9. Provider receives 80 directly; it never appears as Wise cash. No second commission. |
| AC06 | Shared deposit plus online arrival | Arrival 80 is its own receipt, zero repeated commission, actual provider fee; exact gross/fee/provider totals reconcile across the two charges. |
| AC07 | Bookboll-owned full/deposit/arrival | EX04: full 100 less 3 company fee yields company net 97 and provider liability zero. Internal platform/venue reporting allocations do not duplicate gross. Own offline arrival cash stays outside Wise until deposited. |
| AC08 | Staff booking, recurring/import, walk-in and provider offline collection | Saved valid fee acceptance/rate applies once; identity claiming, changed collector, support session and booking reassignment do not invent cash or overwrite original owner. |
| AC09 | Shared charge covering 3 bookings and 2 providers | One processor asset; all child allocations sum exactly to gross/net. Provider views cannot see others' money. Filtering/pagination cannot drop siblings from conservation checks. |
| AC10 | New membership, dated/upfront/instalment and automatic renewal | One capture per successful payment; saved period allocations reconcile to invoice and charge. Attendance/free trial is not revenue. Different renewal attempts cannot duplicate paid periods. |
| AC11 | Membership current-period refund/dispute with another fully paid period | Affected received balance/dues/access updates exactly once; other paid period remains usable. Winning/restoring payment does not duplicate entitlement. D10 controls any new grace. |
| AC12 | Legacy subscription invoice with credit/arrears and paired payment rows | Attribute paid invoice lines and customer credit correctly; do not treat total invoice cash as one period's price. Old wallet/child rows cannot duplicate journal receipts. |
| AC13 | Provider SaaS annual/monthly plan and domain charge | Actual platform charge/invoice enters company journal once even without a Payment row. Revenue/deferral follows D11; provider payable zero. Failed invoice or entitlement update alone adds no cash. |
| AC14 | Event court plus event service fee, shared charge/bracket | Court allocation and service fee are distinct; service fee, reward and processing fee appear once; no invented ticket revenue. Own-spot fee without booking is included. |
| AC15 | Full refund before Stripe clearing | Principal obligations reverse/hold correctly; original actual processing cost remains with original payer; no available cash; known refund debit reconciles. |
| AC16 | Full refund after clearing but before provider payout | Available liability decreases at authorization; refund pending cannot be spent. Actual cash debit settles L_REFUND once. |
| AC17 | Full refund after provider payout | EX06: provider responsibility becomes linked receivable, company commission reversal distinct, retained processing costs remain. No second provider debit when cash movement arrives. |
| AC18 | Partial refund of a known component | EX07: 30 principal refund of 100 with 10 commission/3 fixed fee yields provider 60, company 7, Stripe cash 67 under that example's refundable commission policy. Original fee remains 3, not 2.10. |
| AC19 | Multiple small partial refunds | Cumulative target approach equals the correctly allocated full reversal at the end, including zero-/three-decimal currencies; each source debit is counted once. |
| AC20 | Pending/unknown/failed/cancelled/refunded-then-returned refund | Unknown retains hold; definitive failure compensates once; actual return has separate cash evidence and correct FX. If debt was already recovered, restore entitlement rather than a negative receivable. |
| AC21 | Assess offline system fee with no online receipts | D_PROVIDER and earned/deferred fee exist; company cash/available balance zero. Never fabricate Stripe evidence to collect it. |
| AC22 | Partial and full same-currency system-fee recovery | Collection links sum to original outstanding fee; provider available decreases and receivable decreases once; R_SYSTEM is unchanged at collection. Bookboll 500 cash plus 100 owed remains 500 available before collection, not 600 or 400. Recovering 100 from that provider's cleared 1,000 leaves provider 900 and company 600; no global second debt deduction. |
| AC23 | Unrelated funding receipt refunded after fee collected and provider paid | EX03 under approved D02: fee income 10 stays; refund creates provider debt 100; later cleared 500 recovers 100, leaving provider 400. No new system-fee income. |
| AC24 | Void the fee itself, before/after collection; replay | Uncollected debt is cancelled; collected amount restores the right provider claim. Current valid booking cancellation and erroneous membership collection void retain their different rules. |
| AC25 | Original QAR debt converted for AUD setoff | EX05: QAR 10 at explicitly approved AUD 4 conversion closes QAR debt, establishes/settles AUD debt once, records linked FX bridge; no added income. Under D03's approved actual-funding method, QAR 100 gross settling to AUD 40 with AUD 2 fees gives QAR 10 debt collection AUD 4, not 3.80. Fees separate; each collection portion retains its own funding evidence/rate, currency exponents and rounding. Previously fixed AUD debt is not reconverted. |
| AC26 | Old/unrelated Stripe rate, expired quote, no suitable same-original-currency funding | Do not assign a previous receipt's rate as the eventual collection rate. Original debt stays disclosed, relevant collection/payout handled according to D03; no guessed conversion or arbitrary AUD availability. Historical amounts are not silently repriced. |
| AC27 | Settlement currency changed or charge/account currency mismatch | Preserve historical currency; reject silent recasting/mixed totals. Reviewed conversion/migration uses explicit paired legs and no forced one-to-one rate. |
| AC28 | Refund FX loss and gain for both original fee payers | EX08 and companion case: actual settlement debit differs from original carrying amount; difference assigned only to chosen payer. Pending positive adjustment is not available. |
| AC29 | Debt recovered across several future receipts and concurrently with a payout | Each debt component collected at most once; only same-owner eligible funds; source and reservation locks prevent competing consumption. |
| AC30 | Provider stops online sales, closes account or debt is written off | Debt remains recoverable/disclosed until approved resolution. Write-off is company loss with authority, not a cash credit or hidden zero. |
| AC31 | Stripe pending→available on Wednesday without automatic payout | No Wise/available-provider entry. Date is only a forecast; exact charge net reconciles in Stripe. |
| AC32 | Automatic payout paid and fully itemized, bank credit missing | Transit is visible; provider/company withdrawal remains blocked for those lots. No new income from payout total. |
| AC33 | Matched bank credit Thursday, monthly provider policy | Treasury/ownership reclassification once; Thursday availability does not create an immediate provider transfer or another Wednesday hold. A receipt missing Wednesday's actual Stripe batch cutoff remains under process for its actual future batch; bank batch totals never replace ownership allocations. |
| AC34 | Incomplete pagination, duplicate payout item, wrong BT/currency/account | Block release; no partial publication of proof. Reconciliation resumes idempotently when complete. |
| AC35 | Stripe payout fails/replaced after initially paid | Failure revokes backed eligibility; actual processor return recorded once. Replacement is new transit, not duplicate income. Bank-confirmed reversal uses actual bank evidence, not invented debits. |
| AC36 | Unknown/duplicate/split bank deposit or amount-only match | EX12 suspense first; release only after unique proof. Matching does not debit bank cash a second time. Partial unresolved deposit cannot release all receipt lots. |
| AC37 | Refund and dispute overlap, including charge shared across providers | Real external money all reconciles, principal compensation is not allocated twice. Exceptions beyond remaining principal are explicit, not silently capped away. |
| AC38 | Dispute withdrawn/won/lost, fee returned/not returned, debt already recovered | EX13/EX14: 100 principal and 25 provider dispute fee return correctly. Winning without actual principal return keeps cash held. Restoring previously recovered debt creates provider entitlement, not repeated income. |
| AC39 | Provider risk reserve creation/release | Reclassification only, provider ownership unchanged, no company income and no double subtraction. Contract conditions and effective date enforced. |
| AC40 | Explicit no-fixed-buffer policy and optional future company reserve | Current D01 does not enable the proposed AUD 3,000 minimum or a blanket provider hold. Known obligations and actual source-account cash are still checked. A later explicitly approved reserve uses real company cash, changes no external bank total by internal restriction, reduces availability once and leaves provider cash untouched. |
| AC41 | Company has receivables but no free cash | Withdrawal rejected even if debt/earned revenue totals are positive. Debt collection alone cannot manufacture bank money. |
| AC42 | Refund liquidity shortfall after substantial provider payouts | Funding requirement/alert recorded, outbound capacity blocked appropriately, refund obligation retained. Another provider's cash cannot be relabelled as company funding. |
| AC43 | Provider A debt alongside Provider B positive balance | B's ownership untouched; A offset only against A. Pool cash shortfall and operational blocking are visible separately from entitlement. |
| AC44 | Month-end cutoff, late clearing and timezone boundary | Reproducible owner/currency cycle; only eligible cutoff lots; D06 rollover. A booking time, UTC midnight and bank arrival date are not interchangeable. |
| AC45 | Automatic month-end provider payout, superadmin approval, repeated worker and later refund | Scheduler creates/reserves one eligible payout without a provider/manual request; no send occurs before superadmin approval. Approval triggers automatic execution with no second routine manual send step. Repeated scheduler/worker/approval delivery creates neither duplicate reservations nor transfers. Changed amount/recipient/quote requires renewed approval; cancelled requests need reviewed replacement and unknown outcomes retain reservations. Later receipts never replace consumed historical balances silently. No company withdrawal is generated by the scheduler; Bookboll initiation remains manual. |
| AC46 | Two concurrent provider payout requests for one balance | At most the available entitlement is reserved; one rejection or disjoint valid reservations; no double debit or duplicate transfer ID. Use real separate DB sessions/barriers. |
| AC47 | Concurrent provider payout and company withdrawal sharing Wise cash | Shared pool reservations serialize spending while protecting each owner's entitlement. Total source debits plus costs stay within actual free cash. |
| AC48 | Refund racing provider payout/fee recovery | One valid serialized outcome: refund reduces unsent capacity, or in-flight payout remains reserved and refund records debt/exposure. Never both spend the same liability. |
| AC49 | Manual Bookboll withdrawal to same-company or external bank, wrong role and provider-owned cash | D09 permits any Wise-supported bank recipient added/selected by superadmin, using provider-style Wise approval. Company entitlement and cash checks apply; direct API cannot bypass them. EX11 same-company transfer is not a principal expense. External beneficiary payments never become company bank cash; record the proper counterpart or explicit unspendable disbursement clearing pending D11 classification. |
| AC50 | Wise request timeout/crash after remote create or funding | Stable idempotency/external ID reused; exactly one external operation and one reservation. No retry with a new UUID to bypass an unknown result. |
| AC51 | Wise conclusively unfunded cancellation | One reservation release, no bank debit or returned income; replay leaves balance unchanged. |
| AC52 | Funded/sent/bounced/partial return with retained fee | EX09/EX10 plus company/external-beneficiary case; D08 assigns new Wise payout/return costs to recipient, shown in net received and source budget. Example approved 1,000 total / 10 fee / 990 same-currency receipt. Actual returned cash only; no balance restoration merely on bounce or assumed reimbursement of retained fees. Unreturned costs remain explicit and are not recovered twice; a later fee return credits its original payer once. Receiving-bank credit is not claimed from sent status. |
| AC53 | Company/provider reserve plus pending refund and payout | One exposure/hold consumed once; UI and backend agree; no duplicate reduction from both account reclassification and an extra subtraction. |
| AC54 | Customer deposit cancellation, historic retained fee and current v2 admin refund | Existing eligibility and saved fee policy preserved; historical fee shown once, new refund does not invent it. Access restrictions remain current. |
| AC55 | Bank recipient changed after quote, wrong source/target currency, expired quote | Fingerprint mismatch rejects send; re-review required. No new amount/recipient silently adopted on retry. |
| AC56 | Provider repayment by transfer/online method with collection cost | Principal reduces D_PROVIDER once; cost follows D04. No second R_SYSTEM/R_COMMISSION for recovered debt. |
| AC57 | Landlord agreement, tax/pass-through and same-entity offline receipt | D11 classification; external provider money is not landlord liability. Expenses/obligations reduce relevant company liquidity once; tills are not Wise. |
| AC58 | Provider versus company-funded promotions and free/credit invoices | Actual cash and saved provider share reconcile; no double discount expense/cash; credits applied once and purchase-credit liability handled explicitly. |
| AC59 | Journal tampering, unapproved adjustment, cross-business access | DB/application rejection; authorized correction adds linked inverse/replacement with reason and actor. Provider cannot inspect another owner's private audit. |
| AC60 | Missing/delayed/duplicated/out-of-order Stripe/Wise webhook | Inbox durable; fetch/poll recovers authoritative movements; no lost acknowledgement, duplicate posting or stale status regression. |
| AC61 | Processor API unavailable or stale last verified evidence | Display correct last-check/unknown state; no false refresh success; dispatch blocked according to D05. |
| AC62 | Unexplained bank debit, unknown fee or lost reconciliation page | Cash decreases/exception raised; relevant pool blocked. Unknown credit never offsets the exception to manufacture distributable funds. |
| AC63 | Complete daily reconciliation by currency/account | Opening + all mapped/suspense movements = closing; every statement ID has one treatment. Zero unexplained difference and no cross-currency cancellation. |
| AC64 | Discrepancy alerts and scoped blocking | Correct owner receives actionable evidence in approved environment; unaffected account operation requires proof of isolation. Review notes cannot bypass the block. |
| AC65 | Global payout suspension during queued/claimed/in-flight operation | New sends/funding stop at dispatch boundary; already-sent transfers reconciled. Refund controls separate; ingestion stays active. Resume authorized and audited. |
| AC66 | Financial projection rebuild and UI/export parity | Wallet cards, details, customer dues, member paid periods, statements and exports match journal-derived amounts. No route recomputes an independent payable balance. |
| AC67 | Historical backfill with gross/children/legacy wallet duplicates | One economic receipt, same owner/currency; every source maps to journal or explicit review. No fabricated opening credit. |
| AC68 | Historical owners/rates/currencies change after transaction | Original snapshots persist; current assignments cannot retroactively divert historical funds. Approved restatement uses separately reviewed entries. |
| AC69 | Known historical defects and approved adjustment batch | Differences explained by source ID/amount, signed approval, inverse entries and replay proof. Correct balances unchanged; totals not forced equal through plugs. |
| AC70 | Shadow comparison at receipt/owner/currency/debt/bank/payout levels | Complete comparisons, not just grand totals; D12 observations include refunds, disputes, monthly boundary and failures. Every difference resolved or blocked. |
| AC71 | Cutover with late webhook and operation in flight | Watermark+inbox replay complete; one authority epoch; external ID/reservation survives; no missing or repeated send. |
| AC72 | Old worker/import/hold-release job after cutover | Fencing rejects stale financial writer/dispatcher; allowed historical reads cannot post or release old balances. |
| AC73 | Backup restore/recovery after external send succeeded | Pause sending; reconcile external outcomes after watermark; restore records without resending or erasing real cash. Document operator steps and timed rehearsal. |
| AC74 | Sandbox/test versus production identity | Test keys, fixtures and simulated deposits cannot support live eligibility. Gate failure blocks writes; no environment-name-only bypass. |
| AC75 | Real sandbox external lifecycle | Record actual payment/refund APIs, genuine Wise funding/send/return where supported; simulation explicitly labelled. Do not replace missing proof with fixtures. |
| AC76 | Explicitly authorized controlled live settlement | Trace approved small real charge through Stripe balance/payout, Wise bank credit, ownership release, provider/company send and applicable return/refund. Separate consent, recipients, amounts, rollback/funding plan and evidence required. |
| AC77 | Pooled payout nets a new provider receipt against another provider's old refund | Example: provider A's paid-out receipt is refunded 100; provider B's new receipt is 200; Stripe pays only net 100 to Wise. A owes 100; B retains its 200 claim. Do not treat batch membership as proof that B's full claim is cash-backed, deduct A's debt from B, or release the full pool. Explicit verified company funding of 100 restores coverage before release; the funding is not revenue. Explain the funding shortfall separately from Stripe pending status. |
| AC78 | Valid cross-currency Wise provider/company transfer | Source reservation, source debit/fee and target receipt match the executed quote. Same-company destination currency uses independently balanced linked FX legs; provider liability is discharged in its original settlement currency. No direct subtraction of AUD and target currency, unexplained conversion remainder or principal expense. Returned/failed FX outcomes follow D08 and preserve the quote trail. |

## 3. Coverage across origins and products

| Flow IDs | Mandatory criteria |
| --- | --- |
| F01–F05 | AC01–AC07, AC15–AC20, AC28, AC31–AC36, AC44–AC55 |
| F06–F07 | AC08–AC09, AC19, AC24, AC46–AC48, AC58–AC59 |
| F08–F11 | AC10–AC12, AC15–AC30, AC38, AC54, AC66–AC72 |
| F12–F14 | AC13–AC14, AC18–AC20, AC28, AC37–AC38, AC54, AC58 |
| F15–F19 | AC15–AC30, AC37–AC43, AC54, AC56, AC58 |
| F20–F23 | AC31–AC36, AC39–AC53, AC55, AC60–AC65, AC74–AC78 |
| F24–F26 | AC01, AC24, AC30, AC57–AC59, AC66–AC74 |

Run applicable capture/refund scenarios for marketplace, provider site, admin/customer payment link, QR, mobile/API and automatic renewal. Run provider and Bookboll ownership, full/deposit/arrival, original-fee-payer variants, zero commission overrides, shared charges, AUD and QAR→AUD, plus at least one supported zero-decimal and one supported three-decimal currency. Unsupported product/currency combinations must reject explicitly, not silently use two-decimal rounding.

## 4. Exact examples and numerical review

[accounting-posting-examples.json](accounting-posting-examples.json) contains literal debit/credit examples and expected final account balances. They exercise the templates independently of production code. Their validation checks integer minor units, currency balance for each event and expected account endings. They are specification arithmetic, not evidence that the application implements them or that an external bank moved money.

All application tests must additionally assert cash-proof state and eligibility. A financially balanced example can still have zero withdrawable cash. EX03/EX06 include explicit company funding so refunds are not falsely financed by an accounting receivable. EX05 shows two currencies without adding them. EX13/EX14 distinguish dispute principal from fee return.

Run the independent document/arithmetic check with `node docs/payments/validate-accounting-spec.mjs`. The [checker](validate-accounting-spec.mjs) reads the committed examples, compares them with literal expected balances and validates local links and scenario references. It calls no application services or external APIs. Passing it does not satisfy the application or bank-settlement acceptance gates.

## 5. Existing verification to reuse, not reinterpret

Existing suites provide starting regression coverage: `SettlementWalletTest`, `WalletCancellationAccountingTest`, `WalletDeepAccountingAuditTest`, `BookingFeeReportingFlowTest`, `PaymentDetailsAndRefundTest`, `PaymentReleaseGateTest`, and the deployed `preview:verify-wallet-accounting` / `preview:verify-bookboll-wallet` commands. Locate their current implementations before extending them; new journal assertions must not replace the existing behavior checks with tests that mirror the new implementation.

The previous report records 1,025 local tests and preview rollback assertions, plus actual Stripe sandbox refreshes. It also records incomplete Wise sandbox funding/sent/return evidence and disabled production money movement. None of those counts passes the new journal criteria automatically. Preserve the distinction between historical results, new test runs, simulated responses and actual external movements.

## 6. Release evidence and gates

| Stage | Required evidence and allowed activity |
| --- | --- |
| Specification | All F01–F26 mapped, T01–T19 reviewed, D01–D12 answered or dependent feature explicitly blocked, numerical examples reconcile. No app or money changes. |
| Local implementation | Journal/schema integrity, scenario tests, property tests, real concurrent DB sessions, crash/retry fault injection, permissions and projection rebuild pass. No external production access. |
| Railway preview | Fresh-copy rehearsal, all enabled writer paths, browser/API totals, immutable audit, rollback and gateway sandbox checks. Test identity displayed; real and simulated evidence separated. |
| Shadow migration | Full source mapping, exact owner/currency/debt/payout/bank comparisons, approved discrepancy handling, month-end replay, stale-worker fencing and backup recovery rehearsal. |
| Controlled live verification | Separate explicit authorization covering amount, parties, accounts and test boundaries; current external account capability/permissions confirmed. Observe complete bank settlement and documented outcomes. |
| Production enablement | Owner/accounting/engineering sign-off, all critical criteria passed, no unresolved affected-pool differences, any approved reserve funded (current D01 has no fixed floor), actual obligation/cash coverage verified, alert owner assigned, global stop exercised, existing signed release gate satisfied. |

Any missing critical evidence keeps the corresponding money movement disabled. Partial rollout is permitted only for explicitly isolated and fully verified flows; it must not leave a shared unverified writer or cash pool capable of changing their funds. Review payment-service/pooled-funds permissions for the actual entities and jurisdictions before live rollout; this technical specification does not establish them.

Each signed run bundle must contain the policy answers/version, source and external identities, expected versus actual journal exports, reconciliation outputs, concurrent operation outcomes, screenshots where relevant, failure/return evidence, migration comparison, cutover/recovery rehearsal and open exceptions. Store customer-sensitive evidence outside committed public documentation.
