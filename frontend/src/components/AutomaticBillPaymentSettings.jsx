import { useEffect, useState } from "react";
import api from "../services/api";

const path = "/billing/razorpay/settings";

export default function AutomaticBillPaymentSettings() {
  const [setting, setSetting] = useState(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [checking, setChecking] = useState(false);
  const [connection, setConnection] = useState(null);

  useEffect(() => {
    const controller = new AbortController();
    api.get(path, { signal: controller.signal }).then(({ data }) => setSetting(data.data)).catch(() => {
      if (!controller.signal.aborted) setError("Unable to load Automatic Bill Payment settings.");
    });
    return () => controller.abort();
  }, []);

  async function change() {
    const enabled = !setting.requestedEnabled;
    if (!window.confirm(`${enabled ? "Enable" : "Disable"} Automatic Bill Payment?`)) return;
    setSaving(true);
    setError("");
    try {
      const { data } = await api.put(path, { enabled });
      setSetting(data.data);
    } catch (reason) {
      setError(reason.response?.data?.message || "Unable to update Automatic Bill Payment.");
    } finally {
      setSaving(false);
    }
  }

  async function checkConnection() {
    setChecking(true);
    setError("");
    setConnection(null);
    try {
      const { data } = await api.get("/billing/razorpay/connection");
      setConnection(data.data);
    } catch (reason) {
      setError(reason.response?.data?.message || "Unable to verify the Razorpay connection.");
    } finally {
      setChecking(false);
    }
  }

  return <section className="space-y-2 rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-labelledby="bill-payment-title">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 id="bill-payment-title" className="font-semibold text-slate-800">Automatic Bill Payment</h2>
        {setting && !setting.ready && <p className="text-sm text-slate-500">Razorpay and WhatsApp verification are pending.</p>}
      </div>
      {setting && <div className="flex items-center gap-2">
        <button type="button" role="switch" aria-label="Automatic Bill Payment" aria-checked={setting.enabled} onClick={change}
          disabled={saving || (!setting.ready && !setting.requestedEnabled)} className="settings-switch">
          <span className="settings-switch-track" aria-hidden="true"><span className="settings-switch-thumb" /></span>
        </button>
        <span className="text-xs font-bold" role="status">{setting.enabled ? "ON" : "OFF"}</span>
      </div>}
    </div>
    {setting && <dl className="grid gap-2 text-sm text-slate-600 sm:grid-cols-2">
      <div><dt>Payment Links</dt><dd>{setting.providerVerified ? "Verified" : "Pending"}</dd></div>
      <div><dt>Bill webhook</dt><dd>{setting.webhookVerified ? "Verified" : "Pending"}</dd></div>
      <div><dt>WhatsApp template</dt><dd>{setting.templateApproved ? "Approved" : "Pending approval"}</dd></div>
      <div><dt>WhatsApp delivery</dt><dd>{setting.deliveryVerified ? "Verified" : "Pending"}</dd></div>
    </dl>}
    <div className="space-y-1 text-sm">
      <button type="button" disabled={checking} onClick={checkConnection} className="rounded-lg border border-slate-300 px-3 py-1.5 font-semibold disabled:opacity-60">
        {checking ? "Checking connection…" : "Check Razorpay connection"}
      </button>
      {connection && <p role="status">PHP IPv4 {connection.outboundIPv4}. {connection.authenticated ? "Razorpay authentication verified." : "The configured allowlist address does not match."}</p>}
    </div>
    {!!setting?.history.length && <details className="text-sm text-slate-700"><summary>Change history</summary>
      <ul className="space-y-1">{setting.history.map(change => <li key={change._id}>
        {change.enabled ? "Enabled" : "Disabled"} by {change.changedBy} on {new Date(change.changedAt).toLocaleString("en-IN", { timeZone: "Asia/Kolkata" })} IST
      </li>)}</ul>
    </details>}
    {!!setting?.exceptions.length && <details className="text-sm text-slate-700"><summary>Payment exceptions</summary>
      <ul className="space-y-1">{setting.exceptions.map(item => <li className="break-words" key={item._id}>
        {item.paymentId} · {item.event || "Bill balance changed"} · {item.status.replaceAll("_", " ")}
      </li>)}</ul>
    </details>}
    {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
  </section>;
}
