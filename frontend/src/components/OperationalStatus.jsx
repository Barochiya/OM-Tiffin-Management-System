import { useState } from "react";
import api from "../services/api";

const securityChecks = {
  sessionExpiryRequired: "Session expiry enforced",
  businessDatabaseNativePrepares: "Business database uses native prepared statements",
  adminSessionSigningConfigured: "Admin session signing configured",
  customerSessionSigningConfigured: "Customer session signing configured",
  walletWebhookSecretConfigured: "Wallet webhook secret configured",
  billWebhookSecretConfigured: "Bill webhook secret configured",
  metaWebhookSecretConfigured: "WhatsApp webhook secret configured",
  requestUsesHttps: "PHP request received over HTTPS",
};
const formatBytes = bytes => new Intl.NumberFormat("en-IN", { maximumFractionDigits: 2 }).format(bytes / 1048576) + " MiB";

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
      <p className="text-sm text-slate-600">Active-copy retention target is {data.retentionDays} days. Automatic cleanup is inactive. Hosting quota is unavailable.</p>
    </> : <dl className="grid gap-2 sm:grid-cols-2">
      {Object.entries(securityChecks).map(([key, name]) => <div key={key} className="rounded-lg bg-slate-50 p-3">
        <dt className="text-sm text-slate-600">{name}</dt>
        <dd className="font-semibold text-slate-900">{data[key] ? "Yes" : "Unconfirmed"}</dd>
      </div>)}
    </dl>)}
  </section>;
}
