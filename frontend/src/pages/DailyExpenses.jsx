import './daily-expenses.css';
import {useCallback,useEffect,useId,useMemo,useRef,useState} from 'react';
import {Plus,ReceiptText,Download,RefreshCw,Pencil,X} from 'lucide-react';
import DailyFinanceBreakdown from '../components/DailyFinanceBreakdown';
import {getBusinessDate} from '../utils/businessDate';
import {getExpenseReport,saveExpense,cancelExpense} from '../services/expenseService';
import {downloadFinancialReportPdf} from '../services/dashboardService';
const money=paise=>new Intl.NumberFormat('en-IN',{style:'currency',currency:'INR'}).format(Number(paise || 0)/100);
const dayLabel=value=>new Date(value+'T00:00:00+05:30').toLocaleDateString('en-IN',{day:'numeric',month:'short',year:'numeric'});
const field='mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 font-normal outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100';
function ExpenseDialog({entry,mode,month,categories,onClose,onSaved}){
 const dialog=useRef(null),titleId=useId(),inFlight=useRef(false),request=useRef(null);
 const [form,setForm]=useState(()=>({date:entry?.date || (month===getBusinessDate().slice(0,7)?getBusinessDate():month+'-01'),amount:entry?String(entry.amountPaise/100):'',title:entry?.title || '',category:entry?.category || 'groceries',paymentMethod:entry?.paymentMethod || 'Cash',note:entry?.note || '',reason:''}));
 const [busy,setBusy]=useState(false),[error,setError]=useState('');
 useEffect(()=>{const element=dialog.current,opener=document.activeElement;element.showModal();return()=>{element.close();if(opener?.isConnected)opener.focus();};},[]);
 const change=event=>setForm(previous=>({...previous,[event.target.name]:event.target.value}));
 const submit=async event=>{
  event.preventDefault();if(inFlight.current)return;inFlight.current=true;setBusy(true);setError('');
  const payload=mode==='cancel'?{reason:form.reason,revision:entry.revision}:{...form,...(entry?{revision:entry.revision}:{})};
  const signature=JSON.stringify(payload);if(request.current?.signature!==signature)request.current={signature,id:crypto.randomUUID()};payload.requestId=request.current.id;
  try{const response=mode==='cancel'?await cancelExpense(entry._id,payload):await saveExpense(payload,entry?._id);await onSaved(response.data);}
  catch(failure){setError(failure.response?.data?.message || 'Unable to save. Your entered values are retained; please retry.');}
  finally{inFlight.current=false;setBusy(false);}
 };
 return <dialog ref={dialog} aria-labelledby={titleId} onCancel={event=>{event.preventDefault();if(!busy)onClose();}} onClick={event=>{if(event.target===event.currentTarget&&!busy)onClose();}} className="fixed inset-0 m-auto max-h-[92dvh] w-[min(700px,96vw)] max-w-none overflow-y-auto rounded-3xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
  <header className="sticky top-0 z-10 flex items-center justify-between border-b border-slate-200 bg-white p-5"><div><h2 id={titleId} className="text-xl font-bold">{mode==='cancel'?'Cancel expense':entry?'Correct expense':'Add business expense'}</h2><p className="mt-1 text-sm text-slate-500">{mode==='cancel'?'The original entry and its history will be retained.':'Record an actual business cost. Income is fetched automatically.'}</p></div><button type="button" disabled={busy} onClick={onClose} aria-label="Close expense form" className="rounded-xl border p-2"><X size={20}/></button></header>
  <form onSubmit={submit} className="space-y-4 p-5">
  {error&&<p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</p>}
   {mode==='cancel'?<div className="rounded-xl bg-slate-50 p-4"><p className="font-semibold">{entry.title}</p><p className="mt-1 text-sm text-slate-500">{dayLabel(entry.date)} · {money(entry.amountPaise)}</p></div>:<>
    <div className="grid gap-4 sm:grid-cols-2"><label className="text-sm font-semibold">Expense date<input type="date" name="date" value={form.date} onChange={change} max={getBusinessDate()} min="2000-01-01" required className={field}/></label><label className="text-sm font-semibold">Amount (₹)<input type="number" name="amount" value={form.amount} onChange={change} step="0.01" min="0.01" max="9999999.99" inputMode="decimal" required className={field}/></label></div>
    <label className="block text-sm font-semibold">Description<input name="title" value={form.title} onChange={change} maxLength={140} placeholder="For example, vegetables for lunch" required className={field}/></label>
    <div className="grid gap-4 sm:grid-cols-2"><label className="text-sm font-semibold">Category<select name="category" value={form.category} onChange={change} className={field}>{Object.entries(categories).map(([key,label])=><option key={key} value={key}>{label}</option>)}</select></label><label className="text-sm font-semibold">Paid through<select name="paymentMethod" value={form.paymentMethod} onChange={change} className={field}><option>Cash</option><option>UPI</option><option>Bank</option></select></label></div>
    <label className="block text-sm font-semibold">Note (optional)<textarea name="note" value={form.note} onChange={change} rows={2} maxLength={500} className={field}/></label>
   </>}
   {(entry||mode==='cancel')&&<label className="block text-sm font-semibold">Reason for {mode==='cancel'?'cancellation':'correction'}<textarea name="reason" value={form.reason} onChange={change} required minLength={5} maxLength={500} rows={2} className={field}/></label>}
   <div className="flex flex-wrap justify-end gap-3 border-t pt-4"><button type="button" disabled={busy} onClick={onClose} className="rounded-xl border px-4 py-3 font-semibold">Close</button><button type="submit" disabled={busy} className={'rounded-xl px-5 py-3 font-semibold text-white disabled:opacity-50 '+(mode==='cancel'?'bg-red-700':'bg-blue-700')}>{busy?'Saving…':mode==='cancel'?'Cancel entry':entry?'Save correction':'Save expense'}</button></div>
  </form>
 </dialog>;
}
export default function DailyExpenses(){
 const [month,setMonth]=useState(()=>getBusinessDate().slice(0,7)),[report,setReport]=useState(null),[error,setError]=useState(''),[loading,setLoading]=useState(true),[exporting,setExporting]=useState(false),[selected,setSelected]=useState(null),[search,setSearch]=useState(''),[cycle,setCycle]=useState('all');
 const version=useRef(0),foreground=useRef(false);
 const [range,setRange]=useState(null);
 const filters=useMemo(()=>({year:Number(month.slice(0,4)),month:Number(month.slice(5,7)),cycle,...range}),[month,cycle,range]);
 const load=useCallback(async(options={})=>{
  const quiet=options.quiet===true;if(quiet&&foreground.current)return;const current=++version.current;
  if(!quiet){foreground.current=true;setLoading(true);}
  try{const response=await getExpenseReport(filters);if(current===version.current){setReport(response.data);if(!quiet)setError('');}}
  catch(failure){if(current===version.current&&!quiet)setError(failure.response?.data?.message || 'Unable to load this month. Please retry.');}
  finally{if(current===version.current&&!quiet){foreground.current=false;setLoading(false);}}
 },[filters]);
 useEffect(()=>{load();let running=false;const refresh=async()=>{if(document.hidden||running)return;running=true;try{await load({quiet:true});}finally{running=false;}};const timer=setInterval(refresh,30000);window.addEventListener('focus',refresh);return()=>{version.current++;clearInterval(timer);window.removeEventListener('focus',refresh);};},[load]);
 const summary=report?.summary || {},categories=report?.categories || {};
 const entries=useMemo(()=>{const needle=search.trim().toLowerCase();return (report?.entries || []).filter(row=>!needle||[row.title,row.note,row.category,row.paymentMethod,row.date].some(value=>String(value || '').toLowerCase().includes(needle)));},[report,search]);
 const saved=async row=>{setSelected(null);if(range){await load();return;}const targetCycle=Number(row.date.slice(8,10))<=15?'1':'2';const changedMonth=row.date.slice(0,7)!==month;const changedCycle=cycle!=='all'&&cycle!==targetCycle;if(changedMonth)setMonth(row.date.slice(0,7));if(changedCycle)setCycle(targetCycle);if(!changedMonth&&!changedCycle)await load();};
 const download=async()=>{setExporting(true);try{const response=await downloadFinancialReportPdf({...filters,basis:'bill-period',snapshot:report.snapshot});const url=URL.createObjectURL(new Blob([response.data],{type:'application/pdf'}));const link=document.createElement('a');link.href=url;link.download='OM-Tiffin-Monthly-Financial-Report-'+month+'-cycle-'+cycle+'.pdf';document.body.appendChild(link);link.click();link.remove();URL.revokeObjectURL(url);}catch(failure){setError(failure.response?.status===409?'Financial activity changed. Refresh the report before downloading.':'Unable to download PDF report.');}finally{setExporting(false);}};
 const metrics=[
  ['Total Tiffins Served',summary.totalQty,'Valid tiffin quantities for the selected activity dates.','count'],
  ['Total Tiffin Earnings',summary.liveRevenuePaise,'Earnings from valid tiffin entries, including charges awaiting bills.'],
  ['Total Payment Received',summary.paymentReceivedPaise,'Verified payments by receipt date, including qualifying payments against older bills.'],
  ['Total Expenses',summary.expensePaise,'Recorded business expenses for the selected activity dates.'],
  ['Pending Bill Generation',summary.unbilledRevenuePaise,'Earned tiffin charges still awaiting a generated bill.'],
  ['Total Customer Dues',summary.outstandingPaise,'Current outstanding invoice balances, which may include previous months.'],
  ['Estimated Business Profit / Loss',summary.operatingResultPaise,'Total tiffin earnings minus recorded expenses.','result'],
  ['Cash Surplus / Deficit',summary.cashResultPaise,'Verified payments received minus recorded expenses.','result'],
 ];
 const tiffins=[
  ['Breakfast Tiffins',summary.breakfastQty],['Lunch Tiffins',summary.lunchQty],['Dinner Tiffins',summary.dinnerQty],
  ['Total Tiffins',summary.totalQty],["Today's Tiffins",report?.todayTiffins,'Today in India, across activity filters.'],
  ['Charged Extra Line Items',summary.chargedExtraItems,'Extra charges are shown separately from meal quantities.'],
 ].map(([label,value,description])=>[label,value,description,'count']);
 const advanced=[
  ['Generated Bill Amount',summary.generatedBillPaise,'Total of generated customer bills for the selected billing period, including carried balances.'],
  ['Current-period Invoiced Revenue',summary.incomePaise,'New invoice charges for the selected billing period, excluding carried balances and including qualifying walk-ins.'],
  ['Received Against Selected-period Bills',summary.collectionPaise,'Payments linked to the selected bills, including payments received outside the activity dates.'],
  ['Invoice-based Net Earnings / Loss',summary.netEarningsPaise,'Current-period invoiced revenue minus recorded expenses.','result'],
  ['Bill-linked Receipts Less Expenses',summary.cashAfterExpensesPaise,'Receipts linked to the selected bills minus recorded expenses.','result'],
 ];
 return <main className="daily-expenses mx-auto max-w-7xl space-y-6 p-2 sm:p-5">
  <header className="expense-hero rounded-3xl bg-gradient-to-r from-slate-900 via-blue-900 to-blue-700 p-6 text-white shadow-lg sm:p-8"><div className="flex flex-wrap items-center justify-between gap-4"><div><p className="mb-2 text-xs font-semibold uppercase tracking-widest text-blue-200">Business finance</p><h1 className="text-3xl font-bold">Daily Expenses & Earnings</h1><p className="mt-2 max-w-2xl text-sm text-blue-100">Record daily costs and compare income against the original bill month and cycle.</p></div><button type="button" disabled={!report||loading} onClick={()=>setSelected({mode:'add'})} className="inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 font-semibold text-blue-800 shadow"><Plus size={18}/>Add expense</button></div></header>
  <section aria-label="Expense report controls" className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4"><label className="mr-auto text-sm font-semibold">Report month<input type="month" value={month} max={getBusinessDate().slice(0,7)} min="2000-01" onChange={event=>{if(event.target.value)setMonth(event.target.value);}} className={field}/></label><label className="text-sm font-semibold">Billing cycle<select aria-label="Billing cycle" value={cycle} onChange={event=>setCycle(event.target.value)} className={field}><option value="all">Both cycles</option><option value="1">Cycle 1 · 1st–15th</option><option value="2">Cycle 2 · 16th–month end</option></select></label><button type="button" disabled={loading} onClick={load} className="inline-flex items-center gap-2 rounded-xl border border-blue-200 px-4 py-3 text-sm font-semibold text-blue-700 disabled:opacity-50"><RefreshCw size={16}/>{loading?'Loading…':'Refresh'}</button><button type="button" disabled={exporting||loading||!!error||!report} onClick={download} className="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-4 py-3 text-sm font-semibold text-white disabled:opacity-50"><Download size={16}/>{exporting?'Preparing…':'Monthly report PDF'}</button></section>
  {error&&<p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{error}</p>}
  <form className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4" onSubmit={event=>{
    event.preventDefault();
    const values=new FormData(event.currentTarget);
    setRange({from:values.get('from'),to:values.get('to')||values.get('from')});
  }}>
    <label className="text-sm font-semibold">Activity from<input type="date" name="from" className={field} required /></label>
    <label className="text-sm font-semibold">Activity through<input type="date" name="to" className={field} /></label>
    <button type="submit" className="rounded-xl bg-blue-700 px-4 py-3 text-sm font-semibold text-white">Apply activity dates</button>
    <button type="button" className="rounded-xl border px-4 py-3 text-sm" onClick={()=>{const today=getBusinessDate();setMonth(today.slice(0,7));setCycle('all');setRange({from:today,to:today});}}>Today</button>
    {range&&<button type="button" className="rounded-xl border px-4 py-3 text-sm" onClick={()=>setRange(null)}>Use billing dates</button>}
  </form>
  {report?.dateRange&&<p className="text-sm text-slate-700">Activity dates {report.dateRange.from} through {report.dateRange.to} (IST). Invoices and linked receipts use {report.label}. Outstanding receivables reflect current balances. Operating profit uses recorded costs.</p>}
  <section aria-label="Finance overview">
    <MetricCards items={metrics}/>
  </section>
  <section aria-labelledby="tiffin-breakdown-heading">
    <h2 id="tiffin-breakdown-heading" className="mb-3 text-lg font-bold text-slate-900">Tiffin Breakdown</h2>
    <MetricCards items={tiffins}/>
  </section>
  <details className="rounded-2xl border border-slate-200 bg-white p-4">
    <summary className="cursor-pointer font-bold text-slate-900">Advanced Financial Details</summary>
    <p className="my-3 text-sm text-slate-700">Generated bills show amounts charged to customers. Tiffin earnings follow service dates, and total payments received follow receipt dates.</p>
    <MetricCards items={advanced}/>
  </details>
  {(summary.unpricedEntries>0||summary.uncertainCoverageEntries>0)&&<p role="status" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">Partial totals. {summary.unpricedEntries} entries lack historical pricing evidence and {summary.uncertainCoverageEntries} have unresolved invoice coverage. See the entry details below.</p>}
  {!!report?.daily?.length&&<DailyFinanceBreakdown key={report.dateRange.from+'-'+report.dateRange.to} daily={report.daily} today={getBusinessDate()} summary={summary} money={money}/>}
  <p className="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-900">Income and receipts are grouped by the original bill month/cycle. Payment receipt dates remain unchanged, even for later collections. Wallet top-ups and excess credit are excluded. Net earnings deduct recorded expenses only.</p>
  <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="border-b p-5"><h2 className="text-lg font-bold text-slate-900">Billing cycle overview</h2><p className="mt-1 text-sm text-slate-500">Receipt totals follow the linked invoice, including payments received later. Expenses use their actual date.</p></header><div className="overflow-x-auto"><table className="w-full min-w-[650px] text-left text-sm"><thead className="bg-slate-50 text-slate-600"><tr>{['Bill cycle','Invoice income','Received against bills','Expenses','Net earnings'].map(label=><th key={label} className="px-5 py-3 font-semibold">{label}</th>)}</tr></thead><tbody>{(report?.cycles||[]).map(row=><tr key={row.cycle} className="border-t"><td className="px-5 py-4 font-medium">{month} · Cycle {row.cycle}</td><td className="px-5 py-4 text-blue-700">{money(row.incomePaise)}</td><td className="px-5 py-4">{money(row.collectionPaise)}</td><td className="px-5 py-4 text-orange-700">{money(row.expensePaise)}</td><td className="px-5 py-4 font-semibold text-emerald-700">{money(row.netPaise)}</td></tr>)}</tbody></table></div></section>
  <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="border-b p-5"><h2 className="text-lg font-bold text-slate-900">Bills & payment dates</h2><p className="mt-1 text-sm text-slate-500">Open a bill to see exactly when its money was received. Carried balances are shown separately from current-period invoice income.</p></header>{(report?.basisWarnings||[]).map(warning=><p key={warning} className="mx-5 my-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{warning}</p>)}<div className="divide-y">{(report?.invoices||[]).map((bill,index)=><details key={bill.billId||index} className="p-5"><summary className="cursor-pointer font-medium text-slate-800">{report.customers?.[bill.customer]?.name||'Customer'} · {bill.invoice} · Cycle {bill.cycle}<span className="mt-2 block text-sm font-normal text-slate-500">Generated {bill.generatedAt?new Date(bill.generatedAt).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'}):'Date unavailable'} · Invoice income {money(Number(bill.grossAmount)*100)} · Received {money(bill.receivedPaise)}{bill.carryPaise>0?' · Prior balance carried '+money(bill.carryPaise):''}</span></summary><ul className="mt-3 space-y-2 rounded-xl bg-slate-50 p-4 text-sm">{(report.receipts||[]).filter(receipt=>receipt.billId===bill.billId).map(receipt=><li key={receipt.id}>{money(Number(receipt.amount)*100)} · Received {new Date(receipt.receivedAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})} · {receipt.reference||'No reference'}</li>)}{!(report.receipts||[]).some(receipt=>receipt.billId===bill.billId)&&<li className="text-slate-500">No direct receipt recorded for this bill.</li>}</ul></details>)}{!report?.invoices?.length&&<p className="p-6 text-sm text-slate-500">No invoices for this bill period.</p>}</div></section>
  <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="flex flex-wrap items-center justify-between gap-3 border-b p-5"><div><h2 className="text-lg font-bold text-slate-900">Expense entries</h2><p className="mt-1 text-sm text-slate-500">Corrections and cancellations preserve the original history.</p></div><input aria-label="Search expense entries" type="search" value={search} onChange={event=>setSearch(event.target.value)} placeholder="Search expenses" className="rounded-xl border border-slate-300 px-3 py-2 text-sm"/></header><div className="divide-y divide-slate-100">{entries.map(row=><article key={row._id} className={'p-5 '+(row.status==='cancelled'?'bg-slate-50':'')}><div className="flex flex-wrap items-start justify-between gap-3"><div><p className="font-semibold text-slate-900">{row.title}<span className={'ml-2 rounded-full px-2 py-1 text-xs '+(row.status==='cancelled'?'bg-slate-200 text-slate-600':'bg-blue-50 text-blue-700')}>{row.status==='cancelled'?'Cancelled':categories[row.category] || row.category}</span></p><p className="mt-2 text-sm text-slate-500">{dayLabel(row.date)} · {row.paymentMethod}{row.note?' · '+row.note:''}</p></div><div className="flex items-center gap-3"><strong className={'text-lg '+(row.status==='cancelled'?'text-slate-400 line-through':'text-slate-900')}>{money(row.amountPaise)}</strong>{row.status!=='cancelled'&&<><button type="button" aria-label={'Correct '+row.title} onClick={()=>setSelected({mode:'edit',entry:row})} className="rounded-lg border p-2 text-blue-700"><Pencil size={16}/></button><button type="button" aria-label={'Cancel '+row.title} onClick={()=>setSelected({mode:'cancel',entry:row})} className="rounded-lg border p-2 text-red-700"><X size={16}/></button></>}</div></div><details className="mt-3 text-xs text-slate-500"><summary className="cursor-pointer font-medium">Entry history ({row.history?.length || 0})</summary><ul className="mt-2 space-y-1">{(row.history || []).map((event,index)=><li key={index}>{event.action} · {new Date(event.at).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})}{event.reason?' · '+event.reason:''}</li>)}</ul></details></article>)}{!entries.length&&<div className="p-10 text-center"><ReceiptText className="mx-auto mb-3 text-blue-400" size={32}/><h3 className="font-semibold text-slate-800">No expense entries</h3><p className="mt-1 text-sm text-slate-500">Use Add expense to record your first cost for this month.</p></div>}</div></section>
  {selected&&<ExpenseDialog entry={selected.entry} mode={selected.mode} month={month} categories={categories} onClose={()=>setSelected(null)} onSaved={saved}/>}
 </main>;
}

function MetricCards({items}){
 return <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
   {items.map(([label,value,description,kind])=><div key={label} className="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
     <dt className="text-sm font-semibold text-slate-700">{label}</dt>
     <dd className={'mt-2 break-words text-xl font-bold tabular-nums '+(kind==='result'?(value<0?'text-red-700':'text-emerald-700'):'text-blue-900')}>
       {value==null?'—':kind==='count'?Number(value).toLocaleString('en-IN'):money(value)}
     </dd>
     {description&&<dd className="mt-2 text-sm text-slate-600">{description}</dd>}
   </div>)}
 </dl>;
}
