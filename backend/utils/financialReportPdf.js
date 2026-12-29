const PDFDocument = require('pdfkit');
const path = require('path');
const fs = require('fs');
const money = value => 'Rs. ' + Number(value || 0).toLocaleString('en-IN', {minimumFractionDigits:2,maximumFractionDigits:2});
const paise = value => Math.round(Number(value || 0) * 100);
const date = value => { const d = new Date(value); return Number.isNaN(d.getTime()) ? '-' : d.toLocaleDateString('en-GB',{timeZone:'Asia/Kolkata'}); };
module.exports = (report, brand = {}) => new Promise((resolve,reject) => {
  const doc = new PDFDocument({size:'A4',margin:40,bufferPages:true,info:{Title:'OM Tiffin Financial Report',Author:brand.businessName || 'OM TIFFIN SERVICE'}}), chunks=[];
  doc.on('data',chunk=>chunks.push(chunk));doc.on('end',()=>resolve(Buffer.concat(chunks)));doc.on('error',reject);
  try {
    const L=40,W=515,BOTTOM=779,blue='#17375e',muted='#64748b',border='#dce5f1';
    const logo=path.join(__dirname,'../../frontend/src/assets/logo.png');
    const gujaratiRange=String.fromCharCode(0xA80)+'-'+String.fromCharCode(0xAFF);
    const isGujarati=new RegExp('['+gujaratiRange+']','u');
    const splitGujarati=new RegExp('(['+gujaratiRange+']+)','u');
    const font=(value,bold=false)=>isGujarati.test(String(value)) ? path.join(__dirname,'../assets/fonts/NotoSansGujarati-'+(bold?'Bold':'Regular')+'.ttf') : bold?'Helvetica-Bold':'Helvetica';
    const text=(value,x,y,w,size=9,bold=false,color='#172b49',align='left')=>{
      value=String(value??'-');const parts=value.split(splitGujarati).filter(Boolean);
      doc.fontSize(size).fillColor(color);
      parts.forEach((part,index)=>{
        doc.font(font(part,bold));const options={width:w,align,lineGap:2,continued:index<parts.length-1};
        if(index===0)doc.text(part,x,y,options);else doc.text(part,options);
      });
    };
    const height=(value,w,size=9,bold=false)=>{
      value=String(value??'-');const base=doc.font(bold?'Helvetica-Bold':'Helvetica').fontSize(size).heightOfString(value,{width:w,lineGap:2});
      return isGujarati.test(value)?Math.max(base,doc.font(font(value,bold)).fontSize(size).heightOfString(value,{width:w,lineGap:2}))+12:base;
    };
    const header=()=>{
      doc.rect(0,0,595,7).fill(blue);
      if(fs.existsSync(logo))doc.image(logo,L,25,{fit:[44,44]});
      text(brand.businessName || 'OM TIFFIN SERVICE',96,28,330,17,true,blue);
      text('FINANCIAL REPORT',96,51,300,10,true,muted);
      text(report.period || 'All time',L,84,360,11,true);
      text('Generated '+date(report.generatedAt || new Date()),385,84,170,8,false,muted,'right');
      doc.moveTo(L,106).lineTo(L+W,106).strokeColor(border).stroke();
      return 122;
    };
    let y=header();
    const total=(rows,key)=>rows.reduce((sum,row)=>sum+paise(row[key]),0)/100;
    const revenues=report.revenue || [],collections=report.collections || [],wallets=report.wallets || [],dues=report.outstanding || [];
    const walletClosing=wallets.reduce((sum,row)=>sum+Number(row.closingPaise || 0),0)/100;
    const metrics=report.expenseSummary;
    const live=!!report.dateRange;
    const summary=live?[
      ['Total Tiffins Served',metrics.totalQty,true],['Total Tiffin Earnings',(metrics.liveRevenuePaise+(metrics.walkInRevenuePaise||0)+(metrics.websiteRevenuePaise||0))/100],
      ['Total Payment Received',metrics.paymentReceivedPaise/100],['Total Expenses',metrics.expensePaise/100],
      ['Pending Bill Generation',metrics.unbilledRevenuePaise/100],['Total Customer Dues',metrics.outstandingPaise/100],
      ['Estimated Business Profit / Loss',metrics.operatingResultPaise/100],['Cash Surplus / Deficit',metrics.cashResultPaise/100],
      ['Website Earnings',(metrics.websiteRevenuePaise||0)/100],['Website Collections',(metrics.websiteReceiptsPaise||0)/100],
      ['Website refunds',(metrics.websiteRefundPaise||0)/100],['Website Tiffins',metrics.websiteQty||0,true],['Change in Website Advances',(metrics.websiteAdvanceChangePaise||0)/100],
      ['Regular Tiffin Earnings',metrics.liveRevenuePaise/100],['Walk-in Earnings',metrics.walkInRevenuePaise/100],
      ['PG Earnings',metrics.pgRevenuePaise/100],['Total Business Earnings',metrics.businessRevenuePaise/100],
      ...(metrics.approvedExtrasPaise?[['Approved Extras Earnings',metrics.approvedExtrasPaise/100]]:[]),
      ['Actual Cash Outflow',metrics.cashOutflowPaise/100],['Worker Salary Expense',metrics.salaryExpensePaise/100],
    ]:[['Gross invoice revenue',total(revenues,'grossAmount')],['Approved collections',total(collections,'amount')],['Wallet closing balance',walletClosing],['Current invoice outstanding',total(dues,'outstanding')]];
    if(!live&&metrics)summary.push(['Recorded business expenses',metrics.expensePaise/100],['Net after recorded expenses',metrics.netEarningsPaise/100]);
    if(live){text('Activity dates: '+report.dateRange.from+' through '+report.dateRange.to+' (IST)',L,y,W,10,true);y+=24;}
    const cards=items=>{
      items.forEach(([label,value,isQuantity],i)=>{const x=L+(i%2)*265,top=y+Math.floor(i/2)*51;doc.roundedRect(x,top,250,44,6).fillAndStroke('#f3f7fd',border);text(label,x+13,top+7,224,9,false,muted);text(isQuantity?Number(value??0).toLocaleString('en-IN'):money(value),x+13,top+21,224,14,true,value<0?'#a61b1b':blue);});
      y+=Math.ceil(items.length/2)*51+10;
    };
    cards(summary);
    text('Reporting basis',L,y,W,11,true,blue);y+=22;
    const notes=live?[
      'Tiffin counts use recorded meal quantities. Walk-in order values are included even when historical meal counts are unavailable.',
      'Total Payment Received follows verified receipt dates, including qualifying older-bill payments. Wallet funding and excess credits are excluded.',
      'Operating expenses follow their applicable period. Cash outflow follows actual payment dates. Historical expenses with unverified payment dates are excluded from cash.',
      'Customer dues are current unpaid invoice balances and may include prior months. Wallet figures use the selected billing period.',
    ]:['Revenue uses the actual invoice generation date. Carried balances are excluded.','Collections use approved payment receipt dates. Wallet funding and excess credits are separate from revenue.','Wallet figures reconcile the selected period. Outstanding invoices show the current amount due.','Net earnings use recorded business expenses only. Include all costs for a complete result.'];
    for(const note of notes){const h=height(note,W,9);text(note,L,y,W,9,false,muted);y+=h+9;}
    if(live){
      const warnings=[];
      const missingMeals=metrics.walkInMissingMeals ?? 0;
      const missingPaymentDates=report.missingExpensePaymentEvidence ?? 0;
      if(missingMeals>0)warnings.push(`${missingMeals} Walk-in ${missingMeals===1?'order with unverified meal quantity':'orders with unverified meal quantities'}.`);
      if(missingPaymentDates>0)warnings.push(`${missingPaymentDates} operating ${missingPaymentDates===1?'expense with an unverified payment date':'expenses with unverified payment dates'}. Verified cash outflow may be incomplete.`);
      for(const warning of warnings){const h=height(warning,W,9,true);text(warning,L,y,W,9,true,'#92400e');y+=h+7;}
    }
    if(live&&(metrics.unpricedEntries||metrics.uncertainCoverageEntries)){
      text('Partial totals: '+metrics.unpricedEntries+' entries lack pricing evidence and '+metrics.uncertainCoverageEntries+' have unresolved invoice coverage.',L,y,W,9,true,'#92400e');
    }
    if(live){
      doc.addPage();y=header();
      text('Tiffin Breakdown',L,y,W,13,true,blue);y+=25;
      cards([['Breakfast Tiffins',metrics.breakfastQty,true],['Lunch Tiffins',metrics.lunchQty,true],
        ['Dinner Tiffins',metrics.dinnerQty,true],['Total Tiffins',metrics.totalQty,true],
        ["Today's Tiffins (IST)",report.todayTiffins,true],['Charged Extra Line Items',metrics.chargedExtraItems,true]]);
      text('Advanced Financial Details',L,y,W,13,true,blue);y+=25;
      cards([['Generated Bill Amount',metrics.generatedBillPaise/100],['Current-period Invoiced Revenue',metrics.incomePaise/100],
        ['Received Against Selected-period Bills',metrics.collectionPaise/100],['Invoice-based Net Earnings / Loss',metrics.netEarningsPaise/100],
        ['Bill-linked Receipts Less Expenses',metrics.cashAfterExpensesPaise/100]]);
      text('Generated bills include carried balances. Current-period invoiced revenue excludes carry and includes qualifying walk-in orders. Bill-linked receipts follow the selected bills regardless of receipt date.',L,y,W,9,false,muted);y+=31;
      text('Invoice-based net earnings and bill-linked receipts less expenses each deduct recorded expenses from their respective totals.',L,y,W,9,false,muted);
    }
    const customer=id=>{const entry=report.customers?.[id];return entry ? entry.name+(entry.code?' / '+entry.code:'') : String(id || '-');};
    const table=(title,description,columns,rows,footnote)=>{
      doc.addPage();y=header();
      const tableHeader=()=>{text(title,L,y,W,15,true,blue);y+=25;const h=height(description,W,8);text(description,L,y,W,8,false,muted);y+=h+13;doc.rect(L,y,W,27).fill(blue);let x=L;for(const column of columns){text(column.title,x+7,y+9,column.width-14,8,true,'#ffffff',column.align || 'left');x+=column.width;}y+=27;};
      tableHeader();
      if(!rows.length){text('No records for this selection.',L+8,y+16,W-16,10,false,muted);y+=46;}
      rows.forEach((row,index)=>{
        const values=columns.map(column=>String(column.get(row)??'-'));
        const rowHeight=Math.max(27,...values.map((value,i)=>height(value,columns[i].width-14,8)+14));
        if(y+rowHeight>BOTTOM-32){doc.addPage();y=header();tableHeader();}
        doc.rect(L,y,W,rowHeight).fill(index%2?'#f5f8fc':'#ffffff');let x=L;
        values.forEach((value,i)=>{text(value,x+7,y+7,columns[i].width-14,8,false,'#172b49',columns[i].align || 'left');x+=columns[i].width;});
        y+=rowHeight;doc.moveTo(L,y).lineTo(L+W,y).strokeColor(border).lineWidth(.4).stroke();
      });
      const fh=height(footnote,W-20,9,true)+20;if(y+fh>BOTTOM){doc.addPage();y=header();}
      doc.roundedRect(L,y+10,W,fh,5).fill('#eaf1fb');text(footnote,L+10,y+20,W-20,9,true,blue);
    };
    table('1. Revenue report',report.basis==='bill-period'?'Gross value by original bill month/cycle. Carried balances excluded; original invoice timestamps remain unchanged.':'Gross invoice/order value by actual generation date. Previous carried dues and wallet funding are excluded.',[
      {title:'Invoice / order',width:139,get:r=>r.invoice},{title:'Customer',width:192,get:r=>customer(r.customer)},{title:report.basis==='bill-period'?'Bill cycle':'Generated',width:80,get:r=>report.basis==='bill-period'?'Cycle '+r.cycle:date(r.generatedAt)},{title:'Gross value',width:104,align:'right',get:r=>money(r.grossAmount)},
    ],[...revenues].sort((a,b)=>String(a.generatedAt).localeCompare(String(b.generatedAt))),'Total gross invoice revenue: '+money(total(revenues,'grossAmount')));
    table('2. Collection report',report.basis==='bill-period'?'Receipts against selected bill month/cycle, regardless of received date. Actual receipt dates shown below. Carry may be included in linked bill receipts.':'Approved invoice payments, walk-in receipts and wallet funding by receipt date. Receipt amounts do not create additional invoice revenue.',[
      {title:'Received / type',width:112,get:r=>date(r.receivedAt)+' / '+String(r.kind || '').replaceAll('-',' ')},{title:'Customer',width:182,get:r=>customer(r.customer)},{title:report.basis==='bill-period'?'Invoice / reference':'Reference / ID',width:117,get:r=>report.basis==='bill-period'?r.invoice+' / '+(r.reference || r.id):r.reference || r.id},{title:'Received',width:104,align:'right',get:r=>money(r.amount)},
    ],[...collections].sort((a,b)=>String(a.receivedAt).localeCompare(String(b.receivedAt))),'Total approved collections: '+money(total(collections,'amount')));
    table('3. Wallet reconciliation','Opening balance + credits - debits = closing balance. Adjustments and reversals remain in the underlying wallet ledger.',[
      {title:'Customer',width:167,get:r=>customer(r.customer)},{title:'Opening',width:87,align:'right',get:r=>money(r.openingPaise/100)},{title:'Credits',width:87,align:'right',get:r=>money(r.creditsPaise/100)},{title:'Debits',width:87,align:'right',get:r=>money(r.debitsPaise/100)},{title:'Closing',width:87,align:'right',get:r=>money(r.closingPaise/100)},
    ],[...wallets].sort((a,b)=>customer(a.customer).localeCompare(customer(b.customer))),wallets.every(row=>row.reconciled)?'All wallet balances reconcile. Net closing: '+money(walletClosing):'Reconciliation exceptions require review. Net closing: '+money(walletClosing));
    table('4. Outstanding report','Current unpaid invoice balances, excluding superseded carried invoices and cancelled invoices. This section is a current snapshot.',[
      {title:'Invoice',width:153,get:r=>r.invoice},{title:'Customer',width:240,get:r=>customer(r.customer)},{title:'Outstanding',width:122,align:'right',get:r=>money(r.outstanding)},
    ],[...dues].sort((a,b)=>b.outstanding-a.outstanding),'Current total invoice outstanding: '+money(total(dues,'outstanding')));
    if(report.expenses)table('5. Business expenses','Recognized manual costs and canonical payroll obligations. Cancelled entries remain in the application audit history.',[
      {title:'Period / date',width:75,get:r=>r.recognizedOn || r.expensePeriod || r.date},{title:'Category / subcategory',width:130,get:r=>[r.categoryName || r.category,r.subcategoryName].filter(Boolean).join(' / ')},{title:'Source / description',width:122,get:r=>[r.source,r.title,r.quantity&&r.unit?r.quantity+' '+r.unit:null].filter(Boolean).join(' / ')},{title:'Paid date',width:83,get:r=>r.paymentDate},{title:'Expense',width:105,align:'right',get:r=>money(r.amountPaise/100)},
    ],[...report.expenses].sort((a,b)=>String(a.date).localeCompare(String(b.date))),'Total recorded expenses: '+money(Number(report.expenseSummary?.expensePaise || 0)/100)+' | Net after recorded expenses: '+money(Number(report.expenseSummary?.netEarningsPaise || 0)/100));
    const workers=report.expenses?.filter(r=>r.payroll?.states) || [];
    if(workers.length)table('Worker Salary','Automatic employee payroll by earning date. Cash payments are separate.',[
      {title:'Date',width:67,get:r=>r.date},{title:'Employee / cycle',width:136,get:r=>[r.title,r.payroll.periodStart,r.payroll.periodEnd].join(' / ')},
      {title:'Attendance',width:111,get:r=>Object.entries(r.payroll.states).map(pair=>pair.join(' ')).join(' / ')},
      ...[['Gross','grossPaise'],['Absence','absencePaise'],['Earned','earnedPaise']].map(([title,key])=>({title,width:66,align:'right',get:r=>money(r.payroll[key]/100)})),
    ],workers,'Earned salary is an operating expense. Payroll adjustments remain in their original full payroll month.');
    const metric=(title,key,width=85)=>({title,width,align:'right',get:r=>r[key]==null?'N/A':money(r[key]/100)});
    if(report.budgets?.length)table('Monthly budgets','Spending includes provisional allocations. Unset budgets remain unavailable.',[
      {title:'Category',width:125,get:r=>r.name},metric('Budget','budgetPaise'),metric('Actual','actualPaise'),metric('Estimated','estimatePaise'),metric('Remaining','remainingPaise'),
      {title:'Used',width:50,get:r=>r.utilization==null?'N/A':r.utilization+'%'}
    ],report.budgets,'Budget plans do not change expenses.');
    if(report.suppliers?.length)table('Supplier balances','All recorded payments for bills in this selection.',[
      {title:'Supplier',width:120,get:r=>r.name},{title:'Bill / reference',width:140,get:r=>r.reference||r.id},
      metric('Bill','amountPaise'),metric('Paid','paidPaise'),metric('Outstanding','outstandingPaise')
    ],report.suppliers,'N/A indicates incomplete payment evidence.');
    if(report.gatewayCosts?.length)table('Razorpay deductions','Verified fee on provider payment date. Gross fee includes GST where reported.',[
      {title:'Reference',width:140,get:r=>r.payment+' / '+(r.utr||r.settlement||'Pending')},
      metric('Gross','grossPaise',75),metric('Base','basePaise',75),metric('GST','gstPaise',75),metric('Fee','feePaise',75),metric('Settled','netPaise',75)
    ],report.gatewayCosts,'No tax credit assumed. Settlement transfers do not add revenue.');
    const usage={};
    for(const r of report.messaging?.usage||[]){const key=r.template+'|'+r.category,g=usage[key]??={template:r.template,category:r.category,count:0,delivered:0,failed:0};g.count+=r.count;if(['delivered','read'].includes(r.status))g.delivered+=r.count;if(r.status==='failed')g.failed+=r.count;}
    if(Object.keys(usage).length)table('WhatsApp usage','Message counts by template and by the category Meta reported. Counts do not prove a charge.',[
      {title:'Template',width:215,get:r=>r.template==='Unavailable'?'Not available':r.template},{title:'Meta category',width:120,get:r=>r.category==='Unavailable'?'Not reported':r.category},
      ...[['Messages','count'],['Delivered','delivered'],['Failed','failed']].map(([title,key])=>({title,width:60,align:'right',get:r=>r[key]})),
    ],Object.values(usage).sort((a,b)=>b.count-a.count),report.messaging.lines?.length?'Verified Meta charges are listed under Business expenses.':'Actual charge unavailable / Pending verification.');
    const meta=report.messaging?.meta,costs=meta?.templates;
    const cost=v=>v==null||costs.currency!=='INR'?'N/A':(v/1e6).toFixed(2);
    if(costs?.rows?.length)table('Meta template costs','Approximate figures reported by Meta for '+costs.days+' of '+meta.of+' days, in INR.',[
      {title:'Template',width:195,get:r=>r.name},{title:'Category',width:85,get:r=>r.category},{title:'Language',width:55,get:r=>r.language||'N/A'},
      {title:'Delivered',width:60,align:'right',get:r=>r.delivered??'N/A'},{title:'Cost',width:60,align:'right',get:r=>cost(r.costMicro)},
      {title:'Per delivered',width:60,align:'right',get:r=>cost(r.costMicro!=null&&r.delivered>0?r.costMicro/r.delivered:null)}
    ],costs.rows,'Not included in expenses.');
    if(report.messaging?.bills?.length)table('Meta invoices and payments','Cash counted on the payment date. Service periods are not stated on these documents.',[
      {title:'Date',width:65,get:r=>r.sourceDate},{title:'Invoice / transaction',width:180,get:r=>(r.against?'Refund of '+r.against:r.reference||'No invoice ID')+' / '+r.transaction},
      ...[['Subtotal','subtotalPaise'],['IGST','taxPaise'],['Paid','totalPaise']].map(([title,key])=>({title,width:60,align:'right',get:r=>r[key]==null?'N/A':(r[key]/100).toFixed(2)})),
      {title:'Expense status',width:90,get:r=>({allocated:'In expenses','period-pending':'Period pending','purpose-pending':'Purpose pending',refunded:'Refunded, no cost',refund:'Refund received'})[r.status]}
    ],report.messaging.bills,'Pending amounts are not in operating expenses.');
    const allocated=report.expenses?.flatMap(r=>Object.entries(r.allocations||{}).map(([day,amount])=>({day,amount,source:r._id,basis:r.provisional?'Estimate':'Actual'})))||[];
    if(allocated.length)table('Fixed costs','Selected days only. Source payments retain their actual dates.',[
      {title:'Source',width:200,get:r=>r.source},{title:'Day',width:100,get:r=>r.day},{title:'Basis',width:100,get:r=>r.basis},metric('Expense','amount',115)
    ],allocated,'These allocations are included in operating expenses.');
    if(live&&metrics.tiffinRevenuePaise!=null)table('Tiffin economics','Excludes PG. Costs without verified attribution remain unallocated.',[
      metric('Revenue','tiffinRevenuePaise'),metric('Assigned','tiffinCostPaise'),metric('Unassigned','unallocatedPaise'),metric('Avg. sales','averageRevenuePaise'),metric('Avg. cost','averageCostPaise'),metric('Avg. profit','averageProfitPaise')
    ],[metrics],'Operating margin '+(metrics.marginPercent==null?'N/A':metrics.marginPercent+'%')+' | Tiffin margin '+(metrics.tiffinMarginPercent==null?'N/A':metrics.tiffinMarginPercent+'%'));
    if(live)table('6. Daily financial breakdown','Service quantities and earned revenue, actual receipts and recorded expenses by calendar day in IST.',[
      {title:'Date',width:66,get:r=>r.date},
      {title:'B/L/D/Total',width:61,get:r=>[r.breakfastQty,r.lunchQty,r.dinnerQty,r.totalQty].join('/')},
      ...[['Earnings','businessRevenuePaise',65],['Outflow','cashOutflowPaise',65],['Received','paymentReceivedPaise',65],['Expenses','expensePaise',65],['Profit/loss','operatingResultPaise',64],['Cash result','cashResultPaise',64]].map(([title,key,width])=>({title,width,align:'right',get:r=>money(r[key]/100)})),
    ],report.daily,'Daily business earnings: '+money((metrics.dailyBusinessRevenuePaise??metrics.businessRevenuePaise)/100)+' | Daily operating expenses: '+money((metrics.dailyExpensePaise??metrics.expensePaise)/100)+' | Monthly expense adjustments: '+money(metrics.monthlyAdjustmentPaise/100)+'. B/L/D = breakfast, lunch and dinner.');
    if (report.pgCharges?.length&&metrics.monthlyRevenueAdjustmentPaise!=null) table('Monthly Adjustments - PG earnings','Monthly PG fees follow their original billing month. Service dates show the covered period.',[
      {title:'Charge',width:135,get:r=>r._id},{title:'Original month',width:90,get:r=>r.month},
      {title:'Service period',width:185,get:r=>[r.periodStart,r.periodEnd].filter(Boolean).join(' to ')||'Unavailable'},
      {title:'Earned fee',width:105,align:'right',get:r=>money(r.feePaise/100)},
    ],report.pgCharges,'Monthly PG earnings: '+money(metrics.monthlyRevenueAdjustmentPaise/100)+' | Total business earnings: '+money(metrics.businessRevenuePaise/100));
    if (report.monthlyAdjustments?.length) table('Monthly Adjustments','Month-only operating costs and payroll obligations use their original month. Payroll retains its own cycle dates.',[
      {title:'Original month',width:80,get:r=>r.expensePeriod},{title:'Category / description',width:188,get:r=>[r.categoryName,r.title].filter(Boolean).join(' / ')},
      {title:'Payroll cycle',width:150,get:r=>r.payroll?r.payroll.periodStart+' to '+r.payroll.periodEnd:'-'},
      {title:'Amount',width:97,align:'right',get:r=>money(r.amountPaise/100)},
    ],report.monthlyAdjustments,'Daily '+money(metrics.dailyExpensePaise/100)+' + monthly adjustments '+money(metrics.monthlyAdjustmentPaise/100)+' = operating expenses '+money(metrics.expensePaise/100));
    if(report.actualReceipts)table('7. Actual receipts','Verified collections by payment date with original bill identities and billing periods.',[
      {title:'Date / source',width:105,get:r=>date(r.receivedAt)+' / '+r.kind.replaceAll('-',' ')},
      {title:'Customer',width:120,get:r=>r.customerName || customer(r.customer)},
      {title:'Original bill / period',width:110,get:r=>[r.invoice,r.year&&r.month?r.year+'-'+String(r.month).padStart(2,'0'):null,r.cycle?'Cycle '+r.cycle:null].filter(Boolean).join(' / ')},
      {title:'Method / reference',width:85,get:r=>[r.method,r.reference].filter(Boolean).join(' / ')},
      {title:'Amount',width:95,align:'right',get:r=>money(r.amountPaise/100)},
    ],report.actualReceipts,'Total verified receipts: '+money(metrics.paymentReceivedPaise/100));
    if(report.salaryPayments?.length)table('8. Payroll cash outflows','Salary payments and advances follow actual payment dates. Advances recovered through payroll are shown separately.',[
      {title:'Payment date',width:88,get:r=>r.date},{title:'Worker / month',width:128,get:r=>[r.name,r.kind==='advance'?'Salary advance':r.month].filter(Boolean).join(' / ')},
      {title:'Reference',width:123,get:r=>r.reference},{title:'Advance recovered',width:88,align:'right',get:r=>money(r.advanceRecoveredPaise/100)},
      {title:'Cash paid',width:88,align:'right',get:r=>money(r.amountPaise/100)},
    ],report.salaryPayments,'Salary payments: '+money(metrics.salaryCashPaise/100)+' | Paid advances: '+money((metrics.salaryAdvanceCashPaise??0)/100));
    const range=doc.bufferedPageRange();
    for(let i=range.start;i<range.start+range.count;i++){doc.switchToPage(i);doc.page.margins.bottom=0;doc.moveTo(L,796).lineTo(L+W,796).strokeColor(border).stroke();text('OM TIFFIN SERVICE | Financial statement',L,805,360,7,false,muted);text('Page '+(i+1)+' of '+range.count,430,805,125,7,false,muted,'right');}
    doc.end();
  }catch(error){doc.destroy();reject(error);}
});
