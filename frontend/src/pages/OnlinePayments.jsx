import { useEffect, useState } from "react";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { ArrowDownToLine, RefreshCw } from "lucide-react";
import api from "../services/api";
import { financeCsv, financeXlsx } from "../services/financeExport";

const initial = { range: "month", basis: "payment", purpose: "", method: "", status: "", search: "", from: "", to: "" };
const ranges = { today: "Today", yesterday: "Yesterday", week: "This week", month: "Current month", previous_month: "Previous month", year: "Current year", all: "All time", custom: "Custom range" };
const methods = { upi: "UPI", card: "Card", netbanking: "Net banking", wallet: "Wallet", emi: "EMI", paylater: "Pay later" };
const statuses = { captured: "Captured", authorized: "Authorized", pending: "Pending", failed: "Failed", refunded: "Refunded", partially_refunded: "Partially refunded", disputed: "Disputed", settled: "Provider settled", pending_settlement: "Pending settlement", review_required: "Requires review" };
const purposes = { wallet: "Wallet recharge", bill: "Bill payment" };
const money = new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR" });
const date = new Intl.DateTimeFormat("en-IN", { timeZone: "Asia/Kolkata", dateStyle: "medium", timeStyle: "short" });
const rupees = paise => paise == null ? null : paise / 100;
const amount = paise => paise == null ? "Unavailable" : money.format(rupees(paise));
const when = seconds => seconds == null ? "Unavailable" : date.format(seconds * 1000);
const label = value => value ? String(value).replaceAll("_", " ").replace(/^./, letter => letter.toUpperCase()) : "Unavailable";
const field = "w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900";
const button = "rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-blue-900 hover:bg-blue-50 disabled:opacity-50";
const metrics = [
  ["Total online collection", "grossPaise"], ["Wallet recharge", "walletPaise"], ["Bill payments", "billPaise"],
  ["Successful payments", "successful"], ["Pending payments", "pending"], ["Failed payments", "failed"],
  ["Gateway fees before GST", "feeExcludingTaxPaise", "taxUnknown"], ["GST on fees", "taxPaise", "taxUnknown"],
  ["Gateway fees including GST", "feePaise", "feeUnknown"], ["Refunds", "refundedPaise"],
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
    {Object.entries(data).map(([key, value]) => <div key={key} className="min-w-0 rounded-lg bg-slate-50 p-3">
      <p className="text-xs font-medium text-slate-600">{label(key.replace(/([a-z])([A-Z])/g, "$1 $2").replace(/Paise$/, "").trim())}</p>
      <p className="mt-1 break-words font-semibold text-slate-900">{
        key.endsWith("Paise") ? amount(value) : Array.isArray(value) ? value.length
          : typeof value === "boolean" ? (value ? "Yes" : "No")
          : value == null ? "Unavailable" : /Date$|At$/.test(key) && typeof value === "number" ? when(value) : String(value)
      }</p>
    </div>)}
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

function saveDownload(data, name, mime) {
  const url = URL.createObjectURL(new Blob([data], { type: mime }));
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = name;
  anchor.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function sheets(report, filters) {
  return {
    Summary: [["OM TIFFIN SERVICE", "Online Payments"], ["Date basis", label(report.basis)],
      ["From (IST)", when(report.from)], ["Through (IST)", when(report.to - 1)], ["Generated (IST)", when(Date.now() / 1000)],
      ...Object.entries(filters).filter(([, value]) => value).map(([key, value]) => [label(key), value]),
      ...metrics.map(([title, key, unknown]) => [title, key.endsWith("Paise") ? rupees(report.summary[key]) : report.summary[key],
        unknown ? report.summary[unknown] + " unavailable" : ""])],
    Transactions: [["Date (IST)", "Customer", "Customer ID", "Purpose", "Reference", "Bill", "Gross (INR)", "Fees excl GST", "GST", "Fee incl GST",
      "Refunds", "Expected net", "Method", "Status", "Allocation", "Provider settlement", "Payment ID", "Order ID", "Link ID"],
    ...report.transactions.map(row => [when(row.paymentDate), row.customerName, row.customer, purposes[row.purpose], row.reference,
      row.billNumber, rupees(row.amountPaise), rupees(row.feeExcludingTaxPaise), rupees(row.taxPaise), rupees(row.feePaise),
      rupees(row.refundedPaise), rupees(row.expectedNetPaise), row.method, row.status, row.allocation, row.settlementStatus,
      row.paymentId, row.orderId, row.linkId])],
    Settlements: [["Date (IST)", "Settlement ID", "UTR", "Payments", "Gross (INR)", "Known fees incl GST", "Known GST",
      "Payments without fee data", "Payments without GST data", "Refunds", "Adjustments", "OM Tiffin contribution", "Bank verification"],
      ...report.settlements.map(row => [when(row.settledAt), row.id, row.utr, row.transactionCount, rupees(row.grossPaise),
        rupees(row.feesPaise), rupees(row.taxPaise), row.missingFees, row.missingTax, rupees(row.refundPaise),
        rupees(row.adjustmentsPaise), rupees(row.contributionPaise), label(row.reconciliationStatus)])],
  };
}

function PaymentTable({ rows, settlement, open, page, pageSize }) {
  const columns = settlement ? ["Date", "Settlement", "Payments", "Gross", "Refunds", "Contribution", "Bank verification", "Details"]
    : ["No.", "Payment date", "Customer", "Purpose / reference", "Gross", "Fee incl. GST", "GST", "Expected net", "Method / status", "Settlement", "Payment ID", "Details"];
  if (!rows.length) return <p className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-600">No matching {settlement ? "settlements" : "transactions"}.</p>;
  return <div className="rounded-xl border border-slate-200 bg-white">
    <table className="block w-full text-left text-sm xl:table">
      <thead className="hidden bg-slate-50 text-xs text-slate-600 xl:table-header-group"><tr>
        {columns.map(column => <th key={column} className="px-2 py-3 font-semibold">{column}</th>)}
      </tr></thead>
      <tbody className="block divide-y divide-slate-200 xl:table-row-group">
        {rows.map((row, index) => {
          const details = <button className={button} onClick={() => open(row.id)}>View</button>;
          const values = settlement
            ? [when(row.settledAt), row.id, row.transactionCount, amount(row.grossPaise), amount(row.refundPaise),
              amount(row.contributionPaise), label(row.reconciliationStatus), details]
            : [(page - 1) * pageSize + index + 1, when(row.paymentDate), row.customerName || row.customer,
              purposes[row.purpose] + " · " + (row.billNumber || row.reference), amount(row.amountPaise), amount(row.feePaise),
              amount(row.taxPaise), amount(row.expectedNetPaise), [label(row.method), label(row.status)].join(" · "),
              label(row.settlementStatus), row.paymentId, details];
          return <tr key={row.id} className="grid grid-cols-2 gap-2 p-3 sm:grid-cols-3 xl:table-row xl:p-0">
            {values.map((value, column) => <td key={columns[column]} className="min-w-0 break-words px-2 py-1 align-top xl:py-3">
              <span className="mb-1 block text-xs text-slate-500 xl:hidden">{columns[column]}</span>{value}
            </td>)}
          </tr>;
        })}
      </tbody>
    </table>
  </div>;
}

export default function OnlinePayments() {
  const [draft, setDraft] = useState(initial);
  const [filters, setFilters] = useState(initial);
  const [tab, setTab] = useState("transactions");
  const [page, setPage] = useState(1);
  const [refresh, setRefresh] = useState(0);
  const [report, setReport] = useState(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [notice, setNotice] = useState("");
  const [detailId, setDetailId] = useState(null);
  const [detail, setDetail] = useState(null);
  const [detailError, setDetailError] = useState("");
  const settlement = tab === "settlements";
  const params = { ...filters, ...(settlement ? { basis: "settlement" } : {}), page };

  useEffect(() => {
    const abort = new AbortController();
    api.get("/online-payments", { params: { ...filters, ...(settlement ? { basis: "settlement" } : {}), page }, signal: abort.signal })
      .then(({ data }) => { if (!abort.signal.aborted) setReport(data.data); })
      .catch(exception => { if (!abort.signal.aborted) setError(exception.response?.data?.message || "Unable to load online payments."); });
    return () => abort.abort();
  }, [filters, page, refresh, settlement]);

  useEffect(() => {
    if (!detailId) return;
    const abort = new AbortController();
    api.get("/online-payments/" + tab + "/" + encodeURIComponent(detailId), { signal: abort.signal })
      .then(({ data }) => { if (!abort.signal.aborted) setDetail(data.data); })
      .catch(exception => { if (!abort.signal.aborted) setDetailError(exception.response?.data?.message || "Unable to load details."); });
    return () => abort.abort();
  }, [detailId, tab]);

  function update(name, value) {
    setDraft(current => ({ ...current, [name]: value }));
  }

  function apply(event) {
    event.preventDefault();
    setReport(null);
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
    setBusy("sync");
    setNotice("");
    try {
      const { data } = await api.post("/online-payments/sync");
      const result = data.data;
      setNotice(result.paymentsChecked + " payments checked. " + result.matchedEntries + " settlement entries matched."
        + (result.providerErrors ? " Some Razorpay reads could not be verified." : ""));
      setError("");
      setRefresh(value => value + 1);
    } catch (exception) {
      setNotice(exception.response?.data?.message || "Synchronization could not be completed.");
    } finally { setBusy(""); }
  }

  async function exportReport(type) {
    setBusy(type);
    setNotice("");
    try {
      if (type === "PDF") {
        const { data } = await api.get("/online-payments/pdf", { params, responseType: "blob" });
        saveDownload(data, "OM-Tiffin-Online-Payments.pdf", "application/pdf");
        return;
      }
      const { data } = await api.get("/online-payments/export", { params });
      const tables = sheets(data.data, params);
      if (type === "Excel") saveDownload(financeXlsx(tables), "OM-Tiffin-Online-Payments.xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
      else saveDownload(financeCsv(tables), "OM-Tiffin-Online-Payments.csv", "text/csv;charset=utf-8");
    } catch (exception) {
      setNotice(exception.response?.data?.message || "Export failed. Try a shorter date range.");
    } finally { setBusy(""); }
  }

  const chart = report ? [
    { label: "Wallet", amount: rupees(report.summary.walletPaise) },
    { label: "Bill payments", amount: rupees(report.summary.billPaise) },
    { label: "Settled contribution", amount: rupees(report.summary.providerSettlementPaise) },
  ] : [];
  const total = settlement ? report?.settlementTotal : report?.total;

  return <section className="mx-auto grid w-full max-w-screen-2xl gap-5 p-3 sm:p-6" aria-labelledby="online-payments-title">
    <header className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-blue-950 p-5 text-white">
      <div><h1 id="online-payments-title" className="text-2xl font-bold">Online Payments</h1>
        <p className="mt-1 text-sm text-blue-100">OM Tiffin Service Razorpay collections and settlements</p></div>
      <button type="button" className={button} disabled={!!busy} onClick={sync}>
        <RefreshCw size={16} className="mr-2 inline" />{busy === "sync" ? "Syncing…" : "Sync now"}
      </button>
    </header>
    <nav className="flex flex-wrap gap-2" aria-label="Online payment views">
      {["transactions", "settlements"].map(value => <button key={value} type="button" onClick={() => switchTab(value)}
        aria-pressed={value === tab} className={value === tab ? "rounded-lg bg-blue-800 px-4 py-2 text-sm font-semibold text-white" : button}>{label(value)}</button>)}
    </nav>
    <form onSubmit={apply} className="grid gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4">
      <Select name="Date range" value={draft.range} options={ranges} onChange={value => update("range", value)} />
      {!settlement && <Select name="Date basis" value={draft.basis} options={{ payment: "Payment date", settlement: "Settlement date" }} onChange={value => update("basis", value)} />}
      <Select name="Purpose" value={draft.purpose} options={purposes} onChange={value => update("purpose", value)} placeholder="All purposes" />
      <Select name="Payment method" value={draft.method} options={methods} onChange={value => update("method", value)} placeholder="All methods" />
      <Select name="Payment or settlement status" value={draft.status} options={statuses} onChange={value => update("status", value)} placeholder="All statuses" />
      {draft.range === "custom" && ["from", "to"].map(name => <label key={name} className="text-xs font-semibold text-slate-700">{label(name)}
        <input className={field} type="date" value={draft[name]} required onChange={event => update(name, event.target.value)} />
      </label>)}
      <label className="min-w-0 text-xs font-semibold text-slate-700 sm:col-span-2">Search
        <input className={field} maxLength={120} value={draft.search} placeholder="Customer, mobile, bill, payment ID, or settlement UTR" onChange={event => update("search", event.target.value)} />
      </label>
      <button type="submit" className="self-end rounded-lg bg-blue-800 px-3 py-2 text-sm font-semibold text-white">Apply filters</button>
    </form>
    {notice && <p role="status" className="rounded-lg bg-blue-50 p-3 text-sm text-blue-950">{notice}</p>}
    {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-900">{error}</p>}
    {!report && !error && <p role="status" className="text-sm text-slate-600">Loading online payments…</p>}
    {report && <>
      <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
        <p>{when(report.from)} – {when(report.to - 1)} IST · {label(report.basis)} dates
          {report.lastSync && " · Last sync " + when(report.lastSync)}</p>
        <div className="flex flex-wrap gap-2">
          {["PDF", "Excel", "CSV"].map(type => <button key={type} type="button" className={button} disabled={!!busy}
            onClick={() => exportReport(type)}><ArrowDownToLine size={14} className="mr-1 inline" />{type}</button>)}
        </div>
      </div>
      {report.syncStatus?.settlementsAvailable === false && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Razorpay settlement reconciliation was unavailable during the latest sync.</p>}
      <section className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4" aria-label="Online payment totals">
        {metrics.map(([title, key, unknown]) => <article key={key} className="min-w-0 rounded-xl border border-slate-200 bg-white p-3">
          <h2 className="text-xs font-semibold text-slate-600">{title}</h2>
          <p className="mt-1 break-words text-lg font-bold text-slate-950">{key.endsWith("Paise") ?
            (unknown && report.summary[unknown] > 0 && report.summary[key] === 0 ? "Unavailable" : amount(report.summary[key])) : report.summary[key]}</p>
          {!!(unknown && report.summary[unknown]) && <p className="mt-1 text-xs text-amber-800">{report.summary[unknown]} payments missing data</p>}
        </article>)}
      </section>
      {chart.some(row => row.amount !== 0) && <section className="min-w-0 rounded-xl border border-slate-200 bg-white p-4" aria-label="Collection and settlement amounts">
        <h2 className="text-sm font-semibold text-blue-950">Collections and Razorpay settlement contribution</h2>
        <div className="mt-3 h-52"><ResponsiveContainer width="100%" height="100%">
          <BarChart data={chart} margin={{ left: 8 }}><CartesianGrid vertical={false} strokeDasharray="3 3" />
            <XAxis dataKey="label" tick={{ fontSize: 11 }} interval={0} /><YAxis tick={{ fontSize: 11 }} />
            <Tooltip formatter={value => [money.format(value), "Amount"]} /><Bar dataKey="amount" fill="#1e40af" radius={[5, 5, 0, 0]} />
          </BarChart>
        </ResponsiveContainer></div>
      </section>}
      <PaymentTable rows={report[tab]} settlement={settlement} page={page} pageSize={report.pageSize}
        open={id => { setDetail(null); setDetailError(""); setDetailId(id); }} />
      {total > 0 && <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <p>{total} {tab} · Page {page} of {Math.ceil(total / report.pageSize)}</p>
        <div className="flex gap-2"><button className={button} disabled={page <= 1} onClick={() => { setError(""); setPage(page - 1); }}>Previous</button>
          <button className={button} disabled={page * report.pageSize >= total} onClick={() => { setError(""); setPage(page + 1); }}>Next</button></div>
      </div>}
    </>}
    {detailId && <section className="rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="online-payment-detail">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 id="online-payment-detail" className="font-semibold text-blue-950">{settlement ? "Settlement details" : "Transaction details"}</h2>
        <button className={button} onClick={() => setDetailId(null)}>Close details</button>
      </div>
      {detail ? <PaymentDetails type={settlement ? "settlement" : "transaction"} data={detail} />
        : <p role={detailError ? "alert" : "status"}>{detailError || "Loading details…"}</p>}
    </section>}
  </section>;
}
