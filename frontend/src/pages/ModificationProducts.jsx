import { useCallback, useEffect, useRef, useState } from "react";
import { FaEdit, FaTrashAlt, FaUndo } from "react-icons/fa";
import api from "../services/customerModificationAdminService";

const path="/customer-modification-admin/products";
const empty={name:"",category:"",unit:"",itemKind:"",mealType:"",price:"",sortOrder:0,isAvailable:true};
const fields=[["name","Product name",70],["category","Category",50],["unit","Selling unit",24]];

const typeName=i=>i.itemKind==="extra"?"Extra Item":i.itemKind==="tiffin"?"Extra Tiffin":"Unclassified";
const mealName=i=>i.mealType==="Both"?"Lunch and Dinner":i.mealType;
const rupees=value=>"\u20b9"+Number(value).toFixed(2);
const when=value=>new Date(value).toLocaleString("en-IN",{timeZone:"Asia/Kolkata",day:"2-digit",month:"short",year:"numeric",hour:"2-digit",minute:"2-digit"});
const actions={ADDED:"Added",EDITED:"Edited",DELETED:"Deleted",RESTORED:"Restored"};
const labels={name:"Name",category:"Category",unit:"Unit",itemKind:"Type",mealType:"Meal",price:"Price",sortOrder:"Order",isAvailable:"Status"};
const shown=(field,value)=>field==="isAvailable"?(value?"Active":"Hidden"):field==="price"?rupees(value):field==="itemKind"?typeName({itemKind:value}):String(value??"none");
const button="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-3 py-2 font-semibold disabled:opacity-60";
const row="grid grid-cols-2 items-center gap-x-4 gap-y-3 py-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.1fr)_minmax(0,1.1fr)_7rem_13rem]";

function DeleteDialog({item,busy,error,onCancel,onConfirm}){
  const ref=useRef(null);
  useEffect(()=>{const dialog=ref.current;dialog.showModal();return ()=>dialog.close();},[]);
  return <dialog ref={ref} aria-labelledby="delete-item-title" onCancel={e=>{e.preventDefault();if(!busy)onCancel()}} className="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl bg-white p-5 text-sm text-slate-700 shadow-2xl backdrop:bg-black/50">
    <h3 id="delete-item-title" className="break-words text-lg font-bold text-slate-900">Delete {item.name}?</h3>
    <p className="mt-2">Customers will no longer be able to add it to new modification requests.</p>
    <p className="mt-2">Existing requests, approved rates, bills and payments stay as they are. The website menu {item.itemKind==="tiffin"?"and regular tiffin plans are":"is"} not affected.</p>
    <p className="mt-2">You can restore it from Archived Items.</p>
    {error&&<p role="alert" className="mt-3 text-red-800">{error}</p>}
    <div className="mt-5 flex flex-wrap justify-end gap-3">
      <button type="button" autoFocus disabled={busy} className={button+" border border-slate-300 bg-white text-slate-700"} onClick={onCancel}>Cancel</button>
      <button type="button" disabled={busy} className={button+" bg-red-700 text-white hover:bg-red-800"} onClick={onConfirm}><FaTrashAlt aria-hidden="true"/>{busy?"Deleting...":"Delete item"}</button>
    </div>
  </dialog>;
}

export default function ModificationProducts(){
  const [archived,setArchived]=useState([]);
  const [history,setHistory]=useState([]);
  const [view,setView]=useState("items");
  const [removing,setRemoving]=useState(null);
  const [notice,setNotice]=useState("");
  const [items,setItems]=useState(null);
  const [draft,setDraft]=useState(null);
  const [query,setQuery]=useState("");
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState("");
  const load=useCallback(signal=>api.get(path,{signal}).then(({data})=>{setItems(data.data);setArchived(data.archived||[]);setHistory(data.history||[]);}).catch(()=>{
    if(!signal?.aborted)setError("Unable to load items. Reopen this tab to retry.");
  }),[]);
  useEffect(()=>{
    const controller=new AbortController();
    load(controller.signal);
    return ()=>controller.abort();
  },[load]);
  function bind(key){
    return {value:draft[key]??"",onChange:e=>setDraft({...draft,[key]:e.target.value})};
  }
  async function save(e){
    e.preventDefault();
    if(busy)return;
    setBusy(true);
    setError("");
    setNotice("");
    try{
      const payload={...draft,price:String(draft.price),sortOrder:Number(draft.sortOrder)};
      const {data:{data:item}}=await api.put(path,payload);
      setDraft(null);
      setNotice(item.name+" saved.");
      await load();
    }catch(err){
      setError(err.response?.data?.message||"Unable to confirm save. Reopen the list before retrying.");
    }finally{setBusy(false)}
  }
  async function change(item,action){
    if(busy)return;
    setBusy(true);
    setError("");
    setNotice("");
    try{
      await api.post(path+"/"+item._id+"/"+action,{version:item.version||0});
      setRemoving(null);
      setNotice(action==="archive"?item.name+" deleted. You can restore it from Archived Items.":item.name+" restored.");
      await load();
    }catch(err){
      setError(err.response?.data?.message||"Unable to confirm the change. Reopen the list before retrying.");
    }finally{setBusy(false)}
  }
  const match=i=>(i.name+" "+(i.category||"")).toLowerCase().includes(query.trim().toLowerCase());
  const filtered=(view==="items"?items:archived)?.filter(match);
  return <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700">
    <h2 className="text-lg font-bold text-slate-900">Items &amp; Pricing</h2>
    <p>Extra Items use the prices below for new requests. Extra Tiffins always use each customer's own lunch or dinner plan rate. Website prices and existing requests stay unchanged.</p>
    {error&&!removing&&<p role="alert" className="text-red-800">{error}</p>}
    <p role="status" className={notice?"rounded-lg bg-green-50 p-3 text-green-900":"sr-only"}>{notice}</p>
    {removing&&<DeleteDialog item={removing} busy={busy} error={error} onCancel={()=>{setError("");setRemoving(null)}} onConfirm={()=>change(removing,"archive")}/>}
    {!items&&!error&&<p role="status">Loading products...</p>}
    {draft?<form onSubmit={save}>
      <fieldset disabled={busy} className="grid min-w-0 gap-3 sm:grid-cols-2 lg:grid-cols-3 [&_input]:rounded-lg [&_input]:border [&_input]:border-slate-300 [&_input]:p-2 [&_select]:rounded-lg [&_select]:border [&_select]:border-slate-300 [&_select]:p-2">
        {fields.map(([key,title,maxLength])=><label key={key} className="grid min-w-0 gap-1">{title}<input className="min-w-0" required maxLength={maxLength} {...bind(key)}/></label>)}
        <label className="grid gap-1">Type<select required {...bind("itemKind")}><option value="">Select type</option><option value="tiffin">Extra Tiffin</option><option value="extra">Extra Item</option></select></label>
        <label className="grid gap-1">Meal<select required {...bind("mealType")}><option value="">Select meal</option><option>Lunch</option><option>Dinner</option><option>Both</option></select></label>
        <label className="grid min-w-0 gap-1">{draft.itemKind==="tiffin"?"List price (INR), not charged to plan customers":"Price (INR)"}<input className="min-w-0" type="number" min="0.01" max="999999.99" step="0.01" required {...bind("price")}/></label>
        <label className="grid min-w-0 gap-1">Display order<input className="min-w-0" type="number" min="0" max="9999" required {...bind("sortOrder")}/></label>
        <label className="flex items-center gap-2"><input type="checkbox" checked={draft.isAvailable} onChange={e=>setDraft({...draft,isAvailable:e.target.checked})}/>Active</label>
        <div className="flex flex-wrap items-center gap-3"><button type="button" onClick={()=>{setError("");setDraft(null)}}>Cancel</button>
        <button className="rounded-lg bg-blue-700 px-3 py-2 text-white">{busy?"Saving...":"Save item"}</button></div>
      </fieldset>
    </form>:items&&<>
      <div className="flex flex-wrap gap-2" role="group" aria-label="Item list">
        {[["items","Items",items.length],["archived","Archived Items",archived.length]].map(([key,title,count])=><button key={key} type="button" aria-pressed={view===key} className={button+(view===key?" bg-slate-900 text-white":" bg-slate-100 text-slate-700")} onClick={()=>setView(key)}>{title} ({count})</button>)}
      </div>
      <div className="flex flex-wrap gap-2"><input type="search" aria-label="Search products" className="min-w-0 flex-1 rounded-lg border border-slate-300 p-2" placeholder="Search products" value={query} onChange={e=>setQuery(e.target.value)}/>
        {view==="items"&&<button type="button" className={button+" bg-blue-700 text-white"} onClick={()=>{setNotice("");setDraft(empty)}}>Add item</button>}</div>
      {!filtered.length&&<p>{query?"No matching items.":view==="items"?"No items yet.":"No archived items."}</p>}
      {!!filtered.length&&<div aria-hidden="true" className={row+" hidden border-b border-slate-200 !py-2 text-xs font-semibold text-slate-500 lg:grid"}><span>Item</span><span>Meal</span><span className="text-right">Price</span><span>Status</span><span className="text-right">Actions</span></div>}
      <ul className="!mt-0 divide-y divide-slate-200">{filtered.map(i=><li key={i._id} className={row}>
        <div className="col-span-2 min-w-0 lg:col-span-1"><strong className="block break-words text-base text-slate-900">{i.name}</strong><span className="text-slate-500">{typeName(i)}, {i.category||"Menu"}</span></div>
        <span>{mealName(i)}</span>
        <div className="text-right"><strong className="text-slate-900">{i.itemKind==="tiffin"?"Customer plan rate":rupees(i.price)}</strong>{i.itemKind!=="tiffin"&&<span className="block text-slate-500">per {i.unit||"item"}</span>}</div>
        {view==="items"?<div><span className={"inline-block rounded-full px-3 py-1 text-xs font-semibold "+(i.isAvailable?"bg-green-100 text-green-800":"bg-slate-200 text-slate-700")}>{i.isAvailable?"Active":"Hidden"}</span></div>
          :<div className="text-xs"><span className="inline-block rounded-full bg-red-100 px-3 py-1 font-semibold text-red-800">Archived</span></div>}
        {view==="items"?<div className="col-span-2 grid grid-cols-2 gap-2 sm:flex sm:justify-end lg:col-span-1">
          <button type="button" className={button+" bg-blue-50 text-blue-800 hover:bg-blue-100"} aria-label={"Edit "+i.name} onClick={()=>{setNotice("");setDraft({...empty,...i,sortOrder:Math.max(0,Math.round(i.sortOrder||0))})}}><FaEdit aria-hidden="true"/>Edit</button>
          <button type="button" className={button+" bg-red-700 text-white hover:bg-red-800"} aria-label={"Delete "+i.name} onClick={()=>{setError("");setNotice("");setRemoving(i)}}><FaTrashAlt aria-hidden="true"/>Delete</button>
        </div>:<div className="col-span-2 grid sm:flex sm:justify-end lg:col-span-1"><button type="button" disabled={busy} className={button+" bg-green-700 text-white hover:bg-green-800"} aria-label={"Restore "+i.name} onClick={()=>change(i,"restore")}><FaUndo aria-hidden="true"/>Restore</button></div>}
        {view==="archived"&&<p className="col-span-2 text-xs text-slate-500 lg:col-span-5">Deleted {when(i.deletedAt)} by {i.deletedBy}. Returns as {i.hidden?"hidden":"active"}.</p>}
      </li>)}</ul>
      {!!history.length&&<details className="rounded-lg border border-slate-200 p-3"><summary className="cursor-pointer font-semibold text-slate-900">Recent changes</summary>
        <ul className="mt-2 divide-y divide-slate-100">{history.map(h=><li key={h._id} className="break-words py-2"><strong>{actions[h.action]} {h.name}</strong><span className="block text-slate-500">{when(h.at)} by {h.by}</span>
          {h.changes.map(c=><span key={c.field} className="block">{labels[c.field]}: {shown(c.field,c.from)} to {shown(c.field,c.to)}</span>)}</li>)}</ul></details>}
    </>}
  </section>;
}
