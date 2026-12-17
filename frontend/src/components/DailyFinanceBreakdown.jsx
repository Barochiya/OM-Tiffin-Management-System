import {useState} from 'react';
import {Bar, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis} from 'recharts';

const fields=[
  ['breakfastQty','Breakfast'],['lunchQty','Lunch'],['dinnerQty','Dinner'],['totalQty','Total Tiffins'],
  ['businessRevenuePaise','Business Earnings'],['unbilledRevenuePaise','Pending Bill Generation'],
  ['paymentReceivedPaise','Payment Received'],['salaryExpensePaise','Worker Salary'],['expensePaise','Operating Expenses'],['cashOutflowPaise','Cash Outflow'],
  ['operatingResultPaise','Estimated Profit / Loss'],['cashResultPaise','Cash Surplus / Deficit'],
];
const count=value=>Number(value??0).toLocaleString('en-IN');
const format=(key,value,money)=>key.endsWith('Paise')?money(value):count(value);
const pageSize=15;

export default function DailyFinanceBreakdown({daily,entries=[],monthlyAdjustments=[],pgCharges=[],today,summary,money,dayLabel}){
  const [page,setPage]=useState(0);
  const rows=daily.slice(page*pageSize,(page+1)*pageSize);
  const elapsed=daily.filter(row=>row.date<=today);
  const workers=new Map();
  for(const entry of entries){
    if(!entry.payroll?.states)continue;
    if(!workers.has(entry.date))workers.set(entry.date,[]);
    workers.get(entry.date).push(entry);
  }
  const costsByDay=new Map();
  for(const entry of entries){
    if(entry.status!=='active')continue;
    for(const [date,amount] of Object.entries(entry.allocations??{})){
      const categories=costsByDay.get(date)??new Map();
      categories.set(entry._id,{name:entry.categoryName+(entry.provisional?' (estimate)':' (allocated)'),amount});
      costsByDay.set(date,categories);
    }
    if(!entry.recognizedOn)continue;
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
    <section className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white">
      <h2 className="px-4 pt-4 pb-2 text-lg font-bold text-slate-900">Daily financial breakdown</h2>
      <p id="expense-table-hint" className="expense-table-hint px-4 pb-3 text-sm text-slate-600">Scroll horizontally to see all columns.</p>
      <div className="expense-table-scroll" tabIndex={0} role="region" aria-label="Daily financial breakdown table" aria-describedby="expense-table-hint">
        <table className="w-full min-w-[74rem] text-right text-sm tabular-nums">
          <thead className="bg-slate-50 text-slate-700"><tr><th scope="col" className="p-3 text-left">Date</th>{fields.map(([key,label])=><th key={key} scope="col" className="p-3 text-xs">{label}</th>)}</tr></thead>
          <tbody>{rows.map(row=><tr key={row.date} className="border-t border-slate-200 even:bg-slate-50/60"><th scope="row" className="whitespace-nowrap p-3 text-left font-medium"><time dateTime={row.date}>{dayLabel(row.date)}</time></th>{fields.map(([key])=><td key={key} className="whitespace-nowrap p-3">{format(key,row[key],money)}
            {key==='expensePaise'&&workers.get(row.date)?.map(worker=>
              <div key={worker._id} className="max-w-48 whitespace-normal break-words text-xs text-slate-600">
                Includes salary &middot; {worker.title} &middot; {money(worker.amountPaise)}
              </div>)}
          </td>)}</tr>)}</tbody>
          <tfoot className="bg-slate-50 font-bold"><tr><th scope="row" className="p-3 text-left">Daily Total</th>{fields.map(([key])=><td key={key} className="whitespace-nowrap p-3">{format(key,({
            expensePaise:summary.dailyExpensePaise,
            operatingResultPaise:summary.dailyOperatingResultPaise,
            businessRevenuePaise:summary.dailyBusinessRevenuePaise,
          })[key]??summary[key],money)}</td>)}</tr></tfoot>
        </table>
      </div>
      <div className="divide-y border-t px-4" aria-label="Daily earnings and expense sources">
        {rows.filter(row=>row.salaryRows||row.businessRevenuePaise||row.expensePaise||row.totalQty||row.walkInOrders).map(row=>
          <details key={row.date} className="py-2">
            <summary className="cursor-pointer py-2 text-sm font-semibold">{dayLabel(row.date)} · Earnings and expense sources</summary>
            <div className="grid gap-4 py-2 text-sm md:grid-cols-2">
              <dl className="space-y-2">
                {[
                  ['Regular Tiffin · '+count(row.regularQty)+' meals',row.liveRevenuePaise],
                  ['Website meals ('+count(row.websiteQty)+')',row.websiteRevenuePaise||0],
                  ['Website collections',row.websiteReceiptsPaise||0],
                  ['Website advance change',row.websiteAdvanceChangePaise||0],
                  ['Walk-in · '+count(row.walkInQty)+' recorded meals',row.walkInRevenuePaise],
                  ['PG daily earnings',row.pgRevenuePaise],
                  ['Business earnings',row.businessRevenuePaise],
                ].map(([name,amount])=><div key={name} className="flex flex-wrap justify-between gap-x-3"><dt>{name}</dt><dd className="font-semibold">{money(amount)}</dd></div>)}
                {!!row.walkInMissingMeals&&<div><dt>Walk-in orders with unavailable meal counts</dt><dd>{count(row.walkInMissingMeals)}</dd></div>}
              </dl>
              <dl className="space-y-2">
                {[...(costsByDay.get(row.date)?.values()??[]),{name:'Daily operating expenses',amount:row.expensePaise}].map(({name,amount},index)=><div key={index} className="flex flex-wrap justify-between gap-x-3"><dt>{name}</dt><dd className="font-semibold">{money(amount)}</dd></div>)}
              </dl>
              {workers.has(row.date)&&<div className="md:col-span-2">
                <h4 className="font-semibold">Worker Salary · Automatic · Employee Payroll</h4>
                {workers.get(row.date).map(({_id,title,payroll:p,amountPaise})=><p key={_id} className="py-1">
                  <a className="underline" href={'/employees?employee='+p.employee}>{title}</a> · {p.periodStart} to {p.periodEnd} · {Object.entries(p.states).map(([shift,state])=>shift+' '+state).join(' / ')}
                  {' · Gross '}{money(p.grossPaise)} · Absence {money(p.absencePaise)} · Earned <strong>{money(amountPaise)}</strong>{!p.deductAbsence?' · Absence deduction disabled':''}
                </p>)}
              </div>}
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
    <section className="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
      <h2 className="text-lg font-bold text-slate-900">Monthly Adjustments</h2>
      <p className="mt-1 text-sm text-slate-600">Monthly entries appear when the selection includes the full month and both billing cycles.</p>
      <div className="mt-4 grid gap-4 lg:grid-cols-2">
        <section className="min-w-0 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
          <h3 className="font-bold text-blue-950">Monthly Earnings</h3>
          <ul className="mt-2 divide-y divide-blue-100">
            {pgCharges.map(row=><li key={row._id} className="py-2">
              <details>
                <summary className="cursor-pointer py-1 text-sm font-semibold wrap-anywhere">
                  <span className="inline-flex w-[calc(100%_-_1.25rem)] flex-wrap items-baseline justify-between gap-x-3 align-top">
                    <span>{row.customerName||'PG customer name unavailable'}</span>
                    <span className="tabular-nums">{money(row.feePaise)}</span>
                  </span>
                </summary>
                <dl className="mt-2 space-y-1 rounded-lg bg-white p-3 text-sm">
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Source</dt><dd>PG monthly fee</dd></div>
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Original billing month</dt><dd>{row.month}</dd></div>
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Service period</dt><dd>{row.periodStart&&row.periodEnd?`${dayLabel(row.periodStart)} to ${dayLabel(row.periodEnd)}`:'Unavailable'}</dd></div>
                  <div className="flex flex-wrap justify-between gap-x-3 wrap-anywhere"><dt>Charge reference</dt><dd>{row._id}</dd></div>
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Received against charge</dt><dd className="tabular-nums">{money(row.paidPaise)}</dd></div>
                </dl>
              </details>
            </li>)}
          </ul>
          {!pgCharges.length&&<p className="py-2 text-sm text-slate-600">No monthly earnings in this selection.</p>}
          <p className="mt-2 flex flex-wrap justify-between gap-x-3 border-t border-blue-100 pt-3 text-sm font-semibold"><span>Monthly earnings subtotal</span><span className="tabular-nums">{money(summary.monthlyRevenueAdjustmentPaise)}</span></p>
        </section>
        <section className="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4">
          <h3 className="font-bold text-slate-900">Monthly Expense Adjustments</h3>
          <ul className="mt-2 divide-y divide-slate-200">
            {monthlyAdjustments.map(row=><li key={row._id} className="py-2">
              <details>
                <summary className="cursor-pointer py-1 text-sm font-semibold wrap-anywhere">
                  <span className="inline-flex w-[calc(100%_-_1.25rem)] flex-wrap items-baseline justify-between gap-x-3 align-top">
                    <span>{row.categoryName}</span>
                    <span className="tabular-nums">{money(row.amountPaise)}</span>
                  </span>
                </summary>
                <dl className="mt-2 space-y-1 rounded-lg bg-white p-3 text-sm wrap-anywhere">
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Expense source</dt><dd>{row.title||(row.payroll?'Payroll':'Manual expense')}</dd></div>
                  <div className="flex flex-wrap justify-between gap-x-3"><dt>Expense month</dt><dd>{row.expensePeriod}</dd></div>
                  {row.payroll&&<div className="flex flex-wrap justify-between gap-x-3"><dt>Payroll cycle</dt><dd>{dayLabel(row.payroll.periodStart)} to {dayLabel(row.payroll.periodEnd)}</dd></div>}
                </dl>
              </details>
            </li>)}
          </ul>
          {!monthlyAdjustments.length&&<p className="py-2 text-sm text-slate-600">No monthly expense adjustments in this selection.</p>}
          <p className="mt-2 flex flex-wrap justify-between gap-x-3 border-t border-slate-200 pt-3 text-sm font-semibold"><span>Monthly expense subtotal</span><span className="tabular-nums">{money(summary.monthlyAdjustmentPaise)}</span></p>
        </section>
      </div>
      <h3 className="mt-5 font-bold text-slate-900">Final Financial Summary</h3>
      <dl className="mt-2 divide-y divide-slate-200 text-sm">
        {[
          ['Daily Business Earnings',summary.dailyBusinessRevenuePaise??summary.businessRevenuePaise],
          ['Monthly Earnings',summary.monthlyRevenueAdjustmentPaise],
          ['Total Business Earnings',summary.businessRevenuePaise,true],
          ['Daily Operating Expenses',summary.dailyExpensePaise??summary.expensePaise],
          ['Monthly Expense Adjustments',summary.monthlyAdjustmentPaise],
          ['Total Operating Expenses',summary.expensePaise,true],
          ['Estimated Operating Profit or Loss',summary.operatingResultPaise,true],
        ].map(([label,amount,total])=><div key={label} className={'grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3 px-2 py-2 '+(total?'bg-slate-50 font-bold':'')}>
          <dt>{label}</dt><dd className="whitespace-nowrap text-right tabular-nums">{money(amount)}</dd>
        </div>)}
      </dl>
    </section>
  </>;
}
