const rupees = paise => "₹" + (paise / 100).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** Approved extras and combined totals of a regular invoice. Bills without extras show nothing here. */
export default function BillExtras({ bill }) {
  const extras = bill?.approvedExtras;
  if (!extras?.lines?.length) return null;
  const previous = Math.round(Number(bill.previousPendingAmount || 0) * 100);
  const total = Math.round(Number(bill.totalAmount || 0) * 100);
  const groups = [["Approved Extra Tiffins", extras.lines.filter(line => !line.lateFrom && line.kind === "tiffin")], ["Approved Extra Items", extras.lines.filter(line => !line.lateFrom && line.kind !== "tiffin")],
    ["Previous Cycle Extra Adjustment", extras.lines.filter(line => line.lateFrom)]];
  const totals = [["Regular Tiffin Subtotal", total - previous - extras.totalPaise], ["Extra Amount Subtotal", extras.totalPaise],
    ...(previous ? [["Previous Outstanding", previous]] : []), ["Combined Grand Total", total]];
  return <div className="my-6 min-w-0 space-y-6 text-sm text-slate-700 [overflow-wrap:anywhere]">
    {groups.map(([title, lines]) => lines.length > 0 && <section key={title}>
      <h3 className="mb-3 text-lg font-bold text-slate-900">{title}</h3>
      <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200">
        {lines.map((line, index) => <li key={index} className="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 p-3">
          <span className="min-w-0"><strong className="block text-slate-900">{line.name}</strong>{line.day.split("-").reverse().join("/")} &middot; {line.meal}{line.lateFrom && ` · request TIF-${line.source.slice(-8).toUpperCase()} · from invoice ${line.lateFrom}`}</span>
          <span className="ml-auto text-right"><span className="block">{line.quantity}{line.unit && " " + line.unit} &times; {rupees(line.ratePaise)}</span><strong className="text-slate-900">{rupees(line.amountPaise)}</strong></span>
        </li>)}
      </ul>
    </section>)}
    <dl className="space-y-2 rounded-xl bg-slate-100 p-4">
      {totals.map(([name, value], index) => <div key={name} className={`flex flex-wrap justify-between gap-x-4 ${index === totals.length - 1 ? "border-t border-slate-300 pt-2 text-base font-bold text-slate-900" : ""}`}><dt>{name}</dt><dd className="ml-auto font-bold">{rupees(value)}</dd></div>)}
    </dl>
  </div>;
}
