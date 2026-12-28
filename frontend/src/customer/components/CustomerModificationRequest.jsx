import "./CustomerModificationRequest.css";
import { useEffect, useMemo, useState } from "react";
import useVisibleRefresh from "../../hooks/useVisibleRefresh";
import {
  FaCalendarAlt,
  FaCheckCircle,
  FaClock,
  FaMinus,
  FaPaperPlane,
  FaPlus,
  FaSyncAlt,
  FaTimesCircle,
} from "react-icons/fa";
import customerApi, {
  createModificationRequest,
  getCustomerModificationRequests,
} from "../../services/customerModificationService";
const REQUEST_TYPES = [
  { value: "SKIP_TIFFIN", label: "Skip Tiffin" },
  { value: "EXTRA_TIFFIN", label: "Extra Tiffin / Extra Item" },
  { value: "MEAL_MODIFICATION", label: "Modify Meal" },
];
const SKIP_MEALS = [
  { value: "LUNCH", label: "Lunch" },
  { value: "DINNER", label: "Dinner" },
  { value: "BOTH", label: "Lunch + Dinner" },
];
const PRODUCT_MEALS = [
  { value: "LUNCH", label: "Lunch" },
  { value: "DINNER", label: "Dinner" },
];
const MODIFY_MEALS = [
  { value: "LUNCH", label: "Lunch" },
  { value: "DINNER", label: "Dinner" },
  { value: "BOTH", label: "Lunch + Dinner" },
];
const STATUS_META = {
  PENDING: {
    label: "Pending",
    className: "bg-amber-100 text-amber-800",
    icon: FaClock,
  },
  APPROVED: {
    label: "Approved",
    className: "bg-green-100 text-green-800",
    icon: FaCheckCircle,
  },
  REJECTED: {
    label: "Rejected",
    className: "bg-red-100 text-red-800",
    icon: FaTimesCircle,
  },
  COMPLETED: {
    label: "Completed",
    className: "bg-blue-100 text-blue-800",
    icon: FaCheckCircle,
  },
};
const formatDate = (value) => {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleDateString("en-IN", {
    day: "2-digit",
    month: "short",
    year: "numeric",
  });
};
const getToday = () => {
  const now = new Date();
  const year = now.getFullYear();
  const month = String(now.getMonth() + 1).padStart(2, "0");
  const day = String(now.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};
const isProductRequest = (requestType) =>
  requestType === "EXTRA_TIFFIN" ||
  requestType === "MEAL_MODIFICATION";
const MEAL_QUERY = { LUNCH: "Lunch", DINNER: "Dinner", BOTH: "Both" };
const PLAN_LABELS = { Both: "Lunch + Dinner", Lunch: "Lunch", Dinner: "Dinner", Breakfast: "Breakfast" };
const paise = (price) => Math.round(Number(price || 0) * 100);
const rupees = (value) => "₹" + (value / 100).toFixed(2);
export default function CustomerModificationRequest() {
  const [requestDate, setRequestDate] = useState(getToday());
  const [requestType, setRequestType] = useState("SKIP_TIFFIN");
  const [meal, setMeal] = useState("LUNCH");
  const [description, setDescription] = useState("");
  const [menuItems, setMenuItems] = useState([]);
  const [planRates, setPlanRates] = useState(null);
  const [quantities, setQuantities] = useState({});
  const [menuError, setMenuError] = useState("");
  const [menuVersion, setMenuVersion] = useState(0);
  const [requests, setRequests] = useState([]);
  const [loadingRequests, setLoadingRequests] = useState(true);
  const [loadingMenu, setLoadingMenu] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const loadRequests = async (showRefresh = false, background = false) => {
    try {
      if (background) {
        const response = await getCustomerModificationRequests();
        setRequests(Array.isArray(response?.data) ? response.data : []);
        return;
      }
      if (showRefresh) {
        setRefreshing(true);
      } else {
        setLoadingRequests(true);
      }
      setError("");
      const response = await getCustomerModificationRequests();
      setRequests(
        Array.isArray(response?.data) ? response.data : []
      );
    } catch (err) {
      if (background) return;
      console.error(
        "Customer modification requests error:",
        err
      );
      setError(
        err?.response?.data?.message ||
          "Unable to load your modification requests."
      );
    } finally {
      if (!background) {
        setLoadingRequests(false);
        setRefreshing(false);
      }
    }
  };
  useEffect(() => {
    loadRequests();
  }, []);
  useVisibleRefresh(() => loadRequests(false, true), 15000, {
    immediate: false,
    enabled: !loadingRequests && !refreshing && !submitting && requests.some((request) => request.status === "PENDING"),
  });
  useEffect(() => {
    if (requestType === "EXTRA_TIFFIN") {
      setMeal((currentMeal) =>
        currentMeal === "BOTH" ? "LUNCH" : currentMeal
      );
    }
  }, [requestType]);
  useEffect(() => { setQuantities({}); }, [requestType, meal]);
  // Rates belong to one customer, meal and service date, so any change loads them again.
  useEffect(() => {
    setMenuItems([]);
    setPlanRates(null);
    setMenuError("");
    if (!isProductRequest(requestType) || !requestDate || (requestType === "EXTRA_TIFFIN" && meal === "BOTH")) {
      setLoadingMenu(false);
      return;
    }
    const controller = new AbortController();
    setLoadingMenu(true);
    customerApi.get("/customer-portal/modification-products", {
      params: { meal: MEAL_QUERY[meal], date: requestDate, type: requestType },
      signal: controller.signal,
    }).then(({ data }) => {
      setMenuItems(Array.isArray(data?.data) ? data.data : []);
      setPlanRates(data?.plan || null);
    }).catch((err) => {
      if (!controller.signal.aborted) setMenuError(err?.response?.data?.message || "Unable to load products and rates.");
    }).finally(() => {
      if (!controller.signal.aborted) setLoadingMenu(false);
    });
    return () => controller.abort();
  }, [requestType, meal, requestDate, menuVersion]);
  const requestTypeLabel = useMemo(() => {
    return (
      REQUEST_TYPES.find(
        (item) => item.value === requestType
      )?.label || requestType
    );
  }, [requestType]);
  const selectedItems = menuItems.filter((item) => quantities[item._id] > 0)
    .map((item) => ({ ...item, quantity: quantities[item._id], linePaise: paise(item.price) * quantities[item._id] }));
  const tiffinItems = menuItems.filter((item) => item.itemKind === "tiffin");
  const extraItems = menuItems.filter((item) => item.itemKind !== "tiffin");
  const subtotal = (tiffin) => selectedItems.reduce((sum, item) => sum + ((item.itemKind === "tiffin") === tiffin ? item.linePaise : 0), 0);
  const updateQuantity = (id, delta) =>
    setQuantities((current) => ({ ...current, [id]: Math.max(0, (current[id] || 0) + delta) }));
  // Says why a tiffin has no price instead of showing a guessed one.
  const rateMessages = planRates ? [...new Set(["Lunch", "Dinner"]
    .filter((name) => meal === "BOTH" || meal === name.toUpperCase())
    .map((name) => planRates[name.toLowerCase() + "Message"]).filter(Boolean))] : [];
  const handleSubmit = async (event) => {
    event.preventDefault();
    try {
      setSubmitting(true);
      setMessage("");
      setError("");
      if (
        isProductRequest(requestType) &&
        selectedItems.length === 0
      ) {
        setError(
          "Please select at least one product before submitting."
        );
        return;
      }
      await createModificationRequest({
        requestType,
        requestDate,
        meal,
        description: description.trim(),
        items: selectedItems.map((item) => ({
          menuItem: item._id,
          quantity: item.quantity,
          version: item.version || 0,
          expectedPaise: paise(item.price),
        })),
      });
      setMessage(
        `${requestTypeLabel} request submitted successfully.`
      );
      setDescription("");
      setQuantities({});
      await loadRequests(true);
    } catch (err) {
      console.error(
        "Create modification request error:",
        err
      );
      // A rate or product changed. Load it again so the customer reviews the new amount.
      if (err?.response?.status === 409) setMenuVersion((value) => value + 1);
      setError(
        err?.response?.data?.message ||
          "Unable to submit your modification request."
      );
    } finally {
      setSubmitting(false);
    }
  };
  return (
    <section className="customer-modification-page space-y-5">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="text-xs uppercase tracking-wider font-bold text-blue-600">
            Service Requests
          </p>
          <h3 className="mt-1 text-xl sm:text-2xl font-bold text-slate-900">
            Tiffin Modification Request
          </h3>
          <p className="mt-1 text-sm text-slate-500">
            Request a skip, extra tiffin, or meal modification.
          </p>
        </div>
        <button
          type="button"
          onClick={() => loadRequests(true)}
          disabled={refreshing}
          className="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-blue-300 hover:bg-blue-50 hover:text-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          <FaSyncAlt
            className={refreshing ? "animate-spin" : ""}
          />
          {refreshing ? "Refreshing..." : "Refresh"}
        </button>
      </div>
      {message && (
        <div className="rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">
          {message}
        </div>
      )}
      {error && (
        <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">
          {error}
        </div>
      )}
      <div className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <form onSubmit={handleSubmit} className="space-y-5">
          <div className="grid gap-4 md:grid-cols-2">
            <div>
              <label
                htmlFor="modification-request-date"
                className="mb-1.5 block text-sm font-semibold text-slate-700"
              >
                Request Date
              </label>
              <div className="relative">
                <FaCalendarAlt className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                <input
                  id="modification-request-date"
                  type="date"
                  value={requestDate}
                  min={getToday()}
                  onChange={(event) =>
                    setRequestDate(event.target.value)
                  }
                  required
                  disabled={submitting}
                  className="w-full rounded-xl border border-slate-200 bg-slate-50 py-3 pl-10 pr-3 text-sm font-medium text-slate-700 outline-none transition focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-100 disabled:opacity-60"
                />
              </div>
            </div>
            <div>
              <label
                htmlFor="modification-request-type"
                className="mb-1.5 block text-sm font-semibold text-slate-700"
              >
                Request Type
              </label>
              <select
                id="modification-request-type"
                value={requestType}
                onChange={(event) =>
                  setRequestType(event.target.value)
                }
                disabled={submitting}
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm font-medium text-slate-700 outline-none transition focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-100 disabled:opacity-60"
              >
                {REQUEST_TYPES.map((item) => (
                  <option
                    key={item.value}
                    value={item.value}
                  >
                    {item.label}
                  </option>
                ))}
              </select>
            </div>
            <div className="md:col-span-2">
              <label
                htmlFor="modification-meal"
                className="mb-1.5 block text-sm font-semibold text-slate-700"
              >
                Meal
              </label>
              <select
                id="modification-meal"
                value={meal}
                onChange={(event) =>
                  setMeal(event.target.value)
                }
                disabled={submitting}
                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm font-medium text-slate-700 outline-none transition focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-100 disabled:opacity-60"
              >
                {(requestType === "EXTRA_TIFFIN"
                  ? PRODUCT_MEALS
                  : requestType === "MEAL_MODIFICATION"
                    ? MODIFY_MEALS
                    : SKIP_MEALS
                ).map((item) => (
                  <option
                    key={item.value}
                    value={item.value}
                  >
                    {item.label}
                  </option>
                ))}
              </select>
              <p className="mt-1.5 text-xs text-slate-400">
                Lunch cutoff and dinner cutoff are controlled
                by the administrator.
              </p>
            </div>
          </div>
          {isProductRequest(requestType) && (
            <section aria-label="Products and rates" className="space-y-5 rounded-2xl border border-slate-200 bg-slate-50 p-3 sm:p-5">
              {loadingMenu ? (
                <p role="status" className="py-8 text-center text-sm text-slate-600">Loading your plan rates and items...</p>
              ) : menuError ? (
                <div role="alert" className="flex flex-wrap items-center justify-between gap-3 text-sm text-red-800">
                  {menuError}
                  <button type="button" className="rounded-lg border border-red-300 bg-white px-3 py-2 font-semibold" onClick={() => setMenuVersion((value) => value + 1)}>Try again</button>
                </div>
              ) : (
                <>
                  {planRates && (
                    <dl className="grid grid-cols-2 gap-3 rounded-xl border border-blue-200 bg-white p-3 text-sm lg:grid-cols-4">
                      {[
                        ["Your current plan", PLAN_LABELS[planRates.plan] || "Not active"],
                        ["Lunch rate", planRates.lunchPaise ? rupees(planRates.lunchPaise) : "Not available"],
                        ["Dinner rate", planRates.dinnerPaise ? rupees(planRates.dinnerPaise) : "Not available"],
                        ["Service date", planRates.day.split("-").reverse().join("/")],
                      ].map(([name, value]) => (
                        <div key={name} className="min-w-0"><dt className="text-xs text-slate-600">{name}</dt><dd className="font-bold text-slate-900">{value}</dd></div>
                      ))}
                    </dl>
                  )}
                  {[...(requestType === "EXTRA_TIFFIN" ? [["Extra Tiffins", tiffinItems]] : []), ["Extra Items", extraItems]].map(([title, items]) => (
                    <section key={title}>
                      <h4 className="font-bold text-slate-900">{title}</h4>
                      {items === tiffinItems && rateMessages.map((text) => (
                        <p key={text} role="status" className="mt-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{text}</p>
                      ))}
                      {!items.length && !(items === tiffinItems && rateMessages.length) && (
                        <p className="mt-2 text-sm text-slate-600">None available for this meal.</p>
                      )}
                      {items.length > 0 && (
                        <ul className="mt-2 grid gap-2 lg:grid-cols-2">
                          {items.map((item) => {
                            const quantity = quantities[item._id] || 0;
                            return (
                              <li key={item._id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-3 [overflow-wrap:anywhere]">
                                <div className="min-w-0 flex-1 basis-36">
                                  <strong className="block text-sm text-slate-900">{item.name}</strong>
                                  {item.description && <span className="block text-xs text-slate-600">{item.description}</span>}
                                  <span className="text-sm font-bold text-blue-700">{rupees(paise(item.price))} / {item.unit || "item"}</span>
                                  {item.rateSource === "plan" && <span className="ml-2 inline-block rounded bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-800">Your Plan Rate</span>}
                                </div>
                                {quantity === 0 ? (
                                  <button type="button" aria-label={"Add " + item.name} disabled={submitting} onClick={() => updateQuantity(item._id, 1)}
                                    className="inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-blue-600 px-4 text-sm font-bold text-white hover:bg-blue-700 disabled:opacity-60"><FaPlus aria-hidden="true" />Add</button>
                                ) : (
                                  <div className="flex items-center gap-1 rounded-xl border border-blue-200 bg-blue-50 p-1">
                                    <button type="button" aria-label={"Decrease " + item.name} disabled={submitting} onClick={() => updateQuantity(item._id, -1)}
                                      className="flex h-11 w-11 items-center justify-center rounded-lg bg-white text-blue-700"><FaMinus aria-hidden="true" /></button>
                                    <span aria-live="polite" className="min-w-8 text-center text-sm font-bold text-slate-900">{quantity}</span>
                                    <button type="button" aria-label={"Increase " + item.name} disabled={submitting} onClick={() => updateQuantity(item._id, 1)}
                                      className="flex h-11 w-11 items-center justify-center rounded-lg bg-blue-600 text-white"><FaPlus aria-hidden="true" /></button>
                                  </div>
                                )}
                              </li>
                            );
                          })}
                        </ul>
                      )}
                    </section>
                  ))}
                  {selectedItems.length > 0 && (
                    <section aria-label="Amount summary" className="rounded-xl border border-blue-200 bg-white p-3 text-sm sm:p-4">
                      <ul className="space-y-2">
                        {selectedItems.map((item) => (
                          <li key={item._id} className="flex flex-wrap justify-between gap-x-3 text-slate-700 [overflow-wrap:anywhere]">
                            <span>{item.name} <span className="text-slate-600">{item.quantity} &times; {rupees(paise(item.price))}</span></span>
                            <strong className="ml-auto text-slate-900">{rupees(item.linePaise)}</strong>
                          </li>
                        ))}
                      </ul>
                      <dl className="mt-3 space-y-1 border-t border-slate-200 pt-3">
                        {[...(requestType === "EXTRA_TIFFIN" ? [["Extra Tiffin subtotal", subtotal(true)]] : []), ["Extra Item subtotal", subtotal(false)]].map(([name, value]) => (
                          <div key={name} className="flex justify-between gap-3"><dt>{name}</dt><dd>{rupees(value)}</dd></div>
                        ))}
                        <div className="flex justify-between gap-3 text-base font-bold text-slate-900"><dt>Total Extra Amount</dt><dd>{rupees(subtotal(true) + subtotal(false))}</dd></div>
                      </dl>
                    </section>
                  )}
                </>
              )}
              <p className="text-xs text-slate-600">A pending request creates no charge and does not confirm delivery.</p>
            </section>
          )}
          <div>
            <label
              htmlFor="modification-description"
              className="mb-1.5 block text-sm font-semibold text-slate-700"
            >
              Reason or Instructions (optional)
            </label>
            <textarea
              id="modification-description"
              value={description}
              onChange={(event) =>
                setDescription(event.target.value)
              }
              maxLength={1000}
              rows={4}
              placeholder="Enter your reason or additional details..."
              disabled={submitting}
              className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm text-slate-700 outline-none transition focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-100 disabled:opacity-60"
            />
            <p className="mt-1 text-right text-xs text-slate-400">
              {description.length}/1000
            </p>
          </div>
          <div className="flex flex-col gap-3 rounded-2xl border border-blue-100 bg-blue-50 p-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <p className="text-sm font-semibold text-blue-800">
                Before submitting
              </p>
              <p className="mt-1 text-xs text-blue-600">
                Requests are reviewed by OM Tiffin Service.
                Cutoff rules are checked automatically.
              </p>
            </div>
            <button
              type="submit"
              disabled={submitting || loadingMenu}
              className="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
            >
              <FaPaperPlane />
              {submitting
                ? "Submitting..."
                : "Submit Request"}
            </button>
          </div>
        </form>
      </div>
      <div className="rounded-3xl border border-slate-200 bg-white shadow-sm overflow-hidden">
        <div className="border-b border-slate-100 p-5 sm:p-6">
          <p className="text-xs uppercase tracking-wider font-bold text-blue-600">
            History
          </p>
          <h4 className="mt-1 text-lg sm:text-xl font-bold text-slate-900">
            My Modification Requests
          </h4>
        </div>
        {loadingRequests ? (
          <div className="py-12 text-center text-sm text-slate-500">
            Loading your requests...
          </div>
        ) : requests.length === 0 ? (
          <div className="px-5 py-12 text-center">
            <p className="font-semibold text-slate-700">
              No requests yet
            </p>
            <p className="mt-1 text-sm text-slate-400">
              Your submitted modification requests will
              appear here.
            </p>
          </div>
        ) : (
          <div className="divide-y divide-slate-100">
            {requests.map((request) => {
              const status =
                STATUS_META[request.status] ||
                STATUS_META.PENDING;
              const StatusIcon = status.icon;
              return (
                <div
                  key={request._id}
                  className="p-5 sm:p-6"
                >
                  <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-bold text-slate-800">
                          {REQUEST_TYPES.find(
                            (item) =>
                              item.value ===
                              request.requestType
                          )?.label ||
                            request.requestType}
                        </span>
                        <span
                          className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold ${status.className}`}
                        >
                          <StatusIcon />
                          {status.label}
                        </span>
                      </div>
                      <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-500">
                        <span>TIF-{request._id.slice(-8).toUpperCase()}</span>
                        <span>
                          Date:{" "}
                          <strong className="text-slate-700">
                            {formatDate(
                              request.requestDate
                            )}
                          </strong>
                        </span>
                        <span>
                          Meal:{" "}
                          <strong className="text-slate-700">
                            {[
                              ...SKIP_MEALS,
                              ...MODIFY_MEALS,
                            ].find(
                              (item) =>
                                item.value ===
                                request.meal
                            )?.label ||
                              request.meal ||
                              "—"}
                          </strong>
                        </span>
                      </div>
                      {request.postedExtras && (
                        <p className="mt-3 rounded-xl bg-green-50 p-3 text-sm text-green-900">
                          Extras confirmed: <strong>&#8377;{(request.postedExtras.totalPaise / 100).toFixed(2)}</strong>
                          {request.postedExtras.version > 1 && request.postedExtras.lines.map((line, index) => (
                            <span key={index} className="block">{line.name}: {line.quantity} of {line.approvedQuantity} approved</span>
                          ))}
                          <span className="block text-xs">After approval, this is added to your wallet dues and shown as separate lines on your regular bill. It is charged once.</span>
                        </p>
                      )}
                      {Array.isArray(request.items) &&
                        request.items.length > 0 && (
                          <div className="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <p className="text-xs font-bold uppercase tracking-wide text-slate-500">
                              Products
                            </p>
                            <div className="mt-2 space-y-1.5">
                              {request.items.map(
                                (item, index) => (
                                  <div
                                    key={
                                      item.menuItem ||
                                      index
                                    }
                                    className="flex justify-between gap-3 text-sm"
                                  >
                                    <span className="font-medium text-slate-700">
                                      {item.name} &#215;{" "}
                                      {item.quantity} @ {rupees(paise(item.price))}
                                      {item.rateSource === "plan" && <span className="block text-xs text-slate-600">Your Plan Rate</span>}
                                    </span>
                                    <span className="font-bold text-slate-800">
                                      &#8377;
                                      {(
                                        Number(
                                          item.price || 0
                                        ) *
                                        Number(
                                          item.quantity ||
                                            0
                                        )
                                      ).toFixed(2)}
                                    </span>
                                  </div>
                                )
                              )}
                            </div>
                          </div>
                        )}
                      {request.description && (
                        <div className="mt-3 rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
                          {request.description}
                        </div>
                      )}
                      {request.adminRemark && (
                        <div className="mt-3 rounded-xl border border-blue-100 bg-blue-50 p-3 text-sm text-blue-800">
                          <span className="font-bold">
                            Admin Remark:
                          </span>{" "}
                          {request.adminRemark}
                        </div>
                      )}
                    </div>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </div>
    </section>
  );
}
