export const watermark='SAMPLE — NOT A LEGAL NOTICE'

export function selectedImages(data){
  return Promise.all(['signature','stamp'].map(async key=>{
    const source=data.sources[key]
    if(source==='none')return null
    const url=(source==='invoice'?data.invoice:data.uploads)[key]
    if(!/^data:image\/(png|jpeg);base64,/.test(url))throw Error()
    const image=new Image()
    image.src=url
    await image.decode()
    return image
  }))
}

// Draw on the private canvas only. The original PDF blob never receives assets.
export async function paintPlacement(page,viewport,ctx,images){
  const {items}=await page.getTextContent()
  // The renderer puts this baseline 30pt below the top of the signing box.
  // Require the final placeholder, its known left margin and proprietor line.
  const anchor=items.slice().reverse().find(item=>item.str==='UNSIGNED')
  if(!anchor||Math.abs(anchor.transform[4]-40)>0.5||
     !items.some(item=>item.str==='Barochiya Daxaben Sanjaybhai'&&
       Math.abs(anchor.transform[5]-item.transform[5]-38)<1))throw Error('Signing position unavailable')
  const [x,y]=viewport.convertToViewportPoint(anchor.transform[4],anchor.transform[5])
  ctx.save()
  ctx.translate(x,y)
  ctx.scale(viewport.scale,viewport.scale)
  ctx.fillStyle='#fff'
  ctx.fillRect(-1,-12,65,17)
  images.forEach((image,index)=>{
    if(!image)return
    const ratio=Math.min((index?52:148)/image.width,52/image.height)
    const h=image.height*ratio
    ctx.drawImage(image,index?174:0,-30+(52-h)/2,image.width*ratio,h)
  })
  ctx.restore()
}

export function markPrivatePage(ctx,viewport){
  ctx.save()
  // The permanent sample label stays in the unused right margin.
  ctx.translate(viewport.width-13*viewport.scale,viewport.height/2)
  ctx.rotate(-Math.PI/2)
  ctx.textAlign='center'
  ctx.font='bold '+(11*viewport.scale)+'px Arial'
  ctx.fillStyle='#9b352f'
  ctx.fillText(watermark,0,0)
  ctx.restore()
}
