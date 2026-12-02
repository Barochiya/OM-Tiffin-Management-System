# OM Tiffin Service 2.0 implementation and deployment report

Date: 2 December 2026 (Asia/Kolkata)

## Release decision

The Task 13 and 14 reconciliation below supersedes the prior implementation conclusions for Daily Expenses & Earnings. The candidate extends the existing expense route, service, UI, and PDF. Its final commit is the head of draft PR #2.

Production deployment is **not authorized yet**. The mandatory backup, active-revision, rollback, and authenticated BigRock preflight gates could not be completed from this workspace. No merge to `main`, release publication, BigRock activation, database mutation, payment action, or external message send was performed.

## Repository and GitHub state

- GitHub repository: `Barochiya/OM-Tiffin-Management-System`.
- Draft PR: `#2`, **OM Tiffin 2.0: visitor analytics, personal ranking, premium customer UI**.
- PR base: `main` at `1fac330482a7e04572ceeb7d334f53c4b668a6f4` when inspected.
- Feature implementation baseline: `b3ec9aa9241c052b467f0e77341d05b144622cbf`.
- The feature branch restores the exact production-era walk-in, wallet approval, delivery-location, expense, and financial workflows documented in `deployment/live-workflow-parity.md`, then adds isolated visitor analytics, personal customer ranking, and the premium customer experience.
- Existing untracked workspace files were preserved and were not staged, deleted, renamed, or overwritten.

The BigRock workflow was tightened in this report commit:

- pull requests targeting `main` now execute the verification job;
- every `backend-bigrock/tests/*.php` test is executed rather than an outdated hand-maintained subset;
- frontend lint, audit, flow, and loading suites run before the production build;
- GitHub release publication remains restricted to `main` pushes and manual workflow dispatch, so a feature-branch or PR validation cannot deploy.

## Implemented and verified scope

### Financial correctness

- Daily Expenses invoice revenue uses the original invoice billing month and cycle and excludes carried-forward pending amounts from new revenue. The general Dashboard keeps its existing generation-date view.
- Receipt-date collections, invoice-period allocation, approved wallet funding, wallet application, excess credits, outstanding balances, and walk-in payments are reported separately.
- Daily Expenses & Earnings supports month/cycle filters, income, collections, expenses, net earnings, cash after expenses, category totals, daily rows, cycle summaries, invoice/receipt detail, and server-generated PDF export.
- Expense creation is idempotent. Corrections use optimistic revisions and retain before/history data. Cancellation preserves the record and audit history.
- Pending/rejected payments, cancelled invoices/expenses, wallet funding, and carry-forward amounts do not become new operating revenue.
- Synthetic financial tests cover allocation, partial/exact/excess payments, reversal, carry-forward, invoice-period revenue, receipt-date collection, walk-ins, wallet isolation, expense history, and safety rules.

### Operations and UI

- Existing customer, tiffin, billing, payment, receipt, wallet, WhatsApp, announcement, employee, PG, document-design, website, and Android-WebView contracts remain present.
- Restored production-parity modules include Walk-in Customers, Wallet Payment Approvals, customer top-up requests, Delivery Locations, and Daily Expenses & Earnings.
- Visitor analytics remains isolated from the business database and separately gated for activation.
- Customer ranking is read-only and personal; it does not expose another customer's identity or amount.
- Premium admin/customer layouts, navigation, mobile drawers, dialogs, and long-content controls were exercised at narrow and desktop widths.

## Verification evidence

All verification used local or synthetic data. Network/database/payment/message operations were blocked or intercepted where applicable.

| Gate | Result |
| --- | --- |
| Frontend lint | PASS; warnings only, no lint errors |
| Frontend production + SSR/SEO build | PASS; six crawlable public pages generated |
| Component/flow regression | PASS; 10 groups and 159 internal links |
| Loading regression | PASS |
| Audit regression | PASS; 17 groups and 107 service operations; no database connection, real writes, payment calls, or WhatsApp sends |
| BigRock PHP route inventory | PASS |
| All `backend-bigrock/tests/*.php` tests under PHP 8.3 | PASS |
| Real headless Chrome regression | PASS; 37 groups, including finance refresh, export request and 13 viewport widths |
| Desktop route matrix | PASS; all 54 defined routes rendered |
| Mobile route matrix | PASS; all 54 routes rendered without document overflow |
| Walk-in/wallet responsive checks | PASS at 320, 375, 390, 430, 768, 1024, and 1440 px |
| Invoice/receipt PDF checks | PASS on desktop and mobile; downloaded/sent bytes matched canonical PDFs |
| Live production mutation check | PASS; no authenticated write or message action was attempted |

The production build reports large-chunk advisories for the barcode and PDF modules. These are performance advisories, not build failures; the PDF renderer is already deferred where tested.

## Read-only production observations

- `https://www.omtiffinservices.com` returned HTTP 200 over HTTPS.
- The public frontend referenced hashed asset `assets/index-dTWNE9Th.js` during this review.
- `admin-app-release.json` publicly reported Android version `0.9.2` / code `17`.
- An unauthenticated dashboard API request returned 401 as expected.
- `/api/health` returned 404 publicly, and the public response did not expose an `X-OM-Revision` header.
- Historical parity documentation identifies BigRock source revision `469240453a1103124417bc91a67d2122dd55a73e`; the current public asset alone is insufficient to prove that this is still the active symlink revision.

## Deployment blockers

The following mandatory gates remain open:

1. Authenticate to the correct BigRock account and confirm that no Hemadri resource is in scope.
2. Read `/home1/maapn1f6/omtiffin-private/current-release.txt` and verify the active public/private symlink targets.
3. Create and verify a restorable backup of the current code release, private configuration, uploads, and the `maapn1f6_omtiffin` database before cutover.
4. Confirm sufficient storage and retain the previous immutable release for one-command symlink rollback.
5. Verify `deploy.enabled` and the independent `apiEnabled`, `writesEnabled`, `workersEnabled`, `externalMessagesEnabled`, and visitor-analytics gates.
6. Merge only after PR validation/review, publish the immutable checksum-verified release, run the authenticated PHP/DB health preflight, and inspect the candidate before switching `current`.
7. After activation, verify homepage/admin/customer login, daily tiffin entry, billing, payment/receipt history, wallets, announcements, finance, visitor analytics isolation, HTTPS, cache behavior, mobile layouts, logs, and rollback readiness. Do not create a real payment, wallet credit, tiffin entry, expense, or WhatsApp send as a smoke-test side effect.

If any of these checks fails, leave production on the current symlink and do not enable writes, workers, external messages, or analytics.

## Rollback plan

The prepared deployment is code-only and immutable. The intended rollback is to restore the previous public `current` symlink and `current-release.txt` value, leaving the database, private configuration, and uploads untouched. Before deployment, verify that the prior public and private release directories both exist and that their health check passes with the preserved runtime configuration. Database restoration is an emergency path only and must use the verified pre-deployment backup.

## Task 13 and 14 reconciliation

The initial `077fd45` candidate lacked the live metrics, daily charts and table, and matching PDF. The current candidate adds them in place.

| # | Requirement | Implementation | Verification |
| --- | --- | --- | --- |
| 1 | Live revenue before billing | `expenses.php` · `addTiffinActivity` | PASS · `live-finance.php` A–C |
| 2 | Daily Entry and Barcode Entry | `DailyEntry.jsx` and `BarcodeEntry.jsx` · shared `dailyEntryService.saveDailyEntry`; `router.php` · `Billing::saveDaily` | PASS · same-record retry, eligibility, duplicates, extras in `live-finance.php`, service audit |
| 3 | Lunch quantity | `expenses.php` · `addTiffinActivity` | PASS · 25 lunch in `live-finance.php` E |
| 4 | Dinner quantity | Same as above | PASS · 20 dinner in E |
| 5 | Total quantity | Same as above, including supported breakfast quantities | PASS · 45 combined in E |
| 6 | Actual customer pricing | `wallet.php` · `rates`; `billing.php` · `saveDaily` | PASS · 20 tiffins at three different rates, ₹1,950 in D |
| 7 | Historical pricing | `expenses.php` · `addTiffinActivity`; `billing.php` · `saveDaily`, `generate` | PASS · frozen old rate, new rate, legacy evidence warning, post-invoice edit |
| 8 | Generated bill amount | `expenses.php` · `buildFinancialData` | PASS · ₹12,000 face value in K |
| 9 | Current-period invoiced revenue | Same as above | PASS · ₹10,000 current-period value in K |
| 10 | Unbilled revenue | `expenses.php` · `addTiffinActivity`, `unmatchedExtras` | PASS · A/B, partial coverage after edit |
| 11 | Receipt-date collection | `expenses.php` · `receiptDay`, `appliedPayment` | PASS · C/J/L/Q, including IST month rollover |
| 12 | Linked bill-period collection | `expenses.php` · `buildFinancialData` | PASS · C/J and `expenses.php` synthetic cross-month case |
| 13 | Outstanding receivables | `dashboard.php` · `financialReport`; `expenses.php` · `buildFinancialData` | PASS · B/C, carry-forward in `billing.php` tests |
| 14 | Recorded expenses | `expenses.php` · `buildFinancialData`, `save`, `cancel` | PASS · A–C and expense cancellation/history tests |
| 15 | Estimated operating result | `expenses.php` · `buildFinancialData` | PASS · ₹400 throughout A–C |
| 16 | Invoice-based net result | Same as above | PASS · C and expense correction/cancellation tests |
| 17 | Cash surplus or deficit | Same as above | PASS · −₹500 before payment, ₹100 after |
| 18 | Daily breakdown and date boundaries | `expenses.php` · `days`, `buildFinancialData`; `DailyFinanceBreakdown.jsx` | PASS · daily receipts/expenses reconcile, leap February, day 15/16, year rollover, empty period |
| 19 | Finance charts | `DailyFinanceBreakdown.jsx` | PASS · chart render and responsive browser regression |
| 20 | Monthly PDF | `documents.php` · `financialReport`; `financialReportPdf.js` | PASS · same snapshot, stale export 409, branded 7-page synthetic render and numeric extraction |
| 21 | Responsive Daily Expenses UI | `DailyExpenses.jsx`, `DailyFinanceBreakdown.jsx` | PASS · 320, 360, 375, 390, 414, 480, 768, 820, 1024, 1280, 1440, 1920, 2560 px |
| 22 | Pre-invoice refresh | `DailyExpenses.jsx` · `load`, `saved`, focus and 30-second foreground refresh | PASS · browser fixture refresh plus read-only pre-invoice PHP test |

Phase B used the real billing and expense services with an in-memory store. The successful synthetic receipt was pinned to the fixture date because the write service uses server time.

| Scenario | Tiffins | Live revenue | Generated bills | Unbilled | Receipts | Receivables | Expenses | Operating result | Cash result |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Before invoice | 10 | ₹900 | ₹0 | ₹900 | ₹0 | ₹0 | ₹500 | ₹400 | −₹500 |
| Invoice created | 10 | ₹900 | ₹900 | ₹0 | ₹0 | ₹900 | ₹500 | ₹400 | −₹500 |
| ₹600 payment | 10 | ₹900 | ₹900 | ₹0 | ₹600 | ₹300 | ₹500 | ₹400 | ₹100 |

Canonical extra items hold descriptions and amounts. Their charges are included and their line items have a separate count. Extra tiffins already expressed in meal quantities are included in those quantities. A legacy entry lacking both a saved rate and a matching invoice detail is flagged by entry and date. Its quantity is included while its unverified amount is omitted from partial financial totals. No historical backfill is needed.

Custom activity dates control service activity, receipt-date cash, and recorded expenses. The month and cycle control invoice and linked collection metrics independently. Receivables are a current snapshot. Reports read a repeatable-read, read-only database snapshot. PDF exports check the displayed snapshot and require refresh if underlying report data changes.

Task 14 R passed against an isolated filesystem with the actual release installer, a simulated concurrent record appended during health preflight, and application symlink rollback. Configuration, upload and simulated database bytes were preserved. Authenticated production backup integrity, restore and rollback proof remain open.

GitHub publication requires a push to `main` or a manual workflow dispatch targeting `main`. PR validation uses a separate concurrency group. Draft PR #2 remains the approval and CI record.
