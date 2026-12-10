import { useCallback, useEffect, useMemo, useState } from "react";
import { Activity, CalendarDays, Download, Eye, Monitor, RefreshCw, Search, ShieldCheck, Smartphone, Users } from "lucide-react";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { exportVisitorLogs, getVisitorDashboard, getVisitorLogs } from "../services/visitorAnalyticsService";
import "./visitor-analytics.css";

const cards = [
  ["todayVisits", "Today's visits", Eye], ["todayUnique", "Unique visitors", Users], ["active", "Recently active", Activity],
  ["yesterday", "Yesterday", CalendarDays], ["week", "Last 7 days", CalendarDays], ["month", "Last 30 days", CalendarDays],
  ["new", "New visitors", Users], ["returning", "Returning", RefreshCw], ["guest", "Guests", Monitor], ["customers", "Customers", ShieldCheck],
  ["mobile", "Mobile", Smartphone], ["tablet", "Tablet", Smartphone], ["desktop", "Desktop", Monitor],
];
const duration = (seconds = 0) => `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
const ist = (value) => value ? new Date(value).toLocaleString("en-IN", { timeZone: "Asia/Kolkata", dateStyle: "medium", timeStyle: "short" }) : "—";

export default function VisitorAnalytics() {
  const [dashboard, setDashboard] = useState(null);const [logs, setLogs] = useState([]);const [meta, setMeta] = useState({ page: 1, totalPages: 1, total: 0 });const [filters, setFilters] = useState({ search: "", device: "", browser: "", customer: "", path: "", kind: "", active: "", from: "", to: "", sort: "lastActivity", direction: "desc", page: 1 });const [loading, setLoading] = useState(true);const [error, setError] = useState("");
  const params = useMemo(() => ({ ...filters, search: undefined }), [filters]);
  const load = useCallback(async () => { setLoading(true);setError("");try { const [summary, list] = await Promise.all([getVisitorDashboard({ from: filters.from, to: filters.to }), getVisitorLogs(params)]);setDashboard(summary);setLogs(list.data || []);setMeta({ page: list.page, totalPages: list.totalPages, total: list.total }); } catch (e) { setError(e.response?.data?.message || "Visitor analytics could not be loaded."); } finally { setLoading(false); } }, [filters.from, filters.to, params]);
  useEffect(() => { load(); }, [load]);
  const visible = logs.filter((row) => !filters.search || Object.values(row).some((value) => String(value ?? "").toLowerCase().includes(filters.search.toLowerCase())));
  const update = (key, value) => setFilters((current) => ({ ...current, [key]: value, page: key === "page" ? value : 1 }));
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState("");
  const download = async () => {
    setExporting(true);
    setExportError("");
    try {
      const response = await exportVisitorLogs(params);
      const url = URL.createObjectURL(response.data);
      const link = document.createElement("a");
      link.href = url;
      link.download = "visitor-logs.csv";
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (error) {
      setExportError(error.response?.status === 403
        ? "Your account does not have permission to export visitor logs."
        : "Visitor logs could not be exported. Try again.");
    } finally {
      setExporting(false);
    }
  };
  return <div className="visitor-analytics mx-auto min-w-0 max-w-[1600px] space-y-6">
    <header className="visitor-analytics__header">
      <div>
        <p className="text-xs font-bold uppercase tracking-[.16em]">Admin analytics</p>
        <h1>Visitor Logs &amp; Analytics</h1>
        <p className="max-w-2xl text-sm leading-relaxed">Privacy-aware traffic insights in Indian Standard Time. IP addresses are masked unless your administrator ID has explicit export authorization.</p>
      </div>
      <div className="visitor-analytics__actions">
        <button type="button" onClick={load}><RefreshCw size={17} aria-hidden="true"/>Refresh</button>
        <button type="button" className="visitor-analytics__export" disabled={!dashboard?.fullIpAuthorized || exporting} onClick={download}><Download size={17} aria-hidden="true"/>{exporting ? "Exporting…" : "Export CSV"}</button>
      </div>
    </header>
    {dashboard?.enabled === false && <p className="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-700">Visitor tracking is off. Previous activity remains available.</p>}
    {error && <div className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{error}</div>}
    {exportError && <p role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{exportError}</p>}
    <section className="visitor-analytics__metrics">{cards.map(([key,label,Icon])=><article key={key} className="min-w-0 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4"><div className="flex flex-wrap items-center justify-between gap-2"><span className="rounded-xl bg-blue-50 p-2 text-blue-700"><Icon size={18} aria-hidden="true"/></span><strong className="min-w-0 break-all text-xl text-slate-900 sm:text-2xl">{dashboard?.metrics?.[key] ?? "—"}</strong></div><p className="mt-3 text-xs font-semibold text-slate-600">{label}</p></article>)}</section>
    <article className="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600">Estimated average session duration: <strong className="text-slate-900">{duration(dashboard?.metrics?.averageDurationSeconds || 0)}</strong></article>
    <section className="visitor-analytics__charts"><Chart title="Daily traffic" data={dashboard?.daily || []} dataKey="day"/><Chart title="Browser distribution" data={dashboard?.browsers || []} dataKey="label"/><Chart title="Device distribution" data={dashboard?.devices || []} dataKey="label"/></section>
    <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm"><div className="border-b border-slate-200 p-5"><div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"><label className="relative"><Search className="absolute left-3 top-3.5 text-slate-400" size={17}/><input value={filters.search} onChange={(e)=>update("search",e.target.value)} placeholder="Search visible logs" className="w-full pl-10"/></label><input value={filters.path} onChange={(e)=>update("path",e.target.value)} placeholder="Visited page"/><input value={filters.browser} onChange={(e)=>update("browser",e.target.value)} placeholder="Browser (exact)"/><input value={filters.customer} onChange={(e)=>update("customer",e.target.value)} placeholder="Customer ID (exact)"/><select value={filters.device} onChange={(e)=>update("device",e.target.value)}><option value="">All devices</option><option>Mobile</option><option>Tablet</option><option>Desktop</option></select><select value={filters.kind} onChange={(e)=>update("kind",e.target.value)}><option value="">Guest &amp; customer</option><option value="guest">Guest</option><option value="customer">Customer</option></select><select value={filters.active} onChange={(e)=>update("active",e.target.value)}><option value="">Any activity</option><option value="true">Active now</option><option value="false">Inactive</option></select><select value={`${filters.sort}:${filters.direction}`} onChange={(e)=>{const [sort,direction]=e.target.value.split(":");setFilters((current)=>({...current,sort,direction,page:1}));}}><option value="lastActivity:desc">Newest activity</option><option value="lastActivity:asc">Oldest activity</option><option value="firstVisit:desc">Newest visitor</option><option value="device:asc">Device A–Z</option></select><input type="date" value={filters.from} onChange={(e)=>update("from",e.target.value)}/><input type="date" value={filters.to} onChange={(e)=>update("to",e.target.value)}/></div></div>
      {loading ? <div className="p-12 text-center text-sm text-slate-500">Loading actual recorded visits…</div> : !visible.length ? <div className="p-12 text-center"><Smartphone className="mx-auto text-slate-300" size={36}/><p className="mt-3 font-semibold text-slate-700">No recorded visits match these filters</p></div> : <div className="overflow-x-auto"><table className="w-full min-w-[1150px]"><thead><tr><th>Last activity (IST)</th><th>Visitor</th><th>IP</th><th>Device</th><th>Browser / OS</th><th>Entry → Last page</th><th>Duration</th><th>Status</th></tr></thead><tbody>{visible.map((row)=><tr key={row.visitId}><td>{ist(row.lastActivity)}</td><td><strong>{row.customerName || "Guest visitor"}</strong><br/><small className="text-slate-400">{row.customerId || row.visitId.slice(0,12)}</small></td><td className="font-mono text-xs">{row.ip}</td><td>{row.device}<br/><small>{row.viewport}</small></td><td>{row.browser}<br/><small>{row.os}</small></td><td><span className="block max-w-[260px] truncate">{row.entryPage} → {row.lastPage}</span></td><td>{duration(row.durationSeconds)}</td><td><span className={`rounded-full px-2.5 py-1 text-xs font-bold ${row.active?"bg-emerald-50 text-emerald-700":"bg-slate-100 text-slate-500"}`}>{row.active?"Active":"Inactive"}</span></td></tr>)}</tbody></table></div>}
      <footer className="flex items-center justify-between border-t border-slate-200 p-4 text-sm text-slate-500"><span>{meta.total} sessions</span><div className="flex items-center gap-2"><button type="button" disabled={meta.page<=1} onClick={()=>update("page",meta.page-1)} className="rounded-lg border px-3 py-2">Previous</button><span>{meta.page} / {Math.max(1,meta.totalPages)}</span><button type="button" disabled={meta.page>=meta.totalPages} onClick={()=>update("page",meta.page+1)} className="rounded-lg border px-3 py-2">Next</button></div></footer>
    </section>
  </div>;
}
function Chart({ title, data, dataKey }) { return <article className="min-w-0 rounded-3xl border border-slate-200 bg-white p-3 shadow-sm sm:p-5"><h2 className="font-bold text-slate-900">{title}</h2><div className="mt-4 h-60 min-w-0"><ResponsiveContainer width="100%" height="100%" minWidth={0}><BarChart data={data}><CartesianGrid strokeDasharray="3 3" vertical={false}/><XAxis dataKey={dataKey} minTickGap={12} tick={{fontSize:10}}/><YAxis width={42} allowDecimals={false} tick={{fontSize:10}}/><Tooltip/><Bar dataKey="value" fill="#2457db" radius={[7,7,0,0]}/></BarChart></ResponsiveContainer></div></article>; }
