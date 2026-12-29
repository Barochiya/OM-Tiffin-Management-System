import assert from 'node:assert/strict';
import test from 'node:test';
import {strFromU8, unzipSync} from 'fflate';
import {metaCostSheets, toPaise, usageGroups, usageSheet, usageTotals} from './messagingUsage.js';
import {financeCsv, financeSheets, financeXlsx} from './financeExport.js';

test('finance screen keeps a full month on one page and exports every date',async()=>{
 const {readFile}=await import('node:fs/promises');const source=await readFile(new URL('../components/DailyFinanceBreakdown.jsx',import.meta.url),'utf8');
 assert.ok(Number(source.match(/const pageSize=(\d+)/)[1])>=31);
 const daily=Array.from({length:16},(_,i)=>({date:'2026-12-'+(16+i),lunchQty:i===15?7:0}));
 const sheets=financeSheets({dateRange:{from:'2026-12-16',to:'2026-12-31'},snapshot:'synthetic',summary:{},entries:[],actualReceipts:[],pgCharges:[],salaryPayments:[],daily,categoryBreakdown:[],monthlyAdjustments:[]});
 const rows=Object.values(sheets).find(sheet=>sheet.some(row=>row[0]==='2026-12-16'));assert.deepEqual(rows.at(-1).slice(0,3),['2026-12-31',undefined,7]);assert.match(financeCsv(sheets),/"2026-12-31"/);
});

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

test('WhatsApp usage totals never guess an unreported status or a charge',()=>{
 const rows=[['read','billable',3],['delivered',null,2],['failed',null,1],['unknown',null,4],['accepted','free',2]].map(([status,billing,count])=>({date:'2026-12-01',template:'t',category:'Utility',verified:false,status,billing,count}));
 assert.deepEqual(usageTotals(rows),{count:12,pending:10,sent:7,delivered:5,read:3,failed:1,unknown:4,rate:62.5});
 assert.equal(usageTotals([rows[3]]).rate,null);
 assert.equal(usageGroups(rows,'template')[0].count,12);
 assert.equal(usageSheet(rows)[2][4],'Pending verification');
 assert.deepEqual(['1','1.5','0.07','1.234','-1','','1e3'].map(toPaise),[100,150,7,null,null,null,null]);
});

test('Meta statements keep charges exact and unknown breakdowns blank of numeric values',()=>{
 const lines=[{from:'2026-12-01',to:'2026-12-15',category:'Utility',currency:'INR',kind:'invoice',paise:1234,free:2}];
 const sheets=financeSheets({messaging:{lines},dateRange:{},summary:{},entries:[],actualReceipts:[],daily:[],categoryBreakdown:[],pgCharges:[],salaryPayments:[]});
 assert.equal(sheets['Meta statements'][1][6],12.34);
 assert.equal(sheets['Meta statements'][1][8],'Unavailable');
 assert.match(financeCsv(sheets),/12\.34/);
 assert.match(strFromU8(unzipSync(financeXlsx(sheets))['xl/workbook.xml']),/Meta statements/);
});

test('Meta costs and payments export as separate, honest figures', () => {
 const messaging={lines:[],usage:[],bills:[{sourceDate:'2026-08-10',reference:null,transaction:'1-2',subtotalPaise:null,taxPaise:0,totalPaise:300,status:'purpose-pending'}],
  meta:{days:2,of:15,costDays:1,volumes:[{category:'Utility',billing:'billable',count:3,costMicro:1000}],
   templates:{currency:'INR',days:2,rows:[{id:'1',name:'om_tiffin_a',language:'en',category:'Utility',sent:6,delivered:6,read:0,costMicro:690000},{id:'2',name:'b',language:null,category:'Utility',sent:1,delivered:1,read:0,costMicro:null}]}}};
 const sheets=metaCostSheets(messaging);
 assert.deepEqual(sheets['Meta template costs'][1].slice(-2),[0.69,0.115]);
 assert.deepEqual(sheets['Meta template costs'][2].slice(-2),['Unavailable','Unavailable']);
 assert.equal(sheets['Meta category costs'][1][3],'Unavailable');
 assert.deepEqual(sheets['Meta payments'][1].slice(3),['Not shown',0,3,'Purpose pending']);
 messaging.meta.templates.currency='USD';
 assert.equal(metaCostSheets(messaging)['Meta template costs'][1][7],'Unavailable');
 assert.deepEqual(metaCostSheets(undefined),{});
});
