import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "../../services/customerAuthService";

const formatMoney = new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR" });
const resources = [
  "/customer-portal/wallet",
  "/customer-portal/bills",
  "/customer-portal/payments",
  "/customer-portal/announcements",
];

function OverviewRows({ walletOpen }) {
  const [data, setData] = useState(null);
  useEffect(() => {
    if (walletOpen) return;
    const controller = new AbortController();
    Promise.allSettled(resources.map(path => customerApi.get(path, { signal: controller.signal, timeout: 12000 })))
      .then(results => {
        if (controller.signal.aborted) return;
        setData(results.map(result => result.status === "fulfilled" ? result.value.data.data : undefined));
      });
    return () => controller.abort();
  }, [walletOpen]);

  if (!data) return <p role="status" className="px-3 pb-3 text-sm">Loading your account summary…</p>;
  const [wallet, bills, payments, announcements] = data;
  const bill = bills?.[0];
  const payment = payments?.[0];
  const announcement = announcements?.[0];

  return <div className="cp-overview-grid">
    <div>{wallet?.balancePaise < 0 ? "Wallet amount outstanding" : "Wallet balance"}<strong>{wallet?.active && Number.isFinite(wallet.balancePaise) ? formatMoney.format(wallet.balancePaise / 100) : "Unavailable"}</strong></div>
    <Link to="/customer/bills">Latest bill outstanding<strong>{bill && Number.isFinite(Number(bill.pendingAmount)) ? formatMoney.format(Number(bill.pendingAmount)) : bills?.length === 0 ? "No bills" : "Unavailable"}</strong></Link>
    <Link to="/customer/payments">Latest payment<strong>{payment && Number.isFinite(Number(payment.amount)) ? formatMoney.format(Number(payment.amount)) : payments?.length === 0 ? "No payments" : "Unavailable"}</strong></Link>
    <Link to="/customer/announcements">Latest announcement<strong>{announcement?.title || (announcements?.length ? "View announcements" : announcements ? "No announcements" : "Unavailable")}</strong></Link>
  </div>;
}

export default function CustomerOverview({ walletOpen }) {
  const [open, setOpen] = useState(false);
  return <details className="cp-overview" onToggle={event => setOpen(event.currentTarget.open)}>
    <summary>Account summary</summary>
    {open && <OverviewRows walletOpen={walletOpen} />}
  </details>;
}
