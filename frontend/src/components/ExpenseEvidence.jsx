import {useState} from 'react';
import api from '../services/api';

const field='max-w-full rounded-lg border p-2';
const action='rounded-lg bg-blue-700 px-3 py-2 font-semibold text-white disabled:opacity-50';
export default function ExpenseEvidence({report,money,reload}){
  const [busy,setBusy]=useState(false),[notice,setNotice]=useState('');
  const value=n=>n==null?'Unavailable':money(n);
  async function record(event,path,body){
    event.preventDefault();
    if(busy)return;
    const form=event.currentTarget;
    const payload={...Object.fromEntries(new FormData(form)),...body};
    setBusy(true);setNotice('');
    try{
      if(path)await api.post('/expenses/'+path+'/supplier-payments',{...payload,requestId:crypto.randomUUID()});
      else await api.put('/expense-budgets',payload);
      form.reset();
      setNotice('Saved.');await reload();
    }catch(error){setNotice(error.response?.data?.message||'Could not verify save. Refresh before retrying.');}
    finally{setBusy(false);}
  }
  return <section className="space-y-4 rounded-xl border bg-white p-4 text-sm">
    <p role="status">{notice}</p>
    <details>
      <summary className="cursor-pointer text-base font-bold">Monthly category budgets</summary>
      {!report.budgets?.length&&<p>Select one full month, both cycles and all categories and sources to compare spending.</p>}
      {report.budgets?.map(b=><div key={b.category} className="flex flex-wrap items-center justify-between gap-2 border-b py-3">
        <div><strong>{b.name} · {b.month}</strong>
          <p>Spent {money(b.actualPaise)} · Includes estimates {money(b.estimatePaise)} · Share {b.share==null?'N/A':b.share+'%'}</p>
          <p>{b.budgetPaise==null?'Budget not set':money(b.budgetPaise)+' planned · '+(b.utilization==null?'N/A':b.utilization+'%')+' used · '+money(Math.abs(b.remainingPaise))+(b.remainingPaise<0?' over budget':' remaining')}</p>
        </div>
        {b.active&&<form className="flex flex-wrap gap-2" onSubmit={e=>record(e,null,{category:b.category,month:b.month,revision:b.revision})}>
          <input aria-label={b.name+' monthly budget in rupees'} type="number" step=".01" min="0" name="amount" placeholder="Budget ₹" required className={field}/>
          <button className={action} disabled={busy}>Save budget</button>
        </form>}
      </div>)}
    </details>
    <details>
      <summary className="cursor-pointer text-base font-bold">Supplier balances for selected bills ({report.suppliers?.length||0})</summary>
      <p>Current balances include all linked payments. Recording an existing payment does not transfer funds.</p>
      {report.suppliers?.map(r=><div key={r.id} className="space-y-2 border-b py-3">
        <strong>{r.name} · {r.date} · {r.reference||r.id}</strong>
        <p>Bill {money(r.amountPaise)} · Paid {value(r.paidPaise)} · Outstanding {value(r.outstandingPaise)}</p>
        {r.payments.map(p=><div key={p.id}>
          {p.date} · {p.method} · {money(p.amountPaise)} · {p.reference}
          {p.reversedAt?' · Reversed':<details><summary>Correct payment record</summary>
            <form onSubmit={e=>record(e,r.id,{revision:r.revision,reverse:p.id})}>
              <input required minLength={5} className={field} placeholder="Correction reason" name="reason"/>
              <button className={action} disabled={busy}>Reverse record</button>
            </form>
          </details>}
        </div>)}
        {r.outstandingPaise>0&&<form className="flex flex-wrap gap-2" onSubmit={e=>record(e,r.id,{revision:r.revision})}>
          <input aria-label="Payment date" className={field} type="date" name="date" min={r.date} required/>
          <input aria-label="Paid rupees" className={field} type="number" name="amount" placeholder="Amount ₹" min=".01" step=".01" max={r.outstandingPaise/100} required/>
          <select aria-label="Payment method" name="method" className={field} required><option value="">Method</option><option>Cash</option><option>UPI</option><option>Bank</option></select>
          <input className={field} placeholder="Payment reference" name="reference" required/>
          <button className={action} disabled={busy}>Record payment</button>
        </form>}
      </div>)}
    </details>
    <details>
      <summary className="cursor-pointer text-base font-bold">Razorpay deductions ({report.gatewayCosts?.length||0})</summary>
      <p>Gross fees include reported tax. No input tax credit assumed. Settlement transfers are separate from receipts.</p>
      {report.gatewayCosts?.map(r=><p key={r.payment} className="border-b py-2">{r.date} · {r.payment} · Gross {value(r.grossPaise)} · Base {value(r.basePaise)} · GST {value(r.gstPaise)} · Fee {value(r.feePaise)} · Settled {value(r.netPaise)} · {r.utr||r.settlement||'Pending reconciliation'}</p>)}
    </details>
  </section>;
}
