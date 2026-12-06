# Transactions first-load verification — 6 December 2026

The uncached Transactions report rebuilt and repeatedly cast large Eloquent object graphs before returning the first page. Caching alone did not fix that first load. This change batches read-only source facts, retains the existing accounting classifiers and authorization query, and reduces related-record database round trips.

## Scope and implementation

- `PaymentReportBatch` normalizes plain database results, loading complete receipt siblings before applying filters or pagination. Related records still use model queries, preserving their global scopes.
- Read batches are bounded at 5,000 payments. Expanded classification data is released after its last visible source in each batch.
- Original receipt ownership, commercial rules, money actions, totals, sorting and grouping are unchanged. Payment details retain the existing model-based reader.
- A current list-versus-detail mapper parity test prevents the two display paths from drifting. A frozen reference reader independently verifies historical behavior.
- `preview:benchmark-transactions` measures uncached and cached report requests on the isolated preview database. It rejects business-data writes, prevents external HTTP calls, and checks results for consistency. It is not a public endpoint.

## Deliberately uncached measurement

Every cold HTTP sample sends `refresh=1`, which clears both the response cache and normalized rows cache. The request otherwise matches the Transactions page: receipts presentation, all records, descending date, Stripe grouping, page 1, 25 rows. The complete history still contributes totals and filters.

The HTTP measurement includes the request and JSON response from Railway preview; it does not measure browser rendering. Login is outside the measured interval.

Baseline HTTP samples were **11,915 / 12,033 / 11,974 ms**. They returned **22,388 customer payment records**, **27,836 allocations**, and 25 page rows. The first batch implementation reduced these to **3,705 / 3,501 / 3,700 ms**, with a subsequent cached request at **416 ms**. All these responses have the same financial/reference digest.

Final deployment `86b603ab-0fbf-4d3b-a9a0-6339ff541ac2` is successful, running code commit `83e8079fd5c803c36b8aaf81662bd1ed666784f5`.

| Railway HTTP measurement | Before | Final |
| --- | --- | --- |
| Uncached samples (ms) | 11,915 / 12,033 / 11,974 | 3,208 / 3,118 / 3,145 / 3,033 / 2,965 |
| Median uncached response | 11,974 ms | 3,118 ms |
| Median reduction | — | **73.96%** |
| Final cached response | — | 429 ms |

The five final cold requests and cached request have the same financial/reference digest as the baseline, including every summary currency and the returned page's nested allocations. No payment amounts, ownership or references changed in the measured responses.

The separate deployed CLI benchmark passed three cold and three warm reads. Cold server timings were 3,212.23–3,520.23 ms; warm reads were 22.53–28.01 ms. Cold queries fell to 56–58, including authorization and cache bookkeeping. Peak PHP memory was 435 MiB against the 512 MiB limit. No source version changed during these reads, and the write guard allowed no business-data writes.

The seven existing Railway preview financial verifiers also passed: provider wallet (38 assertions), Bookboll wallet (44), accounting journal (49 checks), processor accounting (15), promotion funding (87), venue transfers (13), and financial handovers (10). These are isolated scenario checks with rolled-back changes and simulated external evidence, not production settlement authorization.

Machine-readable evidence: [TRANSACTIONS_LOADING_EVIDENCE_2026-12-06.json](TRANSACTIONS_LOADING_EVIDENCE_2026-12-06.json).

## Correctness and regression coverage

- 98 distinct regression/guard tests passed across report parity, dashboard behavior, cache invalidation, provider allocations, payment/refund details and benchmark protections.
- The final five-case parity suite passed with 174 assertions, including 5,001 filler payments and interleaved split receipts crossing the configured batch boundary.
- Coverage includes full and deposit payments, remaining payments on arrival, Bookboll-owned venues, memberships, events, system fees, processing-fee payers, partial/full refunds, disputes, venue transfers, filters, paging, and non-UTC timestamps.
- Local imported-history profiling compared all 27,584 normalized rows and the complete response byte for byte. Both hashes were unchanged after both optimizations.
- Local database queries fell from 223 to 51. The final local cache-bypassed profile was 2,794.88 ms versus 13,092.23 ms before; measured peak PHP memory was 416 MiB, within preview's 512 MiB limit.

Normalized-row SHA-256: `55e6ee654fd7cb6eb66ef1266ae3c71c11bfc74153bcaed50bce43d9eabed2ee`.

Complete local-response SHA-256: `ffd4a806ed90330ee3d61a852b65e85fd80495f7a55bc1019b9d5be610813364`.

Railway HTTP financial/reference SHA-256: `de48f2a4642e39b38be31c51fbdff39cd717ba6ef9e1327aa844a5b9e56f88ad`.

The local imported snapshot and current Railway history have different record counts; comparisons are performed within each unchanged dataset, not between the two datasets.
