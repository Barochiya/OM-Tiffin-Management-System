import '../styles/order-mobile.css';
import RecommendedExtras from "../components/RecommendedExtras";
import {Link} from 'react-router-dom'
import {ShoppingBag} from 'lucide-react'
import { useMemo, useState } from "react";
import { useCart } from "../context/CartContext";
import useBooking from '../hooks/useBooking'
import MealAvailability,{MenuButton} from '../components/MealAvailability'
export default function Menu() {
  const { cartItems,cartItemCount,cartTotal } = useCart();
  const booking=useBooking()
  const {menu:menuItems,loading,refresh:loadMenu,options}=booking
  const error=!menuItems.length&&booking.failure
  const enabled=options?.enabled
  const [selectedMealType,setSelectedMealType]=useState('All')
  const mealTypes = useMemo(() => {
    const types = menuItems
      .flatMap((item) => item?.mealType==="Both"?["Lunch","Dinner"]:[item?.mealType])
      .filter(Boolean)
      .map((type) => String(type));
    return ["All", ...Array.from(new Set(types))];
  }, [menuItems]);
  const filteredItems = useMemo(() => {
    if (selectedMealType === "All") {
      return menuItems;
    }
    return menuItems.filter(
      (item) =>
        item.mealType==="Both" || String(item?.mealType || "").toLowerCase() ===
        selectedMealType.toLowerCase()
    );
  }, [menuItems, selectedMealType]);
  return (
    <div className="om-order-form om-menu min-h-screen bg-slate-50">
      <section className="mx-auto max-w-7xl px-3 pt-4 pb-28 sm:px-6 sm:pt-7 lg:px-8">
        <div className="text-center">
          <h1 className="text-2xl font-black sm:text-3xl text-slate-900">
            Our Menu
          </h1>

        </div>
        <MealAvailability booking={booking}/>{enabled && <RecommendedExtras booking={booking}/>}
        {/* Meal Type Filter */}
        {!loading && !error && menuItems.length > 0 && (
          <div className="mt-3 flex flex-wrap justify-center gap-2">
            {mealTypes.map((type) => (
              <button
                key={type}
                type="button"
                onClick={() => setSelectedMealType(type)}
                className={`min-h-11 rounded-full px-4 py-2.5 text-sm font-semibold transition ${
                  selectedMealType === type
                    ? "bg-blue-600 text-white shadow-md"
                    : "bg-white text-slate-700 shadow-sm ring-1 ring-slate-200 hover:bg-slate-100"
                }`}
              >
                {type}
              </button>
            ))}
          </div>
        )}
        {/* Loading */}
        {loading && (
          <div className="mt-14 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            {[1, 2, 3].map((item) => (
              <div
                key={item}
                className="animate-pulse rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200"
              >
                <div className="h-6 w-2/3 rounded bg-slate-200" />
                <div className="mt-4 h-4 w-full rounded bg-slate-200" />
                <div className="mt-2 h-4 w-4/5 rounded bg-slate-200" />
                <div className="mt-6 h-8 w-24 rounded bg-slate-200" />
              </div>
            ))}
          </div>
        )}
        {/* Error */}
        {!loading && error && (
          <div className="mx-auto mt-12 max-w-xl rounded-2xl border border-red-200 bg-red-50 p-6 text-center">
            <h2 className="text-lg font-semibold text-red-800">
              Unable to load menu
            </h2>
            <p className="mt-2 text-sm text-red-700">
              {error}
            </p>
            <button
              type="button"
              onClick={loadMenu}
              className="mt-5 rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-red-700"
            >
              Try Again
            </button>
          </div>
        )}
        {/* Empty */}
        {!loading && !error && menuItems.length === 0 && (
          <div className="mx-auto mt-12 max-w-xl rounded-2xl bg-white p-10 text-center shadow-sm ring-1 ring-slate-200">
            <h2 className="text-xl font-semibold text-slate-900">
              Menu Coming Soon
            </h2>
            <p className="mt-3 text-slate-600">
              Our menu is currently being updated. Please check again soon.
            </p>
          </div>
        )}
        {/* Menu Cards */}
        {!loading && !error && filteredItems.length > 0 && (
          <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {filteredItems.map(item=>{
              const selected=cartItems.find(row=>row.menuItemId===item._id)
              const meals=item.mealType==='Both'?['Lunch','Dinner']:[item.mealType]
              const choices=meals.filter(meal=>selectedMealType==='All'||meal===selectedMealType)
              return <article key={item._id} className="flex min-w-0 flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
                <div className="flex gap-3">
                  {item.photo&&<img src={item.photo} loading={item.itemKind==='extra'?'lazy':'eager'} alt="" className="size-20 shrink-0 rounded-xl object-cover sm:size-24"/>}
                  <div className="min-w-0 flex-1">
                    <p className="text-xs font-semibold text-blue-800">{item.category||item.mealType} &middot; {item.itemKind==='extra'?'Extra':item.mealType}</p>
                    <h2 className="mt-1 text-base font-bold leading-tight text-slate-900 sm:text-lg">{item.name}</h2>
                    <p className="mt-1 text-xs text-slate-600"><strong className="text-base text-slate-950">&#8377;{Number(item.price).toFixed(2)}</strong> {item.unit&&' / '+[item.servingQty,item.unit].filter(Boolean).join(' ')}</p>
                  </div>
                </div>
                {item.description&&<p className="text-sm leading-5 text-slate-600">{item.description}</p>}
                {(item.minQty>1||item.maxQty||item.validFrom||item.validUntil)?<p className="text-xs text-slate-600">
                  {[item.minQty>1&&('Min '+item.minQty),item.maxQty&&('Max '+item.maxQty),item.validFrom&&('From '+item.validFrom),item.validUntil&&('Through '+item.validUntil)].filter(Boolean).join(' / ')}
                </p>:null}
                {enabled?<div className="mt-auto flex gap-2">
                  {choices.filter(meal=>!selected||choices.length===1||meal===selected.mealType).map(meal=><MenuButton key={meal} meal={meal} item={item} blocked={booking.blocked}/>)}
                </div>:<p className="text-sm text-slate-600">Online ordering is closed.</p>}
              </article>
            })}
          </div>
        )}
        {/* Filter has no results */}
        {!loading &&
          !error &&
          menuItems.length > 0 &&
          filteredItems.length === 0 && (
            <div className="mt-12 rounded-2xl bg-white p-10 text-center shadow-sm ring-1 ring-slate-200">
              <h2 className="text-xl font-semibold text-slate-900">
                No menu items found
              </h2>
              <p className="mt-2 text-slate-600">
                There are no menu items available for {selectedMealType}.
              </p>
            </div>
          )}
      </section>
      {cartItemCount>0&&<div className="fixed inset-x-0 bottom-0 z-40 border-t border-slate-200 bg-white p-2 shadow-lg" style={{paddingBottom:'max(8px, env(safe-area-inset-bottom))'}}>
        <Link to="/cart" className="mx-auto flex min-h-12 max-w-xl items-center justify-between gap-2 rounded-xl bg-emerald-900 px-4 py-2 text-sm font-bold text-white">
          <span role="status">{cartItemCount} {cartItemCount===1?'item':'items'} &middot; &#8377;{cartTotal.toFixed(2)}</span>
          <span className="flex items-center gap-2"><ShoppingBag size={18}/> View Cart</span>
        </Link>
      </div>}
    </div>
  );
}





