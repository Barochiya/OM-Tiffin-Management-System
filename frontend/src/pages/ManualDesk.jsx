import {useEffect,useRef,useState} from "react";
import {Box,PackagePlus,Search,Plus,Trash2,FileCheck2,UserRound,Wallet,ArrowLeft,ChevronRight,ReceiptText,Pencil,Check} from "lucide-react";
import api from "../services/api";
import {calculate,convert,family,paise,rupees,unitKey,units} from "./manualPricing";
import "./manual-desk.css";

const now=()=>new Date(Date.now()+19800000).toISOString().slice(0,16);
const row=(pricing="item")=>({description:"",quantity:"1",baseUnit:"piece",unit:"piece",rate:"",pricing,meal:"Special / Bulk",mode:"quantity",included:[]});
const blankPay=()=>({date:now(),method:"Cash",verified:false,advance:false});
const unitNames={kg:"Kilogram (kg)",g:"Gram (g)",L:"Litre (L)",ml:"Millilitre (ml)"};
const display=u=>unitNames[u]||u.charAt(0).toUpperCase()+u.slice(1);
const suitable=p=>p.active!==false&&(!p.validFrom||p.validFrom.slice(0,10)<=now().slice(0,10))&&(!p.validUntil||p.validUntil.slice(0,10)>=now().slice(0,10));
const match=(v,q)=>v.toLowerCase().includes(q.toLowerCase().trim());
function Caption({icon:Icon,children}){return <h2 className="md-title"><Icon size={18}/>{children}</h2>}
function Fields({v,set,list}){
  return list.map(([key,title,type="text",required=false])=><label key={key}>{title}
    <input type={type} required={required} maxLength={key==="address"?1500:key==="reference"?100:200} value={v[key]??""}
      {...(type==="number"?{min:0,step:"0.01"}:{})} onChange={e=>set({...v,[key]:e.target.value})}/></label>);
}
function Unit({value,change,allowed=units}){
  const [open,toggle]=useState(false),[query,search]=useState("");
  return <div className="md-unit" onKeyDown={e=>{if(e.key==="Escape")toggle(false)}} onBlur={e=>{if(!e.currentTarget.contains(e.relatedTarget))toggle(false)}}>
    <span>Unit</span><button type="button" aria-label={"Unit "+value} aria-expanded={open} onClick={()=>{search("");toggle(!open)}}>{value||"Select unit"} ▾</button>
    {open&&<div className="md-options">
      <input autoFocus aria-label="Search units" placeholder="Search units" value={query} maxLength={40} onChange={e=>search(e.target.value)} onKeyDown={e=>{if(e.key==="Enter"){e.preventDefault();e.currentTarget.nextElementSibling?.click()}}}/>
      {allowed.filter(u=>match(display(u),query)).map(u=><button key={u} type="button" onClick={()=>{toggle(false);change(u)}}>{display(u)}</button>)}
      {allowed===units&&<button type="button" disabled={!query.trim()} onClick={()=>{toggle(false);change(unitKey(query))}}>Other / Custom {query.trim()||"· type above"}</button>}
    </div>}
  </div>
}
function PaymentFields({pay,set,limit,full=false}){
  return <div className="md-pay">
    <div className="md-grid">
      <label>Received (₹)<input required type="number" readOnly={full} min="0.01" step="0.01" max={limit/100} value={full?(limit/100).toFixed(2):pay.amount??""} onChange={e=>set({...pay,amount:e.target.value,verified:false})}/></label>
      <label>Method<select value={pay.method} onChange={e=>set({...pay,method:e.target.value,reference:"",verified:false})}>{["Cash","UPI","Bank Transfer","Card"].map(x=><option key={x}>{x}</option>)}</select></label>
      <Fields v={pay} set={v=>set({...v,verified:false})} list={[["date","Received at · IST","datetime-local",true],["reference",pay.method==="Cash"?"Reference (optional)":"Transaction reference","text",pay.method!=="Cash"],["notes","Payment notes"]]}/>
    </div>
    <label className="md-check"><input type="checkbox" required checked={!!pay.verified} onChange={e=>set({...pay,verified:e.target.checked})}/>I verified receipt of {rupees(full?limit:paise(pay.amount))}</label>
    <label className="md-check"><input type="checkbox" checked={!!pay.notify} onChange={e=>set({...pay,notify:e.target.checked})}/>Consent verified. Send one WhatsApp confirmation with PDF after payment. Charges may apply.</label>
  </div>
}
export function RecordPayment({order,payment,setPayment,save,busy}){
  const n=paise(payment.amount),left=order.due-(n||0);
  return <form className="md-panel" onSubmit={e=>{e.preventDefault();if(n&&left>=0&&payment.verified)save("payment",{payment})}}>
    <Caption icon={Wallet}>Record payment</Caption><strong>{order.details.name} · {order.invoice}</strong>
    <div className="md-grid">{[["Invoice total",order.details.total],["Received",order.received],["Outstanding",order.due]].map(([t,v])=><div className="md-metric" key={t}>{t}<b>{rupees(v)}</b></div>)}</div>
    <button type="button" onClick={()=>setPayment({...payment,amount:(order.due/100).toFixed(2),verified:false})}>Use full balance</button>
    <PaymentFields pay={payment} set={setPayment} limit={order.due}/>
    <label className="md-check"><input type="checkbox" checked={!!payment.advance} onChange={e=>setPayment({...payment,advance:e.target.checked})}/>Record as advance</label>
    <p className="md-balance" aria-live="polite">{left<0?"Payment exceeds balance":left===0?"Full settlement":n?"Partial payment · "+rupees(left)+" remaining":"Enter the amount actually received."}</p>
    <button className="so-primary" disabled={busy||!payment.verified||!n||left<0}>{busy?"Recording...":"Record payment"}</button>
    <button type="button" onClick={()=>setPayment(null)}>Cancel</button>
  </form>
}
function Products({products,reload,close}){
  const [edit,set]=useState(null),[q,search]=useState(""),[filter,scope]=useState("All"),[busy,saving]=useState(false),[error,fail]=useState("");
  const lock=useRef(false);
  const rows=products.filter(p=>match(p.name+" "+(p.category||""),q)&&(filter==="All"||(filter==="Seasonal"?p.validFrom||p.validUntil:filter==="Active"?p.active!==false:p.active===false)));
  async function persist(e){
    e.preventDefault();if(lock.current)return;
    if(!paise(edit.price)||edit.price>1000000||!edit.name.trim()||!edit.unit.trim())return fail("Check the product name, rate and unit.");
    lock.current=true;saving(true);fail("");
    try{
      const body={...edit,price:Number(edit.price)};delete body.photo;
      if(edit._id)await api.put("/website-menu/"+edit._id,body);else await api.post("/website-menu",body);
      set(null);await reload();
    }catch(err){fail(err.response?.data?.message||"Refresh the catalogue before retrying.")}
    finally{lock.current=false;saving(false)}
  }
  return <section className="md-panel">
    <div className="md-inline"><Caption icon={Box}>Manage products</Caption><button type="button" onClick={close} disabled={busy}>Back to billing</button></div>
    {error&&<p role="alert">{error}</p>}
    {edit?<form onSubmit={persist}>
      <p>{edit._id?"Edit shared product · saved invoices retain their prices":"New catalogue item · hidden from the public menu by default"}</p>
      <div className="md-grid">
        <Fields v={edit} set={set} list={[["name","Product name","text",true],["category","Category"],["price","Selling price (₹)","number",true]]}/>
        <Unit value={edit.unit} change={unit=>set({...edit,unit})}/>
        <label>Meal<select value={edit.mealType} onChange={e=>set({...edit,mealType:e.target.value})}>{["Both","Lunch","Dinner"].map(x=><option key={x}>{x}</option>)}</select></label>
        <Fields v={edit} set={set} list={[["validFrom","Season start","date"],["validUntil","Season end","date"]]}/>
      </div>
      <label className="md-check"><input type="checkbox" checked={edit.active!==false} onChange={e=>set({...edit,active:e.target.checked})}/>Active product</label>
      {edit._id&&<label className="md-check"><input type="checkbox" required/>I approve this shared catalogue update{edit.isAvailable?", including the website menu":""}.</label>}
      <button className="so-primary" disabled={busy}>{busy?"Saving...":"Save product"}</button><button type="button" disabled={busy} onClick={()=>set(null)}>Cancel</button>
    </form>:<>
    <div className="md-inline"><input placeholder="Search products or categories" aria-label="Search products" value={q} onChange={e=>search(e.target.value)}/>
    <select aria-label="Product status" value={filter} onChange={e=>scope(e.target.value)}>{["All","Active","Inactive","Seasonal"].map(x=><option key={x}>{x}</option>)}</select>
    <button type="button" className="so-primary" onClick={()=>set({name:"",unit:"piece",mealType:"Both",itemKind:"extra",isAvailable:false,active:true})}><Plus size={16}/>Add product</button></div>
    {!rows.length&&<p>No matching products.</p>}
    {rows.map(p=><button type="button" className="md-product" key={p._id} onClick={()=>set({...p,unit:p.unit||"piece",validFrom:p.validFrom?.slice(0,10)||"",validUntil:p.validUntil?.slice(0,10)||""})}>
      <span>{p.name}<small>{p.category||p.mealType} · {p.active===false?"Inactive":p.validFrom||p.validUntil?"Seasonal":"Active"}</small></span><strong>{rupees(paise(p.price))} / {p.unit||"unit"}</strong><Pencil size={16}/></button>)}
    </>}
  </section>
}
export default function ManualDesk({initial,customers,save,busy,close,manage=false}){
  const [d,set]=useState(()=>({...initial,items:[row()]})),[products,stock]=useState([]),[editing,manager]=useState(manage);
  const [pay,setPay]=useState(null),[preview,show]=useState(false),[error,fail]=useState(""),[query,search]=useState(""),[who,find]=useState("");
  const [loading,wait]=useState(true);
  async function reload(){
    wait(true);
    try{stock((await api.get("/website-menu",{timeout:15000})).data.data)}
    catch{fail("Catalogue unavailable. Retry or enter a custom item.");stock([])}
    finally{wait(false)}
  }
  useEffect(()=>{reload()},[]);
  const calc=calculate(d),total=calc.total;
  function change(next){set(next);fail("");if(pay?.verified||pay?.notify)setPay({...pay,verified:false,notify:false})}
  const items=rows=>change({...d,items:rows});
  const suggestions=products.filter(p=>suitable(p)&&match(p.name+" "+(p.category||""),query)).slice(0,8);
  function select(p){
    const base=unitKey(p.unit||"piece");
    const next={...row(),productId:p._id,productRevision:p.revision??0,description:p.name,rate:String(p.price),unit:base,baseUnit:base};
    const i=d.items.findIndex(r=>!r.description&&!r.rate&&!r.included.length);
    items(i<0?[...d.items,next]:d.items.map((r,j)=>j===i?next:r));search("");
  }
  const summary=[["Items",calc.subtotal],["Delivery",calc.delivery],["Other charges",calc.other],["Discount",-calc.deduction],["Grand total",total],["Received",pay?.verified?total:0],["Outstanding",pay?.verified?0:total]];
  const body={...d,delivery:d.delivery||0,other:d.other||0,discount:d.discount||0,pricingVersion:2,menuConfirmed:true,total,items:d.items.map((r,i)=>({...r,quantity:calc.items[i].quantity,linePaise:calc.items[i].linePaise}))};
  const jump=()=>document.querySelector(".md-desk")?.scrollIntoView({block:"start"});
  if(editing)return <Products products={products} reload={reload} close={manage?close:()=>manager(false)}/>;
  if(preview)return <section className="md-panel md-preview">
    <Caption icon={FileCheck2}>Invoice preview</Caption><small>OM Tiffin Service · Number assigned on finalization</small>
    <h2>{d.name}</h2><p>{d.mobile} · {d.address}</p>
    {[d.company,d.businessDetails,d.email,d.eventAt?.replace("T"," "),d.event,d.terms,d.notes].filter(Boolean).map((v,i)=><p key={i}>{v}</p>)}
    {body.items.map((r,i)=><div className="md-preview-line" key={i}><div><strong>{r.description}</strong><p>{r.quantity} {r.unit} · {rupees(paise(r.rate))} / {r.baseUnit} · {r.meal}</p>{r.included.map((part,j)=><p key={j}>{part.description} × {part.quantity} {part.unit} per package</p>)}</div><b>{rupees(r.linePaise)}</b></div>)}
    {summary.map(([k,v])=><div className="md-pair" key={k}><span>{k}</span><strong>{rupees(v)}</strong></div>)}
    <p className="md-balance">{pay?"Paid · "+pay.method+" · "+pay.date.replace("T"," ")+" IST "+(pay.reference||""):"Unpaid · No automatic message"}</p>
    {pay?.notify&&<p>Send a WhatsApp confirmation and PDF to {d.mobile} after saving.</p>}
    <button disabled={busy} onClick={()=>show(false)}><ArrowLeft size={15}/>Edit invoice</button>
    <button className="so-primary" disabled={busy} onClick={()=>save("bill",{details:body,...(pay?{payment:{...pay,amount:(total/100).toFixed(2)}}:{})})}>{busy?"Finalizing...":"Finalize invoice"}</button>
  </section>;
  return <form className="md-desk" onSubmit={e=>{
    e.preventDefault();
    if(!total||d.items.some(r=>r.pricing==="package"&&!r.included.length))return fail("Check the invoice amounts and package contents.");
    if(pay&&!pay.verified)return fail("Confirm the received payment.");
    show(true);jump();
  }}>
    <div className="md-stack">
      <section className="md-panel"><Caption icon={UserRound}>Customer details</Caption>
        <div className="md-grid"><label>Find customer<input type="search" placeholder="Name or mobile" value={who} onChange={e=>find(e.target.value)}/></label>
        <label>Customer<select value={d.customerId||""} onChange={e=>{const c=customers.find(x=>x._id===e.target.value);change({...d,customerId:c?._id||"",name:c?.customerName||"",mobile:c?.phone||"",address:c?.address||"",email:c?.email||""})}}>
          <option value="">One-time customer</option>{customers.filter(c=>c._id===d.customerId||match(c.customerName+" "+c.phone,who)).map(c=><option key={c._id} value={c._id}>{c.customerName} · {c.phone}</option>)}
        </select></label></div>
        <div className="md-grid"><Fields v={d} set={change} list={[["name","Customer name","text",true],["mobile","Mobile number","tel",true],["address","Address","text",true]]}/></div>
        <details><summary>Additional details</summary><div className="md-grid">
          <Fields v={d} set={change} list={[["email","Email","email"],["company","Company"],["businessDetails","Business details"],["event","Delivery instructions"],["eventAt","Event time · IST","datetime-local"],["terms","Terms and conditions"],["notes","Additional notes"]]}/>
        </div></details>
      </section>
      <section className="md-panel">
        <div className="md-inline"><Caption icon={PackagePlus}>Invoice items</Caption><button type="button" onClick={()=>manager(true)}>Manage products</button></div>
        <label className="md-search"><Search size={17}/><input type="search" placeholder="Find an item or category" aria-label="Find an item" value={query} onChange={e=>search(e.target.value)} onKeyDown={e=>{if(e.key==="Enter"){e.preventDefault();if(suggestions.length&&d.items.length<100)select(suggestions[0])}}}/></label>
        <div className="md-chips">{loading?"Loading catalogue...":suggestions.map(p=><button key={p._id} type="button" disabled={d.items.length>=100} onClick={()=>select(p)}>{p.name} <b>{rupees(paise(p.price))}</b></button>)}
          {!loading&&!suggestions.length&&<span>No matching products. <button type="button" onClick={reload}>Reload catalogue</button></span>}</div>
        {d.items.map((r,i)=>{
          const update=patch=>items(d.items.map((a,j)=>j===i?{...a,...patch}:a)),result=calc.items[i],byAmount=r.mode==="amount";
          const choices=family(r.baseUnit);
          const choose=unit=>{
            try{
              if(!r.productId&&!r.rate){
                if(choices&&choices===family(unit)&&r.quantity)return update({baseUnit:unit,unit,quantity:convert(r,unit)});
                return update({baseUnit:unit,unit});
              }
              if(unit===r.unit)return;
              update({unit,quantity:convert({...r,quantity:result.quantity||r.quantity},unit)});
            }catch(e){fail(e.message+" Clear a custom rate to change the base unit.")}
          };
          return <article key={i} className="md-line">
            <div className="md-item-top"><b>{String(i+1).padStart(2,"0")}</b>
              <label>Item name<input required value={r.description} placeholder="Item or package" onChange={e=>update({description:e.target.value,productId:""})}/></label>
              <label>Pricing<select disabled={!!r.included.length} value={r.pricing} onChange={e=>{
                try{
                  const pricing=e.target.value,unit=pricing==="package"?r.baseUnit:r.unit;
                  update({pricing,mode:"quantity",unit,quantity:convert({...r,quantity:result.quantity||r.quantity},unit)});
                }catch(e){fail(e.message)}
              }}><option value="item">Individual</option><option value="package">Package</option><option value="extra">Extra</option></select></label>
              <label>Meal<select value={r.meal} onChange={e=>update({meal:e.target.value})}>{["Special / Bulk","Lunch","Dinner"].map(m=><option key={m}>{m}</option>)}</select></label>
              <button type="button" aria-label={"Remove item "+(i+1)} onClick={()=>items(d.items.length===1?[row()]:d.items.filter((_,j)=>i!==j))}><Trash2 size={16}/></button>
            </div>
            <div className="md-item-bottom">
              <label>Bill by<select value={r.mode} disabled={r.pricing==="package"} onChange={e=>{
                const mode=e.target.value,unit=mode==="amount"?({kg:"g",L:"ml",dozen:"piece"}[r.baseUnit]||r.unit):r.unit;
                update({mode,unit,quantity:result.quantity||r.quantity,requested:result.linePaise?(result.linePaise/100).toFixed(2):""});
              }}><option value="quantity">Quantity</option><option value="amount">Amount</option></select></label>
              <label>{byAmount?"Amount (₹)":"Quantity"}<input type="number" step={byAmount?"0.01":"0.001"} min={byAmount?"0.01":"0.001"} required value={byAmount?r.requested:r.quantity} onChange={e=>update({[byAmount?"requested":"quantity"]:e.target.value})}/></label>
              <Unit value={r.unit} change={choose} allowed={r.productId||r.rate?choices&&r.pricing!=="package"?Object.keys(choices):[r.baseUnit]:units}/>
              <label>Rate / {r.baseUnit}<input type="number" required step="0.01" min="0.01" value={r.rate} onChange={e=>update({rate:e.target.value})}/></label>
              <div className="md-line-total" aria-live="polite">{byAmount&&result.quantity?result.quantity+" "+r.unit:rupees(result.linePaise)}<small>{result.per}</small></div>
            </div>
            {r.rate&&result.error&&<p role="alert">{result.error}</p>}
            {r.pricing==="package"&&<div className="md-package">
              {r.included.map((part,j)=><div key={j} className="md-grid"><Fields v={part} set={v=>update({included:r.included.map((a,k)=>k===j?v:a)})} list={[["description","Included item","text",true],["quantity","Per package","number",true],["unit","Unit","text",true]]}/>
                <button type="button" onClick={()=>update({included:r.included.filter((_,k)=>j!==k)})}>Remove component</button></div>)}
              <button type="button" disabled={r.included.length>=40} onClick={()=>update({included:[...r.included,{quantity:1,unit:"piece",description:""}]})}>+ Include item</button></div>}
          </article>
        })}
        {["item","extra"].map(k=><button key={k} type="button" disabled={d.items.length>=100} onClick={()=>items([...d.items,row(k)])}><Plus size={16}/>Add {k}</button>)}
      </section>
      <section className="md-panel"><details open={!!(d.delivery||d.other||d.discount)||undefined}><summary>Charges and discount</summary>
        <div className="md-grid"><Fields v={d} set={change} list={[["delivery","Delivery (₹)","number"],["other","Other charges (₹)","number"],["discount","Discount","number"]]}/><label>Discount type<select value={d.discountType} onChange={e=>change({...d,discountType:e.target.value})}><option value="fixed">Fixed (₹)</option><option value="percent">Percentage</option></select></label></div>
      </details></section>
    </div>
    <aside className="md-panel md-totals"><Caption icon={ReceiptText}>Invoice summary</Caption>
      {summary.map(([k,v])=><div className="md-pair" key={k}><span>{k}</span><strong>{rupees(v)}</strong></div>)}
      <p className="md-sub">Payment status</p><div className="md-switch">{["Unpaid","Paid"].map((v,i)=><button type="button" key={v} aria-pressed={!!pay===!!i} onClick={()=>setPay(i?blankPay():null)}>{!!pay===!!i&&<Check size={16}/>}{v}</button>)}</div>
      {pay?<PaymentFields pay={pay} set={setPay} limit={total||0} full/>:<p className="md-note">Record partial payments after invoicing. No automatic message.</p>}
      {error&&<p role="alert">{error}</p>}
      <button className="so-primary" disabled={busy||!total||!!pay&&!pay.verified}>Preview invoice <ChevronRight size={17}/></button>
    </aside>
  </form>
}