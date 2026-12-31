import { notify } from "../services/notifications";
import { useCallback, useEffect, useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { getAllBills, downloadBillPdf, sendBillWhatsApp } from "../services/billService";
import {
  FaEye,
  FaDownload,
  FaPrint,
  FaWhatsapp,
} from "react-icons/fa";

export default function ViewBills() {
  const navigate = useNavigate();
  const { key } = useLocation();
  const [result, setResult] = useState(null);
  const [failedPage, setFailedPage] = useState(null);
  const error = failedPage !== null;
  const [refreshing, setRefreshing] = useState(false);
  const request = useRef(null);
  const container = useRef(null);
  const saved = useRef(null);
  const currentPage = useRef(1);
  const bills = result?.data ?? [];
  const loading = !result && !error;

  const loadBills = useCallback(async (page = currentPage.current, replace = false) => {
    if (request.current && !replace) return;
    request.current?.abort();
    const controller = new AbortController();
    request.current = controller;
    setRefreshing(true);
    try {
      const data = await getAllBills({ page, signal: controller.signal });
      if (controller.signal.aborted) return;
      if (!data?.success || !Array.isArray(data.data)) throw new Error("Invalid bill list");
      currentPage.current = data.page || 1;
      setResult(data);
      setFailedPage(null);
    } catch {
      if (!controller.signal.aborted) setFailedPage(page);
    } finally {
      if (request.current === controller) {
        request.current = null;
        setRefreshing(false);
      }
    }
  }, []);

  useEffect(() => {
    try {
      const position = JSON.parse(sessionStorage.getItem("bill-list-position"));
      if (position?.key === key && Number.isSafeInteger(position?.page) && position.page > 0) {
        saved.current = position;
        currentPage.current = position.page;
      }
    } catch { /* Storage is optional. */ }
    loadBills();
    const refresh = () => { if (!document.hidden && navigator.onLine) loadBills(); };
    const timer = setInterval(refresh, 15000);
    document.addEventListener("visibilitychange", refresh);
    window.addEventListener("online", refresh);
    return () => {
      clearInterval(timer);
      document.removeEventListener("visibilitychange", refresh);
      window.removeEventListener("online", refresh);
      request.current?.abort();
      request.current = null;
    };
  }, [key, loadBills]);

  useEffect(() => {
    if (!result || !saved.current) return;
    const main = container.current?.closest("main");
    if (main) main.scrollTop = saved.current.top;
    saved.current = null;
  }, [result]);

  const viewBill = (id) => {
    const top = container.current?.closest("main")?.scrollTop || 0;
    try {
      sessionStorage.setItem("bill-list-position", JSON.stringify({ key, page: currentPage.current, top }));
    } catch { /* Viewing a bill must work without storage. */ }
    navigate(`/view-bills/${id}`);
  };

  const [busyBillId, setBusyBillId] = useState(null);

  const handleDownload = async (billId) => {
    if (busyBillId) return;
    setBusyBillId(billId);
    try {
      const response = await downloadBillPdf(billId);
      const url = URL.createObjectURL(response.data);
      const link = document.createElement("a");
      const bill = bills.find((item) => item._id === billId);
      link.href = url;
      link.download = `OM-Tiffin-${bill?.invoiceNo || billId}.pdf`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (error) {
      notify(error.response?.data?.message || "Failed to download bill PDF.");
    } finally {
      setBusyBillId(null);
    }
  };

  const handlePrint = (billId) => {
    const printWindow = window.open(`/view-bills/${billId}?print=true`, "_blank");
    if (!printWindow) notify("Please allow pop-ups to print this bill.");
  };

  const handleWhatsApp = async (billId) => {
    if (busyBillId) return;
    setBusyBillId(billId);
    try {
      const response = await downloadBillPdf(billId);
      const formData = new FormData();
      formData.append("billId", billId);
      formData.append("sendKey", bills.find((item) => item._id === billId)?.whatsappDelivery?.eventKey || "");
      formData.append("pdf", response.data, `OM-Tiffin-${billId}.pdf`);
      const result = await sendBillWhatsApp(formData);
      if (!result.success) throw new Error(result.message || "Failed to send bill.");
      notify(result.message || "Bill notification queued.");
      await loadBills(currentPage.current, true);
    } catch (error) {
      notify(error.response?.data?.message || "Delivery unconfirmed. Check delivery status before sending again.");
    } finally {
      setBusyBillId(null);
    }
  };

  const changePage = (page) => {
    const main = container.current?.closest("main");
    loadBills(page).then(() => {
      if (main && currentPage.current === page) {
        main.scrollTop = 0;
        container.current?.querySelector("h1")?.focus({ preventScroll: true });
      }
    });
  };
  const pagination = result?.pages > 1 && (
    <div className="flex flex-wrap items-center justify-center gap-3 py-3 text-sm text-slate-700">
      <button disabled={refreshing || !!busyBillId || result.page === 1}
        onClick={() => changePage(result.page - 1)} className="rounded-lg border bg-white p-2 disabled:opacity-50">Previous page</button>
      <span aria-live="polite">{result.page} / {result.pages}</span>
      <button disabled={refreshing || !!busyBillId || result.page === result.pages}
        onClick={() => changePage(result.page + 1)} className="rounded-lg border bg-white p-2 disabled:opacity-50">Next page</button>
    </div>
  );

  if (loading) {
    return (
      <div role="status" className="bg-white p-8 rounded-2xl shadow">
        Loading Bills...
      </div>
    );
  }

  return (
    <div ref={container} className="min-h-screen bg-slate-100 p-2 sm:p-4 lg:p-6 @container">
      <div className="max-w-7xl mx-auto">
        <div className="mb-3">
          <h1 tabIndex={-1} className="text-3xl font-bold">
            View Bills
          </h1>

          <p className="text-slate-600 mt-2">
            {result ? (result.total ?? bills.length) + ((result.total ?? bills.length) === 1 ? " generated bill" : " generated bills") : "Generated bills"}
          </p>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
          <button onClick={() => loadBills(failedPage ?? currentPage.current)} disabled={refreshing || !!busyBillId}
            className="rounded-lg border border-slate-400 bg-white px-3 py-2 text-sm font-semibold text-blue-800">
            {refreshing ? "Refreshing..." : error ? "Retry" : "Refresh bills"}
          </button>
          {busyBillId && <span role="status">Processing bill...</span>}
          {pagination}
        </div>
        {error && <p role="alert" className="mb-3 text-red-800">
          Could not load bills. {result && "Showing the last successful result."}
        </p>}
        {result && !bills.length && <p role="status">No bills found.</p>}
        {bills.length > 0 && <div className="bg-white rounded-3xl shadow-lg border border-gray-200 overflow-hidden">
          <div className="hidden @min-[1040px]:block">
  <table className="w-full table-fixed text-sm [overflow-wrap:anywhere]">
    <colgroup>
      <col className="w-[15%]" />
      <col className="w-[13%]" />
      <col className="w-[9%]" />
      <col className="w-[9%]" />
      <col className="w-[11%]" />
      <col className="w-[11%]" />
      <col className="w-[32%]" />
    </colgroup>
            <thead className="bg-gray-50">
              <tr>
                <th className="p-2 text-left">
                  Customer
                </th>

                <th className="p-2 text-left">
                  Invoice
                </th>

                <th className="p-2 text-left">
                  Month
                </th>

                <th className="p-2 text-left">
                  Total
                </th>

                <th className="p-2 text-left">
                  Payment
                </th>

                <th className="p-2 text-left">
                  WhatsApp
                </th>

                <th className="p-2 text-center">
                  Actions
                </th>
              </tr>
            </thead>

            <tbody>
  {bills.map((bill) => (
    <tr
      key={bill._id}
      className="border-t hover:bg-gray-50 transition"
    >
      <td className="p-2 font-medium">
        {bill.customer?.customerName}
      </td>

      <td className="p-2 font-mono">
        {bill.invoiceNo}
      </td>

      <td className="p-2">
        {bill.month}/{bill.year}
      </td>

      <td className="p-2 font-semibold">
        Rs. {bill.totalAmount}
      </td>

      <td className="p-2">
        <span
          className={`px-3 py-1 rounded-full text-sm font-medium ${
            bill.status === "Paid"
              ? "bg-green-100 text-green-800"
              : bill.status === "Partial"
              ? "bg-yellow-100 text-yellow-800"
              : "bg-red-100 text-red-700"
          }`}
        >
          {bill.status}
        </span>
      </td>

     <td className="p-2">
  <span
    className={`inline-flex items-center rounded-full px-2 py-2 text-sm font-semibold ${
      bill.whatsappDelivery?.status === "read"
        ? "bg-blue-100 text-blue-700"
        : bill.whatsappDelivery?.status === "delivered"
        ? "bg-green-100 text-green-800"
        : bill.whatsappDelivery?.status === "sent"
        ? "bg-gray-100 text-gray-700"
        : bill.whatsappDelivery?.status === "failed"
        ? "bg-red-100 text-red-700"
        : "bg-yellow-100 text-yellow-800"
    }`}
  >
    {bill.whatsappDelivery?.status === "read" && (
      <>

        Read
      </>
    )}

    {bill.whatsappDelivery?.status === "delivered" && (
      <>

        Delivered
      </>
    )}

    {bill.whatsappDelivery?.status === "sent" && (
      <>

        Sent
      </>
    )}

    {bill.whatsappDelivery?.status === "failed" && (
      <>

        Failed
      </>
    )}

    {![
      "read",
      "delivered",
      "sent",
      "failed",
    ].includes(
      bill.whatsappDelivery?.status
    ) && (
      <>

        Pending
      </>
    )}
  </span>
</td>

      <td className="p-2">
  <div className="grid grid-cols-2 gap-3 w-full max-w-[300px] mx-auto">
    <button
      disabled={busyBillId !== null}
      onClick={() =>
        viewBill(bill._id)
      }
      className="flex items-center justify-center gap-1 rounded-lg bg-blue-700 px-2 py-2 text-sm text-white w-full hover:bg-blue-700 transition"
    >
      <FaEye />

      <span>View</span>
    </button>

    <button
      disabled={busyBillId !== null}
      onClick={() =>
        handleDownload(bill._id)
      }
      className="flex items-center justify-center gap-1 rounded-lg bg-green-700 px-2 py-2 text-sm text-white w-full hover:bg-green-700 transition"
    >
      <FaDownload />

      <span>Download</span>
    </button>

    <button
      disabled={busyBillId !== null}
      onClick={() =>
        handlePrint(bill._id)
      }
      className="flex items-center justify-center gap-1 rounded-lg bg-purple-700 px-2 py-2 text-sm text-white w-full hover:bg-purple-700 transition"
    >
      <FaPrint />

      <span>Print</span>
    </button>

    <button
      disabled={busyBillId !== null}
      onClick={() =>
        handleWhatsApp(bill._id)
      }
      className="flex items-center justify-center gap-1 rounded-lg bg-emerald-700 px-2 py-2 text-sm text-white w-full hover:bg-emerald-700 transition"
    >
      <FaWhatsapp />

      <span>WhatsApp</span>
    </button>
  </div>
</td>
    </tr>
  ))}
</tbody>
          </table></div>
        {/* Mobile Bill Cards */}
        <div className="grid grid-cols-1 @min-[660px]:grid-cols-2 @min-[1040px]:hidden p-2 gap-3">
          {bills.map((bill) => (
              <div
                key={bill._id}
                className="rounded-2xl border border-gray-200 bg-white p-3 shadow-sm w-full min-w-0 [overflow-wrap:anywhere]"
              >
                <div className="flex items-start justify-between gap-4 mb-5">
                  <div className="min-w-0">
                    <p className="text-xs font-semibold uppercase tracking-wide text-slate-600">
                      Customer
                    </p>
                    <h3 className="mt-1 text-xl font-bold text-gray-800 break-words">
                      {bill.customer?.customerName || "-"}
                    </h3>
                  </div>
                  <span
                    className={`shrink-0 px-3 py-1 rounded-full text-xs font-semibold ${
                      bill.status === "Paid"
                        ? "bg-green-100 text-green-800"
                        : bill.status === "Partial"
                        ? "bg-yellow-100 text-yellow-800"
                        : "bg-red-100 text-red-700"
                    }`}
                  >
                    {bill.status || "Pending"}
                  </span>
                </div>
                <div className="grid grid-cols-2 gap-2 mb-5">
                  <div className="rounded-2xl bg-gray-50 p-2">
                    <p className="text-xs text-slate-600">Invoice</p>
                    <p className="mt-1 text-[13px] font-semibold font-mono text-gray-800 break-words">
                      {bill.invoiceNo}
                    </p>
                  </div>
                  <div className="rounded-2xl bg-gray-50 p-2">
                    <p className="text-xs text-slate-600">Month</p>
                    <p className="mt-1 text-[15px] font-semibold text-gray-800">
                      {bill.month}/{bill.year}
                    </p>
                  </div>
                  <div className="rounded-2xl bg-gray-50 p-2">
                    <p className="text-xs text-slate-600">Total</p>
                    <p className="mt-1 text-sm font-bold text-gray-800">
                      Rs. {bill.totalAmount}
                    </p>
                  </div>
                  <div className="rounded-2xl bg-gray-50 p-2">
                    <p className="text-xs text-slate-600">WhatsApp</p>
                    <span className="mt-1 inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold bg-gray-100 text-gray-700">
                      {bill.whatsappDelivery?.status === "read"
                        ? "Read"
                        : bill.whatsappDelivery?.status === "delivered"
                        ? "Delivered"
                        : bill.whatsappDelivery?.status === "sent"
                        ? "Sent"
                        : bill.whatsappDelivery?.status === "failed"
                        ? "Failed"
                        : "Pending"}
                    </span>
                  </div>
                </div>
                <div className="grid grid-cols-2 gap-3">
                  <button
                    disabled={busyBillId !== null}
                    onClick={() => viewBill(bill._id)}
                    className="flex items-center justify-center gap-1 rounded-xl bg-blue-700 px-1 py-3 text-sm font-semibold text-white"
                  >
                    <FaEye />
                    <span>View</span>
                  </button>
                  <button
                    disabled={busyBillId !== null}
                    onClick={() => handleDownload(bill._id)}
                    className="flex items-center justify-center gap-1 rounded-xl bg-green-700 px-1 py-3 text-sm font-semibold text-white"
                  >
                    <FaDownload />
                    <span>Download</span>
                  </button>
                  <button
                    disabled={busyBillId !== null}
                    onClick={() => handlePrint(bill._id)}
                    className="flex items-center justify-center gap-1 rounded-xl bg-purple-700 px-1 py-3 text-sm font-semibold text-white"
                  >
                    <FaPrint />
                    <span>Print</span>
                  </button>
                  <button
                    disabled={busyBillId !== null}
                    onClick={() => handleWhatsApp(bill._id)}
                    className="flex items-center justify-center gap-1 rounded-xl bg-emerald-700 px-1 py-3 text-sm font-semibold text-white"
                  >
                    <FaWhatsapp />
                    <span>WhatsApp</span>
                  </button>
                </div>
              </div>
            ))}
        </div>
        </div>}
        {pagination}
      </div>
    </div>
  );
}
