import { useEffect, useRef, useState } from "react";
import { NavLink, useLocation, useNavigate } from "react-router-dom";
import { Bell, ChevronRight, ClipboardList, CreditCard, House, KeyRound, LogOut, Menu, UserRound, Utensils, Wallet, X } from "lucide-react";
import logo from "../../assets/logo-screen.webp";
import { logoutCustomer } from "../../services/customerAuthService";

const groups = [
  { title: "Service", links: [
    ["Dashboard", "/customer/dashboard", House],
    ["Tiffin plan", "/customer/tiffin-plan", Utensils],
    ["My reviews", "/customer/reviews", ClipboardList],
    ["Announcements", "/customer/announcements", Bell],
  ] },
  { title: "Payments", links: [
    ["Bills", "/customer/bills", ClipboardList],
    ["My website orders", "/customer/orders", Utensils],
    ["Payment history", "/customer/payments", CreditCard],
  ] },
  { title: "Account", links: [
    ["Profile", "/customer/profile", UserRound],
    ["Change password", "/customer/change-password", KeyRound],
  ] },
];
const pagesWithMenu = ["/customer/dashboard", "/customer/change-password", "/customer/bills"];

export default function CustomerSidebar() {
  const [open, setOpen] = useState(false);
  const [wide, setWide] = useState(() => typeof window !== "undefined" && window.matchMedia("(min-width: 1024px)").matches);
  const drawer = useRef(null);
  const opener = useRef(null);
  const closeButton = useRef(null);
  const navigate = useNavigate();
  const { pathname } = useLocation();
  const hasMenu = pagesWithMenu.includes(pathname) || pathname.startsWith("/customer/bills/");

  const closeMenu = () => {
    setOpen(false);
    opener.current?.focus();
  };
  useEffect(() => {
    const media = window.matchMedia("(min-width: 1024px)");
    const updateWidth = () => {
      setWide(media.matches);
      if (media.matches) setOpen(false);
    };
    const openMenu = () => {
      opener.current = document.activeElement;
      setOpen(true);
    };
    media.addEventListener("change", updateWidth);
    window.addEventListener("customer-sidebar-open", openMenu);
    return () => {
      media.removeEventListener("change", updateWidth);
      window.removeEventListener("customer-sidebar-open", openMenu);
    };
  }, []);
  useEffect(() => {
    if (!open || wide) return;
    const frame = requestAnimationFrame(() => closeButton.current?.focus({ preventScroll: true }));
    return () => cancelAnimationFrame(frame);
  }, [open, wide]);

  const handleDrawerKey = (event) => {
    if (!open || wide) return;
    if (event.key === "Escape") {
      event.preventDefault();
      closeMenu();
    }
    if (event.key !== "Tab") return;
    const controls = drawer.current.querySelectorAll("a[href], button:not([disabled])");
    const first = controls[0];
    const last = controls[controls.length - 1];
    if ((event.shiftKey && document.activeElement === first) || (!event.shiftKey && document.activeElement === last)) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  };
  const openWallet = () => {
    setOpen(false);
    navigate("/customer/dashboard?wallet=open");
  };
  const handleLogout = () => {
    logoutCustomer();
    setOpen(false);
    navigate("/customer-login", { replace: true });
  };

  return (
    <>
      {!hasMenu && (
        <div className="cp-mobile-bar">
          <button type="button" aria-label="Open customer menu" aria-expanded={open} aria-controls="customer-navigation" onClick={() => window.dispatchEvent(new Event("customer-sidebar-open"))}>
            <Menu size={22} aria-hidden="true" />
          </button>
          <span>OM Tiffin Service</span>
        </div>
      )}
      {open && !wide && <button type="button" aria-label="Close customer menu" tabIndex={-1} onClick={closeMenu} className="cp-scrim" />}
      <aside
        id="customer-navigation"
        ref={drawer}
        role={open && !wide ? "dialog" : undefined}
        aria-modal={open && !wide ? true : undefined}
        aria-label="Customer menu"
        inert={!wide && !open}
        className={open ? "cp-sidebar is-open" : "cp-sidebar"}
        onKeyDown={handleDrawerKey}
      >
        <div className="cp-brand">
          <img src={logo} alt="" width="44" height="44" />
          <div><strong>OM Tiffin Service</strong><span>Customer portal</span></div>
          <button ref={closeButton} type="button" onClick={closeMenu} aria-label="Close customer menu" className="cp-drawer-close">
            <X size={20} aria-hidden="true" />
          </button>
        </div>
        <nav className="cp-menu" aria-label="Customer pages">
          {groups.map(({ title, links }) => (
            <div key={title} className="cp-menu-group">
              <p>{title}</p>
              {links.map(([label, path, Icon]) => (
                <NavLink key={path} to={path} onClick={() => setOpen(false)}>
                  <Icon size={19} aria-hidden="true" /><span>{label}</span><ChevronRight size={15} aria-hidden="true" />
                </NavLink>
              ))}
              {title === "Payments" && <button type="button" onClick={openWallet}><Wallet size={19} aria-hidden="true" /><span>Wallet</span><ChevronRight size={15} aria-hidden="true" /></button>}
            </div>
          ))}
        </nav>
        <button type="button" onClick={handleLogout} className="cp-logout"><LogOut size={19} aria-hidden="true" />Log out</button>
      </aside>
      <nav className="customer-bottom-nav" aria-label="Customer quick navigation" inert={open && !wide}>
        <NavLink to="/customer/dashboard"><House size={20} aria-hidden="true" /><span>Home</span></NavLink>
        <NavLink to="/customer/tiffin-plan"><Utensils size={20} aria-hidden="true" /><span>Tiffin</span></NavLink>
        <NavLink to="/customer/bills"><ClipboardList size={20} aria-hidden="true" /><span>Bills</span></NavLink>
        <button type="button" onClick={openWallet}><Wallet size={20} aria-hidden="true" /><span>Wallet</span></button>
        <NavLink to="/customer/profile"><UserRound size={20} aria-hidden="true" /><span>Profile</span></NavLink>
      </nav>
    </>
  );
}
