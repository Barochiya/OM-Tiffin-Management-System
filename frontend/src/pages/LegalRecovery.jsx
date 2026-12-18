import {useEffect,useState} from 'react'
import {FileText,History,PenLine,MessageCircle,Search,ShieldCheck,Eye,ChevronLeft,ChevronRight} from 'lucide-react'
import api from '../services/api'
import RecoveryPreview from './RecoveryPreview'
import './recovery.css'
import RecoveryPlacement from './RecoveryPlacement'

function TemplateStatus({code,label}){
  const [row,set]=useState(null)
  useEffect(()=>{
    let active=true
    api.get(root+'/templates/'+code).then(r=>{if(active)set(r.data.data)})
      .catch(()=>{if(active)set({status:'Unverified'})})
    return ()=>{active=false}
  },[code])
  return <div className="lr-summary lr-provider">
    <strong>{label} · {row?.status||'Checking Meta…'}</strong>
    {row?.name&&<>
      <div>{row.name} · {row.id}</div>
      <div>Provider {row.locale||'unknown'} · Required {row.expected}</div>
      <small>{row.matches?'Configuration matches':row.locale&&row.locale!==row.expected?'Language mismatch':'Configuration unverified or different'}</small>
    </>}
  </div>
}

const root='/legal-recovery'
const tabs=[['Prepare Notice',FileText],['Notice History',History],['Signature & Stamp Settings',PenLine],['WhatsApp Template Status',MessageCircle]]
const languages={gu:'ગુજરાતી',hi:'हिंदी',en:'English'}
const days=[3,7,10,15]
const initial={ids:[],days:7,language:'gu'}
const money=n=>'₹'+(n/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2})
const total=rows=>money(rows.reduce((a,b)=>a+b.balance,0))
const date=value=>value?new Date(value).toLocaleDateString('en-IN',{day:'2-digit',month:'2-digit',year:'numeric',timeZone:'Asia/Kolkata'}):'Unverified'
const identity=d=>({id:d._id,revision:d.revision})
const post=async(path,body)=>(await api.post(root+path,body,{timeout:45000})).data.data

function Assets({run,busy,language}){
  const [settings,set]=useState(null)
  const [error,setError]=useState('')
  useEffect(()=>{api.get(root+'/assets').then(r=>set(r.data.data)).catch(()=>setError('Could not load private assets.'))},[])
  if(!settings)return <p>{error||'Loading private settings…'}</p>
  const source=(key,value)=>set(s=>({...s,sources:{...s.sources,[key]:value}}))
  const upload=(key,image)=>set(s=>({...s,uploads:{...s.uploads,[key]:image},sources:{...s.sources,[key]:image?'upload':'none'}}))
  async function choose(key,file){
    if(!file)return
    setError('')
    try{
      if(!['image/png','image/jpeg'].includes(file.type)||file.size>262144)throw Error()
      const image=await createImageBitmap(file)
      const ok=image.width<=2048&&image.height<=2048
      image.close()
      if(!ok)throw Error()
      const reader=new FileReader()
      reader.onload=()=>upload(key,reader.result)
      reader.readAsDataURL(file)
    }catch{setError('Choose a valid PNG or JPEG up to 256 KB and 2048 × 2048 pixels.')}
  }
  return <section className="lr-card">
    <h2>Signature &amp; Stamp Settings</h2>
    <p>Private placement preview only. Shared invoice files stay unchanged. Drafts and samples are unsigned.</p>
    <div className="lr-pair">{['signature','stamp'].map(key=>{
      const mode=settings.sources[key]
      const image=mode==='invoice'?settings.invoice[key]:mode==='upload'?settings.uploads[key]:null
      return <div key={key}>
        <h3>{key==='signature'?'Proprietor signature':'Company stamp'}</h3>
        <select aria-label={key+' source'} value={mode} onChange={e=>source(key,e.target.value)}>
          <option value="none">Do not use</option>
          <option value="invoice" disabled={!settings.invoice[key]}>Invoice {key}{!settings.invoice[key]?' unavailable':''}</option>
          {settings.uploads[key]&&<option value="upload">Notice upload</option>}
        </select>
        <p>{settings.invoice[key]?'Invoice asset available':'No separate invoice '+key+' found'}</p>
        <div className="lr-asset">{image?<img src={image} alt={key}/>:<span>No asset selected</span>}</div>
        <label>Authorized notice-only image<input type="file" accept="image/png,image/jpeg" disabled={busy} onChange={e=>{choose(key,e.target.files[0]);e.target.value=''}}/></label>
        {settings.uploads[key]&&<button onClick={()=>upload(key,'')}>Remove notice upload</button>}
      </div>
    })}</div>
    <RecoveryPlacement settings={settings} language={language}/>
    {error&&<p role="alert">{error}</p>}
    <div><button className="primary" disabled={busy} onClick={()=>run(async()=>{
      const {revision}=await post('/assets',{revision:settings.revision,sources:settings.sources,uploads:settings.uploads})
      set(s=>({...s,revision}))
    },'Notice settings saved.')}>Save notice settings</button></div>
  </section>
}
export default function LegalRecovery(){
  const [tab,show]=useState(0)
  const [data,setData]=useState({customers:[],history:[]})
  const [form,setForm]=useState(initial)
  const [search,find]=useState('')
  const [filter,filterBy]=useState('0')
  const [custom,overdue]=useState(1)
  const [page,move]=useState(0)
  const [busy,wait]=useState(false)
  const [alert,report]=useState('')
  const [proof,preview]=useState(null)
  const load=async()=>setData((await api.get(root)).data.data)
  useEffect(()=>{load().catch(()=>report('Could not load outstanding invoices.'))},[])
  const change=patch=>setForm(f=>({...f,...patch}))
  const selected=data.customers.find(p=>p.id===form.customer)
  const rows=selected?.bills||[]
  const picked=rows.filter(b=>form.ids.includes(b.id))
  const minimum=Number(filter==='custom'?custom:filter)
  const matches=data.customers.filter(p=>[p.name,p.code,p.phone].join(' ').toLowerCase().includes(search.trim().toLowerCase())&&
    (!minimum||p.bills.some(b=>b.days!==null&&b.days>=minimum)))
  const valid=Number.isInteger(form.days)&&form.days>0&&form.days<=36500
  const deadline=valid&&data.today?date(Date.parse(data.today)+86400000*form.days):'Enter valid days'
  async function run(task,success=''){
    if(busy)return
    wait(true);report('')
    try{await task();report(success)}
    catch(e){preview(null);report(e.response?.data?.message||'Request failed. Please retry.');await load().catch(()=>{})}
    finally{wait(false)}
  }
  const open=async d=>{
    const sample=!d
    const result=await post('/preview',sample?{sample:true,language:form.language}:identity(d))
    preview({...result,sample,draft:d})
  }
  const selector=<div className="lr-options" aria-label="Language">{Object.entries(languages).map(([key,label])=>
    <button key={key} aria-pressed={form.language===key} onClick={()=>change({language:key})}>{label}</button>)}</div>
  return <main className="lr">
    <div className="lr-row"><p>Review outstanding invoices and prepare private notices.</p>
      <span className="lr-tag"><ShieldCheck size={16}/>Drafts only · Sending off</span></div>
    <nav>{tabs.map(([name,Icon],i)=><button key={name} aria-pressed={tab===i} onClick={()=>{show(i);report('')}}><Icon size={17}/>{name}</button>)}</nav>
    {alert&&<p role="status" className="lr-alert">{alert}</p>}
    {tab===0&&<div className="lr-grid">
      <section className="lr-card">
        <div className="lr-row"><h2>Customers</h2><span>{matches.length} outstanding</span></div>
        <div className="lr-search"><Search size={17}/><input type="search" aria-label="Search customers" placeholder="Search name, ID or phone" value={search} onChange={e=>{find(e.target.value);move(0)}}/></div>
        <select aria-label="Outstanding filter" value={filter} onChange={e=>{filterBy(e.target.value);move(0)}}>
          <option value="0">All outstanding customers</option>
          {[7,10,15,30].map(n=><option key={n} value={n}>Overdue {n}+ days</option>)}<option value="custom">Custom Overdue Days</option>
        </select>
        {filter==='custom'&&<label>Minimum overdue days<input type="number" min="1" value={custom} onChange={e=>{overdue(e.target.value);move(0)}}/></label>}
        <div>{matches.slice(page*6,page*6+6).map(p=>{
          const oldest=p.bills.filter(b=>b.due).sort((a,b)=>a.due.localeCompare(b.due))[0]
          return <button key={p.id} className="lr-person" aria-pressed={p.id===form.customer}
            onClick={()=>setForm({...initial,customer:p.id,language:form.language})}>
            <span><strong>{p.name}</strong><small>{p.code&&p.code+' · '}{oldest?oldest.days+' days overdue':'Due date unverified'}</small></span>
            <strong>{total(p.bills)}</strong>
          </button>
        })}</div>
        {!matches.length&&<p>{data.today?'No matching invoices.':'Loading…'}</p>}
        {(page>0||matches.length>6)&&<div className="lr-row">
          <button aria-label="Previous" disabled={!page} onClick={()=>move(page-1)}><ChevronLeft size={16}/></button>
          {page+1} / {Math.ceil(matches.length/6)}
          <button aria-label="Next" disabled={(page+1)*6>=matches.length} onClick={()=>move(page+1)}><ChevronRight size={16}/></button>
        </div>}
      </section>
      <section className="lr-card">
        <div className="lr-row"><h2>{form.id?'Edit draft':'Prepare notice'}</h2><button onClick={()=>run(()=>open(null))} disabled={busy}><Eye size={16}/>Preview sample</button></div>
        <label>Notice language</label>{selector}
        {!selected?<div className="lr-empty"><FileText size={28}/><h3>Select a customer</h3><p>Choose a name to review unpaid invoices, or preview a synthetic sample in the selected language.</p></div>:<>
          <div className="lr-row lr-summary"><div><h3>{selected.name}</h3><p>{selected.code} {selected.phone&&'•••• '+selected.phone.slice(-4)}</p></div>
            <div>All outstanding<h2>{total(rows)}</h2></div></div>
          <div className="lr-row"><h3>Outstanding invoices</h3><div className="lr-actions">
            <button onClick={()=>change({ids:rows.map(b=>b.id)})}>Select All</button><button onClick={()=>change({ids:[]})}>Clear All</button>
          </div></div>
          <table><thead><tr><th>Invoice</th><th>Billed</th><th>Received</th><th>Outstanding</th></tr></thead>
            <tbody>{rows.map(b=><tr key={b.id}>
              <td><label><input type="checkbox" checked={form.ids.includes(b.id)} onChange={e=>change({ids:e.target.checked?[...form.ids,b.id]:form.ids.filter(id=>id!==b.id)})}/> {b.invoice}</label>
                <small>{b.period.replace(/\d{4}-\d{2}-\d{2}/g,date)}</small><small>Due {b.due?date(b.due)+' · Verified':'date unverified'}</small></td>
              <td data-label="Billed">{money(b.total)}</td><td data-label="Received">{money(b.paid)}</td><td data-label="Outstanding"><strong>{money(b.balance)}</strong></td>
            </tr>)}</tbody></table>
        </>}
        <h3>Payment deadline</h3>
        <div className="lr-options">{days.map(n=><button key={n} aria-pressed={!form.custom&&form.days===n} onClick={()=>change({days:n,custom:false})}>{n} Days</button>)}
          <button aria-pressed={!!form.custom} onClick={()=>change({custom:true})}>Custom</button></div>
        {form.custom&&<label>Days from today<input type="number" min="1" max="36500" value={form.days||''} onChange={e=>change({days:Number(e.target.value)})}/></label>}
        <p>Payment requested by <strong>{deadline}</strong></p>
        <div className="lr-row lr-summary"><div>{picked.length?<><small>Selected invoices · {picked.length}</small><h2>{total(picked)}</h2></>:'Select at least one invoice.'}</div>
          <button className="primary" disabled={busy||!valid||!picked.length} onClick={()=>run(async()=>{
            const draft=await post('',{...form,action:'draft',expectedAmount:picked.reduce((sum,b)=>sum+b.balance,0)})
            setForm({...initial,language:form.language})
            await load();show(1);await open(draft)
          })}>Generate Draft</button>
        </div>
        <p>Formal issue requires legal review and owner authorization.</p>
      </section>
    </div>}
    {tab===1&&<section className="lr-card"><h2>Notice History</h2>
      {!data.history.length?<p>No notices yet. Owner samples are excluded.</p>:<table><thead><tr><th>Reference / customer</th><th>Amount</th><th>Created / deadline</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>{data.history.map((d,i)=><tr key={d._id}>
          <td><strong>{d.number||d.reference||'Draft '+(data.history.length-i)}</strong><small>{d.snapshot.name} · {languages[d.language]}</small></td>
          <td data-label="Amount">{money(d.amount)}</td>
          <td>{date(d.createdAt||d.date)}<small>Due {date(d.deadline)}</small></td>
          <td>{d.status}{d.resolved?' · Paid':''}<small>WhatsApp · Not sent</small></td>
          <td><div className="lr-actions">{d.status!=='Cancelled Draft'&&<button disabled={busy} onClick={()=>run(()=>open(d))}>Preview PDF</button>}
            {d.status==='Draft'&&<>
              {!d.resolved&&<button onClick={()=>{setForm({...identity(d),customer:d.customer,ids:d.ids.filter(id=>data.customers.find(p=>p.id===d.customer)?.bills.some(b=>b.id===id)),language:d.language,days:d.days,custom:!days.includes(d.days)});show(0)}}>Edit draft</button>}
              <button disabled={busy} onClick={()=>run(async()=>{await post('',{...identity(d),action:'cancel'});await load()})}>Cancel draft</button>
            </>}</div></td>
        </tr>)}</tbody></table>}
    </section>}
    {tab===2&&<>{selector}<Assets run={run} busy={busy} language={form.language}/></>}
    {tab===3&&<section className="lr-card"><h2>WhatsApp Template Status</h2>
      <p>Policy Blocked · Formal issuance requires separate review and authorization.</p>
      <p>Meta restricts debt collection. Formal recovery notices and owner test messages are disabled on WhatsApp, even for approved templates.</p>
      {selector}
      {Object.entries(languages).map(([key,label])=><TemplateStatus key={key} code={key} label={label}/>)}
      <div className="lr-actions"><button disabled={busy} className="primary" onClick={()=>run(()=>open(null))}>Preview sample</button><button disabled>Send Sample to Owner</button></div>
      <p>Fixed recipient +91 9409380470 · Sample data only · No messages sent</p>
    </section>}
    {proof&&<RecoveryPreview data={proof} busy={busy} close={()=>preview(null)} issue={()=>run(async()=>{
      if(!window.confirm('Approve this revision and permanently issue a signed notice?'))return
      await post('/issue',{...identity(proof.draft),confirm:true})
      preview(null);await load()
    })}/>}
  </main>
}