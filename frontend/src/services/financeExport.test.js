import assert from 'node:assert/strict';
import test from 'node:test';
import {strFromU8, unzipSync} from 'fflate';
import {financeCsv, financeSheets, financeXlsx} from './financeExport.js';

test('finance exports preserve numeric totals, original bill details and inert descriptions',()=>{
 const report={
  dateRange:{from:'2026-12-01',to:'2026-12-31'},snapshot:'synthetic',
  summary:{expensePaise:320000,dailyExpensePaise:300000,monthlyAdjustmentPaise:20000,cashOutflowPaise:1500000,businessRevenuePaise:450000},
  entries:[{_id:'expense',date:'2026-12-01',title:'=HYPERLINK("synthetic")',amountPaise:300000}],
  actualReceipts:[{id:'receipt',invoice:'INV-NOVEMBER',year:2026,month:11,cycle:2,receivedAt:'2026-12-05',amountPaise:9995}],
  pgCharges:[],salaryPayments:[],daily:[],categoryBreakdown:[],
  monthlyAdjustments:[{_id:'rent',expensePeriod:'2026-12',amountPaise:20000,categoryName:'Rent'}],
 };
 const sheets=financeSheets(report);
 assert.deepEqual(sheets.Summary.find(row=>row[0]==='Actual cash outflow'),['Actual cash outflow',15000]);
 assert.equal(sheets.Expenses[1].at(-1),3000);
 assert.equal(sheets.Collections[1].at(-1),99.95);
 assert.deepEqual(sheets.Summary.find(row=>row[0]==='Monthly adjustments'),['Monthly adjustments',200]);
 assert.deepEqual(sheets['Monthly Adjustments'][1].slice(0,3),['rent','2026-12','Rent']);
 const csv=financeCsv(sheets);
 assert.match(csv,/"INV-NOVEMBER","2026","11","2","2026-12-05"/);
 assert.ok(csv.includes(`"'=HYPERLINK(""synthetic"")"`));
 const files=unzipSync(financeXlsx(sheets));
 assert.match(strFromU8(files['xl/workbook.xml']),/name="Collections"/);
 assert.match(strFromU8(files['xl/workbook.xml']),/name="Monthly Adjustments"/);
 const expenseSheet=strFromU8(files['xl/worksheets/sheet3.xml']);
 assert.match(expenseSheet,/<c r="Q2"><v>3000<\/v><\/c>/);
 assert.match(expenseSheet,/<c r="M2" t="inlineStr">/);
 assert.doesNotMatch(expenseSheet,/<f>/);
 assert.match(strFromU8(files['xl/worksheets/sheet4.xml']),/<v>99.95<\/v>/);
});

test('Meta statements keep charges exact and unknown breakdowns blank of numeric values',()=>{
 const lines=[{from:'2026-12-01',to:'2026-12-15',category:'Utility',currency:'INR',kind:'invoice',paise:1234,free:2}];
 const sheets=financeSheets({messaging:{lines},dateRange:{},summary:{},entries:[],actualReceipts:[],daily:[],categoryBreakdown:[],pgCharges:[],salaryPayments:[]});
 assert.equal(sheets['Meta statements'][1][6],12.34);
 assert.equal(sheets['Meta statements'][1][8],'Unavailable');
 assert.match(financeCsv(sheets),/12\.34/);
 assert.match(strFromU8(unzipSync(financeXlsx(sheets))['xl/workbook.xml']),/Meta statements/);
});
