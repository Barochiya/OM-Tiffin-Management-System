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
/** Meta costs are stored as millionths of a rupee. Null stays null. */
export const microMoney=v=>v==null?null:'₹'+(v/1e6).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
export const perDelivered=r=>r.costMicro!=null&&r.delivered>0?r.costMicro/r.delivered:null;
export const templateLabel=name=>!name||name==='Unavailable'?'Not available':name.replace(/^om_tiffin_/i,'').replaceAll('_',' ').replace(/\b\w/g,c=>c.toUpperCase()).replace(/\bOtp\b/g,'OTP');
export const billStatus={'period-pending':'Service period pending','purpose-pending':'Purpose pending',allocated:'Included in expenses',refunded:'Refunded, no cost',refund:'Refund received'};
/** Meta's approximate figures and paid documents, each on its own sheet, away from expenses. */
export function metaCostSheets(messaging){
 const meta=messaging?.meta,templates=meta?.templates,bills=messaging?.bills,sheets={};
 const cost=v=>v==null||templates?.currency!=='INR'?'Unavailable':Math.round(v)/1e6;
 const amount=v=>v==null?'Not shown':v/100;
 if(templates?.rows.length)sheets['Meta template costs']=[['Template','Template ID','Category','Language','Sent','Delivered','Read','Approximate cost INR','Approximate cost per delivered INR'],
  ...templates.rows.map(r=>[r.name,r.id,r.category,r.language,r.sent??'Unavailable',r.delivered??'Unavailable',r.read??'Unavailable',cost(r.costMicro),cost(perDelivered(r))]),
  ['Days covered',templates.days+' of '+meta.of],['Approximate Meta figures. Not included in expenses.']];
 if(meta?.volumes.length)sheets['Meta category costs']=[['Category','Billing','Messages','Approximate cost INR'],...meta.volumes.map(r=>[r.category,r.billing,r.count,meta.costDays===meta.days?cost(r.costMicro):'Unavailable']),
  ['Days covered',meta.days+' of '+meta.of],['Approximate Meta figures. Not included in expenses.']];
 if(bills?.length)sheets['Meta payments']=[['Date','Invoice','Transaction','Subtotal INR','IGST INR','Paid INR','Expense status'],
  ...bills.map(r=>[r.sourceDate,r.against?'Refund of '+r.against:r.reference||'No invoice ID',r.transaction,amount(r.subtotalPaise),amount(r.taxPaise),amount(r.totalPaise),billStatus[r.status]])];
 return sheets;
}
/** Exact paise from typed rupees, or null. */
export function toPaise(text){
 const match=/^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(String(text).trim());
 return match?Number(match[1])*100+Number((match[2]||'').padEnd(2,'0')):null;
}
