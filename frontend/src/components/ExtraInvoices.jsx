import { useEffect, useState } from "react";
import api from "../services/customerModificationAdminService";
import { confirmAction } from "../services/notifications";
import { getBusinessDate } from "../utils/businessDate";

const rupees = paise => "₹" + (paise / 100).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const day = value => value.split("-").reverse().join("/");
const field = "block w-full min-w-0 rounded-lg border border-slate-300 bg-white p-2";
const plain = "min-h-11 rounded-lg border border-slate-300 px-3 font-semibold text-slate-800 disabled:opacity-60";
const primary = "min-h-11 rounded-lg bg-blue-700 px-4 font-semibold text-white disabled:opacity-60";
const tone = { Unpaid: "bg-red-100 text-red-800", "Partially Paid": "bg-amber-100 text-amber-900", "Fully Paid": "bg-green-100 text-green-900" };

export async function openPdf(client, path, receipt) {
  const response = await client.get(path, { params: receipt ? { receipt } : {}, responseType: "blob" });
  const url = URL.createObjectURL(response.data);
  const link = Object.assign(document.createElement("a"), { href: url, download: "OM-Tiffin-Extras-" + (receipt || "Invoice") + ".pdf" });
  link.click();
  setTimeout(() => URL.revokeObjectURL(url), 60000);
}

function InvoiceRow({ row, period, onSaved }) {
  const { invoice } = row;
  const name = row.customer.customerName || "Unknown customer";
  const [form, setForm] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  // Kept until the server answers, so retrying an unclear result cannot act twice.
  const [attempt, setAttempt] = useState(null);
  async function send(body) {
    const key = JSON.stringify(body);
    const request = attempt?.key === key ? attempt : { key, id: crypto.randomUUID() };
    setAttempt(request);
    setBusy(true);
    setError("");
    try {
      await api.post("/extra-invoices", { ...body, requestId: request.id });
      setForm(null);
      onSaved();
    } catch (err) {
      if (err.response) setAttempt(null);
      setError(err.response?.data?.message || "No confirmation received. Press the same button again; it will not be recorded twice.");
    } finally {
      setBusy(false);
    }
  }
  const change = (action, extra) => send({ action, id: invoice._id, revision: invoice.revision, ...extra });
  async function confirmed(message, run) {
    if (!busy && await confirmAction(message)) run();
  }
  async function pdf(receipt) {
    setError("");
    try { await openPdf(api, `/extra-invoices/${invoice._id}/pdf`, receipt); } catch { setError("Unable to open the PDF."); }
  }
  const bind = key => ({ value: form[key], onChange: event => setForm({ ...form, [key]: event.target.value }), disabled: busy, className: field });
  const items = invoice && !row.needsUpdate ? invoice.details.items : row.items;
  return <li className="min-w-0 space-y-3 rounded-xl border border-slate-200 bg-white p-3">
    <div className="flex flex-wrap items-start justify-between gap-2">
      <div className="min-w-0"><strong className="block text-slate-900">{name}</strong>{row.customer.barcode}{invoice && <> &middot; {invoice.invoice}</>}</div>
      <span className={"rounded-full px-3 py-1 text-xs font-bold " + (tone[invoice?.paymentStatus] || "bg-slate-100 text-slate-800")}>{invoice?.paymentStatus || "Not invoiced"}</span>
    </div>
    <details><summary className="cursor-pointer py-1">{items.length} {items.length === 1 ? "line" : "lines"}</summary>
      <ul className="mt-2 space-y-1">{items.map(item => <li key={item.source} className="flex justify-between gap-2 rounded-lg bg-slate-50 p-2">
        <span className="min-w-0">{day(item.day)} &middot; {item.meal} &middot; {item.kind}<span className="block text-slate-900">{item.name} &times; {item.quantity} {item.unit} @ {rupees(Math.round(item.rate * 100))}</span>
          {item.quantity !== item.approvedQuantity && <span className="block text-xs">Corrected from {item.approvedQuantity}</span>}</span><b className="shrink-0 whitespace-nowrap">{rupees(item.linePaise)}</b></li>)}</ul></details>
    <dl className="grid grid-cols-3 gap-2">{(invoice ? [["Invoiced", invoice.details.total], ["Received", invoice.received], ["Due", invoice.due]] : [["Approved", row.approvedPaise]]).map(([label, value]) =>
      <div key={label}><dt className="text-xs">{label}</dt><dd className="font-bold text-slate-900">{rupees(value)}</dd></div>)}</dl>
    {row.needsUpdate && <p className="rounded-lg bg-amber-50 p-2 text-amber-900">Approved extras are now {rupees(row.approvedPaise)}. Update the invoice to include the change.</p>}
    {error && <p role="alert" className="text-red-800">{error}</p>}
    {form ? <form className="space-y-3" onSubmit={event => { event.preventDefault(); confirmed(`Record ${rupees(Math.round(Number(form.amount) * 100))} received by ${form.method} from ${name}?`, () => change("payment", { payment: form })); }}>
      <div className="grid gap-3 sm:grid-cols-2">
        <label>Amount (INR)<input type="number" min="0.01" max={invoice.due / 100} step="0.01" required {...bind("amount")} /></label>
        <label>Method<select {...bind("method")}>{["Cash", "UPI", "Bank Transfer", "Card"].map(method => <option key={method}>{method}</option>)}</select></label>
        <label>Received on<input type="datetime-local" required {...bind("date")} /></label>
        <label>Reference<input maxLength={100} required={form.method !== "Cash"} {...bind("reference")} /></label>
      </div>
      <label className="flex items-center gap-2"><input type="checkbox" required checked={form.verified} disabled={busy} onChange={event => setForm({ ...form, verified: event.target.checked })} />I checked that this payment was received</label>
      <div className="flex flex-wrap gap-2"><button type="button" className={plain} disabled={busy} onClick={() => setForm(null)}>Close</button><button className={primary} disabled={busy}>{busy ? "Saving..." : "Save payment"}</button></div>
    </form> : <div className="flex flex-wrap gap-2">
      {!invoice && row.approvedPaise > 0 && <button className={primary} disabled={busy} onClick={() => confirmed(`Create an extras invoice of ${rupees(row.approvedPaise)} for ${name}?`, () => send({ action: "issue", customer: row.customer._id, ...period, expectedPaise: row.approvedPaise }))}>Create invoice</button>}
      {row.needsUpdate && row.approvedPaise > 0 && <button className={primary} disabled={busy} onClick={() => confirmed(`Change ${invoice.invoice} from ${rupees(invoice.details.total)} to ${rupees(row.approvedPaise)}?`, () => change("update", { expectedPaise: row.approvedPaise }))}>Update invoice</button>}
      {invoice?.due > 0 && <button className={plain} disabled={busy} onClick={() => setForm({ amount: String(invoice.due / 100), method: "Cash", date: getBusinessDate() + "T" + new Date().toLocaleTimeString("en-GB", { timeZone: "Asia/Kolkata", hour: "2-digit", minute: "2-digit" }), reference: "", verified: false })}>Record payment</button>}
      {invoice && <button className={plain} disabled={busy} onClick={() => pdf()}>Invoice PDF</button>}
      {invoice?.payments.map(payment => <button key={payment.receipt} className={plain} onClick={() => pdf(payment.receipt)}>Receipt {rupees(payment.paise)}</button>)}
      {invoice && !invoice.payments.length && <button className={plain} disabled={busy} onClick={() => { const reason = window.prompt("Reason for cancelling this unpaid invoice"); if (reason?.trim()) change("cancel", { reason }); }}>Cancel invoice</button>}
    </div>}
  </li>;
}

/** Extras invoices for one billing cycle. Give it a key per period. */
export default function ExtraInvoices({ month, year, cycle }) {
  const [rows, setRows] = useState(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    setError("");
    api.get("/extra-invoices", { signal: controller.signal, params: { month, year, cycle } }).then(response => setRows(response.data.data))
      .catch(() => { if (!controller.signal.aborted) setError("Unable to load extras invoices."); });
    return () => controller.abort();
  }, [month, year, cycle, reload]);
  return <section aria-label="Extras invoices" className="min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 [overflow-wrap:anywhere]">
    <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="text-lg font-bold text-slate-900">Extras Invoices</h2>
      <button type="button" className={plain} onClick={() => setReload(value => value + 1)}>Refresh invoices</button></div>
    <p>One invoice per customer for this cycle, covering extras up to today. Regular bills and wallet balances are not used.</p>
    {error && <p role="alert" className="text-red-800">{error}</p>}
    {!rows && !error && <p role="status">Loading invoices...</p>}
    {rows && !rows.length && <p>No approved extras to invoice in this cycle.</p>}
    {rows?.length > 0 && <ul className="grid gap-3 xl:grid-cols-2">{rows.map(row => <InvoiceRow key={row.customer._id + (row.invoice?.revision ?? "")} row={row} period={{ month, year, cycle }} onSaved={() => setReload(value => value + 1)} />)}</ul>}
  </section>;
}
