import {useState} from 'react';
import {billStatus,microMoney,perDelivered,templateLabel} from '../services/messagingUsage';

const missing='Not available';
const money=p=>p==null?'Not shown':(p<0?'−₹':'₹')+(Math.abs(p)/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
const day=s=>new Date(s+'T00:00:00+05:30').toLocaleDateString('en-GB',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric'});
const all=(rows,key)=>rows.every(r=>r[key]!=null)?rows.reduce((n,r)=>n+r[key],0):null;

/** Meta's own approximate cost for each template. Never an expense. */
export function TemplateCosts({meta}){
 const [filters,setFilters]=useState({search:'',category:'',language:''});
 const data=meta.templates||{rows:[],days:0};
 const inr=data.currency==='INR';
 const cost=v=>inr?microMoney(v)??missing:missing;
 const field=key=>({value:filters[key],onChange:e=>setFilters({...filters,[key]:e.target.value})});
 const options=key=>[...new Set(data.rows.map(r=>r[key]).filter(Boolean))].sort();
 const query=filters.search.trim().toLowerCase();
 const rows=data.rows.filter(r=>(!filters.category||r.category===filters.category)&&(!filters.language||r.language===filters.language)&&
  [r.name,templateLabel(r.name),r.id].join(' ').toLowerCase().includes(query));
 const compare=meta.compare||{days:0};
 return <section className="wa-breakdown">
  <h3>Cost by template (approximate, from Meta)</h3>
  {data.error&&<p role="status">{data.error}</p>}
  {data.currency&&!inr&&<p role="status">The Meta account bills in {data.currency}. Rupee costs are not shown.</p>}
  {data.rows.length>0?<>
   <div className="wa-filters">
    <label>Search template<input type="search" placeholder="Name or ID" {...field('search')}/></label>
    <label>Category<select {...field('category')}><option value="">All categories</option>{options('category').map(v=><option key={v}>{v}</option>)}</select></label>
    <label>Language<select {...field('language')}><option value="">All languages</option>{options('language').map(v=><option key={v}>{v}</option>)}</select></label>
   </div>
   {rows.length?<div className="wa-scroll" role="region" aria-label="Cost by template" tabIndex={0}><table className="wa-compact wa-costs"><thead><tr>{['Template','Category','Language','Sent','Delivered','Read','Amount spent','Per delivered'].map((name,i)=><th key={name} scope="col" className={i>2?'wa-number':''}>{name}</th>)}</tr></thead>
    <tbody>{rows.map(r=><tr key={r.id+r.category}>
     <th scope="row"><details><summary>{templateLabel(r.name)}</summary><code>{r.name}<br/>ID {r.id}</code>{r.removed&&<div>No longer listed by Meta</div>}{r.currentCategory&&r.currentCategory!==r.category&&<div>Now {r.currentCategory}</div>}</details></th>
     <td>{r.category}</td><td>{r.language||missing}</td>
     {[r.sent,r.delivered,r.read].map((v,i)=><td key={i} className="wa-number">{v??missing}</td>)}
     <td className="wa-number">{cost(r.costMicro)}</td><td className="wa-number">{cost(perDelivered(r))}</td></tr>)}
    </tbody>
    <tfoot><tr><th scope="row" colSpan={3}>Total shown</th>{['sent','delivered','read'].map(k=><td key={k} className="wa-number">{all(rows,k)??missing}</td>)}<td className="wa-number">{cost(all(rows,'costMicro'))}</td><td className="wa-number"/></tr></tfoot>
   </table></div>:<p role="status">No templates match these filters.</p>}
  </>:<p>{data.days?'Meta reported no template messages in this period.':'Meta template figures are not available for this period yet.'}</p>}
  <p>Template figures cover {data.days} of {meta.of} days. Meta keeps them for 90 days and calls them approximate, so they are not added to expenses.</p>
  {compare.days>0&&inr&&<p>On the {compare.days} days with both reports: by category {microMoney(compare.categoryMicro)}, by template {microMoney(compare.templateMicro)}, difference {microMoney(Math.abs(compare.categoryMicro-compare.templateMicro))}. Meta rounds template costs by day, so a small difference is normal.</p>}
 </section>
}

/** Paid Meta documents. Cash is counted once. The expense waits for a confirmed service period. */
export function MetaPayments({data}){
 const bills=data.bills||[];
 if(!bills.length&&!data.balance)return null;
 return <section className="wa-breakdown">
  <h3>Meta invoices and payments</h3>
  {bills.length>0&&<><div className="wa-scroll" role="region" aria-label="Meta invoices and payments" tabIndex={0}><table className="wa-compact wa-costs"><thead><tr>{['Date','Invoice','Subtotal','IGST','Paid','Expense status'].map((name,i)=><th key={name} scope="col" className={i>1&&i<5?'wa-number':''}>{name}</th>)}</tr></thead>
   <tbody>{bills.map(r=><tr key={r.transaction+(r.against||'')}><td>{day(r.sourceDate)}</td>
    <th scope="row"><details><summary>{r.against?'Refund':r.reference||'No invoice ID'}</summary><code>Transaction {r.transaction}{r.against&&<><br/>For payment {r.against}</>}</code></details></th>
    <td className="wa-number">{money(r.subtotalPaise)}</td><td className="wa-number">{money(r.taxPaise)}</td><td className="wa-number">{money(r.totalPaise)}</td>
    <td><span className={'wa-badge '+(['period-pending','purpose-pending'].includes(r.status)?'pending':'verified')}>{billStatus[r.status]}</span></td></tr>)}</tbody>
   <tfoot><tr><th scope="row" colSpan={3}>{bills.some(r=>r.against)?'Net paid':'Total paid'}</th><td className="wa-number">{money(all(bills.filter(r=>!r.against),'taxPaise'))}</td><td className="wa-number">{money(all(bills,'totalPaise'))}</td><td/></tr></tfoot>
  </table></div>
  <p>Payments are included in actual cash outflow and completed refunds are taken off it. Failed payments are never counted. Pending amounts are not in operating expenses because Meta's invoice does not state the service period.</p></>}
  {data.balance&&<p>Outstanding Meta balance seen on {day(data.balance.asOf)}: {money(data.balance.paise)}. A balance is not an expense.</p>}
 </section>
}
