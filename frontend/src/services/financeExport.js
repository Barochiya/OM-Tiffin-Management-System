import {strToU8, zipSync} from 'fflate';
import {metaCostSheets, usageSheet} from './messagingUsage.js';

const rupees=paise=>Number(paise ?? 0)/100;
export function financeSheets(report){
 const summary=report.summary;
 const names=report.customers || {};
 const moneyFields=[
  ['Regular tiffin earnings','liveRevenuePaise'],['Walk-in earnings','walkInRevenuePaise'],
  ['Website refunds','websiteRefundPaise'],['Website earnings','websiteRevenuePaise'],['Website collections','websiteReceiptsPaise'],['Change in website advances','websiteAdvanceChangePaise'],
  ['PG earnings','pgRevenuePaise'],...(summary.approvedExtrasPaise?[['Approved extras earnings','approvedExtrasPaise']]:[]),['Total business earnings','businessRevenuePaise'],
  ['Total operating expenses','expensePaise'],['Operating profit or loss','operatingResultPaise'],
  ['Verified payments received','paymentReceivedPaise'],['Actual cash outflow','cashOutflowPaise'],
  ['Cash surplus or deficit','cashResultPaise'],['Worker salary obligations','salaryExpensePaise'],
  ['Actual salary payments','salaryCashPaise'],['Unbilled regular charges','unbilledRevenuePaise'],
  ['Outstanding customer balances','outstandingPaise'],
 ];
 return {
  ...(report.messaging?.lines?.length?{'Meta statements':[['Period start','Through','Source date','Type','Category','Currency','Confirmed incl. applicable tax','Tax treatment','Tax included','Fees included','Billable','Free','Verified UTC'],
   ...report.messaging.lines.map(r=>[r.from,r.to,r.sourceDate,r.kind,r.category,r.currency,rupees(r.paise),r.taxTreatment,r.taxPaise==null?'Unavailable':rupees(r.taxPaise),r.feePaise==null?'Unavailable':rupees(r.feePaise),r.billable??'Unavailable',r.free??'Unavailable',r.verifiedAt])]}:{}),
  ...(report.messaging?.usage?.length?{'WhatsApp usage':usageSheet(report.messaging.usage)}:{}),
  ...metaCostSheets(report.messaging),
  Summary:[['Metric','Value'],['From',report.dateRange.from],['Through',report.dateRange.to],['Billing cycle',report.cycle ?? 'Both'],['Snapshot',report.snapshot],
   ['Daily operating expenses',rupees(summary.dailyExpensePaise??summary.expensePaise)],['Monthly adjustments',rupees(summary.monthlyAdjustmentPaise)],
   ['Daily business earnings',rupees(summary.dailyBusinessRevenuePaise??summary.businessRevenuePaise)],['Monthly PG earnings',rupees(summary.monthlyRevenueAdjustmentPaise)],
   ...moneyFields.map(([label,key])=>[label,rupees(summary[key])]),['Paid salary advances',rupees(summary.salaryAdvanceCashPaise)],['Recorded tiffins',summary.totalQty],['Walk-in orders without meal counts',summary.walkInMissingMeals],
   ['Expenses with unverified payment dates',report.missingExpensePaymentEvidence]],
  Categories:[['Category','Subcategory','Expenses (INR)','Entries','Recorded quantities'],
   ...report.categoryBreakdown.map(row=>[row.categoryName,row.subcategoryName || '',rupees(row.amountPaise),row.count,Object.entries(row.quantities).map(([unit,value])=>value/1000+' '+unit).join(', ')])],
  Expenses:[['ID','Recorded date','Expense period','Recognized on','Payment date','Payment method','Payment status','Source','Category','Subcategory','Quantity','Unit','Description','Supplier','Reference','Status','Amount (INR)'],
   ...report.entries.map(row=>[row._id,row.date,row.expensePeriod || row.date.slice(0,7),row.recognizedOn,row.paymentDate,row.paymentMethod,row.payroll?'Automatic payroll':row.paymentStatus || 'Unverified',row.source,row.categoryName,row.subcategoryName,row.quantity?Number(row.quantity):null,row.unit,row.title,row.supplier,row.reference,row.status,rupees(row.amountPaise)])],
  Collections:[['Receipt','Source','Customer','Original bill','Bill year','Bill month','Bill cycle','Received at','Method','Reference','Amount (INR)'],
   ...report.actualReceipts.map(row=>[row.id,row.kind,row.customerName||names[row.customer]?.name||row.customer,row.invoice,row.year,row.month,row.cycle,row.receivedAt,row.method,row.reference,rupees(row.amountPaise)])],
  Payroll:[['Expense ID','Worker','Month','Period start','Period end','Obligation (INR)','Date','Shifts','Gross (INR)','Absence (INR)','Basis'],
   ...report.entries.filter(row=>row.payroll).map(row=>[row._id,row.title,row.expensePeriod,row.payroll.periodStart,row.payroll.periodEnd,rupees(row.amountPaise),row.date,Object.entries(row.payroll.states||{}).map(pair=>pair.join(' ')).join(' / '),rupees(row.payroll.grossPaise),rupees(row.payroll.absencePaise),row.subcategoryName])],
  'Salary payments':[['Reference','Worker','Payroll month','Paid on','Method','Amount (INR)','Advance recovered (INR)','Type'],
   ...report.salaryPayments.map(row=>[row.reference,row.name,row.month,row.date,row.method,rupees(row.amountPaise),rupees(row.advanceRecoveredPaise),row.kind==='advance'?'Salary advance':'Salary payment'])],
  'PG charges':[['Charge','Student','Fee month','Service from','Service through','Fee (INR)','Paid (INR)'],
   ...report.pgCharges.map(row=>[row._id,row.student,row.month,row.periodStart,row.periodEnd,rupees(row.feePaise),rupees(row.paidPaise)])],
  Daily:[['Date','Breakfast','Lunch','Dinner','Total tiffins',...moneyFields.slice(0,14).map(([name])=>name)],
   ...report.daily.map(row=>[row.date,row.breakfastQty,row.lunchQty,row.dinnerQty,row.totalQty,...moneyFields.slice(0,14).map(([,key])=>rupees(row[key]))])],
  'Monthly Adjustments':[['Expense ID','Original month','Category','Description','Payroll cycle from','Payroll cycle through','Amount (INR)'],
   ...(report.monthlyAdjustments??[]).map(row=>[row._id,row.expensePeriod,row.categoryName,row.title,row.payroll?.periodStart,row.payroll?.periodEnd,rupees(row.amountPaise)])],
  Budgets:[['Month','Category','Plan INR','Actual INR','Estimate INR','Remaining INR','Utilization %'],...(report.budgets||[]).map(r=>[r.month,r.name,r.budgetPaise==null?'N/A':rupees(r.budgetPaise),rupees(r.actualPaise),rupees(r.estimatePaise),r.remainingPaise==null?'N/A':rupees(r.remainingPaise),r.utilization??'N/A'])],
  Suppliers:[['Supplier','Expense','Date','Reference','Bill INR','Paid INR','Outstanding INR'],...(report.suppliers||[]).map(r=>[r.name,r.id,r.date,r.reference,rupees(r.amountPaise),r.paidPaise==null?'Unknown':rupees(r.paidPaise),r.outstandingPaise==null?'Unknown':rupees(r.outstandingPaise)])],
  'Website orders':[['Order','Service date','Meal','Area','Status','Tiffins','Items','Delivery INR','Payment date','Delivered','Collected INR','Earned INR','Refunded INR'],
   ...(report.websiteActivity||[]).map(r=>[r.id,r.date,r.meal,r.area,r.status,r.quantity,r.items.map(i=>i.quantity+' x '+i.name).join(', '),rupees(r.feePaise),r.paid,r.served,rupees(r.collectionPaise),rupees(r.earnedPaise),rupees(r.refundPaise||0)])],
  'Gateway fees':[['Date','Payment','Gross INR','Base INR','GST INR','Deduction INR','Settled INR','Settlement','UTR'],...(report.gatewayCosts||[]).map(r=>[r.date,r.payment,...[r.grossPaise,r.basePaise,r.gstPaise,r.feePaise,r.netPaise].map(v=>v==null?'Pending':rupees(v)),r.settlement,r.utr])],
  'Tiffin economics':[['Metric','Value'],...['marginPercent','tiffinMarginPercent','tiffinProfitPaise','averageRevenuePaise','averageCostPaise','averageProfitPaise','unallocatedPaise','estimatedPaise'].map(key=>[key,summary[key]??'N/A'])],
  'Fixed allocations':[['ID','Date','Basis','Allocated INR'],...report.entries.flatMap(row=>Object.entries(row.allocations??{}).map(([date,value])=>[row._id,date,row.provisional?'Estimate':'Actual',rupees(value)]))],
 };
}

export function financeCsv(sheets){
 const quote=value=>{
  let string=String(value ?? '');
  if(typeof value==='string'&&/^(?:[\s\uFEFF]*[=+\-@]|[\t\r\n])/.test(string))string="'"+string;
  return '"'+string.replaceAll('"','""')+'"';
 };
 return '\uFEFF'+Object.entries(sheets).flatMap(([name,rows])=>[[name],...rows,[]])
  .map(row=>row.map(quote).join(',')).join('\r\n');
}

const xml=value=>String(value ?? '').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/g,'').replace(/[<>&"']/g,character=>({'<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;',"'":'&apos;'}[character]));
const spreadsheet='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const relationships='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const packageRelationships='http://schemas.openxmlformats.org/package/2006/relationships';
const contentTypes='http://schemas.openxmlformats.org/package/2006/content-types';
const workbookType='application/vnd.openxmlformats-officedocument.spreadsheetml.';

export function financeXlsx(sheets,{formatReport=false}={}){
 const entries=Object.entries(sheets);
 const files={
  '[Content_Types].xml':`<Types xmlns="${contentTypes}"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${workbookType}sheet.main+xml"/>${entries.map((_,i)=>`<Override PartName="/xl/worksheets/sheet${i+1}.xml" ContentType="${workbookType}worksheet+xml"/>`).join('')}</Types>`,
  '_rels/.rels':`<Relationships xmlns="${packageRelationships}"><Relationship Id="rId1" Type="${relationships}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
  'xl/workbook.xml':`<workbook xmlns="${spreadsheet}" xmlns:r="${relationships}"><sheets>${entries.map(([name],i)=>`<sheet name="${xml(name)}" sheetId="${i+1}" r:id="rId${i+1}"/>`).join('')}</sheets></workbook>`,
  'xl/_rels/workbook.xml.rels':`<Relationships xmlns="${packageRelationships}">${entries.map((_,i)=>`<Relationship Id="rId${i+1}" Type="${relationships}/worksheet" Target="worksheets/sheet${i+1}.xml"/>`).join('')}</Relationships>`,
 };
 if(formatReport){
  files['[Content_Types].xml']=files['[Content_Types].xml'].replace('</Types>',`<Override PartName="/xl/styles.xml" ContentType="${workbookType}styles+xml"/></Types>`);
  files['xl/_rels/workbook.xml.rels']=files['xl/_rels/workbook.xml.rels'].replace('</Relationships>',`<Relationship Id="reportStyles" Type="${relationships}/styles" Target="styles.xml"/></Relationships>`);
  files['xl/styles.xml']=`<styleSheet xmlns="${spreadsheet}"><numFmts count="2"><numFmt numFmtId="164" formatCode="&quot;INR&quot; #,##0.00"/><numFmt numFmtId="165" formatCode="dd mmm yyyy hh:mm"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF142C4C"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="4"><xf xfId="0"/><xf xfId="0" fontId="1" fillId="2" applyFont="1" applyFill="1"/><xf xfId="0" numFmtId="164" applyNumberFormat="1"/><xf xfId="0" numFmtId="165" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`;
 }
 entries.forEach(([name,rows],index)=>{
  const columnName=column=>String.fromCharCode(65+column);
  const cell=(value,column,row)=>{
   const ref=columnName(column)+(row+1);
   const header=formatReport&&row===0?' s="1"':'';
   if(value==null)return `<c r="${ref}"/>`;
   if(formatReport&&value instanceof Date)return `<c r="${ref}" s="3"><v>${value.getTime()/86400000+25569}</v></c>`;
   if(typeof value==='number'&&Number.isFinite(value)){
    const currency=formatReport&&(String(rows[0][column]).endsWith('(INR)')||(name==='Summary'&&String(rows[row][0]).endsWith('(INR)')));
    return `<c r="${ref}"${currency?' s="2"':header}><v>${value}</v></c>`;
   }
   return `<c r="${ref}"${header} t="inlineStr"><is><t xml:space="preserve">${xml(value)}</t></is></c>`;
  };
  const cols=formatReport?rows[0].map((_,i)=>{
   const width=Math.max(16,Math.min(64,rows.reduce((max,row)=>Math.max(max,String(row[i] instanceof Date?'00 Xxx 0000 00:00':row[i]??'').length),0)+3));
   return `<col min="${i+1}" max="${i+1}" width="${width}" customWidth="1"/>`;
  }).join(''):`<col min="1" max="${rows[0].length}" width="22" customWidth="1"/>`;
  const filter=formatReport&&name!=='Summary'?`<autoFilter ref="A1:${columnName(rows[0].length-1)}${rows.length}"/>`:'';
  files[`xl/worksheets/sheet${index+1}.xml`]=`<worksheet xmlns="${spreadsheet}"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${cols}</cols><sheetData>${rows.map((row,i)=>`<row r="${i+1}">${row.map((value,column)=>cell(value,column,i)).join('')}</row>`).join('')}</sheetData>${filter}</worksheet>`;
 });
 return zipSync(Object.fromEntries(Object.entries(files).map(([name,data])=>[name,strToU8(data)])));
}
