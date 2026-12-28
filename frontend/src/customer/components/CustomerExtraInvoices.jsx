import { useEffect, useState } from "react";
import api from "../../services/customerModificationService";
import { openPdf } from "../../components/ExtraInvoices";

const rupees = paise => "₹" + (paise / 100).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** Hidden until the customer has an extras invoice. */
export default function CustomerExtraInvoices() {
  const [rows, setRows] = useState([]);
  const [error, setError] = useState("");
  useEffect(() => {
    const controller = new AbortController();
    api.get("/customer-portal/extra-invoices", { signal: controller.signal }).then(response => setRows(Array.isArray(response.data?.data) ? response.data.data : []))
      .catch(() => { if (!controller.signal.aborted) setError("Unable to load your extras invoices."); });
    return () => controller.abort();
  }, []);
  async function pdf(row, receipt) {
    setError("");
    try { await openPdf(api, `/customer-portal/extra-invoices/${row._id}/pdf`, receipt); } catch { setError("Unable to open the PDF. Please try again."); }
  }
  if (!rows.length && !error) return null;
  return <section aria-label="Extras invoices" className="min-w-0 space-y-3 rounded-3xl border border-slate-200 bg-white p-5 text-sm text-slate-600 shadow-sm [overflow-wrap:anywhere]">
    <h4 className="text-lg font-bold text-slate-900">Extras Invoices</h4>
    <p>Approved extras are invoiced separately from your regular meal bill.</p>
    {error && <p role="alert" className="text-red-800">{error}</p>}
    {rows.map(row => <article key={row._id} className="space-y-2 rounded-2xl bg-slate-50 p-4">
      <div className="flex flex-wrap justify-between gap-2"><strong className="text-slate-900">{row.invoice}</strong><strong className="text-slate-900">{row.paymentStatus}</strong></div>
      {row.items.map((item, index) => <div key={index} className="flex justify-between gap-2"><span>{item.day.split("-").reverse().join("/")} &middot; {item.meal} &middot; {item.name} &times; {item.quantity}</span><span className="shrink-0 whitespace-nowrap">{rupees(item.linePaise)}</span></div>)}
      <p className="font-bold text-slate-900">Total {rupees(row.total)} &middot; Received {rupees(row.received)} &middot; Due {rupees(row.due)}</p>
      <div className="flex flex-wrap gap-2">{[["Invoice PDF"], ...row.payments.map(payment => ["Receipt " + rupees(payment.paise), payment.receipt])].map(([label, receipt]) =>
        <button key={label + receipt} type="button" className="min-h-11 rounded-lg border border-slate-300 bg-white px-3 font-semibold text-slate-800" onClick={() => pdf(row, receipt)}>{label}</button>)}</div>
    </article>)}
  </section>;
}
