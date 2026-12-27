import { useEffect, useRef, useState } from "react";
import {
  getAnnouncementDeliveryStatus,
} from "../services/announcementService";

export default function AnnouncementDeliveryStatus() {
  const [data, setData] = useState([]);
  const [showArchived, setShowArchived] = useState(false);
  const [filter, setFilter] = useState("all");
  const [searchTerm, setSearchTerm] = useState("");
  const [failed,fail]=useState(false);
  const pending=useRef(false);
  const [loading, setLoading] = useState(true);

  // =========================================
  // LOAD ANNOUNCEMENT DELIVERY STATUS
  // =========================================

  useEffect(() => {
    loadData();

    const interval = setInterval(() => {
      if(!document.hidden)loadData();
    }, 3000);

    return () => {
      clearInterval(interval);
    };
  }, []);

  const loadData = async () => {
    if(pending.current)return;
    pending.current=true;
    try {
      const response =
        await getAnnouncementDeliveryStatus();

      if(!Array.isArray(response.data))throw Error();
      fail(false);setData(response.data);
    } catch {
      fail(true);
    } finally {
      pending.current=false;
      setLoading(false);
    }
  };

  // =========================================
  // COUNTS
  // =========================================

  const displayedData = showArchived ? data : data.filter(item => !item.notificationArchived);
  const archivedCount = data.filter(item => item.notificationArchived).length;
  const totalCount = displayedData.length;

  const sentCount = displayedData.filter(
    (item) => item.status === "sent"
  ).length;

  const deliveredCount = displayedData.filter(
    (item) => item.status === "delivered"
  ).length;

  const readCount = displayedData.filter(
    (item) => item.status === "read"
  ).length;

  const failedCount = displayedData.filter(
    (item) => item.status === "failed"
  ).length;

  const pendingCount = displayedData.filter(
    (item) => item.status === "pending"
  ).length;

  // =========================================
  // FILTER + SEARCH
  // =========================================

  const filteredData = displayedData.filter((item) => {
    const statusMatch =
      filter === "all" ||
      item.status === filter;

    const search =
      searchTerm.toLowerCase().trim();

    const searchMatch =
      String(item.customerName || "")
        .toLowerCase()
        .includes(search) ||
      String(item.phoneNumber || "")
        .toLowerCase()
        .includes(search) ||
      String(item.title || "")
        .toLowerCase()
        .includes(search) ||
      String(item.templateName || "")
        .toLowerCase()
        .includes(search);

    return statusMatch && searchMatch;
  });

  // =========================================
  // STATUS BADGE
  // =========================================

  const getStatusBadge = (status) => {
    if (status === "accepted" || status === "unknown") return <span className="text-sm font-semibold">{status === "accepted" ? "Accepted by Meta" : "Unconfirmed"}</span>;
    if (status === "read") {
      return (
        <span className="inline-flex items-center gap-2 break-words rounded-full bg-blue-100 px-4 py-2 text-sm font-semibold text-blue-700">
          <span>&#128065;</span>
          <span>Read</span>
        </span>
      );
    }

    if (status === "delivered") {
      return (
        <span className="inline-flex items-center gap-2 break-words rounded-full bg-green-100 px-4 py-2 text-sm font-semibold text-green-700">
          <span>&#10003;&#10003;</span>
          <span>Delivered</span>
        </span>
      );
    }

    if (status === "sent") {
      return (
        <span className="inline-flex items-center gap-2 break-words rounded-full bg-gray-100 px-4 py-2 text-sm font-semibold text-gray-700">
          <span>&#10003;</span>
          <span>Sent</span>
        </span>
      );
    }

    if (status === "failed") {
      return (
        <span className="inline-flex items-center gap-2 break-words rounded-full bg-red-100 px-4 py-2 text-sm font-semibold text-red-700">
          <span>&#10060;</span>
          <span>Failed</span>
        </span>
      );
    }

    return (
      <span className="inline-flex items-center gap-2 break-words rounded-full bg-yellow-100 px-4 py-2 text-sm font-semibold text-yellow-700">
        <span>&#9203;</span>
        <span>Pending</span>
      </span>
    );
  };

  // =========================================
  // FILTER BUTTON
  // =========================================


  // =========================================
  // RENDER
  // =========================================

  return (
    <div className="min-h-screen w-full bg-slate-100 p-4 lg:p-8">
      <div className="mx-auto w-full max-w-7xl">

        {/* =================================
            HEADER
        ================================= */}

        <div className="mb-8 rounded-3xl bg-white p-6 shadow-sm">
          <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">

            <div>
              <h1 className="flex items-center gap-3 text-2xl font-bold text-slate-800 sm:text-3xl">
                <span className="text-3xl">
                  &#128226;
                </span>

                <span>
                  Announcement Delivery Status
                </span>
              </h1>

              <p className="mt-2 text-sm text-slate-500 sm:text-base">
                Monitor WhatsApp announcement delivery
                customer by customer.
              </p>
            </div>

            <button
              type="button"
              onClick={loadData}
              disabled={loading}
              className="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-400"
            >
              <span>&#8635;</span>
              <span>Refresh</span>
            </button>

          </div>
        </div>

        <div className="mb-5 flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white p-4">
          <input aria-label="Search announcement deliveries" placeholder="Search customer, phone or announcement" value={searchTerm} onChange={event=>setSearchTerm(event.target.value)} className="min-w-0 basis-52 grow rounded-xl border border-slate-200 px-4 py-2.5"/>
          <select aria-label="Announcement delivery status" value={filter} onChange={event=>setFilter(event.target.value)} className="rounded-xl border border-slate-200 px-3 py-2.5"><option value="all">All ({totalCount})</option><option value="pending">Pending ({pendingCount})</option><option value="accepted">Accepted</option><option value="unknown">Unconfirmed</option><option value="sent">Sent ({sentCount})</option><option value="delivered">Delivered ({deliveredCount})</option><option value="read">Read ({readCount})</option><option value="failed">Failed ({failedCount})</option></select>
          {archivedCount>0 && <label className="flex items-center gap-2 text-sm text-slate-500"><input type="checkbox" checked={showArchived} onChange={event=>setShowArchived(event.target.checked)}/>Show archived test alerts ({archivedCount})</label>}
        </div>
        {failed&&<p role="alert" className="mb-4 text-rose-800">Could not refresh delivery history. Results may be incomplete.</p>}
        {loading ? (
          <div className="rounded-2xl bg-white p-10 text-center shadow-sm">
            <p className="text-lg font-semibold text-slate-700">
              Loading announcement status...
            </p>

            <p className="mt-2 text-sm text-slate-600">
              Please wait.
            </p>
          </div>
        ) : (
          <>
            {/* =================================
               RESPONSIVE DELIVERY LIST
           ================================= */}
           {/* DESKTOP TABLE */}
           <div className="hidden overflow-hidden rounded-2xl bg-white shadow-sm xl:block">
             <table className="w-full table-fixed">
               <colgroup>
                 <col className="w-[14%]" />
                 <col className="w-[11%]" />
                 <col className="w-[19%]" />
                 <col className="w-[15%]" />
                 <col className="w-[11%]" />
                 <col className="w-[10%]" />
                 <col className="w-[20%]" />
               </colgroup>
               <thead className="bg-slate-100">
                 <tr>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Customer
                   </th>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Phone
                   </th>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Announcement
                   </th>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Template
                   </th>
                   <th className="p-4 text-center text-sm font-bold text-slate-700">
                     Status
                   </th>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Failure Reason
                   </th>
                   <th className="p-4 text-left text-sm font-bold text-slate-700">
                     Timeline
                   </th>
                 </tr>
               </thead>
               <tbody>
                 {filteredData.length === 0 ? (
                   <tr>
                     <td
                       colSpan="7"
                       className="p-12 text-center"
                     >
                       <div className="text-4xl">
                         &#128196;
                       </div>
                       <p className="mt-3 font-semibold text-slate-700">
                         No announcement delivery
                         records found.
                       </p>
                       <p className="mt-1 text-sm text-slate-600">
                         Try changing the search or
                         status filter.
                       </p>
                     </td>
                   </tr>
                 ) : (
                   filteredData.map((item) => (
                     <tr
                       key={item._id}
                       className="border-t border-slate-200 transition hover:bg-slate-50"
                     >
                       {/* CUSTOMER */}
                       <td className="p-4 align-top">
                         <div className="break-words font-semibold text-slate-800">
                           {item.customerName || "Customer"}
                         </div>
                       </td>
                       {/* PHONE */}
                       <td className="p-4 align-top text-sm text-slate-600">
                         <div className="break-words">
                           {item.phoneNumber || "-"}
                         </div>
                       </td>
                       {/* ANNOUNCEMENT */}
                       <td className="p-4 align-top">
                         <div className="break-words font-semibold text-slate-800">
                           {item.title || "-"}
                         </div>
                         <div className="mt-1 truncate text-xs text-slate-500">
                           {item.message || "-"}
                           {item.parts?.map(part => <div key={part.partNumber}>Part {part.partNumber} · {part.status} {part.failureReason}</div>)}
                         </div>
                       </td>
                       {/* TEMPLATE */}
                       <td className="p-4 align-top">
                         <span
                           className="block break-words text-sm leading-6 text-slate-600"
                           title={item.templateName || ""}
                         >
                           {item.templateName || "-"}
                         </span>
                       </td>
                       {/* STATUS */}
                       <td className="p-4 text-center align-top">
                         {getStatusBadge(item.status)}
                       {item.scheduledAt&&<p className="text-xs text-slate-600">Scheduled for {new Date(item.scheduledAt).toLocaleString("en-IN",{timeZone:"Asia/Kolkata"})} IST</p>}
                       </td>
                       {/* FAILURE */}
                       <td className="p-4 align-top text-sm">
                         {item.failureReason ? (
                           <span className="break-words text-red-600">
                             {item.failureReason}
                           </span>
                         ) : (
                           <span className="text-slate-600">
                             -
                           </span>
                         )}
                       </td>
                       {/* TIMELINE */}
                      <td className="p-4 align-top">
                        <div className="flex flex-col gap-3 text-sm">
                          {item.sentAt && (
                            <div className="flex min-w-0 items-start gap-2 text-slate-600">
                              <span className="shrink-0 text-center">
                                &#128228;
                              </span>
                              <div className="min-w-0">
                                <div className="font-semibold break-words">
                                  Sent
                                </div>
                                <div className="break-words text-xs font-medium text-slate-500">
                                  {new Date(item.sentAt).toLocaleString()}
                                </div>
                              </div>
                            </div>
                          )}
                          {item.deliveredAt && (
                            <div className="flex min-w-0 items-start gap-2 text-green-600">
                              <span className="shrink-0 text-center font-bold">
                                &#10003;&#10003;
                              </span>
                              <div className="min-w-0">
                                <div className="font-semibold break-words">
                                  Delivered
                                </div>
                                <div className="break-words text-xs font-medium text-green-600">
                                  {new Date(item.deliveredAt).toLocaleString()}
                                </div>
                              </div>
                            </div>
                          )}
                          {item.readAt && (
                            <div className="flex min-w-0 items-start gap-2 text-blue-600">
                              <span className="shrink-0 text-center">
                                &#128065;
                              </span>
                              <div className="min-w-0">
                                <div className="font-semibold break-words">
                                  Read
                                </div>
                                <div className="break-words text-xs font-medium text-blue-600">
                                  {new Date(item.readAt).toLocaleString()}
                                </div>
                              </div>
                            </div>
                          )}
                          {item.status === "pending" && (
                             <div className="flex items-start gap-2 text-orange-600">
                               <span className="shrink-0 text-center">
                                 &#9203;
                               </span>
                               <span className="break-words font-medium">
                                 Waiting for WhatsApp
                               </span>
                             </div>
                           )}
                           {item.status === "failed" && (
                             <div className="flex items-start gap-2 text-red-600">
                               <span className="shrink-0 text-center">
                                 &#10060;
                               </span>
                               <span className="break-words font-medium">
                                 Sending failed
                               </span>
                             </div>
                           )}
                         </div>
                       </td>
                     </tr>
                   ))
                 )}
               </tbody>
             </table>
           </div>
           {/* MOBILE CARDS */}
           <div className="space-y-4 xl:hidden">
             {filteredData.length === 0 ? (
               <div className="rounded-2xl bg-white p-8 text-center shadow-sm">
                 <div className="text-4xl">
                   &#128196;
                 </div>
                 <p className="mt-3 font-semibold text-slate-700">
                   No announcement delivery
                   records found.
                 </p>
                 <p className="mt-1 text-sm text-slate-600">
                   Try changing the search or
                   status filter.
                 </p>
               </div>
             ) : (
               filteredData.map((item) => (
                 <div
                   key={item._id}
                   className="overflow-hidden rounded-2xl bg-white p-4 shadow-sm"
                 >
                   {/* CARD HEADER */}
                   <div className="flex flex-col items-start justify-between gap-3 sm:flex-row">
                     <div className="min-w-0">
                       <p className="text-xs font-bold uppercase tracking-wide text-slate-600">
                         Customer
                       </p>
                       <p className="mt-1 break-words text-base font-bold text-slate-800">
                         {item.customerName || "Customer"}
                       </p>
                     </div>
                     <div className="min-w-0 max-w-full">
                       {getStatusBadge(item.status)}
                       {item.scheduledAt&&<p className="text-xs text-slate-600">Scheduled for {new Date(item.scheduledAt).toLocaleString("en-IN",{timeZone:"Asia/Kolkata"})} IST</p>}
                     </div>
                   </div>
                   {/* PHONE */}
                   <div className="mt-4 rounded-xl bg-slate-50 p-3">
                     <p className="text-xs font-semibold text-slate-600">
                       Phone
                     </p>
                     <p className="mt-1 break-all text-sm font-semibold text-slate-700">
                       {item.phoneNumber || "-"}
                     </p>
                   </div>
                   {/* ANNOUNCEMENT */}
                   <div className="mt-3 rounded-xl bg-slate-50 p-3">
                     <p className="text-xs font-semibold text-slate-600">
                       Announcement
                     </p>
                     <p className="mt-1 break-words font-semibold text-slate-800">
                       {item.title || "-"}
                     </p>
                     {item.message && (
                       <p className="mt-2 break-words text-sm text-slate-500">
                         {item.message}
                       </p>
                     )}
                   </div>
                   {item.parts?.map(part=><p key={part.partNumber}>Part {part.partNumber} - {part.status} {part.failureReason}</p>)}
                   {/* TEMPLATE */}
                   <div className="mt-3 rounded-xl bg-slate-50 p-3">
                     <p className="text-xs font-semibold text-slate-600">
                       Template
                     </p>
                     <p className="mt-1 break-all text-sm text-slate-700">
                       {item.templateName || "-"}
                     </p>
                   </div>
                   {/* FAILURE */}
                   {item.failureReason && (
                     <div className="mt-3 rounded-xl bg-red-50 p-3">
                       <p className="text-xs font-semibold text-red-600">
                         Failure Reason
                       </p>
                       <p className="mt-1 break-words text-sm text-red-700">
                         {item.failureReason}
                       </p>
                     </div>
                   )}
                   {/* TIMELINE */}
                   <div className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                     <p className="mb-3 text-xs font-bold uppercase tracking-wide text-slate-500">
                       Timeline
                     </p>
                     <div className="space-y-3">
                       {item.sentAt && (
                         <div className="flex items-start gap-3">
                           <span className="shrink-0 text-base">
                             {"\u{1F4E9}"}
                           </span>
                           <div className="min-w-0">
                             <p className="text-sm font-semibold text-slate-700">
                               Sent
                             </p>
                             <p className="break-words text-xs text-slate-500">
                               {new Date(
                                 item.sentAt
                               ).toLocaleString()}
                             </p>
                           </div>
                         </div>
                       )}
                       {item.deliveredAt && (
                         <div className="flex items-start gap-3">
                           <span className="shrink-0 font-bold text-base text-green-600">
                             {"\u2713\u2713"}
                           </span>
                           <div className="min-w-0">
                             <p className="text-sm font-semibold text-green-700">
                               Delivered
                             </p>
                             <p className="break-words text-xs text-slate-500">
                               {new Date(
                                 item.deliveredAt
                               ).toLocaleString()}
                             </p>
                           </div>
                         </div>
                       )}
                       {item.readAt && (
                         <div className="flex items-start gap-3">
                           <span className="shrink-0 text-base">
                             {"\u{1F441}\u{FE0F}"}
                           </span>
                           <div className="min-w-0">
                             <p className="text-sm font-semibold text-blue-700">
                               Read
                             </p>
                             <p className="break-words text-xs text-slate-500">
                               {new Date(
                                 item.readAt
                               ).toLocaleString()}
                             </p>
                           </div>
                         </div>
                       )}
                       {item.status === "pending" && (
                         <div className="flex items-start gap-3">
                           <span className="shrink-0 text-base">
                             {"\u23F3"}
                           </span>
                           <div className="min-w-0">
                             <p className="text-sm font-semibold text-orange-700">
                               Pending
                             </p>
                             <p className="break-words text-xs text-slate-500">
                               Waiting for WhatsApp
                             </p>
                           </div>
                         </div>
                       )}
                       {item.status === "failed" && (
                         <div className="flex items-start gap-3">
                           <span className="shrink-0 text-base">
                             {"\u274C"}
                           </span>
                           <div className="min-w-0">
                             <p className="text-sm font-semibold text-red-700">
                               Failed
                             </p>
                             <p className="break-words text-xs text-slate-500">
                               Sending failed
                             </p>
                           </div>
                         </div>
                       )}
                     </div>
                   </div>
                 </div>
               ))
             )}
           </div>
            {/* =================================
                FOOTER INFO
            ================================= */}

            <div className="mt-5 rounded-2xl border border-blue-100 bg-blue-50 p-4">

              <div className="flex items-start gap-3">

                <div className="text-xl">
                  &#8505;
                </div>

                <div>

                  <p className="font-semibold text-blue-800">
                    Live Status Tracking
                  </p>

                  <p className="mt-1 text-sm leading-6 text-blue-700">
                    This page automatically refreshes
                    every 3 seconds. WhatsApp delivery
                    status changes are reflected
                    automatically when the webhook
                    receives Sent, Delivered and Read
                    events.
                  </p>

                </div>

              </div>

            </div>

          </>
        )}

      </div>
    </div>
  );
}
