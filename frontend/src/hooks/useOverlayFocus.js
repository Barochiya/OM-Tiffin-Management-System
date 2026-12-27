import { useEffect, useRef } from "react";

// Keep keyboard focus inside the active overlay without resetting on form edits.
export default function useOverlayFocus(active, dismiss, desktopQuery) {
  const panel = useRef(null);
  const close = useRef(dismiss);
  useEffect(() => { close.current = dismiss; });
  useEffect(() => {
    if (!active || !panel.current) return;
    const node = panel.current;
    const opener = document.activeElement;
    const desktop = desktopQuery && window.matchMedia(desktopQuery);
    const resize = () => { if (desktop.matches) close.current(); };
    if (desktop?.matches) { resize(); return; }
    desktop?.addEventListener("change", resize);
    const controls = () => Array.from(node.querySelectorAll(
      'button, a[href], input, select, textarea, [tabindex]'
    )).filter(el => el.tabIndex >= 0 && !el.matches(":disabled") &&
      el.getClientRects().length && getComputedStyle(el).visibility === "visible");
    const frame = requestAnimationFrame(() => (controls()[0] || node).focus({ preventScroll: true }));
    function navigate(event) {
      if (event.defaultPrevented || event.isComposing) return;
      if (event.key === "Escape") {
        event.preventDefault();
        close.current();
      }
      if (event.key !== "Tab") return;
      const items = controls();
      const index = items.indexOf(document.activeElement);
      if (index < 0 || (event.shiftKey ? index === 0 : index === items.length - 1)) {
        event.preventDefault();
        (items[event.shiftKey ? items.length - 1 : 0] || node).focus();
      }
    }
    document.addEventListener("keydown", navigate);
    return () => {
      cancelAnimationFrame(frame);
      desktop?.removeEventListener("change", resize);
      document.removeEventListener("keydown", navigate);
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [active, desktopQuery]);
  return panel;
}
