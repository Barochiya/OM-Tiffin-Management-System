import {useEffect,useRef,useState} from 'react'
import api from '../services/api'

const watermark='SAMPLE — NOT A LEGAL NOTICE'
const roles={gu:'માલિક',hi:'स्वामिनी',en_US:'Proprietor',en:'Proprietor'}

export default function RecoveryPlacement({language,settings}){
  const canvas=useRef(null)
  const [error,fail]=useState(false)
  useEffect(()=>{
    let cancelled=false
    const ctx=canvas.current.getContext('2d')
    ctx.setTransform(4,0,0,4,0,0)
    ctx.clearRect(0,0,270,162)
    fail(false)
    async function paint(){
      const data=settings||(await api.get('/legal-recovery/assets')).data.data
      const images=await Promise.all(['signature','stamp'].map(async key=>{
        const source=data.sources[key]
        if(source==='none')return null
        const url=(source==='invoice'?data.invoice:data.uploads)[key]
        if(!/^data:image\/(png|jpeg);base64,/.test(url))throw Error()
        const image=new Image()
        image.src=url
        await image.decode()
        return image
      }))
      if(cancelled)return
      ctx.fillStyle='#fff'
      ctx.fillRect(0,0,270,162)
      ctx.fillStyle='#122d52'
      ctx.font='10px Arial'
      images.forEach((im,i)=>{
        const x=i?190:16,w=i?52:148
        if(!im){ctx.fillText(i?'No stamp':'No signature',x,55);return}
        const scale=Math.min(w/im.width,52/im.height)
        ctx.drawImage(im,x,29+(52-im.height*scale)/2,im.width*scale,im.height*scale)
      })
      ctx.font='bold 11px Arial'
      ctx.fillText('Barochiya Daxaben Sanjaybhai',16,97)
      ctx.font='10px Arial'
      ctx.fillText(roles[language],16,114)
      ctx.fillText('OM TIFFIN SERVICE',16,131)
      ctx.textAlign='center'
      ctx.font='bold 12px Arial'
      ctx.fillStyle='#9b352f'
      for(const y of [17,152])ctx.fillText(watermark,135,y)
      ctx.fillStyle='rgba(155,53,47,.55)'
      ctx.fillText(watermark,135,59,242)
      ctx.textAlign='start'
    }
    paint().catch(()=>{if(!cancelled)fail(true)})
    return ()=>{cancelled=true}
  },[settings,language])
  return <section className="lr-placement" onContextMenu={e=>e.preventDefault()}>
    <h3>Private signature &amp; stamp placement</h3>
    {error&&<p role="alert">Selected assets could not be displayed.</p>}
    <canvas ref={canvas} width="1080" height="648" aria-label={watermark}/>
    <small>Placement only · Excluded from drafts and samples</small>
  </section>
}
