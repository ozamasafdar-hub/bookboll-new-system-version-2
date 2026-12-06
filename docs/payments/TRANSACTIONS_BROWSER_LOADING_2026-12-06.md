# Transactions browser loading — 6 December 2026

This follow-up measures the actual rendered Railway preview page. The earlier approximately 3-second result measured the report HTTP request, excluding page startup and rendering.

## Changes

- Load admin routes on demand rather than downloading every calendar, editor and dashboard on the first visit. The original 2.53 MB JavaScript bundle becomes a roughly 53 KB session bootstrap and 456 KB shell before compression, plus the requested route.
- Fetch the requested route chunk while the existing session verification runs. Authentication and authorization still gate page rendering and data access.
- Load payment/refund/detail dialogs only when opened.
- Defer the global customer dialog, loading its initial customer on mount and rejecting a stale response if a different customer was selected.
- Verify the session while the shell downloads; consume that response once, only for the same bearer/support identity and within 15 seconds. Preload the shell and Transactions modules without executing or bypassing the route guard.
- Select only the booking fields consumed by the existing report classifier, review hash and display mapper.
- Avoid repeatedly parsing empty filter controls for every allocation and receipt. Active filters retain the existing predicate, including zero amount limits.

## Measurement method

Chrome runs against `https://bookboll-admin-preview.up.railway.app/payments` with a fresh isolated browser context and disabled asset cache for every sample. The final samples use a browser-native `performance.now()` timestamp after transaction rows and populated totals render, followed by two animation frames. Login is excluded; session verification is included. No network or CPU throttling is added.

The original baseline used a Node driver stopwatch around navigation and completion checks. That clock includes automation overhead. It remains recorded in final samples for a like-for-like comparison, but it must not be compared directly with the newer browser-native clock.

Two cases are measured separately:

1. Forced report rebuild: `refresh=1` bypasses both normalized-row and response caches.
2. Normal first browser open: fresh browser assets, normal server report caching. A cache miss is identified separately and never presented as a cache hit.

Before this change, forced rebuild page samples were 6,995 / 6,683 / 6,350 ms. The request itself started 2,829–3,174 ms after navigation. Normal samples were 6,357 / 3,734 / 3,616 ms; the first sample rebuilt the expired report, and the last two used the existing report cache.

## Final Railway browser results

Deployed commit: `c46140583bba091da83961baa9f4f3e7506ebc24`.
Successful deployment: `723b28c6-f72a-4474-b1a0-1a6acabe7a74`.
Five fresh-browser samples per case, measured with no concurrent browser checks:

| Case | Browser-native samples (ms) | Median | Range |
| --- | --- | --- | --- |
| Normal report caching | 4,156 / 2,918 / 2,770 / 2,631 / 3,051 | 2,918 ms | 2,631–4,156 ms |
| Forced report rebuild | 5,461 / 5,546 / 6,133 / 5,881 / 6,222 | 5,881 ms | 5,461–6,222 ms |

The slower first normal sample is retained; its report request took 1,202 ms. The remaining normal report requests took 397–616 ms. Every sample had fresh browser assets. Normal caching therefore does not mean a warm browser or an instantaneous server response.

Using the original driver stopwatch on both versions, the fully cold median fell from 6,683 to 6,283 ms (about 6%). This is a modest improvement, not a consistent sub-three-second cold load. The original normal samples had mixed report-cache states, so no precise percentage improvement is claimed for that case.

The deployed server benchmark separately measured cold report generation at a median 2,812.09 ms (three runs, 2,653.44–2,889.12 ms) and warm generation at 24.60 ms (24.46–26.95 ms). Those measurements exclude browser startup and network time.

The remaining cold-load bottleneck is rebuilding the normalized transaction history. Route splitting and startup overlap reduce frontend work, but do not eliminate that full-history calculation. A consistently faster fully cold page would require further report read-model work with the same accounting parity and authorization guarantees; it is not achieved by this change.

Machine-readable samples and check results: [TRANSACTIONS_BROWSER_LOADING_EVIDENCE_2026-12-06.json](./TRANSACTIONS_BROWSER_LOADING_EVIDENCE_2026-12-06.json).

## Correctness checks

88 targeted regression tests passed with 1,626 assertions: report normalization parity, dashboard behavior, filters, cache invalidation, payment/refund details and benchmark guards. The admin production build passed.

16 frontend tests also passed: startup read reuse, token/support identity isolation, stale/anonymous startup, expired-session handling and account-scoped filter history.

The local imported-history profile still matches every normalized row and the full response byte for byte:

- Normalized rows: `55e6ee654fd7cb6eb66ef1266ae3c71c11bfc74153bcaed50bce43d9eabed2ee`
- Complete response: `ffd4a806ed90330ee3d61a852b65e85fd80495f7a55bc1019b9d5be610813364`

Railway browser baseline and every final sample returned 22,388 receipts, 27,836 allocations and 25 displayed rows. Their summary/count/page-ID digest remained `4442aedbfa5b63bb6ce466d7669bc43dd36b3a99cc8f5460764b566dbfdcdbf0`. This digest uses a different projection from the earlier HTTP evidence, so those two hash strings should not be compared directly.

All 13 Railway browser checks passed: authenticated direct loading, one session verification, payment details, booking details, pagination, search, saved filters, fees route loading, return navigation, the deferred customer dialog, provider-scoped presentation, anonymous redirect without a financial-data request, and no JavaScript errors. The final rendered screenshot was visually inspected.

All seven deployment verification suites also passed: provider wallet (38 assertions), Bookboll wallet (44), accounting journal (49 checks), processor accounting (15), promotion funding (87), venue transfers (13), and financial handovers (10). These were isolated synthetic scenarios, rolled back, without external money movement. They are not a substitute for historical reconciliation or external bank settlement tests.
