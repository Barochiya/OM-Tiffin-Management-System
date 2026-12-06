import {useState} from 'react';
import {Bar, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis} from 'recharts';

const fields=[
  ['breakfastQty','Breakfast'],['lunchQty','Lunch'],['dinnerQty','Dinner'],['totalQty','Total Tiffins'],
  ['businessRevenuePaise','Business Earnings'],['unbilledRevenuePaise','Pending Bill Generation'],
  ['paymentReceivedPaise','Payment Received'],['expensePaise','Operating Expenses'],['cashOutflowPaise','Cash Outflow'],
  ['operatingResultPaise','Estimated Profit / Loss'],['cashResultPaise','Cash Surplus / Deficit'],
];
const count=value=>Number(value??0).toLocaleString('en-IN');
const format=(key,value,money)=>key.endsWith('Paise')?money(value):count(value);
const pageSize=15;

export default function DailyFinanceBreakdown({daily,entries=[],monthlyAdjustments=[],pgCharges=[],today,summary,money}){
  const [page,setPage]=useState(0);
  const rows=daily.slice(page*pageSize,(page+1)*pageSize);
  const elapsed=daily.filter(row=>row.date<=today);
  const costsByDay=new Map();
  for(const entry of entries){
    if(!entry.recognizedOn||entry.status!=='active')continue;
    const categories=costsByDay.get(entry.recognizedOn)??new Map();
    const category=categories.get(entry.category)??{name:entry.categoryName,amount:0};
    category.amount+=entry.amountPaise;
    categories.set(entry.category,category);
    costsByDay.set(entry.recognizedOn,categories);
  }
  const charts=[
    {name:'Daily tiffin count',bars:[['breakfastQty','Breakfast','#b45309'],['lunchQty','Lunch','#2563eb'],['dinnerQty','Dinner','#7c3aed']],lines:[['totalQty','Total tiffins','#0f766e']]},
    {name:'Daily earnings, expenses and payments',bars:[['businessRevenuePaise','Business earnings','#2563eb'],['expensePaise','Operating expenses','#b45309']],lines:[['paymentReceivedPaise','Payment received','#047857'],['cashOutflowPaise','Cash outflow','#7c3aed']]},
  ];
  return <>
    <section className="grid gap-4 xl:grid-cols-2" aria-label="Daily finance charts">
      {charts.map(({name,bars,lines})=><div key={name} className="min-w-0 rounded-2xl border border-slate-200 bg-white p-3 sm:p-5">
        <h2 className="mb-4 text-lg font-bold text-slate-900">{name}</h2>
        {elapsed.length>0?
          <div role="group" aria-label={name} className="h-72 min-w-0">
            <ResponsiveContainer width="100%" height="100%" minWidth={0}>
              <ComposedChart data={elapsed} margin={{top:8,right:8,left:0,bottom:4}}>
                <CartesianGrid vertical={false} stroke="#e2e8f0"/>
                <XAxis dataKey="date" tickFormatter={day=>day.slice(5)} minTickGap={24} tick={{fontSize:10}}/>
                <YAxis width={62} tickFormatter={value=>format(bars[0][0],value,money)} tick={{fontSize:10}}/>
                <Tooltip labelFormatter={date=>'Date '+date} formatter={(value,label,item)=>[format(item.dataKey,value,money),label]}/>
                <Legend wrapperStyle={{fontSize:12}}/>
                {bars.map(([key,label,color])=><Bar key={key} dataKey={key} name={label} fill={color} radius={[3,3,0,0]} isAnimationActive={false}/>)}
                {lines.map(([key,label,color])=><Line key={key} dataKey={key} name={label} stroke={color} strokeWidth={2} dot={elapsed.length<=15} isAnimationActive={false}/>)}
              </ComposedChart>
            </ResponsiveContainer>
          </div>:<p className="py-8 text-sm text-slate-600">No elapsed dates in the selected period.</p>}
      </div>)}
    </section>
    <section className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
      <h2 className="text-lg font-bold text-slate-900">Generated bills and unbilled tiffins</h2>
      <div className="mt-4 space-y-3">
        {[
          ['Generated bill amount',summary.generatedBillPaise,'bg-blue-700'],
          ['Unbilled tiffin revenue',summary.unbilledRevenuePaise,'bg-violet-700'],
        ].map(([label,value,color])=><div key={label}>
          <div className="flex flex-wrap justify-between gap-1 text-sm"><span>{label}</span><strong>{money(value)}</strong></div>
          <div aria-hidden="true" className="mt-1 h-2 overflow-hidden rounded-full bg-slate-100"><div className={color+' h-full rounded-full'} style={{width:Math.max(0,value)/Math.max(1,summary.generatedBillPaise,summary.unbilledRevenuePaise)*100+'%'}}/></div>
        </div>)}
      </div>
    </section>
    <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
      <h2 className="p-4 text-lg font-bold text-slate-900">Daily financial breakdown</h2>
      <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="Daily financial breakdown table">
        <table className="w-full min-w-[980px] text-right text-sm tabular-nums">
          <thead className="bg-slate-50"><tr><th scope="col" className="p-3 text-left">Date</th>{fields.map(([key,label])=><th key={key} scope="col" className="p-3">{label}</th>)}</tr></thead>
          <tbody>{rows.map(row=><tr key={row.date} className="border-t border-slate-100"><th scope="row" className="p-3 text-left font-medium">{row.date}</th>{fields.map(([key])=><td key={key} className="whitespace-nowrap p-3">{format(key,row[key],money)}</td>)}</tr>)}</tbody>
          <tfoot className="bg-slate-50 font-bold"><tr><th scope="row" className="p-3 text-left">Daily Total</th>{fields.map(([key])=><td key={key} className="whitespace-nowrap p-3">{format(key,({
            expensePaise:summary.dailyExpensePaise,
            operatingResultPaise:summary.dailyOperatingResultPaise,
            businessRevenuePaise:summary.dailyBusinessRevenuePaise,
          })[key]??summary[key],money)}</td>)}</tr></tfoot>
        </table>
      </div>
      <div className="divide-y border-t px-4" aria-label="Daily earnings and expense sources">
        {rows.filter(row=>row.businessRevenuePaise||row.expensePaise||row.totalQty||row.walkInOrders).map(row=>
          <details key={row.date} className="py-2">
            <summary className="cursor-pointer py-2 text-sm font-semibold">{row.date} · Earnings and expense sources</summary>
            <div className="grid gap-4 py-2 text-sm md:grid-cols-2">
              <dl className="space-y-2">
                {[
                  ['Regular Tiffin · '+count(row.regularQty)+' meals',row.liveRevenuePaise],
                  ['Walk-in · '+count(row.walkInQty)+' recorded meals',row.walkInRevenuePaise],
                  ['PG daily earnings',row.pgRevenuePaise],
                  ['Business earnings',row.businessRevenuePaise],
                ].map(([name,amount])=><div key={name} className="flex flex-wrap justify-between gap-x-3"><dt>{name}</dt><dd className="font-semibold">{money(amount)}</dd></div>)}
                {!!row.walkInMissingMeals&&<div><dt>Walk-in orders with unavailable meal counts</dt><dd>{count(row.walkInMissingMeals)}</dd></div>}
              </dl>
              <dl className="space-y-2">
                {[...(costsByDay.get(row.date)?.values()??[]),{name:'Daily operating expenses',amount:row.expensePaise}].map(({name,amount},index)=><div key={index} className="flex flex-wrap justify-between gap-x-3"><dt>{name}</dt><dd className="font-semibold">{money(amount)}</dd></div>)}
              </dl>
            </div>
          </details>
        )}
      </div>
      {daily.length>pageSize&&<nav aria-label="Breakdown pages" className="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
        <button type="button" className="rounded-lg border px-3 py-2 disabled:opacity-40" disabled={!page} onClick={()=>setPage(page-1)}>Previous dates</button>
        <span>{page*pageSize+1}–{page*pageSize+rows.length} of {daily.length}</span>
        <button type="button" className="rounded-lg border px-3 py-2 disabled:opacity-40" disabled={(page+1)*pageSize>=daily.length} onClick={()=>setPage(page+1)}>Next dates</button>
      </nav>}
    </section>
    <section className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
      <h2 className="text-lg font-bold text-slate-900">Monthly Adjustments</h2>
      <p className="mt-1 text-sm text-slate-600">Period-only earnings and expenses appear in full-month selections with both billing cycles.</p>
      {!!pgCharges.length&&<ul className="mt-3 divide-y">
        {pgCharges.map(row=><li key={row._id} className="flex flex-wrap justify-between gap-2 py-2 text-sm"><span>PG fee · {row.month}{row.periodStart&&row.periodEnd?' · '+row.periodStart+' to '+row.periodEnd:''}</span><strong>{money(row.feePaise)}</strong></li>)}
      </ul>}
      {!!monthlyAdjustments.length&&<ul className="mt-3 divide-y">
        {monthlyAdjustments.map(row=><li key={row._id} className="flex flex-wrap justify-between gap-2 py-2 text-sm"><span>{row.expensePeriod} · {row.categoryName}{row.title?' · '+row.title:''}{row.payroll?' · '+row.payroll.periodStart+' to '+row.payroll.periodEnd:''}</span><strong>{money(row.amountPaise)}</strong></li>)}
      </ul>}
      <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
        <dt>Daily business earnings</dt><dd>{money(summary.dailyBusinessRevenuePaise??summary.businessRevenuePaise)}</dd>
        <dt>Monthly PG earnings</dt><dd>{money(summary.monthlyRevenueAdjustmentPaise)}</dd>
        <dt className="font-bold">Total business earnings</dt><dd className="font-bold">{money(summary.businessRevenuePaise)}</dd>
        <dt>Daily operating expenses</dt><dd>{money(summary.dailyExpensePaise??summary.expensePaise)}</dd>
        <dt>Monthly expense adjustments</dt><dd>{money(summary.monthlyAdjustmentPaise)}</dd>
        <dt className="font-bold">Operating expense total</dt><dd className="font-bold">{money(summary.expensePaise)}</dd>
        <dt>Estimated profit / loss after adjustments</dt><dd>{money(summary.operatingResultPaise)}</dd>
      </dl>
    </section>
  </>;
}
