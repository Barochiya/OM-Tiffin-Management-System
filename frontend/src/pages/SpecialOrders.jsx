import ManualDesk,{RecordPayment} from "./ManualDesk";
import {CateringForm,CateringPackages,CateringPaper} from "./CateringOrders";
import {useEffect,useRef,useState} from "react";
import api from "../services/api";
import {confirmAction} from "../services/notifications";
import {financeCsv,financeXlsx} from "../services/financeExport";
import logo from "../assets/logo.png";
import "./special-orders.css";

const item={description:"",quantity:1,unit:"plate",rate:"",meal:"Special / Bulk",pricing:"item",included:[]};
const empty={items:[item],discountType:"fixed",delivery:0,other:0,discount:0};
const local=value=>new Date(new Date(value).getTime()+19800000).toISOString().slice(0,16);
const money=n=>"₹"+((n||0)/100).toLocaleString("en-IN",{minimumFractionDigits:2,maximumFractionDigits:2});
const sum=(rows,fn)=>rows.reduce((a,r)=>a+fn(r),0);
const amount=v=>Math.round(Number(v||0)*100);
const fields={rate:"Agreed rate (INR)",name:"Customer name",mobile:"Mobile",address:"Address",email:"Email (optional)",company:"Company",businessDetails:"Business details",event:"Event / delivery instructions",eventAt:"Event date and time (IST)",validUntil:"Valid until",delivery:"Delivery (INR)",other:"Other charges (INR)",discount:"Discount",terms:"Terms and conditions",notes:"Notes",date:"Received at (IST)",method:"Method",reference:"Transaction reference",amount:"Received (INR)"};
function Field({id,values,set,options,required=false,type="text"}){
  const props={value:values[id]??"",required,onChange:e=>set({...values,[id]:e.target.value})};
  return <label>{fields[id]||id}
    {options?<select {...props}>{options.map(o=><option key={o}>{o}</option>)}</select>:
      ["terms","notes","address"].includes(id)?<textarea {...props}/>:
      <input {...props} type={type} min={type==="number"?0:undefined} step={type==="number"?"0.01":undefined}/>}
  </label>;
}
function Items({details,set}){
  const [catalog,setCatalog]=useState([]),[failed,setFailed]=useState(false);
  useEffect(()=>{api.get("/website-menu").then(r=>setCatalog(r.data.data)).catch(()=>setFailed(true));},[]);
  const rows=details.items;
  function editor(row,update,meal,part=false){
    const matches=catalog.filter(v=>meal==="Special / Bulk"||v.mealType==="Both"||v.mealType===meal)
      .filter(v=>(v.name+" "+(v.description||"")).toLowerCase().includes(row.description.trim().toLowerCase())).slice(0,8);
    return <>
      <label>{part?"Included item":"Item or package"}<input required placeholder="Search menu or type a custom name" value={row.description}
        onChange={e=>update({...row,description:e.target.value})}/></label>
      <div className="so-choices">{matches.filter(v=>v.name!==row.description).map(v=><button type="button" key={v._id}
        onClick={()=>update({...row,description:v.name,...part?{}:{rate:v.price}})}>{v.name}{part?"":" / "+money(amount(v.price))}</button>)}</div>
      <div className="so-measures">
        <label>{part?"Per package":"Quantity"}<input required type="number" min="1" max="100000" step="1" value={row.quantity} onChange={e=>update({...row,quantity:e.target.value})}/></label>
        <label>Unit<input required list="so-units" value={row.unit} onChange={e=>update({...row,unit:e.target.value})}/></label>
        {!part&&<Field id="rate" values={row} set={update} type="number" required/>}
      </div></>;
  }
  return <><datalist id="so-units">{["tiffin","plate","piece","portion","bowl","kg"].map(v=><option key={v} value={v}/>)}</datalist>
    {failed&&<p role="alert">Catalog unavailable. Custom items are still available.</p>}
    {rows.map((raw,i)=>{
      const row={...item,...raw};
      const update=next=>set({...details,items:rows.map((r,j)=>j===i?next:r)});
      return <section className="so-line" key={i}>
        <div className="so-measures">
          <Field id="meal" values={row} set={update} options={["Special / Bulk","Lunch","Dinner"]}/>
          <label>Pricing<select value={row.pricing} onChange={e=>{
            const pricing=e.target.value;
            update({...row,pricing,included:[],unit:pricing==="package"?"tiffin":row.unit});
          }} disabled={row.included.length>0}><option value="item">Individual</option><option value="package">Package</option><option value="extra">Extra charge</option></select></label>
        </div>
        {editor(row,update,row.meal)}
        {row.pricing==="package"&&<div className="so-parts"><strong>Included per {row.unit} / no extra charge</strong>
          {row.included.map((v,k)=><div key={k}>
            {editor(v,next=>update({...row,included:row.included.map((a,n)=>n===k?next:a)}),row.meal,true)}
            <button type="button" onClick={()=>update({...row,included:row.included.filter((_,n)=>n!==k)})}>Remove component</button>
          </div>)}
          <button type="button" disabled={row.included.length>=40} onClick={()=>update({...row,included:[...row.included,{description:"",quantity:1,unit:"piece"}]})}>+ Include item</button>
          {!row.included.length&&<p>Add at least one included item.</p>}
        </div>}
        <button type="button" disabled={rows.length===1} onClick={()=>set({...details,items:rows.filter((_,j)=>i!==j)})}>Remove</button>
      </section>;
    })}
    {["item","extra"].map(pricing=><button type="button" key={pricing} disabled={rows.length>=100} onClick={()=>set({...details,items:[...rows,{...item,pricing,unit:pricing==="extra"?"piece":"plate"}]})}>{pricing==="item"?"+ Add item":"+ Add extra"}</button>)}
  </>;
}
function Summary({details:d,subtotal,total}){
  const fees=amount(d.delivery)+amount(d.other);
  return <aside className="so-summary"><small>Menu &amp; pricing</small>
    {d.items.map((r,i)=><section key={i}><strong>{r.pricing==="extra"?"Extra / ":""}{r.description||"New item"}</strong>
      <p>{r.quantity} {r.unit} x {money(amount(r.rate))} = {money(r.quantity*amount(r.rate))}</p>
      {r.included?.map((v,j)=><p key={j}>{v.description} / {v.quantity} {v.unit} per {r.unit} / {v.quantity*r.quantity} total (included)</p>)}</section>)}
    {[["Subtotal",subtotal],["Delivery",amount(d.delivery)],["Other charges",amount(d.other)],["Discount",total-subtotal-fees],["Total",total]].map(([k,v])=><div key={k}>{k}<strong>{money(v)}</strong></div>)}
  </aside>;
}

const stamp=value=>new Date(value).toLocaleString("en-IN",{timeZone:"Asia/Kolkata",day:"numeric",month:"short",year:"numeric",hour:"numeric",minute:"2-digit",hour12:true}).replace(/am|pm/i,m=>m.toUpperCase());
const labels={quote:"Quotation created",sent:"Quotation marked sent externally",accept:"Quotation accepted",reject:"Quotation rejected",edit:"Draft updated",bill:"Invoice generated",convert:"Invoice generated",cancel:"Invoice cancelled","cancel-quote":"Quotation cancelled",payment:"Payment received"};

export function Activity({order,setReceipt}){
  const events=order.history.filter(h=>h.action).map(h=>({...h,title:labels[h.action]||"Order updated"}));
  for(const p of order.payments){
    if(p.receipt&&p.recordedAt)events.push({...p,at:p.recordedAt,title:"Receipt generated",actorName:order.history.find(h=>h.action==="payment"&&h.at===p.recordedAt&&h.actor===p.actor)?.actorName});
  }
  for(const d of order.deliveries||[]){
    const name=({quotation:"Quotation",invoice:"Invoice",receipt:"Receipt",reminder:"Reminder"})[d.kind]||"Message";
    const state=({queued:"Queued · delivery pending",accepted:"Provider accepted · delivery pending",sent:"Sent",read:"Read",delivered:"Delivered",failed:"Failed"})[d.status]||"Delivery unconfirmed";
    events.push({...d,action:d.status,title:name+" via WhatsApp · "+state,at:d[d.status+"At"]||d.updatedAt||d.createdAt});
  }
  return <section className="so-activity"><h2>Receipts</h2>
    {!order.payments.length&&<p>No payments recorded. Receipts will appear here after payment.</p>}
    {order.payments.map(p=><button key={p.receipt} onClick={()=>{setReceipt(p);window.scrollTo(0,0)}}>View receipt · {money(p.paise)} · {p.method} · {stamp(p.date+"+05:30")}</button>)}
    <h2>Order history <small>IST</small></h2>
    <ol>{events.sort((a,b)=>Date.parse(a.at)-Date.parse(b.at)).map((h,i)=><li key={i} data-status={h.action}>
      <strong>{h.title}</strong><div>{stamp(h.at)} · {h.kind?"Requested by ":""}{h.actorName||"Actor unavailable"}</div>
      {(h.actor||h.whatsappMessageId)&&<details><summary>Audit details</summary>{h.actor&&<p>Actor ID · {h.actor}</p>}{h.whatsappMessageId&&<p>Message ID · {h.whatsappMessageId}</p>}</details>}
    </li>)}</ol></section>;
}
export function Paper({order,quotes,receipt,contact,report}){
  const d=order?.details;
  if(d?.orderType==="catering"&&!receipt&&!report)return <CateringPaper {...{order,quotes,contact}}/>;
  const number=receipt?.receipt || (quotes?order?.quotation:order?.invoice);
  const title=report?"Special order report":receipt?"Payment receipt":quotes?"Quotation":"Manual invoice";
  const date=receipt?.date || (order?local(quotes?order.createdAt:order.issuedAt):local(Date.now()));
  const advance=sum(order?.payments||[],r=>r.advance?r.paise:0);
  return <article className="so-paper">
    <header><img src={logo} alt="" width="60"/><div><strong>OM TIFFIN SERVICE</strong><p>{contact}</p></div><div><h2>{title}</h2>{number}<p>{date.replace("T"," ")} IST</p></div></header>
    {report?Object.entries(report).map(([label,rows])=><section key={label}><h3>{label}</h3>
      <table><tbody>{rows.map((row,i)=><tr key={i}>{row.map((v,j)=><td key={j}>{v}</td>)}</tr>)}</tbody></table></section>):
    <><div className="so-parties"><div><small>Customer</small><h3>{d.name}</h3>{[d.mobile,d.email,d.company,d.businessDetails].filter(Boolean).map((v,i)=><div key={i}>{v}</div>)}</div>
      <div><small>Event & delivery</small><h3>{d.eventAt?stamp(d.eventAt+"+05:30")+" IST":"Delivery details"}</h3>{d.address}<p>{d.event}</p></div></div>
      <strong className="so-state">{receipt?"Payment received":quotes?order.quoteStatus:order.paymentStatus}</strong>
      {receipt?<><p>Against {receipt.against} · {receipt.method} · {receipt.reference}</p><h2>Received {money(receipt.paise)}</h2><p>{Number.isInteger(receipt.outstandingPaise)&&(receipt.outstandingPaise?"Outstanding after receipt: "+money(receipt.outstandingPaise):"Fully settled")}</p><p>{receipt.notes}</p></>:
      <>{quotes?<p>Valid through {d.validUntil}</p>:order.quotation&&<p>From {order.quotation}</p>}
        <table className="so-lines"><thead><tr>{["Description","Qty","Unit","Rate","Amount"].map(t=><th key={t}>{t}</th>)}</tr></thead>
          <tbody>{d.items.map((r,i)=><tr key={i}><td><strong>{r.description}</strong><div>{r.meal} · {r.pricing==="extra"?"Separate extra":r.pricing==="package"?"Package":"Individual"}</div>{r.included?.map((v,j)=><p key={j}>{v.description} / {v.quantity} {v.unit} per {r.unit} / {v.quantity*r.quantity} included</p>)}</td><td>{r.quantity}</td><td>{r.unit}</td><td>{money(amount(r.rate))}{r.baseUnit?" / "+r.baseUnit:""}</td><td>{money(r.linePaise??amount(r.rate)*r.quantity)}</td></tr>)}</tbody></table>
        <dl>{[["Subtotal",d.subtotal],["Delivery",amount(d.delivery)],["Other charges",amount(d.other)],["Discount",-d.deduction],[quotes?"Quotation total":"Total bill amount",d.total],...quotes?[]:[["Advance received",advance],["Additional payments",order.received-advance],["Total received",order.received],["Outstanding",order.due]]].map(([k,v])=><div className={k==="Quotation total"||k==="Total bill amount"?"so-total":""} key={k}><dt>{k}</dt><dd>{money(v)}</dd></div>)}</dl>
        {!quotes&&order.payments.map(r=><p key={r.receipt}>{r.receipt} · {r.date.replace("T"," ")} · {r.method} · {money(r.paise)}</p>)}
        <section className="so-terms"><strong>Terms and conditions</strong><p>{d.terms?.trim()?d.terms:"No terms specified"}</p></section>
        {d.notes&&<p>{d.notes}</p>}
      </>}
    </>}
  </article>;
}
function download(bytes,name){
  const a=document.createElement("a");
  a.href=URL.createObjectURL(new Blob([bytes]));a.download=name;a.click();setTimeout(()=>URL.revokeObjectURL(a.href),60000);
}

export default function SpecialOrders({quotes=false}){
  const [loading,setLoading]=useState(true),[manage,setManage]=useState(false),[catering,setCatering]=useState(false);
  const [data,setData]=useState({orders:[],customers:[]}),[order,setOrder]=useState(null),[details,setDetails]=useState(null);
  const [payment,setPayment]=useState(null),[receipt,setReceipt]=useState(null),[report,setReport]=useState(false);
  const [search,setSearch]=useState(""),[status,setStatus]=useState(""),[from,setFrom]=useState(""),[to,setTo]=useState("");
  const [notice,setNotice]=useState("");
  const [busy,setBusy]=useState(false),[error,setError]=useState(""),[contact,setContact]=useState("");
  const paper=useRef(null),lock=useRef(false),request=useRef(null);
  async function load(){
    try{const res=await api.get("/special-orders",{timeout:20000});setData(res.data.data);setOrder(old=>res.data.data.orders.find(o=>o._id===old?._id)||old);}
    catch{setError("Unable to load special orders. Refresh to retry.");}finally{setLoading(false)}
  }
  useEffect(()=>{load();api.get("/document-design").then(r=>setContact(r.data.data.bill.contact)).catch(()=>{});},[]);
  const reset=()=>{setNotice("");setManage(false);setCatering(false);setPayment(null);setReceipt(null);setReport(false);setDetails(null);setOrder(null);setError("");};
  async function save(action,extra={}){
    if(lock.current)return;
    lock.current=true;setBusy(true);setError("");
    try{
      const body={action,id:order?._id,revision:order?.revision,...extra};
      const signature=JSON.stringify(body);
      if(request.current?.signature!==signature)request.current={signature,id:crypto.randomUUID()};
      const {data:response}=await api.post("/special-orders",{...body,requestId:request.current.id},{timeout:30000});
      request.current=null;
      reset();setOrder(response.data);await load();
      if(response.receiptDelivery) setNotice("Payment saved. WhatsApp status: "+response.receiptDelivery+". Check delivery history before retrying.");
    }catch(e){setError(e.response?.data?.message||"Save unconfirmed. Retry unchanged or refresh to check.");}
    finally{lock.current=false;setBusy(false);}
  }
  async function send(kind){
    if(lock.current)return;
    const reminder=kind==="reminder";
    const purpose=kind==="quotation"?"I confirm this customer requested the attached quotation.":reminder?"I confirm this is a tiffin order. Send the standard tiffin payment reminder for "+money(order.due)+".":"Send the "+kind+" PDF.";
    if(!await confirmAction(purpose+"\n"+order.details.name+" · "+order.details.mobile+"\n"+(receipt?.receipt || (quotes?order.quotation:order.invoice))+"\nOne Utility message. Charges may apply. Confirm verified WhatsApp consent and send?"))return;
    lock.current=true;setBusy(true);setError("");
    try{
      await api.post("/special-orders/notify",{id:order._id,revision:order.revision,kind,receipt:receipt?.receipt,requested:kind==="quotation",tiffinOrder:reminder,consentConfirmed:true});
      const {data}=await api.get("/special-orders");
      setData(data.data);setOrder(data.data.orders.find(r=>r._id===order._id));
    }catch(e){setError(e.response?.data?.message || "Delivery unconfirmed. Check status before retrying.");}
    finally{lock.current=false;setBusy(false);}
  }
  async function pdf(print=false){
    setBusy(true);
    try{
      if(order){
        const kind=receipt?"receipt":quotes?"quotation":"invoice";
        const response=await api.get("/special-orders/"+order._id+"/pdf",{params:{kind,receipt:receipt?.receipt},responseType:"blob"});
        if(print){
          const url=URL.createObjectURL(response.data);
          const frame=document.createElement("iframe");
          frame.style.cssText="position:fixed;width:1px;height:1px;bottom:0;right:0";
          frame.onload=()=>frame.contentWindow.print();
          frame.src=url;document.body.appendChild(frame);
          setTimeout(()=>{frame.remove();URL.revokeObjectURL(url);},120000);
        } else download(response.data,(receipt?.receipt||(quotes?order.quotation:order.invoice))+".pdf");
        return;
      }
      const html2pdf=(await import("html2pdf.js")).default;
      const name=receipt?.receipt||(quotes?order?.quotation:order?.invoice)||"Special-report";
      const node=paper.current.firstElementChild.cloneNode(true);
      node.style.width="186mm";
      const job=html2pdf().set({margin:12,filename:name+".pdf",html2canvas:{scale:2,windowWidth:1024},jsPDF:{format:"a4",unit:"mm"},pagebreak:{mode:["css"],avoid:["tr","header","dl"]}}).from(node);
      if(print){const doc=await job.toPdf().get("pdf");doc.autoPrint();window.open(doc.output("bloburl"),"_blank","noopener");}
      else await job.save();
    }catch{setError("Document could not be rendered. Please retry.");}finally{setBusy(false);}
  }
  const phase=r=>quotes?r.quoteStatus:r.paymentStatus;
  const inRange=stamp=>(!from||stamp.slice(0,10)>=from)&&(!to||stamp.slice(0,10)<=to);
  const matches=data.orders.filter(r=>phase(r)&&(!status||phase(r)===status)&&[r.quotation,r.invoice,r.details.name,r.details.mobile,r.details.company].join(" ").toLowerCase().includes(search.trim().toLowerCase()));
  const rows=matches.filter(r=>inRange(local(quotes?r.createdAt:r.issuedAt)));
  const payments=matches.flatMap(r=>r.payments.filter(v=>inRange(v.date)).map(v=>({...v,name:r.details.name,bill:r.invoice})));
  const sales=rows.filter(r=>!r.cancelled);
  const totals=quotes?[["Quoted",sum(rows,r=>r.details.total)]]:[["Invoiced",sum(sales,r=>r.details.total)],["Collected by receipt date",sum(payments,r=>r.paise)],["Open on selected bills",sum(sales,r=>r.due)]];
  const sheets={Summary:[["Metric","INR"],...totals.map(([k,v])=>[k,v/100])],Orders:[["Number","Customer","Date","Status","Total INR","Due INR"],...rows.map(r=>[quotes?r.quotation:r.invoice,r.details.name,local(quotes?r.createdAt:r.issuedAt).slice(0,10),phase(r),r.details.total/100,quotes?"":r.due/100])],Receipts:[["Receipt","Original","Invoice","Date","Method","INR"],...payments.map(v=>[v.receipt,v.against,v.bill||"",v.date,v.method,v.paise/100])]};
  const subtotal=sum(details?.items||[],r=>amount(r.rate)*r.quantity);
  const total=details?subtotal+amount(details.delivery)+amount(details.other)-(details.discountType==="percent"?Math.round(subtotal*amount(details.discount)/10000):amount(details.discount)):0;
  const field=(id,type,required,options)=><Field key={id} {...{id,type,required,options}} values={payment||details} set={payment?setPayment:setDetails}/>;
  const action=(key,label)=><button disabled={busy} onClick={async()=>{if(await confirmAction(label+"?"))save(key);}}>{label}</button>;
  const bulk=details&&catering;
  const cateringOrder=order?.details.orderType==="catering";
  const open=(from,keep)=>{if(!keep)setOrder(null);setCatering(from.orderType==="catering");setDetails(from);};
  return <main className={quotes&&!bulk?"so":"so manual-desk"}>
    <div className="so-bar"><div><small>Special / Bulk Orders</small><h1>{quotes?"Quotations":"Manual Billing"}</h1></div>
      {!quotes&&!details&&!order&&!report&&!manage&&<button onClick={()=>setManage("products")}>Manage products</button>}
      {details||order||report||manage?<button disabled={busy} onClick={reset}>Back to list</button>:<button className="so-primary" onClick={()=>setDetails(empty)}>+ New {quotes?"quotation":"bill"}</button>}</div>
    {notice&&<p className="md-balance" role="status">{notice}</p>}
    {error&&<p role="alert">{error}</p>}
    {manage&&<div className="ct-type" role="group" aria-label="Manage"><button type="button" aria-pressed={manage==="products"} onClick={()=>setManage("products")}>Products<small>Shared catalogue and prices</small></button><button type="button" aria-pressed={manage==="packages"} onClick={()=>setManage("packages")}>Catering Packages<small>Saved per-plate menus</small></button></div>}
    {details&&!order&&<div className="ct-type" role="group" aria-label="Order type">{[[false,"General / Individual Order","Items and quantities"],[true,"Catering / Bulk Order","Dishes, packages and price per plate"]].map(([value,label,text])=><button type="button" key={label} disabled={busy} aria-pressed={catering===value} onClick={async()=>{if(catering===value||!await confirmAction("Change the order type? Entries on this form will be cleared."))return;setCatering(value);setDetails(empty);}}>{label}<small>{text}</small></button>)}</div>}
    <fieldset disabled={busy}>
    {loading?<p role="status">Loading orders...</p>:manage==="packages"?<CateringPackages/>:bulk?<CateringForm initial={details.orderType==="catering"?details:null} customers={data.customers} editing={!!order} {...{quotes,save,busy}}/>:!quotes&&(details||manage)?<ManualDesk initial={details||empty} customers={data.customers} save={save} busy={busy} close={reset} manage={!!manage}/>:!quotes&&payment?<RecordPayment {...{order,payment,setPayment,save,busy}}/>:details?<form onSubmit={async e=>{e.preventDefault();if(await confirmAction("Confirm the agreed menu, quantities and rates and "+(quotes?"save quotation":"finalize invoice")+" for "+money(total)+"?"))save(order?"edit":quotes?"quote":"bill",{details:{...details,menuConfirmed:true}});}}>
      <h2>Order details</h2>
      <select aria-label="Customer" value={details.customerId||""} onChange={e=>{const c=data.customers.find(r=>r._id===e.target.value);setDetails({...details,customerId:c?._id||"",name:c?.customerName||"",mobile:c?.phone||"",address:c?.address||"",email:c?.email||""});}}>
        <option value="">One-time customer</option>{data.customers.map(c=><option key={c._id} value={c._id}>{c.customerName} · {c.phone}</option>)}</select>
      <div className="so-grid">{["name","mobile","address","email","company","businessDetails","event"].map(k=>field(k,k==="email"?"email":"text",["name","mobile","address"].includes(k)))}{field("eventAt","datetime-local",true)}{quotes&&field("validUntil","date",true)}</div>
      <div className="so-builder"><div><h2>Items</h2><Items details={details} set={setDetails}/>
      <div className="so-grid">{field("delivery","number")}{field("other","number")}{field("discountType","text",false,["fixed","percent"])}{field("discount","number")}{field("terms")}{field("notes")}</div>
      </div><Summary {...{details,subtotal,total}}/></div><p>Subtotal {money(subtotal)} · Discount applies to items. No configured tax.</p><h2>Total {money(total)}</h2>
      <button disabled={details.items.some(r=>r.pricing==="package"&&!r.included.length)} className="so-primary">{quotes?"Save draft":"Finalize invoice"}</button>
    </form>:payment?<form onSubmit={async e=>{e.preventDefault();if(await confirmAction("Record "+money(amount(payment.amount))+" received by "+payment.method+"?"))save("payment",{payment});}}>
      <h2>{order.details.name} · Remaining {money(order.due)}</h2>
      <div className="so-grid">{field("amount","number",true)}{field("date","datetime-local",true)}{field("method","text",true,["Cash","UPI","Bank Transfer","Card"])}{field("reference","text",payment.method!=="Cash")}{field("notes")}</div>
      <label><input type="checkbox" checked={payment.advance} disabled={!order.invoice} onChange={e=>setPayment({...payment,advance:e.target.checked})}/> Advance</label>
      <label><input required type="checkbox" onChange={e=>setPayment({...payment,verified:e.target.checked})}/> I verified receipt of this payment</label>
      <button className="so-primary">Record payment</button><button type="button" onClick={()=>setPayment(null)}>Close</button>
    </form>:order||report?<><div className="so-actions">
      <button className="so-primary" onClick={()=>pdf()}>{receipt?"Download receipt":"Download PDF"}</button><button onClick={()=>pdf(true)}>Print</button>
      {receipt&&<button onClick={()=>setReceipt(null)}>Return to order</button>}
      {order&&!receipt&&<>
        {quotes&&order.quoteStatus==="Draft"&&<><button onClick={()=>open(order.details,true)}>Edit draft</button>{action("sent","Mark sent externally")}</>}
        {quotes&&["Draft","Sent"].includes(order.quoteStatus)&&<>{action("accept","Record acceptance")}{action("reject","Record rejection")}</>}
        {quotes&&order.quoteStatus==="Accepted"&&action("convert",cateringOrder?"Convert to Invoice":"Convert to Bill")}
        {quotes&&cateringOrder&&["Draft","Sent","Accepted"].includes(order.quoteStatus)&&!order.payments.length&&<button onClick={()=>{const reason=window.prompt("Reason for cancelling this quotation");if(reason?.trim())save("cancel-quote",{reason});}}>Cancel quotation</button>}
        {cateringOrder&&<button onClick={()=>open(order.details)}>Copy as new {quotes?"quotation":"invoice"}</button>}
        {(!quotes||order.quoteStatus==="Accepted")&&order.due>0&&<button onClick={()=>setPayment({date:local(Date.now()),method:"Cash",advance:!order.invoice})}>Record {quotes?"advance":"payment"}</button>}
        {!quotes&&order.paymentStatus==="Unpaid"&&<button onClick={()=>{const reason=window.prompt("Reason for cancelling this unpaid invoice");if(reason?.trim())save("cancel",{reason});}}>Cancel invoice</button>}
      </>}</div>
      {order&&<section>
        {receipt?<button onClick={()=>send("receipt")}>WhatsApp receipt</button>:quotes?
          ["Draft","Sent"].includes(order.quoteStatus)&&<button onClick={()=>send("quotation")}>Requested quotation · check approval and send</button>:
          order.due>0&&<><button onClick={()=>send("invoice")}>WhatsApp invoice</button><button onClick={()=>send("reminder")}>Tiffin payment reminder</button></>}
      </section>}
      <div ref={paper} className="so-preview"><Paper {...{order,quotes,receipt,contact}} report={report?sheets:null}/></div>
      {order&&<Activity {...{order,setReceipt}}/>}
    </>:<>
      <div className={quotes?"so-grid":"so-grid md-register-filters"}><label>Search<input value={search} onChange={e=>setSearch(e.target.value)} placeholder="Customer, mobile or number"/></label>
        <label>Status<select value={status} onChange={e=>setStatus(e.target.value)}><option value="">All statuses</option>{(quotes?["Draft","Sent","Accepted","Rejected","Expired","Converted to Bill","Cancelled"]:["Unpaid","Partially Paid","Fully Paid","Cancelled"]).map(v=><option key={v}>{v}</option>)}</select></label>
        <label>From<input type="date" value={from} onChange={e=>setFrom(e.target.value)}/></label><label>To<input type="date" value={to} onChange={e=>setTo(e.target.value)}/></label></div>
      <div className={quotes?"so-grid":"so-grid md-register-totals"}>{totals.map(([k,v])=><div className="so-stat" key={k}>{k}<h2>{money(v)}</h2></div>)}</div>
      <div className="so-actions"><button onClick={()=>setReport(true)}>PDF report</button><button onClick={()=>download(financeXlsx(sheets),"special-orders.xlsx")}>Excel</button><button onClick={()=>download(financeCsv(sheets),"special-orders.csv")}>CSV</button></div>
      {!rows.length&&!error&&<p>No matching orders.</p>}
      {!quotes&&rows.length>0&&<div className="md-columns" aria-hidden="true">
        <span>Customer</span><span>Invoice number</span><span>Payment status</span><span>Amount</span>
      </div>}
      {rows.map(r=><button className="so-row" key={r._id} onClick={()=>setOrder(r)}><strong>{r.details.name}{r.details.orderType==="catering"&&<small> Catering</small>}</strong><span>{quotes?r.quotation:r.invoice}</span><span data-status={quotes?undefined:phase(r)}>{phase(r)}</span><strong>{money(r.details.total)}</strong></button>)}
    </>}
    </fieldset>
  </main>;
}
