import { useEffect, useEffectEvent } from "react";

export default function useVisibleRefresh(callback, interval, { enabled = true, immediate = true } = {}) {
  const refresh = useEffectEvent(callback);
  useEffect(() => {
    if (!enabled) return;
    let pending = false;
    let lastStart = immediate ? -Infinity : performance.now();
    const run = async () => {
      const now = performance.now();
      if (document.hidden || pending || now - lastStart < 1000) return;
      pending = true;
      lastStart = now;
      try { await refresh(); }
      finally { pending = false; }
    };
    if (immediate) void run();
    const timer = window.setInterval(run, interval);
    window.addEventListener("focus", run);
    document.addEventListener("visibilitychange", run);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", run);
      document.removeEventListener("visibilitychange", run);
    };
  }, [enabled, immediate, interval]);
}
