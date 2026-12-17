import ExpenseReceipt from '../components/ExpenseReceipt';
import ExpenseEvidence from '../components/ExpenseEvidence';
import './daily-expenses.css';
import {useCallback,useEffect,useId,useMemo,useRef,useState} from 'react';
import {Plus,ReceiptText,Download,RefreshCw,Pencil,X} from 'lucide-react';
import DailyFinanceBreakdown from '../components/DailyFinanceBreakdown';
import {getBusinessDate} from '../utils/businessDate';
import {getExpenseReport,saveExpense,cancelExpense,getExpenseCategories,saveExpenseCategory} from '../services/expenseService';
import {downloadFinancialReportPdf} from '../services/dashboardService';
const money=paise=>new Intl.NumberFormat('en-IN',{style:'currency',currency:'INR'}).format(Number(paise || 0)/100);
const dayLabel=value=>new Date(value+'T00:00:00+05:30').toLocaleDateString('en-IN',{day:'numeric',month:'short',year:'numeric',timeZone:'Asia/Kolkata'});
const field='mt-1 min-h-11 min-w-0 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 font-normal outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100';
const units={kg:'Kilogram',g:'Gram',l:'Litre',ml:'Millilitre',piece:'Piece',packet:'Packet',bag:'Bag',bottle:'Bottle',cylinder:'Cylinder',other:'Other'};
const vegetableDefault='vegetables/general-vegetables-all-vegetables';
function expenseClassification(row,catalog){
 if(row.subcategoryName)return row.subcategoryName;
 if(row.subcategory)return 'Historical subcategory · '+row.subcategory;
 if(!catalog)return null;
 const main=catalog.items.find(item=>item.id===row.category&&item.parent===null);
 return !main||catalog.items.some(item=>item.parent===main.id&&item.active)?'Legacy / Unclassified':null;
}

function EvidenceWarning({count,label,description,records,getKey,renderRecord}){
 if(!count)return null;
 return <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
  <p className="font-semibold">{count} {label}</p>
  <p className="mt-1">{description}</p>
  {!!records?.length&&<details className="mt-2">
   <summary className="cursor-pointer font-medium underline underline-offset-2">Affected records</summary>
   <ul className="mt-2 max-h-48 space-y-1 overflow-y-auto pl-4 list-disc wrap-anywhere">
    {records.map(row=><li key={getKey(row)}>{renderRecord(row)}</li>)}
   </ul>
  </details>}
 </div>;
}

function ExpenseDialog({entry,mode,month,categories,catalog,onClose,onSaved}){
 const dialog=useRef(null),titleId=useId(),inFlight=useRef(false),request=useRef(null);
 const [form,setForm]=useState(()=>({date:entry?.date || (month===getBusinessDate().slice(0,7)?getBusinessDate():month+'-01'),amount:entry?String((entry.sourceAmountPaise??entry.amountPaise)/100):'',title:entry?.title || '',category:entry?.category || '',subcategory:entry?.subcategory || '',paymentMethod:entry?.paymentMethod || 'Cash',paymentStatus:entry?(entry.paymentStatus || 'unknown'):'paid',paymentDate:entry?.paymentDate || '',allocation:entry?.provisional?'estimate':entry?.allocationFrom?'daily':'period',allocationFrom:entry?.allocationFrom||'',allocationTo:entry?.allocationTo||'',businessUse:entry?.businessUse||'unallocated',expensePeriod:entry?.expensePeriod || '',quantity:entry?.quantity || '',unit:entry?.unit || '',supplier:entry?.supplier || '',reference:entry?.reference || '',note:entry?.note || '',reason:''}));
 const [busy,setBusy]=useState(false),[error,setError]=useState('');
 useEffect(()=>{const element=dialog.current,opener=document.activeElement;element.showModal();return()=>{element.close();if(opener?.isConnected)opener.focus();};},[]);
 const items=catalog?.items || [];
 const mains=items.filter(item=>item.parent===null&&item.id!=='payroll'&&(item.active||item.id===entry?.category));
 const activeChildren=items.filter(item=>item.parent===form.category&&item.active);
 const historicalChild=form.category===entry?.category?entry?.subcategory:null;
 const subcategories=items.filter(item=>item.parent===form.category&&(item.active||item.id===historicalChild));
 const legacy=entry&&!entry.subcategory&&form.category===entry.category;
 const change=event=>{
  const {name,value}=event.target;
  setForm(previous=>name==='category'
   ? {...previous,category:value,allocation:'period',subcategory:value==='vegetables'&&items.some(item=>item.id===vegetableDefault&&item.active)?vegetableDefault:''}
   : {...previous,[name]:value,...(name==='expensePeriod'?{allocationFrom:'',allocationTo:'',allocation:'period'}:{}),...(name==='allocation'&&value==='estimate'?{paymentStatus:'unpaid',paymentDate:''}:{}),...(name==='paymentStatus'&&value!=='paid'?{paymentDate:''}:{})});
 };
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
    <div className="grid gap-4 sm:grid-cols-2">
     <label className="text-sm font-semibold">Category<select aria-label="Category" name="category" value={form.category} onChange={change} required className={field}>
      <option value="">Choose category</option>
      {entry&&!mains.some(item=>item.id===entry.category)&&<option value={entry.category}>{categories[entry.category] || entry.category}</option>}
      {mains.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}
     </select></label>
     <label className="text-sm font-semibold">Subcategory<select aria-label="Subcategory" name="subcategory" value={form.subcategory} onChange={change} required={!legacy&&activeChildren.length>0} disabled={!subcategories.length} className={field}>
      <option value="">{legacy?'Keep original classification':subcategories.length?'Choose subcategory':'No available subcategories'}</option>
      {subcategories.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}
     </select></label>
    </div>
    <label className="block text-sm font-semibold">Description (optional)<input name="title" value={form.title} onChange={change} maxLength={140} className={field}/></label>
    <details className="rounded-xl border border-slate-200 p-3">
     <summary className="cursor-pointer text-sm font-semibold">Quantity, expense month and payment details</summary>
     <div className="mt-3 grid gap-4 sm:grid-cols-2">
      <label className="text-sm font-semibold">Quantity<input type="number" name="quantity" value={form.quantity} onChange={change} step=".001" min=".001" max="99999999.999" required={!!form.unit} className={field}/></label>
      <label className="text-sm font-semibold">Unit<select name="unit" value={form.unit} onChange={change} required={!!form.quantity} className={field}><option value="">Choose unit</option>{Object.entries(units).map(([value,label])=><option key={value} value={value}>{label}</option>)}</select></label>
      {Number(form.amount)>0&&Number(form.quantity)>0&&form.unit&&<p className="text-sm sm:col-span-2">Recorded unit cost {money(Number(form.amount)*100/Number(form.quantity))} per {units[form.unit].toLowerCase()}</p>}
      <label className="text-sm font-semibold">Expense month<input type="month" name="expensePeriod" value={form.expensePeriod} onChange={change} min="2000-01" max={getBusinessDate().slice(0,7)} className={field}/></label>
      <label className="text-sm font-semibold">Cost attribution<select className={field} name="businessUse" value={form.businessUse} onChange={change}><option value="unallocated">Shared or unknown</option><option value="tiffin">Tiffin only</option><option value="pg">PG only</option></select></label>
      {form.expensePeriod&&['rent','electricity','communication'].includes(form.category)&&<>
       <label className="text-sm font-semibold">Recognition<select name="allocation" className={field} onChange={change} value={form.allocation}><option value="period">Full month adjustment</option><option value="daily">Daily allocation</option>{form.category==='electricity'&&<option value="estimate">Provisional daily estimate</option>}</select></label>
       {form.allocation!=='period'&&<>
        <p className="text-sm sm:col-span-2">Leave coverage dates blank for the whole month. Correct the estimate to daily allocation when the actual bill arrives.</p>
        {['From','To'].map(label=><label key={label} className="text-sm font-semibold">Coverage {label}<input type="date" name={'allocation'+label} value={form['allocation'+label]} onChange={change} className={field}/></label>)}
       </>}
      </>}
      <label className="text-sm font-semibold">Payment status<select name="paymentStatus" value={form.paymentStatus} onChange={change} className={field}><option value="paid">Paid</option><option value="unpaid">Unpaid</option>{entry&&<option value="unknown">Payment unverified</option>}</select></label>
      {form.paymentStatus==='paid'&&<><label className="text-sm font-semibold">Actual payment date<input type="date" name="paymentDate" value={form.paymentDate} onChange={change} max={getBusinessDate()} className={field}/><span className="text-xs font-normal text-slate-600">Defaults to the expense date.</span></label><label className="text-sm font-semibold">Paid through<select name="paymentMethod" value={form.paymentMethod} onChange={change} className={field}><option>Cash</option><option>UPI</option><option>Bank</option></select></label></>}
      <label className="text-sm font-semibold">Supplier<input name="supplier" value={form.supplier} onChange={change} maxLength={100} className={field}/></label>
      <label className="text-sm font-semibold">Bill or reference number<input name="reference" value={form.reference} onChange={change} maxLength={100} className={field}/></label>
     </div>
    </details>
    <label className="block text-sm font-semibold">Note (optional)<textarea name="note" value={form.note} onChange={change} rows={2} maxLength={500} className={field}/></label>
   </>}
   {(entry||mode==='cancel')&&<label className="block text-sm font-semibold">Reason for {mode==='cancel'?'cancellation':'correction'}<textarea name="reason" value={form.reason} onChange={change} required minLength={5} maxLength={500} rows={2} className={field}/></label>}
   <div className="flex flex-wrap justify-end gap-3 border-t pt-4"><button type="button" disabled={busy} onClick={onClose} className="rounded-xl border px-4 py-3 font-semibold">{mode==='cancel'?'Keep expense':'Cancel'}</button><button type="submit" disabled={busy} className={'rounded-xl px-5 py-3 font-semibold text-white disabled:opacity-50 '+(mode==='cancel'?'bg-red-700':'bg-blue-700')}>{busy?'Saving…':mode==='cancel'?'Cancel entry':entry?'Save correction':'Save expense'}</button></div>
  </form>
 </dialog>;
}
function DailySalary({report}){
 const [count,setCount]=useState(6);
 const rows=report.entries.filter(e=>e.source==='payroll'&&e.date&&e.payroll?.states);
 const days=new Map(report.daily.map(d=>[d.date,d]));
 const accrued=rows.reduce((sum,row)=>sum+row.amountPaise,0);
 const delta=(report.summary.salaryExpensePaise??0)-accrued;
 return <section aria-label="Operating expenses by employee" className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
  <header className="flex flex-wrap items-center justify-between gap-3 border-b p-4">
   <div><h2 className="text-lg font-bold">Operating Expenses &middot; Daily salary</h2>
    <p className="text-sm text-slate-600">From attendance. Included once in expenses. Salary payments appear separately in cash flow.</p></div>
   <div><p className="text-xs font-semibold uppercase text-slate-500">Earned in selected dates</p><strong className="text-xl text-blue-900">{money(accrued)}</strong></div>
  </header>
  {!rows.length&&<p className="p-4">No eligible salary entries for these dates and filters.</p>}
  {rows.slice(0,count).map(row=><div key={row._id} className="grid gap-2 border-b px-4 py-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
   <div><strong>{dayLabel(row.date)}</strong><p>{row.title}</p></div>
   <div>{Object.entries(row.payroll.states).map(([shift,state])=><p key={shift}>{shift} &middot; {state}</p>)}</div>
   <div>Earned salary <strong>{money(row.amountPaise)}</strong><p className="text-xs text-slate-600">Absence deduction {money(row.payroll.absencePaise)}</p></div>
   <div>Day expenses {money(days.get(row.date)?.expensePaise)}<p>Day profit {money(days.get(row.date)?.operatingResultPaise)}</p></div>
  </div>)}
  {rows.length>6&&<button type="button" className="p-4 font-semibold text-blue-800" onClick={()=>setCount(count===6?rows.length:6)}>{count===6?'Show all '+rows.length+' salary entries':'Show latest six'}</button>}
  {!!delta&&<p className="p-4">Separate payroll cycle adjustments {money(delta)}</p>}
 </section>;
}
export default function DailyExpenses(){
 const [month,setMonth]=useState(()=>getBusinessDate().slice(0,7)),[report,setReport]=useState(null),[error,setError]=useState(''),[loading,setLoading]=useState(true),[exporting,setExporting]=useState(false),[selected,setSelected]=useState(null),[search,setSearch]=useState(''),[cycle,setCycle]=useState('all');
 const version=useRef(0),foreground=useRef(false);
 const [range,setRange]=useState(null);
 const [scope,setScope]=useState('month');
 const [expenseFilters,setExpenseFilters]=useState({});
 const [catalog,setCatalog]=useState(null);
 const [managing,setManaging]=useState(false);
 const filters=useMemo(()=>({
  year:scope==='all'?'all':Number(month.slice(0,4)),
  month:scope==='month'?Number(month.slice(5,7)):'all',
  cycle,...(range?{scope:'range',...range}:{}),...expenseFilters,
 }),[month,cycle,range,scope,expenseFilters]);
 const load=useCallback(async(options={})=>{
  const quiet=options.quiet===true;if(quiet&&foreground.current)return;const current=++version.current;
  if(!quiet){foreground.current=true;setLoading(true);}
  try{const response=await getExpenseReport(filters);if(current===version.current){setReport(response.data);if(!quiet)setError('');}}
  catch(failure){if(current===version.current&&!quiet)setError(failure.response?.data?.message || 'Unable to load this month. Please retry.');}
  finally{if(current===version.current&&!quiet){foreground.current=false;setLoading(false);}}
 },[filters]);
 useEffect(()=>{load();let running=false;const refresh=async()=>{if(document.hidden||running)return;running=true;try{await load({quiet:true});}finally{running=false;}};const notify=event=>{if(event.key==='omt-payroll-update')refresh();};window.addEventListener('storage',notify);const timer=setInterval(refresh,30000);window.addEventListener('focus',refresh);return()=>{version.current++;clearInterval(timer);window.removeEventListener('storage',notify);window.removeEventListener('focus',refresh);};},[load]);
 const updateCatalog=useCallback(next=>setCatalog(current=>!current||next.revision>=current.revision?next:current),[]);
 const loadCatalog=useCallback(async()=>{
  try{updateCatalog((await getExpenseCategories()).data);}
  catch(failure){setError(failure.response?.data?.message || 'Unable to load expense categories.');}
 },[updateCatalog]);
 useEffect(()=>{loadCatalog();window.addEventListener('focus',loadCatalog);return()=>window.removeEventListener('focus',loadCatalog);},[loadCatalog]);
 const summary=report?.summary || {},categories=report?.categories || {};
 const entries=useMemo(()=>{const needle=search.trim().toLowerCase();return (report?.entries || []).filter(row=>!needle||[row.title,row.note,row.categoryName,row.subcategoryName,row.paymentMethod,row.date].some(value=>String(value || '').toLowerCase().includes(needle)));},[report,search]);
 const saved=async row=>{setSelected(null);if(range){await load();return;}const targetCycle=Number(row.date.slice(8,10))<=15?'1':'2';const changedMonth=row.date.slice(0,7)!==month;const changedCycle=cycle!=='all'&&cycle!==targetCycle;if(changedMonth)setMonth(row.date.slice(0,7));if(changedCycle)setCycle(targetCycle);if(!changedMonth&&!changedCycle)await load();};
 const download=async(format='pdf')=>{
  setExporting(true);
  try{
   let blob;
   if(format==='pdf'){
    const response=await downloadFinancialReportPdf({...filters,basis:'bill-period',snapshot:report.snapshot});
    blob=new Blob([response.data],{type:'application/pdf'});
   }else{
    const {financeSheets,financeCsv,financeXlsx}=await import('../services/financeExport');
    const sheets=financeSheets(report);
    blob=format==='csv'?new Blob([financeCsv(sheets)],{type:'text/csv;charset=utf-8'}):new Blob([financeXlsx(sheets)],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
   }
   const url=URL.createObjectURL(blob);
   const link=document.createElement('a');
   link.href=url;link.download='OM-Tiffin-Financial-Report-'+report.dateRange.from+'-to-'+report.dateRange.to+'.'+format;
   document.body.appendChild(link);link.click();link.remove();URL.revokeObjectURL(url);
  }catch(failure){
   setError(failure.response?.status===409?'Financial activity changed. Refresh the report before downloading.':'Unable to download '+format.toUpperCase()+' report.');
  }finally{setExporting(false);}
 };
 const metrics=[
  ['Total Tiffins Served',summary.totalQty,'Valid tiffin quantities for the selected activity dates.','count'],
  ['Regular Tiffin Earnings',summary.liveRevenuePaise,'Earnings from valid regular tiffin entries, including charges awaiting bills.'],
  ['Walk-in Earnings',summary.walkInRevenuePaise],
  ['Combined Tiffin Earnings',(summary.liveRevenuePaise??0)+(summary.walkInRevenuePaise??0)],
  ['PG Earnings',summary.pgRevenuePaise],
  ['Total Business Earnings',summary.businessRevenuePaise],
  ['Total Payment Received',summary.paymentReceivedPaise,'Verified payments by receipt date, including qualifying payments against older bills.'],
  ['Total Operating Expenses',summary.expensePaise,'Costs recognized in the applicable expense period.'],
  ['Worker Salary Expense',summary.salaryExpensePaise],
  ['Salary Payments',summary.salaryCashPaise],
  ['Actual Cash Outflow',summary.cashOutflowPaise],
  ['Pending Bill Generation',summary.unbilledRevenuePaise,'Earned tiffin charges still awaiting a generated bill.'],
  ['Total Customer Dues',summary.outstandingPaise,'Current outstanding invoice balances, which may include previous months.'],
  ['Estimated Business Profit / Loss',summary.operatingResultPaise,'Business earnings less operating expenses.','result'],
  ['Cash Surplus / Deficit',summary.cashResultPaise,'Verified collections less recorded cash outflow.','result'],
 ];
 const tiffins=[
  ['Breakfast Tiffins',summary.breakfastQty],['Lunch Tiffins',summary.lunchQty],['Dinner Tiffins',summary.dinnerQty],
  ['Regular Tiffins',summary.regularQty],['Walk-in Tiffins',summary.walkInQty],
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
  <header className="expense-hero">
   <h1>Daily Expenses & Earnings</h1>
   <div className="expense-hero-actions">
    <button type="button" disabled={!catalog} onClick={()=>{setManaging(value=>!value);loadCatalog();}} aria-expanded={managing}>Manage Expense Categories</button>
    <button type="button" disabled={!report||!catalog||loading} onClick={()=>setSelected({mode:'add'})}><Plus size={18} aria-hidden="true"/>Add expense</button>
   </div>
  </header>
  {managing&&catalog&&<CategoryManager catalog={catalog} onSaved={next=>{updateCatalog(next);load();}} onReload={loadCatalog}/>}
  <section aria-label="Expense report controls" className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4"><label className="mr-auto text-sm font-semibold">Report month<input type="month" value={month} max={getBusinessDate().slice(0,7)} min="2000-01" onChange={event=>{if(event.target.value){setMonth(event.target.value);setRange(null);setScope('month');}}} className={field}/></label><label className="text-sm font-semibold">Billing cycle<select aria-label="Billing cycle" value={cycle} onChange={event=>{setCycle(event.target.value);if(range){setRange(null);setScope('month');}}} className={field}><option value="all">Both cycles</option><option value="1">Cycle 1 · 1st–15th</option><option value="2">Cycle 2 · 16th–month end</option></select></label><button type="button" disabled={loading} onClick={load} className="inline-flex items-center gap-2 rounded-xl border border-blue-200 px-4 py-3 text-sm font-semibold text-blue-700 disabled:opacity-50"><RefreshCw size={16}/>{loading?'Loading…':'Refresh'}</button><button type="button" disabled={exporting||loading||!!error||!report} onClick={()=>download('pdf')} className="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-4 py-3 text-sm font-semibold text-white disabled:opacity-50"><Download size={16}/>{exporting?'Preparing…':'Download PDF'}</button>{['xlsx','csv'].map(format=><button key={format} type="button" disabled={exporting||loading||!!error||!report} onClick={()=>download(format)} className="rounded-xl border border-blue-200 px-4 py-3 text-sm font-semibold text-blue-700 disabled:opacity-50">Download {format==='xlsx'?'Excel':'CSV'}</button>)}</section>
  {error&&<p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{error}</p>}
  <form className="expense-activity-controls flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4" onSubmit={event=>{
    event.preventDefault();
    const values=new FormData(event.currentTarget);
    setCycle('all');setScope('range');setRange({from:values.get('from'),to:values.get('to')||values.get('from')});
  }}>
    <label className="text-sm font-semibold">Activity from<input type="date" name="from" className={field} required /></label>
    <label className="text-sm font-semibold">Activity through<input type="date" name="to" className={field} /></label>
    <button type="submit" className="rounded-xl bg-blue-700 px-4 py-3 text-sm font-semibold text-white">Apply activity dates</button>
    <button type="button" className="rounded-xl border px-4 py-3 text-sm" onClick={()=>{const today=getBusinessDate();setMonth(today.slice(0,7));setCycle('all');setScope('range');setRange({from:today,to:today});}}>Today</button>
    <label className="text-sm font-semibold">Report period<select className={field} value={scope} onChange={event=>{setScope(event.target.value);setRange(null);}}>
     <option value="month">Monthly</option><option value="year">Yearly</option><option value="all">All Time</option>{scope==='range'&&<option value="range">Selected dates</option>}
    </select></label>
  </form>
  {report?.dateRange&&<p className="text-sm text-slate-700">Activity dates {report.dateRange.from} through {report.dateRange.to} (IST). Invoices and linked receipts use {report.label}. Outstanding receivables reflect current balances. Operating profit uses recorded costs.</p>}
  {report?.entries&&report.daily&&<DailySalary report={report} key={report.snapshot}/>}
  <section aria-label="Finance overview">
    <MetricCards items={metrics}/>
    {report&&<section className="mt-3 rounded-xl bg-white p-4 text-sm">
      <h3 className="font-bold">Operating margin {summary.marginPercent==null?'N/A':summary.marginPercent+'%'}</h3>
      {!!summary.estimatedPaise&&<p>Includes provisional costs of {money(summary.estimatedPaise)}</p>}
      <h3 className="mt-3 font-bold">Tiffin economics · {summary.totalQty} recorded meals</h3>
      <dl className="mt-2 grid gap-2 sm:grid-cols-3">
       {[['Earned revenue','tiffinRevenuePaise'],['Assigned costs','tiffinCostPaise'],['Profit','tiffinProfitPaise'],['Revenue per meal','averageRevenuePaise'],['Cost per meal','averageCostPaise'],['Profit per meal','averageProfitPaise']].map(([label,key])=><div key={key}><dt>{label}</dt><dd className="font-semibold">{summary[key]==null?'N/A':money(summary[key])}</dd></div>)}
      </dl>
      <p>Tiffin margin {summary.tiffinMarginPercent==null?'N/A':summary.tiffinMarginPercent+'%'}. PG excluded. Unit figures require complete quantities and prices.</p>
      {!!summary.unallocatedPaise&&<p className="text-amber-800">Unallocated costs {money(summary.unallocatedPaise)}. Cost and profit per meal need confirmed attribution.</p>}
    </section>}
  </section>
  {report&&<ExpenseEvidence report={report} money={money} reload={load}/>}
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
  {(summary.walkInMissingMeals>0||report?.missingExpensePaymentEvidence>0)&&<section aria-label="Financial data warnings" className="grid gap-2" aria-live="polite">
   <EvidenceWarning count={summary.walkInMissingMeals} label={summary.walkInMissingMeals===1?'Walk-in order with unverified meal quantity':'Walk-in orders with unverified meal quantities'}
    description="Earnings include these orders. Recorded meal totals exclude the unknown quantities."
    records={report.walkInMealEvidenceGaps} getKey={row=>row.id} renderRecord={row=>`${row.id} · ${dayLabel(row.date)}`}/>
   <EvidenceWarning count={report.missingExpensePaymentEvidence} label={report.missingExpensePaymentEvidence===1?'operating expense with an unverified payment date':'operating expenses with unverified payment dates'}
    description="Verified cash outflow excludes these expenses and may be incomplete."
    records={report.expensePaymentEvidenceGaps} getKey={row=>row._id} renderRecord={row=>`${row.title||row.categoryName} · ${row.expensePeriod||(row.date?dayLabel(row.date):'Date unavailable')} · ${row._id}`}/>
  </section>}
  {!!(report?.daily?.length||report?.monthlyAdjustments?.length||report?.pgCharges?.length)&&<DailyFinanceBreakdown key={report.dateRange.from+'-'+report.dateRange.to} daily={report.daily} entries={report.entries} monthlyAdjustments={report.monthlyAdjustments} pgCharges={report.pgCharges} today={getBusinessDate()} summary={summary} money={money} dayLabel={dayLabel}/>}
  <FinanceDetail report={report} catalog={catalog} filters={expenseFilters} onFilters={setExpenseFilters}/>
  <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="border-b p-5"><h2 className="text-lg font-bold text-slate-900">Billing cycle overview</h2><p className="mt-1 text-sm text-slate-500">Receipt totals follow the linked invoice, including payments received later. Expenses use their actual date.</p></header><div className="overflow-x-auto"><table className="w-full min-w-[650px] text-left text-sm"><thead className="bg-slate-50 text-slate-600"><tr>{['Bill cycle','Invoice income','Received against bills','Expenses','Net earnings'].map(label=><th key={label} className="px-5 py-3 font-semibold">{label}</th>)}</tr></thead><tbody>{(report?.cycles||[]).map(row=><tr key={row.cycle} className="border-t"><td className="px-5 py-4 font-medium">{month} · Cycle {row.cycle}</td><td className="px-5 py-4 text-blue-700">{money(row.incomePaise)}</td><td className="px-5 py-4">{money(row.collectionPaise)}</td><td className="px-5 py-4 text-orange-700">{money(row.expensePaise)}</td><td className="px-5 py-4 font-semibold text-emerald-700">{money(row.netPaise)}</td></tr>)}</tbody></table></div></section>
  <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="border-b p-5"><h2 className="text-lg font-bold text-slate-900">Bills & payment dates</h2><p className="mt-1 text-sm text-slate-500">Open a bill to see exactly when its money was received. Walk-in earnings use service date; customer invoices use generation date.</p></header>{(report?.basisWarnings||[]).map(warning=><p key={warning} className="mx-5 my-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{warning}</p>)}<div className="divide-y">{(report?.invoices||[]).map((bill,index)=><details key={bill.billId||index} className="p-5"><summary className="cursor-pointer font-medium text-slate-800">{report.customers?.[bill.customer]?.name||'Customer'} · {bill.invoice} · Cycle {bill.cycle}<span className="mt-2 block text-sm font-normal text-slate-500">{bill.serviceDate?'Served '+new Date(bill.serviceDate+'T00:00:00+05:30').toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'}):'Generated '+(bill.generatedAt?new Date(bill.generatedAt).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'}):'Date unavailable')} · Earned income {money(Number(bill.grossAmount)*100)} · Received {money(bill.receivedPaise)}{bill.carryPaise>0?' · Prior balance carried '+money(bill.carryPaise):''}</span></summary><ul className="mt-3 space-y-2 rounded-xl bg-slate-50 p-4 text-sm">{(report.receipts||[]).filter(receipt=>receipt.billId===bill.billId).map(receipt=><li key={receipt.id}>{money(Number(receipt.amount)*100)} · Received {new Date(receipt.receivedAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})} · {receipt.reference||'No reference'}</li>)}{!(report.receipts||[]).some(receipt=>receipt.billId===bill.billId)&&<li className="text-slate-500">No direct receipt recorded for this bill.</li>}</ul></details>)}{!report?.invoices?.length&&<p className="p-6 text-sm text-slate-500">No invoices for this bill period.</p>}</div></section>
  <section className="min-w-0 rounded-2xl border border-slate-200 bg-white shadow-sm">
   <header className="flex flex-wrap items-center justify-between gap-3 border-b p-4 sm:p-5">
    <div>
     <h2 className="text-lg font-bold text-slate-900">All Expenses</h2>
     <p className="mt-1 text-sm text-slate-500">Corrections and cancellations preserve the original history.</p>
    </div>
    <input aria-label="Search expense entries" type="search" value={search} onChange={event=>setSearch(event.target.value)}
     placeholder="Search expenses" className="min-h-11 w-full min-w-0 rounded-xl border border-slate-300 px-3 text-sm sm:w-64"/>
   </header>
   <div className="divide-y divide-slate-100">
    {entries.map(row=>{
     const classification=expenseClassification(row,catalog);
     const cancelled=row.status==='cancelled';
     const payroll=row.source==='payroll';
     const category=row.categoryName||categories[row.category]||row.category;
     return <article key={row._id} className={'p-4 sm:p-5 '+(cancelled?'bg-slate-50':'')}>
      <div className="grid items-start gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
       <div className="min-w-0 wrap-anywhere">
        <div className="flex flex-wrap items-center gap-2">
         <h3 className="font-semibold text-slate-900">{row.title||row.subcategoryName||category}</h3>
         {category&&<span className="rounded-full bg-blue-50 px-2 py-1 text-xs font-semibold text-blue-700">{category}</span>}
         {cancelled&&<span className="rounded-full bg-slate-200 px-2 py-1 text-xs text-slate-700">Cancelled</span>}
        </div>
        <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600">
         {classification&&<span>{classification}</span>}
         {row.date&&<span>Expense date <time dateTime={row.date}>{dayLabel(row.date)}</time></span>}
         {row.source==='gateway'?<span>Provider fee</span>:row.supplierPayments?.some(p=>!p.reversedAt)?<span>See supplier balances</span>:payroll?<span>Payroll</span>:row.paymentDate?<span>Paid <time dateTime={row.paymentDate}>{dayLabel(row.paymentDate)}</time></span>:<span>{row.paymentStatus==='unpaid'?'Unpaid':'Payment unverified'}</span>}
         {row.allocationFrom&&<span>{row.provisional?'Provisional estimate':'Daily allocation'} · {row.allocationFrom} to {row.allocationTo} · Source {money(row.sourceAmountPaise)}</span>}
         {row.expensePeriod&&<span>Period {row.expensePeriod}</span>}
         {row.quantity&&<span>{row.quantity} {row.unit}</span>}
        </div>
        {row.note&&<p className="mt-2 text-sm text-slate-600">{row.note}</p>}
       </div>
       <div className="flex flex-wrap items-center gap-2 sm:justify-end">
        <strong className={'mr-2 text-lg tabular-nums '+(cancelled?'text-slate-500 line-through':'text-slate-900')}>{money(row.amountPaise)}</strong>
        {!cancelled&&row.source==='manual'&&!row.supplierPayments?.some(p=>!p.reversedAt)&&<>
         <button type="button" aria-label={'Correct '+row.title} onClick={()=>setSelected({mode:'edit',entry:row})} className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border px-3 text-sm font-semibold text-blue-700"><Pencil size={15} aria-hidden="true"/>Edit</button>
         <button type="button" aria-label={'Cancel '+row.title} onClick={()=>setSelected({mode:'cancel',entry:row})} className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border px-3 text-sm font-semibold text-red-700"><X size={15} aria-hidden="true"/>Cancel</button>
        </>}
       </div>
      </div>
      {payroll?<p className="mt-3 text-sm text-slate-600">Automatic · Employee Payroll · <a className="underline" href={'/employees?employee='+row.payroll.employee}>{row.title}</a> · Cycle {row.payroll.periodStart} through {row.payroll.periodEnd}
       {row.payroll.states ? <> · {Object.entries(row.payroll.states).map(([shift,status])=>shift+' '+status).join(' / ')} · Gross {money(row.payroll.grossPaise)} · Absence deduction {money(row.payroll.absencePaise)}{!row.payroll.deductAbsence?' · Absence deduction disabled':''}</> : <> · Cycle adjustment including salary floor · Allowance {money(row.payroll.allowancePaise)} · Deduction {money(row.payroll.deductionPaise)}</>}</p>
       :<details className="mt-3 text-sm text-slate-600">
        <summary className="cursor-pointer py-1 font-medium">Entry history ({row.history?.length||0})</summary>
        {!!row.history?.length&&<ul className="mt-2 space-y-1 wrap-anywhere">{row.history.map((event,index)=><li key={index}>{event.action} · {new Date(event.at).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})}{event.reason?' · '+event.reason:''}</li>)}</ul>}
       </details>}
      {row.source==='manual'&&<ExpenseReceipt row={row} reload={load}/>}
     </article>;
    })}
    {!entries.length&&<div className="p-8 text-center"><ReceiptText className="mx-auto mb-3 text-blue-400" size={32}/><h3 className="font-semibold text-slate-800">No matching expense entries</h3></div>}
   </div>
  </section>
  {selected&&<ExpenseDialog entry={selected.entry} mode={selected.mode} month={month} categories={categories} catalog={catalog} onClose={()=>setSelected(null)} onSaved={saved}/>}
 </main>;
}

function FinanceDetail({report,catalog,filters,onFilters}){
 const items=catalog?.items || [];
 const groups=report?.categoryBreakdown || [];
 const maximum=Math.max(1,...groups.map(row=>row.amountPaise));
 const selection=(key,value)=>onFilters(previous=>({...previous,[key]:value,...(key==='category'?{subcategory:''}:{})}));
 const paymentRows=(report?.actualReceipts || []).slice().sort((a,b)=>b.receivedAt.localeCompare(a.receivedAt));
 return <>
  <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4">
   <h2 className="text-lg font-bold">Category-wise Expenses</h2>
   <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
    <label className="text-sm font-semibold">Category<select value={filters.category||''} onChange={event=>selection('category',event.target.value)} className={field}><option value="">All Categories</option>{items.filter(item=>item.parent===null).map(item=><option key={item.id} value={item.id}>{item.id==='vegetables'?'All Vegetables':item.name}</option>)}</select></label>
    <label className="text-sm font-semibold">Subcategory<select value={filters.subcategory||''} onChange={event=>selection('subcategory',event.target.value)} className={field}><option value="">All Subcategories</option>{items.filter(item=>item.parent&&item.parent===filters.category).map(item=><option key={item.id} value={item.id}>{item.name}</option>)}</select></label>
    <label className="text-sm font-semibold">Source<select value={filters.source||''} onChange={event=>selection('source',event.target.value)} className={field}><option value="">All sources</option><option value="manual">Manual Expense</option><option value="gateway">Gateway fees</option><option value="payroll">Automatic Payroll Expense</option></select></label>
    <label className="text-sm font-semibold">Payment method<select value={filters.paymentMethod||''} onChange={event=>selection('paymentMethod',event.target.value)} className={field}><option value="">All methods</option>{['Cash','UPI','Bank','Bank transfer'].map(method=><option key={method}>{method}</option>)}</select></label>
    <label className="text-sm font-semibold">Entry status<select value={filters.status||''} onChange={event=>selection('status',event.target.value)} className={field}><option value="">All statuses</option><option value="active">Active</option><option value="cancelled">Cancelled</option></select></label>
   </div>
   {groups.length?<ul className="grid gap-4 md:grid-cols-2">{groups.map(row=><li key={row.category+'/'+row.subcategory} className="min-w-0 text-sm">
    <div className="flex flex-wrap items-baseline justify-between gap-x-2"><span>{row.categoryName}{row.subcategoryName&&' · '+row.subcategoryName}</span><strong>{money(row.amountPaise)}</strong></div>
    <div aria-hidden="true" className="my-1 h-2 rounded-full bg-slate-100"><div className="h-full rounded-full bg-blue-700" style={{width:row.amountPaise/maximum*100+'%'}}/></div>
    <p className="text-xs text-slate-600">{row.count} {row.count===1?'entry':'entries'}{Object.entries(row.quantities).map(([unit,value])=>' · '+Number(value/1000).toLocaleString('en-IN')+' '+unit).join('')}</p>
   </li>)}</ul>:<p className="text-sm text-slate-600">No operating expenses match these filters.</p>}
  </section>
  <details className="rounded-2xl border border-slate-200 bg-white p-4">
   <summary className="cursor-pointer text-lg font-bold">Payments Received</summary>
   <div className="mt-3 overflow-x-auto" tabIndex={0} role="region" aria-label="Payments received table">
    <table className="w-full min-w-[760px] text-left text-sm">
     <thead><tr>{['Date received','Source / customer','Original bill','Bill period','Method / reference','Amount'].map(label=><th key={label} scope="col" className="p-2">{label}</th>)}</tr></thead>
     <tbody>{paymentRows.map(row=><tr key={row.kind+'-'+row.id} className="border-t">
      <td className="p-2">{new Date(row.receivedAt).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'})}</td>
      <td className="p-2">{({'pg-payment':'PG','walk-in-payment':'Walk-in','employee-advance-repayment':'Employee advance repayment'})[row.kind]??'Regular'} · {row.customerName || report.customers?.[row.customer]?.name || row.customer || 'Unidentified'}</td>
      <td className="p-2">{row.invoice || 'Unallocated'}</td>
      <td className="p-2">{row.year&&row.month?row.year+'-'+String(row.month).padStart(2,'0'):'Unavailable'}{row.cycle?' · Cycle '+row.cycle:''}</td>
      <td className="p-2">{[row.method,row.reference].filter(Boolean).join(' · ') || 'Unavailable'}</td>
      <td className="p-2">{money(row.amountPaise)}</td>
     </tr>)}</tbody>
    </table>
   </div>
   {!paymentRows.length&&<p className="p-2 text-sm text-slate-600">No verified receipts for these dates.</p>}
  </details>
  {!!report?.salaryPayments?.length&&<details className="rounded-2xl border border-slate-200 bg-white p-4">
   <summary className="cursor-pointer text-lg font-bold">Payroll cash outflows by payment date</summary>
   <ul className="mt-3 divide-y">{report.salaryPayments.map(row=><li className="py-2 text-sm" key={row.id}>{row.date} · {row.name || 'Worker'} · {row.kind==='advance'?'Salary advance':row.month+' payroll'} · {money(row.amountPaise)}{row.reference?' · '+row.reference:''}{row.advanceRecoveredPaise?' · Advance recovered '+money(row.advanceRecoveredPaise):''}</li>)}</ul>
  </details>}
 </>;
}

const blankCategory={id:null,name:'',parent:null,order:100,active:true};
function CategoryManager({catalog,onSaved,onReload}){
 const [search,setSearch]=useState(''),[draft,setDraft]=useState(null),[busy,setBusy]=useState(false),[error,setError]=useState('');
 const items=catalog.items;
 const names=Object.fromEntries(items.map(item=>[item.id,item.name]));
 const visible=items.filter(item=>[item.name,names[item.parent]].some(name=>name?.toLowerCase().includes(search.trim().toLowerCase())));
 const edit=item=>{setDraft(item?{...item,revision:catalog.revision}:null);setError('');};
 const submit=async event=>{
  event.preventDefault();
  if(busy)return;
  setBusy(true);setError('');
  try{
   const {data}=await saveExpenseCategory(draft);
   onSaved(data);setDraft(null);
  }catch(failure){
   setError(failure.response?.data?.message || 'Unable to save category.');
   if(failure.response?.status===409)await onReload();
  }finally{setBusy(false);}
 };
 return <section aria-label="Manage Expense Categories" className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4">
  <div className="flex flex-wrap items-center justify-between gap-3">
   <input type="search" aria-label="Search categories" placeholder="Search categories" value={search} onChange={event=>setSearch(event.target.value)} className="max-w-full rounded-xl border px-3 py-2"/>
   <button type="button" disabled={busy} onClick={()=>edit(blankCategory)} className="rounded-xl bg-blue-700 px-4 py-2 font-semibold text-white">Add category or subcategory</button>
  </div>
  {draft&&<form aria-label="Category editor" onSubmit={submit} className="grid items-start gap-3 rounded-xl bg-slate-50 p-3 md:grid-cols-2">
   <label className="min-w-0 text-sm font-semibold">Display name<input className={field+' block min-h-11 min-w-0'} maxLength={120} required value={draft.name} onChange={event=>setDraft({...draft,name:event.target.value})}/></label>
   <label className="min-w-0 text-sm font-semibold">Parent category<select aria-label="Parent category" className={field+' block min-h-11 min-w-0'} disabled={!!draft.id} value={draft.parent || ''} onChange={event=>setDraft({...draft,parent:event.target.value || null})}>
    <option value="">Main category</option>{items.filter(item=>item.parent===null&&item.id!=='payroll').map(item=><option key={item.id} value={item.id}>{item.name}</option>)}
   </select></label>
   <label className="min-w-0 text-sm font-semibold">Display order<input type="number" className={field+' block min-h-11 min-w-0'} required min="0" max="10000" value={draft.order} onChange={event=>setDraft({...draft,order:event.target.value===''?'':Number(event.target.value)})}/></label>
   <label className="flex min-h-11 items-center gap-2 self-end text-sm font-semibold"><input type="checkbox" checked={draft.active} onChange={event=>setDraft({...draft,active:event.target.checked})}/>Active</label>
   {error&&<p role="alert" className="text-sm text-red-700 md:col-span-2">{error}</p>}
   <div className="flex flex-wrap gap-2 md:col-span-2"><button type="submit" disabled={busy} className="min-h-11 rounded-lg bg-blue-700 px-3 py-2 text-white">{busy?'Saving…':'Save category'}</button><button type="button" disabled={busy} onClick={()=>edit(null)} className="min-h-11 rounded-lg border px-3 py-2">Close editor</button></div>
  </form>}
  <ul className="max-h-72 divide-y overflow-y-auto">
   {visible.map(item=><li key={item.id} className="flex items-center justify-between gap-2 py-2 text-sm">
    <span className="min-w-0 wrap-anywhere">{item.parent&&<span className="text-slate-600">{names[item.parent]} / </span>}{item.name} <span className="text-slate-600">· {item.active?'Active':'Inactive'}</span></span>
    {item.id!=='payroll'&&item.parent!=='payroll'&&<button type="button" disabled={busy} onClick={()=>edit(item)} aria-label={'Edit '+item.name} className="min-h-11 shrink-0 rounded-lg border px-3 py-1">Edit</button>}
   </li>)}
  </ul>
 </section>;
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
