# Bookboll balance

Design: retain the dashboard's Inter font and light/dark theme tokens. Light palette: white #ffffff, ink #18313e, muted #637b8a, divider #e1e8ed, Bookboll blue #2463eb, caution #9a6100. A single horizontal balance panel prioritises available cash; a compact ledger and contextual details drawer carry the supporting information. Left-aligned labels, right-aligned tabular amounts. No decorative charts or repeated promotional cards.

Layout: page title and actions → real-transfer lock notice → available / awaiting reconciliation / in progress / sent → earnings, cash activity and transfers tabs → filters and table → details. On small screens the balance panel stacks and tables scroll inside their own region. All confirmation and detail dialogs use the existing focus trap.

This release is deliberately unable to send real Wise transfers. There is no production-host setting or live enabling switch. Recorded Stripe earnings are a read-only projection and never create withdrawable Wise cash. Provider ledger entries are never modified. Refunds/processor adjustments are separated for review; offline debts are not treated as collected cash. Existing records are preserved.

Preview simulation uses an isolated account, AUD 1,000 opening test funds and a clearly labelled AUD 2 example fee. Simulated receipts are watermarked as not Wise receipts. Simulation routes require the preview workspace (or the test runtime), and all endpoints require a platform superadmin with no provider/support scope.

Wise adapter targets only https://api.wise-sandbox.com/2026Q4. It uses balance-funded quotes, the complete quoted price, a persisted customerTransactionId, a fixed sandbox recipient, the sandbox balance ID, transfer status reads and PDF receipts. Configure WISE_SANDBOX_TOKEN, WISE_SANDBOX_PROFILE_ID, WISE_SANDBOX_BALANCE_ID and WISE_SANDBOX_RECIPIENT_ID only after a Wise sandbox has been supplied. No credentials are sent to the client. API integration is covered with HTTP fixtures until credentials are available; simulation is not an actual Wise sandbox transfer.

Before any future live release: obtain Wise's written acceptance for the pooled-provider arrangement; implement verified incoming Wise statement ↔ Stripe payout reconciliation, opening-balance sign-off, refund/FX/dispute reconciliation, safeguarded provider liabilities and a company-only balance; enable a separately reviewed production adapter. A live Wise balance alone is not proof it all belongs to Bookboll. Never infer withdrawable cash from payment earnings or converted wallet debt. Use actual return amounts for failed transfers; a Wise “sent” event does not confirm bank receipt.

References: https://docs.wise.com/api-reference/quote/quotecreate ; https://docs.wise.com/api-reference/transfer/transferfund ; https://docs.wise.com/api-reference/transfer/transferreceiptget ; https://docs.wise.com/guides/product/send-money/tracking/transfer-statuses

Sandbox connection reads the configured balance and recipient from Wise, validates AUD and the external bank, and records a single opening test balance. Changing configured account IDs never redirects an existing transfer. Funding attempts are persisted before the HTTP request; uncertain responses keep the funds reserved and require status reconciliation. Repeated confirmation never submits another funding request.

Local validation: dedicated balance feature tests plus SettlementWalletTest and StripeProcessingFeesTest; frontend access/search/payment regression tests; production admin build. Railway verification and deployment results are recorded below after the browser checks.
