import {useEffect,useState} from 'react'
import {useCart} from '../context/CartContext'
import {getPublicMenuItems} from '../services/websiteMenuService'
import {getWebsiteSettings} from '../services/websiteSettingsService'

export default function RecommendedExtras({menu,showPhotos=false}){
  const {cartItems,cartTotal,addToCart,updateCartQuantity,removeFromCart}=useCart()
  const [available,setAvailable]=useState([])
  useEffect(()=>{
    if(menu)return
    let live=true
    Promise.all([getPublicMenuItems(),getWebsiteSettings()]).then(([items,settings])=>{
      if(live && settings.data?.onlineOrdersEnabled===true && Array.isArray(items.data))setAvailable(items.data)
    }).catch(()=>{})
    return ()=>{live=false}
  },[menu])
  const items=menu||available
  const meals=[...new Set(cartItems.filter(row=>items.some(i=>i._id===row.menuItemId && i.itemKind!=='extra')).map(row=>row.mealType))]
  const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Kolkata'}).format(new Date())
  const extras=meals.flatMap(meal=>items.filter(i=>i.recommended===true && i.itemKind==='extra' && i.active!==false && i.isAvailable &&
    [meal,'Both'].includes(i.mealType) && (!i.validFrom||i.validFrom<=today) && (!i.validUntil||i.validUntil>=today)).map(item=>({item,meal})))
  return <>
    {showPhotos&&<div className="flex flex-wrap gap-2">{cartItems.map(row=>{
      const photo=items.find(i=>i._id===row.menuItemId)?.photo
      return photo&&<img key={row.menuItemId+row.mealType} src={photo} alt={row.name} className="h-16 w-20 rounded-lg object-cover"/>
    })}</div>}
    {!!extras.length&&<section className="my-5 rounded-2xl border border-blue-100 bg-white p-4">
      <h2 className="text-lg font-bold">Recommended Extras</h2>
      <p className="text-sm text-slate-600" aria-live="polite">Optional · Cart ₹{cartTotal.toFixed(2)}</p>
      {extras.map(({item,meal})=>{
        const id=item._id
        const qty=cartItems.find(i=>i.menuItemId===id&&i.mealType===meal)?.quantity
        return <div key={id+meal} className="flex flex-wrap items-center gap-3 border-t py-3 mt-2">
          {item.photo&&<img src={item.photo} alt="" className="h-16 w-16 rounded-xl object-cover"/>}
          <div className="min-w-0 flex-1 break-words"><strong>{item.name}</strong><p>{meal} · ₹{Number(item.price).toFixed(2)}</p></div>
          <div className="flex flex-wrap items-center gap-2 font-semibold text-blue-800">
            {qty&&<><button className="p-2" disabled={qty<=(item.minQty||1)} onClick={()=>updateCartQuantity(id,meal,qty-1)}>−</button>{qty}</>}
            <button className="rounded-lg bg-blue-700 px-4 py-2 text-white disabled:opacity-50" disabled={qty>=item.maxQty&&!!item.maxQty} onClick={()=>addToCart(item,meal)}>{qty?'+':'Add'}</button>
            {qty&&<button onClick={()=>removeFromCart(id,meal)}>Remove</button>}
          </div>
        </div>
      })}
    </section>}
  </>
}
