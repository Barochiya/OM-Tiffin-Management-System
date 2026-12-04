import AdminNotifications from "./AdminNotifications";
import {
  FaBars,
  FaSignOutAlt,
} from "react-icons/fa";
import {
  useLocation,
  useNavigate,
} from "react-router-dom";

const Navbar = ({ sidebarOpen, menuButtonRef, openSidebar }) => {
  const navigate = useNavigate();
  const location = useLocation();

  // =========================================
  // PAGE TITLE
  // =========================================

  const getPageInfo = () => {
    const path = location.pathname;
    if(path === "/customers" && new URLSearchParams(location.search).get("view") === "review-invitations") return {title:"Review Invitations",subtitle:"Personal review links and WhatsApp invitations"};
    if(path==='/customers' && new URLSearchParams(location.search).get('view')==='pg') return {title:'PG Students & Payments',subtitle:'Monthly fees, reminders and receipts'};
    if (path === "/customers" && new URLSearchParams(location.search).get("view") === "delivery-locations") return {title:"Delivery Locations",subtitle:"Customer doorstep pins and delivery instructions"};
    if (path === "/customers" && new URLSearchParams(location.search).get("view") === "expenses") return {title:"Daily Expenses",subtitle:"Daily costs, automatic income and monthly earnings"};
    if (path === "/wallets" || (path === "/customers" && new URLSearchParams(location.search).get("view") === "wallets")) return { title: "Customer Wallets", subtitle: "Balances, current entries and wallet history" };
    if(path === "/employees" || (path === "/customers" && new URLSearchParams(location.search).get("view") === "employees")) return {title:'Employee Management',subtitle:'Attendance, salaries and payment slips'};
    if(path === "/document-design") return {title:"Document Design",subtitle:"Shared bill and receipt appearance"};
    if(path === "/website-orders") return {title:"Website Orders",subtitle:"Online order approvals and fulfillment"};
    if (path === "/whatsapp-payment-approval") return { title: "Payment Approval", subtitle: "Review WhatsApp payment screenshots" };
    if (path === "/whatsapp-inbox") return { title: "WhatsApp Inbox", subtitle: "Customer conversations and replies" };

    if (path === "/dashboard") {
      return {
        title: "Dashboard",
        subtitle:
          "Welcome to OM Tiffin Management System",
      };
    }

    if (path === "/customers") {
      return {
        title: "Customers",
        subtitle:
          "Manage your OM Tiffin customers",
      };
    }

    if (path === "/add-customer") {
      return {
        title: "Add Customer",
        subtitle:
          "Add a new customer to OM Tiffin",
      };
    }

    if (path.startsWith("/edit-customer/")) {
      return {
        title: "Edit Customer",
        subtitle:
          "Update customer information",
      };
    }

    if (path.startsWith("/customer/")) {
      return {
        title: "Customer Details",
        subtitle:
          "View customer information",
      };
    }

    if (path === "/daily-entry") {
      return {
        title: "Daily Entry",
        subtitle:
          "Manage daily tiffin entries",
      };
    }

    if (path === "/price-settings") {
      return {
        title: "Price Settings",
        subtitle:
          "Manage meal pricing",
      };
    }

    if (path === "/billing") {
      return {
        title: "Billing",
        subtitle:
          "Generate and manage customer bills",
      };
    }

    if (path === "/view-bills") {
      return {
        title: "View Bills",
        subtitle:
          "View generated customer bills",
      };
    }

    if (path.startsWith("/view-bills/")) {
      return {
        title: "Bill Details",
        subtitle:
          "View customer bill details",
      };
    }

    if (path === "/payments") {
      return {
        title: "Payments",
        subtitle:
          "Manage customer payments",
      };
    }

    if (path.startsWith("/payment-receipt/")) {
      return {
        title: "Payment Receipt",
        subtitle:
          "View payment receipt",
      };
    }

    if (path === "/announcement") {
      return {
        title: "Announcement Center",
        subtitle:
          "Send WhatsApp announcements to customers",
      };
    }

    if (
      path ===
      "/announcement-delivery-status"
    ) {
      return {
        title:
          "Announcement Delivery Status",
        subtitle:
          "Monitor WhatsApp announcement delivery",
      };
    }

    if (path === "/receipt-delivery-status") return {title: "Receipt Delivery Status", subtitle: "Monitor WhatsApp receipt delivery"};
    if (path === "/bill-delivery-status") {
      return {
        title: "Bill Delivery Status",
        subtitle:
          "Monitor WhatsApp bill delivery",
      };
    }

    if (path === "/business-info") {
      return {
        title: "Business Information",
        subtitle:
          "Manage OM Tiffin business information",
      };
    }

    return {
  title: "OM Tiffin Management System",
  subtitle: "",
};
  };

  const pageInfo = getPageInfo();

  // =========================================
  // LOAD NOTIFICATIONS
  // =========================================

  const handleLogout = () => {
    sessionStorage.removeItem("token");
    navigate("/login");
  };

  // =========================================
  // RENDER
  // =========================================

  return (
    <header className="flex items-center justify-between gap-3 bg-white px-3 py-3 shadow-md sm:px-6 sm:py-4 lg:px-8">

      {/* LEFT */}
      <div className="flex flex-1 min-w-0 items-center gap-2 sm:gap-4">

        <button
          ref={menuButtonRef}
          type="button"
          onClick={openSidebar}
          className="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-lg text-xl text-slate-700 lg:hidden"
          aria-label="Open sidebar"
          aria-controls="admin-sidebar"
          aria-expanded={sidebarOpen}
        >
          <FaBars aria-hidden="true" />
        </button>
        {location.pathname.startsWith("/view-bills/") && (
          <button
            type="button"
            onClick={() => navigate(-1)}
            className="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-700 hover:bg-slate-200"
            aria-label="Go back"
            title="Go Back"
          >
            <span aria-hidden="true" className="text-xl">←</span>
          </button>
        )}

        <div className="min-w-0">
          <h1 className="line-clamp-2 font-bold break-words text-slate-800 max-sm:!text-base sm:text-2xl">
            {pageInfo.title}
          </h1>

          <p className="hidden truncate text-xs text-gray-500 sm:block sm:text-sm">
            {pageInfo.subtitle}
          </p>
        </div>

      </div>

      {/* RIGHT */}
      <div className="flex shrink-0 items-center gap-2 sm:gap-4">

        {/* NOTIFICATIONS */}

<AdminNotifications />

        {/* ADMIN */}

        <div className="hidden items-center gap-3 md:flex">

          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-blue-600 font-bold text-white">
            A
          </div>

          <div>
            <h3 className="font-semibold">
              Admin
            </h3>

            <p className="text-xs text-gray-500">
              OM Tiffin Service
            </p>
          </div>

        </div>

        {/* LOGOUT */}

        <button
          type="button"
          onClick={handleLogout}
          aria-label="Sign out" title="Sign out" className="flex min-h-11 min-w-11 shrink-0 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-2.5 text-sm md:px-4 font-semibold text-slate-600 transition hover:border-red-200 hover:bg-red-50 hover:text-red-600"
        >
          <FaSignOutAlt />

          <span className="hidden md:block">
            Sign out
          </span>
        </button>

      </div>

    </header>
  );
};

export default Navbar;
