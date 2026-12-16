import { useState } from "react";
import api from "../services/api";

const securityChecks = {
  sessionExpiryRequired: "Expired session rejected by runtime check",
  businessDatabaseNativePrepares: "Business database uses native prepared statements",
  adminSessionSigningConfigured: "Admin session signing configured",
  customerSessionSigningConfigured: "Customer session signing configured",
  walletWebhookSecretConfigured: "Wallet webhook secret configured",
  billWebhookSecretConfigured: "Bill webhook secret configured",
  razorpayWebhookSecretsDistinct: "Wallet and bill webhook secrets are distinct",
  metaWebhookSecretConfigured: "WhatsApp webhook secret configured",
  requestUsesHttps: "PHP request received over HTTPS",
};
const formatBytes = bytes => new Intl.NumberFormat("en-IN", { maximumFractionDigits: 2 }).format(bytes / 1048576) + " MiB";
const formatCount = new Intl.NumberFormat("en-IN");
const cleanupDate = new Intl.DateTimeFormat("en-IN", {
  dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Kolkata",
});
const formatDate = value => value ? cleanupDate.format(new Date(value)) + " IST" : "Unavailable";
const schedulerLabels = {
  active: "Active", held: "Approval required", inactive: "Inactive",
  overdue: "Scheduled run overdue", unknown: "Unverified",
};

export default function OperationalStatus({ area }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const storage = area === "storage";
  async function load() {
    setBusy(true);
    setError("");
    try {
      const response = await api.get("/operational-status/" + area, { timeout: 15000 });
      setData(response.data.data);
    } catch (exception) {
      setError(exception.response?.data?.message || "Status is unavailable.");
    } finally {
      setBusy(false);
    }
  }
  return <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="text-lg font-bold text-slate-900">{storage ? "Document storage" : "Security status"}</h2>
      <button type="button" disabled={busy} onClick={load} className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold disabled:opacity-50">
        {busy ? "Checking…" : data ? "Refresh status" : "Check status"}
      </button>
    </div>
    {error && <p role="alert" className="text-sm text-rose-800">{error}</p>}
    {data && (storage ? <>
      <dl className="grid gap-2 sm:grid-cols-3">
        {[["Active uploads", "active"], ["Private archive", "archive"], ["Recovery cache", "cache"]].map(([name, key]) => (
          <div key={key} className="rounded-lg bg-slate-50 p-3">
            <dt className="text-sm text-slate-600">{name}</dt>
            <dd className="font-semibold text-slate-900">{data.folders[key] ? formatBytes(data.folders[key].bytes) : "Unavailable"}</dd>
            {data.folders[key] && <dd className="text-xs text-slate-600">{data.folders[key].pdfs} PDFs</dd>}
          </div>
        ))}
      </dl>
      <p className="text-sm text-slate-600">Active-copy retention is {data.retentionDays} days.</p>
      <dl className="grid gap-2 sm:grid-cols-2">
        {[
          ["Status measured", formatDate(data.cleanup?.observedAt)],
          ["Daily cleanup", data.cleanup?.stale ? "Stale · schedule unverified" : schedulerLabels[data.cleanup?.schedulerState ?? "unknown"]],
          ["Last successful run", formatDate(data.cleanup?.lastSuccessfulAt)],
          ["Next scheduled run", formatDate(data.cleanup?.nextScheduledAt)],
          ["PDF copies removed", data.cleanup?.deletedFiles == null ? "Unavailable" : formatCount.format(data.cleanup.deletedFiles)],
          ["Allocated storage reclaimed", data.cleanup?.reclaimedBytes == null ? "Unavailable" : formatBytes(data.cleanup.reclaimedBytes)],
        ].map(([name, value]) => <div key={name} className="rounded-lg bg-slate-50 p-3">
          <dt className="text-sm text-slate-600">{name}</dt>
          <dd className="break-words font-semibold text-slate-900">{value}</dd>
        </div>)}
      </dl>
      <h3 className="text-sm font-semibold text-slate-900">BigRock account quota</h3>
      {data.cleanup?.quota ? <dl className="grid gap-2 sm:grid-cols-2">
        {[
          ["Total", formatBytes(data.cleanup.quota.limitBytes)],
          ["Used", formatBytes(data.cleanup.quota.usedBytes) + " (" + data.cleanup.quota.usedPercent + "%)"],
          ["Available", formatBytes(data.cleanup.quota.remainingBytes)],
          ["BigRock cPanel · last verified", formatDate(data.cleanup.quotaObservedAt || data.cleanup.observedAt)],
        ].map(([name, value]) => <div key={name} className="rounded-lg bg-slate-50 p-3">
          <dt className="text-sm text-slate-600">{name}</dt>
          <dd className="break-words font-semibold text-slate-900">{value}</dd>
        </div>)}
      </dl> : <p className="text-sm text-slate-600">Hosting quota is unavailable from BigRock.</p>}
    </> : <>
    {data.checkedAt && <p className="text-sm text-slate-600">Checked {formatDate(data.checkedAt)}</p>}
    <dl className="grid gap-2 sm:grid-cols-2">
      {Object.entries(securityChecks).map(([key, name]) => <div key={key} className="rounded-lg bg-slate-50 p-3">
        <dt className="text-sm text-slate-600">{name}</dt>
        <dd className="font-semibold text-slate-900">{data[key] ? "Yes" : "Unconfirmed"}</dd>
      </div>)}
    </dl></>)}
  </section>;
}
