import '../styles/order-mobile.css';
import useBooking from '../hooks/useBooking';
import MealAvailability from '../components/MealAvailability';
import { useEffect, useState } from "react";
import GuestPayment, {OrderTracker} from "../components/GuestPayment";
import { Link } from "react-router-dom";
import {
  ArrowLeft,
  CheckCircle2,
  Loader2,
  ShoppingCart,
} from "lucide-react";
import { useCart } from "../context/CartContext";
import api from "../services/api";
export default function OrderDetails() {
  const [request,setRequest]=useState(null);
  const {
    cartItems,
    cartTotal,deliveryDraft,

  } = useCart();
  const booking=useBooking()
  const {loading:settingsLoading,day,options,setDay}=booking
  const [area,setArea]=useState(()=>deliveryDraft.current?.area||'')
  const [gps,setGps]=useState(null)
  const [orderForm,setOrderForm]=useState(()=>deliveryDraft.current?.form||{
    customerName:'',mobileNumber:'',email:'',deliveryAddress:'',specialInstructions:''
  })
  const [trackingStarted,setTrackingStarted]=useState(false)
  const onlineOrdersEnabled=options?.enabled
  const [orderSubmitting, setOrderSubmitting] = useState(false);
  const [orderMessage, setOrderMessage] = useState("");
  const [paid, setPaid] = useState(false);
  const [orderError, setOrderError] = useState("");
  const [placedOrderItems, setPlacedOrderItems] = useState([]);
  const [placedOrderTotal, setPlacedOrderTotal] = useState(0);
  useEffect(()=>{
    deliveryDraft.current=paid?null:{area,form:orderForm}
  },[area,orderForm,deliveryDraft,paid])
  const fetchLocation=()=>{
    setOrderError("");
    setGps(null);
    if(!window.isSecureContext||!navigator.geolocation){
      setOrderError("Open this page over HTTPS on a device with location access.");
      return;
    }
    const address=orderForm.deliveryAddress;
    navigator.geolocation.getCurrentPosition(({coords,timestamp})=>{
      setGps({area,address,lat:coords.latitude,lng:coords.longitude,accuracy:coords.accuracy,timestamp:Math.floor(timestamp/1000)});
    },()=>setOrderError("Allow location access in your browser and retry from your delivery address."),
      {enableHighAccuracy:true,maximumAge:0,timeout:15000});
  };
  const located=gps&&gps.area===area&&gps.address===orderForm.deliveryAddress;
  const handleOrderSubmit = async () => {
    setOrderMessage("");
    setOrderError("");
    if (!onlineOrdersEnabled) {
      setOrderError("Online orders are currently disabled.");
      return;
    }
    const customerName = orderForm.customerName.trim();
    const mobileNumber = orderForm.mobileNumber.trim();

    const deliveryAddress = orderForm.deliveryAddress.trim();
    const orderDate = day;

    if (!customerName) {
      setOrderError("Please enter customer name.");
      return;
    }
    if (!mobileNumber) {
      setOrderError("Please enter mobile number.");
      return;
    }
    if (!/^\d{10}$/.test(mobileNumber)) {
      setOrderError("Please enter a valid 10-digit mobile number.");
      return;
    }
    if (!deliveryAddress) {
      setOrderError("Please enter delivery address.");
      return;
    }
    if (!orderDate) {
      setOrderError("Please select order date.");
      return;
    }
    if (!cartItems.length) {
      setOrderError("Your cart is empty.");
      return;
    }
    try {
      setOrderSubmitting(true);
      if(!located||area==='other')throw new Error('Missing location');
      const {data}=await api.post('/website-orders/public/quote',{area,gps,mobileNumber,specialInstructions:orderForm.specialInstructions,deliveryAddress,orderDate,items:cartItems,version:options.version});
      const quote=data.data;
      setRequest({...orderForm,customerName,mobileNumber,area,gps,deliveryAddress,orderDate,items:cartItems,version:options.version,digest:quote.digest});
      setPlacedOrderItems(quote.items.map(item=>({...item,menuItemId:item.id,price:item.unitPaise/100,mealType:quote.meal})));
      setPlacedOrderTotal(quote.totalPaise/100);
      setOrderMessage(quote.date+' · '+quote.meal+' '+quote.from+'–'+quote.by+' · Items ₹'+(quote.subtotalPaise/100).toFixed(2)+' · Delivery ₹'+(quote.feePaise/100).toFixed(2)+' · Total ₹'+(quote.totalPaise/100).toFixed(2)+'.');
    } catch (error) {
      setOrderError(
        error?.response?.data?.message ||
          "Unable to verify quote. Please try again."
      );
    } finally {
      setOrderSubmitting(false);
    }
  };
  if (settingsLoading) {
    return (
      <div className="om-checkout-shell min-h-screen bg-slate-50">
        <div className="flex min-h-screen items-center justify-center">
          <div className="flex items-center gap-3 rounded-2xl bg-white px-6 py-4 shadow-sm">
            <Loader2
              size={20}
              className="animate-spin text-emerald-800"
            />
            <span className="font-bold text-slate-700">
              Loading order settings...
            </span>
          </div>
        </div>
      </div>
    );
  }
  if (!trackingStarted&&cartItems.length&&(booking.problem||(request&&request.version!==options?.version))) {
    return <main className="mx-auto max-w-3xl p-5">
      <p role="alert" className="mb-3 rounded-xl bg-amber-50 p-4">{booking.problem||'Delivery settings changed. Review your quote again.'}</p>
      <MealAvailability booking={{...booking,setDay:d=>{setDay(d);setRequest(null);setOrderMessage('');setOrderError('')}}}/>
      {request&&<button className="mr-5 underline" onClick={()=>{setRequest(null);setOrderMessage('')}}>Review delivery details</button>}
      <Link className="underline" to="/menu">Back to Menu</Link><OrderTracker/>
    </main>
  }
  if (!onlineOrdersEnabled&&!trackingStarted) {
    return <OrderTracker/>;
  }
  if (!cartItems.length && !orderMessage) {
    return (<> <OrderTracker/>
      <div className="om-checkout-shell min-h-screen bg-slate-50">
        <div className="mx-auto flex min-h-screen max-w-3xl items-center justify-center px-4 py-12">
          <div className="w-full rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-sm">
            <ShoppingCart
              size={48}
              className="mx-auto text-slate-300"
            />
            <h1 className="mt-5 text-3xl font-black text-slate-900">
              Your cart is empty
            </h1>
            <p className="mt-3 text-slate-600">
              Please add items to your cart before proceeding to order.
            </p>
            <Link
              to="/cart"
              className="mt-7 inline-flex items-center gap-2 rounded-xl bg-emerald-800 px-6 py-3 font-black text-white shadow-lg transition hover:bg-emerald-900"
            >
              <ArrowLeft size={18} />
              Back to Cart
            </Link>
          </div>
        </div>
      </div></>
    );
  }
  return (
    <div className="om-checkout-shell min-h-screen bg-slate-50 py-10">
      <div className="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
        <div className="mb-6">
          <Link
            to="/cart"
            className="inline-flex items-center gap-2 text-sm font-bold text-emerald-800 hover:text-blue-700"
          >
            <ArrowLeft size={17} />
            Back to Cart
          </Link>
        </div>
        <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_360px]">
          <div className="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <div>
              <ol className="mb-5 flex flex-wrap gap-2 text-xs font-semibold text-emerald-900">
                {['1 Cart','2 Delivery','3 Review and pay'].map((step,index)=><li key={step} className={'rounded-full px-3 py-2 '+(index===(orderMessage?2:1)?'bg-emerald-900 text-white':'bg-emerald-50')}>{step}</li>)}
              </ol>
              <p className="text-sm font-extrabold uppercase tracking-[0.2em] text-emerald-800">
                Order Details
              </p>
              <h1 className="mt-2 text-3xl font-black text-slate-900 sm:text-4xl">
                {orderMessage?'Review your order':'Review delivery availability'}
              </h1>
              <p className="mt-3 text-slate-600">
                {paid?'Payment received.':options?.accepting?'Verify delivery before paying.':'Quotes only. Prepaid orders are currently unavailable.'}
              </p>
            </div>
            {orderMessage && (
              <div className="mt-6 flex items-start gap-3 rounded-2xl border border-green-200 bg-green-50 p-4 text-green-800">
                <CheckCircle2
                  size={22}
                  className="mt-0.5 shrink-0"
                />
                <div className="min-w-0 break-words font-semibold">
                  {orderMessage}
                  {!paid && (options.accepting?' Verify your mobile to continue.':' Quote only. Checkout is unavailable. No order or payment was created.')}
                  <p className="mt-2">{options?.areas?.find(a=>a.id===area)?.name} &middot; {request.deliveryAddress}</p>
                  <p>GPS captured for delivery &middot; {placedOrderItems.reduce((n,i)=>n+(i.extra?0:i.quantity),0)} tiffins</p>
                  <button type="button" className="block underline" onClick={()=>{setPaid(false);setOrderMessage("");}}>Edit details</button>
                </div>
              </div>
            )}
            {orderMessage&&(trackingStarted||options?.accepting)&&request&&<GuestPayment onTracking={()=>setTrackingStarted(true)} request={request} policy={options?.policyText} paid={paid} onPaidChange={setPaid}/>}
            {orderMessage&&!trackingStarted&&<button type="button" className="mt-4 underline" onClick={()=>{setRequest(null);setOrderMessage('');booking.refresh()}}>Review delivery details or change date</button>}
            {orderError && (
              <div className="mt-6 rounded-2xl border border-red-200 bg-red-50 p-4 font-semibold text-red-700">
                {orderError}
              </div>
            )}
            {!orderMessage && (
              <>
                <div className="mt-8 grid gap-5 md:grid-cols-2">
                  <div>
                    <label
                      htmlFor="website-order-customer-name"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Customer Name *
                    </label>
                    <input
                      id="website-order-customer-name"
                      type="text"
                      value={orderForm.customerName}
                      onChange={(event) =>
                        setOrderForm((prev) => ({
                          ...prev,
                          customerName: event.target.value,
                        }))
                      }
                      placeholder="Enter your full name"
                      className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                  </div>
                  <div>
                    <label
                      htmlFor="website-order-mobile"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Mobile Number *
                    </label>
                    <input
                      id="website-order-mobile"
                      type="tel"
                      inputMode="numeric"
                      value={orderForm.mobileNumber}
                      onChange={(event) =>
                        setOrderForm((prev) => ({
                          ...prev,
                          mobileNumber: event.target.value,
                        }))
                      }
                      placeholder="Enter mobile number"
                      className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                  </div>
                  <div>
                    <label
                      htmlFor="website-order-email"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Email
                    </label>
                    <input
                      id="website-order-email"
                      type="email"
                      value={orderForm.email}
                      onChange={(event) =>
                        setOrderForm((prev) => ({
                          ...prev,
                          email: event.target.value,
                        }))
                      }
                      placeholder="Enter email address (optional)"
                      className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                  </div>
                  <div>
                    <label
                      htmlFor="website-order-date"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Order Date *
                    </label>
                    <input min={options?.today} max={options?.tomorrow}
                      id="website-order-date"
                      type="date"
                      value={day}
                      onChange={event=>{if(event.target.value)setDay(event.target.value)}}
                      className="w-full rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                  </div>
                  <label className="md:col-span-2 font-bold">Select Delivery Area *
                    <select required className="mt-2 w-full rounded-xl border p-3" value={area} onChange={event=>{setArea(event.target.value);setGps(null);setOrderForm(prev=>({...prev,deliveryAddress:''}));}}>
                      <option value="">Choose area</option>
                      {options?.areas?.map(a=><option key={a.id} value={a.id}>{a.name}</option>)}
                      <option value="other">Other Area</option>
                    </select>
                  </label>
                  {area==='other'&&<p role="alert">Sorry! We do not deliver to your area currently.</p>}
                  {area&&area!=='other'&&<div className="md:col-span-2">
                    <label
                      htmlFor="website-order-address"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Full Delivery Address *
                    </label>
                    <textarea
                      id="website-order-address"
                      rows={3}
                      value={orderForm.deliveryAddress}
                      onChange={(event) =>
                        {setGps(null);setOrderForm(prev=>({...prev,deliveryAddress:event.target.value}));}
                      }
                      placeholder="Flat, building, road, society and landmark"
                      className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                    <p className="my-2 text-sm">Capture your current position for delivery. Staff will review it with your address.</p>
                    <button type="button" disabled={!orderForm.deliveryAddress.trim()} onClick={fetchLocation} className="rounded-xl border p-3 font-bold disabled:opacity-50">Fetch Current Location *</button>
                    {located&&<p>Location captured · accuracy {Math.ceil(gps.accuracy)} m</p>}
                  </div>}
                  <div className="md:col-span-2">
                    <label
                      htmlFor="website-order-instructions"
                      className="mb-2 block text-sm font-bold text-slate-700"
                    >
                      Special Instructions
                    </label>
                    <textarea
                      id="website-order-instructions"
                      rows={3}
                      value={orderForm.specialInstructions}
                      onChange={(event) =>
                        setOrderForm((prev) => ({
                          ...prev,
                          specialInstructions: event.target.value,
                        }))
                      }
                      placeholder="Any special instructions (optional)"
                      className="w-full resize-y rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                    />
                  </div>
                </div>
                <div className="mt-7 flex justify-end">
                  <button
                    type="button"
                    onClick={handleOrderSubmit}
                    disabled={orderSubmitting||!located||!!booking.problem}
                    className="inline-flex items-center gap-2 rounded-xl bg-emerald-800 px-7 py-3.5 font-black text-white shadow-lg transition hover:bg-emerald-900 disabled:cursor-not-allowed disabled:opacity-60"
                  >
                    {orderSubmitting && (
                      <Loader2
                        size={18}
                        className="animate-spin"
                      />
                    )}
                    {orderSubmitting
                      ? "Processing..."
                      : "Review quote"}
                  </button>
                </div>
              </>
            )}
          </div>
          <aside className="h-fit rounded-3xl border border-slate-200 bg-white p-6 shadow-sm lg:sticky lg:top-24">
            <div className="flex items-center gap-3">
              <ShoppingCart
                size={22}
                className="text-emerald-800"
              />
              <h2 className="text-xl font-black text-slate-900">
                Order Summary
              </h2>
            </div>
            <div className="mt-6 space-y-4">
              {(orderMessage ? placedOrderItems : cartItems).map((item) => (
                <div
                  key={`${item.menuItemId}-${item.mealType}`}
                  className="flex items-start justify-between gap-4 border-b border-slate-100 pb-4"
                >
                  <div>
                    <p className="font-bold text-slate-900">
                      {item.name}
                    </p>
                    <p className="mt-1 text-sm text-slate-500">
                      {item.mealType} × {item.quantity}
                    </p>
                  </div>
                  <p className="whitespace-nowrap font-black text-slate-900">
                    ₹
                    {(
                      Number(item.price) *
                      Number(item.quantity)
                    ).toFixed(2)}
                  </p>
                </div>
              ))}
            </div>
            <div className="mt-6 flex items-center justify-between border-t border-slate-200 pt-5">
              <span className="font-bold text-slate-600">
                Total
              </span>
              <span className="text-2xl font-black text-blue-700">
                ₹{(orderMessage ? placedOrderTotal : cartTotal).toFixed(2)}
              </span>
            </div>
          </aside>
        </div>
      </div>
    </div>
  );
}
