import {useState} from 'react';
import MetaStatementForm from './MetaStatementForm';
import {MetaPayments,TemplateCosts} from './MetaCosts';
import {microMoney,downloadUsageCsv,usageGroups,usageTotals} from '../services/messagingUsage';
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
const pendingCharge='Actual charge unavailable / Pending verification';
const statuses={verified:'On verified statement',billable:'Billable, charge pending',free:'Free',pending:'Pending verification'};
const status=r=>r.verified?'verified':r.billing==='billable'?'billable':r.billing==='free'?'free':'pending';
const deliveries={read:'Read',delivered:'Delivered',sent:'Sent',accepted:'Sent',failed:'Failed',unknown:'Not reported'};
const delivery=r=>deliveries[r.status]||deliveries.unknown;
const columns=['Sr. No.','Date','Template name','Message category','Delivery status','Message count','Billing status'];
const empty={search:'',from:'',to:'',template:'',category:'',delivery:'',status:''};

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
  (!filters.status||status(r)===filters.status)&&(!filters.delivery||delivery(r)===filters.delivery)&&
  (!filters.from||r.date>=filters.from)&&(!filters.to||r.date<=filters.to)&&
  [r.template,label(r.template),known(r.category),delivery(r),statuses[status(r)],r.date,day(r.date)].join(' ').toLowerCase().includes(query));
 const pages=Math.max(1,Math.ceil(filtered.length/size));
 const page=Math.min(index,pages-1);
 const start=page*size;
 return <details className="wa-history">
  <summary>View Message History</summary>
  <p>Grouped by send date and template. Meta bills by statement, so no charge is shown per message.</p>
  <div className="wa-filters">
   <label>Search<input type="search" placeholder="Name, date or status" {...field('search')}/></label>
   <label>From<input type="date" min={range.from} max={range.to} {...field('from')}/></label>
   <label>To<input type="date" min={range.from} max={range.to} {...field('to')}/></label>
   <label>Template<select {...field('template')}><option value="">All templates</option>{templates.map(t=><option key={t} value={t}>{label(t)}</option>)}</select></label>
   <label>Category<select {...field('category')}><option value="">All categories</option>{categories.map(t=><option key={t} value={t}>{known(t)}</option>)}</select></label>
   <label>Delivery status<select {...field('delivery')}><option value="">All statuses</option>{[...new Set(Object.values(deliveries))].map(v=><option key={v}>{v}</option>)}</select></label>
   <label>Billing status<select {...field('status')}><option value="">All statuses</option>{Object.entries(statuses).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
   <button type="button" onClick={()=>{setFilters(empty);setIndex(0)}}>Clear Filters</button>
   <button type="button" disabled={!filtered.length} onClick={()=>downloadUsageCsv(filtered,range)}>Export CSV</button>
  </div>
  {filtered.length?<table aria-label="WhatsApp message history"><thead><tr>{columns.map(c=><th key={c} scope="col">{c}</th>)}</tr></thead>
   <tbody>{filtered.slice(start,start+size).map((r,i)=>{
    const state=status(r);
    const cells=[start+i+1,day(r.date),known(r.template)===missing?missing:
      <details><summary>{label(r.template)}</summary><code>{r.template}</code></details>,
      known(r.category),delivery(r),r.count??missing,
      <span className={'wa-badge '+state}>{statuses[state]}</span>];
    return <tr key={[r.date,r.template,r.category,state,delivery(r),i].join(':')}>{cells.map((v,j)=><td key={columns[j]} data-label={columns[j]}>{v}</td>)}</tr>
   })}</tbody></table>:<p role="status">{filters.to&&filters.from>filters.to?'Choose an end date on or after the start date.':'No messages match these filters.'}</p>}
  <div className="wa-pagination">
   <label>Rows <select value={size} onChange={e=>{setSize(Number(e.target.value));setIndex(0)}}>{[10,25,50].map(n=><option key={n}>{n}</option>)}</select></label>
   <span aria-live="polite">{filtered.length?start+1:0}–{Math.min(start+size,filtered.length)} of {filtered.length}</span>
   <button type="button" disabled={!page} onClick={()=>setIndex(page-1)}>Previous</button>
   <button type="button" disabled={page+1>=pages} onClick={()=>setIndex(page+1)}>Next</button>
  </div>
 </details>
}

function Breakdown({title,rows,first}){
 return rows.length>0&&<section className="wa-breakdown">
  <h3>{title}</h3>
  <div className="wa-scroll" role="region" aria-label={title} tabIndex={0}><table className="wa-compact"><thead><tr>{[first,'Messages','Delivered','Read','Failed','Not reported'].map((name,i)=><th key={name} scope="col" className={i?'wa-number':''}>{name}</th>)}</tr></thead>
   <tbody>{rows.map(r=><tr key={r.name}><th scope="row">{first==='Template'?label(r.name):known(r.name)}</th>{[r.count,r.delivered,r.read,r.failed,r.unknown].map((v,i)=><td key={i} className="wa-number">{v}</td>)}</tr>)}</tbody></table></div>
 </section>
}

export default function MessagingSummary({data,range,reload}){
 const invoices=data.lines.filter(r=>r.kind==='invoice');
 const totals=usageTotals(data.usage);
 const meta=data.meta||{volumes:[],days:0,of:0};
 const metaCount=(type,category)=>meta.volumes.filter(r=>r.billing===type&&(!category||r.category===category)).reduce((n,r)=>n+r.count,0);
 const metaReady=meta.days>0;
 const inr=meta.templates?.currency==='INR';
 const metaCost=type=>inr&&meta.costDays===meta.days?microMoney(meta.volumes.filter(r=>!type||r.category===type).reduce((n,r)=>n+(r.costMicro||0),0)):missing;
 const stats=[
  ['Total messages',totals.count,'tracked'],
  ['Sent',totals.sent,'tracked'],
  ['Delivered',totals.delivered,'tracked'],
  ['Read',totals.read,'tracked'],
  ['Failed',totals.failed,'tracked'],
  ['Delivery rate',totals.rate==null?null:totals.rate+'%','tracked'],
  ['Pending cost verification',totals.pending,'pending'],
  ['Verified Meta charges',data.lines.length?money(sum(data.lines,'paise')):pendingCharge,'expense']
 ];
 const bars=[['Read',totals.read],['Delivered, not read',totals.delivered-totals.read],['Sent, no delivery report',totals.sent-totals.delivered],['Failed',totals.failed],['Not reported',totals.unknown]];
 const periods=[...new Set(data.lines.map(period))];
 return <section aria-label="WhatsApp billing" className="wa-panel">
  <div className="wa-heading"><h2>WhatsApp / Meta Messaging Charges</h2><span>{period(range)} · IST</span></div>
  <dl className="wa-stats">{stats.map(([title,value,tone])=><div className={tone} key={title}>
   <dt>{title}</dt><dd className={value==null||value===pendingCharge?'wa-na':''}>{value??missing}</dd>
  </div>)}</dl>
  {totals.count>0&&<section className="wa-breakdown"><h3>Delivery status</h3>
   <ul className="wa-bars">{bars.map(([name,value])=><li key={name} title={name+': '+value+' of '+totals.count}><span>{name}</span><i aria-hidden="true"><b style={{width:value/totals.count*100+'%'}}/></i><strong>{value}</strong></li>)}</ul>
  </section>}
  <section className="wa-breakdown"><h3>Billing by category</h3>
   <div className="wa-scroll" role="region" aria-label="Billing by category" tabIndex={0}><table className="wa-compact"><thead><tr>{['Category','Billable (Meta count)','Free (Meta count)','Approx. cost (Meta)','Billable on statement','Verified charge'].map((name,i)=><th key={name} scope="col" className={i?'wa-number':''}>{name}</th>)}</tr></thead>
    <tbody>{categories.map(type=>{
     const rows=data.lines.filter(r=>r.category===type);
     if(type==='Unavailable'&&!rows.length)return null;
     const counted=metaReady&&type!=='Unavailable';
     return <tr key={type}><th scope="row">{type==='Unavailable'?'Undivided total':type==='Other'?'Service / Other':type}</th>
      <td className="wa-number">{counted?metaCount('billable',type):missing}</td><td className="wa-number">{counted?metaCount('free',type):missing}</td><td className="wa-number">{counted?metaCost(type):missing}</td>
      <td className="wa-number">{sum(invoices.filter(r=>r.category===type),'billable')??missing}</td><td className="wa-number">{rows.length?money(sum(rows,'paise')):'Pending'}</td></tr>
    })}</tbody></table></div>
   <p>{metaReady?'Meta counts cover '+meta.days+' of '+meta.of+' days in this report, for every number on the account.':'Meta counts are not available for this period yet.'} {metaReady&&inr?'Approximate usage cost '+metaCost()+'. ':''}Only a final Meta invoice can add a charge to expenses.</p>
  </section>
  <TemplateCosts meta={meta}/>
  <MetaPayments data={data}/>
  <Breakdown title="Tracked messages by template" first="Template" rows={usageGroups(data.usage,'template')}/>
  <Breakdown title="Tracked messages by Meta category" first="Category" rows={usageGroups(data.usage,'category')}/>
  <div className="wa-reconcile">
   <span className={'wa-badge '+(data.lines.length?'verified':'pending')}>{data.lines.length?'Verified statement':'Pending verification'}</span>
   <span>{periods.length?periods.join(', '):'No official statement in range. Unverified charges excluded.'}</span>
   {data.latest&&<span>Last reconciliation · {time(data.latest)}</span>}
   <span>Last Meta sync · {meta.successAt?time(meta.successAt):'Not yet completed'}</span>
  </div>
  {meta.error&&<p role="status">{meta.error}</p>}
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
  <MetaStatementForm reload={reload}/>
  <History key={range.from+range.to} rows={data.usage} range={range}/>
 </section>
}
