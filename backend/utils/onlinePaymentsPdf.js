const PDFDocument = require('pdfkit');
const path = require('node:path');

const navy = '#142C4C';
const ink = '#273A51';
const muted = '#53677D';
const currency = value => value == null ? 'Unavailable' : 'INR ' + (value / 100).toFixed(2);
const clock = new Intl.DateTimeFormat('en-IN', { timeZone: 'Asia/Kolkata', dateStyle: 'medium', timeStyle: 'short' });
const calendar = new Intl.DateTimeFormat('en-IN', { timeZone: 'Asia/Kolkata', dateStyle: 'medium' });
const time = value => value == null ? 'Unavailable' : clock.format(value * 1000);
const label = value => value ? String(value).replaceAll('_', ' ') : 'Unavailable';
const lines = (...parts) => parts.filter(Boolean).join('\n');

function transactionRow(row) {
  return [
    lines(time(row.paymentDate), row.customerName || 'Customer name unavailable', row.customer),
    lines(row.purpose==="website"?"Website order":label(row.purpose), row.billNumber || row.reference, label(row.method)),
    lines(row.paymentId, row.orderId, row.linkId, row.referenceMasked && 'Bank ref ' + row.referenceMasked),
    lines('Attempted ' + currency(row.amountPaise), 'Captured ' + currency(row.capturedPaise), 'Payment-reported refunds ' + currency(row.refundedPaise),
      'Processed refunds ' + currency(row.processedRefundPaise)),
    lines('Fee ex GST ' + currency(row.feeExcludingTaxPaise), 'GST ' + currency(row.taxPaise), 'Total fee ' + currency(row.feePaise), 'Net ' + currency(row.expectedNetPaise)),
    lines('Payment ' + label(row.paymentStatus ?? row.status), 'Refund ' + label(row.refundStatus),
      'Settlement ' + label(row.settlementStatus), 'Allocation ' + label(row.allocation), row.providerErrorReason && 'Reason ' + label(row.providerErrorReason)),
  ];
}

function settlementRow(row) {
  return [
    lines(row.id, row.utr ? 'UTR ' + row.utr : 'UTR unavailable'),
    lines('Settled ' + time(row.settledAt), 'Initiated unavailable', 'Expected date unavailable'),
    lines('Gross ' + currency(row.grossPaise), 'Refunds ' + currency(row.refundPaise), 'Adjustments ' + currency(row.adjustmentsPaise)),
    lines('Fees ' + currency(row.missingFees ? null : row.feesPaise), 'GST ' + currency(row.missingTax ? null : row.taxPaise),
      'Fee ex GST ' + currency(row.missingFees || row.missingTax ? null : row.feesPaise - row.taxPaise)),
    lines('Contribution ' + currency(row.contributionPaise), 'Bank receipt unverified', label(row.reconciliationStatus)),
    lines(String(row.transactionCount) + ' settled payment(s)', label(row.status)),
  ];
}

module.exports = function onlinePaymentsPdf(report) {
  return new Promise((resolve, reject) => {
    const settlement = report.view === 'settlements';
    const doc = new PDFDocument({ size: 'A4', layout: 'landscape', margin: 36, bufferPages: true });
    const chunks = [];
    doc.on('data', chunk => chunks.push(chunk));
    doc.on('end', () => resolve(Buffer.concat(chunks)));
    doc.on('error', reject);
    const left = 36;
    const contentWidth = doc.page.width - left * 2;
    const tableBottom = doc.page.height - 55;
    const reportName = settlement ? 'Razorpay Settlements Report' : 'Razorpay Transactions Report';
    const sectionName = settlement ? 'Settlements' : 'Transactions';
    const period = calendar.format(report.from * 1000) + ' to ' + calendar.format(report.to * 1000 - 1);
    const filters = Object.entries(report.filters ?? {}).filter(([, value]) => value).map(([key, value]) => label(key) + ' = ' + value);
    const setFont = (size, color, weight = 'Helvetica') => doc.font(weight).fontSize(size).fillColor(color);
    function header() {
      doc.rect(0, 0, doc.page.width, 6).fill(navy);
      doc.image(path.join(__dirname, '../../frontend/src/assets/logo.png'), left, 21, { fit: [49, 49] });
      setFont(10, muted, 'Helvetica-Bold');
      doc.text('OM TIFFIN SERVICE', 99, 23);
      setFont(22, navy, 'Helvetica-Bold');
      doc.text(reportName, 99, 38);
      setFont(9, ink);
      doc.text(period + '  |  ' + label(report.basis) + ' date basis  |  Generated ' + time(report.generatedAt) + ' IST', left, 79, { width: contentWidth });
      doc.text('Filters: ' + (filters.join('  |  ') || 'All in selected date range'), left, 95, { width: contentWidth });
      return doc.y + 12;
    }
    function summary(y) {
      const s = report.summary;
      const cards = settlement
        ? [['GROSS CAPTURED', currency(s.grossPaise)], ['RAZORPAY CONTRIBUTION', currency(s.providerSettlementPaise)],
          ['BANK RECEIPTS VERIFIED', currency(s.bankVerifiedPaise)], ['LAST SUCCESSFUL SYNC', time(report.lastSync)]]
        : [['CAPTURED COLLECTIONS', currency(s.grossPaise)], ['SUCCESSFUL PAYMENTS', s.successful],
          ['FAILED / PENDING', s.failed + ' / ' + s.pending], ['KNOWN NET PROCEEDS', currency(s.feeUnknown && !s.expectedNetPaise ? null : s.expectedNetPaise)]];
      const cardWidth = (contentWidth - 30) / 4;
      cards.forEach(([title, value], index) => {
        const x = left + index * (cardWidth + 10);
        doc.roundedRect(x, y, cardWidth, 54, 5).fill('#EEF3F9');
        setFont(8, muted, 'Helvetica-Bold');
        doc.text(title, x + 10, y + 10, { width: cardWidth - 20 });
        setFont(13, navy, 'Helvetica-Bold');
        doc.text(String(value), x + 10, y + 27, { width: cardWidth - 20 });
      });
      return y + 66;
    }
    const widths = settlement ? [145, 123, 133, 123, 145, contentWidth - 669] : [132, 114, 137, 125, 125, contentWidth - 633];
    const headings = settlement
      ? ['Settlement / UTR', 'Settlement dates (IST)', 'Gross / deductions', 'Gateway charges', 'Contribution / bank', 'Status']
      : ['Date (IST) / customer', 'Purpose / reference', 'Razorpay IDs / bank ref', 'Payment amounts', 'Fees / net proceeds', 'Payment / refund / settlement'];
    let y = summary(header());
    function tableHeader() {
      doc.rect(left, y, contentWidth, 23).fill(navy);
      setFont(8, '#FFFFFF', 'Helvetica-Bold');
      let x = left;
      headings.forEach((heading, index) => {
        doc.text(heading, x + 7, y + 7, { width: widths[index] - 14 });
        x += widths[index];
      });
      y += 23;
    }
    function writeRow(values, shaded) {
      setFont(8, ink);
      const rowHeight = Math.max(...values.map((value, index) => doc.heightOfString(value, { width: widths[index] - 14, lineGap: 1 }))) + 14;
      if (y + rowHeight > tableBottom) {
        doc.addPage();
        y = header();
        tableHeader();
      }
      doc.rect(left, y, contentWidth, rowHeight).fill(shaded ? '#F0F4F9' : '#FFFFFF');
      setFont(8, ink);
      let x = left;
      values.forEach((value, index) => {
        doc.text(value, x + 7, y + 7, { width: widths[index] - 14, lineGap: 1 });
        x += widths[index];
      });
      y += rowHeight;
    }
    const rows = report.rows ?? report.transactions ?? [];
    if (rows.length) {
      tableHeader();
      rows.forEach((row, index) => {
        writeRow(settlement ? settlementRow(row) : transactionRow(row), index % 2 === 1);
        if (settlement) {
          const payments = row.paymentIds ?? [];
          for (let start = 0; start < payments.length; start += 5) {
            writeRow([row.id, 'Related payment IDs', ...payments.slice(start, start + 5).reduce((cells, id, part) => {
              cells[part % 4] = lines(cells[part % 4], id);
              return cells;
            }, ['', '', '', ''])], true);
          }
        } else {
          for (const refund of row.refunds ?? []) {
            writeRow([time(refund.createdAt), 'Verified refund', lines(row.paymentId, refund.id), currency(refund.amountPaise),
              lines('Refund bank reference', refund.bankReferenceMasked || 'Unavailable'), label(refund.status)], true);
          }
        }
      });
    } else {
      doc.roundedRect(left, y, contentWidth, 70, 8).fill('#EEF3F9');
      setFont(15, navy, 'Helvetica-Bold');
      doc.text('No matching ' + sectionName.toLowerCase(), left, y + 27, { width: contentWidth, align: 'center' });
    }
    const pages = doc.bufferedPageRange();
    for (let page = 0; page < pages.count; page++) {
      doc.switchToPage(page);
      const footer = doc.page.height - 34;
      doc.moveTo(left, footer - 7).lineTo(left + contentWidth, footer - 7).strokeColor('#CCD7E3').stroke();
      setFont(8, muted);
      const bottomMargin = doc.page.margins.bottom;
      doc.page.margins.bottom = 0;
      doc.text('OM TIFFIN SERVICE  /  Admin financial report', left, footer, { lineBreak: false });
      doc.text('Page ' + (page + 1) + ' of ' + pages.count, left, footer, { width: contentWidth, align: 'right', lineBreak: false });
      doc.page.margins.bottom = bottomMargin;
    }
    doc.end();
  });
};
