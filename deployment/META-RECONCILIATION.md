# WhatsApp statement reconciliation

Production starts disabled. No historical imports. The owner must approve the first covered IST date and any adjustment before use. After the private configuration in step 3 exists, a signed-in admin can enter the final invoice or payment with its original PDF in Admin > Daily Expenses > WhatsApp / Meta Messaging Charges. A server operator can use the command below instead. Both use the same checks.

The scheduled worker also reads message volumes from Meta every six hours. Volumes are counts only. They never create an expense, and Meta's approximate costs are not stored. Set metaBilling.volumeSync to false to stop this request.

1. In Meta Billing & payments select the business's Paid Messaging account. Match the account privately to the active WhatsApp integration. Obtain the final itemized invoice and any separate settlement receipts. Insights, running balance, template category, pricing tables and delivery statuses are insufficient. Preserve original PDFs privately.
2. Check the market, dates, INR total, category, tier, free eligibility, discounts, credits, tax and fees against the official statement. Compare existing expenses and bank evidence to prevent duplicate tax or cash. If missing evidence affects the total, leave pending. Only a confirmed final INR statement is supported. Do not convert currencies or allocate totals.
3. After approval and verified backup/restore, the private configuration section metaBilling requires enabled true, account as a string and activation as YYYY-MM-DD. Keep these outside source control. No configuration change is part of the code release.
4. In meta-evidence beside the private configuration, use a private directory (0700), a final PDF and a matching manually transcribed JSON file (both 0600) with the same alphanumeric basename. Record the original PDF SHA-256. The digest checks file identity only. The operator must verify authenticity and transcription. Do not upload to a web directory.
5. With OMTIFFIN_CONFIG pointing at that configuration, run php meta-reconcile-cli.php BASENAME from the installed private PHP directory. Check the selected report before another statement. A conflict stops the import. Review the originals, never change a reference to force a retry.

Synthetic JSON shape, unusable without matching private evidence

```json
{
  "account":"SYNTHETIC", "sha256":"REPLACE_WITH_PRIVATE_PDF_DIGEST",
  "verifiedFinal":true, "checkedForDuplicates":true,
  "reference":"SAMPLE-001", "kind":"invoice", "currency":"INR",
  "sourceDate":"2026-12-20", "from":"2026-12-01", "to":"2026-12-19",
  "market":"IN", "taxTreatment":"included", "totalPaise":500,
  "lines":[{"category":"Utility","paise":500,"taxPaise":50,"feePaise":30,"billable":4,"free":1}]
}
```

Use one complete, non-overlapping statement per billing interval. Lines are final amounts including any listed tax and fees. A single Unavailable category represents an undivided total. Otherwise use one line per verified Utility, Marketing, Authentication or Other category. Omit unknown counts or tax/fee amounts. Tax treatment accepts included, exempt or unavailable. Use Unavailable for an unknown market. Optional messageIds require the complete list of official IDs and both counts. Only hashed IDs are retained in the ledger. Aggregate statements leave individual verification open. On partial periods, select the full interval. An interval spanning months is included only when fully covered.

For payment or refund, provide the common evidence and verification fields, unique reference, kind, against (original invoice reference), currency, sourceDate and positive totalPaise only. Cash is independent of expense recognition. A credit uses the invoice format with its own period, positive magnitudes, against, and no counts. Credits and refunds require separate owner approval and ownerApprovedAdjustment true. A payment and corresponding credit or cash refund each require their own official reference. Unsupported corrections, overlapping invoices and mixed currencies remain pending separate review. Existing financial records are never edited.
