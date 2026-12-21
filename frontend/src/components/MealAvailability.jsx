import {clock,formatDay,reason} from '../hooks/useBooking'
import {useCart} from '../context/CartContext'
import {LockKeyhole,Minus,Plus} from 'lucide-react'
import {useState} from 'react'

export function MenuButton({item,meal,blocked}){
  const {cartItems,addToCart,updateCartQuantity}=useCart()
  const [show,setShow]=useState(false)
  const [hover,setHover]=useState(false)
  const row=cartItems.find(r=>r.menuItemId===item._id&&r.mealType===meal)
  const message=blocked(item,meal)
  const add=()=>{
    if(message){setShow(true);return}
    setShow(false)
    addToCart(item,meal)
  }
  const label=item.name+' '+meal
  const hint={
    onPointerEnter:e=>{if(e.pointerType==='mouse')setHover(true)},
    onPointerLeave:()=>setHover(false),
    onBlur:()=>setShow(false)
  }
  return <div className="relative min-w-0 flex-1">
    {row?<div className="flex flex-wrap items-center justify-between gap-1">
      <p className="text-sm font-semibold text-emerald-800">{meal} &middot; &#8377;{(Number(row.price)*row.quantity).toFixed(2)}</p>
      <div className="inline-flex items-center rounded-xl border border-emerald-200 bg-emerald-50 font-bold text-emerald-900">
        <button type="button" aria-label={'Decrease '+label} className="grid size-11 place-items-center"
          onClick={()=>{setShow(false);updateCartQuantity(item._id,meal,row.quantity<=(item.minQty||1)?0:row.quantity-1)}}><Minus size={18}/></button>
        <output className="min-w-6 text-center">{row.quantity}</output>
        <button type="button" aria-label={'Increase '+label} aria-disabled={!!message} {...hint}
          className="grid size-11 place-items-center aria-disabled:opacity-50" onClick={add}><Plus size={18}/></button>
      </div>
    </div>:<button type="button" aria-disabled={!!message} {...hint} onClick={add}
      className={'inline-flex min-h-11 w-full items-center justify-center gap-1 rounded-xl px-2 text-sm font-bold '+(message?'bg-slate-100 text-slate-600':'bg-blue-700 text-white active:bg-blue-900')}>
      {message?<LockKeyhole size={15}/>:<Plus size={16}/>} Add {item.mealType==='Both'?meal:'to Cart'}
    </button>}
    {message&&(show||hover)&&<p role="status" className="pointer-events-none absolute inset-x-0 bottom-full z-10 mb-1 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs font-medium text-amber-950 shadow-md">{message}</p>}
  </div>
}
export default function MealAvailability({booking}){
  const {options,day,setDay,failure,refresh}=booking
  if(!options?.enabled)return null
  const {today,tomorrow,availability}=options
  return <section aria-label="Meal availability" className="my-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div className="flex w-full items-center justify-between sm:block sm:w-auto"><h2 className="text-base font-bold">Order date</h2><p className="text-sm text-slate-500">All times in IST</p></div>
      <div className="grid w-full grid-cols-2 gap-2 sm:w-auto">{[today,tomorrow].map(d=><button key={d} type="button" aria-pressed={day===d} onClick={()=>setDay(d)}
        className={'rounded-xl border px-2 py-1.5 text-center sm:px-5 text-sm '+(day===d?'border-emerald-900 bg-emerald-900 text-white':'border-slate-200 text-slate-700')}>
        <strong className="block">{d===today?'Today':'Tomorrow'}</strong>{formatDay(d)}</button>)}</div>
    </div>
    {failure?<button className="mt-3 underline" onClick={refresh}>{failure}</button>:!availability?.[day]?<p className="mt-3">Choose Today or Tomorrow to check availability.</p>:
      <div className="mt-3 grid gap-2 sm:grid-cols-2" aria-live="polite">{['Lunch','Dinner'].map(meal=>{
        const slot=availability[day][meal],next=availability[tomorrow]?.[meal]
        const msg=reason(slot,day===today)||(!options.accepting?'Checkout closed':'Booking open')
        return <div key={meal} className="rounded-xl bg-slate-50 px-3 py-2">
          <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-bold">{meal}</h3>
            <span className={'text-sm font-semibold '+(msg==='Booking open'?'text-emerald-800':'text-amber-900')}>{msg}</span></div>
          {slot?.open&&<p className="mt-1 text-xs leading-5 sm:text-sm">Booking {clock(slot.open)} &ndash; {clock(slot.cutoff)}<br/>Delivery {clock(slot.from)} &ndash; {clock(slot.by)}</p>}
          <div>{day===today&&slot?.state!=='open'&&['open','early'].includes(next?.state)&&<button className="text-xs font-semibold text-blue-700 underline sm:text-sm" onClick={()=>setDay(tomorrow)}>
            {next.state==='open'?'Order for Tomorrow':'Check Tomorrow'} &middot; {formatDay(tomorrow)}</button>}</div>
        </div>
      })}</div>}
  </section>
}
