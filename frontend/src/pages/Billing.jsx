import {printWithSavedDesign} from "../services/documentPrintService";
import api from "../services/api";
import { notify, confirmAction } from "../services/notifications";
import { useEffect, useState, useRef } from "react";
import QRCode from "react-qr-code";
import { useReactToPrint } from "react-to-print";
import { FaUsers, FaFileInvoice, FaCalendarAlt, FaMoneyBillWave } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import { Wheat, Cookie, Soup, Salad, Candy, UtensilsCrossed, ReceiptText, CalendarDays, Phone, MapPin } from "lucide-react";
const loadPdfRenderer = () => import("html2pdf.js").then(module => module.default);

import logo from "../assets/logo.png";
import BillExtras from "../components/BillExtras";

import { getCustomersForEntry } from "../services/dailyEntryService";
import {
  generateBill,
  sendBillWhatsApp,
  sendAllBillsWhatsApp,
  downloadBillPdf,
} from "../services/billService";

export default function Billing() {

  // =====================================
// EXTRA ITEM SYMBOL
// =====================================

const getExtraItemSymbol = (itemName) => {
  const name = String(itemName || "").trim().toLowerCase();
  const symbols = {
    roti: Wheat,
    papad: Cookie,
    curd: Soup,
    rice: Soup,
    sabji: Salad,
    sweet: Candy,
  };
  const Icon = symbols[name] || UtensilsCrossed;
  return <Icon size={18} className="inline-block align-middle mr-1" />;
};

  // =====================================
  // STATES
  // =====================================

  const [customers, setCustomers] = useState([]);

  const [customer, setCustomer] = useState("");

  const [month, setMonth] = useState(
    new Date().getMonth() + 1
  );

  const [year, setYear] = useState(
    new Date().getFullYear()
  );

  const [cycle, setCycle] = useState("1");

  const [bill, setBill] = useState(null);
  const [bulkBill, setBulkBill] = useState(null);
  const [sendingBill, setSendingBill] = useState(false);
  const [bulkGenerating, setBulkGenerating] = useState(false);
  const [generatingBill, setGeneratingBill] = useState(false);
  const [actionsCompleted, setActionsCompleted] = useState(false);

const [progress, setProgress] = useState(0);

const [completed, setCompleted] = useState(0);

const [totalCustomers, setTotalCustomers] = useState(0);


  const billRef = useRef(null);

  // =====================================
  // PRINT
  // =====================================

  const handleLegacyPrint = useReactToPrint({
    contentRef: billRef,
    documentTitle: `Bill-${month}-${year}`,
  });

  const handlePrint = () => printWithSavedDesign("bill", bill?._id, handleLegacyPrint);

  // =====================================
  // LOAD CUSTOMERS
  // =====================================

  useEffect(() => {

    loadCustomers();

  }, []);

  const loadCustomers = async () => {

    try {

      const res = await getCustomersForEntry();

      setCustomers(res.data || []);

    } catch (error) {

      console.log(error);

    }

  };

 // =====================================
// GENERATE BILL
// =====================================

const handleGenerate = async () => {
  if (!customer) {
    notify("Please Select Customer");
    return;
  }

  try {
    setGeneratingBill(true);

    const res = await generateBill({
      customer,
      month,
      year,
      cycle,
    });

    const generatedBill = res.data;
    setBill(generatedBill);
    if (Number(generatedBill.pendingAmount)<=0) {
      notify("Bill saved. WhatsApp skipped because the balance is settled.");
      return;
    }
    if (!await confirmAction("Queue invoice "+generatedBill.invoiceNo+" for one customer on WhatsApp? Payable INR "+Number(generatedBill.pendingAmount).toFixed(2)+". Utility charges may apply.")) return;

setActionsCompleted(false);

await new Promise((resolve) =>
  setTimeout(resolve, 1000)
);

const pdfBlob = await createBulkPdf(
  generatedBill
);

// Preserve the generated preview after the temporary PDF render.
setBill(generatedBill);

    const formData = new FormData();

    formData.append(
      "pdf",
      pdfBlob,
      `OM-Tiffin-${generatedBill.invoiceNo}.pdf`
    );

    formData.append(
      "billId",
      generatedBill._id
    );

    const result = await sendBillWhatsApp(formData);
    notify(result.message);
  } catch (error) {
    if (error.response?.data?.message === "No meals found for selected billing cycle.") {
      try {
        const review = await sendAllBillsWhatsApp({customer,month,year,cycle,prepareOnly:true});
        if (review.completed && await confirmAction("Queue " + review.completed + " previous outstanding invoice(s)?")) {
          for (const row of review.completedCustomers) await api.post("/bills/retry/" + row.billId, {});
          notify("Prior invoices queued.");
        } else if (!review.completed) notify(review.failedCustomers[0]?.reason || "No payable bills.");
      } catch (failure) { notify(failure.response?.data?.message || "Check bill delivery status."); }
      return;
    }
    notify(
      error.response?.data?.message ||
      error.message ||
      "Failed to generate bill."
    );
  } finally {
    setGeneratingBill(false);
  }
};

// =====================================
// GENERATE ALL BILLS
// =====================================

const handleGenerateAllBills = async () => {
  if (bulkGenerating || !await confirmAction("Generate missing bills for this cycle, including inactive customers with meals? Existing bills will be preserved.")) return;
  setBulkGenerating(true);
  setProgress(0);
  setCompleted(0);
  setTotalCustomers(customers.length);
  try {
    const review = await sendAllBillsWhatsApp({month,year,cycle,prepareOnly:true});
    const reasons = [...review.skippedCustomers,...review.failedCustomers].map(row => row.customer + ": " + row.reason);
    const summary = review.completed + " eligible bills including prior balances. " + review.skipped + " skipped. " + review.failed + " need review.";
    if (!review.completed) return notify([summary,...reasons].join("\n"));
    if (!await confirmAction([summary,"Queue these invoices on WhatsApp?",...reasons].join("\n"))) return;
    let queued=0, done=0;
    setTotalCustomers(review.completed);
    for (const row of review.completedCustomers) {
      try {
        const {data} = await api.post("/bills/retry/" + row.billId, {});
        if (data.data?.queued) queued++;
        else reasons.push(row.customer + ": " + data.message);
      } catch (error) {
        reasons.push(row.customer + ": " + (error.response?.data?.message || "Status unknown. Check delivery before retrying."));
      }
      setCompleted(++done);
      setProgress(Math.round(done * 100 / review.completed));
    }
    notify([queued + " queued of " + done + " reviewed bills.",...reasons].join("\n"));
  } catch (error) {
    notify(error.response?.data?.message || "Could not prepare bills.");
  } finally {
    setBulkGenerating(false);
  }
};
  // BILLING PERIOD
  // =====================================

  const getBillingPeriod = () => {

    if (cycle === "1") {

      return "1 - 15";

    }

    return "16 - End";

  };

  // =====================================
// CUSTOMER DATA
// =====================================

const customerId =
  typeof bill?.customer === "object"
    ? bill?.customer?._id
    : bill?.customer || customer;

const customerData =
  customers.find(
    (c) =>
      String(c._id) === String(customerId)
  );

console.log("Customer ID:", customerId);
console.log("Customer Data:", customerData);

const getPdfOptions = () => ({
  margin: 2,

  filename: `OM-Tiffin-${bill?.invoiceNo || "Bill"}.pdf`,

  image: {
    type: "jpeg",
    quality: 0.9,
  },

  html2canvas: {
    // Export using the desktop layout, regardless of the phone's viewport.
    x: 0,
    y: 0,
    windowWidth: 1280,
    windowHeight: 1800,
    scrollX: 0,
    scrollY: 0,
    scale: 1,

    useCORS: true,

    logging: false,

    onclone: (clonedDocument) => {
      // Native screen styles must not change the invoice sent to customers.
      clonedDocument.body.removeAttribute("data-om-native");
      clonedDocument.body.removeAttribute("data-om-app-path");
      clonedDocument.body.classList.remove("om-app-home-visible");
      const exportContainer = clonedDocument.querySelector(".html2pdf__container");
      if (exportContainer) {
        Object.assign(exportContainer.style, {left:"0", right:"auto", top:"0", margin:"0"});
      }
      const clonedBill = clonedDocument.querySelector(
        '[data-pdf-bill="true"]'
      );

      if (!clonedBill) return;

      const elements = [
        clonedBill,
        ...clonedBill.querySelectorAll("*"),
      ];

      elements.forEach((element) => {
        const computedStyle =
          clonedDocument.defaultView.getComputedStyle(
            element
          );

        const color = computedStyle.color;
        const backgroundColor =
          computedStyle.backgroundColor;
        const borderColor =
          computedStyle.borderColor;

        if (
          color &&
          color.includes("oklch")
        ) {
          element.style.color = "#374151";
        }

        if (
          backgroundColor &&
          backgroundColor.includes("oklch")
        ) {
          element.style.backgroundColor =
            "#ffffff";
        }

        if (
          borderColor &&
          borderColor.includes("oklch")
        ) {
          element.style.borderColor =
            "#d1d5db";
        }
      });
    },
  },

  jsPDF: {
    unit: "mm",
    format: "a4",
    orientation: "portrait",
  },

  pagebreak: {
  mode: ["css", "legacy"],
},
});

const customBillPdf = async (id) => {
  const settings = await api.get('/document-design');
  if (settings.data.data.bill.enabled) return (await downloadBillPdf(id)).data;
  return null;
};
const createBillPdf = async () => {
  if (!bill || !billRef.current) {
    throw new Error("Generate a bill before creating the PDF.");
  }

  const custom = await customBillPdf(bill._id);
  if (custom) return custom;
  const html2pdf = await loadPdfRenderer();
  return html2pdf()
    .set(getPdfOptions())
    .from(billRef.current)
    .toPdf()
    .outputPdf("blob");
};

const createBulkPdf = async (customerBill) => {
  const custom = await customBillPdf(customerBill._id);
  if (custom) return custom;
  const oldBill = bill;

  setBill(customerBill);

  await new Promise((resolve) =>
    setTimeout(resolve, 1000)
  );

  const html2pdf = await loadPdfRenderer();
  const pdfBlob = await html2pdf()
    .set({
      ...getPdfOptions(),
      filename: `OM-Tiffin-${customerBill.invoiceNo}.pdf`,
    })
    .from(billRef.current)
    .toPdf()
    .outputPdf("blob");

  setBill(oldBill);

  return pdfBlob;
};

const handleDownloadPdf = async () => {
  try {
    const blob = await createBillPdf();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url; link.download = `OM-Tiffin-${bill.invoiceNo}.pdf`;
    document.body.appendChild(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000);

    setActionsCompleted(true);

  } catch (error) {
    console.error("PDF Download Error:", error);

    notify("Failed to create PDF.");
  }
};

const handleSendBillWhatsApp = async () => {
  if (!bill?._id) {
    notify("Please generate the bill first.");
    return;
  }

  if (!customerData?.phone) {
    notify("Customer phone number not found.");
    return;
  }

  try {
    if (!await confirmAction("Queue invoice "+bill.invoiceNo+" for this customer on WhatsApp? Utility charges may apply.")) return;
    setSendingBill(true);

    const pdfBlob = await createBillPdf();

    const formData = new FormData();

    formData.append(
      "pdf",
      pdfBlob,
      `OM-Tiffin-${bill.invoiceNo}.pdf`
    );

    formData.append(
      "billId",
      bill._id
    );

    const result =
  await sendBillWhatsApp(formData);

setActionsCompleted(true);

notify(
  result?.message ||
  "Bill PDF sent successfully on WhatsApp."
);
  } catch (error) {
    console.error(
      "WhatsApp Bill Error:",
      error
    );

    notify(
      error.response?.data?.message ||
      error.message ||
      "Failed to send bill on WhatsApp."
    );
  } finally {
    setSendingBill(false);
  }
};

const handleWhatsAppShare = () => {
  const phone =
    customerData?.phone ||
    customerData?.mobile ||
    bill?.phone ||
    bill?.customer?.phone;

  if (!phone) {
    notify("Customer phone number not found.");
    return;
  }

  const cleanPhone = String(phone).replace(/\D/g, "");

  const whatsappPhone =
    cleanPhone.length === 10
      ? `91${cleanPhone}`
      : cleanPhone.startsWith("91")
      ? cleanPhone
      : `91${cleanPhone}`;

  const message = `OM TIFFIN SERVICE

Hello ${customerData?.customerName || bill?.customerName || ""},

Your invoice details:

Invoice: ${bill?.invoiceNo || "-"}
Month: ${bill?.month || month}/${bill?.year || year}
Total Amount: Rs. ${bill?.totalAmount || 0}
Paid Amount: Rs. ${bill?.paidAmount || 0}
Pending Amount: Rs. ${bill?.pendingAmount || 0}

Thank you for choosing OM TIFFIN SERVICE.`;

  window.open(
    `https://wa.me/${whatsappPhone}?text=${encodeURIComponent(message)}`,
    "_blank"
  );
setActionsCompleted(true);
};
  // =====================================
  // UI
  // =====================================

  return (

    <div className="min-h-screen bg-slate-100 p-4 lg:p-8">

      <div className="max-w-7xl mx-auto">

        {/* Header */}

        <div className="mb-8">

          <h1 className="text-3xl font-bold text-slate-800">

            <ReceiptText className="inline-block mr-2" size={22} />Billing Management

          </h1>

          <p className="text-gray-500 mt-2">

            Generate professional invoices for customers.

          </p>

        </div>

        {/* Summary Cards */}

        <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-6 mb-8">

          <div className="bg-white rounded-2xl shadow-lg p-6">

            <div className="flex justify-between items-center">

              <div>

                <p className="text-gray-500">

                  Customers

                </p>

                <h2 className="text-3xl font-bold">

                  {customers.length}

                </h2>

              </div>

              <FaUsers className="text-4xl text-blue-600"/>

            </div>

          </div>

          <div className="bg-white rounded-2xl shadow-lg p-6">

            <div className="flex justify-between items-center">

              <div>

                <p className="text-gray-500">

                  Month

                </p>

                <h2 className="text-3xl font-bold">

                  {month}

                </h2>

              </div>

              <FaCalendarAlt className="text-4xl text-orange-500"/>

            </div>

          </div>

          <div className="bg-white rounded-2xl shadow-lg p-6">

            <div className="flex justify-between items-center">

              <div>

                <p className="text-gray-500">

                  Year

                </p>

                <h2 className="text-3xl font-bold">

                  {year}

                </h2>

              </div>

              <FaFileInvoice className="text-4xl text-green-600"/>

            </div>

          </div>

          <div className="bg-white rounded-2xl shadow-lg p-6">

            <div className="flex justify-between items-center">

              <div>

                <p className="text-gray-500">

                  Status

                </p>

                <h2 className="text-xl font-bold">

                  {bill ? bill.status : "Ready"}

                </h2>

              </div>

              <FaMoneyBillWave className="text-4xl text-purple-600"/>

            </div>

          </div>

        </div>

        {/* Billing Form */}

        <div className="bg-white rounded-2xl shadow-lg p-6">

          <h2 className="text-2xl font-bold mb-6">

            Generate New Bill

          </h2>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">

            {/* Customer */}

            <div>

              <label className="block mb-2 font-semibold">
                Customer
              </label>

              <select
                value={customer}
                onChange={(e) => setCustomer(e.target.value)}
                className="w-full border rounded-xl p-3 focus:ring-2 focus:ring-blue-500 outline-none"
              >

                <option value="">
                  Select Customer
                </option>

                {customers.map((c) => (

                  <option
                    key={c._id}
                    value={c._id}
                  >

                    {c.customerName}

                  </option>

                ))}

              </select>

            </div>

            {/* Month */}

            <div>

              <label className="block mb-2 font-semibold">
                Month
              </label>

              <select
                value={month}
                onChange={(e) => setMonth(Number(e.target.value))}
                className="w-full border rounded-xl p-3 focus:ring-2 focus:ring-blue-500 outline-none"
              >

                {Array.from({ length: 12 }, (_, i) => (

                  <option
                    key={i + 1}
                    value={i + 1}
                  >

                    {new Date(0, i).toLocaleString("default", {
                      month: "long",
                    })}

                  </option>

                ))}

              </select>

            </div>

            {/* Year */}

            <div>

              <label className="block mb-2 font-semibold">
                Year
              </label>

              <input
                type="number"
                value={year}
                onChange={(e) => setYear(Number(e.target.value))}
                className="w-full border rounded-xl p-3 focus:ring-2 focus:ring-blue-500 outline-none"
              />

            </div>

            {/* Cycle */}

            <div>

              <label className="block mb-2 font-semibold">
                Billing Cycle
              </label>

              <select
                value={cycle}
                onChange={(e) => setCycle(e.target.value)}
                className="w-full border rounded-xl p-3 focus:ring-2 focus:ring-blue-500 outline-none"
              >

                <option value="1">
                  1 - 15
                </option>

                <option value="2">
                  16 - End
                </option>

              </select>

            </div>

          </div>

{/* Generate Buttons */}

<div className="mt-8">

  <div className="flex flex-wrap gap-4">

   <button
  onClick={handleGenerate}
  disabled={generatingBill}
  className="bg-blue-700 hover:bg-blue-800 disabled:opacity-60 disabled:cursor-not-allowed text-white px-8 py-3 rounded-xl flex items-center gap-2"
>
  {generatingBill && (
    <div className="w-5 h-5 border-2 border-white border-t-transparent rounded-full animate-spin"></div>
  )}

  {generatingBill
    ? "Generating..."
    : "Generate Bill"}
</button>

    <button
      onClick={handleGenerateAllBills}
      disabled={bulkGenerating}
      className="bg-red-600 hover:bg-red-700 disabled:opacity-60 disabled:cursor-not-allowed text-white px-8 py-3 rounded-xl font-bold"
    >
      {bulkGenerating
        ? "Generating..."
        : "Generate All Bills"}
    </button>

  </div>

  {/* Progress Bar */}

  {bulkGenerating && (

    <div className="mt-6">

      <div className="flex justify-between mb-2 font-semibold">

        <span>
          {completed}/{totalCustomers} Customers
        </span>

        <span>
          {progress}%
        </span>

      </div>

      <div className="w-full bg-gray-200 rounded-full h-5 overflow-hidden">

        <div
          className="bg-green-600 h-5 rounded-full transition-all duration-300"
          style={{
            width: `${progress}%`,
          }}
        />

      </div>

    </div>

  )}

</div>

        </div>

        {bill && (
          <div className="my-5 flex flex-wrap gap-3 print:hidden">
            <button type="button" onClick={handlePrint} disabled={generatingBill || bulkGenerating} className="rounded-xl border border-blue-200 bg-white px-5 py-3 font-bold text-blue-700 hover:bg-blue-50">Print Invoice</button>
            <button type="button" onClick={handleDownloadPdf} disabled={generatingBill || bulkGenerating} className="rounded-xl bg-blue-700 px-5 py-3 font-bold text-white hover:bg-blue-800">Download PDF</button>
            <button type="button" onClick={handleSendBillWhatsApp} disabled={sendingBill || generatingBill || bulkGenerating} className="rounded-xl bg-green-700 px-5 py-3 font-bold text-white hover:bg-green-800 disabled:opacity-60">{sendingBill ? "Sending..." : "Send Invoice PDF"}</button>
          </div>
        )}

        {/* Invoice */}
                {bill && (

          <div
  ref={billRef}
  data-pdf-bill="true"
  className="bg-white mt-8 p-4 max-w-none"
  style={{
    width: "210mm",
    minHeight: "297mm",
    margin: "0 auto",
    background: "#ffffff",
  }}
>

            {/* Invoice Header */}

            <div className="flex flex-col md:flex-row justify-between items-center border-b pb-6">

              <div className="flex items-center gap-4">

                <img
                  src={logo}
                  alt="OM Tiffin"
                  className="w-20 h-20 rounded-full border"
                />

                <div>

                  <h1 className="text-3xl font-bold text-blue-700">

                    OM TIFFIN SERVICE

                  </h1>

                  <p className="text-gray-500">

                    Healthy • Fresh • Homemade

                  </p>

                </div>

              </div>

              <div className="text-right mt-6 md:mt-0">

                <h2 className="text-2xl font-bold">

                  TAX INVOICE

                </h2>

                <p>

                  Invoice :
                  <strong>

                    {bill.invoiceNo}

                  </strong>

                </p>

                <p>

                  Date :
                  {" "}
                  {new Date().toLocaleDateString()}

                </p>

              </div>

            </div>

            {/* Customer Details */}

            <div className="grid grid-cols-1 md:grid-cols-2 gap-8 mt-8">

              <div>

                <h3 className="font-bold text-lg mb-3">

                  Customer Details

                </h3>

                <p>

                  <strong>Name :</strong>

                  {" "}

                  {customerData?.customerName}

                </p>

               <p>
  <strong>Mobile :</strong>{" "}
  {customerData?.phone || "-"}
</p>
                <p>

                  <strong>Address :</strong>

                  {" "}

                  {customerData?.address}

                </p>

              </div>

              <div>

                <h3 className="font-bold text-lg mb-3">

                  Billing Details

                </h3>

                <p>

                  <strong>Month :</strong>

                  {" "}

                  {month}

                </p>

                <p>

                  <strong>Year :</strong>

                  {" "}

                  {year}

                </p>

                <p>

                  <strong>Period :</strong>

                  {" "}

                  {getBillingPeriod()}

                </p>

              </div>

            </div>

          {/* Date Wise Meals Table */}

<div className="mt-8">

  <h3 className="text-2xl font-bold text-slate-800 mb-5">
    <CalendarDays className="inline-block mr-2" size={22} />Date-wise Meal Details
  </h3>

  <table className="w-full border border-gray-300 text-xs">

    <thead className="bg-blue-700 text-white">

      <tr>

        <th className="border px-3 py-3 whitespace-nowrap">
          Date
        </th>

        <th className="border px-3 py-3 whitespace-nowrap">
          Breakfast
        </th>

        <th className="border px-3 py-3 whitespace-nowrap">
          Lunch
        </th>

        <th className="border px-3 py-3 whitespace-nowrap">
          Dinner
        </th>

        <th className="border px-3 py-3">
          Extra Item
        </th>

        <th className="border px-3 py-3 whitespace-nowrap">
          Extra Amount
        </th>

        <th className="border px-3 py-3 whitespace-nowrap">
          Total
        </th>

      </tr>

    </thead>

    <tbody>

      {bill.dailyDetails && bill.dailyDetails.length > 0 ? (

        bill.dailyDetails.map((day, index) => {

          const date = new Date(day.date).toLocaleDateString(
            "en-IN",
            {
              day: "2-digit",
              month: "2-digit",
              year: "numeric",
            }
          );

          const extraItems = Array.isArray(day.extraItems)
            ? day.extraItems
            : [];

          return (

            <tr
              key={index}
              className="hover:bg-slate-50"
            >

              {/* Date */}

              <td className="border px-3 py-4 font-semibold whitespace-nowrap">

                {date}

              </td>

              {/* Breakfast */}

              <td className="border px-3 py-4 text-center">

                {Number(day.breakfastQty || 0) > 0 ? (

                  <div>

                    <div className="font-semibold">
                      {day.breakfastQty} × ₹
                      {day.breakfastAmount /
                        Number(day.breakfastQty || 1)}
                    </div>

                    <div className="text-green-600 font-bold">
                      ₹{day.breakfastAmount || 0}
                    </div>

                  </div>

                ) : (

                  <span className="text-gray-400">
                    —
                  </span>

                )}

              </td>

              {/* Lunch */}

              <td className="border px-3 py-4 text-center">

                {Number(day.lunchQty || 0) > 0 ? (

                  <div>

                    <div className="font-semibold">
                      {day.lunchQty} × ₹
                      {day.lunchAmount /
                        Number(day.lunchQty || 1)}
                    </div>

                    <div className="text-green-600 font-bold">
                      ₹{day.lunchAmount || 0}
                    </div>

                  </div>

                ) : (

                  <span className="text-gray-400">
                    —
                  </span>

                )}

              </td>

              {/* Dinner */}

              <td className="border px-3 py-4 text-center">

                {Number(day.dinnerQty || 0) > 0 ? (

                  <div>

                    <div className="font-semibold">
                      {day.dinnerQty} × ₹
                      {day.dinnerAmount /
                        Number(day.dinnerQty || 1)}
                    </div>

                    <div className="text-green-600 font-bold">
                      ₹{day.dinnerAmount || 0}
                    </div>

                  </div>

                ) : (

                  <span className="text-gray-400">
                    —
                  </span>

                )}

              </td>

              {/* Extra Item */}

              <td className="border px-3 py-4">

                {extraItems.length > 0 ? (

                  <div className="space-y-1">

                    {extraItems.map((item, itemIndex) => (

                      <div
                        key={itemIndex}
                        className="font-medium"
                      >
{getExtraItemSymbol(item.description)}{" "}
{item.description || "Extra Item"}

                      </div>

                    ))}

                  </div>

                ) : (

                  <span className="text-gray-400">
                    —
                  </span>

                )}

              </td>

              {/* Extra Amount */}

              <td className="border px-3 py-4 text-right">

                {Number(day.extraAmount || 0) > 0 ? (

                  <span className="font-bold text-orange-600">
                    ₹{day.extraAmount}
                  </span>

                ) : (

                  <span className="text-gray-400">
                    ₹0
                  </span>

                )}

              </td>

              {/* Daily Total */}

              <td className="border px-3 py-4 text-right font-bold text-green-700 whitespace-nowrap">

                ₹{day.dailyTotal || 0}

              </td>

            </tr>

          );

        })

      ) : (

        <tr>

          <td
            colSpan="7"
            className="border px-4 py-8 text-center text-gray-500"
          >

            No date-wise meal records found.

          </td>

        </tr>

      )}

      {/* Grand Total */}

      <tr className="bg-slate-100 font-bold">

        <td
          colSpan="6"
          className="border px-4 py-4 text-right text-lg"
        >

          {bill.approvedExtras?.lines?.length ? "Regular Tiffin Subtotal" : "Grand Total"}

        </td>

        <td className="border px-4 py-4 text-right text-lg text-green-700">

          ₹{bill.approvedExtras?.lines?.length
            ? (Math.round((Number(bill.totalAmount) - Number(bill.previousPendingAmount || 0)) * 100) - bill.approvedExtras.totalPaise) / 100
            : bill.totalAmount || 0}

        </td>

      </tr>

    </tbody>

  </table>

  <BillExtras bill={bill} />

</div>

{/* Payment Summary */}



<div className="grid md:grid-cols-2 gap-6 mt-8">

  <div className="bg-green-50 rounded-xl p-5">

    <h3 className="font-bold text-lg mb-4">

      Payment Summary

    </h3>

    <div className="space-y-2">

      <div className="flex justify-between">

        <span>Total Bill</span>

        <strong>

          ₹{bill.totalAmount}

        </strong>

      </div>

      <div className="flex justify-between">

        <span>Paid</span>

        <strong className="text-green-600">

          ₹{bill.paidAmount}

        </strong>

      </div>

      <div className="flex justify-between">

        <span>Pending</span>

        <strong className="text-red-600">

          ₹{bill.pendingAmount}

        </strong>

      </div>

    </div>

  </div>

  <div className="bg-blue-50 rounded-xl p-5">

    <h3 className="font-bold text-lg mb-4">

      Bill Status

    </h3>

    <div className="text-center">

      <span className="px-5 py-2 rounded-full bg-blue-700 text-white font-bold">

        {bill.status}

      </span>

    </div>

  </div>

</div>

{/* QR Section */}
{/* QR Section */}

<div className="grid grid-cols-2 gap-4 mt-6">

  {/* QR */}

  <div className="bg-white border rounded-2xl p-6 flex flex-col items-center">

    <h3 className="text-xl font-bold mb-4">

      Scan & Pay

    </h3>

    <QRCode
  value={`upi://pay?pa=malaybarochiya-5@oksbi&pn=OM Tiffin Service&am=${bill.pendingAmount}`}
  size={120}
/>

    <p className="mt-4 text-sm text-gray-500 text-center">

      Scan this QR using any UPI App

    </p>

  </div>

  {/* Bank Details */}

  <div className="bg-white border rounded-2xl p-6">

    <h3 className="text-xl font-bold mb-5">

      Payment Details

    </h3>

    <div className="space-y-3">

      <div className="flex justify-between">

        <span>UPI ID</span>

        <strong>

          malaybarochiya-5@oksbi

        </strong>

      </div>

      <div className="flex justify-between">

        <span>A/c No.</span>

        <strong>

          45073878066

        </strong>

      </div>

      <div className="flex justify-between">

        <span>Account Name</span>

        <strong>

          OM TIFFIN SERVICE

        </strong>

      </div>

      <div className="flex justify-between">

        <span>IFSC</span>

        <strong>

          SBIN0032214

        </strong>

      </div>

      <div className="flex justify-between">

        <span>Bank</span>

        <strong>

          State Bank of India

        </strong>

      </div>

    </div>

  </div>

</div>

{/* Terms */}

<div className="mt-10 bg-yellow-50 border border-yellow-300 rounded-2xl p-6">

  <h3 className="text-lg font-bold mb-3">

    Terms & Conditions

  </h3>

  <ul className="list-disc pl-5 space-y-2 text-gray-700">

    <li>

      Payment due within 7 days.

    </li>

    <li>

      Meals once delivered cannot be refunded.

    </li>

    <li>

      Contact OM Tiffin Service for any billing issue.

    </li>

  </ul>

</div>




{/* Footer */}

<div className="mt-12 border-t pt-8">

  <div className="grid grid-cols-1 md:grid-cols-2 gap-8">

    {/* Thank You */}

    <div>

      <h3 className="text-xl font-bold text-blue-700 mb-3">

        Thank You ❤️

      </h3>

      <p className="text-gray-600 leading-7">

        Thank you for choosing

        <strong> OM TIFFIN SERVICE </strong>

        We appreciate your trust and look forward to serving you with fresh,
        healthy and hygienic homemade meals every day.

      </p>

    </div>

    {/* Contact */}

    <div className="text-left md:text-right">

      <h3 className="text-xl font-bold mb-3">

        Contact Information

      </h3>

      <p>

        <Phone className="inline-block mr-2" size={17} />+91 70162 97983

      </p>

      

      <p>

        <MapPin className="inline-block mr-2" size={17} />Gandhinagar, Gujarat

      </p>

    </div>

  </div>

  {/* Copyright */}

  <div className="border-t mt-8 pt-5 text-center text-gray-500 text-sm">

    © 2026 OM TIFFIN SERVICE

    <br />

    Powered By OM Tiffin Management System

  </div>

</div>

{/* Close Invoice */}



          </div>

        )}



      </div>

    </div>

  );

}