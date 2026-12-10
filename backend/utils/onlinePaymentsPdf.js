const PDFDocument = require("pdfkit");

const currency = value => value == null ? "Unavailable" : "INR " + (value / 100).toFixed(2);
const date = new Intl.DateTimeFormat("en-IN", { timeZone: "Asia/Kolkata", dateStyle: "medium" });

module.exports = function onlinePaymentsPdf(report) {
  return new Promise((resolve, reject) => {
    const doc = new PDFDocument({ size: "A4", layout: "landscape", margin: 36 });
    const chunks = [];
    doc.on("data", chunk => chunks.push(chunk));
    doc.on("end", () => resolve(Buffer.concat(chunks)));
    doc.on("error", reject);
    const text = (value, x, y, width) => doc.text(String(value ?? "—"), x, y, { width, height: 15, ellipsis: true });
    const header = () => {
      doc.fillColor("#173975").font("Helvetica-Bold").fontSize(21).text("OM TIFFIN SERVICE", 36, 34);
      doc.fontSize(11).text("Online Payments Report", 36, 61);
      const period = date.format(report.from * 1000) + " to " + date.format(report.to * 1000 - 1);
      doc.fillColor("#334155").font("Helvetica").fontSize(9).text(
        period + " | " + report.basis + " dates (IST) | Generated " + date.format(report.generatedAt * 1000), 36, 78,
      );
      const filters = Object.entries(report.filters).filter(([, value]) => value).map(([key, value]) => key + "=" + value);
      text(filters.join(" | ") || "All transactions matching the date range", 36, 94, 764);
    };
    const table = (title, headings, widths, rows, start) => {
      let y = start;
      const top = () => {
        doc.fillColor("#173975").font("Helvetica-Bold").fontSize(11).text(title, 36, y);
        y += 18;
        doc.rect(36, y - 4, 770, 19).fill("#edf3ff");
        doc.fillColor("#173975").fontSize(8);
        let x = 40;
        headings.forEach((value, index) => { text(value, x, y, widths[index] - 6); x += widths[index]; });
        doc.font("Helvetica");
        y += 21;
      };
      top();
      rows.forEach((row, index) => {
        if (y > 539) { doc.addPage(); header(); y = 121; top(); }
        if (index % 2 === 1) doc.rect(36, y - 4, 770, 18).fill("#f8fafc");
        doc.fillColor("#111827").fontSize(8);
        let x = 40;
        row.forEach((value, column) => { text(value, x, y, widths[column] - 6); x += widths[column]; });
        y += 18;
      });
      return y;
    };
    header();
    const summary = report.summary;
    doc.fontSize(9).text(
      "Gross " + currency(summary.grossPaise) + "   |   Verified fees " + currency(summary.feePaise) +
      "   |   Known GST " + currency(summary.taxPaise) + "   |   Refunds " + currency(summary.refundedPaise), 36, 117,
    );
    doc.text("Known expected net " + currency(summary.expectedNetPaise) + "   |   Razorpay settlement contribution " +
      currency(summary.providerSettlementPaise) + "   |   Bank confirmation unavailable", 36, 132);
    doc.text("Missing fee data: " + summary.feeUnknown + "   |   Missing GST data: " + summary.taxUnknown, 36, 147);
    let y = table("Transactions", ["Payment date", "Payment ID", "Customer", "Purpose / bill", "Gross", "Fee incl GST", "GST", "Refund", "Expected net", "Status"],
      [66, 105, 94, 92, 72, 71, 57, 59, 77, 73], report.transactions.map(row => [
        row.paymentDate == null ? "Unavailable" : date.format(row.paymentDate * 1000), row.paymentId, row.customerName,
        row.billNumber || row.purpose, currency(row.amountPaise), currency(row.feePaise), currency(row.taxPaise),
        currency(row.refundedPaise), currency(row.expectedNetPaise), row.status,
      ]), 170);
    if (report.settlements.length) {
      if (y > 479) { doc.addPage(); header(); y = 125; }
      table("Razorpay settlement contributions", ["Date", "Settlement ID", "UTR", "Payments", "Known fees", "Known GST", "Refunds", "Adjustments", "Net contribution"],
        [69, 111, 124, 54, 77, 72, 70, 75, 109], report.settlements.map(row => [
          date.format(row.settledAt * 1000), row.id, row.utr, row.transactionCount, currency(row.feesPaise), currency(row.taxPaise),
          currency(row.refundPaise), currency(row.adjustmentsPaise), currency(row.contributionPaise),
        ]), y + 12);
    }
    doc.end();
  });
};
