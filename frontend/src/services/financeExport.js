import {strToU8, zipSync} from 'fflate';

const rupees=paise=>Number(paise ?? 0)/100;
export function financeSheets(report){
 const summary=report.summary;
 const names=report.customers || {};
 const moneyFields=[
  ['Regular tiffin earnings','liveRevenuePaise'],['Walk-in earnings','walkInRevenuePaise'],
  ['PG earnings','pgRevenuePaise'],['Total business earnings','businessRevenuePaise'],
  ['Total operating expenses','expensePaise'],['Operating profit or loss','operatingResultPaise'],
  ['Verified payments received','paymentReceivedPaise'],['Actual cash outflow','cashOutflowPaise'],
  ['Cash surplus or deficit','cashResultPaise'],['Worker salary obligations','salaryExpensePaise'],
  ['Actual salary payments','salaryCashPaise'],['Unbilled regular charges','unbilledRevenuePaise'],
  ['Outstanding customer balances','outstandingPaise'],
 ];
 return {
  Summary:[['Metric','Value'],['From',report.dateRange.from],['Through',report.dateRange.to],['Billing cycle',report.cycle ?? 'Both'],['Snapshot',report.snapshot],
   ['Daily operating expenses',rupees(summary.dailyExpensePaise??summary.expensePaise)],['Monthly adjustments',rupees(summary.monthlyAdjustmentPaise)],
   ['Daily business earnings',rupees(summary.dailyBusinessRevenuePaise??summary.businessRevenuePaise)],['Monthly PG earnings',rupees(summary.monthlyRevenueAdjustmentPaise)],
   ...moneyFields.map(([label,key])=>[label,rupees(summary[key])]),['Paid salary advances',rupees(summary.salaryAdvanceCashPaise)],['Recorded tiffins',summary.totalQty],['Walk-in orders without meal counts',summary.walkInMissingMeals],
   ['Expenses with unverified payment dates',report.missingExpensePaymentEvidence]],
  Categories:[['Category','Subcategory','Expenses (INR)','Entries','Recorded quantities'],
   ...report.categoryBreakdown.map(row=>[row.categoryName,row.subcategoryName || '',rupees(row.amountPaise),row.count,Object.entries(row.quantities).map(([unit,value])=>value/1000+' '+unit).join(', ')])],
  Expenses:[['ID','Recorded date','Expense period','Recognized on','Payment date','Payment method','Payment status','Source','Category','Subcategory','Quantity','Unit','Description','Supplier','Reference','Status','Amount (INR)'],
   ...report.entries.map(row=>[row._id,row.date,row.expensePeriod || row.date.slice(0,7),row.recognizedOn,row.paymentDate,row.paymentMethod,row.paymentStatus || 'Unverified',row.source,row.categoryName,row.subcategoryName,row.quantity?Number(row.quantity):null,row.unit,row.title,row.supplier,row.reference,row.status,rupees(row.amountPaise)])],
  Collections:[['Receipt','Source','Customer','Original bill','Bill year','Bill month','Bill cycle','Received at','Method','Reference','Amount (INR)'],
   ...report.actualReceipts.map(row=>[row.id,row.kind,row.customerName||names[row.customer]?.name||row.customer,row.invoice,row.year,row.month,row.cycle,row.receivedAt,row.method,row.reference,rupees(row.amountPaise)])],
  Payroll:[['Expense ID','Worker','Month','Period start','Period end','Obligation (INR)','Settled (INR)','Payable (INR)'],
   ...report.entries.filter(row=>row.payroll).map(row=>[row._id,row.title,row.expensePeriod,row.payroll.periodStart,row.payroll.periodEnd,rupees(row.amountPaise),rupees(row.payroll.paidPaise),rupees(row.payroll.balancePaise)])],
  'Salary payments':[['Reference','Worker','Payroll month','Paid on','Method','Amount (INR)','Advance recovered (INR)','Type'],
   ...report.salaryPayments.map(row=>[row.reference,row.name,row.month,row.date,row.method,rupees(row.amountPaise),rupees(row.advanceRecoveredPaise),row.kind==='advance'?'Salary advance':'Salary payment'])],
  'PG charges':[['Charge','Student','Fee month','Service from','Service through','Fee (INR)','Paid (INR)'],
   ...report.pgCharges.map(row=>[row._id,row.student,row.month,row.periodStart,row.periodEnd,rupees(row.feePaise),rupees(row.paidPaise)])],
  Daily:[['Date','Breakfast','Lunch','Dinner','Total tiffins',...moneyFields.slice(0,11).map(([name])=>name)],
   ...report.daily.map(row=>[row.date,row.breakfastQty,row.lunchQty,row.dinnerQty,row.totalQty,...moneyFields.slice(0,11).map(([,key])=>rupees(row[key]))])],
  'Monthly Adjustments':[['Expense ID','Original month','Category','Description','Payroll cycle from','Payroll cycle through','Amount (INR)'],
   ...(report.monthlyAdjustments??[]).map(row=>[row._id,row.expensePeriod,row.categoryName,row.title,row.payroll?.periodStart,row.payroll?.periodEnd,rupees(row.amountPaise)])],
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

export function financeXlsx(sheets){
 const entries=Object.entries(sheets);
 const files={
  '[Content_Types].xml':`<Types xmlns="${contentTypes}"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${workbookType}sheet.main+xml"/>${entries.map((_,i)=>`<Override PartName="/xl/worksheets/sheet${i+1}.xml" ContentType="${workbookType}worksheet+xml"/>`).join('')}</Types>`,
  '_rels/.rels':`<Relationships xmlns="${packageRelationships}"><Relationship Id="rId1" Type="${relationships}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
  'xl/workbook.xml':`<workbook xmlns="${spreadsheet}" xmlns:r="${relationships}"><sheets>${entries.map(([name],i)=>`<sheet name="${xml(name)}" sheetId="${i+1}" r:id="rId${i+1}"/>`).join('')}</sheets></workbook>`,
  'xl/_rels/workbook.xml.rels':`<Relationships xmlns="${packageRelationships}">${entries.map((_,i)=>`<Relationship Id="rId${i+1}" Type="${relationships}/worksheet" Target="worksheets/sheet${i+1}.xml"/>`).join('')}</Relationships>`,
 };
 entries.forEach(([,rows],index)=>{
  const cell=(value,column,row)=>{
   const ref=String.fromCharCode(65+column)+(row+1);
   if(value==null)return `<c r="${ref}"/>`;
   if(typeof value==='number'&&Number.isFinite(value))return `<c r="${ref}"><v>${value}</v></c>`;
   return `<c r="${ref}" t="inlineStr"><is><t xml:space="preserve">${xml(value)}</t></is></c>`;
  };
  files[`xl/worksheets/sheet${index+1}.xml`]=`<worksheet xmlns="${spreadsheet}"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="${rows[0].length}" width="22" customWidth="1"/></cols><sheetData>${rows.map((row,i)=>`<row r="${i+1}">${row.map((value,column)=>cell(value,column,i)).join('')}</row>`).join('')}</sheetData></worksheet>`;
 });
 return zipSync(Object.fromEntries(Object.entries(files).map(([name,data])=>[name,strToU8(data)])));
}
