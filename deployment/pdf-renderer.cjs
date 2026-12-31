// Pure document renderer. Receives data through stdin; never connects to any database/provider.
const fs=require('fs');
for(const name of ['http','https','net','tls']){const module=require(name);for(const method of ['request','get','connect','createConnection'])if(typeof module[method]==='function')module[method]=()=>{throw Error('PDF renderer network access disabled');};}
global.fetch=async()=>{throw Error('PDF renderer network access disabled');};
let chunks=[],size=0;
process.stdin.on('data',chunk=>{size+=chunk.length;if(size>5*1024*1024){process.stderr.write('PDF_INPUT_TOO_LARGE');process.exit(1);}chunks.push(chunk);});
process.stdin.on('end',async()=>{
 try{
  const payload=JSON.parse(Buffer.concat(chunks).toString('utf8'));
  if(payload.type==='special-order'){process.stdout.write(await require('./backend/utils/specialOrderPdf')(payload.data));return;}
  if(payload.type==='recovery'){
   process.stdout.write(await require('./backend/utils/recoveryPdf')(payload.data,await require('./backend/node_modules/harfbuzzjs')));return;
  }
  if(payload.type==='recovery-image'){
   require('./backend/utils/signatureImage').validate(payload.image);process.stdout.write('OK');return;
  }
  if(payload.type==='wallet-qr'){
   if(typeof payload.uri!=='string'||!payload.uri.startsWith('upi://pay?')||payload.uri.length>512)throw Error('Invalid UPI QR');
   const QRCode=require('./backend/node_modules/qrcode');
   process.stdout.write(await QRCode.toBuffer(payload.uri,{width:480,margin:4}));
   return;
  }
  if(payload.type==='website-receipt'){
   const PDFDocument=require('./backend/node_modules/pdfkit');
   const d=payload.data, doc=new PDFDocument({size:'A4',margin:48});
   const path=require('path'), navy='#132E51',green=d.primary||'#036753',money=p=>'₹'+(p/100).toFixed(2);
   const font=name=>path.join(__dirname,'backend/assets/fonts/NotoSans'+name+'-Regular.ttf');
   doc.pipe(process.stdout);
   const text=(value,x,y,width,size=10,color=navy,align='left')=>{
     const str=String(value??'').replace(/[\r\n]+/g,' ');
     doc.font(font(/[\u0a80-\u0aff]/.test(str)?'Gujarati':/[\u0900-\u097f]/.test(str)?'Devanagari':''));
     doc.fontSize(size).fillColor(color).text(str,x,y,{width,align,height:size*1.65,ellipsis:true});
   };
   const date=new Date(d.paidAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata',dateStyle:'medium',timeStyle:'short'});
   const clock=t=>{const [h,m]=t.split(':');return (+h%12||12)+':'+m+(h<12?' AM':' PM')};
   const header=()=>{
     doc.image(path.join(__dirname,'frontend/src/assets/logo.png'),40,34,{fit:[62,62]});
     text('OM TIFFIN SERVICE',115,39,275,19);
     text(d.contact||'www.omtiffinservices.com',115,70,300);
     text(d._id==='SAMPLE'?'SAMPLE ONLY':'PAID  /  VERIFIED',370,47,182,13,green,'right');
     doc.rect(40,110,512,3).fill('#DAA534');
     text('Receipt  WEB-'+d._id,40,128,310,12);
     text(date+' IST',342,128,210,10,green,'right');
     text('Order  '+d._id,40,155,300);
     text((d.method||'Razorpay')+'  '+d.paymentReference,293,155,259,10,navy,'right');
     text(d.customerName,40,187,270,12);text(d.mobileNumber,315,187,237,11,navy,'right');
     text(d.serviceDate+'   '+d.meal+'   '+clock(d.from)+' – '+clock(d.by)+' IST',40,211,300);
     text(d.areaName,345,211,207,10,navy,'right');
     doc.rect(40,244,512,30).fill(navy);
     for(const [i,key] of ['Item','Qty','Unit price','Amount'].entries())text(key,[52,287,335,435][i],251,[226,38,90,106][i],10,'white',i?'right':'left');
   };
   header();
   let y=276;
   for(const [i,line] of d.items.entries()){
     if(y>718){doc.addPage();header();y=276}
     if(i%2===0)doc.rect(40,y,512,27).fill('#F0F6FA');
     text(line.name,52,y+6,226);text(line.quantity,287,y+6,38,10,navy,'right');
     text(money(line.unitPaise),335,y+6,90,10,navy,'right');text(money(line.linePaise),435,y+6,106,10,navy,'right');y+=27;
   }
   if(y>550){doc.addPage();header();y=276}
   y+=14;
   for(const [label,p] of [['Food subtotal',d.subtotalPaise],['Delivery',d.feePaise],['Coupon',-d.promotion?.discount],['Rewards',-d.promotion?.redeemed]]){
     if(!Number.isFinite(p)||(!p&&label!=='Delivery'))continue;
     text(label,240,y,168,10,navy,'right');text(money(p),420,y,121,10,navy,'right');y+=21;
   }
   doc.rect(40,y,512,37).fill(green);
   text('Amount paid',52,y+7,220,14,'white');text(money(d.totalPaise),300,y+7,241,14,'white','right');
   if(d.promotion?.earn)text('Eligible after delivery: '+money(d.promotion.earn)+' • '+d.promotion.days+' days',40,y+45,505);
   text(d.footer||'Thank you for choosing OM Tiffin Service',40,741,512,10,green,'center');
   text('www.omtiffinservices.com',40,758,512,10,navy,'center');
   doc.end();return;
  }
  if(payload.type==='financial-report'){
   if(!payload.data||typeof payload.data!=='object')throw Error('Invalid report data');
   process.stdout.write(await require('./backend/utils/financialReportPdf')(payload.data,payload.brand || {}));return;
  }
  if(payload.type==='online-payments'){
   if(!payload.data||typeof payload.data!=='object')throw Error('Invalid online payment report');
   process.stdout.write(await require('./backend/utils/onlinePaymentsPdf')(payload.data));return;
  }
  const designModule=require('./backend/utils/documentDesign');
  if(payload.operation==='validate-design'){process.stdout.write(JSON.stringify(designModule.validate(payload.design,payload.type)));return;}
  if(!['bill','receipt','salary','pg','walk-in'].includes(payload.type)||!payload.data||typeof payload.data!=='object')throw Error('Invalid PDF payload');
  const design=designModule.validate(payload.design||designModule.defaults(payload.type),payload.type);designModule.load=async()=>design;
  if(payload.type==='bill'&&payload.images){
   for(const key of ['stamp','signature'])require('./backend/utils/signatureImage').validate(payload.images[key]||'');
   design.images=payload.images;
  }
  let bytes;
  if(payload.type==='walk-in') bytes=await require('./backend/utils/walkInReceiptPdf')(payload.data,payload.customer,design);
  else if(payload.type==='pg')bytes=await require('./backend/utils/pgReceiptPdf')(payload.data,design);
  else if(payload.type==='salary')bytes=await require('./backend/utils/salarySlipPdf')(payload.data,design);
  else if(payload.type==='bill')bytes=await require('./backend/utils/billPdfGenerator')(payload.data,payload.customer||payload.data.customer||{});
  else bytes=await require('./backend/utils/receiptPdfGenerator')({...payload.data,customer:payload.customer||payload.data.customer||{}});
  if(!Buffer.isBuffer(bytes)||!bytes.subarray(0,5).equals(Buffer.from('%PDF-')))throw Error('Invalid PDF result');
  process.stdout.write(bytes);
 }catch{process.stderr.write('PDF_RENDER_FAILED');process.exitCode=1;}
});
