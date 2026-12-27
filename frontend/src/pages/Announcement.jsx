import { useEffect, useRef, useState } from "react";
import CampaignDesk from "./CampaignDesk";
import {Link} from "react-router-dom";
import api from "../services/api";
import "./announcement-center.css";
import {
  Megaphone,
  Bell,
  Users,
  Send,
  Moon,
  Sun,
  UserCheck,
  CalendarDays,
  PartyPopper,
  Truck,
  UtensilsCrossed,
} from "lucide-react";
const ANNOUNCEMENT_TYPES = [
  {
    value: "service",
    label: "Service Update",
    icon: Bell,
  },  {
    value: "festival",
    label: "Festival Announcement",
    icon: PartyPopper,
  },
  {
    value: "holiday",
    label: "Holiday Announcement",
    icon: CalendarDays,
  },
  {
    value: "delay",
    label: "Delivery Delay",
    icon: Truck,
  },
  {
    value: "menu",
    label: "Today's Menu",
    icon: UtensilsCrossed,
  },
];
const AUDIENCES = [
  ["all", "All Customers", Users],
  ["active", "Active Customers", UserCheck, "Active Customers Only"],
  ["lunch", "Lunch Customers", Sun],
  ["dinner", "Dinner Customers", Moon],
  ["both", "Lunch + Dinner Customers", UtensilsCrossed],
];
const SERVICE_AUDIENCES = [...AUDIENCES, ["custom","Custom Selection",Users], ["pending","Pending Bill Customers",Bell]];
const REQUIRED = {
  service: ["message"],
  festival: ["festivalName"],
  holiday: ["holidayDate", "reason", "resumeDate"],
  delay: ["delayReason", "expectedTime"],
  menu: ["breakfast", "lunch", "dinner"],
};
const COUNTS = [
  ["Total customers", "totalCustomers"], ["Active customers", "activeCustomers"],
  ["Selected customers", "selectedCustomers"], ["Valid WhatsApp numbers", "validNumbers"],
  ["Invalid or missing numbers", "invalidNumbers"], ["Duplicates excluded", "duplicateNumbers"],
  ["Opted out", "optedOut"], ["Final recipients", "eligibleRecipients"],
];
const INITIAL_FORM = {
  title: "",
  message: "",
  festivalName: "",
  holidayDate: "",
  reason: "",
  resumeDate: "",
  delayReason: "",
  expectedTime: "",
  breakfast: "",
  lunch: "",
  dinner: "",
};
export default function Announcement() {
  const [templateType, setTemplateType] = useState("service");
  const [form, setForm] = useState(INITIAL_FORM);
  const [audience, setAudience] = useState("all");
  const [counts, setCounts] = useState(null);
  const [preview, setPreview] = useState(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState("");
  const [reload, setReload] = useState(0);
  const [media,setMedia]=useState(false);
  const dialog = useRef(null);
  const action = useRef(false);
  const [selectedIds,setSelectedIds] = useState([]);
  const [filter,setFilter] = useState("");
  const manual = ["custom","pending"].includes(audience);
  const visible = (counts?.options || []).filter(c => {
    const term = filter.trim().toLowerCase();
    const digits = term.replace(/\D/g,"");
    return [c.customerName,c.barcode,c.customerId,c.userId,c._id].some(v => String(v || "").toLowerCase().includes(term))
      || (digits && ("91"+String(c.phone || "").replace(/\D/g,"").slice(-10)).includes(digits));
  });
  const currentAudience = SERVICE_AUDIENCES.find(([key]) => key === audience);
  const selectedType = ANNOUNCEMENT_TYPES.find(item => item.value === templateType);
  const valid = audience==="pending" || (REQUIRED[templateType] ?? []).every(key => form[key].trim());

  useEffect(() => {
    const controller = new AbortController();
    setCounts(old=>old ? {...old,eligibleRecipients:null} : null);
    api.get("/announcements/audience", { params: { audience, templateType, selectedIds: manual ? selectedIds.join(",") : "" }, signal: controller.signal, timeout: 15000 })
      .then(({ data }) => { if (!controller.signal.aborted) setCounts(data.data); })
      .catch(exception => { if (!controller.signal.aborted) setError(exception.response?.data?.message || "Could not load audience counts."); });
    return () => controller.abort();
  }, [audience, reload, templateType, selectedIds, manual]);

  useEffect(() => {
    if (preview && !dialog.current.open) dialog.current.showModal();
    if (!preview && dialog.current.open) dialog.current.close();
  }, [preview]);

  function updateField(field, value) {
    setForm(previous => ({ ...previous, [field]: value }));
  }

  function resetForm() {
    setForm(INITIAL_FORM);
  }

  async function prepare() {
    if (action.current || !valid || !counts?.eligibleRecipients) return;
    action.current = true;
    setBusy("preview");
    setError("");
    setNotice("");
    const draft = audience==="pending" ? {templateType:"reminder", audience, selectedIds} : { ...form, templateType, audience, selectedIds };
    try {
      const { data } = await api.post("/announcements/preview", draft, { timeout: 15000 });
      setPreview({ ...data.data, draft });
      setCounts(old=>({...old,...data.data.counts}));
    } catch (exception) {
      setError(exception.response?.data?.message || "Could not load the announcement preview.");
    } finally {
      action.current = false;
      setBusy("");
    }
  }

  async function confirmSend() {
    if (!preview || action.current) return;
    action.current = true;
    setBusy("send");
    setError("");
    try {
      const { data } = await api.post("/announcements/send", { ...preview.draft, confirmation: preview.confirmation }, { timeout: 20000 });
      setNotice(data.data.queued + " WhatsApp announcement(s) queued. Follow delivery under Announcement Status.");
      setPreview(null);
      resetForm();
    } catch (exception) {
      if (exception.response?.status === 409) {
        setPreview(null);
        setCounts(null);
        setReload(value => value + 1);
      }
      setError(exception.response?.data?.message || "Delivery could not be confirmed. Retry this same confirmation to avoid duplicates.");
    } finally {
      action.current = false;
      setBusy("");
    }
  }

  const renderFormFields = () => {
    if (templateType === "custom") {
      return (
        <>
          <div className="mb-6">
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Announcement Title
            </label>
            <input
              type="text"
              value={form.title}
              onChange={(e) =>
                updateField(
                  "title",
                  e.target.value
                )
              }
              placeholder="Enter announcement title"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div className="mb-7">
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Announcement Message
            </label>
            <textarea
              rows={8}
              value={form.message}
              onChange={(e) =>
                updateField(
                  "message",
                  e.target.value
                )
              }
              placeholder="Type your announcement message..."
              className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
        </>
      );
    }
    if (templateType === "service") {
      return (
        <div className="mb-7">
          <label className="mb-2 block text-sm font-semibold text-slate-700">
            Service Update Message
          </label>
          <textarea
            rows={8}
            value={form.message}
            onChange={(e) =>
              updateField("message", e.target.value)
            }
            placeholder="Enter service update message..."
            className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
          />
        </div>
      );
    }
    if (templateType === "festival") {
      return (
        <div className="mb-7">
          <label className="mb-2 block text-sm font-semibold text-slate-700">
            Festival Name
          </label>
          <input
            type="text"
            value={form.festivalName}
            onChange={(e) =>
              updateField(
                "festivalName",
                e.target.value
              )
            }
            placeholder="e.g. Diwali"
            className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
          />
        </div>
      );
    }
    if (templateType === "holiday") {
      return (
        <div className="mb-7 grid grid-cols-1 gap-5 md:grid-cols-2">
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Holiday Date
            </label>
            <input
              type="text"
              value={form.holidayDate}
              onChange={(e) =>
                updateField(
                  "holidayDate",
                  e.target.value
                )
              }
              placeholder="e.g. 26 January"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Resume Date
            </label>
            <input
              type="text"
              value={form.resumeDate}
              onChange={(e) =>
                updateField(
                  "resumeDate",
                  e.target.value
                )
              }
              placeholder="e.g. 27 January"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div className="md:col-span-2">
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Holiday Reason
            </label>
            <textarea
              rows={4}
              value={form.reason}
              onChange={(e) =>
                updateField(
                  "reason",
                  e.target.value
                )
              }
              placeholder="Enter holiday reason"
              className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
        </div>
      );
    }
    if (templateType === "delay") {
      return (
        <div className="mb-7 grid grid-cols-1 gap-5 md:grid-cols-2">
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Delay Reason
            </label>
            <textarea
              rows={4}
              value={form.delayReason}
              onChange={(e) =>
                updateField(
                  "delayReason",
                  e.target.value
                )
              }
              placeholder="Enter delay reason"
              className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Expected Delivery Time
            </label>
            <input
              type="text"
              value={form.expectedTime}
              onChange={(e) =>
                updateField(
                  "expectedTime",
                  e.target.value
                )
              }
              placeholder="e.g. 8:30 PM"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
        </div>
      );
    }
    if (templateType === "menu") {
      return (
        <div className="mb-7 grid grid-cols-1 gap-5 md:grid-cols-3">
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Breakfast
            </label>
            <input
              type="text"
              value={form.breakfast}
              onChange={(e) =>
                updateField(
                  "breakfast",
                  e.target.value
                )
              }
              placeholder="Enter breakfast"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Lunch
            </label>
            <input
              type="text"
              value={form.lunch}
              onChange={(e) =>
                updateField(
                  "lunch",
                  e.target.value
                )
              }
              placeholder="Enter lunch"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
          <div>
            <label className="mb-2 block text-sm font-semibold text-slate-700">
              Dinner
            </label>
            <input
              type="text"
              value={form.dinner}
              onChange={(e) =>
                updateField(
                  "dinner",
                  e.target.value
                )
              }
              placeholder="Enter dinner"
              className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
            />
          </div>
        </div>
      );
    }
    return null;
  };
  // =========================================
  // PAGE
  // =========================================
  return (
    <div className="min-h-screen w-full bg-slate-100">
      <main className="w-full px-3 py-4 sm:px-5 sm:py-6 lg:px-8 lg:py-8">
        <div className="mx-auto w-full max-w-5xl">
          <nav aria-label="Announcement tools" className="mc-tabs">
            <button aria-pressed={!media} onClick={()=>setMedia(false)}>Announcements</button>
            <button aria-pressed={media} onClick={()=>setMedia(true)}>Media &amp; Templates</button>
            <Link to="/announcement-delivery-status">Delivery status</Link>
          </nav>
          {media&&<CampaignDesk/>}
          <div hidden={media}>
          <div className="announcement-hero mb-6 rounded-2xl p-5 shadow-sm sm:p-7">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
              <div className="min-w-0">
                <h1 className="break-words text-2xl font-bold text-white sm:text-3xl">
                  <Megaphone
                    className="mr-2 inline-block"
                    size={24}
                  />
                  Announcement Center
                </h1>
                <p className="mt-2 text-sm text-blue-100 sm:text-base">
                  Send WhatsApp announcements to your OM Tiffin customers.
                </p>
              </div>
              <div className="flex shrink-0 items-center gap-2 rounded-xl bg-blue-50 px-4 py-3">
                <Users size={18} />
                <div>
                  <p className="text-xs text-blue-600">
                    Customers
                  </p>
                  <p className="font-bold text-blue-800">
                    {counts?.totalCustomers ?? "?"}
                  </p>
                </div>
              </div>
            </div>
          </div>
          {/* ANNOUNCATION TYPE */}
          <div className="mb-6 rounded-3xl bg-white p-5 shadow-sm sm:p-7">
            <label className="mb-3 block text-sm font-semibold text-slate-700">
              Announcement Type
            </label>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
              {ANNOUNCEMENT_TYPES.map((item) => {
                const Icon = item.icon;
                const active =
                  templateType === item.value;
                return (
                  <button
                    key={item.value}
                    type="button"
                    onClick={() => {
                      setTemplateType(item.value);
                      setAudience("all"); setSelectedIds([]); setCounts(null);
                      resetForm();
                    }}
                    className={`flex min-h-[88px] flex-col items-center justify-center gap-2 rounded-2xl border px-3 py-4 text-center transition ${
                      active
                        ? "border-blue-600 bg-blue-600 text-white shadow-md"
                        : "border-slate-200 bg-white text-slate-700 hover:border-blue-300 hover:bg-blue-50"
                    }`}
                  >
                    <Icon size={22} />
                    <span className="text-sm font-semibold">
                      {item.label}
                    </span>
                  </button>
                );
              })}
            </div>
          </div>
          {/* MAIN FORM */}
          <div className="rounded-3xl bg-white p-5 shadow-sm sm:p-7">
            {renderFormFields()}
            <fieldset disabled={Boolean(busy)} className="mb-6 min-w-0">
              <legend className="mb-3 text-sm font-semibold text-slate-800">Customer audience</legend>
              <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                {(templateType === "service" ? SERVICE_AUDIENCES : AUDIENCES).map(([key, label, Icon, cardLabel]) => (
                  <button type="button" key={key} aria-pressed={audience === key}
                    onClick={() => {
                      if (audience === key) return;
                      setAudience(key); setSelectedIds([]); setFilter("");
                      setCounts(null);
                      setError("");
                      setNotice("");
                    }}
                    className="flex min-h-20 flex-col items-center justify-center gap-2 rounded-xl border border-slate-200 px-3 py-3 text-center text-sm font-semibold text-slate-700 hover:bg-blue-50 aria-pressed:border-blue-600 aria-pressed:bg-blue-50 aria-pressed:text-blue-900">
                    <Icon size={19} aria-hidden="true" />{cardLabel || label}
                  </button>
                ))}
              </div>
              {manual ? <div className="mt-4 space-y-2 text-sm">
                <input type="search" aria-label="Search customer selection" className="w-full rounded-xl border p-3" placeholder="Name, ID or mobile" value={filter} onChange={e=>setFilter(e.target.value)}/>
                <button type="button" className="p-2 font-bold text-blue-700" onClick={()=>setSelectedIds([...new Set([...selectedIds,...visible.map(c=>c._id)])])}>Select all shown ({visible.length})</button>
                <button type="button" className="p-2 font-bold" onClick={()=>setSelectedIds([])}>Clear all</button>
                <div className="max-h-64 overflow-y-auto">{visible.map(c=><label key={c._id} className="flex items-center gap-3 border-b p-3">
                  <input type="checkbox" checked={selectedIds.includes(c._id)} onChange={e=>setSelectedIds(e.target.checked?[...selectedIds,c._id]:selectedIds.filter(id=>id!==c._id))}/>
                  <span>{c.customerName} · {c.customerId || c.userId || c.barcode || c._id} · {c.status} · {c.phone || "Missing number"}
                    {c.paise>0 && <strong className="block">{c.references.join(", ")} · INR {(c.paise/100).toFixed(2)}</strong>}</span>
                </label>)}</div>
                {audience==="pending" && <p role="status">Review only the standard Utility payment reminder. Custom text above will not be sent. Shared numbers are excluded.</p>}
              </div> : <p className="mt-3 text-sm text-slate-600">{audience==="active" || (templateType==="service" && audience!=="all") ? "Inactive customers are excluded." : "Includes eligible inactive customers in this selection."}</p>}
            </fieldset>
            <dl aria-live="polite" className="mb-6 grid grid-cols-2 gap-2 sm:grid-cols-4">
              {COUNTS.map(([label, key]) => (
                <div key={key} className="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dt className="text-xs text-slate-600">{label}</dt>
                  <dd className="mt-1 text-lg font-bold tabular-nums text-slate-900">{counts?.[key] ?? "?"}</dd>
                </div>
              ))}
            </dl>
            {templateType === "service" && <p className="mb-3 text-sm text-slate-600" aria-live="polite">
              {Array.from(form.message).length.toLocaleString()} characters · Preview checks WhatsApp parts for this audience.
            </p>}
            {error && !preview && <div role="alert" className="mb-3 flex flex-wrap items-center gap-3 rounded-xl bg-rose-50 p-3 text-sm text-rose-900">
              <span>{error}</span>{!counts && !busy && <button type="button" onClick={() => { setError(""); setReload(value => value + 1); }} className="font-semibold underline">Retry counts</button>}
            </div>}
            {notice && <p role="status" className="mb-3 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-900">{notice}</p>}
            <button type="button" onClick={prepare} disabled={Boolean(busy) || !valid || !counts?.eligibleRecipients}
              className="flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-blue-800 px-4 py-3 text-center font-semibold text-white hover:bg-blue-900 disabled:opacity-50">
              <Send size={18} aria-hidden="true" />
              {busy === "preview" ? "Preparing preview…" : "Preview message for " + currentAudience[1] + (counts ? " (" + counts.eligibleRecipients + ")" : "")}
            </button>
            <dialog ref={dialog} aria-labelledby="announcement-confirm-title" onCancel={event => {
              event.preventDefault();
              if (!busy) setPreview(null);
            }} className="m-auto max-h-[90dvh] w-[min(94vw,560px)] max-w-none overflow-y-auto rounded-2xl bg-white p-5 text-slate-900 shadow-xl backdrop:bg-slate-950/60">
              {preview && <>
                <h2 id="announcement-confirm-title" className="text-xl font-bold">Confirm announcement</h2>
                <p className="mt-2 text-sm text-slate-600">{audience==="pending"?"Utility payment reminder":selectedType?.label} · {currentAudience[1]}</p>
                <p className="mt-3 font-semibold">{preview.parts.length} part(s) per recipient · {preview.parts.length * preview.counts.eligibleRecipients} WhatsApp messages</p>
                {templateType==="service" && audience!=="pending" && <p className="text-sm">Utility · Confirm only operational updates for an existing service. No promotions or private payment details.</p>}
                <p className="text-sm">Each delivered part may be charged separately. WhatsApp template fields use spaces for line breaks. The original is saved.</p>
                {preview.parts.map((part,i)=><details key={i} className="my-2 text-sm"><summary>Part {i+1} · {Array.from(part).length} characters</summary><p className="whitespace-pre-wrap [overflow-wrap:anywhere]">{part}</p></details>)}
                <blockquote className="my-4 whitespace-pre-wrap break-words rounded-xl bg-slate-50 p-4 text-sm">{preview.message}</blockquote>
                <p className="text-sm text-slate-700">{preview.counts.selectedCustomers} selected · {preview.counts.validNumbers} valid numbers · {preview.counts.selectedCustomers - preview.counts.eligibleRecipients} excluded · <strong>{preview.counts.eligibleRecipients} WhatsApp recipients</strong></p>
                <p className="mt-4 text-xs font-semibold text-slate-600">Recipient preview</p>
                <ul className="mt-2 flex flex-wrap gap-2 text-xs">
                  {preview.recipientPreview.map((recipient, index) => <li key={index} className="rounded-lg bg-slate-100 px-2 py-1">{recipient.names} {recipient.number}{recipient.customers > 1 ? " · " + recipient.customers + " customers" : ""}</li>)}
                </ul>
                {error && <p role="alert" className="mt-4 text-sm text-rose-800">{error}</p>}
                <div className="mt-5 flex flex-wrap justify-end gap-2">
                  <button type="button" disabled={Boolean(busy)} onClick={() => setPreview(null)} className="rounded-xl border border-slate-300 px-4 py-2 font-semibold">Cancel</button>
                  <button type="button" disabled={Boolean(busy)} onClick={confirmSend} className="rounded-xl bg-blue-800 px-4 py-2 font-semibold text-white disabled:opacity-50">{busy === "send" ? "Queueing..." : "Confirm Send"}</button>
                </div>
              </>}
            </dialog>
          </div>
          </div>
        </div>
      </main>
    </div>
  );
}
