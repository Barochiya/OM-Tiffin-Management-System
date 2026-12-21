import {useEffect,useState} from 'react'
import {Link,useNavigate} from 'react-router-dom'
import {customerApi as api} from '../services/customerAuthService'
import {StatusCard,money} from '../components/GuestPayment'
import {useCart} from '../context/CartContext'
import useBooking,{checkCart} from '../hooks/useBooking'

const path='/customer-portal/website-orders'
const button='min-h-11 rounded-xl bg-emerald-800 px-4 py-2 font-bold text-white'
export default function MyWebsiteOrders(){
 const [data,set]=useState(),[tab,select]=useState('Active'),[error,notice]=useState(''),[code,type]=useState('')
 const {cartItems,setCartItems}=useCart(),booking=useBooking(),go=useNavigate()
 useEffect(()=>{
   let active=true
   async function refresh(){
     try{const r=await api.get(path);if(active)set(r.data.data)}
     catch{if(active)notice('Unable to load your orders. Please sign in again.')}
   }
   refresh()
   const timer=setInterval(()=>{if(!document.hidden)refresh()},30000)
   return ()=>{active=false;clearInterval(timer)}
 },[])
 async function act(fn){
   notice('')
   try{await fn()}catch(e){notice(e.response?.data?.message||'Unable to complete this request. Please check and retry.')}
 }
 function reorder(o){
   if(cartItems.length)return notice('Review your current cart first. Reorder requires an empty cart.')
   const items=o.items.map(i=>{
     const m=booking.menu.find(m=>m._id===i.id)
     return {menuItemId:i.id,mealType:o.meal,name:i.name,quantity:i.quantity,extra:m?.itemKind==='extra',price:Number(m?.price),minQty:m?.minQty,maxQty:m?.maxQty,units:Array.from({length:i.quantity},()=>crypto.randomUUID())}
   })
   const problem=checkCart(items,booking.menu,booking.options,booking.day)
   if(problem)return notice(problem)
   setCartItems(items);go('/cart')
 }
 async function save(addresses){
   const r=await api.put(path+'/addresses',{addresses,version:data.book.version})
   set({...data,book:r.data.data})
 }
 const wallet=data?.wallet
 const orders=(data?.orders||[]).filter(o=>tab!=='Active'||['Confirmed','Pending','Out for Delivery','Payment Review'].includes(o.orderStatus))
 return <main className="mx-auto max-w-5xl space-y-4 break-words p-3 pb-28 text-slate-900">
   <header className="rounded-2xl bg-slate-900 p-5 text-white"><h1 className="text-2xl font-black">My website orders</h1><Link to="/menu" className="underline">Browse menu</Link></header>
   <nav className="flex flex-wrap gap-2">{['Active','History','Payments','Rewards','Addresses'].map(t=><button className={t===tab?button:'rounded-xl border bg-white px-3 py-2'} key={t} onClick={()=>{select(t);notice('')}}>{t}</button>)}</nav>
   {error&&<p className="bg-amber-50 p-3" role="alert">{error}</p>}
   {data&&<>{tab==='Addresses'?<section className="rounded-2xl bg-white p-4">
    <h2 className="font-bold">Saved delivery addresses</h2>
    {[...data.book.addresses,''].map((a,i)=><form key={i+'-'+data.book.version} className="my-3 flex flex-wrap gap-2" onSubmit={e=>{e.preventDefault();const list=[...data.book.addresses];list[i]=e.target.address.value.trim();act(()=>save(list))}}>
     <textarea name="address" aria-label="Delivery address" className="min-w-0 flex-1 rounded-lg border p-2" required defaultValue={a}/>
     <button className={button}>{a?'Save':'Add address'}</button>
     {a&&<button type="button" onClick={()=>act(()=>save(data.book.addresses.filter((_,j)=>j!==i)))}>Remove</button>}
    </form>)}
   </section>:tab==='Rewards'?<section className="space-y-4 rounded-2xl bg-white p-4">
    <h2 className="text-xl font-bold">OM Rewards Wallet</h2>
    {!wallet?.enabled&&<p>Redemption is currently off.</p>}
    {wallet&&<><dl className="grid grid-cols-2 gap-2 sm:grid-cols-3">{['available','pending','earned','redeemed','expired','reversed','reserved','outstanding'].map(k=><div key={k} className="rounded-xl bg-emerald-50 p-3"><dt className="capitalize">{k}</dt><dd className="text-lg font-bold">{money(wallet[k])}</dd></div>)}</dl>
    <p>Next expiry · {wallet.next||'None'}</p>
    <p>Non-transferable credits for future eligible food purchases only. No cash value. Expiry dates use IST.</p>
    {wallet.offers.map(o=><p key={o.code}>{o.name} · <b>{o.code}</b> · subject to checkout validation</p>)}
    {wallet.history.map((e,i)=><div key={i} className="border-t py-2">{e.type} · {money(e.amount)} · {e.date}<br/>{e.reference} {e.expiry&&' · Expires '+e.expiry}</div>)}</>}
   </section>:<>
    <details className="rounded-xl border bg-white p-3"><summary>Link a guest order</summary>
     <input className="my-3 w-full rounded-lg border p-2" type="password" autoComplete="off" placeholder="Private tracking code for this mobile" value={code} onChange={e=>type(e.target.value)}/>
     <button className={button} onClick={()=>act(async()=>{await api.post(path+'/link',{tracking:code.trim()});type('');set((await api.get(path)).data.data);select('History')})}>Verify and link</button>
    </details>
    <div className="grid gap-4 lg:grid-cols-2">{orders.map(o=><article className="min-w-0 space-y-3 rounded-2xl [&_button]:scroll-mb-28 border bg-white p-4" key={o._id}>
     {tab==='Payments'?<><h2 className="font-bold">{o.paymentStatus} · {money(o.totalPaise)}</h2><p>{o._id}</p><p>{o.paidAt?new Date(o.paidAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})+' IST':'Awaiting payment'} {o.refundStatus}</p></>:<StatusCard order={o}/>}
     {o.paymentStatus==='Paid'&&<button className={button} onClick={()=>act(async()=>{
       const {data}=await api.get(path+'/'+o._id+'/receipt',{responseType:'blob'})
       const a=document.createElement('a');a.href=URL.createObjectURL(data);a.download='OM-'+o._id+'.pdf';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),30000)
     })}>Download receipt</button>}
     <button className="ml-3 underline" onClick={()=>reorder(o)}>Reorder at current prices</button>
    </article>)}</div>
    {!orders.length&&<p>No matching orders.</p>}
   </>}</>}
 </main>
}
