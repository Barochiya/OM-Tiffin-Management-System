import {useEffect,useState} from 'react';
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

export function OrderTracker({onStatus}){
  const [tracking,setTracking]=useState(()=>sessionStorage.getItem(savedKey)||'');
  const [order,setOrder]=useState(null);
  const [message,setMessage]=useState('');
  const [busy,setBusy]=useState(false);
  useEffect(()=>{
    if(busy||!['Confirmed','Out for Delivery'].includes(order?.orderStatus))return;
    let active=true,reading=false;
    const timer=setInterval(async()=>{
      if(document.hidden||reading)return;
      reading=true;
      try{
        const {data}=await api.post(path+'/status',{tracking:tracking.trim()});
        if(active&&data.data._id===order._id)setOrder(data.data);
      }catch{/* Keep manual status checks available. */}
      finally{reading=false;}
    },30000);
    return ()=>{active=false;clearInterval(timer);};
  },[tracking,order,busy]);
  async function resume(){
    if(busy)return;
    setBusy(true);
    try{
      const Razorpay=await loadPayment();
      const {data:{data:s}}=await api.post(path+'/resume',{tracking:tracking.trim()});
      const check=()=>setMessage('Refresh status to confirm payment before retrying.');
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
        onStatus?.(tracking.trim(),data.data.paymentStatus);
      }
    }catch{setMessage('Check your private code or try again later.');}
    finally{setBusy(false);}
  }
  return <section className="om-order-form mx-auto my-6 grid max-w-xl gap-3 rounded-2xl border bg-white p-5 text-slate-900">
    <h2 className="text-lg font-bold">Track a prepaid order</h2>
    <label>Private tracking code<input className={field} value={tracking} disabled={busy} autoComplete="off" onChange={e=>{setTracking(e.target.value);setOrder(null);}}/></label>
    <button className={action} disabled={!tracking||busy} onClick={()=>read(false)}>Check order status</button>
    {order&&<div className="break-words" aria-live="polite"><b>{order.orderStatus}</b> &middot; Payment {order.paymentStatus}
      {order.refundStatus&&<p>Refund {order.refundStatus} &middot; INR {((order.refundedPaise||0)/100).toFixed(2)} returned</p>}
      {order.orderStatus==='Pending'&&<button disabled={busy} className={action} onClick={resume}>Resume existing payment</button>}
      <p>{order.serviceDate} &middot; {order.meal} &middot; {order.from} to {order.by} IST</p>
      <p>{order.items.map(i=>i.quantity+' x '+i.name).join(', ')} &middot; INR {(order.totalPaise/100).toFixed(2)}</p>
      {order.paymentStatus==='Paid'&&<button className="mt-2 underline" disabled={busy} onClick={()=>read(true)}>Download receipt PDF</button>}
    </div>}
    <p role="status">{message}</p>
  </section>;
}

export default function GuestPayment({request,policy,paid,onPaidChange,onTracking}){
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
      if(!pay){
        const {data}=await api.post(path+'/code',{...request,consent});
        setChallenge(data.data.challenge);setCode('');
        const minutes=data.data.expiresInSeconds/60;
        setMessage(minutes ? 'Code requested on WhatsApp. Enter it within '+minutes+' minutes.' : 'Code requested on WhatsApp.');
        return;
      }
      const Razorpay=await loadPayment();
      const {data}=await api.post(path,{...request,consent,challenge,code});
      const session=data.data;
      sessionStorage.setItem(savedKey,session.tracking);
      setTracking(session.tracking);onTracking?.();
      const check=()=>setMessage('Check the payment status below before attempting any further payment.');
      new Razorpay({key:session.keyId,amount:session.amount,currency:'INR',order_id:session.orderId,name:'OM Tiffin Service',
        prefill:{contact:request.mobileNumber,name:request.customerName},handler:check,modal:{ondismiss:check}}).open();
    }catch(error){setMessage(error.response?.data?.message||'Checkout interrupted. Check order status before retrying.');}
    finally{setBusy(false);}
  }
  return <section className="mt-5 grid min-w-0 gap-3">
    {tracking?<><p>Save this private code for /order-details. Anyone with the code can access this receipt.</p><code className="break-all">{tracking}</code>
      <OrderTracker onStatus={(code,status)=>{
        if(code===tracking)onPaidChange(status==='Paid');
      }}/></>:<>
      <p className="whitespace-pre-wrap">{policy}</p>
      <label><input type="checkbox" checked={consent} disabled={busy} onChange={e=>setConsent(e.target.checked)}/> I agree to the order terms and WhatsApp verification and order updates.</label>
      <button className={action} disabled={busy||!consent} onClick={()=>submit(false)}>{challenge?'Request another code':'Verify mobile on WhatsApp'}</button>
      {challenge&&<><label>Verification code<input className={field} inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={e=>setCode(e.target.value)}/></label>
        <button className={action} disabled={busy||!consent||!/^\d{6}$/.test(code)} onClick={()=>submit(true)}>Continue to Razorpay</button></>}
    </>}
    <p role="status">{paid?'':message}</p>
  </section>;
}
