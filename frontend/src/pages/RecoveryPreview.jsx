import RecoveryPlacement from './RecoveryPlacement'
import {useEffect,useRef,useState} from 'react'
import {createPortal} from 'react-dom'
import {Download,Printer,X} from 'lucide-react'

function PdfView({pdf}){
  const canvas=useRef(null)
  const [document,setDocument]=useState(null)
  const [number,setNumber]=useState(1)
  const [error,setError]=useState(false)
  useEffect(()=>{
    let task,closed=false
    async function load(){
      const [lib,worker]=await Promise.all([import('pdfjs-dist/build/pdf.mjs'),import('pdfjs-dist/build/pdf.worker.min.mjs?url')])
      if(closed)return
      lib.GlobalWorkerOptions.workerSrc=worker.default
      task=lib.getDocument({data:Uint8Array.from(atob(pdf),c=>c.charCodeAt(0)),isEvalSupported:false})
      const doc=await task.promise
      if(!closed)setDocument(doc)
    }
    load().catch(()=>{if(!closed)setError(true)})
    return ()=>{closed=true;task?.destroy()}
  },[pdf])
  useEffect(()=>{
    if(!document)return
    let rendering,closed=false
    document.getPage(number).then(page=>{
      if(closed)return
      const viewport=page.getViewport({scale:2})
      const target=canvas.current
      target.width=viewport.width
      target.height=viewport.height
      rendering=page.render({canvasContext:target.getContext('2d'),viewport})
      return rendering.promise
    }).catch(()=>{if(!closed)setError(true)})
    return ()=>{closed=true;rendering?.cancel()}
  },[document,number])
  return <div className="lr-pages">
    {error?<p>Preview unavailable. Download the PDF to review it.</p>:!document?<p>Rendering PDF…</p>:<>
      {document.numPages>1&&<div className="lr-row">
        <button disabled={number===1} onClick={()=>setNumber(number-1)}>Previous</button>
        {number} / {document.numPages}
        <button disabled={number===document.numPages} onClick={()=>setNumber(number+1)}>Next</button>
      </div>}
      <canvas aria-label="Notice PDF" ref={canvas}/>
    </>}
  </div>
}

export default function RecoveryPreview({data,close,issue,busy}){
  const [url,setUrl]=useState('')
  const frame=useRef(null)
  const dialog=useRef(null)
  useEffect(()=>{
    const blob=new Blob([Uint8Array.from(atob(data.pdf),x=>x.charCodeAt(0))],{type:'application/pdf'})
    const uri=URL.createObjectURL(blob)
    setUrl(uri)
    dialog.current.showModal()
    return ()=>URL.revokeObjectURL(uri)
  },[data])
  return createPortal(<dialog ref={dialog} className="lr lr-modal" onCancel={close}>
    <header className="lr-row">
      <h2>{data.reference} · {data.language}</h2>
      <div className="lr-actions">
        <a className="lr-button" href={url} download={data.reference+'.pdf'}><Download size={16}/>Download PDF</a>
        <button onClick={()=>frame.current.contentWindow.print()}><Printer size={16}/>Print</button>
        <button onClick={close} aria-label="Close preview"><X size={18}/></button>
      </div>
    </header>
    <div className="lr-proof">
      <PdfView pdf={data.pdf}/>
      {url&&<iframe hidden ref={frame} title="Notice PDF" src={url+'#view=FitH'}/>}
      <aside>
        <span className="lr-tag">Sending blocked</span>
        <h3>WhatsApp preview</h3>
        <p className="lr-provider">{data.template.name} · {data.template.id}</p>
        <div className="lr-message">{data.message}</div>
        {data.sample?<><p>Owner only · +91 9409380470</p><button disabled>Send Sample to Owner</button></>:<>
          {data.canIssue&&<p>Approval will permanently number and sign this revision.</p>}
          <button disabled={!data.canIssue||busy} onClick={issue}>Approve and Issue</button>
          <button disabled>Send via WhatsApp</button>
        </>}
        <p>Policy Blocked · Check provider language and approval in WhatsApp Template Status.</p>
        {(data.sample||data.draft?.status==='Draft')&&<RecoveryPlacement language={data.language}/>}
      </aside>
    </div>
  </dialog>,document.body)
}