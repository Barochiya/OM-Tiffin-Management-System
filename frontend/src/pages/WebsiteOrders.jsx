import {clock} from '../hooks/useBooking'
import WebsiteOffers from '../components/WebsiteOffers'
import '../styles/order-mobile.css';
import WebsiteDeliverySettings from '../components/WebsiteDeliverySettings';
import { useEffect, useRef, useState } from 'react';
import api from '../services/api';
const statuses=['Pending','Confirmed','Preparing','Out for Delivery','Delivered','Cancelled'];
function Assignment({order,onChange}){
 const [staff,setStaff]=useState(null),[error,setError]=useState('');
 async function load(){
  try{setStaff((await api.get('/website-orders/staff',{params:{date:order.serviceDate}})).data.data);setError('');}
  catch{setError('Could not load delivery staff.');}
 }
 async function assign(employee){
  try{const result=await api.put('/website-orders/'+order._id+'/assignment',{employee,previous:order.assigned||''});onChange(result.data.data);setError('');}
  catch{setError('Assignment failed. Refresh and check availability.');}
 }
 return <div className="my-3 grid gap-2">
  {staff?<label>Delivery employee <select value={order.assigned||''} onChange={e=>assign(e.target.value)} className="max-w-full rounded-lg border p-2"><option value="">Unassigned</option>{staff.map(e=><option value={e._id} key={e._id}>{e.name}</option>)}</select></label>:<button className="justify-self-start underline" onClick={load}>{order.assigned?'Review assignment':'Assign delivery'}</button>}
  {error&&<p role="alert">{error}</p>}
 </div>;
}
function RefundReview({order:o,onChange}){
 const [reason,setReason]=useState(''),[amount,setAmount]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
 const balance=o.capture.amount-(o.refundedPaise||0);
 const state=o.refundStatus||'None';
 async function review(action){
  if(busy||!reason.trim()||!window.confirm(action+' for order '+o._id+'? This records a decision only. No money will be sent.'))return;
  setBusy(true);setError('');
  try{
   const {data}=await api.post('/website-orders/'+o._id+'/review',{action,reason,amountPaise:Math.round(Number(amount)*100),revision:o.history.length});
   onChange(data.data);setReason('');setAmount('');
  }catch(e){setError(e.response?.data?.message||'Review failed. Refresh the order.');}
  finally{setBusy(false);}
 }
 const button=(action,title)=><button type="button" disabled={busy||!reason.trim()} className="rounded-lg border bg-white px-3 py-2 disabled:opacity-50" onClick={()=>review(action)}>{title}</button>;
 return <details className="my-3 rounded-xl border p-3">
  <summary className="cursor-pointer font-semibold">Cancellation and refunds &middot; {state} &middot; INR {((o.refundedPaise||0)/100).toFixed(2)} returned</summary>
  <p className="whitespace-pre-wrap">{o.policyText||'Review applicable policy before acting.'}</p>
  <p>Payment {o.capture.id} &middot; Remaining INR {(balance/100).toFixed(2)}. Approval does not transfer money. Refunds must be authorized separately in Razorpay.</p>
  {o.requestedPaise>0&&<p>Requested INR {(o.requestedPaise/100).toFixed(2)}</p>}
  {balance>0&&!o.ownerTest&&<div className="my-3 flex flex-wrap gap-2">
   <input aria-label="Decision reason" className="w-full rounded border p-2" value={reason} onChange={e=>setReason(e.target.value)} placeholder="Reason required"/>
   {['Confirmed','Out for Delivery','Payment Review'].includes(o.orderStatus)&&button('Cancel','Cancel fulfillment')}
   {state==='Requested'?<>{button('Approve','Approve request')}{button('Reject','Reject request')}</>:!['Approved','Pending'].includes(state)&&<>
    <input aria-label="Refund amount INR" className="min-w-0 rounded border p-2" type="number" min="0.01" step="0.01" max={balance/100} placeholder="Amount INR" value={amount} onChange={e=>setAmount(e.target.value)}/>
    {button('Request','Request refund')}</>}
  </div>}
  {error&&<p role="alert">{error}</p>}
 </details>;
}
const price=n=>'₹'+(n/100).toLocaleString('en-IN',{maximumFractionDigits:2})
const dateText=s=>s?new Date(s).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric'}):'—'
const timeText=s=>s?new Date(s).toLocaleString('en-IN',{timeZone:'Asia/Kolkata',dateStyle:'medium',timeStyle:'short'})+' IST':''
function Badge({label,value}){
 const tone=['Paid','Delivered'].includes(value)?'bg-emerald-100 text-emerald-900':['Confirmed','Out for Delivery'].includes(value)?'bg-blue-100 text-blue-900':['Cancelled','Refunded','Attempt failed'].includes(value)?'bg-rose-100 text-rose-900':'bg-amber-100 text-amber-950'
 return <span className={'rounded-md px-2 py-1 text-xs font-semibold '+tone}>{label} · {value||'Unknown'}</span>
}
const stages={confirmed:'Customer',admin:'Admin',out:'Dispatch',delivered:'Delivery'}
function OrderCard({order:o,photos,today,onChange,save,saving,receipt}){
 const q=o.quote||{},paid=o.paymentStatus==='Paid'&&!!o.capture?.id
 const prepaid=o.channel==='web-prepaid'
 const next=prepaid?({'Confirmed':'Out for Delivery','Out for Delivery':'Delivered'})[o.orderStatus]:null
 const allowed=next&&paid&&!o.ownerTest&&today===o.serviceDate&&!Object.keys(o.captureExceptions||{}).length&&!['Pending','Approved','Refunded'].includes(o.refundStatus)
 const location=o.gps&&Number.isFinite(o.gps.lat)&&Number.isFinite(o.gps.lng)
 const [legacy,setLegacy]=useState('')
 const notices=Object.entries(stages).filter(([k])=>o.notices?.[k])
 return <article className="om-web-order min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white text-sm text-slate-800 shadow-sm">
  <div className="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 bg-slate-50 px-3 py-2.5">
    <div><h3 className="text-base font-bold text-blue-950">{o.customerName}</h3><div className="font-mono text-xs text-slate-600">#{o._id}</div></div>
    <strong className="text-xl text-blue-950">{price(q.totalPaise??Math.round((o.totalAmount||0)*100))}</strong>
  </div>
  <div className="grid gap-3 p-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)]">
   <div className="space-y-1">
    <b className="text-blue-900">{dateText(o.serviceDate||o.orderDate)} · {q.meal||o.items?.[0]?.mealType}</b>
    {q.from&&q.by&&<p>{clock(q.from)} – {clock(q.by)} IST</p>}
    <p><b>{q.areaName}</b> {o.deliveryAddress}</p>
    {location&&<a className="inline-block py-1 font-semibold text-blue-800 underline" target="_blank" rel="noreferrer" href={'https://www.google.com/maps/search/?api=1&query='+o.gps.lat+','+o.gps.lng}>Delivery location ↗</a>}
   </div>
   <ul className="space-y-1.5">{o.items?.map((i,n)=>{
    const src=photos[i.id||i.menuItemId]
    return <li className="flex items-center gap-2" key={n}>
     {src&&<img loading="lazy" alt="" className="h-10 w-10 shrink-0 rounded-lg object-cover" src={src}/>}
     <span className="flex-1">{i.name}<small className="block text-slate-600">{i.quantity} × {i.unitPaise!=null?price(i.unitPaise):i.mealType}</small></span>
     {i.linePaise!=null&&<b>{price(i.linePaise)}</b>}
    </li>
   })}
    {q.feePaise!=null&&<li className="flex justify-between gap-2 text-xs text-slate-600"><span>Delivery</span><span>{price(q.feePaise)}</span></li>}
   </ul>
   <div className="space-y-2">
    <div className="flex flex-wrap gap-1"><Badge label="Payment" value={o.paymentStatus}/><Badge label="Order" value={o.orderStatus}/>{o.refundStatus&&<Badge label="Refund" value={o.refundStatus}/>}</div>
    {o.ownerTest&&<p className="font-semibold text-amber-800">Owner test · {paid?'Live payment retained':'Archived unpaid'}</p>}
    {notices.length>0&&<div className="text-xs"><b>WhatsApp</b><div className="mt-1 flex flex-wrap gap-1">{notices.map(([k,label])=><span className="rounded-md bg-slate-100 px-2 py-1" key={k}>{label} · {o.notices[k].status||'Unknown'}</span>)}</div></div>}
    {!!Object.keys(o.captureExceptions||{}).length&&<p role="alert">Payment review required</p>}
    <div className="flex flex-wrap gap-2">
     {!!o.capture?.id&&<button className="rounded-lg border px-3 py-2 font-semibold text-blue-800" onClick={()=>receipt(o._id)}>Download receipt</button>}
     {allowed&&<button className="rounded-lg bg-blue-800 px-3 py-2 font-semibold text-white" disabled={saving} onClick={()=>save(o,next)}>{saving?'Saving…':next==='Delivered'?'Mark as Delivered':next}</button>}
     {!prepaid&&!['Delivered','Cancelled'].includes(o.orderStatus)&&<>
      <select aria-label={'Status for '+o.customerName} value={legacy||o.orderStatus} onChange={e=>setLegacy(e.target.value)}>{statuses.map(v=><option key={v}>{v}</option>)}</select>
      <button disabled={!legacy||legacy===o.orderStatus||saving} onClick={()=>save(o,legacy)}>Update status</button>
     </>}
    </div>
   </div>
  </div>
  <details className="border-t px-3 py-2"><summary className="cursor-pointer font-semibold text-blue-900">View details</summary>
    <p className="mt-2">{o.mobileNumber} · {o.specialInstructions}</p>
    {o.deliveredAt&&<p>Delivered at {timeText(o.deliveredAt)}</p>}
    {o.capture&&<p>{o.capture.id} · {timeText(o.capture.at)}</p>}
    {Object.keys(o.captureExceptions||{}).map(id=><p key={id}>Review capture {id}</p>)}
    {notices.map(([key,label])=><p key={key}>{label} WhatsApp · {o.notices[key].status} {Object.entries(o.notices[key]).filter(([k])=>k==='at'||k.endsWith('At')).map(([k,t])=><span key={k}>{k} {timeText(t)} </span>)}</p>)}
    {o.history?.map((h,i)=><p key={i}>{timeText(h.at)} · {h.status||h.action||'Assignment'} {h.reason}</p>)}
    {prepaid&&next&&!o.ownerTest&&<Assignment order={o} onChange={onChange}/>}
    {prepaid&&!!o.capture?.id&&<RefundReview order={o} onChange={onChange}/>}
  </details>
 </article>
}
export default function WebsiteOrders(){
 const [date,setDate]=useState(''),[area,setArea]=useState(''),[meal,setMeal]=useState('');
 const [error,setError]=useState(''),[filter,setFilter]=useState('All'),[search,setSearch]=useState(''),[saving,setSaving]=useState({});
 const [settings,openSettings]=useState(false),[offers,openOffers]=useState(false)
 const pending=useRef(new Set());
 const [confirmation,setConfirmation]=useState('')
 const [period,periodChange]=useState('All dates'),[payment,paymentChange]=useState('')
 const [archived,archive]=useState(false),[page,changePage]=useState(1)
 const [report,show]=useState(null),[revision,reload]=useState(0)
 const [readError,readFailed]=useState('')
 const ist=offset=>new Date(Date.now()+19800000-offset*86400000).toISOString().slice(0,10)
 const query=JSON.stringify({date,area,meal,archived,payment,filter,search,month:period==='This month'})
 const changed=()=>reload(n=>n+1)
 const lastQuery=useRef(query)
 useEffect(()=>{
   if(lastQuery.current!==query){
     lastQuery.current=query
     if(page!==1){changePage(1);return}
   }
   const controller=new AbortController()
   let reading=false
   const load=async()=>{
     if(reading||pending.current.size)return
     reading=true
     try{
       const {data:{data:r}}=await api.post('/website-orders/list',{...JSON.parse(query),page},{timeout:12000,signal:controller.signal})
       if(!Array.isArray(r?.orders)||!r.counts)throw Error()
       if(!controller.signal.aborted&&!pending.current.size){show({...r,query});readFailed('')}
     }catch{if(!controller.signal.aborted)readFailed('Could not refresh orders. Check your connection and retry.')}
     finally{reading=false}
   }
   const start=setTimeout(load,search?250:0)
   const tick=setInterval(()=>{if(!document.hidden&&!controller.signal.aborted)load()},30000)
   return ()=>{clearTimeout(start);clearInterval(tick);controller.abort()}
 },[query,page,revision,search])
 const save=async(order,status)=>{
  if(pending.current.has(order._id))return
  pending.current.add(order._id);setSaving(old=>({...old,[order._id]:true}));setError('');setConfirmation('')
  try{
   const result=await api.put('/website-orders/'+order._id,{orderStatus:status})
   setConfirmation('Order '+order._id+' updated to '+result.data.data.orderStatus+'.')
   show(r=>({...r,orders:r.orders.map(i=>i._id===order._id?result.data.data:i)}))
  }catch(e){setError('Order '+order._id+' - '+(e.response?.data?.message||'Update could not be confirmed. Refresh before retrying.'))}
  finally{pending.current.delete(order._id);setSaving(old=>({...old,[order._id]:false}));changed()}
 }
 async function receipt(id){
   try{
     const {data}=await api.get('/website-orders/'+id+'/receipt',{responseType:'blob'})
     const a=document.createElement('a')
     a.href=URL.createObjectURL(data);a.download='OM-Web-'+id+'.pdf';a.click()
     setTimeout(()=>URL.revokeObjectURL(a.href),30000)
   }catch{setError('Cannot retrieve verified receipt for '+id)}
 }
 const kitchen=new Map(Object.entries(report?.kitchen||{}))
 const stats=report?[...Object.entries(report.counts),['Delivered revenue',price(report.revenue)]]:[]
 return <div className="om-order-form mx-auto max-w-7xl p-1 sm:p-3"><div className="mb-6"><h2 className="text-2xl font-bold text-slate-900">Website orders</h2><p className="mt-2 text-sm text-slate-500">Set your service hours, manage areas and review orders.</p></div><section className="mb-4 grid grid-cols-2 gap-2 md:grid-cols-3 xl:grid-cols-5">{stats.map(([label,value],i)=><div key={label} className={'rounded-2xl p-3 text-white '+['bg-slate-900','bg-blue-700','bg-emerald-800','bg-amber-700'][i%4]}><span className="text-sm">{label}</span><strong className="block text-xl">{value}</strong></div>)}</section>
 <details onToggle={e=>e.currentTarget.open&&openSettings(true)} className="mb-4"><summary className="cursor-pointer font-bold text-blue-800">Booking &amp; delivery settings</summary>{settings&&<WebsiteDeliverySettings/>}</details>
 <details onToggle={e=>e.currentTarget.open&&openOffers(true)} className="mb-4"><summary className="cursor-pointer font-bold text-blue-800">Website Orders Settings · OM Rewards Wallet &amp; Coupons</summary>{offers&&<WebsiteOffers/>}</details>
 <div id="order-list" className="mb-4 flex flex-wrap gap-3">
  <select aria-label="Period" value={period} onChange={e=>{const p=e.target.value;periodChange(p);setDate(p==='Today'?ist(0):p==='Yesterday'?ist(1):'')}}>{['All dates','Today','Yesterday','This month','Custom date'].map(v=><option key={v}>{v}</option>)}</select>
  <select aria-label="Payment status" value={payment} onChange={e=>paymentChange(e.target.value)}><option value="">All payments</option>{(report?.payments||[]).map(v=><option key={v}>{v}</option>)}</select>
  <input className="rounded-lg border p-2" type="date" aria-label="Delivery date" value={date} onChange={e=>{periodChange('Custom date');setDate(e.target.value)}}/>
  <select className="rounded-lg border p-2" aria-label="Meal" value={meal} onChange={e=>setMeal(e.target.value)}><option value="">All meals</option><option>Lunch</option><option>Dinner</option></select>
  <select className="max-w-full rounded-lg border p-2" aria-label="Area" value={area} onChange={e=>setArea(e.target.value)}><option value="">All areas</option>{(report?.areas||[]).map(a=><option key={a}>{a}</option>)}</select>
  <label><input type="checkbox" checked={archived} onChange={e=>archive(e.target.checked)}/> Owner tests only</label>
  <button className="underline" onClick={changed}>Refresh orders</button>
 </div>
 {kitchen.size>0&&<section className="mb-5 rounded-xl border bg-white p-4"><h3 className="font-bold">Kitchen list &middot; confirmed prepaid orders</h3>{[...kitchen].map(([name,n])=><p key={name}>{name} &times; {n}</p>)}</section>}<div className="mb-3 flex flex-wrap gap-2"><input aria-label="Search website orders" placeholder="Search order ID, customer, phone or address" value={search} onChange={event=>setSearch(event.target.value)} className="min-w-0 basis-full sm:flex-1 rounded-xl border border-slate-200 px-4 py-3"/><select aria-label="Order status filter" value={filter} onChange={event=>setFilter(event.target.value)} className="rounded-xl border border-slate-200 px-4 py-3">{['All','Payment Review',...statuses].map(status=><option key={status}>{status}</option>)}</select></div>
 {confirmation&&<p role="status" className="mb-5 break-all">{confirmation}</p>}
 {error&&<p role="alert" className="mb-5 text-sm text-red-600">{error}</p>}
 {report&&report.query!==query&&readError&&<p>Previous results shown. Retry to apply filters.</p>}
 {readError&&<p role="alert">{readError} <button onClick={changed}>Retry</button></p>}
 {!report&&!readError&&<p role="status">Loading orders…</p>}
 {report&&<div inert={report.query!==query?true:undefined} aria-busy={report.query!==query}>
  <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
    <b>{report.total} matching orders</b>
    {report.total>report.size&&<div className="flex items-center gap-3">
      <button className="disabled:opacity-40" disabled={report.page<=1} onClick={()=>changePage(report.page-1)}>Previous</button>
      <span>{report.page} / {Math.ceil(report.total/report.size)}</span>
      <button className="disabled:opacity-40" disabled={report.page*report.size>=report.total} onClick={()=>changePage(report.page+1)}>Next</button>
    </div>}
  </div>
  {!report.total&&<p>No matching orders.</p>}
  <div className="grid min-w-0 grid-cols-1 gap-3 [overflow-wrap:anywhere]">{report.orders.map(o=><OrderCard key={o._id} order={o} today={report.today} photos={report.photos} receipt={receipt} save={save} saving={saving[o._id]} onChange={changed}/>)}</div>
 </div>}
 </div>
}
