import {financeCsv} from './financeExport.js';

const reached={sent:['accepted','sent','delivered','read'],delivered:['delivered','read'],read:['read'],failed:['failed']};
/** Counts by delivery status. A message without a Meta status is never counted as sent, delivered or failed. */
export function usageTotals(rows){
 const count=test=>rows.reduce((sum,row)=>sum+(test(row)?row.count:0),0);
 const totals={count:count(()=>true),pending:count(row=>!row.verified&&row.billing!=='free')};
 for(const [name,list] of Object.entries(reached))totals[name]=count(row=>list.includes(row.status));
 totals.unknown=totals.count-totals.sent-totals.failed;
 const known=totals.sent+totals.failed;
 totals.rate=known?Math.round(totals.delivered/known*1000)/10:null;
 return totals;
}
export function usageGroups(rows,key){
 const groups=new Map();
 for(const row of rows)groups.set(row[key],[...(groups.get(row[key])||[]),row]);
 return [...groups].map(([name,list])=>({name,...usageTotals(list)})).sort((a,b)=>b.count-a.count||String(a.name).localeCompare(String(b.name)));
}
export const usageSheet=rows=>[['Date (IST)','Template','Meta category','Delivery status','Billing type reported by Meta','On verified statement','Messages'],
 ...rows.map(row=>[row.date,row.template,row.category,row.status||'unknown',row.billing||'Pending verification',row.verified?'Yes':'No',row.count])];
export function downloadUsageCsv(rows,range){
 const url=URL.createObjectURL(new Blob([financeCsv({'WhatsApp usage':usageSheet(rows)})],{type:'text/csv;charset=utf-8'}));
 const link=document.createElement('a');
 link.href=url;link.download='OM-Tiffin-WhatsApp-Usage-'+range.from+'-to-'+range.to+'.csv';
 document.body.appendChild(link);link.click();link.remove();URL.revokeObjectURL(url);
}
/** Exact paise from typed rupees, or null. */
export function toPaise(text){
 const match=/^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(String(text).trim());
 return match?Number(match[1])*100+Number((match[2]||'').padEnd(2,'0')):null;
}
