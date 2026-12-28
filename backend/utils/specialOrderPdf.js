const PDFDocument=require('pdfkit');
const path=require('path');
module.exports=({order,kind,receipt,contact,images})=>new Promise((resolve,reject)=>{
  const d=order.details, quote=kind==='quotation', r=order.payments.find(p=>p.receipt===receipt);
  const doc=new PDFDocument({size:'A4',margin:40,bufferPages:true});
  const chunks=[];
  doc.on('data',chunk=>chunks.push(chunk)).on('error',reject).on('end',()=>resolve(Buffer.concat(chunks)));
  const navy='#112d50', blue='#1759ac', green='#11664f', muted='#475d74';
  const money=n=>'₹'+((n||0)/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
  const font=s=>path.join(__dirname,'../assets/fonts/NotoSans'+(/[\u0a80-\u0aff]/.test(s)?'Gujarati':/[\u0900-\u097f]/.test(s)?'Devanagari':'')+'-Regular.ttf');
  const date=v=>new Date(v).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata'});
  const number=r?.receipt || (quote?order.quotation:order.invoice);
  const title=r?'Payment receipt':quote?'Quotation':order.documentTitle||'Special order invoice';
  function header(){
    doc.image(path.join(__dirname,'../../frontend/src/assets/logo.png'),40,35,{fit:[56,56]});
    doc.fillColor(navy).font('Helvetica-Bold').fontSize(15).text('OM TIFFIN SERVICE',110,46);
    doc.font('Helvetica').fontSize(10).fillColor(muted).text(contact||'',110,68,{width:210});
    doc.fillColor(blue).font('Helvetica-Bold').fontSize(18).text(title,310,40,{width:245,align:'right'});
    doc.fillColor(navy).fontSize(10).text(number,310,67,{width:245,align:'right'});
    doc.rect(40,97,405,3).fill(blue).rect(445,97,110,3).fill(green);doc.y=115;
  }
  function room(h){if(doc.y+h>765){doc.addPage();header();}}
  function line(s,size=10,color=navy){
    if(!s)return;
    for(const part of String(s).split(/\r?\n/)){
      doc.font(font(part)).fontSize(size);
      room(doc.heightOfString(part,{width:515})+6);
      doc.font(font(part)).fontSize(size).fillColor(color).text(part,40,doc.y,{width:515});doc.y+=5;
    }
  }
  header();
  line((r?'Received '+r.date.replace('T',' ')+' IST':'Issued '+date(quote?order.createdAt:order.issuedAt))+
    (quote&&!r?'    |    Valid through '+d.validUntil:'')+(!quote&&order.quotation?'    |    Quote '+order.quotation:''),10,muted);
  line(d.name+'    '+d.mobile,14);line([d.company,d.businessDetails,d.address,d.email].filter(Boolean).join('  |  '));
  if(d.eventAt||d.event)line('Event   '+(d.eventAt?d.eventAt.replace('T',' ')+' IST   ':'')+d.event,10,muted);
  const widths=[192,65,65,86,107];
  // Extras can mix scripts in one name, so each run uses its own font.
  function mixed(text,x,y,width){
    doc.fontSize(9).fillColor(navy);
    for(const part of text.split('\n')){
      const runs=part.match(/[\u0a80-\u0aff\u200c\u200d]+|[\u0900-\u097f]+|[^\u0900-\u097f\u0a80-\u0aff\u200c\u200d]+/g)||[' '];
      runs.forEach((run,i)=>{const options={width,continued:i<runs.length-1};doc.font(font(run));if(i)doc.text(run,options);else doc.text(run,x,y,options);});
      y=doc.y;
    }
  }
  function row(cells,heading=false){
    const height=Math.max(...cells.map((s,i)=>doc.font(font(s)).fontSize(9).heightOfString(String(s),{width:widths[i]-12})))+15;
    if(doc.y+height>765){doc.addPage();header();if(!heading)tableHeader();}
    const y=doc.y;let x=40;
    doc.rect(x,y,515,height).fill(heading?navy:'#f1f6fb');
    cells.forEach((s,i)=>{if(order.documentTitle&&!heading&&!i)mixed(String(s),x+6,y+6,widths[i]-12);else doc.font(font(s)).fontSize(9).fillColor(heading?'white':navy).text(String(s),x+6,y+6,{width:widths[i]-12,align:i>=3?'right':'left'});x+=widths[i];});
    doc.y=y+height+2;
  }
  function tableHeader(){row(['Description','Qty','Unit','Rate','Amount'],true);}
  if(r){
    line('Against '+r.against+'    |    '+r.method+'    '+r.reference);
    if (Number.isInteger(r.outstandingPaise)) line(r.outstandingPaise ? 'Outstanding after receipt: '+money(r.outstandingPaise) : 'Fully settled');
    line('Received    '+money(r.paise),17,green);line(r.notes);
  }else{
    room(85);
    line(order.documentTitle?'Approved extras':'Confirmed menu & pricing',12,blue);
    tableHeader();
    d.items.forEach(i=>{
      const label=i.pricing?i.meal+' / '+i.pricing+'\n':'';
      row([label+i.description,i.quantity,i.unit,money(Math.round(i.rate*100))+(i.baseUnit?' / '+i.baseUnit:''),money(i.linePaise??Math.round(i.rate*100)*i.quantity)]);
      for(const part of i.included||[]){
        row(['+ '+part.description+' / '+part.quantity+' per '+i.unit,part.quantity*i.quantity,part.unit,'Included','-']);
      }
    });
    const advance=order.payments.reduce((n,v)=>n+(v.advance?v.paise:0),0);
    const totals=[['Subtotal',d.subtotal],['Delivery',Math.round(d.delivery*100)],['Other charges',Math.round(d.other*100)],['Discount',-d.deduction],[quote?'Quotation total':'Invoice total',d.total]];
    if(order.documentTitle)totals.splice(0,4);
    else if(!quote)totals.push(['Advance',advance],['Additional payments',order.received-advance]);
    if(!quote)totals.push(['Total received',order.received],['Outstanding',order.due]);
    room(totals.length*19+45);doc.y+=12;
    totals.forEach(([k,v],i)=>{
      const y=doc.y,highlight=i===totals.length-1;
      doc.font(highlight?'Helvetica-Bold':'Helvetica').fontSize(highlight?12:10).fillColor(highlight?green:navy)
        .text(k,270,y,{width:140}).font(font(money(v))).text(money(v),410,y,{width:145,align:'right'});doc.y=y+19;
    });
    if(!quote){line(order.paymentStatus,12,green);order.payments.forEach(p=>line([p.receipt,p.date.replace('T',' '),p.method,money(p.paise)].join('   '),9));}
    if(d.terms){line('Terms and conditions',11,blue);line(d.terms);}
    line(d.notes);
  }
  if(images){
    const {validate,decode}=require('./signatureImage');
    room(130);
    const y=doc.y+12;
    doc.rect(40,y,515,1).fill('#c9d9ec');
    doc.font('Helvetica-Bold').fontSize(10).fillColor(navy).text('For OM TIFFIN SERVICE',40,y+16,{width:200});
    for(const [name,x,caption] of [['signature',244,'Authorized signature'],['stamp',410,'Business stamp']]){
      validate(images[name]);
      doc.image(decode(images[name]),x,y+9,{fit:[145,78],align:'center',valign:'center'});
      doc.font('Helvetica').fontSize(9).fillColor(muted).text(caption,x,y+92,{width:145,align:'center'});
    }
  }
  const pages=doc.bufferedPageRange().count;
  for(let i=0;i<pages;i++){
    doc.switchToPage(i);doc.font('Helvetica').fontSize(9).fillColor(muted).text('OM TIFFIN SERVICE     /     '+number+'     /     '+(i+1)+' of '+pages,40,784,{width:515,align:'center'});
  }
  doc.end();
});
