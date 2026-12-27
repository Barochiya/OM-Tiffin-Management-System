import { useEffect, useState } from "react";
import { CalendarClock, FileImage, Users, ShieldCheck } from "lucide-react";
import api from "../services/api";
import "./campaign-desk.css";

const types={TEXT:"Text",IMAGE:"Photo or poster",DOCUMENT:"PDF document",VIDEO:"Video"};
const formats={IMAGE:["image/jpeg","image/png"],DOCUMENT:["application/pdf"],VIDEO:["video/mp4"]};
const groups={active:"All eligible customers",lunch:"Lunch customers",dinner:"Dinner customers",custom:"Selected customers"};

const mediaNames={IMAGE:"om_tiffin_seasonal_poster",DOCUMENT:"om_tiffin_seasonal_menu_pdf",VIDEO:"om_tiffin_seasonal_video"};
function readMedia(file){
  return new Promise((resolve,reject)=>{
    const reader=new FileReader();
    reader.onload=()=>resolve(reader.result.split(",")[1]);
    reader.onerror=reader.onabort=()=>reject(new Error("Cannot read the selected file"));
    reader.readAsDataURL(file);
  });
}

function usePreviewData(path,payload,delay=0){
  const [attempt,retry]=useState(0),[state,set]=useState({});
  const key=JSON.stringify([path,payload,attempt]);
  useEffect(()=>{
    const controller=new AbortController();
    const timer=setTimeout(async()=>{
      try{
        const response=await api.request({url:path,method:payload?"post":"get",data:payload,signal:controller.signal,timeout:12000});
        if(!controller.signal.aborted)set({key,data:response.data.data});
      }catch{
        if(!controller.signal.aborted)set({key,error:true});
      }
    },delay);
    return ()=>{clearTimeout(timer);controller.abort()};
  },[path,payload,delay,key]);
  return {...(state.key===key?state:{}),retry:()=>retry(n=>n+1)};
}

export default function CampaignDesk(){
  const [confirmed,confirm]=useState(false),[busy,wait]=useState(false),[notice,report]=useState("");
  const [name,title]=useState(""),[kind,type]=useState("TEXT"),[selected,pick]=useState(""),[values,fill]=useState([]);
  const [audience,choose]=useState({audience:"active",selectedIds:[]}),[later,plan]=useState(false),[date,schedule]=useState("");
  const [file,attach]=useState(null),[review,open]=useState(null),[query,search]=useState("");
  const catalog=usePreviewData("/announcements/templates"),people=usePreviewData("/announcements/campaign-audience",audience,250);
  const options=catalog.data?.templates.filter(t=>t.header===kind && t.language==="en_GB" &&
    (kind==="TEXT"||t.name===mediaNames[kind]&&t.variables===2))||[];
  const template=options.find(t=>t.name+"/"+t.language===selected);
  const validFile=file&&formats[kind]?.includes(file.type)&&file.size>0&&file.size<=5*1024*1024;
  const [image,preview]=useState("");
  useEffect(()=>{
    const url=validFile?URL.createObjectURL(file):"";
    preview(url);
    return ()=>{if(url)URL.revokeObjectURL(url)};
  },[file,validFile,kind]);
  const customerFirst=template?.language==="en_GB"&&(kind==="TEXT"?["om_tiffin_general_announcement","om_tiffin_custom_announcement","om_tiffin_todays_menu","om_tiffin_festival_wishes","om_tiffin_holiday_notice"].includes(template?.name):template.name===mediaNames[kind]&&template.variables===2);
  const offset=customerFirst?1:0;
  const message=template?.body.replace(/\{\{(\d+)\}\}/g,(match,i)=>customerFirst&&i==="1"?"[Customer name]":values[i-1-offset]?.trim()||match);
  const ready=!!(name.trim()&&template&&Array.from({length:template.variables-offset},(_,i)=>values[i]?.trim()).every(Boolean)
    &&(kind==="TEXT"||validFile)&&(!later||Date.parse(date+":00+05:30")>Date.now())&&people.data);
  const recipients=people.data;
  async function submit(){
    if(busy)return;
    const draft={name:name.trim(),template:template.name,values:values.map(v=>v.trim()),...audience,when:later?date:""};
    if(!customerFirst)return open({local:true});
    wait(true);report("");
    try{
      if(kind!=="TEXT")draft.media=await readMedia(file);
      if(!review){
        const {data}=await api.post("/announcements/campaign-preview",draft,{timeout:15000});
        open(data.data);confirm(false);
      }else if(confirmed){
        const {data}=await api.post("/announcements/campaign-confirm",{...draft,confirmation:review.confirmation,confirmed:true},{timeout:30000});
        report(data.data.queued+" queued. Check Delivery status for provider updates.");open(null);confirm(false);title("");
      }
    }catch(e){
      report(e.response?.data?.message||(review?"Queue status uncertain. Check Delivery status before another attempt.":"Cannot verify campaign. Try again."));
    }finally{wait(false)}
  }
  return <div className="mc-layout">
    <fieldset disabled={busy||!!review} style={{minWidth:0}}>
      <section>
        <h2><FileImage/>Campaign details</h2>
        <label>Campaign name<input value={name} maxLength={100} placeholder="Seasonal menu launch" onChange={e=>title(e.target.value)}/></label>
        <div className="mc-grid">
          <label>Campaign type<select value={kind} onChange={e=>{type(e.target.value);pick("");fill([]);attach(null)}}>
            {Object.entries(types).map(([key,text])=><option key={key} value={key}>{text}</option>)}</select></label>
          <label>Approved template<select disabled={!options.length} value={selected} onChange={e=>{pick(e.target.value);fill([])}}>
            <option value="">{options.length?"Choose a template":"None selected"}</option>
            {options.map(t=><option key={t.name+t.language} value={t.name+"/"+t.language}>{t.name} · {t.language}</option>)}</select></label>
        </div>
        {catalog.error?<p role="alert">Cannot verify Meta approvals. <button onClick={catalog.retry}>Retry</button></p>:
          !catalog.data?<p>Checking Meta approvals…</p>:<>
          {catalog.data.limited&&<p>Showing compatible templates from the first 100 results.</p>}
          {!options.length&&<p>No compatible approved Marketing template found for this format.</p>}</>}
        {template&&<><span className="mc-badge"><ShieldCheck size={16}/>Approved · Marketing · {template.language}</span>
          {Array.from({length:template.variables-offset},(_,i)=><label key={i}>{kind!=="TEXT"&&customerFirst?"Seasonal menu or offer":"Variable "+(i+1+offset)}<input maxLength={200} value={values[i]||""} onChange={e=>{const next=[...values];next[i]=e.target.value;fill(next)}}/></label>)}</>}
        {kind!=="TEXT"&&<label>Campaign file · up to 5 MB<input key={kind} type="file" accept={formats[kind].join(",")} onChange={e=>attach(e.target.files[0])}/>
          {file&&!validFile&&<strong role="alert">Check file size and format.</strong>}</label>}
      </section>
      <section>
        <h2><Users/>Audience</h2>
        <label>Customer group<select value={audience.audience} onChange={e=>{choose({audience:e.target.value,selectedIds:[]});search("")}}>
          {Object.entries(groups).map(([key,text])=><option value={key} key={key}>{text}</option>)}</select></label>
        <p>Only active customers with explicit marketing and WhatsApp consent and a unique phone number qualify.</p>
        {people.error?<p role="alert">Recipient check unavailable. <button onClick={people.retry}>Retry</button></p>:!recipients?<p>Checking recipients…</p>:<>
          {audience.audience==="custom"&&<><label>Find eligible customers<input type="search" value={query} onChange={e=>search(e.target.value)}/></label>
            <div className="mc-people">{recipients.options.filter(o=>o.name.toLowerCase().includes(query.toLowerCase())).map(o=>
              <label key={o.id}><input type="checkbox" checked={audience.selectedIds.includes(o.id)} onChange={e=>choose({...audience,selectedIds:e.target.checked?[...audience.selectedIds,o.id]:audience.selectedIds.filter(id=>id!==o.id)})}/>{o.name} · •••• {o.ending}</label>)}</div>
            {recipients.limited&&<p>Showing the first 1,000 eligible customers.</p>}</>}
          <b aria-live="polite">{recipients.count} eligible {recipients.count===1?"recipient":"recipients"}</b>
        </>}
      </section>
      <section><h2><CalendarClock/>Delivery plan</h2>
        <div className="mc-grid"><label>Timing<select value={later?"later":"now"} onChange={e=>plan(e.target.value==="later")}><option value="now">Send now</option><option value="later">Schedule in IST</option></select></label>
        {later&&<label>Future date and time · IST<input type="datetime-local" value={date} onChange={e=>schedule(e.target.value)}/></label>}</div>
      </section>
    </fieldset>
    <aside><section>
      <h2>WhatsApp preview</h2>
      <div className="mc-preview"><strong>OM Tiffin Service</strong>
        {!validFile?null:image&&kind==="VIDEO"?<video controls muted playsInline style={{width:"100%"}} src={image+"#t=0.5"} aria-label="Selected campaign video"/>:image&&kind==="DOCUMENT"?<a href={image} target="_blank" rel="noopener noreferrer">Review PDF ({file.name})</a>:image?<img src={image} alt="Selected campaign"/>:<p>{file.name}</p>}
        <div>{review?.message||message||"Choose an approved Marketing template to preview the message."}</div>
        {(review?.footer||template?.footer)&&<small>{review?.footer||template.footer}</small>}
      </div>
      <p>{customerFirst?"Review the personalized sample and every recipient before queueing.":"Local preview only. Files stay on your device. This format has no verified sending workflow."}</p>
      {customerFirst&&kind!=="TEXT"&&<p>Review checks the file on the server. Confirmation saves it privately and queues delivery.</p>}
      {notice&&<p role="status">{notice}</p>}
      {!review?<button className="mc-primary" disabled={!ready||busy||(customerFirst&&!recipients?.count)} onClick={submit}>{busy?"Checking...":"Review campaign"}</button>:<div className="mc-review">
        <strong>{name}</strong><p>{groups[audience.audience]} / {later?date.replace("T"," ")+" IST":"Immediate"}</p>
        {(review.recipients||recipients.preview).length} {(review.recipients||recipients.preview).length===1?"recipient":"recipients"} shown
        <div className="mc-people">{(review.recipients||recipients.preview).map((o,i)=><div key={i}>{o.name} / **** {o.ending}</div>)}</div>
        {!review.local&&<>
          <label><input type="checkbox" disabled={busy} checked={confirmed} onChange={e=>confirm(e.target.checked)}/> I reviewed the recipients and approve this Marketing campaign and any provider charges.</label>
          <button className="mc-primary" disabled={!confirmed||busy} onClick={submit}>{busy?"Queueing...":later?"Confirm schedule":"Confirm send now"}</button>
        </>}
        <button disabled={busy} onClick={()=>{open(null);confirm(false)}}>Edit draft</button>
      </div>}
    </section></aside>
  </div>;
}
