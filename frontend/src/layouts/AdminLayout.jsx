import ScreenBoundary from "../components/ScreenBoundary";
import { Suspense } from "react";
import PageLoading from "../components/PageLoading";
﻿import { Navigate, Outlet } from "react-router-dom";
import { useEffect, useState } from "react";

import Sidebar from "../components/Sidebar";
import Navbar from "../components/Navbar";
import "../styles/admin-responsive.css";

export default function AdminLayout() {
  useEffect(() => {
    document.title = "OM Tiffin Service - Admin";
  }, []);
  const [sidebarOpen, setSidebarOpen] = useState(false);

  if (!sessionStorage.getItem("token")) {
    return <Navigate to="/login" replace />;
  }

  return (
    <div className="om-admin-shell flex min-h-screen w-full min-w-0 overflow-x-hidden bg-slate-100">

      {/* Sidebar */}
      <Sidebar
        sidebarOpen={sidebarOpen}
        setSidebarOpen={setSidebarOpen}
      />

      {/* Main Area */}
      <div className="flex-1 min-w-0 w-0 lg:ml-64 flex flex-col h-screen">

  <div className="sticky top-0 z-50 shrink-0">

    <Navbar
      sidebarOpen={sidebarOpen}
      setSidebarOpen={setSidebarOpen}
    />

  </div>

  <main className="flex-1 overflow-y-auto w-full min-w-0 max-w-full p-3 sm:p-4 md:p-6">

    <ScreenBoundary><Suspense fallback={<PageLoading />}><Outlet /></Suspense></ScreenBoundary>

  </main>

</div>

    </div>
  );
}
