import { useEffect, useState } from "react";
import { getVisitorTrackingSettings, updateVisitorTrackingSettings } from "../services/visitorAnalyticsService";

const formatTime = new Intl.DateTimeFormat("en-IN", {
  dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Kolkata",
});

export default function VisitorTrackingSettings() {
  const [settings, setSettings] = useState(null);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  useEffect(() => {
    let current = true;
    getVisitorTrackingSettings().then((data) => {
      if (current) setSettings(data);
    }).catch(() => {
      if (current) setError("Unable to load visitor analytics settings.");
    });
    return () => { current = false; };
  }, []);

  async function toggleTracking() {
    const enabled = !settings.enabled;
    if (!window.confirm(`${enabled ? "Enable" : "Disable"} website visitor analytics?`)) return;
    setSaving(true);
    setMessage("");
    setError("");
    try {
      setSettings(await updateVisitorTrackingSettings(enabled));
      setMessage(`Visitor analytics is ${enabled ? "enabled" : "disabled"}.`);
    } catch (reason) {
      setError(reason.response?.data?.message || "Unable to update visitor analytics.");
    } finally {
      setSaving(false);
    }
  }

  const [latest] = settings?.history ?? [];
  return (
    <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-labelledby="visitor-settings-title">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 id="visitor-settings-title" className="font-semibold text-slate-800">Website Visitor Analytics</h2>
          {latest && <p className="text-sm text-slate-500">Updated {formatTime.format(new Date(latest.changedAt))} IST by {latest.admin}</p>}
        </div>
        {settings && <div className="flex items-center gap-2">
          <button type="button" onClick={toggleTracking} role="switch" aria-label="Website Visitor Analytics" aria-checked={settings.enabled} disabled={saving} className="settings-switch">
            <span className="settings-switch-track" aria-hidden="true"><span className="settings-switch-thumb" /></span>
          </button>
          <span className="text-xs font-bold">{settings.enabled ? "ON" : "OFF"}</span>
        </div>}
      </div>
      {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
      {message && <p role="status" className="text-sm text-green-700">{message}</p>}
      {latest && <details className="text-sm text-slate-700">
        <summary className="cursor-pointer">Change history</summary>
        <ul className="mt-2 space-y-1">
          {settings.history.map((change) => <li key={change._id}>
            {change.enabled ? "Enabled" : "Disabled"} on {formatTime.format(new Date(change.changedAt))} IST by {change.admin}
          </li>)}
        </ul>
      </details>}
    </section>
  );
}
