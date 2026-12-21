import { Fragment, useEffect, useState, useRef } from "react";
import { ArrowDownToLine, Banknote, CircleCheck, Landmark, ReceiptText, RefreshCw } from "lucide-react";
import api from "../services/api";
import "./online-payments.css";

const initial = { range: "month", basis: "payment", purpose: "", method: "", status: "", refundStatus: "", search: "", from: "", to: "" };
const ranges = { today: "Today", yesterday: "Yesterday", week: "This week", month: "Current month", previous_month: "Previous month", year: "Current year", all: "All time", custom: "Custom range" };
const methods = { upi: "UPI", card: "Card", netbanking: "Net banking", wallet: "Wallet", emi: "EMI", paylater: "Pay later" };
const statuses = { captured: "Captured", authorized: "Authorized", pending: "Pending", failed: "Failed", disputed: "Disputed", settled: "Provider settled", pending_settlement: "Pending settlement", review_required: "Requires review" };
const refundStatuses = { none: "No refunds recorded", pending: "Pending", processed: "Processed", failed: "Failed", mixed: "Mixed", verification_pending: "Verification pending" };
const purposes = { wallet: "Wallet recharge", bill: "Bill payment", website:"Website orders" };
const money = new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR" });
const date = new Intl.DateTimeFormat("en-IN", { timeZone: "Asia/Kolkata", dateStyle: "medium", timeStyle: "short" });
const rupees = paise => paise == null ? null : paise / 100;
const amount = paise => paise == null ? "Unavailable" : money.format(rupees(paise));
const when = seconds => seconds == null ? "Unavailable" : date.format(seconds * 1000);
const label = value => value ? String(value).replaceAll("_", " ").replace(/^./, letter => letter.toUpperCase()) : "Unavailable";
const field = "w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900";
const button = "rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-900 hover:bg-blue-50 disabled:opacity-50";
const metrics = [
  ["Total online collection", "grossPaise"], ["Wallet recharge", "walletPaise"], ["Bill payments", "billPaise"], ["Website orders","websitePaise"],
  ["Successful payments", "successful"], ["Pending payments", "pending"], ["Failed payments", "failed"],
  ["Gateway fees before GST", "feeExcludingTaxPaise", "taxUnknown"], ["GST on fees", "taxPaise", "taxUnknown"],
  ["Gateway fees including GST", "feePaise", "feeUnknown"], ["Payment-reported refunds", "refundedPaise"],
  ["Expected net proceeds", "expectedNetPaise", "feeUnknown"], ["Razorpay settlement contribution", "providerSettlementPaise"],
  ["Bank receipts verified", "bankVerifiedPaise"], ["Expected pending settlement", "pendingSettlementPaise", "pendingSettlementUnknown"],
  ["Requires reconciliation", "reviewRequired"], ["Dispute history", "disputed"],
];

function Select({ name, value, options, onChange, placeholder }) {
  return <label className="min-w-0 text-xs font-semibold text-slate-700">{name}
    <select className={field} value={value} onChange={event => onChange(event.target.value)}>
      {placeholder && <option value="">{placeholder}</option>}
      {Object.entries(options).map(([key, title]) => <option key={key} value={key}>{title}</option>)}
    </select>
  </label>;
}

function PaymentDetails({ type, data }) {
  return <section className="grid gap-3 text-sm sm:grid-cols-2">
    {Object.entries(data).filter(([key]) => !["websiteSale","failureNotification", "refunds", "refundStates", ...(type === "transaction" ? ["status"] : [])].includes(key)).map(([key, value]) => <div key={key} className="min-w-0 rounded-lg bg-slate-50 p-3">
      <p className="text-xs font-medium text-slate-600">{label(key.replace(/([a-z])([A-Z])/g, "$1 $2").replace(/Paise$/, "").trim())}</p>
      <p className="mt-1 break-words font-semibold text-slate-900">{
        key.endsWith("Paise") ? amount(value) : Array.isArray(value) ? value.length
          : typeof value === "boolean" ? (value ? "Yes" : "No")
          : value == null ? "Unavailable" : /Date$|At$/.test(key) && typeof value === "number" ? when(value) : String(value)
      }</p>
    </div>)}
    {data.websiteSale&&<div className="rounded-xl bg-emerald-50 p-3 sm:col-span-2">
      Food {amount(data.websiteSale.subtotalPaise)} · Delivery {amount(data.websiteSale.feePaise)} · Coupon {amount(data.websiteSale.promotion?.discount||0)} · Rewards {amount(data.websiteSale.promotion?.redeemed||0)}
    </div>}
    {data.refunds?.length > 0 && <div className="sm:col-span-2">
      <h3 className="font-semibold text-slate-900">Verified refunds</h3>
      <ul className="mt-2 space-y-2">{data.refunds.map(refund => <li key={refund.id} className="break-words rounded-lg bg-slate-50 p-3">
        {refund.id} · {label(refund.status)} · {amount(refund.amountPaise)} · {when(refund.createdAt)} · Refund bank reference {refund.bankReferenceMasked || "unavailable"}
      </li>)}</ul>
    </div>}
    {data.failureNotification && <section className="sm:col-span-2 rounded-xl border border-slate-200 p-4">
      <h3 className="font-semibold text-slate-900">Wallet failure WhatsApp notification</h3>
      <dl className="mt-2 grid gap-2 sm:grid-cols-2">
        {Object.entries(data.failureNotification).map(([key,value]) => <div key={key} className="min-w-0">
          <dt className="text-xs text-slate-600">{label(key.replace(/([a-z])([A-Z])/g, "$1 $2"))}</dt>
          <dd className="break-words text-sm">{value ?? "Unavailable"}</dd>
        </div>)}
      </dl>
    </section>}
    {type === "transaction" && data.events?.length > 0 && <div className="sm:col-span-2">
      <h3 className="font-semibold text-slate-900">Provider events</h3>
      <ul className="mt-2 space-y-2">{data.events.map(event => <li key={event.id}
        className="rounded-lg bg-slate-50 p-3">{when(event.createdAt)} · {label(event.type)} · {label(event.status)} · {event.id} · {amount(event.amountPaise)}</li>)}</ul>
    </div>}
    {(data.entries || data.settlements)?.length > 0 && <div className="sm:col-span-2">
      <h3 className="font-semibold text-slate-900">Razorpay settlement entries</h3>
      <ul className="mt-2 space-y-2">{(data.entries || data.settlements).map(entry => <li key={entry._id}
        className="break-words rounded-lg bg-slate-50 p-3">{when(entry.settledAt)} · {entry.settlementId} · {entry.paymentId}
        {" · "}{label(entry.kind)} · {amount(entry.creditPaise - entry.debitPaise)}</li>)}</ul>
    </div>}
  </section>;
}

function StatusBadge({ value }) {
  const tone = ["captured", "provider_settled", "allocated"].includes(value) ? "bg-emerald-50 text-emerald-800"
    : ["failed", "review_required", "disputed"].includes(value) ? "bg-rose-50 text-rose-800"
      : ["pending", "authorized", "created"].includes(value) ? "bg-amber-50 text-amber-900" : "bg-slate-100 text-slate-700";
  return <span className={"inline-block rounded-full px-2.5 py-1 text-xs font-semibold " + tone}>{label(value)}</span>;
}

function saveDownload(data, name, mime) {
  const url = URL.createObjectURL(new Blob([data], { type: mime }));
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = name;
  anchor.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function sheets(report, filters, excel = false) {
  const reportTime = seconds => !excel || seconds == null ? when(seconds) : new Date((seconds + 19800) * 1000);
  return {
    Summary: [["OM TIFFIN SERVICE", "Razorpay " + label(filters.view)], ["Date basis", label(report.basis)],
      ["From (IST)", reportTime(report.from)], ["Through (IST)", reportTime(report.to - 1)], ["Generated (IST)", reportTime(Date.now() / 1000)], ["Last successful sync (IST)", reportTime(report.lastSync)],
      ...Object.entries(filters).filter(([key, value]) => value && !["basis", "view", "page"].includes(key)).map(([key, value]) => [label(key), value]),
      ...metrics.map(([title, key, unknown]) => [key.endsWith("Paise") ? title + " (INR)" : title, key.endsWith("Paise") ? rupees(report.summary[key]) : report.summary[key],
        unknown ? report.summary[unknown] + " unavailable" : ""])],
    Transactions: [["Date (IST)", "Customer", "Customer ID", "Purpose", "Reference", "Bill", "Attempted (INR)", "Captured (INR)", "Fees excl GST (INR)", "GST (INR)", "Fee incl GST (INR)",
      "Payment-reported refunds (INR)", "Processed refunds (INR)", "Expected net (INR)", "Method", "Payment status", "Refund status", "Allocation", "Provider settlement", "Payment ID", "Order ID", "Link ID", "Masked reference", "Failure reason","Food INR","Delivery INR","Coupon INR","Rewards INR"],
    ...report.transactions.map(row => [reportTime(row.paymentDate), row.customerName, row.customer, purposes[row.purpose], row.reference,
      row.billNumber, rupees(row.amountPaise), rupees(row.capturedPaise ?? (row.captured ? row.amountPaise : 0)), rupees(row.feeExcludingTaxPaise), rupees(row.taxPaise), rupees(row.feePaise),
      rupees(row.refundedPaise), rupees(row.processedRefundPaise), rupees(row.expectedNetPaise), row.method, row.paymentStatus ?? row.status, row.refundStatus, row.allocation, row.settlementStatus,
      row.paymentId, row.orderId, row.linkId, row.referenceMasked, row.providerErrorReason,...(row.websiteSale?[row.websiteSale.subtotalPaise,row.websiteSale.feePaise,row.websiteSale.promotion?.discount||0,row.websiteSale.promotion?.redeemed||0].map(rupees):["","","",""])])],
    Refunds: [["Refund ID", "Payment ID", "Refund status", "Amount (INR)", "Created (IST)", "Refund reference", "Checked (IST)"],
      ...report.transactions.flatMap(row => (row.refunds ?? []).map(refund => [refund.id, row.paymentId, refund.status,
        rupees(refund.amountPaise), reportTime(refund.createdAt), refund.bankReferenceMasked, reportTime(row.refundsCheckedAt)]))],
    Settlements: [["Date (IST)", "Settlement ID", "UTR", "Payments", "Gross (INR)", "Known fees incl GST (INR)", "Known GST (INR)",
      "Payments without fee data", "Payments without GST data", "Refunds (INR)", "Adjustments (INR)", "OM Tiffin contribution (INR)", "Bank verification", "Settlement status"],
    ...report.settlements.map(row => [reportTime(row.settledAt), row.id, row.utr, row.transactionCount, rupees(row.grossPaise),
        rupees(row.feesPaise), rupees(row.taxPaise), row.missingFees, row.missingTax, rupees(row.refundPaise),
      rupees(row.adjustmentsPaise), rupees(row.contributionPaise), label(row.reconciliationStatus), label(row.status)])],
    "Settlement payments": [["Settlement ID", "Related payment ID"], ...report.settlements.flatMap(row => (row.paymentIds ?? []).map(id => [row.id, id]))],
  };
}

function PaymentTable({ rows, settlement, open, page, pageSize }) {
  const columns = settlement ? ["Date", "Settlement", "Payments", "Gross", "Refunds", "Contribution", "Bank verification", "Details"]
    : ["No.", "Payment date", "Customer", "Purpose / reference", "Attempted / captured", "Fee incl. GST", "GST", "Expected net", "Payment / refund status", "Settlement", "Payment ID", "Details"];
  if (!rows.length) return <p className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-600">No matching {settlement ? "settlements" : "transactions"}.</p>;
  return <div className="rounded-xl border border-slate-200 bg-white">
    <table className="block w-full text-left text-sm 2xl:table 2xl:table-fixed">
      <thead className="hidden bg-slate-50 text-xs text-slate-600 2xl:table-header-group"><tr>
        {columns.map(column => <th key={column} className="px-2 py-3 font-semibold">{column}</th>)}
      </tr></thead>
      <tbody className="block divide-y divide-slate-200 2xl:table-row-group">
        {rows.map((row, index) => {
          const details = <button className={button} onClick={() => open(row.id)} aria-label={"View details for " + (row.paymentId || row.id)}>View</button>;
          const values = settlement
            ? [when(row.settledAt), row.id, row.transactionCount, amount(row.grossPaise), amount(row.refundPaise),
              amount(row.contributionPaise), <StatusBadge key="health" value={row.reconciliationStatus} />, details]
            : [(page - 1) * pageSize + index + 1, when(row.paymentDate), row.customerName || row.customer,
              purposes[row.purpose] + " · " + (row.billNumber || row.reference),
              <Fragment key="amount"><strong>{amount(row.amountPaise)}</strong><small className="block text-slate-600">{amount(row.capturedPaise ?? (row.captured ? row.amountPaise : 0))} captured</small></Fragment>,
              amount(row.feePaise), amount(row.taxPaise), amount(row.expectedNetPaise),
              <Fragment key="method"><StatusBadge value={row.paymentStatus ?? row.status} /><small className="mt-1 block">{label(row.method)}</small>
                {row.refundStatus && row.refundStatus !== "none" && <small className="mt-1 block">Refund: {label(row.refundStatus)}</small>}</Fragment>,
              <StatusBadge key="settlement" value={row.settlementStatus} />, row.paymentId, details];
          return <tr key={row.id} className="grid grid-cols-2 gap-2 p-3 odd:bg-slate-50/50 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6 2xl:table-row 2xl:p-0">
            {values.map((value, column) => <td key={columns[column]} className="min-w-0 break-words px-2 py-1 align-top 2xl:py-3">
              <span className="mb-1 block text-xs text-slate-500 2xl:hidden">{columns[column]}</span>{value}
            </td>)}
          </tr>;
        })}
      </tbody>
    </table>
  </div>;
}

function RefundReconciliation() {
  const [paymentId, setPaymentId] = useState("");
  const [refundId, setRefundId] = useState("");
  const [result, setResult] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  async function lookup(event) {
    event.preventDefault();
    if (busy) return;
    setBusy(true); setResult(null); setError("");
    try {
      const { data } = await api.get("/online-payments/refund-reconciliation", { params: { paymentId: paymentId.trim(), refundId: refundId.trim() }, timeout: 25000 });
      setResult(data.data);
    } catch (exception) {
      setError(exception.response?.data?.message || "Unable to verify this refund.");
    } finally { setBusy(false); }
  }
  return <details className="rounded-xl border border-slate-200 bg-white p-4">
    <summary className="cursor-pointer font-semibold text-blue-950">Merchant refund reconciliation</summary>
    <p className="mt-2 text-sm text-slate-600">Check an exact Live payment and refund pair. The result is separate from transaction reports.</p>
    <form onSubmit={lookup} className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto]">
      <label className="min-w-0 text-xs font-semibold">Payment ID<input className={field} required maxLength={90} value={paymentId} onChange={e => setPaymentId(e.target.value)} /></label>
      <label className="min-w-0 text-xs font-semibold">Refund ID<input className={field} required maxLength={90} value={refundId} onChange={e => setRefundId(e.target.value)} /></label>
      <button className={button + " self-end"} disabled={busy}>{busy ? "Checking…" : "Verify refund"}</button>
    </form>
    {error && <p className="mt-2 text-sm text-red-700" role="alert">{error}</p>}
    {result && <div role="status" className="mt-3 break-words rounded-lg bg-slate-50 p-3 text-sm">
      <p className="font-semibold">{result.scope === "verified_order" ? "Verified OM Tiffin order" : "Unmatched merchant refund"}</p>
      <p>{result.paymentId} · Payment {label(result.paymentStatus)} · Capture {result.captured ? "verified" : "unconfirmed"}</p>
      <p>{result.id} · Refund {label(result.status)} · {amount(result.amountPaise)}</p>
      <p>Refund bank reference {result.bankReferenceMasked || "unavailable"} · Bank credit unverified</p>
    </div>}
  </details>;
}

export default function OnlinePayments() {
  const [draft, setDraft] = useState(initial);
  const [filters, setFilters] = useState(initial);
  const [tab, setTab] = useState("transactions");
  const [page, setPage] = useState(1);
  const [refresh, setRefresh] = useState(0);
  const syncing = useRef(false);
  const [reading, setReading] = useState(true);
  const [report, setReport] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [notice, setNotice] = useState("");
  const [detailId, setDetailId] = useState(null);
  const [detail, setDetail] = useState(null);
  const [detailError, setDetailError] = useState("");
  const [detailRetry, setDetailRetry] = useState(0);
  const settlement = tab === "settlements";
  const params = { ...filters, ...(settlement ? { basis: "settlement" } : {}), page, view: tab };

  useEffect(() => {
    const abort = new AbortController();
    setReading(true);
    api.get("/online-payments", { timeout: 12000, params: { ...filters, ...(settlement ? { basis: "settlement" } : {}), page }, signal: abort.signal })
      .then(({ data }) => {
        if (abort.signal.aborted) return;
        const next = data?.data;
        if (!metrics.every(([,key,unknown]) => (Number.isSafeInteger(next?.summary?.[key])
          || (key === "bankVerifiedPaise" && next?.summary?.[key] === null)) && (!unknown || Number.isSafeInteger(next?.summary?.[unknown]))) || !Array.isArray(next.transactions)
          || !Array.isArray(next.settlements) || next.page !== page || !Number.isInteger(next.total)
          || !Number.isInteger(next.settlementTotal) || !Number.isInteger(next.pageSize) || next.pageSize < 1)
          throw new Error("Incomplete report");
        setReport(next); setError("");
      })
      .catch(exception => { if (!abort.signal.aborted) setError(exception.response?.data?.message || "Unable to load online payments."); })
      .finally(() => { if (!abort.signal.aborted) setReading(false); });
    return () => abort.abort();
  }, [filters, page, refresh, settlement]);

  useEffect(() => {
    if (!detailId) return;
    const abort = new AbortController();
    api.get("/online-payments/" + tab + "/" + encodeURIComponent(detailId), { signal: abort.signal, timeout: 15000 })
      .then(({ data }) => {
        if (!data?.data?.id) throw new Error("The server did not return details.");
        if (!abort.signal.aborted) setDetail(data.data);
      })
      .catch(exception => { if (!abort.signal.aborted) setDetailError(exception.response?.data?.message || "Unable to load details."); });
    return () => abort.abort();
  }, [detailId, tab, detailRetry]);

  function update(name, value) {
    setDraft(current => ({ ...current, [name]: value }));
  }

  function apply(event) {
    event.preventDefault();
    if (JSON.stringify(filters) !== JSON.stringify(draft)) setReport(null);
    setError("");
    setPage(1);
    setFilters({ ...draft });
  }

  function switchTab(value) {
    if (value === tab) return;
    setReport(null);
    setError("");
    setPage(1);
    setDetailId(null);
    setTab(value);
  }

  async function sync() {
    if (syncing.current) return;
    syncing.current = true;
    setBusy("sync");
    setNotice("");
    try {
      const { data } = await api.post("/online-payments/sync", {}, {timeout: 90000});
      const result = data.data;
      setNotice(result.paymentsChecked + " payments checked. " + (result.refundsChecked ?? 0) + " refunds verified. " + result.matchedEntries + " settlement entries matched."
        + (result.providerErrors || result.refundErrors ? " Some Razorpay reads could not be verified." : ""));
      setError("");
      setRefresh(value => value + 1);
    } catch (exception) {
      setNotice(exception.response?.data?.message || "Synchronization could not be completed.");
    } finally { syncing.current = false; setBusy(""); }
  }

  async function exportReport(type) {
    setBusy(type);
    setNotice("");
    try {
      const filename = "OM-Tiffin-Razorpay-" + label(tab);
      if (type === "PDF") {
        const { data } = await api.get("/online-payments/pdf", { params, responseType: "blob" });
        saveDownload(data, filename + ".pdf", "application/pdf");
        return;
      }
      const { data } = await api.get("/online-payments/export", { params });
      const {financeCsv, financeXlsx} = await import("../services/financeExport");
      const allTables = sheets(data.data, params, type === "Excel");
      const tables = { Summary: allTables.Summary, [label(tab)]: allTables[label(tab)] };
      if (settlement) tables["Settlement payments"] = allTables["Settlement payments"];
      else tables.Refunds = allTables.Refunds;
      if (type === "Excel") saveDownload(financeXlsx(tables, { formatReport: true }), filename + ".xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
      else saveDownload(financeCsv(tables), filename + ".csv", "text/csv;charset=utf-8");
    } catch (exception) {
      setNotice(exception.response?.data?.message || "Export failed. Try a shorter date range.");
    } finally { setBusy(""); }
  }

  const chart = report ? [
    { label:"Website orders",amount:rupees(report.summary.websitePaise) },
    { label: "Wallet", amount: rupees(report.summary.walletPaise) },
    { label: "Bill payments", amount: rupees(report.summary.billPaise) },
    { label: "Settled contribution", amount: rupees(report.summary.providerSettlementPaise) },
  ] : [];
  const total = settlement ? report?.settlementTotal : report?.total;

  return <section className="online-payments mx-auto grid w-full min-w-0 max-w-screen-2xl grid-cols-[minmax(0,1fr)] gap-5 p-3 sm:p-6" aria-labelledby="online-payments-title">
    <header className="online-payments-hero flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-blue-950 p-5 text-white sm:p-6">
      <div><h1 id="online-payments-title" className="text-2xl font-bold">Online Payments</h1>
        <p className="mt-1 text-sm text-blue-100">OM Tiffin Service Razorpay collections and settlements</p></div>
      <button type="button" className={button} disabled={reading || !!busy} onClick={()=>setRefresh(v=>v+1)}>Refresh report</button>
      <button type="button" className={button} disabled={!!busy || reading} onClick={sync}>
        <RefreshCw size={16} className="mr-2 inline" />{busy === "sync" ? "Syncing…" : "Sync now"}
      </button>
    </header>
    <nav className="flex flex-wrap gap-2" aria-label="Online payment views">
      {["transactions", "settlements"].map(value => <button key={value} type="button" onClick={() => switchTab(value)}
        aria-pressed={value === tab} className={value === tab ? "rounded-lg bg-blue-800 px-4 py-2 text-sm font-semibold text-white" : button}>{label(value)}</button>)}
    </nav>
    <RefundReconciliation />
    <form onSubmit={apply} className="grid gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4">
      <Select name="Date range" value={draft.range} options={ranges} onChange={value => update("range", value)} />
      {!settlement && <Select name="Date basis" value={draft.basis} options={{ payment: "Payment date", settlement: "Settlement date" }} onChange={value => update("basis", value)} />}
      <Select name="Purpose" value={draft.purpose} options={purposes} onChange={value => update("purpose", value)} placeholder="All purposes" />
      <Select name="Payment method" value={draft.method} options={methods} onChange={value => update("method", value)} placeholder="All methods" />
      <Select name="Payment or settlement status" value={draft.status} options={statuses} onChange={value => update("status", value)} placeholder="All statuses" />
      <Select name="Refund status" value={draft.refundStatus} options={refundStatuses} onChange={value => update("refundStatus", value)} placeholder="All refund statuses" />
      {draft.range === "custom" && ["from", "to"].map(name => <label key={name} className="text-xs font-semibold text-slate-700">{label(name)}
        <input className={field} type="date" value={draft[name]} required onChange={event => update(name, event.target.value)} />
      </label>)}
      <label className="min-w-0 text-xs font-semibold text-slate-700 sm:col-span-2">Search
        <input className={field} maxLength={120} value={draft.search} placeholder="Customer, mobile, bill, payment ID, or settlement UTR" onChange={event => update("search", event.target.value)} />
      </label>
      <button type="submit" className="self-end rounded-lg bg-blue-800 px-3 py-2 text-sm font-semibold text-white">Apply filters</button>
    </form>
    {notice && <p role="status" className="rounded-lg bg-blue-50 p-3 text-sm text-blue-950">{notice}</p>}
    {error && <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">
      <span>{error} {report && "Showing the last verified page. It may be stale."}</span><button type="button" className={button} onClick={() => { setError(""); setRefresh(value => value + 1); }}>Retry report</button>
    </div>}
    {!report && !error && <p role="status" className="text-sm text-slate-600">Loading online payments…</p>}
    {report && <>
      <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
        <p>{when(report.from)} – {when(report.to - 1)} IST · {label(report.basis)} dates
          {report.lastSync ? " · Last successful sync " + when(report.lastSync) : " · No successful sync recorded"}{reading && " · Refreshing…"}</p>
        <div className="flex flex-wrap gap-2">
          {["PDF", "Excel", "CSV"].map(type => <button key={type} type="button" className={button} disabled={!!busy}
            onClick={() => exportReport(type)}><ArrowDownToLine size={14} className="mr-1 inline" />{type}</button>)}
        </div>
      </div>
      {(report.syncStatus?.providerErrors>0 || report.syncStatus?.refundErrors>0 || (report.lastSync && Date.now()/1000-report.lastSync>86400)) && <p role="status">Provider data may be stale. Check the last sync before reconciling.</p>}
      {report.syncStatus?.settlementsAvailable === false && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Razorpay settlement reconciliation was unavailable during the latest sync.</p>}
      <section className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4" aria-label="Online payment totals">
        {metrics.map(([title, key, unknown], index) => {
          const MetricIcon = index < 3 ? Banknote : index < 6 ? CircleCheck : index < 11 ? ReceiptText : Landmark;
          return <article key={key} className="min-h-28 min-w-0 rounded-xl border border-slate-200 bg-white p-3">
          <MetricIcon size={17} className="mb-2 text-blue-800" aria-hidden="true" />
          <h2 className="text-xs font-semibold text-slate-600">{title}</h2>
          <p className="mt-1 break-words text-lg font-bold text-slate-950">{key.endsWith("Paise") ?
            (unknown && report.summary[unknown] > 0 && report.summary[key] === 0 ? "Unavailable" : amount(report.summary[key])) : report.summary[key]}</p>
          {!!(unknown && report.summary[unknown]) && <p className="mt-1 text-xs text-amber-800">{report.summary[unknown]} payments missing data</p>}
        </article>; })}
      </section>
      {chart.some(row => row.amount !== 0) && <section className="min-w-0 rounded-xl border border-slate-200 bg-white p-4" aria-label="Collection and settlement amounts">
        <h2 className="text-sm font-semibold text-blue-950">Collections and Razorpay settlement contribution</h2>
        {chart.map(row=><div key={row.label} className="mt-3">
          <div className="flex flex-wrap justify-between gap-2 text-sm"><span>{row.label}</span><b>{row.amount == null ? "Unavailable" : money.format(row.amount)}</b></div>
          <div className="mt-1 h-2 rounded bg-slate-100"><div className={"h-full rounded "+(row.amount<0?"bg-red-600":"bg-blue-800")}
            style={{width:100*Math.abs(row.amount)/Math.max(1,...chart.map(item=>Math.abs(item.amount)))+"%"}} /></div>
        </div>)}
      </section>}
      <PaymentTable rows={report[tab]} settlement={settlement} page={report.page} pageSize={report.pageSize}
        open={id => { setDetail(null); setDetailError(""); setDetailId(id); }} />
      {total > 0 && <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <p>{total} {tab} · Page {report.page} of {Math.ceil(total / report.pageSize)}</p>
        <div className="flex gap-2"><button className={button} disabled={reading || report.page <= 1} onClick={() => { setError(""); setPage(report.page - 1); }}>Previous</button>
          <button className={button} disabled={reading || report.page * report.pageSize >= total} onClick={() => { setError(""); setPage(report.page + 1); }}>Next</button></div>
      </div>}
    </>}
    {detailId && <section className="rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="online-payment-detail">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 id="online-payment-detail" className="font-semibold text-blue-950">{settlement ? "Settlement details" : "Transaction details"}</h2>
        <button className={button} onClick={() => setDetailId(null)}>Close details</button>
      </div>
      {detail ? <PaymentDetails type={settlement ? "settlement" : "transaction"} data={detail} />
        : <div role={detailError ? "alert" : "status"} className="flex flex-wrap items-center gap-3">
          <p>{detailError || "Loading details…"}</p>
          {detailError && <button className={button} onClick={() => { setDetailError(""); setDetailRetry(value => value + 1); }}>Retry details</button>}
        </div>}
    </section>}
  </section>;
}
