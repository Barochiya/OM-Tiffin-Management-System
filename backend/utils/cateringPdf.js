// A4 catering quotation and catering invoice. General documents keep their own layout.
const PDFDocument=require('pdfkit');
const path=require('path');
const navy='#112d50',gold='#c8932b',green='#11664f',ink='#22384f',muted='#5a6d81',line='#d9e2ec',soft='#f5f8fb';
const L=40,W=515,R=L+W,BOTTOM=780;
const font=s=>path.join(__dirname,'../assets/fonts/NotoSans'+(/[\u0a80-\u0aff]/.test(s)?'Gujarati':/[\u0900-\u097f]/.test(s)?'Devanagari':'')+'-Regular.ttf');
const money=paise=>'₹'+((paise||0)/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
const paise=rupees=>Math.round(Number(rupees||0)*100);
const day=v=>new Date(v).toLocaleDateString('en-IN',{timeZone:'Asia/Kolkata',day:'2-digit',month:'short',year:'numeric'});
const clock=v=>new Date(v).toLocaleTimeString('en-IN',{timeZone:'Asia/Kolkata',hour:'numeric',minute:'2-digit',hour12:true}).toUpperCase();
module.exports=({order,kind,contact,images})=>new Promise((resolve,reject)=>{
  const d=order.details,quote=kind==='quotation';
  // Never print a document whose figures disagree.
  const paid=order.payments.reduce((n,p)=>n+p.paise,0),cents=v=>Math.round(Number(v||0)*100);
  if(d.items.reduce((n,i)=>n+cents(i.rate)*i.quantity,0)!==d.subtotal
    ||d.subtotal+cents(d.delivery)+cents(d.serviceCharge)+cents(d.otherCharges)-d.deduction!==d.total
    ||order.received!==paid||order.due!==(order.cancelled?0:d.total-paid))throw new Error('Catering document totals do not reconcile');
  const doc=new PDFDocument({size:'A4',margins:{top:30,left:L,right:L,bottom:20},bufferPages:true});
  const chunks=[];
  doc.on('data',c=>chunks.push(c)).on('error',reject).on('end',()=>resolve(Buffer.concat(chunks)));
  const number=quote?order.quotation:order.invoice,title=quote?'CATERING QUOTATION':'CATERING INVOICE';
  // Latin headings use Helvetica Bold. Names may be in any script, so they use Noto Sans with a fine stroke.
  const latin=s=>/^[\x20-\x7e]*$/.test(s);
  const set=(s,size,bold)=>doc.font(bold&&latin(s)?'Helvetica-Bold':font(s)).fontSize(size);
  // The Indic fonts have no Latin letters, so mixed text is set word by word with the right font for each run.
  const mixed=s=>/[\u0900-\u097f\u0a80-\u0aff]/.test(s)&&(/[A-Za-z₹×|]/.test(s)||/[\u0900-\u097f]/.test(s)&&/[\u0a80-\u0aff]/.test(s));
  const runs=w=>w.match(/[\u0900-\u097f\u200c\u200d]+|[\u0a80-\u0aff\u200c\u200d]+|[^\u0900-\u097f\u0a80-\u0aff]+/g)||[];
  const wide=(w,size)=>runs(w).reduce((n,r)=>n+doc.font(font(r)).fontSize(size).widthOfString(r),0);
  function lines(s,size,width){
    const out=[''];
    for(let word of s.split(/(?<=\s)/)){
      if(out.at(-1)&&wide(out.at(-1)+word.trimEnd(),size)>width)out.push('');
      while(wide(word.trimEnd(),size)>width){
        let n=word.length-1;while(n>1&&wide(word.slice(0,n),size)>width)n--;
        out[out.length-1]=word.slice(0,n);word=word.slice(n);out.push('');
      }
      out[out.length-1]+=word;
    }
    return out;
  }
  const lead=size=>size*1.42+1;
  function high(s,size,width,bold){
    s=String(s??'');if(!s)return 0;
    if(mixed(s))return s.split(/\r?\n/).reduce((n,p)=>n+lines(p,size,width).length*lead(size),0);
    return set(s,size,bold).heightOfString(s,{width,lineGap:1})+(bold&&latin(s)?size*.3:0);
  }
  function put(s,x,y,width,{size=9.5,color=ink,bold=false,align='left'}={}){
    s=String(s??'');if(!s)return 0;
    const h=high(s,size,width,bold);
    if(mixed(s)){
      let ly=y;
      for(const p of s.split(/\r?\n/))for(const text of lines(p,size,width)){
        let lx=align==='right'?x+width-wide(text.trimEnd(),size):x;
        // One baseline for every run on the line.
        for(const r of runs(text)){doc.font(font(r)).fontSize(size).fillColor(color).strokeColor(color).lineWidth(.3);doc.text(r,lx,ly+size*1.07,{lineBreak:false,baseline:'alphabetic',...(bold?{stroke:true,fill:true}:{})});lx+=doc.widthOfString(r);}
        ly+=lead(size);
      }
      return h;
    }
    set(s,size,bold).fillColor(color);
    if(bold&&latin(s))y+=size*.3; // Helvetica sits higher than Noto Sans
    const stroke=bold&&!latin(s);
    if(stroke)doc.strokeColor(color).lineWidth(.3);
    doc.text(s,x,y,{width,align,lineGap:1,...(stroke?{stroke:true,fill:true}:{})});
    return h;
  }
  let y=0,repeat=null;
  const logo=path.join(__dirname,'../../frontend/src/assets/logo.png');
  function header(first){
    doc.rect(0,0,595.28,8).fill(navy).rect(0,8,595.28,2.5).fill(gold);
    if(first){
      doc.image(logo,L,28,{fit:[62,62]});
      put('OM TIFFIN SERVICE',114,34,210,{size:16,color:navy,bold:true});
      put(contact,114,56,215,{size:9,color:muted});
      put(title,320,32,R-320,{size:16,color:navy,bold:true,align:'right'});
      put(number,320,54,R-320,{size:9.5,color:gold,bold:true,align:'right'});
      put('Date: '+day(quote?order.createdAt:order.issuedAt),320,70,R-320,{size:9,color:muted,align:'right'});
      if(quote)put('Valid until: '+day(d.validUntil+'T12:00:00+05:30'),320,84,R-320,{size:9,color:muted,align:'right'});
      else if(order.quotation)put('Quotation: '+order.quotation,320,84,R-320,{size:9,color:muted,align:'right'});
      y=108;
    }else{
      doc.image(logo,L,22,{fit:[30,30]});
      put('OM TIFFIN SERVICE',78,31,200,{size:11,color:navy,bold:true});
      put(title+'  '+number,250,32,R-250,{size:9,color:muted,align:'right'});
      y=62;
    }
  }
  function next(){doc.addPage();header(false);if(repeat)repeat();}
  function room(h){if(y+h>BOTTOM)next();}
  // A long paragraph is broken into page-sized parts, never clipped.
  function para(s,x,width,options={}){
    for(let rest of String(s||'').split(/\r?\n/)){
      while(rest){
        let part=rest;
        while(high(part,options.size||9.5,width,options.bold)>150)part=part.slice(0,Math.max(1,part.lastIndexOf(' ',Math.floor(part.length*.8))>0?part.lastIndexOf(' ',Math.floor(part.length*.8)):Math.floor(part.length*.8)));
        room(high(part,options.size||9.5,width,options.bold)+2);
        y+=put(part,x,y,width,options)+2;
        rest=rest.slice(part.length).trimStart();
      }
    }
  }
  header(true);

  // Customer and event, side by side. Lines without a value are left out.
  const customer=[d.name,[d.company,d.businessDetails].filter(Boolean).join(', '),d.mobile,d.email,d.address].filter(Boolean);
  const at=d.eventAt?d.eventAt+'+05:30':'';
  const event=[['Event',d.eventName],['Date',at&&day(at)],['Time',at&&clock(at)],['Venue',d.location],['Guests',d.guests&&Number(d.guests).toLocaleString('en-IN')],['Meals',(d.eventMeals||[]).join(', ')]].filter(([,v])=>v);
  const half=event.length?(W-12)/2:W,inner=half-24;
  const h1=customer.reduce((n,v,i)=>n+high(v,i?9:12,inner,!i)+3,34),h2=event.reduce((n,[,v])=>n+Math.max(12,high(v,9,inner-48))+4,34);
  const box=Math.max(h1,event.length?h2:0);
  const card=(x,label)=>{doc.roundedRect(x,y,half,box,6).fill(soft);doc.rect(x,y+8,2.5,box-16).fill(gold);put(label,x+14,y+10,inner,{size:8,color:muted,bold:true});};
  card(L,'CUSTOMER');
  let cy=y+25;customer.forEach((v,i)=>{cy+=put(v,L+14,cy,inner,{size:i?9:12,color:i?ink:navy,bold:!i})+3;});
  if(event.length){
    const x=L+half+12;card(x,'EVENT DETAILS');cy=y+25;
    for(const [k,v] of event){put(k,x+14,cy,46,{size:9,color:muted});cy+=Math.max(12,put(v,x+62,cy,inner-48,{size:9,color:navy}))+4;}
  }
  y+=box+16;

  const cols=[[L+10,215,'left'],[L+232,68,'left'],[L+302,45,'right'],[L+352,75,'right'],[L+430,75,'right']];
  const cells=(values,at,options)=>Math.max(...values.map((v,i)=>v===''?0:put(v,cols[i][0],at,cols[i][1],{align:cols[i][2],...options,...(i===0?{size:options.first||options.size,bold:options.boldFirst}:{})})));
  function table(heading,labels,rows,draw){
    if(!rows.length)return;
    const bar=()=>{doc.rect(L,y,W,21).fill(navy);cells(labels,y+5.5,{size:8.5,color:'#ffffff',boldFirst:true});y+=27;};
    room(100);
    y+=put(heading,L,y,W,{size:11.5,color:navy,bold:true})+6;
    bar();repeat=()=>{bar();};
    rows.forEach((row,i)=>{draw(row,i);y+=5;doc.rect(L,y,W,.7).fill(line);y+=7;});
    repeat=null;y+=6;
  }
  const dishes=d.items.filter(i=>i.pricing!=='extra'),extras=d.items.filter(i=>i.pricing==='extra');
  const total=i=>paise(i.rate)*i.quantity;
  const main=(values,height)=>{room(height);y+=cells(values,y,{size:9.5,color:navy,first:10.5,boldFirst:true})+3;};
  table('Menu & packages',['Dish / package','Meal','Plates','Price / plate','Amount'],dishes,i=>{
    const h=high(i.description,10.5,215,true);
    main([i.description,i.meal==='Special / Bulk'?'Special':i.meal,i.quantity.toLocaleString('en-IN'),money(paise(i.rate)),money(total(i))],h+(i.included.length?46:16));
    if(i.about)para(i.about,L+10,W-20,{size:9,color:muted});
    if(i.included.length){
      room(32);y+=put('INCLUDED IN EACH PLATE',L+10,y+2,300,{size:7.5,color:green,bold:true})+6;
      const w=(W-40)/2;
      for(let k=0;k<i.included.length;k+=2){
        const pair=i.included.slice(k,k+2).map(v=>v.description+(v.quantity>1||v.unit!=='portion'?'  ×  '+v.quantity+(v.unit==='portion'?'':' '+v.unit):''));
        const h=Math.max(...pair.map(v=>high(v,9,w-14)));
        room(h+3);
        pair.forEach((v,n)=>{const x=L+12+n*(w+16);doc.circle(x+2.5,y+6.5,1.8).fill(gold);put(v,x+11,y,w-14,{size:9});});
        y+=h+3;
      }
    }
    if(i.instructions)para('Special instructions: '+i.instructions,L+10,W-20,{size:9,color:muted});
  });
  table('Additional chargeable items',['Item','Unit','Quantity','Rate','Amount'],extras,i=>{
    main([i.description,i.unit,i.quantity.toLocaleString('en-IN'),money(paise(i.rate)),money(total(i))],high(i.description,10.5,215,true)+8);
    if(i.about)para(i.about,L+10,W-20,{size:9,color:muted});
  });

  if(!quote&&order.payments.length){
    room(70);y+=put('Payment details',L,y,W,{size:11.5,color:navy,bold:true})+6;
    for(const p of order.payments){
      const about=[day(p.date+'+05:30'),p.method,p.reference,p.advance?'Advance':''].filter(Boolean).join('  |  ');
      room(30);
      const h=Math.max(put(about,L+10,y,250),put(p.receipt,L+270,y,150,{size:8.5,color:muted}),put(money(p.paise),L+430,y,75,{align:'right',color:green}));
      y+=h+4;doc.rect(L,y,W,.5).fill(line);y+=5;
    }
    y+=6;
  }

  const advance=order.payments.reduce((n,p)=>n+(p.advance?p.paise:0),0);
  const sums=[['Subtotal',d.subtotal],['Transportation',paise(d.delivery)],['Service charges',paise(d.serviceCharge)],['Other charges',paise(d.otherCharges)],
    ['Discount'+(d.discountType==='percent'&&d.discount?' ('+d.discount+'%)':''),-d.deduction]].filter(([k,v])=>k==='Subtotal'||v);
  const after=quote?[['Advance required',paise(d.advanceRequired)]].filter(([,v])=>v):
    [['Advance received',advance],['Other payments received',order.received-advance],['Total received',order.received]].filter(([k,v])=>v||k==='Total received');
  const sx=L+285,sw=W-285;
  const sumsHeight=sums.length*17+42+after.length*17+(quote?0:34);
  // Terms sit beside the totals when they fit; long ones flow underneath the table first.
  const notes=[['Terms and conditions',d.terms],['Special instructions',d.notes]].filter(([,v])=>v?.trim());
  const noteHeight=notes.reduce((n,[,v])=>n+high(v,8.5,265)+24,0);
  const signature=images?102:0;
  if(noteHeight>Math.max(260,sumsHeight)){
    for(const [k,v] of notes){room(40);y+=put(k,L,y,W,{size:10,color:navy,bold:true})+3;para(v,L,W,{size:8.5});y+=6;}
    notes.length=0;
  }
  room(Math.max(sumsHeight,notes.length?noteHeight:0)+signature);
  let ny=y+4;
  for(const [k,v] of notes){ny+=put(k,L,ny,265,{size:10,color:navy,bold:true})+3;ny+=put(v,L,ny,265,{size:8.5})+8;}
  const row=([k,v],color=ink)=>{put(k,sx+10,y,125,{size:9.5,color:muted});put((v<0?'- ':'')+money(Math.abs(v)),sx+120,y,sw-130,{size:9.5,color,align:'right'});y+=17;};
  y+=4;sums.forEach(r=>row(r));
  const band=(k,v,fill)=>{doc.roundedRect(sx,y,sw,27,5).fill(fill);put(k,sx+10,y+6.5,120,{size:10.5,color:'#ffffff',bold:true});put(money(v),sx+105,y+6.5,sw-115,{size:12,color:'#ffffff',align:'right',bold:true});y+=34;};
  band('Grand total',d.total,navy);
  after.forEach(r=>row(r,green));
  if(!quote){
    if(order.cancelled)band('Cancelled',0,muted);else band(order.due?'Outstanding':'Fully paid',order.due,order.due?'#9a5b06':green);
  }
  y=Math.max(y,ny)+8;
  if(images){
    const {validate,decode}=require('./signatureImage');
    doc.rect(L,y,W,.7).fill(line);
    put('For OM TIFFIN SERVICE',L,y+14,200,{size:10,color:navy,bold:true});
    for(const [name,x,caption] of [['signature',250,'Authorized signature'],['stamp',410,'Business stamp']]){
      validate(images[name]);
      doc.image(decode(images[name]),x,y+7,{fit:[145,76],align:'center',valign:'center'});
      put(caption,x,y+88,145,{size:8.5,color:muted,align:'center'});
    }
  }
  const pages=doc.bufferedPageRange().count;
  for(let i=0;i<pages;i++){
    doc.switchToPage(i);
    doc.rect(L,788,W,.7).fill(line);
    put('OM TIFFIN SERVICE   |   '+number,L,795,300,{size:8,color:muted});
    put('Page '+(i+1)+' of '+pages,R-150,795,150,{size:8,color:muted,align:'right'});
  }
  doc.end();
});
