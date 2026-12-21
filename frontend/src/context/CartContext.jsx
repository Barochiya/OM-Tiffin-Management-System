import { createContext, useContext, useEffect, useMemo, useRef, useState } from "react";
const CartContext = createContext(null);
const CART_STORAGE_KEY = "om-tiffin-website-cart";
function units(row,quantity=row.quantity){
  return {...row,quantity,units:Array.from({length:quantity},(_,i)=>row.units?.[i]||crypto.randomUUID())}
}
const loadStoredCart = () => {
  if (typeof localStorage === "undefined") return [];
  try {
    const storedCart = localStorage.getItem(CART_STORAGE_KEY);
    if (!storedCart) {
      return [];
    }
    const parsedCart = JSON.parse(storedCart);
    return Array.isArray(parsedCart) ? parsedCart.filter(r=>r&&typeof r.menuItemId==='string'&&typeof r.name==='string'&&Number.isInteger(r.quantity)&&r.quantity>0&&r.quantity<=10000&&Number.isFinite(Number(r.price))).map(r=>units(r)) : [];
  } catch (error) {
    console.error("Cart Load Error:", error);
    return [];
  }
};
export const CartProvider = ({ children }) => {
  const [day,setDay]=useState(()=>{
    try{
      const stored=localStorage.getItem(CART_STORAGE_KEY+'-date')
      return /^\d{4}-\d\d-\d\d$/.test(stored)&&Number.isFinite(Date.parse(stored))?stored:''
    }catch{return ''}
  });
  const [offer,setOffer]=useState({coupon:"",redeem:false})
  const deliveryDraft=useRef(null);
  useEffect(()=>{
    try{localStorage.setItem(CART_STORAGE_KEY+'-date',day)}catch{/* Keep the date in memory. */}
  },[day]);
  const [cartItems, setCartItems] = useState(loadStoredCart);
  useEffect(() => {
    try {
      localStorage.setItem(
        CART_STORAGE_KEY,
        JSON.stringify(cartItems)
      );
    } catch (error) {
      console.error("Cart Save Error:", error);
    }
  }, [cartItems]);
  useEffect(()=>{
    const sync=e=>{
      if(e.key===CART_STORAGE_KEY)setCartItems(loadStoredCart())
      if(e.key===CART_STORAGE_KEY+'-date')setDay(e.newValue||'')
    }
    window.addEventListener('storage',sync)
    return ()=>window.removeEventListener('storage',sync)
  },[])
  const settle=order=>{
    if(order.paymentStatus!=='Paid'||!order.paidAt)return
    const key='purchased-'+order._id
    const saved=JSON.parse(sessionStorage.getItem(key)||'null')
    if(!saved||saved.day!==order.serviceDate)return
    const rows=loadStoredCart().flatMap(row=>{
      const line=order.items.find(i=>i.id===row.menuItemId&&order.meal===row.mealType)
      const paid=saved.items.find(i=>i.menuItemId===row.menuItemId&&i.mealType===row.mealType)
      if(!line||!paid||line.quantity!==paid.quantity)return [row]
      const remaining=row.units.filter(id=>!paid.units.includes(id))
      return remaining.length?[{...row,units:remaining,quantity:remaining.length}]:[]
    })
    localStorage.setItem(CART_STORAGE_KEY,JSON.stringify(rows))
    setCartItems(rows)
    deliveryDraft.current=null
    setOffer({coupon:"",redeem:false})
    sessionStorage.removeItem(key)
  }
  const addToCart = (menuItem, mealType) => {
    setCartItems((currentItems) => {
      const existingItem = currentItems.find(
        (item) =>
          String(item.menuItemId) === String(menuItem._id) &&
          item.mealType === mealType
      );
      if (existingItem) {
        return currentItems.map((item) =>
          String(item.menuItemId) === String(menuItem._id) &&
          item.mealType === mealType
            ? units(item,Math.min(menuItem.maxQty??Number.MAX_SAFE_INTEGER,Number(item.quantity)+1))
            : item
        );
      }
      return [
        ...currentItems,
        units({
          menuItemId: menuItem._id,
          name: menuItem.name,
          price: Number(menuItem.price),
          quantity: menuItem.minQty||1, minQty:menuItem.minQty, maxQty:menuItem.maxQty, extra:menuItem.itemKind==='extra',
          mealType,
        }),
      ];
    });
  };
  const updateCartQuantity = (menuItemId, mealType, quantity) => {
    const nextQuantity = Number(quantity);
    if (!Number.isFinite(nextQuantity) || nextQuantity <= 0) {
      removeFromCart(menuItemId,mealType);
      return;
    }
    setCartItems((currentItems) =>
      currentItems.map((item) =>
        String(item.menuItemId) === String(menuItemId) &&
        item.mealType === mealType
          ? units(item,Math.floor(nextQuantity))
          : item
      )
    );
  };
  function removeFromCart(menuItemId,mealType){
    const remaining=cartItems.filter(i=>i.menuItemId!==menuItemId||i.mealType!==mealType);
    const same=remaining.filter(i=>i.mealType===mealType);
    if(cartItems.some(i=>i.menuItemId===menuItemId&&i.mealType===mealType&&!i.extra)&&same.length&&same.every(i=>i.extra)){
      if(!window.confirm('Removing the last '+mealType+' tiffin will also remove its extras. Continue?'))return;
      setCartItems(remaining.filter(i=>i.mealType!==mealType));
    }else setCartItems(remaining);
  }
  const clearCart = () => {
    if(!window.confirm('Clear all tiffins and their extras?'))return;
    deliveryDraft.current=null;
    setOffer({coupon:"",redeem:false});
    setCartItems([]);
  };
  const cartItemCount = useMemo(
    () =>
      cartItems.reduce(
        (total, item) => total + Number(item.quantity || 0),
        0
      ),
    [cartItems]
  );
  const cartTotal = useMemo(
    () =>
      cartItems.reduce(
        (total, item) =>
          total +
          Number(item.price || 0) * Number(item.quantity || 0),
        0
      ),
    [cartItems]
  );
  const value = {
      cartItems,
      offer,setOffer,day,setDay,deliveryDraft,setCartItems,settle,
      addToCart,
      updateCartQuantity,
      removeFromCart,
      clearCart,
      cartItemCount,
      cartTotal,
  };
  return (
    <CartContext.Provider value={value}>
      {children}
    </CartContext.Provider>
  );
};
export const useCart = () => {
  const context = useContext(CartContext);
  if (!context) {
    throw new Error("useCart must be used inside CartProvider.");
  }
  return context;
};
export default CartContext;
