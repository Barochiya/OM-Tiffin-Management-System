import {useCallback,useEffect,useRef,useState} from "react";
import {Archive,ArchiveRestore,CalendarDays,ChefHat,Pencil,Plus,ReceiptText,Trash2,UserRound} from "lucide-react";
import api from "../services/api";
import {confirmAction} from "../services/notifications";
import {paise,rupees} from "./manualPricing";
import {blankDish,blankExtra,cateringTotals,fromPackage,lineTotal,meals,whole} from "./cateringMath";
import logo from "../assets/logo.png";
import "./manual-desk.css";
import "./catering.css";

const allMeals=[...meals,"Special / Bulk"];
const optional=value=>value==null||value===0?"":String(value);
const reason=(error,text)=>error.response?.data?.message||text;
function Caption({icon:Icon,children}){return <h2 className="md-title"><Icon size={18}/>{children}</h2>}
function Input({label,value,set,wide,...props}){return <label className={wide?"ct-wide":undefined}>{label}<input value={value??""} onChange={e=>set(e.target.value)} {...props}/></label>}
function Area({label,value,set,max=1500}){return <label className="ct-wide">{label}<textarea rows="2" maxLength={max} value={value??""} onChange={e=>set(e.target.value)}/></label>}
function MealSelect({value,set}){return <label>Meal type<select value={value} onChange={e=>set(e.target.value)}>{allMeals.map(m=><option key={m}>{m}</option>)}</select></label>}

function Included({rows,set}){
  const change=(i,patch)=>set(rows.map((r,j)=>i===j?{...r,...patch}:r));
  return <div className="ct-included"><strong>Included items <small>part of the plate price, not charged separately</small></strong>
    {rows.map((r,i)=><div className="ct-part" key={i}>
      <Input label="Item" list="ct-products" required maxLength={100} value={r.description} set={description=>change(i,{description})}/>
      <Input label="Quantity" type="number" min="1" max="100000" step="1" required value={r.quantity} set={quantity=>change(i,{quantity})}/>
      <Input label="Unit" list="ct-units" maxLength={40} value={r.unit} set={unit=>change(i,{unit})}/>
      <button type="button" className="ct-remove" aria-label={"Remove included item "+(i+1)} onClick={()=>set(rows.filter((_,j)=>i!==j))}><Trash2 size={15}/></button>
    </div>)}
    <button type="button" disabled={rows.length>=40} onClick={()=>set([...rows,{description:"",quantity:1,unit:"portion"}])}><Plus size={15}/>Add included item</button>
  </div>;
}
function Lists({products}){return <><datalist id="ct-products">{products.map(p=><option key={p._id} value={p.name}/>)}</datalist><datalist id="ct-units">{["portion","piece","bowl","glass","plate","kg","litre"].map(u=><option key={u} value={u}/>)}</datalist></>}
function useCatalogue(){
  const [products,set]=useState([]);
  useEffect(()=>{api.get("/website-menu",{timeout:15000}).then(r=>set((r.data.data||[]).filter(p=>p.active!==false&&!p.archivedAt))).catch(()=>{});},[]);
  return products;
}
function usePackages(){
  const [packages,set]=useState([]),[state,mark]=useState("loading");
  const reload=useCallback(()=>api.get("/catering-packages",{timeout:15000}).then(r=>{set(r.data.data||[]);mark("ready");}).catch(()=>mark("failed")),[]);
  useEffect(()=>{reload();},[reload]);
  return {packages,state,reload};
}

export function CateringPackages(){
  const {packages,state,reload}=usePackages(),products=useCatalogue();
  const [edit,setEdit]=useState(null),[view,setView]=useState("Active"),[search,setSearch]=useState(""),[busy,setBusy]=useState(false),[error,setError]=useState(""),[notice,setNotice]=useState("");
  const lock=useRef(false),request=useRef(null);
  const rows=packages.filter(p=>(view==="Archived"?p.archivedAt:!p.archivedAt&&(view==="All"||p.active===(view==="Active")))&&p.name.toLowerCase().includes(search.trim().toLowerCase()));
  async function send(body,text){
    if(lock.current)return;
    lock.current=true;setBusy(true);setError("");setNotice("");
    try{
      const signature=JSON.stringify(body);
      if(request.current?.signature!==signature)request.current={signature,id:crypto.randomUUID()};
      await api.post("/catering-packages",{...body,requestId:request.current.id},{timeout:20000});
      request.current=null;setEdit(null);setNotice(text);await reload();
    }catch(e){setError(reason(e,"Save unconfirmed. Reload before retrying."));}
    finally{lock.current=false;setBusy(false);}
  }
  async function move(p,action){
    if(await confirmAction((action==="archive"?"Archive ":"Restore ")+p.name+"? Issued quotations and invoices do not change."))send({action,id:p._id,revision:p.revision},p.name+(action==="archive"?" archived.":" restored."));
  }
  return <section className="md-panel">
    <Lists products={products}/>
    <div className="md-inline"><Caption icon={ChefHat}>Catering packages</Caption></div>
    <p className="md-note">Edits apply to new documents only. Issued quotations and invoices keep their own contents and price.</p>
    {notice&&<p role="status" className="md-balance">{notice}</p>}{error&&<p role="alert">{error}</p>}
    {state==="failed"&&<p role="alert">Packages could not be loaded. <button type="button" onClick={reload}>Retry</button></p>}
    {edit?<form onSubmit={e=>{e.preventDefault();send({action:"save",id:edit._id||"",revision:edit.revision,name:edit.name,meal:edit.meal,price:String(edit.price),description:edit.description,included:edit.included,active:edit.active},"Package saved.");}}>
      <div className="md-grid">
        <Input label="Package name" required maxLength={120} value={edit.name} set={name=>setEdit({...edit,name})}/>
        <MealSelect value={edit.meal} set={meal=>setEdit({...edit,meal})}/>
        <Input label="Default price per plate (₹)" type="number" required min="0.01" step="0.01" value={edit.price} set={price=>setEdit({...edit,price})}/>
        <Area label="Description (optional)" value={edit.description} set={description=>setEdit({...edit,description})} max={500}/>
      </div>
      <Included rows={edit.included} set={included=>setEdit({...edit,included})}/>
      <label className="md-check"><input type="checkbox" checked={edit.active} onChange={e=>setEdit({...edit,active:e.target.checked})}/>Active, available for new quotations and invoices</label>
      <button className="so-primary" disabled={busy}>{busy?"Saving...":"Save package"}</button><button type="button" disabled={busy} onClick={()=>setEdit(null)}>Cancel</button>
    </form>:<>
      <div className="md-inline"><input type="search" aria-label="Search packages" placeholder="Search packages" value={search} onChange={e=>setSearch(e.target.value)}/>
        <select aria-label="Package status" value={view} onChange={e=>setView(e.target.value)}>{["Active","Inactive","All","Archived"].map(v=><option key={v}>{v}</option>)}</select>
        <button type="button" className="so-primary" onClick={()=>{setNotice("");setError("");setEdit({name:"",meal:"Lunch",price:"",description:"",included:[],active:true});}}><Plus size={16}/>Add package</button></div>
      {state==="ready"&&!rows.length&&<p>No {view==="All"?"":view.toLowerCase()+" "}packages.</p>}
      {rows.map(p=><article className="ct-package" key={p._id}><div><strong>{p.name}</strong><small>{p.meal} · {p.archivedAt?"Archived":p.active?"Active":"Inactive"}</small><p>{p.included.map(v=>v.description+(v.quantity>1?" × "+v.quantity:"")).join(", ")||"No included items"}</p></div>
        <b>{rupees(paise(p.price))} <small>per plate</small></b>
        <div>{p.archivedAt?<button type="button" disabled={busy} onClick={()=>move(p,"restore")}><ArchiveRestore size={15}/>Restore</button>:<>
          <button type="button" disabled={busy} onClick={()=>{setNotice("");setError("");setEdit({...p,description:p.description||""});}}><Pencil size={15}/>Edit</button>
          <button type="button" disabled={busy} onClick={()=>move(p,"archive")}><Archive size={15}/>Archive</button></>}</div></article>)}
    </>}
  </section>;
}

export function CateringForm({initial,customers,quotes,editing,save,busy}){
  const {packages,state,reload}=usePackages(),products=useCatalogue();
  const [d,setD]=useState(()=>({customerId:"",name:"",mobile:"",email:"",address:"",company:"",businessDetails:"",eventName:"",eventAt:"",location:"",eventMeals:[],terms:"",notes:"",validUntil:"",discountType:"fixed",...initial,
    guests:optional(initial?.guests),delivery:optional(initial?.delivery),serviceCharge:optional(initial?.serviceCharge),otherCharges:optional(initial?.otherCharges),discount:optional(initial?.discount),advanceRequired:optional(initial?.advanceRequired),
    items:initial?.items?.length?initial.items.map(r=>({...blankDish(),...r})):[blankDish()]}));
  const [preview,setPreview]=useState(false),[error,setError]=useState(""),[who,find]=useState("");
  const change=patch=>{setD(old=>({...old,...patch}));setError("");};
  const items=rows=>change({items:rows});
  const update=(i,patch)=>items(d.items.map((r,j)=>i===j?{...r,...patch}:r));
  const sums=cateringTotals(d),available=packages.filter(p=>p.active&&!p.archivedAt);
  const f=(key,label,props={})=><Input key={key} label={label} value={d[key]} set={value=>change({[key]:value})} {...props}/>;
  const money=(key,label)=>f(key,label,{type:"number",min:"0",step:"0.01"});
  function addPackage(id){
    const p=available.find(v=>v._id===id);if(!p)return;
    const row=fromPackage(p,whole(d.guests)?String(d.guests):""),blank=d.items.findIndex(r=>r.pricing!=="extra"&&!r.description&&!r.rate);
    items(blank<0?[...d.items,row]:d.items.map((r,i)=>i===blank?row:r));
  }
  function review(e){
    e.preventDefault();
    if(!sums.total)return setError("Check the plates, prices, charges and discount.");
    if(paise(d.advanceRequired||0)>sums.total)return setError("The advance cannot exceed the grand total.");
    setPreview(true);window.scrollTo(0,0);
  }
  const body={...d,orderType:"catering",menuConfirmed:true,total:sums.total,...(quotes?{}:{validUntil:undefined}),
    items:d.items.map(({description,quantity,unit,rate,pricing,meal,included,about,instructions,packageId})=>({description,quantity:whole(quantity),unit,rate:String(rate),pricing,meal,included:pricing==="extra"?[]:included,about,instructions,...(packageId?{packageId}:{})}))};
  const summary=[["Subtotal",sums.subtotal],["Transportation",sums.delivery],["Service charges",sums.service],["Other charges",sums.other],["Discount",-sums.deduction]].filter(([k,v])=>k==="Subtotal"||v);
  if(preview)return <section className="md-panel md-preview ct-preview">
    <div className="so-preview"><CateringPaper quotes={quotes} order={{details:{...body,...{subtotal:sums.subtotal,total:sums.total,deduction:sums.deduction}},payments:[],received:0,due:sums.total,quoteStatus:"Preview",paymentStatus:"Preview"}}/></div>
    {error&&<p role="alert">{error}</p>}
    <button type="button" disabled={busy} onClick={()=>setPreview(false)}>Back to edit</button>
    <button type="button" className="so-primary" disabled={busy} onClick={()=>save(editing?"edit":quotes?"quote":"bill",{details:body})}>{busy?"Saving...":quotes?"Save draft quotation":"Finalize catering invoice"}</button>
    <p className="md-note">{quotes?"A quotation does not create revenue, a payment or a balance.":"The invoice is issued as unpaid. Record payments after saving. No message is sent."}</p>
  </section>;
  return <form className="md-desk" onSubmit={review}>
    <Lists products={products}/>
    <div className="md-stack">
      <section className="md-panel"><Caption icon={UserRound}>Customer details</Caption>
        <div className="md-grid"><Input label="Find customer" type="search" placeholder="Name or mobile" value={who} set={find}/>
          <label>Customer<select value={d.customerId} onChange={e=>{const c=customers.find(x=>x._id===e.target.value);change({customerId:c?._id||"",name:c?.customerName||"",mobile:c?.phone||"",address:c?.address||"",email:c?.email||""});}}>
            <option value="">New or one-time customer</option>{customers.filter(c=>c._id===d.customerId||(c.customerName+" "+c.phone).toLowerCase().includes(who.trim().toLowerCase())).map(c=><option key={c._id} value={c._id}>{c.customerName} · {c.phone}</option>)}</select></label></div>
        <div className="md-grid">{f("name","Customer name",{required:true,maxLength:200,readOnly:!!d.customerId})}{f("mobile","Mobile number",{type:"tel",required:true,readOnly:!!d.customerId})}{f("email","Email (optional)",{type:"email"})}{f("company","Business / company (optional)",{maxLength:200})}{f("address","Billing address (optional)",{maxLength:200,wide:true})}</div>
      </section>
      <section className="md-panel"><Caption icon={CalendarDays}>Event details</Caption>
        <div className="md-grid">{f("eventName","Event name (optional)",{maxLength:200})}{f("eventAt","Event date and time (optional)",{type:"datetime-local"})}{f("guests","Expected guests (optional)",{type:"number",min:"1",step:"1"})}{quotes&&f("validUntil","Quotation valid until",{type:"date",required:true})}{f("location","Venue (optional)",{maxLength:200,wide:true})}</div>
        <fieldset className="ct-meals"><legend>Meals (optional)</legend>{meals.map(m=><label className="md-check" key={m}><input type="checkbox" checked={d.eventMeals.includes(m)} onChange={e=>change({eventMeals:meals.filter(x=>x===m?e.target.checked:d.eventMeals.includes(x))})}/>{m}</label>)}</fieldset>
      </section>
      <section className="md-panel"><Caption icon={ChefHat}>Dishes, packages and items</Caption>
        <div className="md-inline"><label className="ct-pick">Add a saved package<select value="" disabled={state!=="ready"||d.items.length>=100} onChange={e=>addPackage(e.target.value)}>
          <option value="">{state==="loading"?"Loading packages...":available.length?"Choose a package":"No active packages saved"}</option>{available.map(p=><option key={p._id} value={p._id}>{p.name} · {p.meal} · {rupees(paise(p.price))} per plate</option>)}</select></label>
          {state==="failed"&&<button type="button" onClick={reload}>Reload packages</button>}</div>
        {d.items.map((r,i)=>{const extra=r.pricing==="extra";return <article className="ct-line" key={i}>
          <div className="md-inline"><strong>{extra?"Chargeable item":"Dish / package"} {i+1}</strong><button type="button" className="ct-remove" aria-label={"Remove line "+(i+1)} disabled={d.items.length===1} onClick={()=>items(d.items.filter((_,j)=>i!==j))}><Trash2 size={15}/>Remove</button></div>
          <div className="md-grid">
            <Input label={extra?"Item name":"Dish or package name"} wide required maxLength={200} list="ct-products" value={r.description} set={description=>{const p=products.find(v=>v.name===description);update(i,{description,...(p&&!r.rate?{rate:String(p.price)}:{})});}}/>
            <MealSelect value={r.meal} set={meal=>update(i,{meal})}/>
            <Input label={extra?"Quantity":"Number of plates"} type="number" required min="1" max="100000" step="1" value={r.quantity} set={quantity=>update(i,{quantity})}/>
            {extra&&<Input label="Unit" required list="ct-units" maxLength={40} value={r.unit} set={unit=>update(i,{unit})}/>}
            <Input label={extra?"Rate (₹)":"Price per plate (₹)"} type="number" required min="0.01" step="0.01" value={r.rate} set={rate=>update(i,{rate})}/>
            <div className="md-line-total" aria-live="polite">{rupees(lineTotal(r))}<small>{whole(r.quantity)||0} × {rupees(paise(r.rate)||0)}</small></div>
          </div>
          {!extra&&<><Included rows={r.included} set={included=>update(i,{included})}/>
            <details open={!!(r.about||r.instructions)||undefined}><summary>Description and special instructions</summary><div className="md-grid"><Area label="Description" value={r.about} set={about=>update(i,{about})} max={500}/><Area label="Special instructions" value={r.instructions} set={instructions=>update(i,{instructions})} max={500}/></div></details></>}
        </article>;})}
        <button type="button" disabled={d.items.length>=100} onClick={()=>items([...d.items,{...blankDish(),quantity:whole(d.guests)?String(d.guests):""}])}><Plus size={16}/>Add dish or custom package</button>
        <button type="button" disabled={d.items.length>=100} onClick={()=>items([...d.items,blankExtra()])}><Plus size={16}/>Add chargeable item</button>
      </section>
      <section className="md-panel"><Caption icon={ReceiptText}>Charges and terms</Caption>
        <div className="md-grid">{money("delivery","Transportation (₹)")}{money("serviceCharge","Service charges (₹)")}{money("otherCharges","Other charges (₹)")}{money("discount",d.discountType==="percent"?"Discount (%)":"Discount (₹)")}
          <label>Discount type<select value={d.discountType} onChange={e=>change({discountType:e.target.value})}><option value="fixed">Fixed (₹)</option><option value="percent">Percentage</option></select></label>{quotes&&money("advanceRequired","Advance required (₹)")}
          <Area label="Terms and conditions" value={d.terms} set={terms=>change({terms})}/><Area label="Special instructions for the order" value={d.notes} set={notes=>change({notes})}/></div>
      </section>
    </div>
    <aside className="md-panel md-totals ct-totals"><Caption icon={ReceiptText}>Summary</Caption>
      {d.items.filter(r=>r.description).map((r,i)=><div className="md-pair" key={"i"+i}><span>{r.description}<small>{whole(r.quantity)||0} {r.unit==="plate"?"plates":r.unit}</small></span><strong>{rupees(lineTotal(r))}</strong></div>)}
      {summary.map(([k,v])=><div className="md-pair" key={k}><span>{k}</span><strong>{rupees(v)}</strong></div>)}
      <div className="md-pair ct-grand"><span>Grand total</span><strong>{rupees(sums.total)}</strong></div>
      <p className="md-note">Included items are not added to the total. No tax rule is configured.</p>
      {error&&<p role="alert">{error}</p>}
      <button className="so-primary" disabled={busy}>Preview {quotes?"quotation":"invoice"}</button>
    </aside>
  </form>;
}

const when=(value,options)=>new Date(value).toLocaleString("en-IN",{timeZone:"Asia/Kolkata",...options});
export function CateringPaper({order,quotes,contact}){
  const d=order.details,number=quotes?order.quotation:order.invoice,at=d.eventAt&&d.eventAt+"+05:30";
  const issued=quotes?order.createdAt:order.issuedAt;
  const date=v=>when(v,{day:"2-digit",month:"short",year:"numeric"});
  const event=[["Event",d.eventName],["Date",at&&date(at)],["Time",at&&when(at,{hour:"numeric",minute:"2-digit",hour12:true}).toUpperCase()],["Venue",d.location],["Guests",d.guests],["Meals",d.eventMeals?.join(", ")]].filter(([,v])=>v);
  const table=(title,rows,heads)=>rows.length>0&&<section><h3>{title}</h3><div className="ct-table" role="table" aria-label={title}>
    <div role="row" className="ct-head">{heads.map(h=><span role="columnheader" key={h}>{h}</span>)}</div>
    {rows.map((r,i)=><div role="row" key={i}><div role="cell"><strong>{r.description}</strong>{r.about&&<p>{r.about}</p>}
      {r.included?.length>0&&<><small>Included in each plate</small><ul>{r.included.map((v,j)=><li key={j}>{v.description}{(Number(v.quantity)>1||v.unit!=="portion")&&" × "+v.quantity+(v.unit==="portion"?"":" "+v.unit)}</li>)}</ul></>}
      {r.instructions&&<p>Special instructions: {r.instructions}</p>}</div>
      <span role="cell" data-label={heads[1]}>{r.pricing==="extra"?r.unit:r.meal}</span><span role="cell" data-label={heads[2]}>{r.quantity}</span><span role="cell" data-label={heads[3]}>{rupees(paise(r.rate))}</span><b role="cell" data-label={heads[4]}>{rupees(lineTotal(r))}</b></div>)}
  </div></section>;
  const totals=[["Subtotal",d.subtotal],["Transportation",paise(d.delivery||0)],["Service charges",paise(d.serviceCharge||0)],["Other charges",paise(d.otherCharges||0)],["Discount",-d.deduction]].filter(([k,v])=>k==="Subtotal"||v);
  const advance=order.payments.reduce((n,p)=>n+(p.advance?p.paise:0),0);
  return <article className="so-paper ct-paper">
    <header><img src={logo} alt="" width="60"/><div><strong>OM TIFFIN SERVICE</strong><p>{contact}</p></div><div><h2>{quotes?"Catering quotation":"Catering invoice"}</h2>{number}<p>{issued?date(issued):"Number and date are added when saved"}</p>{quotes?d.validUntil&&<p>Valid until {date(d.validUntil+"T12:00:00+05:30")}</p>:order.quotation&&<p>Quotation {order.quotation}</p>}</div></header>
    <div className="so-parties"><div><small>Customer</small><h3>{d.name}</h3>{[d.company,d.mobile,d.email,d.address].filter(Boolean).map((v,i)=><div key={i}>{v}</div>)}</div>
      {event.length>0&&<div><small>Event details</small>{event.map(([k,v])=><div key={k}><span className="ct-key">{k}</span> {v}</div>)}</div>}</div>
    <strong className="so-state">{quotes?(order.quoteStatus==="Converted to Bill"?"Converted to Invoice":order.quoteStatus):order.paymentStatus}</strong>
    {table("Menu & packages",d.items.filter(r=>r.pricing!=="extra"),["Dish / package","Meal","Plates","Price / plate","Amount"])}
    {table("Additional chargeable items",d.items.filter(r=>r.pricing==="extra"),["Item","Unit","Quantity","Rate","Amount"])}
    <dl>{totals.map(([k,v])=><div key={k}><dt>{k}</dt><dd>{rupees(v)}</dd></div>)}<div className="so-total"><dt>Grand total</dt><dd>{rupees(d.total)}</dd></div>
      {quotes?paise(d.advanceRequired||0)>0&&<div><dt>Advance required</dt><dd>{rupees(paise(d.advanceRequired))}</dd></div>:<>
        {advance>0&&<div><dt>Advance received</dt><dd>{rupees(advance)}</dd></div>}{order.received>advance&&<div><dt>Other payments received</dt><dd>{rupees(order.received-advance)}</dd></div>}
        <div><dt>Total received</dt><dd>{rupees(order.received)}</dd></div><div><dt>Outstanding</dt><dd>{rupees(order.due)}</dd></div></>}</dl>
    {order.payments.length>0&&<section><h3>Payment history</h3>{order.payments.map(p=><p key={p.receipt}>{date(p.date+"+05:30")} · {p.method}{p.reference&&" · "+p.reference} · {rupees(p.paise)}{p.advance&&" · Advance"}<br/><small className="ct-receipt">{p.receipt}</small></p>)}</section>}
    {d.terms?.trim()&&<section className="so-terms"><strong>Terms and conditions</strong><p>{d.terms}</p></section>}
    {d.notes?.trim()&&<section className="so-terms"><strong>Special instructions</strong><p>{d.notes}</p></section>}
  </article>;
}
