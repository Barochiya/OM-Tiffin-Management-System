import {useEffect,useState} from 'react'
import api from '../services/api'
import RecoveryPreview from './RecoveryPreview'

const money=n=>'INR '+(n/100).toFixed(2)
const path='/legal-recovery'
const empty={customer:'',ids:[],language:'gu',days:7}
const total=rows=>money(rows.reduce((sum,b)=>sum+b.balance,0))
const card='rounded-2xl border border-slate-200 bg-white p-4 shadow-sm space-y-3'
export default function LegalRecovery(){
  const [data,setData]=useState({customers:[],history:[]})
  const [search,setSearch]=useState('')
  const [filter,setFilter]=useState(0)
  const [form,setForm]=useState(empty)
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  const [preview,setPreview]=useState(null)
  const selected=data.customers.find(p=>p.id===form.customer)
  const update=patch=>setForm(f=>({...f,...patch}))
  const load=async()=>setData((await api.get(path)).data.data)
  useEffect(()=>{load().catch(()=>setError('Could not load outstanding bills.'))},[])
  async function save(action,draft=form){
    if(busy)return
    setBusy(true)
    setError('')
    try{
      const result=(await api.post(path,{action,id:draft._id||draft.id,revision:draft.revision,
        customer:draft.customer,ids:draft.ids,language:draft.language,days:draft.days})).data.data
      if(action==='verify'){window.print();return}
      setForm(empty)
      if(action==='draft')setPreview(result)
      await load()
    }catch(e){
      setPreview(null)
      setError(e.response?.data?.message||'Unable to check this draft. Refresh and try again.')
      await load().catch(()=>{})
    }finally{setBusy(false)}
  }
  const matches=data.customers.filter(p=>[p.name,p.id,p.phone].join(' ').toLowerCase().includes(search.trim().toLowerCase())&&
    (!filter||p.bills.some(b=>b.days!==null&&b.days>=filter)))
  return <main className="recovery mx-auto max-w-6xl space-y-5 p-3 text-slate-800 md:p-6">
    <h1 className="text-2xl font-bold">Legal Payment Recovery</h1>
    <p className="rounded-xl bg-amber-50 p-3 text-amber-950">Drafts only. Formal issue requires legal review. WhatsApp recovery delivery is disabled pending policy clearance.</p>
    {error&&<p role="alert" className="text-red-800">{error}</p>}
    <div className="grid gap-4 lg:grid-cols-2">
      <section className={card}>
        <h2 className="font-bold">Outstanding customers</h2>
        <input type="search" placeholder="Name, ID or phone" value={search} onChange={e=>setSearch(e.target.value)}/>
        <div className="flex flex-wrap gap-2">
          <select aria-label="Overdue days" value={[0,7,10,15,30].includes(filter)?filter:'custom'} onChange={e=>setFilter(e.target.value==='custom'?1:Number(e.target.value))}>
            <option value="0">All outstanding customers</option>
            {[7,10,15,30].map(n=><option key={n} value={n}>Overdue {n}+ days</option>)}<option value="custom">Custom days</option>
          </select>
          <input className="w-24" aria-label="Custom overdue days" type="number" min="0" value={filter} onChange={e=>setFilter(Math.max(0,Number(e.target.value)))}/>
        </div>
        <div className="max-h-96 space-y-2 overflow-auto">
          {matches.map(p=>{
            const oldest=p.bills.filter(b=>b.due).sort((a,b)=>a.due.localeCompare(b.due))[0]
            const previous=data.history.find(h=>h.customer===p.id)
            return <button key={p.id} className="block w-full text-left aria-pressed:ring-2" aria-pressed={p.id===form.customer} onClick={()=>setForm({...empty,customer:p.id})}>
              <strong>{p.name} · {total(p.bills)}</strong><br/><small>{p.id}<br/>
              {oldest?'Due '+oldest.due+' · '+oldest.days+' days overdue':'No verified due date'} · {previous?.status||'No notice'}</small>
            </button>
          })}
          {!matches.length&&<p>{data.today?'No matching outstanding bills.':'Loading…'}</p>}
        </div>
      </section>
      <section className={card}>
        <h2 className="font-bold">{form.id?'Edit draft':'Prepare notice'}</h2>
        {!selected?<p>Select a customer to review unpaid invoices.</p>:<>
          <p>{selected.name} · {selected.phone}<br/>{selected.address}</p>
          {selected.bills.map(b=><label className="block border-t pt-2" key={b.id}>
            <input type="checkbox" checked={form.ids.includes(b.id)} onChange={e=>update({ids:e.target.checked?[...form.ids,b.id]:form.ids.filter(id=>id!==b.id)})}/> {b.invoice} · {money(b.balance)}
            <small className="block">{b.period} · Due {b.due||'unverified'}<br/>Billed {money(b.total)} · Paid / credited {money(b.paid)}</small>
          </label>)}
          <div className="flex flex-wrap items-center gap-2">
            <select aria-label="Language" value={form.language} onChange={e=>update({language:e.target.value})}>
              <option value="gu">ગુજરાતી</option><option value="hi">हिन्दी</option><option value="en">English</option>
            </select>
            <label>Deadline in days <input type="number" className="w-24" min="1" list="days" value={form.days} onChange={e=>update({days:Number(e.target.value)})}/></label>
            <datalist id="days">{[3,7,10,15].map(n=><option key={n} value={n}/>)}</datalist>
          </div>
          <button disabled={busy||!form.ids.length||form.days<1} className="primary" onClick={()=>save('draft')}>Generate notice · {total(selected.bills.filter(b=>form.ids.includes(b.id)))}</button>
        </>}
      </section>
    </div>
    <section className={card}>
      <h2 className="font-bold">Notice history</h2>
      {!data.history.length&&<p>No notices yet.</p>}
      {data.history.map(d=><div key={d._id} className="space-y-2 border-t pt-3">
        <strong>{d.snapshot.name} · {money(d.amount)} · {d.status}</strong>
        <p>{d.language} · {d.date} · Deadline {d.deadline} · {d.resolved?'Resolved / Paid':'Payment unconfirmed'} · WhatsApp unsent</p>
        <small>Created by {d.createdBy} · Revision {d.revision}</small>
        {d.status==='Draft'&&<div className="flex flex-wrap gap-2">
          <button onClick={()=>setPreview(d)}>Preview</button>
          {!d.resolved&&<button onClick={()=>{setForm({id:d._id,revision:d.revision,customer:d.customer,ids:d.ids.filter(id=>data.customers.find(p=>p.id===d.customer)?.bills.some(b=>b.id===id)),days:d.days,language:d.language});window.scrollTo(0,0)}}>Edit draft</button>}
          <button disabled={busy} onClick={()=>save('cancel',d)}>Cancel draft</button>
          <button disabled>Approve and issue</button><button disabled>Send via WhatsApp</button>
        </div>}
      </div>)}
    </section>
    {preview&&<RecoveryPreview draft={preview} close={()=>setPreview(null)} print={()=>save('verify',preview)}/>}
  </main>
}
