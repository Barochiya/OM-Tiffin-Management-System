import "./index.css";
import "./styles/design-system.css";
const publicPaths = new Set([
  "/", "/about", "/plans", "/menu", "/how-it-works", "/contact",
  "/privacy-policy", "/terms-and-conditions", "/refund-policy",
]);
const path = window.location.pathname.replace(/\/$/, "") || "/";
// Private entry points do not download the homepage or public marketing code.
const runtime = publicPaths.has(path) ? import("./PublicRoot") : import("./PrivateRoot");
// Request only the selected route alongside the runtime. React still handles
// authentication, rendering and any failed import through the normal routes.
function warmRoute() {
  if (path === "/menu") return import("./pages/Menu");
  if (path === "/cart") return import("./pages/Cart");
  if (path === "/order-details") return import("./pages/OrderDetails");
  if (path === "/customer/orders" && sessionStorage.getItem("customerToken")) {
    return Promise.all([import("./layouts/CustomerLayout"), import("./pages/MyWebsiteOrders")]);
  }
  const admin = {
    "/dashboard": () => import("./pages/Dashboard"),
    "/online-payments": () => import("./pages/OnlinePayments"),
    "/website-orders": () => import("./pages/WebsiteOrders"),
  };
  if (admin[path] && sessionStorage.getItem("token")) {
    return Promise.all([import("./layouts/AdminLayout"), admin[path]()]);
  }
}
warmRoute()?.catch(() => {});
runtime.then(module => module.mount());
