import { useEffect, useRef, useState } from "react";
import JsBarcode from "jsbarcode";
import { notify } from "../services/notifications";
import "./bulk-barcodes.css";

const MAX = 50;
const PER_PAGE = 30;
const nameOf = c => c.customerName || c.name || "Customer";
const idOf = c => c.customerId || c.customerCode || c.barcode;

function label(doc, c) {
  const card = doc.createElement("article");
  const title = doc.createElement("strong");
  title.textContent = nameOf(c);
  const svg = doc.createElementNS("http://www.w3.org/2000/svg", "svg");
  JsBarcode(svg, String(c.barcode), {
    format: "CODE128", displayValue: false, width: 1, height: 38,
    margin: 0, marginLeft: 12, marginRight: 12,
  });
  // Ten-plus modules of white space on each side, independent of the cut line.
  const modules = parseFloat(svg.getAttribute("width"));
  const pitch = Math.min(0.4, 61 / modules);
  if (pitch < 0.3) throw new Error("Barcode too long");
  svg.setAttribute("width", (modules * pitch) + "mm");
  svg.setAttribute("height", (38 * pitch) + "mm");
  const line = doc.createElement("footer");
  const phone = doc.createElement("span");
  phone.textContent = c.phone || "";
  const code = doc.createElement("b");
  code.textContent = c.barcode;
  line.append(phone, code);
  card.append(title, svg, line);
  return card;
}

function openSheets(rows, preview) {
  const popup = window.open("", "_blank");
  if (!popup) return notify("Please allow pop-ups for barcode printing.");
  const doc = popup.document;
  try {
    doc.open();
    doc.write(`<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">
      <title>OM Tiffin Service - Customer Barcode Stickers</title>
      <style>
        @page { size:A4 portrait; margin:7mm }
        * { box-sizing:border-box }
        body { margin:0; font:10pt Arial,sans-serif; color:#000 }
        section { display:grid; width:195mm; grid-template-columns:repeat(3,1fr);
          grid-auto-rows:26.5mm; gap:1.8mm; background:#fff; break-inside:avoid }
        section + section { break-before:page }
        article { display:flex; flex-direction:column; align-items:center; justify-content:space-between;
          min-width:0; border:0.22mm solid #555; border-radius:1.5mm; padding:0.7mm 1mm; break-inside:avoid }
        strong { text-align:center; line-height:1.02; overflow-wrap:anywhere; margin:auto 0 }
        svg { flex:none; display:block }
        footer { width:100%; display:flex; justify-content:space-between; font-size:8pt; line-height:1.1; margin-top:0.5mm }
        nav { display:none }
        @media screen {
          body { background:#f1f5f9 }
          section { margin:14px auto; box-shadow:0 4px 16px #0002; zoom:var(--scale,1) }
          nav { display:flex; position:sticky; top:0; z-index:1; background:white; padding:12px;
            align-items:center; justify-content:center; flex-wrap:wrap; gap:10px }
          button { padding:10px; color:white; background:#1d4ed8; border:0; border-radius:10px; cursor:pointer }
        }
      </style></head><body><nav><span></span><button>Print Selected Barcodes</button><button>Close</button></nav></body></html>`);
    doc.close();
    let page, count = 0;
    for (const { customer, quantity } of rows) {
      if (!quantity) continue;
      const original = label(doc, customer);
      for (let i = 0; i < quantity; i++) {
        if (count++ % PER_PAGE === 0) {
          page = doc.createElement("section");
          doc.body.append(page);
        }
        page.append(original.cloneNode(true));
      }
    }
    doc.querySelector("nav span").textContent = count + " copies · " + Math.ceil(count / PER_PAGE) + " A4 pages";
    doc.querySelector("button").onclick = () => popup.print();
    doc.querySelector("button:last-child").onclick = () => popup.close();
    for (const card of doc.querySelectorAll("article")) {
      if (card.scrollHeight > card.clientHeight + 1 || card.scrollWidth > card.clientWidth + 1) {
        throw new Error("Label does not fit");
      }
    }
    const fit = () => doc.body.style.setProperty("--scale", Math.min(1, (doc.documentElement.clientWidth - 16) / 738));
    fit();
    popup.addEventListener("resize", fit);
    if (!preview) {
      popup.addEventListener("afterprint", () => popup.close(), { once: true });
      popup.print();
    }
  } catch {
    popup.close();
    notify("A selected label cannot fit safely. Check the customer name and barcode before printing.");
  }
}

export default function BulkBarcodeDialog({ customers, onClose }) {
  const dialog = useRef(null);
  const [query, setQuery] = useState("");
  const [amounts, setAmounts] = useState({});
  const reset = n => setAmounts(Object.fromEntries(customers.map(c => [c._id || c.barcode, n])));
  const update = (key, value) => {
    if (/^\d{0,2}$/.test(value) && Number(value) <= MAX)
      setAmounts(previous => ({ ...previous, [key]: value === "" ? "" : Number(value) }));
  };
  useEffect(() => {
    const node = dialog.current;
    node.showModal();
    return () => node.close();
  }, []);
  const rows = customers.map(customer => {
    const key = customer._id || customer.barcode;
    return { key, customer, quantity: amounts[key] ?? 1 };
  });
  const total = rows.reduce((sum, row) => sum + Number(row.quantity), 0);
  const selected = rows.filter(row => row.quantity > 0).length;
  const term = query.trim().toLowerCase();
  const visible = rows.filter(({ customer: c }) =>
    [nameOf(c), idOf(c), c._id, c.barcode, c.phone].some(v => String(v ?? "").toLowerCase().includes(term)));
  return (
    <dialog ref={dialog} className="bulk-labels" aria-labelledby="bulk-title" onCancel={onClose}>
      <header>
        <div className="barcode-modal-title" id="bulk-title">Print All Active Customer Barcodes</div>
        <div className="bulk-tools">
          <input type="search" placeholder="Search name, ID or mobile" aria-label="Search name, ID or mobile"
            value={query} onChange={e => setQuery(e.target.value)} />
          <button className="barcode-btn barcode-btn-close" onClick={() => reset(1)}>Reset All to 1</button>
          <button className="barcode-btn barcode-btn-close" onClick={() => reset(0)}>Clear All to 0</button>
        </div>
        <div className="bulk-caption">Customer · ID · Mobile <span>Print quantity (0–{MAX})</span></div>
      </header>
      <div className="bulk-list">
        {!visible.length && <p>No matching customers</p>}
        {visible.map(({ customer: c, key, quantity: q }) => (
          <div className="bulk-row" key={key}>
            <div><strong>{nameOf(c)}</strong>
              <div>{idOf(c)}{c.phone && " · " + c.phone}{!q && " · Excluded"}</div>
            </div>
            <div className="bulk-step">
              <button aria-label={"Decrease " + nameOf(c)} disabled={!q} onClick={() => update(key, q - 1)}>−</button>
              <input aria-label={"Copies for " + nameOf(c)} inputMode="numeric" value={q}
                onFocus={e => e.target.select()} onChange={e => update(key, e.target.value)}
                onBlur={() => { if (q === "") update(key, 0); }} />
              <button aria-label={"Increase " + nameOf(c)} disabled={q >= MAX} onClick={() => update(key, Number(q) + 1)}>+</button>
            </div>
          </div>
        ))}
      </div>
      <footer>
        <div aria-live="polite">{selected} selected customers · {total} barcode copies · Est. {Math.ceil(total / PER_PAGE)} A4 pages</div>
        <div className="bulk-tools">
          <button className="barcode-btn barcode-btn-close" onClick={onClose}>Cancel</button>
          <button className="barcode-btn barcode-btn-print" disabled={!total} onClick={() => openSheets(rows, true)}>Print Preview</button>
          <button className="barcode-btn barcode-btn-all" disabled={!total} onClick={() => openSheets(rows, false)}>Print Selected Barcodes</button>
        </div>
      </footer>
    </dialog>
  );
}
