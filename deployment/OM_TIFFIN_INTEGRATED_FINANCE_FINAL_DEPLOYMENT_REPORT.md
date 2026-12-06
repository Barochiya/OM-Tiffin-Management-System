# OM Tiffin integrated finance

Status as of 5 December 2026 IST. Local implementation and verification are recorded below. Production deployment and classification are pending.

## Baseline and implementation

- Starting workspace branch `fix/visitor-analytics-contrast` at `fddef3c1874bf1f95421ead4cbe5d508b0e5606e`. Focused branch `feature/integrated-business-finance` starts from verified GitHub main `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`.
- Last documented BigRock serving revision `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`. The public HTTPS homepage matched the checksum-verified release’s homepage byte for byte. Its SHA-256 was `915f6e558936632b4722958e0ff504efb858abf94c6c2f8d8e8f92e57d0155fc`. The current marker, active symlink, and API entry require authenticated re-verification.
- Baseline feature candidate `703a3f33ffe3ef1281b1277b37404852496e3e49` was pushed and opened as [PR #4](https://github.com/Barochiya/OM-Tiffin-Management-System/pull/4). A local code-only package built with that candidate in its manifest. The same PR carries the Walk-in and monthly reporting corrections.
- `backend-bigrock/expenses.php` builds the read-only finance snapshot used by the dashboard and PDF. Regular daily and barcode entries share `dailyentries`. Historical recorded prices or matching invoice details supply earned value. An invoice and the receipt against it remain separately reportable without increasing operating earnings.
- Walk-in orders and verified receipts use the existing nested order and payment records. New unpaid or initially paid orders can record optional Breakfast, Lunch and Dinner quantities. Installments never add or replace the original meal details. Explicit meal quantities are counted once, and historical orders without meal evidence contribute earned value and are flagged. PG uses independent stored fee charges with service start dates and canonical PG receipts with original charge IDs. The current PG schema supplies fee records and has no independent meal quantities.
- Regular receipts preserve original bill IDs and original period where stored. Cash counts verified applied receipt value by payment date and excludes wallet top-ups, excess credit, and internal wallet application. Unallocated verified receipts remain identifiable.
- Payroll uses the employee module’s accrual calculation, stored terms, attendance, allowances, and deductions. Payroll obligations retain the original month and actual employee cycle dates. The monthly report presents the obligation once, and customer half-month filters omit monthly payroll obligations. Actual salary cash uses the payment date and recorded cash amount. Amounts recovered from existing advances are shown separately.
- Date-based operating expenses use their actual expense date. Explicitly month-based expenses and payroll obligations appear once as Monthly Adjustments for the original month. Month-only obligations stay out of customer half-month filters and partial custom selections. Payroll shows its own authoritative cycle dates. Cash outflow uses recorded payment dates and excludes legacy payments without date evidence.
- Category settings use stable IDs and overrides in the existing JSON document store. New expenses require a category and its active subcategory. Deactivated historical selections remain readable. Worker Salary is reserved for payroll. The add form defaults Vegetables to General Vegetables when active. Quantity totals retain each recorded unit.
- `frontend/src/pages/DailyExpenses.jsx` and `frontend/src/services/financeExport.js` provide period and category filters, category breakdown, receipt and salary details, and XLSX/CSV downloads. The PDF uses the same authenticated snapshot and rejects a stale snapshot token.

## Verification

- **Verified locally**. BigRock synthetic PHP tests, authorization checks, date and billing-cycle regressions, frontend flow and loading regressions, frontend production build, public SEO check, document-design tests, synthetic installer rollback test, and 37 headless-browser regression groups.
- **Verified locally**. Synthetic November salary obligation of ₹15,000 and a ₹15,000 December salary payment. The electricity expense posted to November at ₹3,000 and paid in December contributed to December cash outflow only. Synthetic category tests covered General Vegetables, separate Gas Bill and Gas Cylinder options, deactivation, duplicate names, and invalid parent relationships.
- **Verified locally**. Opened synthetic XLSX and CSV and extracted the PDF. All three reconciled ₹21,390 operating expenses and ₹5,600 business earnings. Rendered and inspected the ten PDF pages. The browser covered layouts from 320 to 2560 px and exercised all three downloads using intercepted APIs.
- **Verified locally**. An isolated MySQL instance with networking disabled accepted the classification update, treated the same plan as idempotent, restored the original classification on targeted rollback, and rejected an expense modified after preview. Amounts, dates, row counts, and protected metadata were checked.
- **Verified CI checkpoint**. [BigRock CI #78](https://github.com/Barochiya/OM-Tiffin-Management-System/actions/runs/47506055696) succeeded for the original PR candidate. It supplied PHP to the full audit that could not run directly with the Windows PATH. The corrected candidate requires its own CI run.
- **Verified correction**. Synthetic Walk-in creation and settlement count 16 stored meals across two orders, with the other two orders flagged for missing meal evidence. Synthetic November daily expenses of ₹3,390 and Monthly Adjustments of ₹18,000 reconcile to ₹21,390 operating expenses. December cash outflow remains ₹18,000.
- **Verified corrected candidate**. [BigRock CI #79](https://github.com/Barochiya/OM-Tiffin-Management-System/actions/runs/47508306716) succeeded for `14eab595156f057f1ee518bd833d8c7e27ae164a`. The 37 headless-browser groups passed, and PDF, XLSX and CSV agreed on the daily, adjustment and operating totals.

## Historical classification

`classify-expenses-cli.php` runs only from PHP CLI. It builds a private read-only plan with original classifications and protected row fingerprints. Exact English, Gujarati, and Hindi expense terms can produce a proposed classification. Ambiguous and conflicting evidence stays unchanged. A generic grocery category can be narrowed when the item evidence identifies one eligible expense.

Use the verified active private runtime configuration and the exact release’s CLI. Complete the read-only preview and use a fresh backup that has passed the restore probe. Apply requires the plan checksum and a backup whose archived expense records match the plan. Rollback uses the original fields in the same plan. The transaction verifies unchanged protected values, document metadata, row count, and monetary totals. Any mismatch aborts the operation.

**Pending production**. Actual historical records inspected, proposed counts, uncertain counts, before-and-after totals, backup and rollback evidence, and production changes are unmeasured. No live classification was performed.

## BigRock release and production evidence

**Partial authenticated preflight**. cPanel confirmed `current-release.txt` at `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`, retained active and prior public and private release directories, the installed puller and enable marker, and the existing OM Tiffin deployment and backup jobs. The active Apache rule routes the API to the file for the same `e7879b1` revision. Direct SSH stopped at strict host-key verification because the host key was unavailable locally. Server-side health, fresh backup, restore probe and protected fingerprints are pending.

**Pending**. Release publication and checksum, BigRock activation, live screenshots, authenticated financial reconciliation, and the production integrity audit. The main-branch workflow can publish a release for automatic hosting activation, so authenticated preflight must pass before merging. This checkpoint did not deploy code or change production business records.

## Resume checkpoint, 5 December 2026 IST

- GitHub confirmed that PR #4 remains open and draft, with mergeable head `14eab595156f057f1ee518bd833d8c7e27ae164a` and base `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`. CI #79 is completed successfully for that head.
- The owner reported a successful production backup and isolated restore probe for 5 tables, 9,867 rows and 321 uploads. The probe reported `allValuesMatched=true` and `originalTablesModified=false`. The backup path, timestamp, archive checksums and live protected-data baseline remain pending server readback.
- The authenticated BigRock cPanel opened successfully. The prepared read-only preflight checks the active and rollback release pairs, validates the saved backup and records live database fingerprints without exposing individual records. Classification, merge, activation and live reconciliation remain pending.

## Owner-executed production preflight

- The owner reported successful health for active release `e7879b15906d95f60229d36f9e5cb93ecdbb02f8` and rollback release `273ef33970824e191b5bfb28c3b6a023764d0b5d`, with 297,700,610,048 bytes free.
- Backup capture `2026-12-05T10:18:47+00:00` passed all five archive checksums, 321 upload checksums and the configuration checksum. The live configuration matched the archived configuration at preflight.
- The read-only production snapshot contained 9,871 rows compared with 9,867 in the checkpoint backup. `omt_collections` (48), `omt_outbox` (1,583) and `omt_unique_keys` (0) matched. `omt_documents` (5,976) and `omt_operations` (2,264) differed. These counts do not explain the underlying records.
- `bigrock-pr4-record-audit.sh` compares the two changed tables by primary key in a read-only snapshot and reports additions, removals, modifications and operation-response correlations without sharing raw records. Results are pending owner execution. The discrepancy gate precedes classification, PR merge and activation, and a fresh backup and restore probe are required for the classification snapshot.

### Record audit retry

- The first owner execution returned `Could not read a verified snapshot`. That version used the same message for database, JSON and type failures, so the production cause remains unconfirmed.
- Local PHP reproduced a type failure in the original parser on valid JSON `null`. The corrected audit distinguishes SQL `NULL`, JSON `null`, scalar and structured responses. It preserves the raw row comparison and uses only structured operation responses for correlation. Archive rows are verified against the manifest column layout and production-style base64 encoding. Errors now identify the failing stage and safe diagnostic codes without raw exception text.
- Bash syntax, PHP 8.3 syntax and the isolated fixture passed. The fixture covered a gzipped archive, live row fingerprints, one addition, removal, modification and unchanged row, operation matching, nullable responses and invalid base64 rejection. Production audit results remain pending.

### Checkpoint type failure

- Two subsequent owner executions reported `checkpoint` / `TypeError` before the protected-row comparison. The old checkpoint combined several strict PHP calls under one stage and recorded neither a line number nor a failing check. The exact production statement cannot be recovered from that output.
- Local PHP reproduced a `TypeError` at the old `hash_file('sha256', getenv(...))` call when the environment variable was absent. The corrected script resolves the fixed private configuration path inside PHP and sets the runtime environment after checkpoint validation. File reads, hashes, scan results and manifest fields are type-checked before use. Failures report the individual checkpoint stage and PHP line without raw values or exception text.
- The paste-ready script passed Bash syntax, PHP 8.3 lint and the full isolated Bash-to-PHP execution. Production-format manifest and restore-verification fixtures covered the complete checkpoint, including missing environment state, missing configuration, changed configuration and an invalid manifest digest. No production audit result or data change has been recorded at this checkpoint.
