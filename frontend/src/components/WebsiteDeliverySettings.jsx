import {useState,useEffect} from 'react';
import api from '../services/api';
const path='/website-orders/configuration';
const meals=['Lunch','Dinner'];
const times={open:'Booking opens',cutoff:'Booking closes',from:'Delivery from',by:'Delivery by'};
const charges={feePaise:'Delivery fee',minimumPaise:'Minimum subtotal',freeAbovePaise:'Free from (optional)'};
const input='mt-1 block w-full min-w-0 rounded-lg border border-slate-300 bg-white p-2.5 font-normal text-slate-900 focus:ring-2 focus:ring-blue-200';
const card='min-w-0 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5';
const button='rounded-lg bg-blue-50 px-3 py-2 font-semibold text-blue-800 disabled:opacity-50';
const policies=['pricing','cancellation','refund'];
const listOf=(rows,test)=>Array.isArray(rows)&&rows.every(test);
const amount=v=>v===null||Number.isSafeInteger(v)&&v>=0;
function readSettings({data},expected){
 const state=data?.data,c=state?.config;
 if(data?.success!==true||typeof state?.enabled!=='boolean'||typeof state.accepting!=='boolean'||
    !Number.isSafeInteger(c?.version)||c.version<0||
    !listOf(c.areas,a=>a?.id&&a.name?.trim()&&typeof a.active==='boolean'&&Object.keys(charges).every(k=>amount(a[k])))||
    !listOf(c.windows,w=>meals.includes(w?.meal)&&[0,1].includes(w.lead)&&Number.isInteger(w.capacity)&&w.capacity>0&&
      Object.keys(times).every(k=>/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(w[k])))||
    !listOf(c.holidays,d=>typeof d==='string'&&d.length===10)||
    (c.version>0&&(!listOf(c.exceptions,e=>e?.date&&meals.includes(e.meal)&&Number.isInteger(e.capacity))||
      typeof c.ownerConfirmed!=='boolean'||policies.some(k=>typeof c[k]!=='string')))){
  throw Error('Incomplete settings response. Refresh to verify the saved version.');
 }
 if(expected){
  const fields=(rows,keys)=>rows.map(row=>keys.map(k=>row[k]));
  const values=x=>JSON.stringify([fields(x.areas,['id','name','active',...Object.keys(charges)]),
   fields(x.windows,['meal','lead',...Object.keys(times),'capacity']),x.holidays,
   fields(x.exceptions,['date','meal','capacity']),...policies.map(k=>x[k]),x.ownerConfirmed]);
  if(c.version!==expected.version+1||values(c)!==values(expected))throw Error('Saved values could not be verified. Review your entries before refreshing.');
 }
 return state;
}
function display(c){
 const areas=c.areas.map(a=>({id:a.id,name:a.name,active:a.active??true,...Object.fromEntries(Object.keys(charges).map(k=>[k,a[k]==null?'':(a[k]/100).toFixed(2)]))}));
 const slots=meals.map(meal=>c.windows.find(w=>w.meal===meal)||{meal});
 const exceptions=[...c.holidays.map(date=>({date,meal:'Full day',capacity:0})),...(c.exceptions||[])];
 return {...c,slots,areas,exceptions};
}
function serialize(d){
 const {slots,areas,exceptions,...config}=d;
 const names=new Set();
 for(const area of areas){
  const key=area.name.trim().toLowerCase();
  if(!key||names.has(key))throw Error('Enter a unique name for each delivery area. Check “'+area.name+'”.');
  names.add(key);
 }
 const windows=slots.flatMap(s=>{
  if(!Object.keys(times).some(k=>s[k])&&!s.capacity)return [];
  if(!Object.keys(times).every(k=>s[k])||!Number(s.capacity))throw Error('Complete '+s.meal+' times and daily capacity.');
  const previous=config.windows.filter(w=>w.meal===s.meal);
  if(previous.length&&[...Object.keys(times),'capacity'].every(k=>previous[0][k]===s[k]))return previous;
  if(s.open>=s.cutoff||s.cutoff>s.from||s.from>=s.by)throw Error(s.meal+': booking must open before closing, close by delivery start and delivery must end after it starts.');
  return [0,1].map(lead=>({...s,lead,capacity:Number(s.capacity)}));
 });
 return {version:config.version,ownerConfirmed:!!config.ownerConfirmed,...Object.fromEntries(policies.map(k=>[k,(config[k]||'').trim()])),windows,areas:areas.map(a=>({...a,name:a.name.trim(),...Object.fromEntries(Object.keys(charges).map(k=>[k,a[k]===''?null:Math.round(Number(a[k])*100)]))})),
  holidays:exceptions.filter(e=>e.meal==='Full day').map(e=>e.date),
  exceptions:exceptions.filter(e=>e.meal!=='Full day').map(e=>({...e,capacity:Number(e.capacity)}))};
}
export default function WebsiteDeliverySettings(){
 const [status,setStatus]=useState(),[draft,setDraft]=useState(),[message,setMessage]=useState(''),[busy,setBusy]=useState(false);
 const [name,setName]=useState(''),[day,setDay]=useState(''),[meal,setMeal]=useState('Full day'),[limit,setLimit]=useState('');
 const [dirty,setDirty]=useState(false),[error,setError]=useState('');
 useEffect(()=>{
  let active=true;
  api.get(path).then(response=>{
   if(!active)return;
   const saved=readSettings(response);
   setDraft(display(saved.config));setStatus(saved);
  }).catch(()=>{if(active)setError('Settings could not be loaded. Saving is blocked. Refresh to retry.');});
  return()=>{active=false;};
 },[]);
 useEffect(()=>{
  if(!dirty&&!busy&&!name.trim()&&!day)return;
  const warn=e=>{e.preventDefault();e.returnValue=true;};
  window.addEventListener('beforeunload',warn);
  return()=>window.removeEventListener('beforeunload',warn);
 },[dirty,busy,name,day]);
 if(!draft)return error?<p role="alert">{error}</p>:<p role="status">Loading settings...</p>;
 function change(values){setDirty(true);setError('');setMessage('Unsaved changes');setDraft(d=>({...d,ownerConfirmed:false,...values}));}
 function update(list,i,values){change({[list]:draft[list].map((row,n)=>i===n?{...row,...values}:row)});}
 function remove(list,i){change({[list]:draft[list].filter((_,n)=>n!==i)});}
 function addArea(){
  if(!name.trim())return;
  if(draft.areas.some(a=>a.name.trim().toLowerCase()===name.trim().toLowerCase())){
   setError('This area already exists. Use a different name or clear the new area field.');return;
  }
  change({areas:[...draft.areas,{id:crypto.randomUUID(),name:name.trim(),active:true,feePaise:'',minimumPaise:'',freeAbovePaise:''}]});setName('');
 }
 function addClosure(){
  if(!day)return;
  if(draft.exceptions.some(e=>e.date===day&&(e.meal===meal||e.meal==='Full day'||meal==='Full day'))){setError('Remove the overlapping closure first.');return;}
  change({exceptions:[...draft.exceptions,{date:day,meal,capacity:meal==='Full day'?0:Number(limit)}]});setDay('');setLimit('');
 }
 async function save(e){
  e.preventDefault();if(busy)return;
  if(name.trim()||day){setError('Add or clear the pending area or date before saving.');return;}
  setBusy(true);setError('');setMessage('');
  let verifying=false;
  try{
   const payload=serialize(draft);
   const response=await api.put(path,payload,{timeout:60000});
   verifying=true;
   readSettings(response,payload);
   const saved=readSettings(await api.get(path),payload);
   setDraft(display(saved.config));setStatus(saved);setDirty(false);
   setMessage('Settings saved and verified. Version '+saved.config.version+'.');
  }catch(err){
   const reason=err.response?.data?.message||err.message;
   setError((verifying||err.isAxiosError&&(!err.response||err.response.status>=500)?'Save unconfirmed. ':'Settings not saved. ')+reason+' Your entries are still here.');
  }
  finally{setBusy(false);}
 }
 return <form onSubmit={save} className="mb-6 text-sm text-slate-800">
  <fieldset disabled={busy} className="grid min-w-0 gap-4">
   <div className="flex flex-wrap items-center justify-between gap-3">
    <h3 className="text-lg font-bold">Ordering settings</h3>
    <div className="flex flex-wrap gap-3 font-semibold text-blue-800"><a href="/website-menu">Manage menu &amp; prices</a><a href="#order-list">View orders</a></div>
   </div>
   {!dirty&&!draft.windows.length&&!draft.areas.length&&!draft.exceptions.length&&!policies.some(k=>draft[k])&&
    <p className="rounded-lg bg-amber-50 p-3 text-amber-900">No active delivery settings or policies in saved version {draft.version}. Online ordering remains subject to launch checks.</p>}
   <section id="booking" className={card}>
    <h3 className="font-bold">Booking and delivery times</h3>
    <p className="mt-1 text-slate-600">IST &middot; One schedule per meal for today and tomorrow only. Leave an unused meal blank.</p>
    <div className="mt-4 grid gap-4 lg:grid-cols-2">
     {draft.slots.map((s,i)=><section aria-label={s.meal} key={s.meal} className="min-w-0 rounded-xl bg-slate-50 p-3">
      <h4 className="mb-3 font-bold text-blue-900">{s.meal} timings</h4>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">{Object.entries(times).map(([k,label])=><label key={k} className="min-w-0 font-medium">{label}
       <input className={input} type="time" value={s[k]||''} onChange={e=>update('slots',i,{[k]:e.target.value})}/></label>)}</div>
     </section>)}
    </div>
   </section>
   <section id="areas" className={card}>
    <h3 className="mb-3 font-bold">Delivery areas</h3>
    <div className="grid grid-cols-1 gap-2 sm:flex sm:flex-wrap"><input aria-label="New area name" placeholder="Area name" className={input+' mt-0 flex-1'} value={name} onChange={e=>setName(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'){e.preventDefault();addArea();}}}/>
     <button type="button" className={button} onClick={addArea} disabled={!name.trim()}>Add area</button></div>
    {draft.areas.map((a,i)=><div key={a.id} className="mt-3 grid grid-cols-1 items-center gap-3 border-t sm:flex sm:flex-wrap pt-3">
     <input aria-label="Area name" className={input+' sm:flex-1'} required value={a.name} onChange={e=>update('areas',i,{name:e.target.value})}/>
     <label className="flex min-h-11 items-center gap-2 sm:min-h-0"><input type="checkbox" checked={a.active} onChange={e=>update('areas',i,{active:e.target.checked})}/> {a.active?'Active':'Inactive'}</label>
     {i>0&&<button className={button} type="button" onClick={()=>{const areas=[...draft.areas];[areas[i-1],areas[i]]=[areas[i],areas[i-1]];change({areas});}}>Move up</button>}
     <button type="button" className="text-red-700" onClick={()=>remove('areas',i)}>Remove</button>
    </div>)}
   </section>
   <section className={card}>
    <h3 className="font-bold">Daily capacity and delivery charges</h3>
    <div className="my-3 grid gap-3 sm:grid-cols-2">{draft.slots.map((s,i)=><label key={s.meal}>{s.meal} tiffins per day<input type="number" min="1" className={input} value={s.capacity??''} onChange={e=>update('slots',i,{capacity:e.target.value})}/></label>)}</div>
    <p className="text-slate-600">Set charges in rupees for each area. Minimums apply to items only. Enter 0 for free delivery.</p>
    {draft.areas.map((a,i)=><div key={a.id} className="mt-3 border-t pt-3"><b>{a.name}</b><div className="mt-2 grid gap-3 sm:grid-cols-3">{Object.entries(charges).map(([k,label])=><label key={k}>{label}<input type="number" min={k==='freeAbovePaise'?0.01:0} step="0.01" className={input} value={a[k]} onChange={e=>update('areas',i,{[k]:e.target.value})}/></label>)}</div></div>)}
   </section>
   <section className={card}>
    <h3 className="font-bold">Holidays and meal closures</h3>
    <div className="my-3 grid grid-cols-1 items-end gap-3 sm:flex sm:flex-wrap"><label>Date<input type="date" className={input} value={day} onChange={e=>setDay(e.target.value)}/></label>
     <label>Close for<select className={input} value={meal} onChange={e=>setMeal(e.target.value)}>{['Full day',...meals].map(m=><option key={m}>{m}</option>)}</select></label>
     {meal!=='Full day'&&<label>Capacity override (blank closes)<input type="number" min="0" className={input} value={limit} onChange={e=>setLimit(e.target.value)}/></label>}
     <button type="button" className={button} disabled={!day} onClick={addClosure}>Add date</button>
    </div>
    {draft.exceptions.map((e,i)=><div key={e.date+e.meal} className="flex justify-between gap-2 border-t py-2"><span>{new Date(e.date+'T12:00:00').toLocaleDateString('en-IN',{dateStyle:'medium'})} &middot; {e.meal} &middot; {e.capacity?'Limit '+e.capacity:'Closed'}</span><button type="button" className="text-red-700" onClick={()=>remove('exceptions',i)}>Remove</button></div>)}
   </section>
   <section className={card}>
    <h3 className="font-bold">Order policies</h3>
    <p className="text-slate-600">Use final prices including any applicable tax. Customers review these terms before payment.</p>
    {Object.entries({pricing:'Pricing and tax terms',cancellation:'Cancellation policy',refund:'Refund policy'}).map(([key,label])=><label className="mt-3 block" key={key}>{label}<textarea rows={2} className={input} value={draft[key]||''} onChange={e=>change({[key]:e.target.value})}/></label>)}
    <label className="mt-3 block"><input name="confirm" type="checkbox" checked={!!draft.ownerConfirmed} onChange={e=>change({ownerConfirmed:e.target.checked})}/> I confirm the menu, schedules, charges and policies. Unchecked saves keep checkout closed.</label>
   </section>
   <details className={card}><summary className="cursor-pointer font-semibold">Launch checks &middot; Online Orders {status.enabled?'ON':'OFF'} &middot; Checkout {status.accepting?'open':'closed'}</summary>
    {Object.entries(status.checks||{}).map(([k,v])=><p key={k} className="mt-2">{v?'Verified':'Pending'} &middot; {k}</p>)}</details>
   <div className="flex flex-wrap items-center justify-between gap-2">{error?<p role="alert" className="rounded-lg bg-red-50 p-3 font-semibold text-red-800">{error}</p>:<p role="status" className="font-semibold">{busy?'Saving and verifying…':message}</p>}<button className="w-full rounded-xl bg-blue-700 px-5 sm:w-auto py-3 font-semibold text-white" type="submit">{busy?'Saving...':'Save settings'}</button></div>
  </fieldset>
 </form>;
}
