import {useState} from 'react';

const types=['Utility','Marketing','Authentication','Other','Unavailable'];
const unknown='Unavailable';
const money=v=>v==null?unknown:'₹'+(v/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
const total=(rows,key)=>rows.length&&rows.every(r=>Number.isInteger(r[key]))?rows.reduce((n,r)=>n+r[key],0):null;
const time=s=>new Date(s).toLocaleString('en-IN',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric',hour:'numeric',minute:'2-digit',hour12:true}).replace(/am|pm/i,m=>m.toUpperCase())+' IST';

export default function MessagingSummary({data,range}){
 const [category,set]=useState('');
 const lines=data.lines.filter(r=>!category||r.category===category);
 const invoices=lines.filter(r=>r.kind==='invoice');
 const usage=data.usage.filter(r=>!category||r.category===category);
 const pending=usage.filter(r=>!r.verified);
 const stats=[
  ['Tracked',total(usage,'count')??(category?unknown:0)],
  ['Verified billable',total(invoices,'billable')??unknown],
  ['Verified free',total(invoices,'free')??unknown],
  ['Pending ID checks',category&&category!=='Unavailable'&&!usage.length?unknown:pending.reduce((n,r)=>n+r.count,0)],
  ['Confirmed expense',money(total(lines,'paise'))]
 ];
 return <section aria-label="WhatsApp billing" className="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-800 shadow-sm sm:p-5">
  <header className="flex flex-wrap items-center justify-between gap-3">
   <div><h2 className="text-lg font-bold text-blue-950">WhatsApp / Meta Messaging Charges</h2>
    <p className="text-slate-600">{range.from} – {range.to} · IST</p></div>
   <select aria-label="Applied message category" className="rounded-lg border border-blue-200 bg-blue-50 p-2 text-blue-900" value={category} onChange={e=>set(e.target.value)}>
    <option value="">All categories</option>{types.map(t=><option key={t}>{t}</option>)}
   </select>
  </header>
  <dl className="my-4 grid grid-cols-2 gap-2 lg:grid-cols-5">{stats.map(([label,value],i)=><div key={label} className={i===4?'col-span-2 rounded-xl bg-emerald-50 p-3 text-emerald-900 lg:col-span-1':'rounded-xl bg-slate-50 p-3'}>
   <dt>{label}</dt><dd className="mt-1 text-base font-bold wrap-anywhere">{value}</dd></div>)}</dl>
  <div className="flex flex-wrap gap-x-5 gap-y-2">{types.filter(t=>category?t===category:t!==unknown||lines.some(r=>r.category===t)).map(t=><span key={t}>{t} <b>{money(total(lines.filter(r=>r.category===t),'paise'))}</b></span>)}</div>
  {data.partial&&<p className="mt-3">A statement covers a wider period. Select the full period to include it. No daily split is available.</p>}
  <p className="mt-3 font-medium text-emerald-800">{data.latest?'Last reconciliation in range · '+time(data.latest):'No verified statement in range'}</p>
  {(pending.length>0||!lines.length)&&<p className="my-3 rounded-lg border-l-4 border-amber-500 bg-amber-50 p-3 text-amber-950">Pending verification · {lines.length?'Aggregate evidence does not identify individual messages.':'No matching final billing evidence.'} Unverified charges are excluded. Reconcile the official statement privately.</p>}
  {lines.map((r,i)=><div key={i} className="border-t border-slate-200 py-3">
   <strong>{r.category} · {r.kind} · {r.currency} {money(r.paise)}</strong>
   <div>{r.from} – {r.to} · Issued {r.sourceDate} · Verified {time(r.verifiedAt)}</div>
   <div>Tax ({r.taxTreatment}) {money(r.taxPaise)} · Fees {money(r.feePaise)} · Market {r.market}</div>
  </div>)}
  {!category&&data.cash?.map((r,i)=><p key={i} className="py-2 text-slate-700">{r.date} · Verified {r.kind} · {money(r.paise)} · Cash only</p>)}
  <details className="mt-2"><summary className="cursor-pointer font-semibold text-blue-800">Tracked messages by date and template</summary>
   <p className="my-2 text-slate-600">Provider IDs counted once by dispatch completion or recorded send date. Statement counts are separate. Category filters require provider evidence.</p>
   {usage.map((r,i)=><div key={i} className="border-t py-2 wrap-anywhere">{r.date} · {r.template} · {r.count} · {r.category||unknown} · {r.verified?'Verified in statement':'Pending verification'} · Individual charge unavailable</div>)}
   {!usage.length&&<p>No matching message records.</p>}
  </details>
 </section>;
}
