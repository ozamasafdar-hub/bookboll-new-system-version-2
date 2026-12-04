# Bookboll balance

Design: retain the dashboard's Inter font and light/dark theme tokens. Light palette: white #ffffff, ink #18313e, muted #637b8a, divider #e1e8ed, Bookboll blue #2463eb, caution #9a6100. A single horizontal balance panel prioritises available cash; a compact ledger and contextual details drawer carry the supporting information. Left-aligned labels, right-aligned tabular amounts. No decorative charts or repeated promotional cards.

Layout: page title and actions → real-transfer lock notice → available / awaiting reconciliation / in progress / sent → earnings, cash activity and transfers tabs → filters and table → details. On small screens the balance panel stacks and tables scroll inside their own region. All confirmation and detail dialogs use the existing focus trap.

This release is deliberately unable to send real Wise transfers. There is no production-host setting or live enabling switch. Recorded Stripe earnings are a read-only projection and never create withdrawable Wise cash. Provider ledger entries are never modified. Refunds/processor adjustments are separated for review; offline debts are not treated as collected cash. Existing records are preserved.

### Reconcile a Wise deposit

On the application server, run `php artisan treasury:reconcile-wise-deposit <po_id> <wise_reference>` for each incoming Stripe payout. Supply the reference number from the AUD Wise statement. Configure `WISE_STATEMENT_TOKEN` with statement read access, `WISE_STRIPE_DESTINATION_ID` for the matching Stripe bank account, `WISE_STATEMENT_PROFILE_ID` and `WISE_STATEMENT_BALANCE_ID`. Preview reads the configured Wise and Stripe sandboxes. The command reads both services and moves no money.

A posted AUD credit must match a paid automatic Stripe payout by amount and payout ID or bank trace. Every payout item must reconcile to receipts with confirmed settlement amounts and identified fee ownership. The deposit posts atomically. Unmatched deposits, manual payouts and batches with unsupported adjustments stay out of available cash for review. Repeating the same match preserves the original allocations. Cash activity shows the company allocation per payment and the bank references. Available cash deducts reserved company debits, posted transfers and their fees, the account reserve and any subsequent refund or dispute hold.

Preview simulation uses an isolated account, AUD 1,000 opening test funds and a clearly labelled AUD 2 example fee. Simulated receipts are watermarked as not Wise receipts. Simulation routes require the preview workspace (or the test runtime), and all endpoints require a platform superadmin with no provider/support scope.

Superadmins can add personal and business bank recipients in Wise-supported receiving currencies, including QAR when Wise offers the SWIFT route, under **Bookboll balance → Add payout bank** or **Manage recipients**. Choose **Test transfer** beside a saved account to use it on the Wise sandbox. The recipient can be a third party. Selecting a recipient for one transfer preserves the default. Account numbers and BSBs are stored encrypted. Transfer reviews show the bank name, account holder and last four digits. Changing the default requires a fresh simulation quote and preserves earlier transfers.

Under **Bank transfers**, open the transfer simulation to exercise the default destination with test funds. Saving an account stores its bank details. For an international account, Wise supplies the route-specific fields and validates the recipient on save. For a local AUD account, the first sandbox transfer registers the bank. International transfers take an AUD debit amount. Review the Wise fee, exchange rate and amount in the receiving currency before confirming. Reservations, returns and transfer totals are recorded in AUD. If Wise challenges funding, the transfer stays reserved. Use **Review funding in Wise**, then **Refresh Wise status** on that transfer. Superadmins can also reopen it from **Bank transfers → View sandbox transfers**. **Choose Wise test bank** also supports existing external sandbox recipients. Wise quotes and transfers use the selected recipient. The server verifies the recipient before submission and retains the original recipient for later status checks. Configure WISE_SANDBOX_TOKEN, WISE_SANDBOX_PROFILE_ID and WISE_SANDBOX_BALANCE_ID. WISE_SANDBOX_RECIPIENT_ID remains an optional initial test destination. The adapter uses balance-funded quotes, persists the transfer request identifier and retrieves status and receipts from the sandbox.

Before any future live release: obtain Wise's written acceptance for the pooled-provider arrangement; validate incoming Wise matches against real statements, sign off opening balances, reconcile refund/FX/dispute batches, safeguarded provider liabilities and a company-only balance; enable a separately reviewed production adapter. A live Wise balance alone is not proof it all belongs to Bookboll. Never infer withdrawable cash from payment earnings or converted wallet debt. Use actual return amounts for failed transfers; a Wise “sent” event does not confirm bank receipt.

References: https://docs.wise.com/api-reference/quote/quotecreate ; https://docs.wise.com/api-reference/transfer/transferfund ; https://docs.wise.com/api-reference/transfer/transferreceiptget ; https://docs.wise.com/guides/product/send-money/tracking/transfer-statuses

Sandbox connection reads the configured balance and recipient from Wise, validates AUD and the external bank, and records a single opening test balance. Changing configured account IDs never redirects an existing transfer. Funding attempts are persisted before the HTTP request; uncertain responses keep the funds reserved and require status reconciliation. Repeated confirmation never submits another funding request.

Local validation: dedicated balance feature tests plus SettlementWalletTest and StripeProcessingFeesTest; frontend access/search/payment regression tests; production admin build. Railway verification and deployment results are recorded below after the browser checks.

## Railway verification — 30 November 2026

Deployed to the preview admin service on `codex/payments-railway-preview`. No Wise credentials or live settings were changed. Railway has no Wise sandbox credentials; its transfer checks use isolated simulation. The Wise adapter is covered by controlled HTTP fixtures, not a claim of a completed external Wise transfer.

- AUD 1,000 isolated opening balance remained idempotent. Transfer #2 sent AUD 100 plus a separately recorded AUD 2 test fee, leaving AUD 898; its downloaded PDF had a valid `%PDF-1.7` header and a `SIMULATION` filename. Receipt content and watermark also pass the backend test.
- Transfer #3 reserved AUD 52, then failed. Its reservation was released and the balance stayed AUD 898.
- Transfer #4 sent AUD 75 with an AUD 2 test fee, then returned. Cash was restored only after recording the actual AUD 75 return; the balance became AUD 896, retaining both incurred test fees. No provider wallet or real bank was affected.
- Full-payment booking `BKN_2026_11_00470` shows actual AUD 41.26 gross, AUD 4.12 Bookboll commission, AUD 2.42 provider-paid Stripe cost and AUD 34.72 provider online share before refunds. Its refund keeps it in reconciliation review, not available cash. Deposit booking `BKN_2026_11_00474` correctly has a Bookboll-paid AUD 0.38 processing cost and AUD -0.38 net after the platform refund adjustment.
- Earnings → payment #24067 → the correct booking allocation → Bookboll earnings → booking #20855 all open the corresponding details. Browser console had no errors during these link checks.
- Recorded funds remain non-transferable. Only superadmin can access this page or its endpoints; provider, ordinary platform staff and support-session access are covered by rejection tests.

Browser checks found and fixed a missing initial quote status, a details-close/navigation race, stale rows during mode changes and a small-screen table-label overflow. Frontend access/search/payment checks pass (18 tests); the production admin build passes. Backend balance, wallet and Stripe-cost regression checks pass, including quote expiry, repeat submission, competing reservations, bank changes, uncertain Wise responses and refund treatment.

## Expanded scenario audit — 30 November 2026

The initial combined run passed 111 tests / 1,150 assertions across Bookboll balance, settlement wallet, Stripe processing costs, payment/refund details, Stripe refunds and payment reporting. The expanded balance suite then passed 63 tests / 293 assertions, with 18 frontend access/search/payment checks also passing.

Additional scenarios cover invalid amounts; unpaid/cancelled payments; pending, failed and completed refund evidence; unsubmitted cancellation; bounced transfers before a cash debit; full, partial and zero returned amounts; Wise timeouts; changed recipient details behind the same ID; changed available Wise cash; contradictory/incomplete/expired quotes; inactive/internal/wrong-profile recipients; mismatched transfer status responses; malformed or redirected PDF receipts; and API response secrecy. Duplicate confirmations and status refreshes do not duplicate ledger entries or funding.

Fixed during this audit: pending refunds no longer reduce displayed net earnings before success; unpaid/cancelled attempts are excluded; refunded records missing evidence remain in review; the complete transfer debit must fit both the local and current Wise balance; reviewed recipient details are rechecked; Wise status reads must match the transfer; invalid quote metadata and malformed responses fail explicitly; timeouts retain the reservation. Mode/tab controls disable while loading.

Created a separate Wise sandbox account with Wise-generated fictitious personal/business profiles and test credits. No real Wise profile, bank account or funds were changed. The user subsequently supplied a new sandbox account and approved creating its API token and storing it in Railway preview server secrets.

## New Wise sandbox connection — 30 November 2026

The active test business is `Suzanne Industries 9072`, profile `31770322`, AUD balance `433895`, with AUD 1,000,000 test credit. Fake external recipient `704650951` is labelled `Bookboll QA AUD sandbox only`, ending `5678`. Railway's four `WISE_SANDBOX_*` server variables refer only to this new sandbox. No token is stored in source or returned to the frontend.

The protected, preview-only `GET /api/admin/bookboll-balance/sandbox-recipients` reads masked external AUD recipients for the configured profile. It resolves Wise's API account ID, which differs from the browser's contact ID, without exposing email, full bank details or credentials. Railway verified this recipient and initialized isolated treasury account #3. Opening the sandbox remains idempotent.

The first external quote exposed the general workspace outbound POST guard blocking Wise sandbox as well as real services. Its exception now permits only authenticated HTTPS requests to the exact Wise sandbox host and the configured profile's quote/funding paths, plus transfer creation. Production Wise, other hosts, wrong tokens, other profiles and unrelated writes remain blocked. Actual external transfer results follow below; local HTTP fixtures are not proof of an external transfer.

Actual Wise quotes also exposed a UTC-to-application-timezone persistence error. The adapter now converts the expiry to the application's timezone before storing it. Fixtures now use Wise-style UTC expirations and assert the reloaded quote retains the correct future expiry. The deployed code is `c01e1b7` (Railway deployment `5de321e0-3345-40a6-880a-3603ddce0b20`, successful). The balance suite passes 66 tests / 323 assertions.

Railway transfer #6 created actual Wise **sandbox** transfer `2150059582`, quote `50e75f04-c78d-4d7f-aeef-8385018a0e3d`: AUD 100 recipient amount, AUD 0 quoted balance-funded fee, AUD 100 total debit. Wise denied API funding with HTTP 403. The user subsequently completed funding in Wise's browser; the completed BALANCE payment is `6549615`, AUD 100, and actual Wise sandbox cash is AUD 999,900. Its actual funding amount and recipient amount match the reviewed quote, including the AUD 0 fee.

Repeated Railway status reads and confirmation preserve the same external transfer ID and reserve: AUD 1,000,000 recorded sandbox cash, AUD 100 reserved, AUD 999,900 available, no cash debit and no duplicate ledger entries. The earlier quote #5 was never submitted and reserves nothing. Recorded company cash remains unavailable for real transfers, and provider wallets are untouched.

## Funded sandbox transfer and verification hold

Wise reports `processing` with `hasActiveIssues=true`; the browser says “Sending paused”. The official profile-verification simulator returned success, but did not clear this transfer's hold. The required `processing` simulation succeeded; `funds_converted` returned HTTP 400. No completion or external receipt is claimed. The user approved the Wise-prefilled fictitious director and completed the subsequent verification screens. Wise displayed submission success and an awaiting-verification state. The configured profile's KYC-review API returned HTTP 403, so no API review approval was attempted.

Deployed `f81b26e` successfully as Railway deployment `89a787d4-6f65-4f26-9648-6f4932d8c85d`. Refresh now represents this hold as **Needs review**, retains the reservation, and exposes an exact sandbox transfer link. Confirming and refreshing repeatedly on Railway leaves the same single external transfer and does not create cash entries. All 76 balance tests / 385 assertions and the admin production build pass.

Preview-only superadmin diagnostics return masked funding evidence. The external test controls require explicit confirmation, the original configured profile/recipient and an exactly matching completed AUD BALANCE payment before requesting a transfer-state simulation. They cannot directly alter Bookboll's ledger; ordinary refresh must read the result from Wise. API errors expose only constrained error codes, never upstream private messages or arguments. Production transfers remain disabled.

Official sandbox references: https://docs.wise.com/api-reference/simulation ; https://docs.wise.com/api-reference/simulation/simulationverification ; https://docs.wise.com/api-reference/transfer/transferpaymentslist . Simulator completion will be recorded separately from real bank settlement.

## Multiple provider payout audit — 30 November 2026

The fresh company transfer is Bookboll #7 / Wise sandbox `2150059655`: AUD 10 recipient, AUD 0 balance-funded fee. Wise confirmed completed BALANCE funding `6549635`, and actual sandbox cash is AUD 999,890 after the two funded transfers (AUD 100 and AUD 10). This is separate from provider payouts, which currently record reviewed manual bank transfers; providers are not yet paid by the Wise adapter.

Two new, private QA businesses were created by an opt-in, guarded preview command: business #30 / wallet #3 / listing #71 and business #31 / wallet #4 / listing #72. All new records are labelled simulations; their charge and balance-transaction IDs start with `qa_simulated_`, and cost evidence explicitly says it is not Stripe API evidence. No real processor payment, refund, bank transfer or existing business record is changed. The dated fixture creates only new records and tests October-matured earnings alongside a fresh payment still held for 14 days. The one-time startup hook is removed after creation; the command refuses any database except the isolated preview workspace and cannot overwrite an existing fixture identity.

Before payout, wallet #3 has AUD 60.80 total (AUD 26.80 reserved for payout, AUD 34.00 held), and wallet #4 has AUD 90.80 total (AUD 56.80 reserved, AUD 34.00 held). Each includes full payments, deposits, Bookboll/provider-requested refunds, retained provider cancellation fees and a cancelled offline booking whose 3% fee remains. The fee conversion is a deterministic QA AUD/QAR 0.4 fixture, not a claim of an actual exchange-rate observation.

The separate existing actual Stripe sandbox bookings were re-audited with 530 assertions across provider and superadmin APIs: all booking/payment/wallet links and payment/analytics fee totals agree, and the previously verified AUD -21.03 wallet balance remains unchanged.

This audit found a genuine details-page failure for standalone wallet charges: `PaymentReviewService` called Eloquent-only `modelKeys()` on a base collection. It now uses the IDs present in either collection type. Regression coverage opens offline and retained-cancellation fee details as both provider and superadmin. Additional tests verify negative balances after a late refund following payout, without changing another provider's balance.

### Completed provider ledger checks

The fix deployed as commit `d97aa22`, Railway deployment `14e39614-7c0f-4a0d-87a1-cebc3c6fa40f` (SUCCESS). The Railway API matrix passed **223 assertions** across 13 QA bookings, with both provider and superadmin access. Provider payout #1 recorded a **simulated** AUD 26.80 debit; payout #2 recorded a **simulated** AUD 56.80 debit. Both now have AUD 34.00 total, all held, AUD 0.00 available and AUD 0.00 awaiting payout. These are manual payout ledger tests, not bank transfers.

Verified bank-detail changes do not alter approved payout snapshots, stale fingerprints and duplicate paid submissions fail, paid payouts cannot be cancelled, uploaded QA test-image receipts round-trip byte-for-byte and are inaccessible to the other provider, and paying one business leaves the other balance unchanged. Payment and analytics totals do not change when earnings are paid out. All original actual Stripe sandbox records remain unchanged.

Local validation: 52 wallet/settlement/matrix tests passed (376 assertions), followed by the expanded details/review/matrix regression run: 40 tests / 377 assertions. The later run includes standalone wallet-charge details and late refunds after payout. These runs overlap and are not additive unique-test counts.

### Remaining external sandbox limitation

The fresh transfer remains `processing`. Its API reports `hasActiveIssues=false`, while Wise's UI says **Sending paused**. The documented `/processing` simulation returned success. `/funds_converted` returned HTTP 400 `wrong_status`, including after repeating only the configured business's profile-verification simulation and waiting between steps. No broader profile verification or real configuration was changed. The official sandbox guide does not guarantee AUD or verification-issue flows: https://docs.wise.com/guides/developer/environments .

The company ledger retains AUD 110 reserved: AUD 1,000,000 recorded cash less AUD 110 funded-but-unsent equals the actual Wise sandbox balance of AUD 999,890. No bank-transfer debit or Wise receipt is fabricated. The receipt endpoint remains blocked until Wise reports a sent transfer. Real transfers remain hard-disabled.

## Wallet regression audit — 30 November 2026

Four additional defects were reproduced and fixed:

- A failed/cancelled in-app refund no longer hides a subsequent external Stripe refund or dispute. Replays remain idempotent; a later active full refund replaces the external reservation without a second debit. Recovery restores only the relevant earnings. Non-returned processing costs remain charged to the provider.
- Refunds in `submitting`, `unknown` or `requires_action` show Pending, rather than Completed, on the wallet statement.
- Paying an older monthly request after a later month-end no longer makes its consumed earnings eligible again. Money that matures after that cutoff stays outside that monthly request even if the older request is paid late.
- Malformed country/IBAN/SWIFT JSON returns a validation error instead of HTTP 500, without changing either the wallet bank details or the business bank profile.

The 22-file backend run exercised 551 cases: 543 passed and eight exposed outdated checkout-test expectations. Those tests still required Stripe Connect or rejected explicitly enabled own-site cash. The corrected 17-case checkout suite passes and now covers the shared deposit choice, mandatory full online availability through a business wallet, surface-specific cash permission, and preserved legacy route guards. A subsequent wallet/settlement/checkout run passed 79 cases; its two new report assertions were corrected to include the provider's non-returned processing cost, then all three refund/dispute tests passed. Across the broad run and targeted reruns, all 556 distinct backend cases pass. The original broad run alone made over 41,000 assertions. Twenty frontend payment/report/review/receipt checks also pass.

Browser checks as a QA provider and as superadmin verified wallet → booking → payment → wallet navigation, retained cancellation fee → payment → Bookboll earnings, the corresponding business/booking IDs, held balances, payout history, receipt availability, immutable payout bank snapshots, and owner-only bank editing. The superadmin session was restored after testing; Wise remained signed in and untouched. Browser error logs were empty during the checks.

An additional read of the existing Wise sandbox transfer still returned `processing`, completed AUD 10 BALANCE funding, AUD 0 quoted fee and actual AUD 999,890 cash. This does not establish a completed bank transfer or downloadable Wise receipt. Production transfers remain disabled.

### Deployed verification

Commit `acced1585e4d7c512a5ddb370f223c771cbb4a61` deployed successfully as Railway deployment `f4db8c24-1390-4ecc-b61b-d1ebea4924ad` on 30 November 2026. Post-deployment checks passed **812 assertions**: 99 invalid-input/authorization/idempotency checks, 183 two-provider booking/payment/analytics/wallet checks, and 530 checks against the existing actual Stripe sandbox records. No new processor charge or bank transfer was made in this audit.

The invalid bank fields now return HTTP 422 on Railway through both bank-management endpoints. Incorrect filters, unauthorized bank edits, cross-business reads, duplicate paid requests and cancellation of paid requests all fail as expected and leave the statement, bank settings, payouts and balances unchanged. Both simulated provider wallets remain AUD 34.00 held, AUD 0.00 available and AUD 0.00 awaiting payout. The earlier actual Stripe sandbox wallet remains AUD -21.03, with no change to historical balances. The deployed page was reloaded and visually checked; it shows the correct balances and has no browser console errors. Production transfers remain hard-disabled.

## Provider Wise sandbox payouts — 30 November 2026

Provider requests now have a separate Wise sandbox adapter. A superadmin can get a quote, review the request's immutable bank snapshot, approve a transfer, refresh status and retrieve Wise's PDF after `outgoing_payment_sent`. The source amount is the total wallet debit; the actual quoted Wise fee is deducted from the recipient amount. AUD-to-AUD Australian bank recipients are supported in this testing release. Only server-created `sandbox_only` QA payout requests can use it; real transfers and other corridors remain disabled.

Each payout has one persistent transfer UUID. Creation retries use that UUID; funding is attempted at most once. A funding error or timeout keeps the request reserved and offers the existing Wise sandbox transfer link for verification/funding. Submitted requests cannot be marked paid manually or cancelled locally. An actual sent transfer records one wallet debit even when a later booking refund has reduced the balance below zero. Stale processing responses cannot reverse sent money. Bounces/cancellations/returns require review; the application never invents a returned amount or reverses an unreturned transfer fee.

The preview worker refreshes submitted transfers automatically; this is polling, not a Wise webhook. The sent state means sent to the banking system, not proof of recipient bank credit. Only Wise's actual PDF is downloadable. Owner changes to their current bank account cannot redirect an existing request. Providers can see the status, amount, transfer fee and receipt for their own business; only superadmins approve sandbox transfers.

The same external sandbox AUD pool backs company and provider test transfers. Reservations are serialized against its account lock. Provider sent debits appear as explicitly labelled test-pool movements, never as Bookboll recorded earnings or additional customer payment records. Bookboll recorded earnings remain unchanged by provider payouts.

Local validation: 36 provider Wise cases and the existing 144 treasury/wallet/refund cases pass (180 distinct cases; overlapping reruns are not additive). The complete provider run passed 34 cases / 193 assertions, followed by the two added edge cases and overlapping targeted reruns. Admin production build and 21 payment UI regression checks passed. External sandbox evidence is recorded separately below; local mocked sent/receipt tests are not proof of an external bank transfer.

### External provider sandbox evidence

Railway deployment `ac52dbe2-90fc-4d94-a2ac-a0cf21b83a09` (commit `5b05bf8`) succeeded. The recipient adapter uses Wise's current `bsbCode` field, while accepting the legacy read field. Two new QA wallets have explicitly synthetic opening balances and dummy Australian bank details; their opening entries do not represent Stripe payments. The one-time seeding startup hook has been removed.

| QA business / wallet / payout | Wise sandbox transfer | Wallet payout debit | Wise quoted fee | Recipient amount | Held separately |
| --- | --- | ---: | ---: | ---: | ---: |
| 40 / 13 / 7 | 2150060109 | AUD 100.00 | AUD 0.00 | AUD 100.00 | AUD 34.00 |
| 41 / 14 / 8 | 2150060110 | AUD 60.00 | AUD 0.00 | AUD 60.00 | AUD 34.00 |

Both recipients, quotes and transfers were created through the actual Wise sandbox API. Funding returned HTTP 403 for both transfers; neither is marked paid. AUD 160 remains reserved across the provider wallets and the sandbox pool, and Bookboll recorded earnings are unchanged. Checks as each provider and superadmin agree on balances, deny cross-provider access and deny provider approval. No successful external bank send or Wise PDF receipt is claimed yet.

Wise's personal-token funding restrictions are documented at https://docs.wise.com/guides/developer/auth-and-security/personal-api-token . The existing transfer link supports completing sandbox funding in Wise when API funding is unavailable. `incoming_payment_waiting` is shown as **Awaiting Wise funding**, not as a paid payout; status polling keeps that reservation. Once Wise reports processing, that instruction clears. The browser session expired naturally during the test; it was not logged out by the application or agent.

The user signed back in and funded provider A. Provider B was then funded through the existing transfer's Wise sandbox UI, choosing **Your account**: AUD 60 sent, AUD 0 fee and AUD 60 recipient. Actual Wise funding evidence confirms BALANCE payment `6549996` for AUD 100 and `6549997` for AUD 60. Actual sandbox cash is AUD 999,730, down AUD 160 from AUD 999,890. Both API transfers are `processing`; the Wise UI says **Sending paused**. Source and recipient amounts match the approved quotes exactly. Neither payout is marked paid, and receipts stay unavailable.

Wise initially displays the bank-funding price on an unfunded transfer (AUD 58.98 recipient for an AUD 60 source), then updates it to the reviewed BALANCE price when that method is selected. The adapter now tracks that provisional unfunded state without losing the reservation. Every funded or sent state still requires the exact approved amount; a mismatch cannot mark a payout paid.

The external sandbox diagnostic endpoints require superadmin, preview mode, a server-created QA payout, the original configured Wise profile/balance and one matching funded AUD BALANCE payment. They call Wise's documented simulator, never write a local sent/paid state. Ordinary status refresh independently reads Wise before recording a debit. The existing actual Stripe sandbox records passed another 530 cross-record checks, including provider and superadmin fees/refunds/payment/booking/wallet links and the unchanged AUD -21.03 balance.

Wise accepted the documented `/processing` simulation for both funded transfers. After waiting, both `/funds_converted` requests returned HTTP 400 `wrong_status`, matching the earlier company-transfer sandbox limitation. No outgoing-sent simulation was requested from an invalid preceding state. The documented reliable sandbox currencies are GBP/USD/EUR, and Wise does not guarantee AUD or payment-issue flows: https://docs.wise.com/guides/developer/environments . Completion and external PDF verification remain blocked at Wise; mocked completion tests are explicitly separate.
