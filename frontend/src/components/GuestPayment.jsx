import {useEffect,useState,useEffectEvent} from 'react';
import {Link} from 'react-router-dom';
import {useCart} from '../context/CartContext';
import {clock,formatDay} from '../hooks/useBooking';
import {customerApi} from '../services/customerAuthService'
import api from '../services/api';

const path='/website-orders/public';
const savedKey='om-website-tracking';
const action='rounded-xl bg-emerald-800 px-4 py-3 font-bold text-white disabled:opacity-50';
const field='w-full min-w-0 rounded-xl border border-slate-300 p-3';
function loadPayment(){
  if(window.Razorpay)return Promise.resolve(window.Razorpay);
  return new Promise((resolve,reject)=>{
    const tag=document.createElement('script');
    tag.src='https://checkout.razorpay.com/v1/checkout.js';
    tag.onload=()=>resolve(window.Razorpay);
    tag.onerror=()=>reject(new Error('Checkout unavailable'));
    document.head.appendChild(tag);
  });
}

export const money=p=>'₹'+(p/100).toFixed(2)
export function Breakdown({quote:q}){
  return <dl className="my-4 grid grid-cols-[1fr_auto] gap-2 border-t pt-4 text-right [&_dt]:text-left">
    <dt>Food subtotal</dt><dd>{money(q.subtotalPaise)}</dd>
    <dt>Delivery</dt><dd>{money(q.feePaise)}</dd>
    {!!q.promotion?.discount&&<><dt>Coupon</dt><dd>−{money(q.promotion.discount)}</dd></>}
    {!!q.promotion?.redeemed&&<><dt>Rewards</dt><dd>−{money(q.promotion.redeemed)}</dd></>}
    <dt className="font-bold">Total</dt><dd className="font-black text-emerald-800">{money(q.totalPaise)}</dd>
  </dl>
}
export function StatusCard({order:o}){
  const paid=o.paymentStatus==='Paid'
  const status=o.refundStatus==='Refunded'?'Refunded':o.orderStatus==='Reservation expired'?'Expired':paid?'Payment successful':o.paymentStatus
  return <div className="min-w-0 space-y-3 break-words">
    <div className={'rounded-2xl p-4 '+(status==='Payment successful'?'bg-emerald-50 text-emerald-900':status==='Pending'?'bg-amber-50 text-amber-900':'bg-rose-50 text-rose-900')}>
      <strong>{status}</strong> · {money(o.totalPaise)}
      <p>Order {o._id}</p><b>{o.orderStatus}</b>
      {o.refundStatus&&<p>Refund {o.refundStatus} · {money(o.refundedPaise||0)} returned</p>}
    </div>
    <p>{formatDay(o.serviceDate)} · {o.meal}<br/>{clock(o.from)} – {clock(o.by)} IST · {o.areaName}</p>
    {o.items.map(i=><div key={i.id} className="flex justify-between gap-2"><span>{i.quantity} × {i.name}</span><span>{money(i.quantity*i.unitPaise)}</span></div>)}
    <Breakdown quote={o}/>
    {o.promotion?.earn>0&&<p>Eligible cashback after delivery · {money(o.promotion.earn)}</p>}
    <ol id={'tracking-'+o._id} className="ml-2 border-l-2 border-emerald-600 pl-5">
      {[...(o.paidAt?[{status:'Payment confirmed',at:o.paidAt}]:[]),...o.timeline||[]].map((e,i)=><li key={i} className="relative py-1"><span className="absolute -left-[27px] top-3 h-3 w-3 rounded-full bg-emerald-700"/><b>{e.status}</b><div className="text-xs text-slate-600">{new Date(e.at).toLocaleString('en-IN',{timeZone:'Asia/Kolkata',dateStyle:'medium',timeStyle:'short'})} IST</div></li>)}
    </ol>
  </div>
}
export function OrderTracker({initial}){
  const {settle}=useCart()
  const confirmPaid=useEffectEvent(settle)
  const [visible,show]=useState(false)
  const [tracking,setTracking]=useState(()=>initial||sessionStorage.getItem(savedKey)||'');
  const [order,setOrder]=useState(null);
  const [message,setMessage]=useState('');
  const [busy,setBusy]=useState(false);
  useEffect(()=>{
    if(!tracking||busy||(!order&&tracking!==initial&&tracking!==sessionStorage.getItem(savedKey)))return
    let active=true,reading=false
    async function refresh(){
      if(document.hidden||reading)return
      reading=true
      try{
        const {data:{data:o}}=await api.post(path+'/status',{tracking:tracking.trim()})
        if(active){setOrder(o);confirmPaid(o);if(o.paymentStatus==='Paid')setMessage('')}
      }catch{if(active)setMessage('Status unavailable. Recheck before paying.')}
      finally{reading=false}
    }
    if(!order)refresh()
    const timer=setInterval(refresh,30000)
    window.addEventListener('omt-payment',refresh)
    return ()=>{active=false;clearInterval(timer);window.removeEventListener('omt-payment',refresh)}
  },[tracking,initial,busy,order])
  async function resume(){
    if(busy)return;
    setBusy(true);
    try{
      const Razorpay=await loadPayment();
      const {data:{data:s}}=await api.post(path+'/resume',{tracking:tracking.trim()});
      const check=()=>window.dispatchEvent(new Event('omt-payment'));
      new Razorpay({key:s.keyId,amount:s.amount,currency:'INR',order_id:s.orderId,name:'OM Tiffin Service',handler:check,modal:{ondismiss:check}}).open();
    }catch{setMessage('Unable to resume. Check the latest payment status.');}
    finally{setBusy(false);}
  }
  async function read(pdf){
    if(busy)return;
    setBusy(true);setMessage('');
    try{
      const {data}=await api.post(path+(pdf?'/receipt':'/status'),{tracking:tracking.trim()},pdf?{responseType:'blob'}:{});
      if(pdf){
        const url=URL.createObjectURL(data);
        const link=document.createElement('a');
        link.href=url;link.download='OM-Tiffin-'+order._id+'.pdf';link.click();
        setTimeout(()=>URL.revokeObjectURL(url),30000);
      }else{
        setOrder(data.data);
        settle(data.data);
      }
    }catch{setMessage('Check your private code or try again later.');}
    finally{setBusy(false);}
  }
  return <section className="om-order-form mx-auto my-6 grid max-w-xl gap-3 rounded-2xl border bg-white p-5 text-slate-900">
    <h2 className="text-xl font-black">{order?.paymentStatus==='Paid'&&['Confirmed','Out for Delivery','Delivered'].includes(order.orderStatus)?'Order Placed Successfully':'Track a prepaid order'}</h2>
    {order&&<>
      <StatusCard order={order}/>
      {order.canResume&&<button disabled={busy} className={action} onClick={resume}>Resume existing payment</button>}
      {order.paymentStatus==='Paid'&&<button className={action} disabled={busy} onClick={()=>read(true)}>Download receipt PDF</button>}
      <nav className="flex flex-wrap gap-4 font-bold text-emerald-900 underline"><Link to={sessionStorage.customerToken?"/customer/orders":"/customer-login"}>{sessionStorage.customerToken?"My Orders":"Customer Login"}</Link><Link to="/">Go to Home</Link><a href={'#tracking-'+order._id}>Track My Order</a><Link to="/menu">Continue Shopping</Link></nav>
    </>}
    <p className="text-sm text-slate-600">Keep this private code safe. It gives access to this order and receipt.</p>
    <label>Private tracking code<input type={visible?'text':'password'} className={field} value={tracking} disabled={busy} autoComplete="off" onChange={e=>{setTracking(e.target.value);setOrder(null)}}/></label>
    <div className="flex gap-4 underline"><button onClick={()=>show(!visible)}>{visible?'Hide':'Show'}</button><button onClick={async()=>{try{await navigator.clipboard.writeText(tracking);setMessage('Private code copied. Keep it safe.')}catch{setMessage('Show and copy the code manually.')}}}>Copy Code</button></div>
    <button className={action} disabled={!tracking||busy} onClick={()=>read(false)}>Check order status</button>
    <p role="status">{message}</p>
  </section>;
}

export default function GuestPayment({request,policy,onTracking}){
  const [consent,setConsent]=useState(false);
  const [challenge,setChallenge]=useState('');
  const [code,setCode]=useState('');
  const [busy,setBusy]=useState(false);
  const [message,setMessage]=useState('');
  const [tracking,setTracking]=useState('');
  async function submit(pay){
    if(busy||!consent)return;
    setBusy(true);setMessage('');
    try{
      const client=request.memberCheckout?customerApi:api
      if(!pay){
        const {data}=await client.post(path+'/code',{...request,consent});
        setChallenge(data.data.challenge);setCode('');
        const minutes=data.data.expiresInSeconds/60;
        setMessage(minutes ? 'Code requested on WhatsApp. Enter it within '+minutes+' minutes.' : 'Code requested on WhatsApp.');
        return;
      }
      const Razorpay=await loadPayment();
      const {data}=await client.post(path,{...request,consent,challenge,code});
      const session=data.data;
      sessionStorage.setItem(savedKey,session.tracking);
      sessionStorage.setItem('purchased-'+session.tracking.split('.')[0],JSON.stringify({day:request.orderDate,items:request.items}))
      setTracking(session.tracking);onTracking?.(session.tracking);
      const check=()=>window.dispatchEvent(new Event('omt-payment'));
      new Razorpay({key:session.keyId,amount:session.amount,currency:'INR',order_id:session.orderId,name:'OM Tiffin Service',
        prefill:{contact:request.mobileNumber,name:request.customerName},handler:check,modal:{ondismiss:check}}).open();
    }catch(error){setMessage(error.response?.data?.message||'Checkout interrupted. Check order status before retrying.');}
    finally{setBusy(false);}
  }
  return <section className="mt-5 grid min-w-0 gap-3">
    {tracking?<OrderTracker initial={tracking}/>:<>
      <p className="whitespace-pre-wrap">{policy}</p>
      <label><input type="checkbox" checked={consent} disabled={busy} onChange={e=>setConsent(e.target.checked)}/> I agree to the order terms and WhatsApp verification and order updates.</label>
      <button className={action} disabled={busy||!consent} onClick={()=>submit(false)}>{challenge?'Request another code':'Verify mobile on WhatsApp'}</button>
      {challenge&&<><label>Verification code<input className={field} inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={e=>setCode(e.target.value)}/></label>
        <button className={action} disabled={busy||!consent||!/^\d{6}$/.test(code)} onClick={()=>submit(true)}>Continue to Razorpay</button></>}
    </>}
    <p role="status">{message}</p>
  </section>;
}
