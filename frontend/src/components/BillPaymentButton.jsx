import { useEffect, useState } from "react";
import customerApi from "../services/customerAuthService";

export function useBillPaymentStatus() {
  const [status, setStatus] = useState(null);
  useEffect(() => {
    const controller = new AbortController();
    customerApi.get("/customer-portal/bill-payment/status", { signal: controller.signal })
      .then(({ data }) => {
        if (!controller.signal.aborted) setStatus(data.data);
      })
      .catch(() => {});
    return () => controller.abort();
  }, []);
  return status;
}

export function useBillPaymentMode() {
  return useBillPaymentStatus()?.enabled === true;
}

export default function BillPaymentButton({ bill, enabled }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  if ((enabled !== true && enabled !== bill._id) || bill.carriedForward || bill.status === "Cancelled" || !(bill.pendingAmount >= 1)) return null;

  async function openLink() {
    setBusy(true);
    setError("");
    try {
      const { data } = await customerApi.post(`/customer-portal/bills/${encodeURIComponent(bill._id)}/pay-online`, {});
      const url = data.data?.url;
      if (!/^https:\/\/rzp\.io\/(?:rzp|i)\/[A-Za-z0-9_-]+$/.test(url)) throw new Error("Payment link unavailable.");
      window.location.assign(url);
    } catch (reason) {
      setError(reason.response?.data?.message || "Unable to open the payment link. Please refresh the bill.");
    } finally {
      setBusy(false);
    }
  }

  return <div className="min-w-0 space-y-1">
    <button type="button" onClick={openLink} disabled={busy} className="rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-60">
      {busy ? "Opening payment…" : "Pay online"}
    </button>
    {error && <p className="break-words text-xs text-red-700" role="alert">{error}</p>}
  </div>;
}
