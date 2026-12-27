import useOverlayFocus from "../hooks/useOverlayFocus";
import ScreenBoundary from "../components/ScreenBoundary";
import { Suspense } from "react";
import PageLoading from "../components/PageLoading";
﻿import { useEffect, useRef, useState } from "react";
import { Link, Outlet, useLocation } from "react-router-dom";
import { ArrowRight, ShoppingCart } from "lucide-react";
import logo from "../assets/logo-public.webp";
import { getWebsiteSettings } from "../services/websiteSettingsService";
import useVisibleRefresh from "../hooks/useVisibleRefresh";
import { useCart } from "../context/CartContext";
import seo from "../services/publicSeo.json";
const policyPages = Object.entries(seo.pages).filter(([, page]) => page.sections);

export default function PublicWebsiteLayout() {
  const { cartItems = [] } = useCart();
  const { pathname } = useLocation();
  const isPolicyPage = Boolean(seo.pages[pathname.replace(/\/$/, "")]?.sections);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const headerRef = useRef(null);
  const [headerHeight, setHeaderHeight] = useState(73);
  const [settings, setSettings] = useState({
    websiteEnabled: true,
    plansEnabled: true,
    menuEnabled: true,
    onlineOrdersEnabled: false,
    lunchEnabled: true,
    dinnerEnabled: true,
    contactEnabled: true,
    customerLoginEnabled: true,
    testimonialsEnabled: true,
  });
  const cartItemCount = cartItems.reduce(
    (total, item) => total + Number(item.quantity || 0),
    0
  );
  useVisibleRefresh(async () => {
    try {
      const response = await getWebsiteSettings();
      if (response?.success && response.data) setSettings(previous => {
        const changed = Object.keys(response.data).some(key => key !== 'updatedAt' && !Object.is(previous[key], response.data[key]));
        return changed ? { ...previous, ...response.data } : previous;
      });
    } catch (error) {
      console.error("Public Website Settings Load Error:", error);
    }
  }, 15000);
  useEffect(() => {
    setMobileMenuOpen(false);
  }, []);
  useEffect(() => {
    const header = headerRef.current;
    if (!header) return;
    // ResizeObserver supplies the completed layout size; avoid a synchronous
    // geometry read during React's commit, which forces a full-page reflow.
    const observer = new ResizeObserver(([entry]) => {
      const size = entry.borderBoxSize?.[0]?.blockSize ?? entry.contentRect.height + 1;
      setHeaderHeight(previous => Math.abs(previous - size) < 0.5 ? previous : size);
    });
    observer.observe(header);
    return () => observer.disconnect();
  }, [settings.websiteEnabled]);
  const closeMobileMenu = () => setMobileMenuOpen(false);
  const menuPanel = useOverlayFocus(mobileMenuOpen && (settings.websiteEnabled || isPolicyPage), closeMobileMenu, "(min-width: 68rem)");

  if (!settings.websiteEnabled && !isPolicyPage) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 px-6">
        <div className="w-full max-w-lg rounded-3xl bg-white p-10 text-center shadow-xl">
          <img
            src={logo}
              width={192} height={192} decoding="async"
            alt="OM Tiffin Service"
            className="mx-auto h-20 w-20 rounded-full border border-slate-200 object-cover"
          />
          <h1 className="mt-6 text-2xl font-black text-slate-900">
            Website Temporarily Unavailable
          </h1>
          <p className="mt-3 text-slate-600">
            Our website is currently unavailable. Please contact OM Tiffin
            Service for assistance.
          </p>
          <a
            href="tel:7016297983"
            className="mt-7 inline-flex rounded-xl bg-blue-600 px-6 py-3 font-bold text-white hover:bg-blue-700"
          >
            Contact Us
          </a>
        </div>
      </div>
    );
  }
  return (
    <div className="om-website-shell min-h-screen bg-white text-slate-800" style={{ "--website-header-height": headerHeight + "px", paddingTop: headerHeight }}>
      <header ref={headerRef} className="fixed inset-x-0 top-0 z-50 border-b border-slate-200/80 bg-white">
        <div className="mx-auto flex max-w-7xl items-center justify-between gap-3 whitespace-nowrap px-4 py-3 sm:px-6 lg:px-8">
          <button
            type="button"
            onClick={() => setMobileMenuOpen(true)}
            className="order-first inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-md transition hover:border-blue-300 hover:bg-blue-50 hover:text-blue-700 active:scale-95 min-[68rem]:hidden"
            aria-label="Open website menu"
            aria-expanded={mobileMenuOpen}
          >
            <span className="flex w-5 flex-col gap-1.5" aria-hidden="true">
              <span className="h-0.5 w-5 rounded-full bg-slate-700" />
              <span className="h-0.5 w-5 rounded-full bg-slate-700" />
              <span className="h-0.5 w-5 rounded-full bg-slate-700" />
            </span>
          </button>
          <Link
            to="/"
            className="order-last flex shrink-0 items-center gap-3 min-[68rem]:order-none"
          >
            <img
              src={logo}
              width={192} height={192} decoding="async"
              alt="OM Tiffin Service"
              className="h-12 w-12 rounded-full border border-slate-200 object-cover"
            />
            <div>
              <div className="text-lg font-extrabold tracking-tight text-blue-700">
                OM TIFFIN
              </div>
              <div className="text-xs font-semibold tracking-[0.18em] text-slate-500">
                SERVICE
              </div>
            </div>
          </Link>
          <nav className="hidden shrink-0 items-center gap-7 min-[68rem]:flex">
            <Link
              to="/"
              className="text-sm font-semibold text-slate-700 hover:text-blue-600"
            >
              Home
            </Link>
            <Link
              to="/about"
              className="text-sm font-semibold text-slate-700 hover:text-blue-600"
            >
              About
            </Link>
            {settings.plansEnabled && (
              <Link
                to="/plans"
                className="text-sm font-semibold text-slate-700 hover:text-blue-600"
              >
                Plans
              </Link>
            )}
            {settings.menuEnabled && (
              <Link
                to="/menu"
                className="text-sm font-semibold text-slate-700 hover:text-blue-600"
              >
                Menu
              </Link>
            )}
            <Link
              to="/how-it-works"
              className="text-sm font-semibold text-slate-700 hover:text-blue-600"
            >
              How It Works
            </Link>
            {settings.contactEnabled && (
              <Link
                to="/contact"
                className="text-sm font-semibold text-slate-700 hover:text-blue-600"
              >
                Contact
              </Link>
            )}
          </nav>
          <div className="hidden shrink-0 items-center gap-3 min-[68rem]:flex">
            {settings.onlineOrdersEnabled && (
              <Link
                to="/cart"
                aria-label={`Shopping cart with ${cartItemCount} items`}
                className="relative inline-flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:border-blue-200 hover:bg-blue-50 hover:text-blue-700"
              >
                <ShoppingCart size={20} />
                {cartItemCount > 0 && (
                  <span className="absolute -right-1.5 -top-1.5 flex min-h-5 min-w-5 items-center justify-center rounded-full bg-orange-500 px-1 text-[11px] font-black leading-none text-white ring-2 ring-white">
                    {cartItemCount > 99 ? "99+" : cartItemCount}
                  </span>
                )}
              </Link>
            )}
            <Link to="/employee/login" className="inline-flex items-center rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-semibold text-emerald-800">Employee Login</Link>
            {settings.customerLoginEnabled && (
              <Link
                to="/customer-login"
                className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm transition hover:bg-blue-700"
              >
                Customer Login
                <ArrowRight size={16} />
              </Link>
            )}
          </div>
        </div>
      </header>
      {mobileMenuOpen && (
        <div className="fixed inset-0 z-[100] min-[68rem]:hidden">
          <button
            type="button"
            aria-label="Close website menu"
            onClick={closeMobileMenu}
            className="absolute inset-0 bg-slate-950/40 backdrop-blur-[1px]"
          />
          <aside ref={menuPanel} tabIndex={-1} role="dialog" aria-modal="true" aria-label="Website menu" className="absolute left-0 top-0 flex h-full w-[82%] max-w-sm flex-col bg-white shadow-2xl">
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <Link
                to="/"
                onClick={closeMobileMenu}
                className="flex items-center gap-3"
              >
                <img
                  src={logo}
              width={192} height={192} decoding="async"
                  alt="OM Tiffin Service"
                  className="h-10 w-10 rounded-full border border-slate-200 object-cover"
                />
                <div>
                  <div className="text-base font-extrabold tracking-tight text-blue-700">
                    OM TIFFIN
                  </div>
                  <div className="text-[10px] font-semibold tracking-[0.18em] text-slate-500">
                    SERVICE
                  </div>
                </div>
              </Link>
              <button
                type="button"
                onClick={closeMobileMenu}
                className="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-xl font-bold text-slate-700 hover:bg-slate-200"
                aria-label="Close website menu"
              >
                ✕
              </button>
            </div>
            <nav className="flex-1 overflow-y-auto px-4 py-5">
              <Link
                to="/"
                onClick={closeMobileMenu}
                className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
              >
                Home
              </Link>
              <Link
                to="/about"
                onClick={closeMobileMenu}
                className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
              >
                About
              </Link>
              {settings.plansEnabled && (
                <Link
                  to="/plans"
                  onClick={closeMobileMenu}
                  className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
                >
                  Plans
                </Link>
              )}
              {settings.menuEnabled && (
                <Link
                  to="/menu"
                  onClick={closeMobileMenu}
                  className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
                >
                  Menu
                </Link>
              )}
              <Link
                to="/how-it-works"
                onClick={closeMobileMenu}
                className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
              >
                How It Works
              </Link>
              {settings.contactEnabled && (
                <Link
                  to="/contact"
                  onClick={closeMobileMenu}
                  className="flex items-center rounded-xl px-4 py-3.5 text-base font-bold text-slate-700 transition hover:bg-blue-50 hover:text-blue-700"
                >
                  Contact
                </Link>
              )}
              <div className="my-4 border-t border-slate-200" />
              {settings.onlineOrdersEnabled && (
                <Link
                  to="/cart"
                  onClick={closeMobileMenu}
                  className="flex items-center justify-between rounded-xl bg-blue-50 px-4 py-3.5 font-bold text-blue-700"
                >
                  <span>Shopping Cart</span>
                  <span className="flex items-center gap-2">
                    <ShoppingCart size={19} />
                    {cartItemCount > 0 && (
                      <span className="rounded-full bg-orange-500 px-2 py-0.5 text-xs font-black text-white">
                        {cartItemCount > 99 ? "99+" : cartItemCount}
                      </span>
                    )}
                  </span>
                </Link>
              )}
              <Link to="/employee/login" onClick={closeMobileMenu} className="mt-3 block rounded-xl border border-slate-200 px-4 py-3.5 font-bold text-emerald-800">Employee Login</Link>
              {settings.customerLoginEnabled && (
                <Link
                  to="/customer-login"
                  onClick={closeMobileMenu}
                  className="mt-3 flex items-center justify-between rounded-xl bg-blue-600 px-4 py-3.5 font-bold text-white shadow-sm hover:bg-blue-700"
                >
                  <span>Customer Login</span>
                  <ArrowRight size={18} />
                </Link>
              )}
            </nav>
            <div className="border-t border-slate-200 px-5 py-4">
              <p className="text-center text-xs font-medium text-slate-500">
                OM Tiffin Service
              </p>
            </div>
          </aside>
        </div>
      )}
      <main>
        <ScreenBoundary><Suspense fallback={<PageLoading />}><Outlet context={settings} /></Suspense></ScreenBoundary>
      </main>
      <nav aria-label="Website policies" className="border-t border-slate-800 bg-slate-950 px-5 py-5 text-sm text-slate-200">
        <ul className="mx-auto flex max-w-7xl flex-wrap justify-center gap-x-6 gap-y-3">
          {policyPages.map(([path, page]) => (
            <li key={path}><Link to={path} className="underline underline-offset-4">{page.heading}</Link></li>
          ))}
        </ul>
      </nav>
    </div>
  );
}
