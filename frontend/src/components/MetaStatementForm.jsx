import {useState} from 'react';
import {saveMetaStatement} from '../services/expenseService';
import {toPaise} from '../services/messagingUsage';

const lines=[['Utility','Utility'],['Marketing','Marketing'],['Authentication','Authentication'],['Other','Service / Other'],['Unavailable','Undivided total']];
const read=file=>new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(String(reader.result).split(',')[1]);reader.onerror=reject;reader.readAsDataURL(file)});

/** Copies the figures of one final Meta invoice, or its payment, with the original PDF. */
export default function MetaStatementForm({reload}){
 const [kind,setKind]=useState('bill');
 const [busy,setBusy]=useState(false);
 const [notice,setNotice]=useState(null);
 async function submit(event){
  event.preventDefault();
  if(busy)return;
  const form=event.currentTarget,values=Object.fromEntries(new FormData(form));
  const totalPaise=toPaise(values.total);
  const paid=kind==='bill';
  const body={kind,reference:values.reference.trim().toUpperCase()||null,sourceDate:values.sourceDate,currency:'INR',totalPaise,verifiedFinal:!!values.final,checkedForDuplicates:!!values.unique};
  if(paid)Object.assign(body,{transaction:values.transaction.trim(),subtotalPaise:values.subtotal?toPaise(values.subtotal):null,taxPaise:toPaise(values.igst)});
  else if(kind==='payment')body.against=values.against.trim().toUpperCase();
  else{
   const entered=lines.filter(([key])=>values[key]!=='');
   const amounts=entered.map(([key])=>{const line={category:key,paise:toPaise(values[key])};if(values[key+'Billable'])line.billable=Number(values[key+'Billable']);return line});
   if(!amounts.length||amounts.some(line=>line.paise===null)||amounts.reduce((sum,line)=>sum+line.paise,0)!==totalPaise){setNotice({bad:true,text:'The category amounts must add up to the invoice total.'});return}
   Object.assign(body,{from:values.from,to:values.to,market:'Unavailable',taxTreatment:values.taxTreatment,lines:amounts});
  }
  if(totalPaise===null){setNotice({bad:true,text:'Enter the total in rupees, for example 125.50.'});return}
  if(paid&&body.reference&&body.subtotalPaise+body.taxPaise!==totalPaise){setNotice({bad:true,text:'Subtotal and IGST must add up to the amount paid.'});return}
  setBusy(true);setNotice(null);
  try{
   body.content=await read(values.pdf);
   const result=await saveMetaStatement(body);
   form.reset();setNotice({text:result.message});await reload?.();
  }catch(error){setNotice({bad:true,text:error.response?.data?.message||'The statement could not be confirmed. Refresh the report before trying again.'})}
  finally{setBusy(false)}
 }
 return <details>
  <summary>Add a verified Meta statement</summary>
  <p>Copy the figures from the final invoice in Meta Billing. Do not use Insights figures or a running balance. A payment to Meta is recorded as cash only, never as a second expense. Use the first document type for the PDFs Meta sends after each payment.</p>
  <form onSubmit={submit}>
   <fieldset disabled={busy} className="wa-filters">
    <label>Document<select value={kind} onChange={event=>setKind(event.target.value)}><option value="bill">Paid tax invoice, no service period shown</option><option value="invoice">Final invoice with service period</option><option value="payment">Payment receipt</option></select></label>
    <label>{kind==='bill'?'Tax invoice ID (blank if none)':'Meta reference'}<input name="reference" required={kind!=='bill'} maxLength={90} pattern="[A-Za-z0-9][A-Za-z0-9_\-]{3,90}" title="Letters, numbers, hyphens and underscores"/></label>
    {kind==='bill'?<>
     <label>Transaction ID<input name="transaction" required pattern="\d{10,25}-\d{10,25}" title="Two numbers joined by a hyphen, as printed"/></label>
     <label>Subtotal (INR)<input name="subtotal" inputMode="decimal"/></label>
     <label>IGST (INR)<input name="igst" inputMode="decimal" required/></label></>:kind==='payment'?<label>For invoice reference<input name="against" required maxLength={90}/></label>:<>
     <label>Service from<input name="from" type="date" required/></label>
     <label>Service to<input name="to" type="date" required/></label></>}
    <label>{kind==='payment'?'Paid on':kind==='bill'?'Document date':'Invoice date'}<input name="sourceDate" type="date" required/></label>
    <label>{kind==='bill'?'Amount paid (INR)':'Total (INR)'}<input name="total" inputMode="decimal" required/></label>
    {kind==='invoice'&&<label>Tax<select name="taxTreatment"><option value="included">Included in total</option><option value="exempt">Exempt</option><option value="unavailable">Not stated</option></select></label>}
    {kind==='invoice'&&lines.map(([key,name])=><div className="wa-pair" key={key}><label>{name} (INR)<input name={key} inputMode="decimal"/></label><label>Billable messages<input name={key+'Billable'} type="number" min="0" step="1" aria-label={name+' billable messages'}/></label></div>)}
    <label>Original PDF<input name="pdf" type="file" accept="application/pdf" required/></label>
    <label className="wa-check"><input name="final" type="checkbox" required/>This is the final Meta document and the figures match it</label>
    <label className="wa-check"><input name="unique" type="checkbox" required/>This cost is not already in Daily Expenses</label>
    <button type="submit">{busy?'Saving...':'Save verified statement'}</button>
   </fieldset>
  </form>
  {notice&&<p role={notice.bad?'alert':'status'} className={notice.bad?'wa-error':''}>{notice.text}</p>}
 </details>
}
