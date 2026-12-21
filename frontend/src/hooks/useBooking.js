import {useEffect,useEffectEvent,useRef,useState} from 'react'
import {useCart} from '../context/CartContext'
import {getPublicMenuItems} from '../services/websiteMenuService'
import api from '../services/api'
import useVisibleRefresh from './useVisibleRefresh'

export const locked='Please select a Lunch or Dinner Tiffin before adding extra items.'
export const formatDay=day=>new Date(day+'T12:00:00+05:30').toLocaleDateString('en-GB',{timeZone:'Asia/Kolkata',day:'numeric',month:'short',year:'numeric'})
export function clock(value){
  const [h,m]=value.split(':')
  return (Number(h)%12||12)+':'+m+(Number(h)<12?' AM':' PM')
}
export function reason(slot,today){
  const when=today?'Today':'Tomorrow'
  if(!slot)return 'Select Today or Tomorrow.'
  switch(slot.state){
    case 'open':return ''
    case 'early':return 'Booking opens at '+clock(slot.open)+' IST.'
    case 'cutoff':return 'Booking closed for '+when+'.'
    case 'sold':return 'Sold out for '+when+'.'
    case 'closed':return 'Service closed '+when+'.'
    case 'noMenu':return 'No tiffin scheduled for '+when+'.'
    case 'unscheduled':return today?'No same-day booking.':'Advance booking is closed.'
    default:return 'Check booking availability again.'
  }
}
function valid(item,meal,day){
  return item&&[meal,'Both'].includes(item.mealType)&&(!item.validFrom||item.validFrom<=day)&&(!item.validUntil||item.validUntil>=day)
}
export function checkCart(rows,menu,options,day){
  if(!options)return 'Checking availability...'
  if(!options.enabled)return 'Online orders are closed.'
  if(!options.accepting)return 'Checkout is temporarily closed.'
  if(!options.availability?.[day])return 'Choose Today or Tomorrow for this cart.'
  const meal=rows[0]?.mealType
  if(!rows.length)return locked
  if(!['Lunch','Dinner'].includes(meal)||rows.some(r=>r.mealType!==meal))return 'Keep one meal per order. Remove the other meal to continue.'
  const slot=options.availability[day][meal]
  const unavailable=reason(slot,day===options.today)
  if(unavailable)return meal+' - '+unavailable
  let count=0
  const ids=new Set()
  for(const row of rows){
    const item=menu.find(i=>i._id===row.menuItemId)
    if(!valid(item,meal,day))return (row.name||'An item')+' is unavailable for this meal and date. Remove it or select another date.'
    if(ids.has(item._id)||Number(item.price)!==Number(row.price))return 'Remove and reselect '+item.name+' to use the current menu.'
    ids.add(item._id)
    if(!Number.isInteger(row.quantity)||row.quantity<(item.minQty||1)||row.quantity>(item.maxQty??Infinity))return 'Check quantity limits for '+item.name+'.'
    if(item.itemKind!=='extra')count+=row.quantity
  }
  if(!count)return locked
  return count>slot.remaining?'Only '+slot.remaining+' '+meal+' tiffin(s) left. Reduce the quantity.':''
}
export default function useBooking(){
  const {cartItems,day,setDay,setCartItems}=useCart()
  const [snapshot,setSnapshot]=useState(null)
  const [failed,setFailed]=useState(false)
  const pending=useRef(null)
  const refresh=()=>{
    if(pending.current)return pending.current
    pending.current=Promise.all([getPublicMenuItems(),api.get('/website-orders/public/options')]).then(([items,response])=>{
      const options=response.data.data
      if(!Array.isArray(items.data)||!options?.today)throw Error()
      const next={menu:items.data,options}
      setSnapshot(next)
      setFailed(false)
      if(!cartItems.length)setDay(old=>old||options.today)
      return next
    }).catch(()=>{setFailed(true);return null}).finally(()=>{pending.current=null})
    return pending.current
  }
  useVisibleRefresh(refresh,60000)
  const boundaryRefresh=useEffectEvent(refresh)
  const {menu=[],options}=snapshot||{}
  useEffect(()=>{
    if(!options?.serverTime)return
    const now=Date.parse(options.serverTime)
    const times=[Date.parse(options.tomorrow+'T00:00:00+05:30')]
    for(const row of Object.values(options.availability||{}))for(const slot of Object.values(row)){
      for(const time of [slot.open,slot.cutoff])if(time)times.push(Date.parse(options.today+'T'+time+':00+05:30'))
    }
    const delay=Math.min(...times.filter(t=>t>now))-now
    if(delay<=60000){
      const timer=setTimeout(()=>boundaryRefresh(),delay+100)
      return ()=>clearTimeout(timer)
    }
  },[options])
  useEffect(()=>{
    if(!menu.length)return
    setCartItems(rows=>{
      let changed=false
      const updated=rows.map(row=>{
        const item=menu.find(m=>m._id===row.menuItemId)
        if(!item||((item.itemKind==='extra')===row.extra&&item.minQty===row.minQty&&item.maxQty===row.maxQty))return row
        changed=true
        return {...row,extra:item.itemKind==='extra',minQty:item.minQty,maxQty:item.maxQty}
      })
      return changed?updated:rows
    })
  },[menu,setCartItems])
  const failure=failed?'Could not confirm availability. Retry before ordering.':''
  const problem=failure||checkCart(cartItems,menu,options,day)
  function blocked(item,meal){
    if(failure)return failure
    const extra=item.itemKind==='extra'
    const slot=options?.availability?.[day]?.[meal]
    if(extra&&!cartItems.some(r=>r.mealType===meal&&menu.some(m=>m._id===r.menuItemId&&m.itemKind!=='extra'&&valid(m,meal,day))))return locked
    if(!options?.accepting)return 'Checkout is closed.'
    if(!slot||slot.state!=='open')return reason(slot,day===options.today)
    if(!valid(item,meal,day))return 'Unavailable on this date.'
    if(cartItems.some(r=>r.mealType!==meal))return 'Finish your other meal first.'
    const row=cartItems.find(r=>r.menuItemId===item._id)
    if(row&&row.quantity>=item.maxQty&&item.maxQty!=null)return 'Maximum quantity reached.'
    if(extra)return problem
    const count=cartItems.reduce((n,r)=>n+(menu.some(m=>m._id===r.menuItemId&&m.itemKind!=='extra')?r.quantity:0),0)
    return count+(row?1:item.minQty||1)>slot.remaining?'Insufficient remaining capacity.':''
  }
  return {day,setDay,menu,options,refresh,blocked,problem,failure,loading:!snapshot&&!failed}
}
