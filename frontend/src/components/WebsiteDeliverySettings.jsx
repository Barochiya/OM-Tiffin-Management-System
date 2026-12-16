import {useEffect,useState} from 'react';
import api from '../services/api';

const path='/website-orders/configuration';
const style='w-full min-w-0 rounded-lg border border-slate-300 p-2 font-normal';
const fields={
  areas:{name:'Area',lat:'Latitude',lng:'Longitude',radius:'Radius (m)',minimumPaise:'Minimum items subtotal (₹)',feePaise:'Fee (₹)',freeAbovePaise:'Free at (₹, optional)'},
  exceptions:{date:'Service date',meal:'Meal',capacity:'Capacity (0 closes this meal)'},
  windows:{meal:'Meal',lead:'Booking for',open:'Opens',cutoff:'Cutoff',from:'Delivery from',by:'Delivery by',capacity:'Meal capacity'},
};
const choices={meal:['Lunch','Dinner'],lead:['Today','Tomorrow']};
function display(config){
  return {exceptions:[],...config,ownerConfirmed:false,areas:config.areas.map(area=>Object.fromEntries(Object.entries(area).map(([k,v])=>[k,k.endsWith('Paise')?(v==null?'':(v/100).toFixed(2)):v])))};
}
export default function WebsiteDeliverySettings(){
  const [status,setStatus]=useState(null),[draft,setDraft]=useState(null),[message,setMessage]=useState(''),[busy,setBusy]=useState(false);
  useEffect(()=>{
    let active=true;
    api.get(path).then(({data})=>{
      if(active&&data.data?.config){setStatus(data.data);setDraft(display(data.data.config));}
    }).catch(()=>{if(active)setMessage('Cannot verify delivery settings.');});
    return ()=>{active=false;};
  },[]);
  const update=(list,index,key,value)=>setDraft(old=>({...old,[list]:old[list].map((row,i)=>i===index?{...row,[key]:value}:row)}));
  async function save(event){
    event.preventDefault();
    if(busy)return;
    setBusy(true);setMessage('');
    try{
      const areas=draft.areas.map(area=>Object.fromEntries(Object.entries(area).map(([k,v])=>[k,
        ['id','name','active'].includes(k)?v:k.endsWith('Paise')?(v===''?null:Math.round(Number(v)*100)):Number(v)])));
      const exceptions=draft.exceptions.map(row=>({...row,capacity:Number(row.capacity)}));
      const windows=draft.windows.map(row=>({...row,lead:Number(row.lead),capacity:Number(row.capacity)}));
      const {data}=await api.put(path,{...draft,areas,windows,exceptions,holidays:draft.holidays.map(d=>d.trim()).filter(Boolean)});
      setStatus(data.data);setDraft(display(data.data.config));setMessage('Delivery settings saved.');
    }catch(error){setMessage(error.response?.data?.message||'Save failed. Check your settings.');}
    finally{setBusy(false);}
  }
  return <details className="mb-5 rounded-xl border bg-white p-4">
    <summary className="cursor-pointer font-semibold">Delivery areas, ordering hours and policies</summary>
    <p role="status">{message}</p>
    {draft&&<form onSubmit={save}>
      <p className="my-3">Online Orders {status.enabled?'ON':'OFF'} · Delivery settings {status.configured?'present':'incomplete'} · Public checkout {status.accepting?'open':'closed'}</p>
      <p className="text-sm">Use verified coverage centres and radii. Windows follow IST. Use a separate window for each meal and booking day. Saving does not change the website switch.</p>
      <ul className="my-3 text-sm">{Object.entries(status.checks||{}).map(([label,pass])=><li key={label} className={pass?'text-green-800':'text-amber-800'}>{pass?'Verified':'Pending'} &middot; {label}</li>)}</ul>
      <fieldset disabled={busy} onChangeCapture={event=>{if(event.target.name!=='confirm')setDraft(old=>({...old,ownerConfirmed:false}));}}>
        {Object.entries(fields).map(([list,schema])=><section key={list} className="my-4">
          <h3 className="font-semibold">{{areas:'Delivery areas',exceptions:'Date and meal overrides',windows:'Regular booking windows'}[list]}</h3>
          {draft[list].map((row,i)=><div key={row.id||i} className="my-2 grid gap-3 rounded-lg bg-slate-50 p-3 sm:grid-cols-3">
            {Object.entries(schema).map(([key,label])=><label className="min-w-0 text-sm font-semibold" key={key}>{label}
              {choices[key]?<select className={style} value={row[key]??''} required onChange={e=>update(list,i,key,e.target.value)}>
                <option value="">Select</option>{choices[key].map((name,n)=><option key={name} value={key==='lead'?n:name}>{name}</option>)}
              </select>:<input className={style} required={key!=='freeAbovePaise'} value={row[key]??''}
                type={key==='date'?'date':key==='name'?'text':list==='windows'&&key!=='capacity'?'time':'number'}
                step={key.endsWith('Paise')?'0.01':['lat','lng'].includes(key)?'any':undefined} onChange={e=>update(list,i,key,e.target.value)}/>}
            </label>)}
            {list==='areas'&&<>
              <label><input type="checkbox" checked={row.active??true} onChange={e=>update(list,i,'active',e.target.checked)}/> Active</label>
              {[-1,1].map(delta=><button type="button" key={delta} disabled={!draft.areas[i+delta]} onClick={()=>{
                const areas=[...draft.areas];
                [areas[i],areas[i+delta]]=[areas[i+delta],areas[i]];
                setDraft({...draft,areas,ownerConfirmed:false});
              }}>Move {delta===1?'down':'up'}</button>)}
            </>}
            <button type="button" onClick={()=>setDraft({...draft,ownerConfirmed:false,[list]:draft[list].filter((_,j)=>j!==i)})}>Remove from draft</button>
          </div>)}
          <button type="button" className="font-semibold text-blue-700" onClick={()=>setDraft({...draft,ownerConfirmed:false,[list]:[...draft[list],list==='areas'?{id:crypto.randomUUID()}:{}]})}>+ Add {list==='areas'?'area':list==='exceptions'?'override':'window'}</button>
        </section>)}
        <label>Holidays (comma-separated YYYY-MM-DD)<input className={style} value={draft.holidays.join(',')} onChange={e=>setDraft({...draft,ownerConfirmed:false,holidays:e.target.value?e.target.value.split(','):[]})}/></label>
        <p className="mt-4 text-sm">Enter final prices and fees including any applicable tax. No tax is added at checkout. These terms are shown before guest verification.</p>
        {Object.entries({pricing:'Pricing and tax terms',cancellation:'Cancellation policy',refund:'Refund policy'}).map(([key,label])=>
          <label key={key} className="mt-3 block font-semibold">{label}
            <textarea rows={3} className={style} value={draft[key]||''} onChange={e=>setDraft({...draft,ownerConfirmed:false,[key]:e.target.value})}/>
          </label>)}
        <label className="block"><input name="confirm" type="checkbox" checked={draft.ownerConfirmed}
          onChange={e=>setDraft({...draft,ownerConfirmed:e.target.checked})}/> I confirm the menu, delivery rules, holidays and policies for this save. Saving unchecked keeps checkout closed.</label>
        <button type="submit" className="mt-4 rounded-lg bg-blue-700 px-4 py-2 text-white">Save delivery settings</button>
      </fieldset>
    </form>}
  </details>;
}
