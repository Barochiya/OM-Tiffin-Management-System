import api from '../services/api'
import {selectedImages,markPrivatePage,paintPlacement,watermark} from './recoveryImages'
import {useEffect,useRef,useState} from 'react'
import {createPortal} from 'react-dom'
import {Download,Printer,X} from 'lucide-react'

function PdfView({pdf,allowPlacement}){
  const canvas=useRef(null)
  const [document,setDocument]=useState(null)
  const [number,setNumber]=useState(1)
  const [show,setShow]=useState(false)
  const [images,setImages]=useState(null)
  const [warning,warn]=useState('')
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
    if(!show)return
    let closed=false
    api.get('/legal-recovery/assets').then(r=>selectedImages(r.data.data)).then(result=>{
      if(closed)return
      if(!result.some(Boolean))throw Error()
      setImages(result)
    }).catch(()=>{if(!closed)warn('No usable signing images. Check Signature & Stamp Settings.')})
    return ()=>{closed=true}
  },[show])
  useEffect(()=>{
    if(!document||(show&&!images))return
    let rendering,closed=false
    document.getPage(number).then(async page=>{
      if(closed)return
      const viewport=page.getViewport({scale:2})
      // Compose off screen so an unmarked signed frame is never visible.
      const buffer=window.document.createElement('canvas')
      buffer.width=Math.ceil(viewport.width)
      buffer.height=Math.ceil(viewport.height)
      const ctx=buffer.getContext('2d')
      rendering=page.render({canvasContext:ctx,viewport})
      await rendering.promise
      if(closed)return
      if(show){
        if(number===document.numPages)await paintPlacement(page,viewport,ctx,images)
        markPrivatePage(ctx,viewport)
      }
      if(closed)return
      const target=canvas.current
      target.width=buffer.width
      target.height=buffer.height
      target.getContext('2d').drawImage(buffer,0,0)
    }).catch(()=>{
      if(closed)return
      if(show)warn('Cannot verify the signing position. Turn off placement to view the unsigned PDF.')
      else setError(true)
    })
    return ()=>{closed=true;rendering?.cancel()}
  },[document,number,show,images])
  return <div className="lr-pages">
    {error?<p>Preview unavailable. Download the PDF to review it.</p>:!document?<p>Rendering PDF…</p>:<>
      {allowPlacement&&<div className="lr-sign-toggle">
        <label><input type="checkbox" checked={show} onChange={e=>{
          setShow(e.target.checked);warn('');setImages(null)
          if(e.target.checked)setNumber(document.numPages)
        }}/> Show Signature &amp; Stamp</label>
        <small>Private preview only · Downloads and prints stay unsigned</small>
        {show&&<small role="status">{warning||(!images?'Loading saved images…':
          !images[0]?'Stamp only · No signature selected':!images[1]?'Signature only · No stamp selected':
          watermark)}</small>}
      </div>}
      {document.numPages>1&&<div className="lr-row">
        <button disabled={number===1} onClick={()=>setNumber(number-1)}>Previous</button>
        {number} / {document.numPages}
        <button disabled={number===document.numPages} onClick={()=>setNumber(number+1)}>Next</button>
      </div>}
      <canvas key={number+String(show)} aria-label="Notice PDF" className={show?'lr-private-page':undefined} hidden={!!warning||(show&&!images)} onContextMenu={e=>{if(show)e.preventDefault()}} ref={canvas}/>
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
      <PdfView pdf={data.pdf} allowPlacement={data.sample||data.draft?.status==='Draft'}/>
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
        <p>Policy Blocked · Meta restricts debt collection. WhatsApp recovery notices and owner samples are disabled.</p>
      </aside>
    </div>
  </dialog>,document.body)
}