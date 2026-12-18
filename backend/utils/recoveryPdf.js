const copy={
  en:['Final Notice for Outstanding Payment','Draft','Date','Dear','Invoice','Period','Billed','Paid / credited','Balance','Due date','Total outstanding','Proprietor','Carried forward','Unverified'],
  hi:['बकाया राशि की वसूली हेतु अंतिम नोटिस','मसौदा','दिनांक','आदरणीय','बिल','अवधि','कुल राशि','भुगतान / जमा','बकाया','देय तिथि','कुल बकाया','स्वामिनी','पिछला बकाया','अपुष्ट'],
  gu:['બાકી રકમની વસૂલાત અંગે અંતિમ નોટિસ','મુસદ્દો','તારીખ','આદરણીય','બિલ','સમયગાળો','કુલ રકમ','ચૂકવેલ / જમા','બાકી','નિયત તારીખ','કુલ બાકી રકમ','માલિક','અગાઉની બાકી','અચકાસેલ']
}
const formal={
  en:['Notice No.','Our records show that payment remains outstanding for tiffin services we provided to you. The invoices and payments recorded against them are listed below.',
    'Please pay the full outstanding amount by %.',
    'If you have already paid, please send proof of payment to OM TIFFIN SERVICE. If you believe the balance is incorrect, please contact us with the relevant invoice details so we can review your account.',
    'If the balance remains unpaid after the deadline, OM TIFFIN SERVICE may consider recovery options available under applicable law.','Yours faithfully,'],
  gu:['નોટિસ ક્રમાંક','અમારા રેકોર્ડ મુજબ આપને અગાઉ પૂરી પાડેલી ટિફિન સેવાની રકમ બાકી છે. બિલવાર વિગતો નીચે આપેલી છે.',
    'કૃપા કરીને % સુધીમાં સંપૂર્ણ બાકી રકમ ચૂકવશો.',
    'જો આપે ચુકવણી કરી દીધી હોય તો તેનો પુરાવો OM TIFFIN SERVICE ને મોકલશો. હિસાબમાં કોઈ તફાવત જણાય તો ચકાસણી માટે સંબંધિત બિલની વિગતો સાથે અમારો સંપર્ક કરશો.',
    'નિયત તારીખ પછી પણ રકમ બાકી રહેશે તો OM TIFFIN SERVICE વસૂલાત માટે લાગુ કાયદા હેઠળ ઉપલબ્ધ વિકલ્પો પર વિચાર કરી શકે છે.','આપની વિશ્વાસુ,'],
  hi:['नोटिस संख्या','हमारे रिकॉर्ड के अनुसार आपको पहले दी गई टिफिन सेवा का भुगतान अभी बकाया है। बिलवार विवरण नीचे है।',
    'कृपया % तक पूरी बकाया राशि का भुगतान करें।',
    'यदि आप भुगतान कर चुके हैं, तो कृपया भुगतान का प्रमाण OM TIFFIN SERVICE को भेजें। यदि आपको हिसाब में कोई अंतर दिखे, तो जाँच के लिए संबंधित बिल के विवरण के साथ हमसे संपर्क करें।',
    'निर्धारित तारीख के बाद भी राशि बकाया रहने पर OM TIFFIN SERVICE वसूली के लिए लागू कानून के तहत उपलब्ध विकल्पों पर विचार कर सकती है।','भवदीया,']
}
const date=s=>s.replace(/(\d{4})-(\d{2})-(\d{2})/g,'$3/$2/$1')
const numbers={
  en:'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty thirty forty fifty sixty seventy eighty ninety hundred thousand lakh crore rupees paise and',
  hi:'शून्य एक दो तीन चार पाँच छह सात आठ नौ दस ग्यारह बारह तेरह चौदह पंद्रह सोलह सत्रह अठारह उन्नीस बीस इक्कीस बाईस तेईस चौबीस पच्चीस छब्बीस सत्ताईस अट्ठाईस उनतीस तीस इकतीस बत्तीस तैंतीस चौंतीस पैंतीस छत्तीस सैंतीस अड़तीस उनतालीस चालीस इकतालीस बयालीस तैंतालीस चवालीस पैंतालीस छियालीस सैंतालीस अड़तालीस उनचास पचास इक्यावन बावन तिरपन चौवन पचपन छप्पन सत्तावन अट्ठावन उनसठ साठ इकसठ बासठ तिरसठ चौंसठ पैंसठ छियासठ सड़सठ अड़सठ उनहत्तर सत्तर इकहत्तर बहत्तर तिहत्तर चौहत्तर पचहत्तर छिहत्तर सतहत्तर अठहत्तर उनासी अस्सी इक्यासी बयासी तिरासी चौरासी पचासी छियासी सतासी अट्ठासी नवासी नब्बे इक्यानवे बानवे तिरानवे चौरानवे पचानवे छियानवे सत्तानवे अट्ठानवे निन्यानवे सौ हज़ार लाख करोड़ रुपये पैसे और',
  gu:'શૂન્ય એક બે ત્રણ ચાર પાંચ છ સાત આઠ નવ દસ અગિયાર બાર તેર ચૌદ પંદર સોળ સત્તર અઢાર ઓગણીસ વીસ એકવીસ બાવીસ ત્રેવીસ ચોવીસ પચ્ચીસ છવ્વીસ સત્તાવીસ અઠ્ઠાવીસ ઓગણત્રીસ ત્રીસ એકત્રીસ બત્રીસ તેત્રીસ ચોત્રીસ પાંત્રીસ છત્રીસ સાડત્રીસ અડત્રીસ ઓગણચાલીસ ચાલીસ એકતાલીસ બેતાલીસ ત્રેતાલીસ ચુમ્માલીસ પિસ્તાલીસ છેતાલીસ સુડતાલીસ અડતાલીસ ઓગણપચાસ પચાસ એકાવન બાવન ત્રેપન ચોપન પંચાવન છપ્પન સત્તાવન અઠ્ઠાવન ઓગણસાઠ સાઠ એકસઠ બાસઠ ત્રેસઠ ચોસઠ પાંસઠ છાસઠ સડસઠ અડસઠ ઓગણસિત્તેર સિત્તેર એકોતેર બોતેર તોતેર ચુમોતેર પંચોતેર છોતેર સિત્યોતેર ઈઠ્યોતેર ઓગણાએંસી એંસી એક્યાસી બ્યાસી ત્ર્યાસી ચોર્યાસી પંચ્યાસી છ્યાસી સિત્યાસી ઈઠ્યાસી નેવ્યાસી નેવું એકાણું બાણું ત્રાણું ચોરાણું પંચાણું છન્નું સત્તાણું અઠ્ઠાણું નવ્વાણું સો હજાર લાખ કરોડ રૂપિયા પૈસા અને'
}
function words(amount,language){
  const list=numbers[language].split(' ')
  const [hundred,thousand,lakh,crore,rupee,paisa,and]=list.splice(-7)
  function say(n){
    for(const [size,label] of [[10000000,crore],[100000,lakh],[1000,thousand],[100,hundred]]){
      if(n>=size)return say(Math.floor(n/size))+' '+label+(n%size?' '+say(n%size):'')
    }
    if(language==='en'&&n>=20)return list[18+Math.floor(n/10)]+(n%10?' '+list[n%10]:'')
    return list[n]
  }
  const whole=Math.floor(amount/100),fraction=amount%100
  const [unit,subunit]={en:['rupee','paisa'],hi:['रुपया','पैसा'],gu:['રૂપિયો','પૈસો']}[language]
  return say(whole)+' '+(whole===1?unit:rupee)+(fraction?' '+and+' '+say(fraction)+' '+(fraction===1?subunit:paisa):'')
}

const PDFDocument=require('pdfkit')
const path=require('path')
const {validate,decode}=require('./signatureImage')
const money=n=>'₹'+(n/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2})
module.exports=function render(d,hb){
  const p=d.snapshot,t=copy[d.language]
  if(!t||!p.bills.length||p.bills.reduce((a,b)=>a+b.balance,0)!==d.amount)throw Error('Invalid notice')
  const signed=d.status==='Issued'&&/^OMTS-LN-\d{6}-\d{4,}$/.test(d.number)&&!d.sample
  const f=formal[d.language]
  const mark=d.sample?'SAMPLE — NOT A LEGAL NOTICE':signed?d.number:'DRAFT / '+t[1]
  const doc=new PDFDocument({size:'A4',margin:0,bufferPages:true,info:{Title:mark}})
  const chunks=[]
  const result=new Promise((resolve,reject)=>{
    doc.on('data',part=>chunks.push(part)).on('end',()=>resolve(Buffer.concat(chunks))).on('error',reject)
  })
  const navy='#122D52',blue='#1748AB',gold='#BA8A39'
  for(const name of ['NotoSans','NotoSansGujarati','NotoSansDevanagari'])doc.registerFont(name,path.join(__dirname,'../assets/fonts',name+'-Regular.ttf'))
  // Restrict shaping to the two Indic fonts in this document. PDFKit's default
  // fontkit shaper fails on null Gujarati mark anchors.
  for(const name of ['NotoSansGujarati','NotoSansDevanagari']){
    const file=path.join(__dirname,'../assets/fonts',name+'-Regular.ttf')
    const blob=hb.createBlob(require('fs').readFileSync(file))
    const face=hb.createFace(blob,0),font=hb.createFont(face)
    const embedded=doc.font(name)._font
    embedded.layoutRun=text=>{
      const buffer=hb.createBuffer()
      try{
        buffer.addText(text)
        buffer.guessSegmentProperties()
        hb.shape(font,buffer)
        const shaped=buffer.json(),scale=embedded.scale
        const glyphs=shaped.map(item=>embedded.font.getGlyph(item.g))
        const positions=shaped.map((v,i)=>({xAdvance:v.ax*scale,yAdvance:v.ay*scale,xOffset:v.dx*scale,yOffset:v.dy*scale,advanceWidth:glyphs[i].advanceWidth*scale}))
        return {glyphs,positions,advanceWidth:positions.reduce((sum,v)=>sum+v.xAdvance,0)}
      }finally{buffer.destroy()}
    }
    doc.on('end',()=>{font.destroy();face.destroy();blob.destroy()})
  }
  // Preserve complete Indic shaping runs and wrap only between graphemes.
  const seg=new Intl.Segmenter(d.language,{granularity:'grapheme'})
  function runs(text){
    const parts=[]
    for(const {segment} of seg.segment(text)){
      const font=/[\u0a80-\u0aff]/u.test(segment)?'NotoSansGujarati':/[\u0900-\u097f]/u.test(segment)?'NotoSansDevanagari':'NotoSans'
      if(parts.at(-1)?.font===font)parts.at(-1).s+=segment
      else parts.push({font,s:segment})
    }
    return parts
  }
  function width(s,size){return runs(s).reduce((a,r)=>a+doc.font(r.font).fontSize(size).widthOfString(r.s),0)}
  function lines(s,w,size){
    const out=[]
    let line=''
    for(const word of String(s).trim().split(/\s+/u)){
      if(line&&width(line+' '+word,size)>w){out.push(line);line=''}
      if(width(word,size)>w){
        for(const {segment} of seg.segment(word)){
          if(line&&width(line+segment,size)>w){out.push(line);line=''}
          line+=segment
        }
      }else line+=(line?' ':'')+word
    }
    return [...out,line]
  }
  function draw(s,x,y,size=10,color=navy){
    doc.markContent('Span',{actual:String(s)})
    for(const r of runs(String(s))){
      doc.font(r.font).fontSize(size).fillColor(color).text(r.s,x,y,{lineBreak:false,baseline:'alphabetic'})
      x+=doc.widthOfString(r.s)
    }
    doc.endMarkedContent()
  }
  const bar=(x,y,w,h,color)=>doc.rect(x,y,w,h).fill(color)
  let y
  function head(){
    bar(0,0,596,7,navy)
    doc.image(path.join(__dirname,'../../frontend/src/assets/logo.png'),40,28,{fit:[54,54]})
    draw(d.brand.name,106,46,16)
    draw(d.brand.contact,106,63,9)
    draw('Gandhinagar, Gujarat   •   www.omtiffinservices.com',106,78,9)
    bar(40,94,515,2,gold)
    draw(mark,40,117,11,blue)
    draw(t[2]+'   '+date(d.date),422,117,10)
    draw(t[0],40,149,17)
    y=165
    para(f[0]+'  '+(signed?d.number:d.sample?'SAMPLE-001':d.reference||'DRAFT'),10,blue)
    y+=6
  }
  function space(h){
    if(y+h>785){doc.addPage();head();return true}
    return false
  }
  function para(s,size=10,color=navy){
    for(const row of lines(s,510,size)){space(size+7);draw(row,40,y+size+1,size,color);y+=size+7}
  }
  head()
  para(t[3]+'   '+p.name+','+(p.code?'  ·  '+p.code:''),12,blue)
  if(p.phone||p.address)para([p.phone,p.address].filter(Boolean).join('   ·   '))
  y+=5;para(f[1]);y+=10
  const widths=[110,142,85,91,87]
  function cells(values,header=false){
    const rows=values.map((v,i)=>v.flatMap(s=>lines(s,widths[i]-14,9)))
    const h=14*Math.max(...rows.map(r=>r.length))+14
    if(h>548)throw Error('Invoice row too long')
    if(!header&&space(h))columns()
    bar(40,y,515,h,header?navy:'#F2F6FC')
    let x=40
    rows.forEach((r,i)=>{
      r.forEach((s,j)=>draw(s,i>1?x+widths[i]-7-width(s,9):x+7,y+16+14*j,9,header?'#FFFFFF':navy))
      x+=widths[i]
    })
    y+=h+2
  }
  function columns(){cells(t.slice(4,9).map(s=>[s]),true)}
  space(110);columns()
  for(const b of p.bills)cells([[b.invoice,date(b.issued?.slice(0,10)||t[13])],[date(b.period),t[9]+' '+date(b.due||t[13])],
    [money(b.total),...(b.carry?[t[12],money(b.carry)]:[])],[money(b.paid)],[money(b.balance)]])
  space(354);y+=8
  bar(40,y,515,36,'#E7EFFC');bar(40,y,4,36,gold)
  draw(t[10],54,y+23,12,blue)
  draw(money(d.amount),541-width(money(d.amount),14),y+23,14,blue)
  y+=45
  para(words(d.amount,d.language));y+=12
  para(f[2].replace('%',date(d.deadline)),11,blue)
  y+=6;para(f[3]);y+=6;para(f[4])
  space(148);y+=10
  para(f[5]);y+=4
  if(signed){
    for(const [key,x] of [['signature',40],['stamp',214]]){
      if(!d.assets[key])throw Error('Authorization asset missing')
      validate(d.assets[key]);doc.image(decode(d.assets[key]),x,y,{fit:[key==='stamp'?52:148,52],valign:'center'})
    }
  }else{
    draw('UNSIGNED',40,y+30,9,'#65758B')
  }
  y+=56
  para('Barochiya Daxaben Sanjaybhai',11);para(t[11]);para('OM TIFFIN SERVICE')
  const count=doc.bufferedPageRange().count
  for(let i=0;i<count;i++){
    doc.switchToPage(i);bar(40,799,515,1,gold)
    draw(mark,40,818,9);draw((i+1)+' / '+count,508,818,9)
  }
  doc.end()
  return result
}
