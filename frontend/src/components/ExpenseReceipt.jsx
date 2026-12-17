import {useState} from 'react';
import api from '../services/api';

export default function ExpenseReceipt({row,reload}){
  const [busy,setBusy]=useState(false),[error,setError]=useState('');
  const path='/expenses/'+row._id+'/receipts';
  async function attach(event){
    const file=event.target.files?.[0];
    event.target.value='';
    if(!file)return;
    if(file.size>2097152){setError('Maximum receipt size is 2 MiB.');return;}
    setBusy(true);setError('');
    try{
      const content=await new Promise((resolve,reject)=>{
        const reader=new FileReader();
        reader.onload=()=>resolve(reader.result.split(',')[1]);
        reader.onerror=reject;
        reader.readAsDataURL(file);
      });
      await api.post(path,{revision:row.revision,content});
      await reload();
    }catch(e){setError(e.response?.data?.message||'Cannot verify attachment. Refresh this report.');}
    finally{setBusy(false);}
  }
  async function view(item,download){
    setBusy(true);setError('');
    try{
      const {data:{data}}=await api.get(path+'/'+item.id);
      const bytes=Uint8Array.from(atob(data.content),c=>c.charCodeAt(0));
      const url=URL.createObjectURL(new Blob([bytes],{type:data.mime}));
      const link=document.createElement('a');
      link.href=url;link.rel='noopener noreferrer';
      if(download)link.download='receipt-'+row._id+'-v'+item.version+'.'+data.extension;
      else link.target='_blank';
      link.click();setTimeout(()=>URL.revokeObjectURL(url),60000);
    }catch{setError('Unable to load this receipt.');}
    finally{setBusy(false);}
  }
  const receipts=row.receipts??[];
  const upload=row.status==='active'&&row.revision!=null&&<label className="inline-flex cursor-pointer items-center rounded-lg py-2 font-medium text-blue-700 focus-within:ring-2">
    {busy?'Working...':receipts.length?'Attach a new version':'Attach Receipt'}
    <input type="file" className="sr-only" disabled={busy} accept="image/jpeg,image/png,application/pdf" onChange={attach} aria-label="Attach Receipt (JPG, PNG or PDF up to 2 MiB)"/>
  </label>;
  if(!receipts.length&&!upload)return null;
  return <div className="mt-2 text-sm">
    {receipts.length?<details>
      <summary className="cursor-pointer">Receipts ({receipts.length})</summary>
      {receipts.map(item=><div className="flex flex-wrap gap-3 py-1" key={item.id}>
        Version {item.version} &middot; {item.at.slice(0,10)}
        <button disabled={busy} className="underline" onClick={()=>view(item,false)}>View</button>
        <button disabled={busy} className="underline" onClick={()=>view(item,true)}>Download</button>
      </div>)}
      {upload}
    </details>:upload}
    {error&&<p role="alert">{error}</p>}
  </div>;
}
