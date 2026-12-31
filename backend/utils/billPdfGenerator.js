const PDFDocument = require("pdfkit");
const QRCode = require("qrcode");
const fs = require("fs");
const path = require("path");
const EXTRA_ICON_DIR = path.join(__dirname, "../assets/pdf-extra-icons");
const LOGO_PATH = path.join(
  __dirname,
  "../../frontend/src/assets/logo.png"
);const formatMoney = (value) => {
  const amount = Number(value || 0);
  return `Rs.${amount.toFixed(2)}`;
};
const safe = (value, fallback = "-") => {
  if (value === undefined || value === null || value === "") {
    return fallback;
  }
  return String(value);
};
const generateBillPdf = async (bill, customer, designOverride = null) => {
  const design = designOverride || await require('./documentDesign').load('bill');
  if (design.enabled && !designOverride) return require('./customDocumentPdf')('bill', bill, customer, design);
  return new Promise(async (resolve, reject) => {
    try {
      const doc = new PDFDocument({
        size: "A4",
        margin: 36,
        bufferPages: true,
        autoFirstPage: true,
      });
      if (!designOverride) {
        // Preserve the legacy layout while embedding Gujarati glyphs for mixed-language fields.
        const originalFont = doc.font.bind(doc), originalText = doc.text.bind(doc);
        let selectedFont = 'Helvetica';
        doc.font = function(name, ...args) { selectedFont = name; return originalFont(name, ...args); };
        doc.text = function(value, ...args) {
          if (!/[\u0A80-\u0AFF]/.test(String(value ?? ''))) return originalText(value, ...args);
          const parts = String(value).split(/([\u0A80-\u0AFF]+)/).filter(Boolean);
          const options = (typeof args[0] === 'number' ? args[2] : args[0]) || {};
          parts.forEach((part, index) => {
            originalFont(/[\u0A80-\u0AFF]/.test(part) ? path.join(__dirname, '../assets/fonts/NotoSansGujarati-' + (/Bold/.test(selectedFont) ? 'Bold' : 'Regular') + '.ttf') : selectedFont);
            const opts = { ...options, continued: index < parts.length - 1 || Boolean(options.continued) };
            if (index === 0 && typeof args[0] === 'number') originalText(part, args[0], args[1], opts); else originalText(part, opts);
          });
          originalFont(selectedFont); return doc;
        };
      }
      if (designOverride) {
        // Design tokens change appearance; the full invoice layout stays intact.
        const originalFont = doc.font.bind(doc), originalText = doc.text.bind(doc), originalSize = doc.fontSize.bind(doc);
        let selectedFont = design.font;
        doc.font = function(name, ...args) {
          if (name === 'Helvetica' || name === 'Helvetica-Bold') {
            name = name.endsWith('-Bold') ? ({Helvetica:'Helvetica-Bold','Times-Roman':'Times-Bold',Courier:'Courier-Bold'}[design.font]) : design.font;
          }
          selectedFont = name; return originalFont(name, ...args);
        };
        doc.fontSize = size => originalSize(size <= 7.8 ? size : size * design.fontSize / 10);
        doc.text = function(value, ...args) {
          const gujarati = /[\u0A80-\u0AFF]/.test(String(value ?? ''));
          if (!gujarati) return originalText(value, ...args);
          const parts=String(value).split(/([\u0A80-\u0AFF]+)/).filter(Boolean);
          const options=(typeof args[0]==='number'?args[2]:args[0])||{};
          parts.forEach((part,index)=>{
            originalFont(/[\u0A80-\u0AFF]/.test(part)?path.join(__dirname,'../assets/fonts/NotoSansGujarati-'+(/Bold/.test(selectedFont)?'Bold':'Regular')+'.ttf'):selectedFont);
            const opts={...options,continued:index<parts.length-1||Boolean(options.continued)};
            if(index===0&&typeof args[0]==='number')originalText(part,args[0],args[1],opts);else originalText(part,opts);
          });
          originalFont(selectedFont);return doc;
        };
      }
      const buffers = [];
      doc.on("data", (chunk) => buffers.push(chunk));
      doc.on("error", reject);
      doc.on("end", () => {
        resolve(Buffer.concat(buffers));
      });
      const PAGE_WIDTH = doc.page.width;
      const PAGE_HEIGHT = doc.page.height;
      const LEFT = 36;
      const RIGHT = PAGE_WIDTH - 36;
      const CONTENT_WIDTH = RIGHT - LEFT;
      const BOTTOM_SAFE = PAGE_HEIGHT - 48;
      const colors = {
        primary: "#1d4ed8",
        primaryDark: "#0f172a",
        text: "#0f172a",
        muted: "#6b7280",
        border: "#e2e8f0",
        borderLight: "#e5e7eb",
        green: "#15803d",
        greenBg: "#f8fafc",
        blueBg: "#f8fafc",
        red: "#dc2626",
        yellowBg: "#f8fafc",
        yellowBorder: "#e2e8f0",
        white: "#ffffff",
        tableHeader: "#0f172a",
        tableAlt: "#f8fafc",
      };
      if (designOverride) {
        colors.primary = design.primary; colors.text = design.text; colors.primaryDark = design.text;
        colors.muted='#64748b';colors.border='#dce4ed';colors.borderLight='#e9eef4';
        colors.tableHeader='#152b3c';colors.tableAlt='#f5f8fc';colors.panel='#ffffff';
        colors.greenBg=colors.blueBg='#ffffff';colors.yellowBg='#f8fafc';
        if (design.layout === 'classic') { colors.greenBg = colors.blueBg = colors.tableAlt = colors.yellowBg = '#ffffff'; }
      }
      // =========================================================
      // BASIC HELPERS
      // =========================================================
      const drawLine = (
        y,
        x1 = LEFT,
        x2 = RIGHT,
        color = colors.border,
        width = 0.8
      ) => {
        doc
          .moveTo(x1, y)
          .lineTo(x2, y)
          .strokeColor(color)
          .lineWidth(width)
          .stroke();
      };
      const drawRoundedBox = (
        x,
        y,
        width,
        height,
        fill = colors.white,
        stroke = colors.border
      ) => {
        doc
          .roundedRect(x, y, width, height, 8)
          .fillAndStroke(fill, designOverride ? colors.border : stroke);
      };
      const drawSectionTitle = (text) => {
        const y = doc.y;
        doc
          .font("Helvetica-Bold")
          .fontSize(13)
          .fillColor(colors.text)
          .text(text, LEFT, y);
        doc.y = y + 21;
      };
      const pageBreak = (requiredHeight = 0) => {
        if (doc.y + requiredHeight > BOTTOM_SAFE) {
          doc.addPage();
          doc.y = 42;
          return true;
        }
        return false;
      };
      const getExtraItems = (day) => {
        return Array.isArray(day?.extraItems)
          ? day.extraItems
          : [];
      };
      const getDateText = (dateValue) => {
        if (!dateValue) return "-";
        const date = new Date(dateValue);
        if (Number.isNaN(date.getTime())) {
          return "-";
        }
        return date.toLocaleDateString("en-IN", {
          day: "2-digit",
          month: "2-digit",
          year: "numeric",
        });
      };
      const getMealCell = (qty, amount) => {
        const quantity = Number(qty || 0);
        if (quantity <= 0) {
          return "-";
        }
        const totalAmount = Number(amount || 0);
        const rate = totalAmount / quantity;
        return `${quantity} x ${formatMoney(rate)}`;
      };
      const getExtraItemSymbol = (description = "") => {
        const name = String(description).toLowerCase().trim();
        if (
          name.includes("roti") ||
          name.includes("rotli") ||
          name.includes("chapati") ||
          name.includes("paratha")
        ) {
          return "🫓";
        }
        if (
          name.includes("dal") ||
          name.includes("daal")
        ) {
          return "🍲";
        }
        if (
          name.includes("rice") ||
          name.includes("chawal") ||
          name.includes("bhaat")
        ) {
          return "🍚";
        }
        if (
          name.includes("sabji") ||
          name.includes("sabzi") ||
          name.includes("vegetable")
        ) {
          return "🥗";
        }
        if (
          name.includes("curd") ||
          name.includes("dahi")
        ) {
          return "🥣";
        }
        return "🍽️";
      };      const getExtraIconPath = (description = "") => {
        const name = String(description).toLowerCase().trim();
        if (
          name.includes("roti") ||
          name.includes("rotli") ||
          name.includes("chapati") ||
          name.includes("paratha")
        ) {
          return path.join(EXTRA_ICON_DIR, "roti.png");
        }
        if (
          name.includes("dal") ||
          name.includes("daal")
        ) {
          return path.join(EXTRA_ICON_DIR, "dal.png");
        }
        if (
          name.includes("rice") ||
          name.includes("chawal") ||
          name.includes("bhaat")
        ) {
          return path.join(EXTRA_ICON_DIR, "rice.png");
        }
        if (
          name.includes("sabji") ||
          name.includes("sabzi") ||
          name.includes("vegetable")
        ) {
          return path.join(EXTRA_ICON_DIR, "sabji.png");
        }
        if (
          name.includes("curd") ||
          name.includes("dahi")
        ) {
          return path.join(EXTRA_ICON_DIR, "curd.png");
        }
        return path.join(EXTRA_ICON_DIR, "extra.png");
      };      const getExtraText = (items) => {
        if (!items.length) {
          return "-";
        }
        return items
          .map((item) => {
            const description = safe(item?.description, "Item").replace(/^Extra\s+/i, "").trim();
            const amount = Number(item?.amount || 0);
            return `+ ${getExtraItemSymbol(description)} ${description}   ${formatMoney(amount)}`;
          })
          .join("\n");
      };
      // =========================================================
      // HEADER
      // =========================================================
      const drawHeader = () => {
        if (designOverride) {
          const startY=52, groupWidth=330, hasLogo=design.showLogo&&fs.existsSync(LOGO_PATH);
          doc.rect(LEFT,30,CONTENT_WIDTH,3).fill(colors.primary);
          doc.font('Helvetica-Bold').fontSize(6.5).fillColor(colors.muted).text('CUSTOMER INVOICE',LEFT,40,{width:330,characterSpacing:1.3});
          let x=LEFT,y=startY,w=groupWidth;
          if(hasLogo){
            const lx=design.logoPosition==='center'?LEFT+(groupWidth-50)/2:design.logoPosition==='right'?LEFT+groupWidth-50:LEFT;
            doc.image(LOGO_PATH,lx,startY,{fit:[50,50]});
            if(design.logoPosition==='center')y+=62;
            else if(design.logoPosition==='left'){x+=64;w-=64;}else w-=64;
          }
          const align=design.logoPosition==='center'?'center':'left';
          doc.font('Helvetica-Bold').fontSize(17).fillColor(colors.text).text(design.businessName,x,y,{width:w,align});
          let end=doc.y+8;
          for(const line of [design.tagline,design.contact].filter(Boolean)){
            doc.font('Helvetica').fontSize(8).fillColor(colors.muted).text(line,x,end,{width:w,align});end=doc.y+6;
          }
          doc.font('Helvetica-Bold').fontSize(21).fillColor(colors.primary).text('TAX INVOICE',RIGHT-165,startY+3,{width:165,align:'right'});
          let iy=doc.y+9;
          doc.font('Helvetica').fontSize(9).text('Invoice: '+safe(bill.invoiceNo),RIGHT-165,iy,{width:165,align:'right'});
          iy=doc.y+5;doc.text('Date: '+new Date().toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'}),RIGHT-165,iy,{width:165,align:'right'});
          const bottom=Math.max(startY+78,end+8,doc.y+12);drawLine(bottom);doc.y=bottom+20;return;
        }
        const startY = 44;
        doc.rect(LEFT, 30, CONTENT_WIDTH, 4).fill(colors.primary);
        if (fs.existsSync(LOGO_PATH)) {
          try {
            doc.image(LOGO_PATH, LEFT, startY, {
              fit: [62, 62],
              align: "left",
              valign: "center",
            });
          } catch (error) {
            console.warn(
              "Logo could not be loaded:",
              error.message
            );
          }
        }
        const headerX = LEFT + 76;
        doc
          .font("Helvetica-Bold")
          .fontSize(19)
          .fillColor(colors.primary)
          .text(
            "OM TIFFIN SERVICE",
            headerX,
            startY + 4,
            {
              width: 260,
            }
          );
        doc
          .font("Helvetica")
          .fontSize(9.5)
          .fillColor(colors.muted)
          .text(
            "Healthy - Fresh - Homemade",
            headerX,
            startY + 34
          );
        doc
          .font("Helvetica-Bold")
          .fontSize(18)
          .fillColor(colors.text)
          .text(
            "TAX INVOICE",
            RIGHT - 165,
            startY + 3,
            {
              width: 165,
              align: "right",
            }
          );
        doc
          .font("Helvetica")
          .fontSize(9)
          .fillColor("#374151")
          .text(
            `Invoice: ${safe(bill.invoiceNo)}`,
            RIGHT - 190,
            startY + 32,
            {
              width: 190,
              align: "right",
            }
          );
        doc.text(
          `Date: ${new Date().toLocaleDateString("en-IN")}`,
          RIGHT - 190,
          startY + 47,
          {
            width: 190,
            align: "right",
          }
        );
        drawLine(startY + 78);
        doc.y = startY + 98;
      };
      // =========================================================
      // CUSTOMER DETAILS
      // =========================================================
      const drawCustomerDetails = () => {
        pageBreak(116);
        const y = doc.y;
        const gap = 18;
        const boxWidth = (CONTENT_WIDTH - gap) / 2;
        const boxHeight = 112;
        drawRoundedBox(
          LEFT,
          y,
          boxWidth,
          boxHeight,
          colors.white,
          "#dbe3ef"
        );
        drawRoundedBox(
          LEFT + boxWidth + gap,
          y,
          boxWidth,
          boxHeight,
          colors.white,
          "#dbe3ef"
        );
        if(designOverride){doc.roundedRect(LEFT+14,y+14,3,13,1).fill(colors.primary);doc.roundedRect(LEFT+boxWidth+gap+14,y+14,3,13,1).fill(colors.primary);}
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Customer Details",
            LEFT + (designOverride ? 24 : 14),
            y + 14
          );
        doc
          .font("Helvetica")
          .fontSize(9.2)
          .fillColor("#374151");
        doc.text(
          `Name: ${safe(customer?.customerName)}`,
          LEFT + 14,
          y + 38,
          {
            width: boxWidth - 28,
          }
        );
        doc.text(
          `Mobile: ${safe(customer?.phone)}`,
          LEFT + 14,
          y + 55,
          {
            width: boxWidth - 28,
          }
        );
        doc.text(
          `Address: ${safe(customer?.address)}`,
          LEFT + 14,
          y + 72,
          {
            width: boxWidth - 28,
            height: 28,
            ellipsis: true,
          }
        );
        const billingX = LEFT + boxWidth + gap;
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Billing Details",
            billingX + (designOverride ? 24 : 14),
            y + 14
          );
        doc
          .font("Helvetica")
          .fontSize(9.2)
          .fillColor("#374151");
        doc.text(
          `Month: ${safe(bill.month)}`,
          billingX + 14,
          y + 38
        );
        doc.text(
          `Year: ${safe(bill.year)}`,
          billingX + 14,
          y + 55
        );
        const period =
          String(bill.cycle) === "1"
            ? "1 - 15"
            : String(bill.cycle) === "2"
              ? "16 - End"
              : safe(bill.billingPeriod);
        doc.text(
          `Period: ${period}`,
          billingX + 14,
          y + 72
        );
        doc.y = y + boxHeight + 20;
      };
      // =========================================================
      // DATE-WISE TABLE
      // =========================================================
      const columns = [
        {
          key: "date",
          title: "Date",
          width: 62,
          align: "left",
        },
        {
          key: "breakfast",
          title: "Breakfast",
          width: 78,
          align: "center",
        },
        {
          key: "lunch",
          title: "Lunch",
          width: 78,
          align: "center",
        },
        {
          key: "dinner",
          title: "Dinner",
          width: 78,
          align: "center",
        },
        {
          key: "extra",
          title: "Extra Item",
          width: 92,
          align: "left",
        },
        {
          key: "extraAmount",
          title: "Extra",
          width: 60,
          align: "right",
        },
        {
          key: "total",
          title: "Total",
          width: 75.28,
          align: "right",
        },
      ];
      // Sum = CONTENT_WIDTH exactly.
      const columnTotal = columns.reduce(
        (sum, column) => sum + column.width,
        0
      );
      if (columnTotal !== CONTENT_WIDTH) {
        console.warn(
          `PDF table width mismatch: ${columnTotal} vs ${CONTENT_WIDTH}`
        );
      }
      const drawTableHeader = () => {
        const y = doc.y;
        const headerHeight = 30;
        doc
          .rect(LEFT, y, CONTENT_WIDTH, headerHeight)
          .fill(colors.tableHeader);
        let x = LEFT;
        columns.forEach((column, index) => {
          doc
            .font("Helvetica-Bold")
            .fontSize(7.2)
            .fillColor(colors.white)
            .text(
              column.title,
              x + 3,
              y + 10,
              {
                width: column.width - 6,
                align: "center",
                lineBreak: false,
              }
            );
          if (index < columns.length - 1) {
            doc
              .moveTo(x + column.width, y)
              .lineTo(
                x + column.width,
                y + headerHeight
              )
              .strokeColor("#334155")
              .lineWidth(0.6)
              .stroke();
          }
          x += column.width;
        });
        // Outer border.
        doc
          .rect(LEFT, y, CONTENT_WIDTH, headerHeight)
          .strokeColor("#0f172a")
          .lineWidth(0.8)
          .stroke();
        doc.y = y + headerHeight;
      };
      const drawDailyRow = (day, rowIndex) => {
        const extraItems = getExtraItems(day);
        const extraText = getExtraText(extraItems);
        const values = [
          getDateText(day?.date),
          getMealCell(
            day?.breakfastQty,
            day?.breakfastAmount
          ),
          getMealCell(
            day?.lunchQty,
            day?.lunchAmount
          ),
          getMealCell(
            day?.dinnerQty,
            day?.dinnerAmount
          ),
          extraText,
          formatMoney(designOverride ? (day?.extraAmount ?? extraItems.reduce((total,item)=>total+Number(item.amount||0),0)) : day?.extraAmount),
          formatMoney(day?.dailyTotal),
        ];
        // Calculate row height based on the tallest text cell.
        const extraHeight = doc.heightOfString(
          extraText,
          {
            width: columns[4].width - 10,
            font: "Helvetica",
            fontSize: 7,
            lineGap: 1,
          }
        );
        const mealHeights = values
          .slice(0, 4)
          .map((value, index) =>
            doc.heightOfString(value, {
              width: columns[index].width - 10,
              font: "Helvetica",
              fontSize: 7,
              lineGap: 1,
            })
          );
        const totalTextHeight = doc.heightOfString(
          values[6],
          {
            width: columns[6].width - 10,
            font: "Helvetica-Bold",
            fontSize: 7,
          }
        );
        const maxTextHeight = Math.max(
          extraHeight,
          totalTextHeight,
          ...mealHeights,
          10
        );
        const rowHeight = Math.max(
          30,
          Math.min(62, Math.ceil(maxTextHeight) + 16)
        );
        // Important:
        // Never split a single date row.
        if (doc.y + rowHeight > BOTTOM_SAFE) {
          doc.addPage();
          doc.y = 42;
          drawTableHeader();
        }
        const y = doc.y;
        // Alternating row background.
        doc
          .rect(
            LEFT,
            y,
            CONTENT_WIDTH,
            rowHeight
          )
          .fill(
            rowIndex % 2 === 0
              ? colors.white
              : colors.tableAlt
          );
        let x = LEFT;
      values.forEach((value, index) => {
        const column = columns[index];
        // ====================================================
        // EXTRA ITEM COLUMN
        // Draw + symbol + graphical food icon + item name
        // + individual amount.
        // ====================================================
        if (index === 4 && extraItems.length > 0) {
          let itemY = y + 7;
          extraItems.forEach((item) => {
            const description = safe(item?.description, "Item").replace(/^Extra\s+/i, "").trim();
            const amount = Number(item?.amount || 0);
            const iconPath = getExtraIconPath(description);
            // + symbol
            doc
              .font("Helvetica-Bold")
              .fontSize(7)
              .fillColor(colors.text)
              .text(
                "+",
                x + 4,
                itemY + 1,
                {
                  width: 7,
                  height: 10,
                  lineBreak: false,
                }
              );
            // Graphical emoji icon
            if (fs.existsSync(iconPath)) {
              doc.image(
                iconPath,
                x + 12,
                itemY,
                {
                  width: 10,
                  height: 10,
                }
              );
            }
            // Extra item name
            doc
              .font("Helvetica")
              .fontSize(7)
              .fillColor(colors.text)
              .text(
                description,
                x + 24,
                itemY + 1,
                {
                  width: 42,
                  height: 10,
                  lineBreak: false,
                  ellipsis: true,
                }
              );
            // Individual amount
            doc
              .font("Helvetica")
              .fontSize(6.5)
              .fillColor(colors.text)
              .text(String(amount),
                x + 28 + Math.min(doc.widthOfString(description, { font: "Helvetica", fontSize: 7 }), 34), itemY + 1,
                {
                  width: 22,
                  height: 10,
                  align: "left",
                  lineBreak: false,
                  ellipsis: true,
                }
              );
            itemY += 11;
          });
        } else {
          doc
            .font(
              index === 6
                ? "Helvetica-Bold"
                : "Helvetica"
            )
            .fontSize(7)
            .fillColor(
              index === 6
                ? colors.green
                : colors.text
            )
            .text(
              value,
              x + 5,
              y + 8,
              {
                width: column.width - 10,
                height: rowHeight - 12,
                align: column.align,
                lineGap: 1,
                ellipsis: true,
              }
            );
        }
        if (index < columns.length - 1) {
          doc
            .moveTo(x + column.width, y)
            .lineTo(
              x + column.width,
              y + rowHeight
            )
            .strokeColor(colors.border)
            .lineWidth(0.7)
            .stroke();
        }
        x += column.width;
      });
      // Horizontal separator.
        doc
          .moveTo(LEFT, y + rowHeight)
          .lineTo(
            RIGHT,
            y + rowHeight
          )
          .strokeColor(colors.border)
          .lineWidth(0.7)
          .stroke();
        // Outer left/right borders.
        doc
          .moveTo(LEFT, y)
          .lineTo(LEFT, y + rowHeight)
          .strokeColor(colors.border)
          .lineWidth(0.7)
          .stroke();
        doc
          .moveTo(RIGHT, y)
          .lineTo(RIGHT, y + rowHeight)
          .strokeColor(colors.border)
          .lineWidth(0.7)
          .stroke();
        doc.y = y + rowHeight;
        if(designOverride && day.remark){
          doc.font('Helvetica').fontSize(7);
          const h=doc.heightOfString(String(day.remark),{width:CONTENT_WIDTH-16})+12;
          pageBreak(h);const noteY=doc.y;
          doc.fillColor(colors.muted).text('Note: '+String(day.remark),LEFT+8,noteY+5,{width:CONTENT_WIDTH-16});doc.y=Math.max(doc.y+5,noteY+h);
        }
      };
      // Bills without approved extras keep the original single table.
      const extras = bill.approvedExtras?.lines?.length ? bill.approvedExtras : null;
      const paise = (value) => formatMoney(Number(value || 0) / 100);
      const drawExtras = (title, lines) => {
        if (!lines.length) return;
        const cells = [["Date", 62], ["Meal", 50], ["Item", CONTENT_WIDTH - 332], ["Qty", 70], ["Rate", 70], ["Amount", 80]];
        const row = (values, y, height, color, font) => {
          let x = LEFT;
          cells.forEach(([, width], index) => {
            doc.font(font).fontSize(8).fillColor(color).text(String(values[index]), x + 6, y + 8,
              { width: width - 12, height: height - 8, align: index > 2 ? "right" : "left" });
            x += width;
          });
        };
        const header = () => {
          const y = doc.y;
          doc.rect(LEFT, y, CONTENT_WIDTH, 26).fill(colors.tableHeader);
          row(cells.map(([name]) => name), y, 26, colors.white, "Helvetica-Bold");
          doc.y = y + 26;
        };
        pageBreak(80);
        drawSectionTitle(title);
        header();
        lines.forEach((line, index) => {
          const values = [line.day.split("-").reverse().join("/"), line.meal, line.name,
            line.quantity + (line.unit ? " " + line.unit : ""), paise(line.ratePaise), paise(line.amountPaise)];
          doc.font("Helvetica").fontSize(8);
          const height = Math.max(...[2, 3].map((i) => doc.heightOfString(String(values[i]), { width: cells[i][1] - 12 }))) + 16;
          if (pageBreak(height)) header();
          const y = doc.y;
          doc.rect(LEFT, y, CONTENT_WIDTH, height).fill(index % 2 ? colors.tableAlt : colors.white);
          drawLine(y + height);
          row(values, y, height, colors.text, "Helvetica");
          doc.y = y + height;
        });
        doc.y += 16;
      };
      const drawDailyTable = () => {
        drawSectionTitle("Date-wise Meal Details");
        pageBreak(30);
        drawTableHeader();
        const dailyDetails = Array.isArray(
          bill.dailyDetails
        )
          ? bill.dailyDetails
          : [];
        dailyDetails.forEach((day, index) => {
          drawDailyRow(day, index);
        });
        if (!extras) return drawTotalRow("Grand Total", formatMoney(bill.totalAmount));
        const previous = Number(bill.previousPendingAmount || 0);
        drawTotalRow("Regular Tiffin Subtotal", paise(Math.round((Number(bill.totalAmount) - previous) * 100) - extras.totalPaise));
        drawExtras("Approved Extra Tiffins", extras.lines.filter((line) => !line.lateFrom && line.kind === "tiffin"));
        drawExtras("Approved Extra Items", extras.lines.filter((line) => !line.lateFrom && line.kind !== "tiffin"));
        drawExtras("Previous Cycle Extra Adjustment", extras.lines.filter((line) => line.lateFrom)
          .map((line) => ({ ...line, name: line.name + " (request TIF-" + line.source.slice(-8).toUpperCase() + ", from invoice " + line.lateFrom + ")" })));
        pageBreak(previous ? 124 : 88);
        drawTotalRow("Extra Amount Subtotal", paise(extras.totalPaise), 36);
        if (previous) drawTotalRow("Previous Outstanding", formatMoney(previous), 36);
        drawTotalRow("Combined Grand Total", formatMoney(bill.totalAmount));
      };
      const drawTotalRow = (label, value, advance = 52) => {
        // Grand total row.
        if (doc.y + 36 > BOTTOM_SAFE) {
          doc.addPage();
          doc.y = 42;
        }
        const y = doc.y;
        doc
          .rect(LEFT, y, CONTENT_WIDTH, 36)
          .fill("#f1f5f9")
          .stroke("#cbd5e1");
        doc
          .font("Helvetica-Bold")
          .fontSize(10)
          .fillColor(colors.text)
          .text(
            label,
            LEFT + 8,
            y + 12,
            {
              width: CONTENT_WIDTH - 105,
              align: "right",
            }
          );
        doc
          .font("Helvetica-Bold")
          .fontSize(10)
          .fillColor(colors.green)
          .text(
            value,
            RIGHT - 88,
            y + 12,
            {
              width: 78,
              align: "right",
            }
          );
        doc.y = y + advance;
      };
      // =========================================================
      // PAYMENT SUMMARY
      // =========================================================
      const drawPaymentSummary = () => {
        pageBreak(165);
        const y = doc.y;
        const gap = 18;
        const boxWidth = (CONTENT_WIDTH - gap) / 2;
        const boxHeight = 155;
        drawRoundedBox(
          LEFT,
          y,
          boxWidth,
          boxHeight,
          colors.greenBg,
          "#bbf7d0"
        );
        drawRoundedBox(
          LEFT + boxWidth + gap,
          y,
          boxWidth,
          boxHeight,
          colors.blueBg,
          "#bfdbfe"
        );
        // ---- Payment Summary ----
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Payment Summary",
            LEFT + 14,
            y + 14
          );
        const currentAmount =
          Number(bill.totalAmount || 0) -
          Number(bill.previousPendingAmount || 0);
        const previousPending =
          Number(bill.previousPendingAmount || 0);
        const paidAmount =
          Number(bill.paidAmount || 0);
        const pendingAmount =
          Number(bill.pendingAmount || 0);
        const paymentRows = [
          [
            "Current Bill Amount",
            formatMoney(currentAmount),
          ],
          [
            "Previous Outstanding",
            formatMoney(previousPending),
          ],
          [
            "Total Payable",
            formatMoney(pendingAmount),
          ],
        ];
        paymentRows.splice(3, 0,
          ["Wallet adjusted", formatMoney(Number(bill.walletAppliedPaise || 0) / 100)],
          ["Direct payments applied", formatMoney(bill.directPaymentsAppliedPaise == null ? Math.max(0, paidAmount - Number(bill.walletAppliedPaise || 0) / 100) : Number(bill.directPaymentsAppliedPaise) / 100)]
        );
        let paymentY = y + 40;
        paymentRows.forEach(
          ([label, value], index) => {
            doc
              .font(
                index === 2
                  ? "Helvetica-Bold"
                  : "Helvetica"
              )
              .fontSize(index === 2 ? 8.5 : 8)
              .fillColor(
                label === "Pending"
                  ? colors.red
                  : label === "Paid"
                    ? "#16a34a"
                    : colors.text
              )
              .text(
                label,
                LEFT + 14,
                paymentY
              );
            doc
              .font(
                index === 2
                  ? "Helvetica-Bold"
                  : "Helvetica"
              )
              .fontSize(index === 2 ? 8.5 : 8)
              .fillColor(
                label === "Pending"
                  ? colors.red
                  : label === "Paid"
                    ? "#16a34a"
                    : colors.text
              )
              .text(
                value,
                LEFT + boxWidth - 100,
                paymentY,
                {
                  width: 84,
                  align: "right",
                }
              );
            paymentY += 14;
          }
        );
        // ---- Status ----
        const statusX = LEFT + boxWidth + gap;
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Bill Status",
            statusX + 14,
            y + 14
          );
        const status = safe(
          bill.status,
          "Generated"
        );
        doc
          .roundedRect(
            statusX + 25,
            y + 54,
            boxWidth - 50,
            32,
            16
          )
          .fill(colors.primary);
        doc
          .font("Helvetica-Bold")
          .fontSize(10)
          .fillColor(colors.white)
          .text(
            status,
            statusX + 25,
            y + 65,
            {
              width: boxWidth - 50,
              align: "center",
            }
          );
        if (previousPending > 0) {
          doc
            .font("Helvetica")
            .fontSize(7.5)
            .fillColor(colors.muted)
            .text(
              "Previous cycle pending carried forward",
              statusX + 12,
              y + 96,
              {
                width: boxWidth - 24,
                align: "center",
              }
            );
        }
        doc.y = y + boxHeight + 20;
      };
      // =========================================================
      // QR + PAYMENT DETAILS
      // =========================================================
      const drawPaymentDetails = async () => {
        // Keep the complete QR + payment-details section together.
        // If the complete block cannot fit, move everything to
        // the next page before drawing anything.
        pageBreak(200);
        const y = doc.y;
        const gap = 18;
        const boxWidth = (CONTENT_WIDTH - gap) / 2;
        const boxHeight = 178;
        drawRoundedBox(
          LEFT,
          y,
          boxWidth,
          boxHeight,
          colors.white,
          colors.border
        );
        drawRoundedBox(
          LEFT + boxWidth + gap,
          y,
          boxWidth,
          boxHeight,
          colors.white,
          colors.border
        );
        const pendingAmount =
          Number(bill.pendingAmount || 0);
        const upiId = designOverride ? design.upiId : "malaybarochiya-5@oksbi";
        const upiUrl =
          `upi://pay?pa=${encodeURIComponent(upiId)}` +
          `&pn=${encodeURIComponent(
            "OM Tiffin Service"
          )}` +
          `&am=${pendingAmount.toFixed(2)}`;
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Scan & Pay",
            LEFT,
            y + 13,
            {
              width: boxWidth,
              align: "center",
            }
          );
        // QR is deliberately smaller than the box so caption
        // and amount never overlap it.
        try {
          if(!designOverride || design.showQr){
          const qrDataUrl =
            await QRCode.toDataURL(
              upiUrl,
              {
                width: 140,
                margin: 1,
                errorCorrectionLevel: "M",
              }
            );
          const base64Data =
            qrDataUrl.replace(
              /^data:image\/png;base64,/,
              ""
            );
          const qrBuffer = Buffer.from(
            base64Data,
            "base64"
          );
          doc.image(
            qrBuffer,
            LEFT + (boxWidth - 112) / 2,
            y + 35,
            {
              fit: designOverride ? [100, 100] : [112, 112],
            }
          );
          }
        } catch (error) {
          console.warn(
            "QR generation failed:",
            error.message
          );
        }
        doc
          .font("Helvetica-Bold")
          .fontSize(8)
          .fillColor(colors.red)
          .text(
            `Pending: ${formatMoney(pendingAmount)}`,
            LEFT,
            y + 145,
            {
              width: boxWidth,
              align: "center",
            }
          );
        doc
          .font("Helvetica")
          .fontSize(7)
          .fillColor(colors.muted)
          .text(
            (designOverride && !design.showQr) ? "Use the payment details to pay" : "Scan this QR using any UPI App",
            LEFT,
            y + 158,
            {
              width: boxWidth,
              align: "center",
            }
          );
        // ---- Payment details ----
        const paymentX = LEFT + boxWidth + gap;
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.text)
          .text(
            "Payment Details",
            paymentX + 14,
            y + 13
          );
        const paymentRows = [
          ["UPI ID", upiId],
          ["A/c No.", "45073878066"],
          [
            "Account Name",
            "OM TIFFIN SERVICE",
          ],
          ["IFSC", "SBIN0032214"],
          ["Bank", "State Bank of India"],
        ];
        let paymentY = y + 43;
        paymentRows.forEach(
          ([label, value]) => {
            doc
              .font("Helvetica")
              .fontSize(7.5)
              .fillColor(colors.muted)
              .text(
                label,
                paymentX + 14,
                paymentY,
                {
                  width: 68,
                }
              );
            doc
              .font("Helvetica-Bold")
              .fontSize(7.5)
              .fillColor(colors.text)
              .text(
                value,
                paymentX + 84,
                paymentY,
                {
                  width: boxWidth - 98,
                  align: "right",
                  ellipsis: true,
                }
              );
            paymentY += 24;
          }
        );
        doc.y = y + boxHeight + 20;
      };
      // =========================================================
      // TERMS
      // =========================================================
      const drawTerms = () => {
        if(designOverride){
          if(!design.terms)return;
          doc.font('Helvetica').fontSize(7.8);
          const h=Math.max(70,doc.heightOfString(design.terms,{width:CONTENT_WIDTH-34})+54);
          pageBreak(h+18);const y=doc.y;drawRoundedBox(LEFT,y,CONTENT_WIDTH,h,colors.yellowBg,colors.yellowBorder);
          doc.font('Helvetica-Bold').fontSize(11).fillColor(colors.text).text('Terms & Conditions',LEFT+15,y+13);
          doc.font('Helvetica').fontSize(7.8).text(design.terms,LEFT+17,y+36,{width:CONTENT_WIDTH-34,lineGap:3});doc.y=y+h+18;return;
        }
        pageBreak(96);
        const terms = [
          "Payment due within 7 days.",
          "Meals once delivered cannot be refunded.",
          "Contact OM Tiffin Service for any billing issue.",
        ];
        const y = doc.y;
        const boxHeight = 92;
        drawRoundedBox(
          LEFT,
          y,
          CONTENT_WIDTH,
          boxHeight,
          colors.yellowBg,
          colors.yellowBorder
        );
        doc
          .font("Helvetica-Bold")
          .fontSize(11)
          .fillColor(colors.text)
          .text(
            "Terms & Conditions",
            LEFT + 15,
            y + 13
          );
        let termY = y + 36;
        terms.forEach((term) => {
          doc
            .font("Helvetica")
            .fontSize(7.8)
            .fillColor("#374151")
            .text(
              `• ${term}`,
              LEFT + 17,
              termY,
              {
                width: CONTENT_WIDTH - 34,
              }
            );
          termY += 15;
        });
        doc.y = y + boxHeight + 18;
      };
      // =========================================================
      // STAMP AND SIGNATURE: once, after every financial detail, on the last page
      // =========================================================
      const signing = design.images || { signature: design.signatureImage };
      const hasSigning = Boolean(signing.stamp || signing.signature);
      const drawSigning = (y) => {
        const width = 190;
        drawLine(y);
        [["stamp", "Business Stamp", LEFT + 20], ["signature", "Authorized Signature", RIGHT - width - 20]].forEach(([key, caption, x]) => {
          if (!signing[key]) return;
          // "fit" keeps the original proportions and never enlarges beyond the box.
          doc.image(require("./signatureImage").decode(signing[key]), x, y + 6, { fit: [width, 54], align: "center", valign: "center" });
          drawLine(y + 64, x, x + width);
          doc.font("Helvetica-Bold").fontSize(9).fillColor(colors.text).text(caption, x, y + 68, { width, align: "center" });
        });
        return y + 84;
      };
      // =========================================================
      // FOOTER
      // =========================================================
      const drawContentFooter = () => {
        if(designOverride){
          doc.font('Helvetica').fontSize(8);
          const h=doc.heightOfString(design.footer,{width:CONTENT_WIDTH,lineGap:2});
          pageBreak((hasSigning?84:0)+h+42);let y=doc.y;
          if(hasSigning)y=drawSigning(y);
          drawLine(y);
          doc.font('Helvetica-Bold').fontSize(11).fillColor(colors.primary).text('Thank You',LEFT,y+7,{width:CONTENT_WIDTH,align:'center'});
          doc.font('Helvetica').fontSize(8).fillColor(colors.text).text(design.footer,LEFT,y+22,{width:CONTENT_WIDTH,align:'center',lineGap:2});
          doc.font('Helvetica').fontSize(7).fillColor(colors.muted).text(design.contact,LEFT,y+h+27,{width:CONTENT_WIDTH,align:'center'});doc.y=y+h+42;return;
        }
        // The closing lines sit closer together so that the stamp does not cost an extra page.
        const tight = hasSigning;
        pageBreak(tight ? 156 : 100);
        const y = hasSigning ? drawSigning(doc.y) : doc.y;
        drawLine(y);
        doc
          .font("Helvetica-Bold")
          .fontSize(12)
          .fillColor(colors.primary)
          .text(
            "Thank You",
            LEFT,
            y + (tight ? 7 : 15)
          );
        const halfWidth =
          (CONTENT_WIDTH - 18) / 2;
        doc
          .font("Helvetica")
          .fontSize(8)
          .fillColor("#4b5563")
          .text(
            "Thank you for choosing OM TIFFIN SERVICE. " +
              "We appreciate your trust and look forward " +
              "to serving you with fresh, healthy and " +
              "hygienic homemade meals every day.",
            LEFT,
            y + (tight ? 23 : 37),
            {
              width: halfWidth,
              lineGap: 2,
            }
          );
        const contactX =
          LEFT + halfWidth + 18;
        doc
          .font("Helvetica-Bold")
          .fontSize(11)
          .fillColor(colors.text)
          .text(
            "Contact Information",
            contactX,
            y + (tight ? 7 : 15)
          );
        doc
          .font("Helvetica")
          .fontSize(8)
          .fillColor("#374151")
          .text(
            "+91 70162 97983",
            contactX,
            y + (tight ? 23 : 38),
            {
              width: halfWidth,
              align: "right",
            }
          );
        doc.text(
          "Gandhinagar, Gujarat",
          contactX,
          y + (tight ? 35 : 55),
          {
            width: halfWidth,
            align: "right",
          }
        );
        doc.y = y + (tight ? 58 : 82);
        drawLine(doc.y);
        doc
          .font("Helvetica")
          .fontSize(7)
          .fillColor(colors.muted)
          .text(
            "© 2026 OM TIFFIN SERVICE" + (tight ? "  |  Powered By OM Tiffin Management System" : ""),
            LEFT,
            doc.y + (tight ? 5 : 9),
            {
              width: CONTENT_WIDTH,
              align: "center",
            }
          );
        if (!tight) doc.text(
          "Powered By OM Tiffin Management System",
          LEFT,
          doc.y + 22,
          {
            width: CONTENT_WIDTH,
            align: "center",
          }
        );
      };
      // =========================================================
      // BUILD PDF
      // =========================================================
      drawHeader();
      drawCustomerDetails();
      drawDailyTable();
      drawPaymentSummary();
      await drawPaymentDetails();
      drawTerms();
      drawContentFooter();
      // =========================================================
      // PAGE NUMBERS
      // =========================================================
      const range = doc.bufferedPageRange();
      const totalPages = range.count;
      for (
        let pageIndex = range.start;
        pageIndex <
        range.start + totalPages;
        pageIndex++
      ) {
        doc.switchToPage(pageIndex);
        // Draw page number inside the existing page boundary.
        // Never allow PDFKit to auto-create another page.
        doc.save();
        doc
          .font("Helvetica")
          .fontSize(7)
          .fillColor("#9ca3af")
          .text(
            `Page ${
              pageIndex - range.start + 1
            } of ${totalPages}`,
            LEFT,
            PAGE_HEIGHT - 36,
            {
              width: CONTENT_WIDTH,
              align: "center",
              lineBreak: false,
              height: 9,
            }
          );
        doc.restore();
      }
      doc.end();
    } catch (error) {
      reject(error);
    }
  });
};
module.exports = generateBillPdf;
