import {useState} from 'react';
import './messaging-summary.css';

const categories=['Utility','Marketing','Authentication','Other','Unavailable'];
const missing='Not available';
const money=v=>Number.isInteger(v)?'₹'+(v/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2}):missing;
const sum=(rows,key)=>rows.length&&rows.every(r=>Number.isInteger(r[key]))?rows.reduce((n,r)=>n+r[key],0):null;
const time=s=>new Date(s).toLocaleString('en-IN',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric',hour:'numeric',minute:'2-digit',hour12:true}).replace(/am|pm/i,m=>m.toUpperCase())+' IST';
const day=s=>new Date(s+'T00:00:00+05:30').toLocaleDateString('en-GB',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric'});
const period=r=>r.from===r.to?day(r.from):day(r.from)+' – '+day(r.to);
const known=s=>s&&s!=='Unavailable'?s:missing;
const label=name=>known(name)===missing?missing:name.replace(/^om_tiffin_/i,'').replaceAll('_',' ').replace(/\b\w/g,c=>c.toUpperCase()).replace(/\bOtp\b/g,'OTP');
const statuses={verified:'Verified',pending:'Pending verification',free:'Free',unavailable:missing};
const status=r=>r.verified===true?(r.free===true?'free':'verified'):r.verified===false?'pending':'unavailable';
const columns=['Sr. No.','Date','Template name','Message category','Message count','Verified charges','Billing status'];
const empty={search:'',from:'',to:'',template:'',category:'',status:''};

function History({rows,range}){
 const [filters,setFilters]=useState(empty);
 const [size,setSize]=useState(10);
 const [index,setIndex]=useState(0);
 function field(key){
  return {value:filters[key],onChange:e=>{setIndex(0);setFilters({...filters,[key]:e.target.value})}};
 }
 const templates=[...new Set(rows.map(r=>r.template))].sort();
 const query=filters.search.trim().toLowerCase();
 const filtered=rows.filter(r=>
  (!filters.template||r.template===filters.template)&&
  (!filters.category||(r.category||'Unavailable')===filters.category)&&
  (!filters.status||status(r)===filters.status)&&
  (!filters.from||r.date>=filters.from)&&(!filters.to||r.date<=filters.to)&&
  [r.template,label(r.template),known(r.category),statuses[status(r)],r.date,day(r.date)].join(' ').toLowerCase().includes(query));
 const pages=Math.max(1,Math.ceil(filtered.length/size));
 const page=Math.min(index,pages-1);
 const start=page*size;
 return <details className="wa-history">
  <summary>View Message History</summary>
  <p>Grouped by dispatch or send date and template. Statement totals are never split across messages.</p>
  <div className="wa-filters">
   <label>Search<input type="search" placeholder="Name, date or status" {...field('search')}/></label>
   <label>From<input type="date" min={range.from} max={range.to} {...field('from')}/></label>
   <label>To<input type="date" min={range.from} max={range.to} {...field('to')}/></label>
   <label>Template<select {...field('template')}><option value="">All templates</option>{templates.map(t=><option key={t} value={t}>{label(t)}</option>)}</select></label>
   <label>Category<select {...field('category')}><option value="">All categories</option>{categories.map(t=><option key={t} value={t}>{known(t)}</option>)}</select></label>
   <label>Billing status<select {...field('status')}><option value="">All statuses</option>{Object.entries(statuses).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
   <button type="button" onClick={()=>{setFilters(empty);setIndex(0)}}>Clear Filters</button>
  </div>
  {filtered.length?<table aria-label="WhatsApp message history"><thead><tr>{columns.map(c=><th key={c} scope="col">{c}</th>)}</tr></thead>
   <tbody>{filtered.slice(start,start+size).map((r,i)=>{
    const state=status(r);
    const cells=[start+i+1,day(r.date),known(r.template)===missing?missing:
      <details><summary>{label(r.template)}</summary><code>{r.template}</code></details>,
      known(r.category),r.count??missing,r.verified?money(r.paise):missing,
      <span className={'wa-badge '+state}>{statuses[state]}</span>];
    return <tr key={[r.date,r.template,r.category,state,i].join(':')}>{cells.map((v,j)=><td key={columns[j]} data-label={columns[j]}>{v}</td>)}</tr>
   })}</tbody></table>:<p role="status">{filters.to&&filters.from>filters.to?'Choose an end date on or after the start date.':'No messages match these filters.'}</p>}
  <div className="wa-pagination">
   <label>Rows <select value={size} onChange={e=>{setSize(Number(e.target.value));setIndex(0)}}>{[10,25,50].map(n=><option key={n}>{n}</option>)}</select></label>
   <span aria-live="polite">{filtered.length?start+1:0}–{Math.min(start+size,filtered.length)} of {filtered.length}</span>
   <button type="button" disabled={!page} onClick={()=>setIndex(page-1)}>Previous</button>
   <button type="button" disabled={page+1>=pages} onClick={()=>setIndex(page+1)}>Next</button>
  </div>
 </details>
}

export default function MessagingSummary({data,range}){
 const invoices=data.lines.filter(r=>r.kind==='invoice');
 const pending=data.usage.filter(r=>!r.verified);
 const stats=[
  ['Tracked messages',sum(data.usage,'count'),'tracked'],
  ['Verified billable',sum(invoices,'billable'),'verified'],
  ['Verified free',sum(invoices,'free'),'free'],
  ['Pending verification',pending.length?sum(pending,'count'):data.usage.length?0:null,'pending'],
  ['Confirmed expense',money(sum(data.lines,'paise')),'expense']
 ];
 const periods=[...new Set(data.lines.map(period))];
 return <section aria-label="WhatsApp billing" className="wa-panel">
  <div className="wa-heading"><h2>WhatsApp / Meta Messaging Charges</h2><span>{period(range)} · IST</span></div>
  <dl className="wa-stats">{stats.map(([title,value,tone])=><div className={tone} key={title}>
   <dt>{title}</dt><dd className={value==null||value===missing?'wa-na':''}>{value??missing}</dd>
  </div>)}</dl>
  <dl className="wa-categories">{categories.map(type=>{
   const rows=data.lines.filter(r=>r.category===type);
   if(type==='Unavailable'&&!rows.length)return null;
   return <div key={type}><dt>{type==='Unavailable'?'Category unavailable':type}</dt><dd>{money(sum(rows,'paise'))}</dd></div>
  })}</dl>
  <div className="wa-reconcile">
   <span className={'wa-badge '+(data.lines.length?'verified':'pending')}>{data.lines.length?'Verified statement':'Pending verification'}</span>
   <span>{periods.length?periods.join(', '):'No official statement in range. Unverified charges excluded.'}</span>
   {data.latest&&<span>Last reconciliation · {time(data.latest)}</span>}
  </div>
  {data.partial&&<p>Select the complete billing period to include the wider statement.</p>}
  {(data.lines.length>0||data.cash?.length>0)&&<details>
   <summary>Statement and settlement details</summary>
   {data.lines.map((r,i)=><div className="wa-line" key={i}>
    <strong>{known(r.category)} · {r.kind} · {r.currency} {money(r.paise)}</strong>
    <div>{period(r)} · Issued {day(r.sourceDate)} · Verified {time(r.verifiedAt)}</div>
    <div>Tax ({r.taxTreatment}) {money(r.taxPaise)} · Fees {money(r.feePaise)} · Market {known(r.market)}</div>
   </div>)}
   {data.cash?.map((r,i)=><p key={i}>{day(r.date)} · Verified {r.kind} · {money(r.paise)} · Cash only</p>)}
  </details>}
  <History key={range.from+range.to} rows={data.usage} range={range}/>
 </section>
}
