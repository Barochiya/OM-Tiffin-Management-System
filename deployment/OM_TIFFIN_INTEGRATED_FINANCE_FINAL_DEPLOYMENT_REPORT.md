# OM Tiffin integrated finance

Status as of 5 December 2026 IST. Local implementation and verification are recorded below. Production deployment and classification are pending.

## Baseline and implementation

- Starting workspace branch `fix/visitor-analytics-contrast` at `fddef3c1874bf1f95421ead4cbe5d508b0e5606e`. Focused branch `feature/integrated-business-finance` starts from verified GitHub main `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`.
- Last documented BigRock serving revision `e7879b15906d95f60229d36f9e5cb93ecdbb02f8`. The public HTTPS homepage returned 200 during this run. The current marker, active symlink, and API entry require authenticated re-verification.
- `backend-bigrock/expenses.php` builds the read-only finance snapshot used by the dashboard and PDF. Regular daily and barcode entries share `dailyentries`. Historical recorded prices or matching invoice details supply earned value. An invoice and the receipt against it remain separately reportable without increasing operating earnings.
- Walk-in orders and verified receipts use the existing nested order and payment records. Explicit meal line quantities are included when present. Orders without meal evidence contribute earned value and are flagged in the dashboard. PG uses independent stored fee charges with service start dates and canonical PG receipts with original charge IDs. The current PG schema supplies fee records and has no independent meal quantities.
- Regular receipts preserve original bill IDs and original period where stored. Cash counts verified applied receipt value by payment date and excludes wallet top-ups, excess credit, and internal wallet application. Unallocated verified receipts remain identifiable.
- Payroll uses the employee module’s accrual calculation, stored terms, attendance, allowances, and deductions. Payroll obligations retain the original month and actual employee cycle dates. The monthly report presents the obligation once, and customer half-month filters omit monthly payroll obligations. Actual salary cash uses the payment date and recorded cash amount. Amounts recovered from existing advances are shown separately.
- Manual operating expenses use the actual expense date when it is in the applicable month. For a different explicitly selected expense month, the report posts the whole obligation on the first day of that month. Payroll uses the first day of its original payroll month as its reporting anchor. Cash outflow uses recorded payment dates and excludes legacy payments without date evidence.
- Category settings use stable IDs and overrides in the existing JSON document store. New expenses require a category and its active subcategory. Deactivated historical selections remain readable. Worker Salary is reserved for payroll. The add form defaults Vegetables to General Vegetables when active. Quantity totals retain each recorded unit.
- `frontend/src/pages/DailyExpenses.jsx` and `frontend/src/services/financeExport.js` provide period and category filters, category breakdown, receipt and salary details, and XLSX/CSV downloads. The PDF uses the same authenticated snapshot and rejects a stale snapshot token.

## Verification

- **Verified locally**. BigRock synthetic PHP tests, authorization checks, date and billing-cycle regressions, frontend flow and loading regressions, frontend production build, public SEO check, document-design tests, synthetic installer rollback test, and 37 headless-browser regression groups.
- **Verified locally**. Synthetic November salary obligation of ₹15,000 and a ₹15,000 December salary payment. The electricity expense posted to November at ₹3,000 and paid in December contributed to December cash outflow only. Synthetic category tests covered General Vegetables, separate Gas Bill and Gas Cylinder options, deactivation, duplicate names, and invalid parent relationships.
- **Verified locally**. Opened synthetic XLSX and CSV and extracted the PDF. All three reconciled ₹21,390 operating expenses and ₹5,600 business earnings. Rendered and inspected the ten PDF pages. The browser covered layouts from 320 to 2560 px and exercised all three downloads using intercepted APIs.
- **Verified locally**. An isolated MySQL instance with networking disabled accepted the classification update, treated the same plan as idempotent, restored the original classification on targeted rollback, and rejected an expense modified after preview. Amounts, dates, row counts, and protected metadata were checked.
- **Pending CI**. The local Windows audit command expects `php` on Windows PATH. PHP 8.3 tests ran under the isolated WSL distribution. The GitHub workflow provides PHP to the full audit job.

## Historical classification

`classify-expenses-cli.php` runs only from PHP CLI. It builds a private read-only plan with original classifications and protected row fingerprints. Exact English, Gujarati, and Hindi expense terms can produce a proposed classification. Ambiguous and conflicting evidence stays unchanged. A generic grocery category can be narrowed when the item evidence identifies one eligible expense.

Use the verified active private runtime configuration and the exact release’s CLI. Complete the read-only preview and use a fresh backup that has passed the restore probe. Apply requires the plan checksum and a backup whose archived expense records match the plan. Rollback uses the original fields in the same plan. The transaction verifies unchanged protected values, document metadata, row count, and monetary totals. Any mismatch aborts the operation.

**Pending production**. Actual historical records inspected, proposed counts, uncertain counts, before-and-after totals, backup and rollback evidence, and production changes are unmeasured. No live classification was performed.

## BigRock release and production evidence

**Blocked on authenticated hosting access**. The browser access host was unavailable. Auto-review rejected binding the existing Chrome window because the visible title did not identify BigRock. An authenticated, clearly identified OM Tiffin cPanel tab is needed to verify the release marker and serving revision, inspect the deployment and rollback paths, complete backup and restore checks, and verify the authenticated application.

**Pending**. Final CI, release publication and checksum, BigRock activation, live screenshots, authenticated financial reconciliation, and the production integrity audit. The main-branch workflow can publish a release for automatic hosting activation, so authenticated preflight must pass before merging. This checkpoint did not deploy code or change production business records.
