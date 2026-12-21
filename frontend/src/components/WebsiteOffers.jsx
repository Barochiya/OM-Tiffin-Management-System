import {useEffect,useState} from 'react'
import api from '../services/api'
import {customerApi} from '../services/customerAuthService'
import {useCart} from '../context/CartContext'
import {money} from './GuestPayment'

const path='/website-orders/offers'
const button='rounded-xl bg-blue-800 text-white px-4 py-3 font-bold disabled:opacity-50'
const field='w-full min-w-0 rounded-xl border p-2 bg-white'
const names={wallet:'Website Rewards Wallet',cashback:'Cashback offers',coupons:'Coupon & Promotion System',combine:'Allow coupon + rewards',special:'Special rate active',rate:'Standard cashback %',specialRate:'Special cashback %',days:'Validity in days',specialDays:'Special validity in days',limit:'Redemption limit %',minimum:'Minimum food subtotal (paise)',cap:'Maximum discount or cashback (paise)',customers:'Eligible customer IDs (comma separated)',categories:'Menu categories (comma separated)',items:'Menu item IDs (comma separated)',code:'Code (blank for automatic)',value:'Value in paise or %',first:'First online order only',start:'Starts (IST)',end:'Expires (IST)',uses:'Total uses',perCustomer:'Uses per customer'}
function Fields({value,change}){
 return <div className="my-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">{Object.entries(value).map(([k,v])=>{
   if(['id','published','archived'].includes(k))return null
   const set=x=>change({...value,[k]:x})
   const list=k==='group'?['All','Active subscribers','Returning buyers']:k==='meal'?['Any','Lunch','Dinner']:k==='type'?['fixed','percent','delivery']:null
   return <label className="min-w-0 text-sm font-semibold" key={k}>
     {typeof v==='boolean'&&<input type="checkbox" className="mr-2" checked={v} onChange={e=>set(e.target.checked)}/>}
     {names[k]||k[0].toUpperCase()+k.slice(1)}
     {list?<select className={field} value={v} onChange={e=>set(e.target.value)}>{list.map(x=><option key={x}>{x}</option>)}</select>:typeof v!=='boolean'&&<input className={field} type={typeof v==='number'?'number':['start','end'].includes(k)?'datetime-local':'text'} value={v} onChange={e=>set(typeof v==='number'?Number(e.target.value):e.target.value)}/>}
   </label>
 })}</div>
}
export default function WebsiteOffers(){
 const [state,set]=useState(),[policy,configure]=useState(),[coupon,edit]=useState(),[busy,wait]=useState(false),[message,say]=useState('')
 const load=v=>{set(v);configure(v.policy);edit(v.draft)}
 useEffect(()=>{api.get(path).then(r=>load(r.data.data)).catch(()=>say('Offers unavailable. Reload the page.'))},[])
 async function save(action,id){
   if(busy||(['archive','delete'].includes(action)&&!confirm(action+' this offer?')))return
   wait(true)
   try{
     load((await api.put(path,{revision:state.revision,action,id,policy,coupon})).data.data)
     say('Saved. Revision '+(state.revision+1))
   }catch(e){say(e.response?.data?.message||'Save failed. Refresh to check.')}
   finally{wait(false)}
 }
 async function adjust(e){
   e.preventDefault()
   const form=e.currentTarget,b=Object.fromEntries(new FormData(form))
   b.amount=Number(b.amount)
   if(!confirm('Adjust promotional credits by '+money(b.amount)+' for '+b.member+'?'))return
   wait(true)
   try{await api.post('/website-orders/adjustment',b);say('Adjustment recorded.');form.reset()}
   catch(e){say(e.response?.data?.message||'Verify adjustment before retrying.')}
   finally{wait(false)}
 }
 return <section className="my-4 rounded-2xl border bg-white p-4">
   <h2 className="text-xl font-bold text-blue-950">Coupons &amp; Offers</h2>
   <p role="status">{message}</p>
   {state&&<>
     <p className="text-sm">Zero cap or usage limit means unlimited. Leave eligibility lists blank for all.</p>
     <details className="my-4 rounded-xl bg-slate-50 p-3"><summary className="cursor-pointer font-bold">Website settings · OM Rewards Wallet</summary>
       <Fields value={policy} change={configure}/>
       <button disabled={busy} className={button} onClick={()=>save('policy')}>Save promotional settings</button>
       {state.policy.wallet&&<form onSubmit={adjust} className="mt-3 grid gap-2">
         <input required className={field} name="member" placeholder="Customer ID"/>
         <input required className={field} name="amount" type="number" placeholder="Signed adjustment in paise"/>
         <input required className={field} name="reason" placeholder="Audit reason"/>
         <button className={button} disabled={busy}>Adjust promotional credits</button>
       </form>}
       {state.adjustments?.map(e=><p key={e._id} className="break-all border-t py-2">{e.date} · {e.member} · {money(e.amount)} · {e.reason} · Admin {e.actor}</p>)}
     </details>
     <h3 className="font-bold">{coupon.id?'Edit '+coupon.code:'Create coupon'}</h3>
     <Fields value={coupon} change={edit}/>
     <button className={button} disabled={busy} onClick={()=>save('save',coupon.id)}>Save coupon</button>
     <button className="ml-4 underline" onClick={()=>edit(state.draft)}>New</button>
     {state.coupons.map(v=><div key={v.id} className="mt-3 flex flex-wrap items-center gap-3 border-t py-3">
       <b>{v.code}</b>{v.name} · {v.archived?'Archived':v.active?'Active':'Inactive'}
       {!v.archived&&<><button onClick={()=>edit(v)} className="underline">Edit</button>
       <button disabled={busy} onClick={()=>save('archive',v.id)}>Archive</button>
       {!v.published&&<button disabled={busy} onClick={()=>save('delete',v.id)}>Delete draft</button>}</>}
     </div>)}
   </>}
 </section>
}

export function ApplyOffers({area,enabled}){
 const {cartItems,offer,setOffer}=useCart()
 const [wallet,load]=useState(),[code,type]=useState(offer.coupon),[msg,say]=useState('')
 const [preview,show]=useState()
 useEffect(()=>{
   if(!enabled)return
   customerApi.get('/customer-portal/website-orders').then(r=>load(r.data.data.wallet)).catch(()=>say('Sign in to check available offers.'))
 },[enabled])
 useEffect(()=>{
   let active=true
   if(enabled&&(offer.coupon||offer.redeem)){
     customerApi.post('/customer-portal/website-orders/preview',{...offer,area,items:cartItems}).then(r=>{
       if(active){show(r.data.data);say('')}
     }).catch(e=>{if(active){show(null);say(e.response?.data?.message||'Cannot verify offer.')}})
   }else{show(null);say('')}
   return ()=>{active=false}
 },[area,cartItems,offer,enabled])
 if(!enabled||(!wallet?.enabled&&!wallet?.coupons&&!offer.coupon&&!offer.redeem))return null
 const p=preview?.promotion
 return <section className="my-3 space-y-2 rounded-xl bg-emerald-50 p-3">
   {(wallet?.coupons||offer.coupon)&&<>
     <label>Coupon code<input className={field} value={code} onChange={e=>type(e.target.value.toUpperCase())}/></label>
     <button className={button} disabled={!code.trim()} onClick={()=>setOffer({...offer,coupon:code.trim()})}>Apply</button>
     <button className="ml-3 underline" onClick={()=>{type('');setOffer({...offer,coupon:''})}}>Remove</button>
     {wallet?.offers.map(o=><button key={o.code} className="block text-left underline" onClick={()=>type(o.code)}>{o.name} · {o.code}</button>)}
   </>}
   {(wallet?.enabled||offer.redeem)&&<label className="block"><input type="checkbox" checked={offer.redeem} onChange={e=>setOffer({...offer,redeem:e.target.checked})}/> Redeem rewards · {money(wallet?.available||0)} available</label>}
   {msg&&<p role="alert">{msg}</p>}
   {p&&<p>Coupon −{money(p.discount)} · Rewards −{money(p.redeemed)}<br/>Balance after use {money(wallet.available-p.redeemed)}<br/><b>{area?'Estimated total':'Before delivery'} {money(preview.totalPaise)}</b></p>}
 </section>
}
