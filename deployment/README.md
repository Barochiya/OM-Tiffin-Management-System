# OM Tiffin BigRock deployment

Production domain: `omtiffinservices.com`. Existing shared plan; separate addon domain, public paths, private paths and MySQL database. Never use or alter Hemadri resources.

The website, customer dashboard and native admin WebView use `https://www.omtiffinservices.com/api`. PHP authenticates existing administrator/customer identities against `maapn1f6_omtiffin`. Node CLI is a private PDF rendering utility only.

Each push to `main` runs tests, builds the frontend and original PDF utilities, then publishes an immutable `bigrock-<commit>` code release. The BigRock puller checks the archive checksum, project identity, safe paths, PHP syntax and dedicated database connectivity before switching the website symlink. Keep the previous release for rollback. The puller is inactive without the private `deploy.enabled` marker.

Release artifacts contain only `web/`, `php/`, `render/` and a manifest. They never contain SQL imports, BSON, database exports, configuration secrets, customer uploads or backups. Code deployment never runs database imports or migrations. Runtime configuration remains `/home1/maapn1f6/omtiffin-private/private/config.local.json`; uploads remain its sibling `uploads/` directory. `OMTIFFIN_CONFIG` and `OMTIFFIN_UPLOADS` can explicitly select these private runtime paths.

Before first activation, finish HTTP/browser/mobile verification, configure HTTPS, recover historical attachments where available, reconcile a final quiesced source backup, and verify the rollback. Disable old Vercel/Render automatic Git deployment before pushing the new production configuration. Preserve the old services for rollback. Do not enable writes or external notification workers until cutover gates pass; provider sends require approval during migration.

The public document root will point to `/home1/maapn1f6/omtiffinservices.com/current`; release frontend files are separate from the private PHP/PDF release code. `apiEnabled`, `writesEnabled`, `workersEnabled` and `externalMessagesEnabled` in private migration configuration independently guard activation. Existing data/config are never replaced by a Git push.

`deploy.py` and the workflow are prepared code. Their presence does not confirm that a production deployment, cron, DNS change, backup schedule or end-to-end verification has been completed.

## Historical active PDF copies

The BigRock CLI `storage-audit.php --verify-cleanup <snapshot> <manifest-sha256>` is read-only. It checks the isolated restore report, the backup copy and the protected owner-bound archive. Its archive-and-backup match category still requires policy and recovery review. Current and future billing cycles, copies at or below 30 days of age, pending or disputed payments, payment screenshot hashes and ambiguous records are held. Only inspected PDFs under `private/uploads` and `private/document-cache` are candidates. The archive, database, backups and releases are outside the removal paths.

The daily `pdf-cleanup-runner.php` reads `private/pdf-cleanup-approval.json`. The private file authorizes approved document identities and hashes, the verified backup snapshot and hash, and the exact current and rollback releases. Record the actual customer and admin view/download, resend, retention, rollback and scheduler checks before creating that approval or installing the daily job. Keep `private/document-cache` private and writable for exact original recovery. The cache first-write timestamp determines the 30-day age of a restored copy.

Before enabling the schedule, verify the active and rollback health checks and run the initial approved cleanup using the same runner. Confirm the summary's removed and retained counts, allocated bytes removed and observed filesystem free-space delta. The free-space delta is a separate measurement on the shared filesystem. Re-run authorized original recovery and protected-record verification. After a release or rollback changes, recheck the job's approval against the serving runtime before automatic removals resume.

The daily BigRock job appends the guarded runner's output to the private `pdf-cleanup-cron.log` and then runs `storage-telemetry.php` from the same release. The telemetry CLI reads the actual crontab and the read-only cPanel account quota, then publishes a private snapshot for the admin endpoint. Run the telemetry CLI by itself to refresh the dashboard after a schedule change. It cannot remove active copies. The dashboard shows time in IST and marks stale or overdue scheduling evidence. The removal total includes the verified initial report and subsequent successful scheduled runs.

Visitor analytics has an additional independent activation gate and isolated database requirements documented in `visitor-analytics.md`. Never point it at the OM Tiffin business database.
