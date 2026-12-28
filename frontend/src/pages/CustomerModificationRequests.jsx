import ModificationProducts from "./ModificationProducts";
import ApprovedExtras from "../components/ApprovedExtras";
import { getBusinessDate } from "../utils/businessDate";
import useOverlayFocus from "../hooks/useOverlayFocus";
import { useCallback, useEffect, useState } from "react";
import useVisibleRefresh from "../hooks/useVisibleRefresh";
import {
  FaCheck,
  FaClock,
  FaRedo,
  FaTimes,
  FaUtensils,
} from "react-icons/fa";
import {
  getModificationRequests,
  updateModificationRequestStatus,
} from "../services/customerModificationAdminService";
const STATUS_META = {
  PENDING: {
    label: "Pending",
    className: "bg-amber-100 text-amber-800",
  },
  APPROVED: {
    label: "Approved",
    className: "bg-green-100 text-green-800",
  },
  REJECTED: {
    label: "Rejected",
    className: "bg-red-100 text-red-800",
  },
  COMPLETED: {
    label: "Completed",
    className: "bg-blue-100 text-blue-800",
  },
};
const REQUEST_TYPE_LABELS = {
  SKIP_TIFFIN: "Skip Tiffin",
  EXTRA_TIFFIN: "Extra Tiffin / Extra Item",
  MEAL_MODIFICATION: "Modify Meal",
  OTHER: "Other",
};
const MEAL_LABELS = {
  BREAKFAST: "Breakfast",
  LUNCH: "Lunch",
  DINNER: "Dinner",
  BOTH: "Lunch + Dinner",
  ALL: "All Meals",
};
const formatDate = (value) => {
  if (!value) return "-";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "-";
  return date.toLocaleDateString("en-IN", {
    timeZone: "Asia/Kolkata", day: "2-digit",
    month: "short",
    year: "numeric",
  });
};
const refCode = r => "TIF-" + r._id.slice(-8).toUpperCase();
const serviceDay = r => new Date(r.requestDate).toLocaleDateString("en-CA",{timeZone:"Asia/Kolkata"});
const submitted = r => r.createdAt ? new Date(r.createdAt).toLocaleString("en-IN",{dateStyle:"medium",timeStyle:"short",timeZone:"Asia/Kolkata"})+" IST" : "Time unavailable";
const thisCycle = () => { const [year,month,day]=getBusinessDate().split("-").map(Number); return {month,year,cycle:day<=15?"1":"2"}; };
const total = r => (r.items||[]).reduce((sum,i)=>sum+Math.round(i.price*100)*i.quantity,0)/100;
const plan = r => r.planAtRequest || (r.customer?.status==="Active" && ["Lunch","Dinner","Both","Breakfast"].includes(r.customer.mealType) ? r.customer.mealType : "Unavailable");
export default function CustomerModificationRequests() {
  const [view,setView]=useState("requests");
  const pricing=view!=="requests";
  const setPricing=on=>setView(on?"pricing":"requests");
  const [period,setPeriod]=useState(thisCycle);
  const [requests, setRequests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState("");
  const [statusFilter, setStatusFilter] = useState("ALL");
  const [selectedRequest, setSelectedRequest] = useState(null);
  const [remark, setRemark] = useState("");
  const [updating, setUpdating] = useState(false);
  const [accepted, setAccepted] = useState(false);
  const loadRequests = useCallback(async (showRefresh = false, background = false) => {
    try {
      if (background) {
        const response = await getModificationRequests();
        setRequests(Array.isArray(response?.data) ? response.data : []);
        return;
      }
      if (showRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setError("");
      const response = await getModificationRequests();
      setRequests(Array.isArray(response?.data) ? response.data : []);
    } catch (err) {
      if (background) return;
      console.error("Failed to load modification requests:", err);
      setError(
        err?.response?.data?.message ||
          "Unable to load tiffin modification requests."
      );
    } finally {
      if (!background) {
        setLoading(false);
        setRefreshing(false);
      }
    }
  }, []);
  useEffect(() => {
    loadRequests();
  }, [loadRequests]);
  useVisibleRefresh(() => loadRequests(false, true), 30000, { immediate: false, enabled: !pricing && !loading && !refreshing && !updating });
  const handleStatusUpdate = async (status) => {
    if (!selectedRequest?._id) return;
    try {
      setUpdating(true);
      setError("");
      await updateModificationRequestStatus(
        selectedRequest._id,
        status,
        remark.trim(),
        status === "APPROVED" && selectedRequest.rateReview && accepted ? selectedRequest.pricing.totalPaise : undefined
      );
      setSelectedRequest(null);
      setRemark("");
      await loadRequests(true);
    } catch (err) {
      console.error("Failed to update modification request:", err);
      // The rate moved while this was open. Reopening from the fresh list shows the comparison.
      if (err?.response?.data?.code === "RATE_REVIEW_REQUIRED") { setSelectedRequest(null); await loadRequests(true); }
      setError(
        err?.response?.data?.message ||
          "Unable to update the modification request."
      );
    } finally {
      setUpdating(false);
    }
  };
  const [history,setHistory]=useState(false);
  const [filters,setFilters]=useState({});
  const [limit,setLimit]=useState(20);
  const dialog=useOverlayFocus(!!selectedRequest,()=>{if(!updating)setSelectedRequest(null)});
  const field=key=>({value:filters[key]||"",onChange:e=>{setFilters({...filters,[key]:e.target.value});setLimit(20)}});
  const filteredRequests=requests.filter(r=>
    (!history||r.status!=="PENDING")&&(statusFilter==="ALL"||r.status===statusFilter)&&
    (!filters.day||serviceDay(r)===filters.day)&&(!filters.type||r.requestType===filters.type)&&
    (!filters.meal||[filters.meal,"ALL"].includes(r.meal)||(r.meal==="BOTH"&&filters.meal!=="BREAKFAST"))&&
    (!filters.search||[r.customer?.customerName,r.customer?.barcode,r._id,refCode(r)].join(" ").toLowerCase().includes(filters.search.trim().toLowerCase()))
  );
  const counts = {
    ALL: requests.length,
    PENDING: requests.filter((request) => request.status === "PENDING").length,
    APPROVED: requests.filter((request) => request.status === "APPROVED")
      .length,
    REJECTED: requests.filter((request) => request.status === "REJECTED")
      .length,
    COMPLETED: requests.filter((request) => request.status === "COMPLETED")
      .length,
  };
  return (
    <div className="modification-workspace min-w-0 space-y-4 [overflow-wrap:anywhere]">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
          <div className="flex items-center gap-3">
            <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-100 text-blue-700">
              <FaUtensils />
            </div>
            <div>
              <h1 className="text-2xl font-bold text-slate-800">
                Tiffin Modifications
              </h1>
              <p className="text-sm text-slate-500">
                Manage customer tiffin modification requests
              </p>
            </div>
          </div>
        </div>
        <button
          type="button"
          onClick={() => loadRequests(true)}
          disabled={refreshing} hidden={pricing}
          className="inline-flex [&[hidden]]:hidden items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 font-semibold text-white shadow-sm transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          <FaRedo className={refreshing ? "animate-spin" : ""} />
          {refreshing ? "Refreshing..." : "Refresh"}
        </button>
      </div>
      {error && (
        <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}
      <nav aria-label="Modification views" className="grid grid-cols-2 gap-1 sm:flex sm:gap-2">
        {["Requests","Request History"].map((name,i)=><button key={name} aria-pressed={!pricing&&history===!!i}
          className="min-h-11 rounded-lg border border-slate-200 bg-white px-1 text-xs sm:px-3 sm:text-sm font-semibold aria-pressed:bg-blue-700 aria-pressed:text-white"
          onClick={()=>{setPricing(false);setHistory(!!i);setStatusFilter("ALL");setLimit(20)}}>{name}</button>)}
        <button className="order-1 min-h-11 rounded-lg border border-slate-200 bg-white px-1 text-xs sm:px-3 sm:text-sm font-semibold aria-pressed:bg-blue-700 aria-pressed:text-white" aria-pressed={view==="pricing"} onClick={()=>setPricing(true)}>Items &amp; Pricing</button>
        <button className="order-1 min-h-11 rounded-lg border border-slate-200 bg-white px-1 text-xs sm:px-3 sm:text-sm font-semibold aria-pressed:bg-blue-700 aria-pressed:text-white" aria-pressed={view==="extras"} onClick={()=>setView("extras")}>Approved Extras</button>
      </nav>
      {view==="extras"?<>
        <div className="flex flex-wrap gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm font-medium [&_input]:block [&_input]:rounded-lg [&_input]:border [&_input]:border-slate-300 [&_input]:p-2 [&_select]:block [&_select]:rounded-lg [&_select]:border [&_select]:border-slate-300 [&_select]:p-2">
          <label>Service month<input type="month" required value={period.year+"-"+String(period.month).padStart(2,"0")} onChange={e=>{const [year,month]=e.target.value.split("-").map(Number);if(year>=2000&&month)setPeriod({...period,year,month})}}/></label>
          <label>Billing cycle<select value={period.cycle} onChange={e=>setPeriod({...period,cycle:e.target.value})}><option value="1">1 to 15</option><option value="2">16 to month end</option></select></label>
        </div>
        <ApprovedExtras key={Object.values(period).join("-")} {...period}/>
      </>:pricing?<ModificationProducts/>:<>
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
        {Object.entries(counts).map(([key,value])=><button key={key} aria-pressed={statusFilter===key&&!history}
          className="first:col-span-2 sm:first:col-span-1 rounded-xl border border-slate-200 bg-white px-3 py-2 text-left text-sm text-slate-600 aria-pressed:border-blue-500 aria-pressed:bg-blue-50"
          onClick={()=>{setHistory(false);setStatusFilter(key);setLimit(20)}}>
          {STATUS_META[key]?.label||"All requests"}<strong className="block text-xl text-slate-900">{value}</strong></button>)}
      </div>
      <section className="grid gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm font-medium sm:grid-cols-2 xl:grid-cols-4 [&_input]:w-full [&_select]:w-full [&_input]:min-w-0 [&_select]:min-w-0 [&_input]:rounded-lg [&_select]:rounded-lg [&_input]:border [&_select]:border [&_input]:border-slate-300 [&_select]:border-slate-300 [&_input]:p-2 [&_select]:p-2">
        <label>Customer or request<input type="search" placeholder="Name or ID" {...field("search")}/></label>
        <label>Service date<input type="date" {...field("day")}/></label>
        <label>Meal<select {...field("meal")}><option value="">All meals</option>{["BREAKFAST","LUNCH","DINNER"].map(k=><option key={k} value={k}>{MEAL_LABELS[k]}</option>)}</select></label>
        <label>Request type<select {...field("type")}><option value="">All types</option>{Object.entries(REQUEST_TYPE_LABELS).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
      </section>
      {loading?<p role="status"><FaClock/> Loading requests...</p>:!filteredRequests.length?<p role="status">No matching requests.</p>:null}
      <div className="grid gap-3 xl:grid-cols-2">
        {filteredRequests.slice(0,limit).map(r=><article className="flex min-w-0 flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 shadow-sm" key={r._id}>
          <header className="flex flex-wrap items-start justify-between gap-2">
            <div><h2 className="text-base font-bold text-slate-900">{r.customer?.customerName||"Unknown customer"}</h2>
            {r.customer?.barcode} &middot; {r.planAtRequest?"Plan at request":"Current plan"} {plan(r)}</div>
            <strong className={"rounded-full px-3 py-1 text-xs "+STATUS_META[r.status]?.className}>{STATUS_META[r.status]?.label||r.status}</strong>
          </header>
          <p className="text-xs">{refCode(r)} &middot; {submitted(r)}</p>
          <div className="rounded-lg bg-slate-50 p-3"><strong className="block text-slate-900">{formatDate(r.requestDate)} &middot; {MEAL_LABELS[r.meal]}</strong>{REQUEST_TYPE_LABELS[r.requestType]}</div>
          {r.items?.map((item,i)=><div key={i} className="flex justify-between gap-2"><span>{item.name} &times; {item.quantity} {item.unit} @ &#8377;{Number(item.price).toFixed(2)}</span><strong>&#8377;{(item.price*item.quantity).toFixed(2)}</strong></div>)}
          {r.rateReview&&<p className="rounded-lg bg-amber-50 p-2 font-semibold text-amber-900">Rate changed since this request. Review before approving.</p>}
          {r.description&&<p className="line-clamp-2">{r.description}</p>}
          {r.postedExtras&&<p className="rounded-lg bg-green-50 p-2 text-green-900">Extras posted: &#8377;{(r.postedExtras.totalPaise/100).toFixed(2)}{r.postedExtras.version>1&&" (corrected)"}</p>}
          <footer className="mt-auto flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3">
            <strong className="text-slate-900">{r.items?.length?<>Requested &#8377;{total(r).toFixed(2)}</>:"No products"}</strong>
            <button type="button" className="rounded-lg bg-blue-700 px-4 py-2.5 font-semibold text-white" onClick={()=>{setSelectedRequest(r);setRemark(r.adminRemark||"");setAccepted(false)}}>View Request</button>
          </footer>
        </article>)}
      </div>
      {limit<filteredRequests.length&&<button className="rounded-lg bg-white p-3" onClick={()=>setLimit(limit+20)}>Show more requests</button>}
      </>}
      {selectedRequest && (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4">
          <div role="dialog" aria-modal="true" aria-label="Modification Request" ref={dialog} className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white shadow-2xl">
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <div>
                <h2 className="text-lg font-bold text-slate-800">
                  Modification Request
                </h2>
                <p className="text-sm text-slate-500">
                  {refCode(selectedRequest)} &middot; {submitted(selectedRequest)}
                </p>
              </div>
              <button
                type="button"
                onClick={() => {
                  setSelectedRequest(null);
                  setRemark("");
                }}
                className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-800"
              >
                <FaTimes /><span className="sr-only">Close</span>
              </button>
            </div>
            <div className="space-y-4 p-5">
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Customer</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {selectedRequest.customer?.customerName || "-"}
                  </p>
                </div>
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Barcode</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {selectedRequest.customer?.barcode || "-"} &middot; {selectedRequest.planAtRequest?"Plan at request":"Current plan"} {plan(selectedRequest)}
                  </p>
                </div>
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Request Type</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {REQUEST_TYPE_LABELS[selectedRequest.requestType] ||
                      selectedRequest.requestType ||
                      "-"}
                  </p>
                </div>
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Request Date</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {formatDate(selectedRequest.requestDate)}
                  </p>
                </div>
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Meal</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {MEAL_LABELS[selectedRequest.meal] ||
                      selectedRequest.meal ||
                      "-"}
                  </p>
                </div>
                <div className="rounded-lg bg-slate-50 p-3">
                  <p className="text-xs text-slate-500">Current Status</p>
                  <p className="mt-1 font-semibold text-slate-800">
                    {STATUS_META[selectedRequest.status]?.label ||
                      selectedRequest.status ||
                      "-"}
                  </p>
                </div>
              </div>
              <div>
                <p className="mb-1 text-sm font-semibold text-slate-700">
                  Customer Description / Reason
                </p>
                {Array.isArray(selectedRequest?.items) &&
 selectedRequest.items.length > 0 && (
  <div className="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-4">
    <div className="flex items-center justify-between">
      <h4 className="text-sm font-bold text-blue-800">
        Selected Products
      </h4>
      <span className="text-xs font-semibold text-blue-600">
        {selectedRequest.items.length} item
        {selectedRequest.items.length !== 1 ? "s" : ""}
      </span>
    </div>
    <div className="mt-3 space-y-2">
      {selectedRequest.items.map((item, index) => (
        <div
          key={item.menuItem || index}
          className="flex items-center justify-between rounded-lg bg-white px-3 py-2"
        >
          <div>
            <div className="text-sm font-semibold text-slate-800">
              {item.name || "Menu Item"}
            </div>
            <div className="text-xs text-slate-500">
              Quantity: {item.quantity} {item.unit}
            </div>
          </div>
          <div className="text-right">
            <div className="text-sm font-bold text-slate-800">
              ₹{(
                Number(item.price || 0) *
                Number(item.quantity || 0)
              ).toFixed(2)}
            </div>
            <div className="text-xs text-slate-600">
              ₹{Number(item.price || 0).toFixed(2)} / {item.unit||"item"}{item.rateSource==="plan"&&" (customer plan rate)"}
            </div>
          </div>
        </div>
      ))}
    </div>
    <div className="mt-3 flex justify-between border-t border-blue-200 pt-3">
      <span className="text-xs font-bold text-blue-700">
        Product Total
      </span>
      <span className="text-sm font-bold text-blue-800">
        ₹{selectedRequest.items
          .reduce(
            (total, item) =>
              total +
              Number(item.price || 0) *
              Number(item.quantity || 0),
            0
          )
          .toFixed(2)}
      </span>
    </div>
  </div>
)}
<div className="min-h-24 rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-700">
                  {selectedRequest.description || "No description provided."}
                </div>
              </div>
              <div>
                <label
                  htmlFor="adminRemark"
                  className="mb-1 block text-sm font-semibold text-slate-700"
                >
                  Admin Remark
                </label>
                <textarea
                  id="adminRemark"
                  value={remark}
                  onChange={(event) => setRemark(event.target.value)}
                  maxLength={1000}
                  rows={4}
                  placeholder="Optional remark for this request..."
                  className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                  disabled={updating || selectedRequest.status === "COMPLETED"}
                />
              </div>
              {selectedRequest.rateReview && <section role="alert" className="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                <h3 className="font-bold">Rate changed since this request</h3>
                <ul>{selectedRequest.rateReview.map(change => <li key={change.item}>{change.name}: requested &#8377;{(change.requestedPaise / 100).toFixed(2)}, now {change.currentPaise === null ? "not available" : <>&#8377;{(change.currentPaise / 100).toFixed(2)}</>}</li>)}</ul>
                <label className="flex items-start gap-2 font-semibold"><input type="checkbox" className="mt-1" checked={accepted} disabled={updating} onChange={event => setAccepted(event.target.checked)}/>Approve at the requested total of &#8377;{total(selectedRequest).toFixed(2)}</label>
                <p>To charge the new rate, reject this request and ask the customer to submit it again.</p>
              </section>}
              {selectedRequest.status === "PENDING" && (
                <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
                  <button
                    type="button"
                    onClick={() => handleStatusUpdate("REJECTED")}
                    disabled={updating}
                    className="inline-flex items-center justify-center gap-2 rounded-lg bg-red-600 px-4 py-2.5 font-semibold text-white hover:bg-red-700 disabled:opacity-60"
                  >
                    <FaTimes />
                    Reject
                  </button>
                  <button
                    type="button"
                    onClick={() => handleStatusUpdate("APPROVED")}
                    disabled={updating || (!!selectedRequest.rateReview && !accepted)}
                    className="inline-flex items-center justify-center gap-2 rounded-lg bg-green-600 px-4 py-2.5 font-semibold text-white hover:bg-green-700 disabled:opacity-60"
                  >
                    <FaCheck />
                    Approve
                  </button>
                </div>
              )}
              {selectedRequest.status === "APPROVED" && (
                <div className="flex justify-end">
                  <button
                    type="button"
                    onClick={() => handleStatusUpdate("COMPLETED")}
                    disabled={updating}
                    className="inline-flex [&[hidden]]:hidden items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 font-semibold text-white hover:bg-blue-700 disabled:opacity-60"
                  >
                    <FaCheck />
                    Mark Completed
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}






