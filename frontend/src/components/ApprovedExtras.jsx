import { useEffect, useState } from "react";
import api from "../services/customerModificationAdminService";

const rupees = paise => "₹" + (paise / 100).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const input = "rounded-lg border border-slate-300 bg-white p-2";

function InvoiceState({ row, onSaved }) {
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const next = row.billing === "closed";
  async function approve(event) {
    event.preventDefault();
    if (busy || reason.trim().length < 5) return;
    setBusy(true);
    setError("");
    try {
      await api.post(`/approved-extras/${row._id}/${next ? "next-invoice" : "invoice"}`, { version: row.version, expectedPaise: next ? row.totalPaise : row.adjustment.toPaise, reason: reason.trim() });
      onSaved();
    } catch (err) {
      setError(err.response?.data?.message || "Unable to confirm the adjustment. Refresh before trying again.");
    } finally {
      setBusy(false);
    }
  }
  if (row.billing === "review") return <p className="rounded-lg bg-amber-50 p-3 text-amber-900"><strong>Needs review.</strong> Invoice {row.invoice} is closed and already charges an earlier quantity. Nothing is billed automatically, to avoid charging twice. An active wallet already uses the corrected amount.</p>;
  if (row.billing === "scheduled") return <p className="rounded-lg bg-slate-50 p-3"><strong>Approved for the next invoice.</strong> It will show as Previous Cycle Extra Adjustment on the next regular bill generated for a later cycle. Invoice {row.invoice} stays unchanged. Reason: {row.lateApproval.reason}</p>;
  if (!next && row.billing !== "adjustment") return <p className="text-xs">{row.billing === "waiting" ? "Will be added when this cycle's bill is first generated." : row.invoice ? `Matches invoice ${row.invoice}` : "Nothing to bill"}</p>;
  return <form onSubmit={approve} className="space-y-2 rounded-lg bg-amber-50 p-3 text-amber-900">
    {next ? <p><strong>Pending adjustment, not billed.</strong> Invoice {row.invoice} is paid, cancelled or carried forward and stays unchanged. Approving adds {rupees(row.totalPaise)} to the customer&apos;s next regular bill for a later cycle.</p> : <p><strong>Pending adjustment.</strong> Invoice {row.invoice} ({row.adjustment.status}) was finalized without this change. Approving changes its total from {rupees(row.adjustment.fromPaise)} to {rupees(row.adjustment.toPaise)}.</p>}
    {error && <p role="alert" className="text-red-800">{error}</p>}
    <div className="flex flex-wrap gap-2">
      <input className={input + " min-w-0 flex-1 basis-48"} aria-label="Adjustment reason" placeholder="Reason (at least 5 characters)" maxLength={300} required disabled={busy} value={reason} onChange={event => setReason(event.target.value)} />
      <button disabled={busy || reason.trim().length < 5} className="min-h-11 rounded-lg bg-amber-800 px-4 font-semibold text-white disabled:opacity-60">{busy ? "Saving..." : next ? "Approve for next invoice" : "Approve invoice adjustment"}</button>
    </div>
  </form>;
}

function ExtraRow({ row, showDay, onSaved }) {
  const [draft, setDraft] = useState(null);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const valid = draft && Object.values(draft).every(value => /^\d{1,7}$/.test(value) && Number(value) <= 1000000) && reason.trim().length >= 5;
  async function save(event) {
    event.preventDefault();
    if (busy || !valid) return;
    setBusy(true);
    setError("");
    try {
      await api.put(`/approved-extras/${row._id}`, {
        version: row.version, reason: reason.trim(),
        quantities: Object.fromEntries(Object.entries(draft).map(([id, value]) => [id, Number(value)])),
      });
      setDraft(null);
      setReason("");
      onSaved();
    } catch (err) {
      setError(err.response?.data?.message || "Unable to confirm the correction. Refresh before trying again.");
    } finally {
      setBusy(false);
    }
  }
  return <li className="min-w-0 space-y-2 rounded-xl border border-slate-200 bg-white p-3">
    <div className="flex flex-wrap items-start justify-between gap-2">
      <div className="min-w-0"><strong className="block text-slate-900">{row.customer.customerName || "Unknown customer"}</strong>
        {row.customer.barcode} &middot; {showDay && <>{row.day.split("-").reverse().join("/")} &middot; </>}{row.meal} &middot; TIF-{row._id.slice(-8).toUpperCase()}</div>
      <strong className="text-slate-900">{rupees(row.totalPaise)}</strong>
    </div>
    <form onSubmit={save} className="space-y-2">
      {row.lines.map(line => <div key={line._id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 p-2">
        <span className="min-w-0"><b>{line.kind === "tiffin" ? "Extra Tiffin" : "Extra Item"}</b>: {line.name} @ {rupees(line.ratePaise)}{line.unit && " / " + line.unit}
          {line.quantity !== line.approvedQuantity && <span className="block text-xs">Approved quantity {line.approvedQuantity}</span>}</span>
        {draft ? <input className={input + " w-24"} type="number" min="0" max="1000000" step="1" required disabled={busy} aria-label={`Quantity of ${line.name}`}
          value={draft[line._id]} onChange={event => setDraft({ ...draft, [line._id]: event.target.value })} />
          : <span>&times; {line.quantity} = <b>{rupees(line.ratePaise * line.quantity)}</b></span>}
      </div>)}
      {error && <p role="alert" className="text-red-800">{error}</p>}
      {draft ? <div className="flex flex-wrap gap-2">
        <input className={input + " min-w-0 flex-1 basis-48"} aria-label="Correction reason" placeholder="Reason (at least 5 characters)" maxLength={300} required disabled={busy} value={reason} onChange={event => setReason(event.target.value)} />
        <button type="button" disabled={busy} className="min-h-11 px-3" onClick={() => { setDraft(null); setError(""); }}>Cancel</button>
        <button disabled={busy || !valid} className="min-h-11 rounded-lg bg-blue-700 px-4 font-semibold text-white disabled:opacity-60">{busy ? "Saving..." : "Save correction"}</button>
      </div> : <button type="button" className="min-h-11 rounded-lg bg-blue-50 px-3 font-semibold text-blue-800" aria-label={`Correct extras for ${row.customer.customerName || "customer"}, ${row.meal}`}
        onClick={() => setDraft(Object.fromEntries(row.lines.map(line => [line._id, String(line.quantity)])))}>Correct quantity</button>}
    </form>
    <InvoiceState row={row} onSaved={onSaved} />
    {row.corrections.length > 0 && <p className="text-xs">Last correction: {row.corrections.at(-1).reason} ({rupees(row.corrections.at(-1).beforePaise)} to {rupees(row.corrections.at(-1).afterPaise)})</p>}
  </li>;
}

/** Extras posted from approved requests. Saved apart from regular meal entries. Give it a key per period. */
export default function ApprovedExtras({ date, month, year, cycle, hideEmpty = false }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    setError("");
    api.get("/approved-extras", { signal: controller.signal, params: date ? { date } : { month, year, cycle } })
      .then(response => setData(response.data.data))
      .catch(() => { if (!controller.signal.aborted) setError("Unable to load approved extras."); });
    return () => controller.abort();
  }, [date, month, year, cycle, reload]);
  if (hideEmpty && !error && !data?.rows.length) return null;
  return <section aria-label="Approved extras" className="mb-7 min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 [overflow-wrap:anywhere]">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="text-lg font-bold text-slate-900">Approved Extras</h2>
      <button type="button" className="min-h-11 rounded-lg border border-slate-200 px-3" onClick={() => setReload(value => value + 1)}>Refresh extras</button>
    </div>
    <p>Posted from approved requests. Regular quantities do not change. An active wallet is charged once on approval, and a correction changes it only by the difference. The first bill generated for this cycle includes them as separate lines. Later changes to a finalized invoice need approval here. Do not enter them again in Daily Entry.</p>
    {error && <p role="alert" className="text-red-800">{error}</p>}
    {!data && !error && <p role="status">Loading extras...</p>}
    {data && !data.enabled && <p className="rounded-lg bg-amber-50 p-3 text-amber-900">Automatic posting is off. Approvals record the decision only.</p>}
    {data && !data.rows.length && <p>No extras posted for this period.</p>}
    {data?.rows.length > 0 && <>
      <dl className="grid gap-2 sm:grid-cols-3">
        {[[`Extra Tiffins (${data.totals.tiffinQuantity})`, data.totals.tiffinPaise], ["Extra Items", data.totals.itemPaise], ["Extras total", data.totals.totalPaise]].map(([name, value]) =>
          <div key={name} className="rounded-lg bg-slate-50 p-3"><dt>{name}</dt><dd className="text-lg font-bold text-slate-900">{rupees(value)}</dd></div>)}
      </dl>
      <ul className="grid gap-3 xl:grid-cols-2">{data.rows.map(row => <ExtraRow key={row._id + row.version} row={row} showDay={!date} onSaved={() => setReload(value => value + 1)} />)}</ul>
    </>}
  </section>;
}
