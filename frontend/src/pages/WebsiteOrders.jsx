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
  <p>{order.quote.areaName} &middot; {order.quote.from} to {order.quote.by} IST &middot; <a className="underline" target="_blank" rel="noreferrer" href={'https://www.google.com/maps/search/?api=1&query='+order.gps.lat+','+order.gps.lng}>Delivery location</a></p>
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
  {balance>0&&<div className="my-3 flex flex-wrap gap-2">
   <input aria-label="Decision reason" className="w-full rounded border p-2" value={reason} onChange={e=>setReason(e.target.value)} placeholder="Reason required"/>
   {['Confirmed','Out for Delivery','Payment Review'].includes(o.orderStatus)&&button('Cancel','Cancel fulfillment')}
   {state==='Requested'?<>{button('Approve','Approve request')}{button('Reject','Reject request')}</>:!['Approved','Pending'].includes(state)&&<>
    <input aria-label="Refund amount INR" className="min-w-0 rounded border p-2" type="number" min="0.01" step="0.01" max={balance/100} placeholder="Amount INR" value={amount} onChange={e=>setAmount(e.target.value)}/>
    {button('Request','Request refund')}</>}
  </div>}
  {error&&<p role="alert">{error}</p>}
  {o.history.map((h,i)=><p className="text-sm" key={i}>{h.at} &middot; {h.status||h.action||'Assignment'} {h.reason}</p>)}
 </details>;
}
export default function WebsiteOrders(){
 const [date,setDate]=useState(''),[area,setArea]=useState(''),[meal,setMeal]=useState('');
 const [orders,setOrders]=useState([]),[loading,setLoading]=useState(true),[error,setError]=useState(''),[filter,setFilter]=useState('All'),[search,setSearch]=useState(''),[drafts,setDrafts]=useState({}),[saving,setSaving]=useState({});
 const pending=useRef(new Set());
 const [confirmation,setConfirmation]=useState('');
 useEffect(()=>{
  if(!orders.some(o=>o.channel==='web-prepaid'&&(['Confirmed','Out for Delivery'].includes(o.orderStatus)||o.notices?.delivered?.status==='pending')))return;
  let active=true,reading=false;
  const timer=setInterval(async()=>{
   if(document.hidden||reading||pending.current.size)return;
   reading=true;
   try{
    const {data}=await api.get('/website-orders');
    if(active&&!pending.current.size&&Array.isArray(data.data))setOrders(data.data);
   }catch{/* Retain the last successful view and manual refresh. */}
   finally{reading=false;}
  },30000);
  return ()=>{active=false;clearInterval(timer);};
 },[orders,saving]);
 useEffect(()=>{let active=true;api.get('/website-orders').then(result=>{if(active)setOrders(result.data.data||[]);}).catch(()=>{if(active)setError('Unable to load website orders.');}).finally(()=>{if(active)setLoading(false);});return()=>{active=false;};},[]);
 const save=async order=>{
  if(pending.current.has(order._id))return;pending.current.add(order._id);setSaving(old=>({...old,[order._id]:true}));setError('');
  setConfirmation('');
  const status=drafts[order._id]||order.orderStatus;
  try{const result=await api.put('/website-orders/'+order._id,{orderStatus:status});setConfirmation('Order '+order._id+' updated to '+result.data.data.orderStatus+'.');setOrders(old=>old.map(item=>item._id===order._id?result.data.data:item));setDrafts(old=>{const next={...old};delete next[order._id];return next;});}
  catch(e){setError('Order '+order._id+' - '+(e.response?.data?.message||'Update could not be confirmed. Refresh before retrying.'));}
  finally{pending.current.delete(order._id);setSaving(old=>({...old,[order._id]:false}));}
 };
 const [period,periodChange]=useState('All dates'),[payment,paymentChange]=useState('')
 const ist=offset=>new Date(Date.now()+19800000-offset*86400000).toISOString().slice(0,10)
 const today=ist(0)
 async function receipt(id){
   try{
     const {data}=await api.get('/website-orders/'+id+'/receipt',{responseType:'blob'})
     const a=document.createElement('a')
     a.href=URL.createObjectURL(data);a.download='OM-Web-'+id+'.pdf';a.click()
     setTimeout(()=>URL.revokeObjectURL(a.href),30000)
   }catch{setError('Cannot retrieve verified receipt for '+id)}
 }
 const [archived,archive]=useState(false)
 const matches=orders.filter(o=>!!o.ownerTest===archived&&(!payment||o.paymentStatus===payment)&&(period!=='This month'||(o.serviceDate||o.orderDate||'').startsWith(today.slice(0,7)))&&(!date||date===o.serviceDate||date===o.orderDate?.slice(0,10))&&(!area||area===o.quote?.areaName)&&(!meal||o.items?.some(i=>i.mealType===meal)));
 const visible=matches.filter(order=>(filter==='All'||order.orderStatus===filter)&&[order._id,order.customerName,order.mobileNumber,order.deliveryAddress].join(' ').toLowerCase().includes(search.toLowerCase()));
 const kitchen=new Map();
 for(const o of visible)if(o.channel==='web-prepaid'&&o.paymentStatus==='Paid'&&o.orderStatus==='Confirmed'){
  for(const i of o.items){
   const group=[o.serviceDate,o.quote.meal,i.extra?'Extra':'Tiffin',i.name].join(' / ');
   kitchen.set(group,(kitchen.get(group)||0)+i.quantity);
  }
 }
 const count=fn=>visible.filter(fn).length
 const stats=[
   ['Today',count(o=>o.serviceDate===today)],['Confirmed',count(o=>o.orderStatus==='Confirmed')],
   ...['Lunch','Dinner'].map(m=>[m,count(o=>o.quote?.meal===m)]),
   ...['Out for Delivery','Delivered'].map(s=>[s,count(o=>o.orderStatus===s)]),
   ['Payment pending',count(o=>o.paymentStatus==='Pending')],
   ['Cancelled / refunded',count(o=>o.orderStatus==='Cancelled'||o.refundedPaise>0)],
   ['Delivered revenue','₹'+(visible.reduce((n,o)=>n+(o.orderStatus==='Delivered'&&o.capture?o.capture.amount-(o.refundedPaise||0):0),0)/100).toFixed(2)]
 ]
 return <div className="om-order-form mx-auto max-w-6xl p-4 sm:p-8"><div className="mb-6"><h2 className="text-2xl font-bold text-slate-900">Website orders</h2><p className="mt-2 text-sm text-slate-500">Set your service hours, manage areas and review orders.</p></div><section className="mb-4 grid grid-cols-2 gap-2 md:grid-cols-3">{stats.map(([label,value],i)=><div key={label} className={'rounded-2xl p-3 text-white '+['bg-slate-900','bg-blue-700','bg-emerald-800','bg-amber-700'][i%4]}><span className="text-sm">{label}</span><strong className="block text-xl">{value}</strong></div>)}</section>
 <details className="mb-4"><summary className="cursor-pointer font-bold text-blue-800">Booking &amp; delivery settings</summary><WebsiteDeliverySettings/></details>
 <details className="mb-4"><summary className="cursor-pointer font-bold text-blue-800">Coupons &amp; Offers</summary><WebsiteOffers/></details>
 <div id="order-list" className="mb-4 flex flex-wrap gap-3">
  <select aria-label="Period" value={period} onChange={e=>{const p=e.target.value;periodChange(p);setDate(p==='Today'?today:p==='Yesterday'?ist(1):'')}}>{['All dates','Today','Yesterday','This month','Custom date'].map(v=><option key={v}>{v}</option>)}</select>
  <select aria-label="Payment status" value={payment} onChange={e=>paymentChange(e.target.value)}><option value="">All payments</option>{[...new Set(orders.map(o=>o.paymentStatus).filter(Boolean))].map(v=><option key={v}>{v}</option>)}</select>
  <input className="rounded-lg border p-2" type="date" aria-label="Delivery date" value={date} onChange={e=>{periodChange('Custom date');setDate(e.target.value)}}/>
  <select className="rounded-lg border p-2" aria-label="Meal" value={meal} onChange={e=>setMeal(e.target.value)}><option value="">All meals</option><option>Lunch</option><option>Dinner</option></select>
  <select className="max-w-full rounded-lg border p-2" aria-label="Area" value={area} onChange={e=>setArea(e.target.value)}><option value="">All areas</option>{[...new Set(orders.map(o=>o.quote?.areaName).filter(Boolean))].map(a=><option key={a}>{a}</option>)}</select>
  <label><input type="checkbox" checked={archived} onChange={e=>archive(e.target.checked)}/> Owner tests only</label>
  <button className="underline" onClick={()=>window.location.reload()}>Refresh orders</button>
 </div>
 {kitchen.size>0&&<section className="mb-5 rounded-xl border bg-white p-4"><h3 className="font-bold">Kitchen list &middot; confirmed prepaid orders</h3>{[...kitchen].map(([name,n])=><p key={name}>{name} &times; {n}</p>)}</section>}<div className="mb-6 flex flex-wrap gap-3"><input aria-label="Search website orders" placeholder="Search order ID, customer, phone or address" value={search} onChange={event=>setSearch(event.target.value)} className="min-w-0 flex-1 rounded-xl border border-slate-200 px-4 py-3"/><select aria-label="Order status filter" value={filter} onChange={event=>setFilter(event.target.value)} className="rounded-xl border border-slate-200 px-4 py-3">{['All','Payment Review',...statuses].map(status=><option key={status}>{status}</option>)}</select></div>
 {confirmation&&<p role="status" className="mb-5 break-all">{confirmation}</p>}
 {error&&<p role="alert" className="mb-5 text-sm text-red-600">{error}</p>}{loading?<p role="status">Loading orders…</p>:!visible.length?<p className="rounded-2xl bg-white p-6 text-slate-500">No matching orders.</p>:<div className="space-y-4">{visible.map(order=><article key={order._id} className="rounded-2xl border border-slate-200 bg-white p-5"><div className="flex flex-wrap justify-between gap-4"><div><h3 className="font-bold text-slate-900">{order.customerName}</h3><p className="break-all text-sm">{order._id} &middot; {order.orderStatus}</p>
 {order.channel==='web-prepaid'&&<>
  {order.ownerTest&&<p>Archived owner test · Live payment retained</p>}
  {order.capture&&<button className="text-blue-800 underline" onClick={()=>receipt(order._id)}>Download receipt</button>}
  <p>{order.quote.meal} · {order.quote.areaName} · {order.serviceDate}</p>
  {order.deliveredAt&&<p>Delivered at {new Date(order.deliveredAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})} IST</p>}
  {['confirmed','admin','out','delivered'].map(kind=>order.notices?.[kind]&&<p key={kind} className="text-sm">{kind==='out'?'Dispatch':kind==='delivered'?'Delivered':kind} WhatsApp &middot; {order.notices[kind].status}</p>)}
 </>}<p className="mt-1 text-sm text-slate-500">{order.mobileNumber} · {new Date(order.orderDate).toLocaleDateString('en-IN')}</p><p className="mt-2 text-sm text-slate-600">{order.deliveryAddress}</p></div><div className="text-right"><p className="font-bold text-slate-900">₹{Number(order.totalAmount||0).toLocaleString('en-IN')}</p><p className="mt-1 text-xs text-slate-500">Payment: {order.paymentStatus}</p></div></div><ul className="my-4 text-sm text-slate-600">{order.items?.map((item,index)=><li key={index}>{item.quantity} × {item.name} · {item.mealType}</li>)}</ul>{order.channel==='web-prepaid'&&['Confirmed','Out for Delivery'].includes(order.orderStatus)&&<Assignment order={order} onChange={updated=>setOrders(old=>old.map(item=>item._id===updated._id?updated:item))}/>}{order.captureExceptions&&<p role="alert">Payment review required. Check {Object.keys(order.captureExceptions).join(', ')} in Razorpay before taking action.</p>}{order.channel==='web-prepaid'&&order.capture&&<RefundReview order={order} onChange={updated=>setOrders(old=>old.map(item=>item._id===updated._id?updated:item))}/>}{order.specialInstructions&&<p className="mb-4 text-sm text-slate-500">{order.specialInstructions}</p>}<div className="flex flex-wrap items-center gap-3"><select aria-label={'Status for '+order.customerName} disabled={saving[order._id]} value={drafts[order._id]||order.orderStatus} onChange={event=>setDrafts(old=>({...old,[order._id]:event.target.value}))} className="rounded-xl border border-slate-200 px-3 py-2">{(order.channel==='web-prepaid'?[order.orderStatus,...(order.orderStatus==='Confirmed'?['Out for Delivery']:order.orderStatus==='Out for Delivery'?['Delivered']:[])]:statuses).map(status=><option key={status}>{status}</option>)}</select><button type="button" disabled={saving[order._id]||!drafts[order._id]||drafts[order._id]===order.orderStatus} onClick={()=>save(order)} className="rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{saving[order._id]?'Saving…':'Update status'}</button></div></article>)}</div>}</div>;
}
