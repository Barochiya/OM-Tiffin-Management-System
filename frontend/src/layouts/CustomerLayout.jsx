import ScreenBoundary from "../components/ScreenBoundary";
import { Suspense } from "react";
import PageLoading from "../components/PageLoading";
import { Outlet } from "react-router-dom";
import { useEffect } from "react";
import CustomerSidebar from "../customer/components/CustomerSidebar";
import "../styles/customer-premium.css";
const CustomerLayout = () => {
  useEffect(() => {
    document.title = "OM Tiffin Service - Customer Dashboard";
  }, []);
  return (
    <div className="om-customer-shell min-h-screen bg-slate-50 text-slate-800">
      <CustomerSidebar />
      <div className="cp-content">
        <ScreenBoundary><Suspense fallback={<PageLoading />}><Outlet /></Suspense></ScreenBoundary>
      </div>
    </div>
  );
};
export default CustomerLayout;
