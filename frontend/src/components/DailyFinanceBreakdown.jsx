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

export default function DailyFinanceBreakdown({daily,today,summary,money}){
  const [page,setPage]=useState(0);
  const rows=daily.slice(page*pageSize,(page+1)*pageSize);
  const elapsed=daily.filter(row=>row.date<=today);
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
          <tfoot className="bg-slate-50 font-bold"><tr><th scope="row" className="p-3 text-left">Selected Period Total</th>{fields.map(([key])=><td key={key} className="whitespace-nowrap p-3">{format(key,summary[key],money)}</td>)}</tr></tfoot>
        </table>
      </div>
      {daily.length>pageSize&&<nav aria-label="Breakdown pages" className="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
        <button type="button" className="rounded-lg border px-3 py-2 disabled:opacity-40" disabled={!page} onClick={()=>setPage(page-1)}>Previous dates</button>
        <span>{page*pageSize+1}–{page*pageSize+rows.length} of {daily.length}</span>
        <button type="button" className="rounded-lg border px-3 py-2 disabled:opacity-40" disabled={(page+1)*pageSize>=daily.length} onClick={()=>setPage(page+1)}>Next dates</button>
      </nav>}
    </section>
  </>;
}
