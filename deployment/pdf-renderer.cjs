// Pure document renderer. Receives data through stdin; never connects to any database/provider.
const fs=require('fs');
for(const name of ['http','https','net','tls']){const module=require(name);for(const method of ['request','get','connect','createConnection'])if(typeof module[method]==='function')module[method]=()=>{throw Error('PDF renderer network access disabled');};}
global.fetch=async()=>{throw Error('PDF renderer network access disabled');};
let chunks=[],size=0;
process.stdin.on('data',chunk=>{size+=chunk.length;if(size>5*1024*1024){process.stderr.write('PDF_INPUT_TOO_LARGE');process.exit(1);}chunks.push(chunk);});
process.stdin.on('end',async()=>{
 try{
  const payload=JSON.parse(Buffer.concat(chunks).toString('utf8'));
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
   const money=p=>'INR '+(p/100).toFixed(2);
   doc.pipe(process.stdout);
   doc.fillColor('#145448').fontSize(20).text('OM TIFFIN SERVICE').moveDown(0.4);
   doc.fillColor('#183048').fontSize(15).text('Online order payment receipt').moveDown();
   doc.fontSize(11).text('Order '+d._id).text('Payment received '+new Date(d.paidAt).toLocaleString('en-IN',{timeZone:'Asia/Kolkata'})+' IST');
   if(d.paymentReference)doc.text('Payment reference '+d.paymentReference);
   if(d.areaName)doc.text('Delivery area '+d.areaName);
   doc.text(d.serviceDate+'   '+d.meal+'   '+d.from+' - '+d.by+' IST').moveDown();
   for(const line of d.items) doc.text(line.quantity+' x '+line.name+'    '+money(line.linePaise)).moveDown(0.4);
   doc.text('Delivery    '+money(d.feePaise)).moveDown();
   doc.fontSize(16).fillColor('#145448').text('Paid    '+money(d.totalPaise));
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
