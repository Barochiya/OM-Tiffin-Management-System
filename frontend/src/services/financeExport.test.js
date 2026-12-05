import assert from 'node:assert/strict';
import test from 'node:test';
import {strFromU8, unzipSync} from 'fflate';
import {financeCsv, financeSheets, financeXlsx} from './financeExport.js';

test('finance exports preserve numeric totals, original bill details and inert descriptions',()=>{
 const report={
  dateRange:{from:'2026-12-01',to:'2026-12-31'},snapshot:'synthetic',
  summary:{expensePaise:300000,cashOutflowPaise:1500000,businessRevenuePaise:450000},
  entries:[{_id:'expense',date:'2026-12-01',title:'=HYPERLINK("synthetic")',amountPaise:300000}],
  actualReceipts:[{id:'receipt',invoice:'INV-NOVEMBER',year:2026,month:11,cycle:2,receivedAt:'2026-12-05',amountPaise:9995}],
  pgCharges:[],salaryPayments:[],daily:[],categoryBreakdown:[],
 };
 const sheets=financeSheets(report);
 assert.deepEqual(sheets.Summary.find(row=>row[0]==='Actual cash outflow'),['Actual cash outflow',15000]);
 assert.equal(sheets.Expenses[1].at(-1),3000);
 assert.equal(sheets.Collections[1].at(-1),99.95);
 const csv=financeCsv(sheets);
 assert.match(csv,/"INV-NOVEMBER","2026","11","2","2026-12-05"/);
 assert.ok(csv.includes(`"'=HYPERLINK(""synthetic"")"`));
 const files=unzipSync(financeXlsx(sheets));
 assert.match(strFromU8(files['xl/workbook.xml']),/name="Collections"/);
 const expenseSheet=strFromU8(files['xl/worksheets/sheet3.xml']);
 assert.match(expenseSheet,/<c r="Q2"><v>3000<\/v><\/c>/);
 assert.match(expenseSheet,/<c r="M2" t="inlineStr">/);
 assert.doesNotMatch(expenseSheet,/<f>/);
 assert.match(strFromU8(files['xl/worksheets/sheet4.xml']),/<v>99.95<\/v>/);
});
