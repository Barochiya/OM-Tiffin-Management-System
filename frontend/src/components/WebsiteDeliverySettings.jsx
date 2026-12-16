import {useEffect,useState} from 'react';
import api from '../services/api';

const path='/website-orders/configuration';
const style='w-full min-w-0 rounded-lg border border-slate-300 p-2 font-normal';
const fields={
  areas:{name:'Area',lat:'Latitude',lng:'Longitude',radius:'Radius (m)',minimumPaise:'Minimum items subtotal (₹)',feePaise:'Fee (₹)',freeAbovePaise:'Free at (₹, optional)'},
  windows:{meal:'Meal',lead:'Booking for',open:'Opens',cutoff:'Cutoff',from:'Delivery from',by:'Delivery by',capacity:'Meal capacity'},
};
const choices={meal:['Lunch','Dinner'],lead:['Today','Tomorrow']};
function display(config){
  return {...config,areas:config.areas.map(area=>Object.fromEntries(Object.entries(area).map(([k,v])=>[k,k.endsWith('Paise')?(v==null?'':(v/100).toFixed(2)):v])))};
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
        ['id','name'].includes(k)?v:k.endsWith('Paise')?(v===''?null:Math.round(Number(v)*100)):Number(v)])));
      const windows=draft.windows.map(row=>({...row,lead:Number(row.lead),capacity:Number(row.capacity)}));
      const {data}=await api.put(path,{...draft,areas,windows});
      setStatus(data.data);setDraft(display(data.data.config));setMessage('Delivery settings saved.');
    }catch(error){setMessage(error.response?.data?.message||'Save failed. Check your settings.');}
    finally{setBusy(false);}
  }
  return <details className="mb-5 rounded-xl border bg-white p-4">
    <summary className="cursor-pointer font-semibold">Delivery areas and ordering hours</summary>
    <p role="status">{message}</p>
    {draft&&<form onSubmit={save}>
      <p className="my-3">Online Orders {status.enabled?'ON':'OFF'} · Delivery settings {status.configured?'present':'incomplete'} · Public checkout {status.accepting?'open':'closed'}</p>
      <p className="text-sm">Use verified coverage centres and radii. Windows follow IST. Use a separate window for each meal and booking day. Saving does not change the website switch.</p>
      <fieldset disabled={busy}>
        {Object.entries(fields).map(([list,schema])=><section key={list} className="my-4">
          {draft[list].map((row,i)=><div key={row.id||i} className="my-2 grid gap-3 rounded-lg bg-slate-50 p-3 sm:grid-cols-3">
            {Object.entries(schema).map(([key,label])=><label className="min-w-0 text-sm font-semibold" key={key}>{label}
              {choices[key]?<select className={style} value={row[key]??''} required onChange={e=>update(list,i,key,e.target.value)}>
                <option value="">Select</option>{choices[key].map((name,n)=><option key={name} value={key==='lead'?n:name}>{name}</option>)}
              </select>:<input className={style} required={key!=='freeAbovePaise'} value={row[key]??''}
                type={key==='name'?'text':list==='windows'&&key!=='capacity'?'time':'number'}
                step={key.endsWith('Paise')?'0.01':['lat','lng'].includes(key)?'any':undefined} onChange={e=>update(list,i,key,e.target.value)}/>}
            </label>)}
            <button type="button" onClick={()=>setDraft({...draft,[list]:draft[list].filter((_,j)=>j!==i)})}>Remove from draft</button>
          </div>)}
          <button type="button" className="font-semibold text-blue-700" onClick={()=>setDraft({...draft,[list]:[...draft[list],list==='areas'?{id:crypto.randomUUID()}:{}]})}>+ Add {list==='areas'?'area':'window'}</button>
        </section>)}
        <label>Holidays (comma-separated YYYY-MM-DD)<input className={style} value={draft.holidays.join(',')} onChange={e=>setDraft({...draft,holidays:e.target.value?e.target.value.split(','):[]})}/></label>
        <button type="submit" className="mt-4 rounded-lg bg-blue-700 px-4 py-2 text-white">Save delivery settings</button>
      </fieldset>
    </form>}
  </details>;
}
