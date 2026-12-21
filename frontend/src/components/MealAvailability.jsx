import {clock,formatDay,reason} from '../hooks/useBooking'
import {LockKeyhole} from 'lucide-react'
import {useState} from 'react'

export function MenuButton({item,meal,blocked,add}){
  const [show,setShow]=useState(false)
  const message=blocked(item,meal)
  return <div className="relative flex-1" onMouseEnter={()=>setShow(true)} onMouseLeave={()=>setShow(false)}>
    <button type="button" aria-disabled={!!message} title={message||undefined}
      onFocus={()=>setShow(true)} onBlur={()=>setShow(false)}
      onClick={()=>message?setShow(true):add(item,meal)}
      className={'inline-flex w-full items-center justify-center gap-2 rounded-xl px-3 py-3 text-sm font-semibold '+(message?'bg-slate-100 text-slate-600':'bg-blue-600 text-white hover:bg-blue-700')}>
      {message&&<LockKeyhole size={15}/>} Add to Cart {item.mealType==='Both'?meal:''}
    </button>
    {message&&show&&<span role="tooltip" className="absolute bottom-full inset-x-0 z-20 mb-1 rounded-xl bg-slate-900 p-2 text-xs text-white shadow-lg">{message}</span>}
  </div>
}
export default function MealAvailability({booking}){
  const {options,day,setDay,failure,refresh}=booking
  if(!options?.enabled)return null
  const {today,tomorrow,availability}=options
  return <section aria-label="Meal availability" className="mb-6 mt-6 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div><h2 className="text-xl font-bold">Order date</h2><p className="text-sm text-slate-500">All times in IST</p></div>
      <div className="flex gap-2">{[today,tomorrow].map(d=><button key={d} type="button" aria-pressed={day===d} onClick={()=>setDay(d)}
        className={'rounded-xl border px-4 py-2 text-left text-sm '+(day===d?'border-emerald-900 bg-emerald-900 text-white':'border-slate-200 text-slate-700')}>
        <strong className="block">{d===today?'Today':'Tomorrow'}</strong>{formatDay(d)}</button>)}</div>
    </div>
    {failure?<button className="mt-3 underline" onClick={refresh}>{failure}</button>:!availability?.[day]?<p className="mt-3">Choose Today or Tomorrow to check availability.</p>:
      <div className="mt-4 grid gap-3 sm:grid-cols-2" aria-live="polite">{['Lunch','Dinner'].map(meal=>{
        const slot=availability[day][meal],next=availability[tomorrow]?.[meal]
        const msg=reason(slot,day===today)||(!options.accepting?'Checkout closed':'Booking open')
        return <div key={meal} className="rounded-xl bg-slate-50 p-4">
          <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-bold">{meal}</h3>
            <span className={'text-sm font-semibold '+(msg==='Booking open'?'text-emerald-800':'text-amber-900')}>{msg}</span></div>
          {slot?.open&&<p className="mt-2 text-sm">Booking {clock(slot.open)} &ndash; {clock(slot.cutoff)}<br/>Delivery {clock(slot.from)} &ndash; {clock(slot.by)}</p>}
          <div className="min-h-8">{day===today&&slot?.state!=='open'&&['open','early'].includes(next?.state)&&<button className="mt-2 text-sm font-semibold text-blue-700 underline" onClick={()=>setDay(tomorrow)}>
            {next.state==='open'?'Order for Tomorrow':'Check Tomorrow'} &middot; {formatDay(tomorrow)}</button>}</div>
        </div>
      })}</div>}
  </section>
}
