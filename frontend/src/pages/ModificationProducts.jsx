import { useEffect, useState } from "react";
import api from "../services/customerModificationAdminService";

const path="/customer-modification-admin/products";
const empty={name:"",category:"",unit:"",itemKind:"",mealType:"",price:"",sortOrder:0,isAvailable:true};
const fields=[["name","Product name",70],["category","Category",50],["unit","Selling unit",24]];

export default function ModificationProducts(){
  const [items,setItems]=useState(null);
  const [draft,setDraft]=useState(null);
  const [query,setQuery]=useState("");
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState("");
  useEffect(()=>{
    const controller=new AbortController();
    api.get(path,{signal:controller.signal}).then(r=>setItems(r.data.data)).catch(()=>{
      if(!controller.signal.aborted)setError("Unable to load items. Reopen this tab to retry.");
    });
    return ()=>controller.abort();
  },[]);
  function bind(key){
    return {value:draft[key]??"",onChange:e=>setDraft({...draft,[key]:e.target.value})};
  }
  async function save(e){
    e.preventDefault();
    if(busy)return;
    setBusy(true);
    setError("");
    try{
      const payload={...draft,price:String(draft.price),sortOrder:Number(draft.sortOrder)};
      const {data:{data:item}}=await api.put(path,payload);
      setItems(rows=>[...rows.filter(r=>r._id!==item._id),item].sort((a,b)=>(a.sortOrder||0)-(b.sortOrder||0)||a.name.localeCompare(b.name)));
      setDraft(null);
    }catch(err){
      setError(err.response?.data?.message||"Unable to confirm save. Reopen the list before retrying.");
    }finally{setBusy(false)}
  }
  const filtered=items?.filter(i=>(i.name+" "+(i.category||"")).toLowerCase().includes(query.trim().toLowerCase()));
  return <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700">
    <h2 className="text-lg font-bold text-slate-900">Items &amp; Pricing</h2>
    <p>Extra Items use the prices below for new requests. Extra Tiffins always use each customer's own lunch or dinner plan rate. Website prices and existing requests stay unchanged.</p>
    {error&&<p role="alert" className="text-red-800">{error}</p>}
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
      <div className="flex flex-wrap gap-2"><input type="search" aria-label="Search products" className="min-w-0 flex-1 rounded-lg border border-slate-300 p-2" placeholder="Search products" value={query} onChange={e=>setQuery(e.target.value)}/>
        <button className="rounded-lg bg-blue-700 px-4 py-2 text-white" onClick={()=>setDraft(empty)}>Add item</button></div>
      {!filtered.length&&<p>No matching items.</p>}
      <ul className="divide-y divide-slate-200">{filtered.map(i=><li key={i._id} className="flex flex-wrap items-center gap-3 py-3">
        <div className="min-w-0 flex-1"><strong className="block text-slate-900">{i.name}</strong>{i.category||"Menu"} &middot; {i.itemKind==="extra"?"Extra Item":i.itemKind==="tiffin"?"Extra Tiffin":"Unclassified"} &middot; {i.mealType}
        <div>{!i.isAvailable?"Inactive":i.version?"Active":"Website rate"}</div></div>
        <strong>{i.itemKind==="tiffin"?"Customer plan rate":<>&#8377;{Number(i.price).toFixed(2)} / {i.unit||"item"}</>}</strong>
        <button className="rounded-lg bg-blue-50 px-3 py-2 font-semibold text-blue-800" aria-label={"Edit "+i.name} onClick={()=>setDraft({...empty,...i,sortOrder:Math.max(0,Math.round(i.sortOrder||0))})}>Edit</button>
      </li>)}</ul>
    </>}
  </section>;
}
