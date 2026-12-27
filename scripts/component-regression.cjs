const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { createRequire } = require('node:module');
const { pathToFileURL } = require('node:url');
const root = process.argv[2] || path.resolve(__dirname, '..');
const frontendRequire = createRequire(path.join(root,'frontend/package.json'));
let vite;
const settle = () => new Promise(resolve=>setImmediate(resolve));
async function harness(file, mocks = {}, extras = {}) {
  vite ||= await import(pathToFileURL(frontendRequire.resolve('vite')).href);
  const source=fs.readFileSync(path.join(root,'frontend/src',file),'utf8');
  const {code}=await vite.transformWithOxc(source,file,{jsx:{runtime:'automatic'}});
  let cursor=0, tree;
  const slots=[], effects=[], timers=new Map(), notices=[], calls=[];
  let timerId=0;
  const same=(a,b)=>a&&b&&a.length===b.length&&a.every((x,i)=>Object.is(x,b[i]));
  const react={
    useState(initial){const i=cursor++;if(!(i in slots))slots[i]=typeof initial==='function'?initial():initial;return [slots[i],next=>{slots[i]=typeof next==='function'?next(slots[i]):next;}];},
    useRef(initial){const i=cursor++;return slots[i]||=( {current:initial} );},
    useEffect(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps)){effects.push(()=>{slots[i]?.cleanup?.();slots[i]={deps,cleanup:fn()};});}},
    useCallback(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps))slots[i]={deps,value:fn};return slots[i].value;},
    useMemo(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps))slots[i]={deps,value:fn()};return slots[i].value;},
  };
  const node=(type,props)=>({type,props:props||{}});
  const document={body:{appendChild(link){calls.push(['append',link]);}},fonts:{ready:Promise.resolve()},createElement(){return {click(){calls.push(['download',this.download,this.href]);},remove(){}};},...extras.document};
  const context=vm.createContext({console,URLSearchParams,Blob,FormData,Buffer,document,window:{focus(){},print(){calls.push(['print']);},open(url){calls.push(['open',url]);return {};},...extras.window},URL:{createObjectURL(){return 'blob:audit';},revokeObjectURL(){}},sessionStorage:extras.sessionStorage||{getItem(){return null;},setItem(key,value){calls.push(['storage',key,value]);}},setTimeout(fn,ms){timers.set(++timerId,{fn,ms});return timerId;},clearTimeout(id){timers.delete(id);},setInterval(){return 0;},clearInterval(){},alert(){throw Error('Native browser alert used');},...extras.globals});
  const mod=new vm.SourceTextModule(code,{context,identifier:file});
  await mod.link(specifier=>{
    let values;
    if(specifier==='react')values=react;
    else if(specifier==='react/jsx-runtime')values={jsx:node,jsxs:node,Fragment:'fragment'};
    else if(specifier==='react-router-dom')values={useNavigate:()=>url=>calls.push(['navigate',url]),useParams:()=>({id:'audit-bill'}),useLocation:()=>({search:''}),useSearchParams:()=>[new URLSearchParams('')],Link:'a',...mocks[specifier]};
    else if(mocks[specifier])values=mocks[specifier];
    else if(specifier.includes('notifications'))values={notify:(...args)=>notices.push(args),confirmAction:async()=>false};
    else {
      const imports=[...code.matchAll(/import\s*\{([^}]+)\}\s*from\s*["']([^"']+)["']/g)].filter(match=>match[2]===specifier);
      const names=imports.flatMap(match=>match[1].split(',').map(name=>name.trim().split(/\s+as\s+/)[0]));
      values=Object.fromEntries(names.map(name=>[name,()=>null]));values.default=()=>null;
    }
    const exports=Object.keys(values);return new vm.SyntheticModule(exports,function(){for(const name of exports)this.setExport(name,values[name]);},{context});
  });
  await mod.evaluate();
  function render(){cursor=0;tree=mod.namespace.default(extras.props);return tree;}
  function find(predicate,element=tree,result=[]){if(!element)return result;if(Array.isArray(element)){element.forEach(item=>find(predicate,item,result));return result;}if(typeof element==='object'){if(predicate(element))result.push(element);find(element.props?.children,undefined,result);}return result;}
  // Traverse JSX output without running third-party widgets or DOM/browser code.
  function nodes(predicate,element=tree){const result=[];function visit(value){if(Array.isArray(value))value.forEach(visit);else if(value&&typeof value==='object'){if(predicate(value))result.push(value);visit(value.props?.children);}}visit(element);return result;}
  return {render,nodes,notices,calls,timers,slots,async flush(){while(effects.length)effects.shift()();await settle();await settle();},async runTimers(){const pending=[...timers.values()];timers.clear();for(const timer of pending)await timer.fn();await settle();},dispose(){for(const slot of slots)slot?.cleanup?.();}};
}
let checks=0;
async function check(name,fn){if(process.env.TEST_FILTER&&!name.includes(process.env.TEST_FILTER))return;await fn();checks++;console.log('PASS '+name);}
(async()=>{
  await check('Wallet recharge keeps presets and custom amounts available with a pending order', async () => {
    const old = { _id: 'a'.repeat(24), amountPaise: 100, gateway: 'razorpay', status: 'gateway_pending',
      gatewayOutcome: 'awaiting', isCurrentPendingOrder: true, canResumeCheckout: true, createdAt: '2026-12-11T17:09:00Z' };
    const requests = [];
    const checkouts = [];
    const client = {
      get: async url => ({ data: { data: url.endsWith('/status') ? { mode: 'gateway' } : [old] } }),
      post: async (url, body) => {
        requests.push({ url, body });
        const resume = url.endsWith('/resume');
        return { data: { data: { requestId: resume ? old._id : 'b'.repeat(24), orderId: resume ? 'order_Old' : 'order_New',
          amount: resume ? 100 : 12345, currency: 'INR', status: 'pending', keyId: 'fixture' } } };
      },
    };
    const h = await harness('components/WalletTopUps.jsx', { '../services/customerAuthService': { default: client } }, {
      props: {}, globals: { crypto: { randomUUID: () => '11111111-1111-4111-8111-111111111111' } },
      window: { setTimeout: () => 1, clearTimeout() {}, Razorpay: class {
        constructor(options) { this.options = options; }
        on() {}
        open() { checkouts.push(this.options); }
      } },
    });
    const pay = () => h.nodes(node => node.type === 'button' && node.props.type === 'submit')[0];
    const enter = value => h.nodes(node => node.type === 'input' && node.props.type === 'number')[0].props.onChange({ target: { value } });
    const event = { preventDefault() {}, currentTarget: { closest: () => null } };
    h.render(); await h.flush(); h.render(); await h.flush();
    for (const [index, amount] of ['100', '500', '1,000', '2,000'].entries()) {
      const preset = h.nodes(node => node.type === 'button' && 'aria-pressed' in node.props)[index];
      assert(!preset.props.disabled);
      preset.props.onClick(); h.render();
      assert.equal(pay().props.children, `Pay ₹${amount} with Razorpay`);
      assert.equal(pay().props.disabled, false);
    }
    enter('123.456'); h.render(); assert.equal(pay().props.disabled, true);
    enter('123.45'); h.render();
    assert.equal(pay().props.children, 'Pay ₹123.45 with Razorpay');
    assert.equal(pay().props.disabled, false);
    const submit = h.nodes(node => node.type === 'form')[0].props.onSubmit;
    await Promise.all([submit(event), submit(event)]);
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/customer-portal/wallet/razorpay/orders');
    assert.equal(requests[0].body.amount, '123.45');
    assert.equal(checkouts[0].order_id, 'order_New');
    assert.equal(checkouts[0].amount, 12345);
    checkouts[0].modal.ondismiss();
    await h.flush(); h.render();
    enter('1'); h.render();
    assert.equal(pay().props.children, 'Continue ₹1 with Razorpay');
    await h.nodes(node => node.type === 'form')[0].props.onSubmit(event);
    assert.equal(requests[1].url, `/customer-portal/wallet/razorpay/orders/${old._id}/resume`);
    assert.equal(checkouts[1].order_id, 'order_Old');
    assert.equal(checkouts[1].amount, 100);
    h.dispose();
  });
  await check('single barcode sticker prints customer details as literal text',async()=>{
    let html='';
    const popup={document:{open(){},write(markup){html=markup;},close(){},querySelectorAll(){return [];}}};
    const customer={customerName:'Asha & Vijay',phone:'123 < 456',address:'Gandhinagar "North"',barcode:"OMT-17'"};
    const h=await harness('components/CustomerBarcodeModal.jsx',{}, {props:{customer},window:{open:()=>popup}});
    h.render();
    await h.nodes(node=>node.type==='button'&&node.props.children==='Print Sticker')[0].props.onClick();
    for(const text of ['Asha &amp; Vijay','123 &lt; 456','Gandhinagar &quot;North&quot;','OMT-17&#039;']) assert(html.includes(text));
    assert(!html.includes(customer.phone));
    h.dispose();
  });
  await check('Price Settings displays actual API prices, including zero, and saves those values',async()=>{
    const prices={breakfast:0,lunch:117,dinner:132};let saved;
    const h=await harness('pages/PriceSettings.jsx',{'../services/customerService':{getPrices:async()=>({success:true,data:prices}),updatePrices:async value=>{saved=value;}}});
    h.render();await h.flush();h.render();
    for(const input of h.nodes(node=>node.type==='input'))assert.equal(input.props.value,prices[input.props.name]);
    await h.nodes(node=>node.type==='form')[0].props.onSubmit({preventDefault(){}});assert.deepEqual(JSON.parse(JSON.stringify(saved)),prices);h.dispose();
  });
  await check('failed price read cannot overwrite persisted rates with defaults',async()=>{
    let writes=0;
    const h=await harness('pages/PriceSettings.jsx',{'../services/customerService':{getPrices:async()=>{throw Error('Fixture offline');},updatePrices:async()=>{writes++;}}});
    h.render();await h.flush();h.render();
    assert(h.nodes(node=>node.props?.role==='alert').length);assert.equal(h.nodes(node=>node.type==='button'&&node.props.type==='submit')[0].props.disabled,true);
    await h.nodes(node=>node.type==='form')[0].props.onSubmit({preventDefault(){}});assert.equal(writes,0);h.dispose();
  });
  await check('Bill Download creates a PDF attachment and WhatsApp uses the same PDF and bill ID',async()=>{
    const blob=new Blob(['%PDF-fixture'],{type:'application/pdf'});const sent=[];
    const h=await harness('pages/ViewBills.jsx',{'../services/billService':{getAllBills:async()=>({success:true,data:[{_id:'audit-bill',invoiceNo:'AUDIT-1',customer:{customerName:'Audit'}}]}),downloadBillPdf:async()=>({data:blob}),sendBillWhatsApp:async form=>{sent.push(form);return {success:true};}}},{globals:{AbortController},window:{addEventListener(){},removeEventListener(){}},document:{addEventListener(){},removeEventListener(){}}});
    h.render();await h.flush();h.render();
    const button = label => h.nodes(node=>node.type==='button'&&node.props.children?.some?.(child=>child?.props?.children===label))[0];
    await button('Download').props.onClick();assert(h.calls.some(call=>call[0]==='download'&&call[1]==='OM-Tiffin-AUDIT-1.pdf'));
    h.render();await button('WhatsApp').props.onClick();assert.equal(sent[0].get('billId'),'audit-bill');assert.equal(await sent[0].get('pdf').text(),'%PDF-fixture');
    button('Print').props.onClick();assert(h.calls.some(call=>call[0]==='open'&&call[1]==='/view-bills/audit-bill?print=true'));h.dispose();
  });
  await check('Bill register coalesces refresh, preserves rows on errors and cancels on exit',async()=>{
    const requests=[], events={};
    const mock={addEventListener:(type,fn)=>{events[type]=fn;},removeEventListener:type=>{delete events[type];}};
    const h=await harness('pages/ViewBills.jsx',{'../services/billService':{
      getAllBills:({page,signal})=>new Promise((resolve,reject)=>requests.push({page,signal,resolve,reject})),
      downloadBillPdf:async()=>assert.fail('No PDF requested'),
      sendBillWhatsApp:async()=>assert.fail('No send requested'),
    }},{globals:{AbortController,navigator:{onLine:true}},document:mock,window:mock});
    h.render();await h.flush();
    events.online();events.visibilitychange();assert.equal(requests.length,1);
    const row={_id:'fixture',invoiceNo:'TEST-1',customer:{customerName:'Fixture'}};
    requests[0].resolve({success:true,data:[row],page:1,pages:2,total:26});await h.flush();h.render();
    const button=name=>h.nodes(n=>n.type==='button'&&n.props.children===name)[0];
    button('Next page').props.onClick();await h.flush();
    assert.equal(requests[1].page,2);
    h.render();assert.equal(button('Refreshing...').props.disabled,true);
    requests[1].reject(new Error('offline'));await h.flush();h.render();
    assert.equal(h.nodes(n=>n.props.role==='alert').length,1);
    assert(h.nodes(n=>n.props.children==='TEST-1').length>0);
    button('Retry').props.onClick();await h.flush();assert.equal(requests[2].page,2);
    h.dispose();assert(requests[2].signal.aborted);assert.deepEqual(events,{});
  });
  await check('bill auto-print waits for loaded data and runs once',async()=>{
    const h=await harness('pages/SingleBill.jsx',{'../services/billService':{getBillById:async()=>({data:{_id:'audit-bill',dailyDetails:[]}})},'../services/documentPrintService':{printWithSavedDesign:async(type,id,legacyPrint)=>legacyPrint()},'react-router-dom':{useSearchParams:()=>[new URLSearchParams('print=true')]}});
    h.render();assert.equal(h.calls.filter(call=>call[0]==='print').length,0);await h.flush();h.render();await h.flush();await h.runTimers();assert.equal(h.calls.filter(call=>call[0]==='print').length,1);
    h.render();await h.flush();await h.runTimers();assert.equal(h.calls.filter(call=>call[0]==='print').length,1);h.dispose();
  });
  await check('receipt download and manual send use server PDF with no viewport-dependent canvas',async()=>{
    const blob=new Blob(['%PDF-canonical-receipt'],{type:'application/pdf'});const sends=[];
    const payment={_id:'audit-bill',receiptNo:'CUSTOM-RECEIPT',amount:120,paymentDate:'2026-10-08T02:00:00Z',paymentMethod:'Bank',customer:{customerName:'Audit',phone:'0000000000'},bill:{status:'Partial',invoiceNo:'AUDIT-1'}};
    const h=await harness('pages/PaymentReceipt.jsx',{'../services/api':{default:{get:async()=>({data:{data:{receipt:{signatureImage:'data:image/png;base64,synthetic-signature'}}}})}},'../services/paymentService':{getPaymentById:async()=>payment,downloadPaymentReceiptPdf:async()=>({data:blob}),sendPaymentReceiptWhatsApp:async(id,pdf)=>{sends.push([id,pdf]);return {success:true};}}});
    h.render();await h.flush();h.render();const buttons=h.nodes(node=>node.type==='button');
    await buttons[1].props.onClick();assert(h.calls.some(call=>call[0]==='download'&&call[1].includes('CUSTOM-RECEIPT')));
    await buttons[2].props.onClick();assert.equal(sends[0][0],'audit-bill');assert.equal(sends[0][1],undefined);assert(h.nodes(node=>node.type==='img').some(node=>node.props.src==='data:image/png;base64,synthetic-signature'));h.dispose();
  });
  await check('receipt delivery report loads receipt records and labels untracked history honestly',async()=>{
    const reads=[];
    const h=await harness('pages/BillDeliveryStatus.jsx',{'../services/api':{default:{get:async url=>{reads.push(url);return {data:{data:[{billId:'receipt-id',customer:'Fixture',invoice:'RECEIPT-1',month:10,year:2026,status:'unknown',reason:'No delivery tracking record'}]}};}}}},{props:{documentType:'receipt'}});
    h.render();await h.flush();h.render();assert.deepEqual(reads,['/payments/delivery-status']);
    const text=JSON.stringify(h.nodes(()=>true));assert(text.includes('Not tracked'));assert(text.includes('RECEIPT-1'));assert(!text.includes('Retry Bill'));h.dispose();
  });
  await check('Login stores the new token and enters dashboard without a blocking alert',async()=>{
    const h=await harness('pages/Login.jsx',{'../services/authService':{loginAdmin:async()=>({success:true,token:'new-audit-token'})}});
    h.render();await h.nodes(node=>node.type==='form')[0].props.onSubmit({preventDefault(){}});
    assert(h.calls.some(call=>call[0]==='storage'&&call[1]==='token'&&call[2]==='new-audit-token'));
    assert(h.calls.some(call=>call[0]==='navigate'&&call[1]==='/dashboard'));assert.equal(h.notices.length,1);h.dispose();
  });
  await check('single meal-row save preserves other drafts, in-flight edits and failed-save values without reloading',async()=>{
    let reads=0,resolveSave,rejectSave,sent;
    const h=await harness('pages/ViewCustomer.jsx',{'../services/billingCycle':{currentBillingPeriod:()=>({month:10,year:2026,cycle:'1'}),defaultCycle:()=> '1',cycleEntries:entries=>entries},'../services/customerService':{getCustomerById:async()=>({data:{_id:'audit-bill',customerName:'Fixture',pricing:{breakfastPrice:30,lunchPrice:90,dinnerPrice:90}}})},'../services/dailyEntryService':{getCustomerEntries:async()=>{reads++;return {data:[]}},saveDailyEntry:payload=>{sent=payload;return new Promise((resolve,reject)=>{resolveSave=resolve;rejectSave=reject})}}});
    h.render();await h.flush();h.render();await h.flush();
    const a={_id:'new-a',customer:'audit-bill',date:'2026-10-01',breakfastQty:1,lunchQty:0,dinnerQty:1,extraItems:[],remark:'First',isNewEntry:true};
    const b={_id:'new-b',customer:'audit-bill',date:'2026-10-02',breakfastQty:0,lunchQty:2,dinnerQty:3,extraItems:[{description:'Roti',amount:20}],remark:'Unsaved note',isNewEntry:true};
    h.slots[2]=[a,b];h.render();assert(h.nodes(node=>node.props?.role==='status').some(node=>node.props.children==='Unsaved'));const beforeReads=reads;
    const save=()=>h.nodes(node=>node.type==='button'&&JSON.stringify(node.props.children).includes('Sav'))[0].props.onClick();
    const pending=save();h.render();assert(h.nodes(node=>node.props?.role==='status').some(node=>node.props.children==='Saving…'));assert.equal(h.slots[3],false);assert(h.nodes(node=>node.type==='button'&&JSON.stringify(node.props.children).includes('Sav')).some(node=>node.props.disabled));assert(h.nodes(node=>node.type==='button'&&JSON.stringify(node.props.children).includes('Sav')).some(node=>!node.props.disabled));
    h.nodes(node=>node.type==='input'&&node.props.type==='number'&&node.props.value===1)[0].props.onChange({target:{value:'4'}});
    resolveSave({success:true,data:{...a,_id:'stored-a',breakfastQty:1},message:'Saved'});await pending;h.render();
    assert.equal(reads,beforeReads);assert.equal(h.slots[2][1],b);assert.equal(h.slots[2][0]._id,'stored-a');assert.equal(h.slots[2][0].breakfastQty,4);assert.equal(sent.breakfastQty,1);assert.equal(h.slots[2][0].isNewEntry,false);assert.equal(h.slots[2][0].isDirty,true);assert(h.nodes(node=>node.props?.role==='status').some(node=>node.props.children==='Unsaved'));
    const previous=h.slots[2];const failed=save();rejectSave(Error('Fixture save failure'));await failed;assert.equal(h.slots[2],previous);assert.equal(reads,beforeReads);h.dispose();
  });
  await check('different rows save concurrently, duplicate clicks are ignored and loading clears independently',async()=>{
    const pending=[];const h=await harness('pages/ViewCustomer.jsx',{'../services/billingCycle':{currentBillingPeriod:()=>({month:10,year:2026,cycle:'1'}),defaultCycle:()=> '1',cycleEntries:entries=>entries},'../services/customerService':{getCustomerById:async()=>({data:{_id:'audit-bill',customerName:'Fixture',pricing:{}}})},'../services/dailyEntryService':{getCustomerEntries:async()=>({data:[]}),saveDailyEntry:payload=>new Promise((resolve,reject)=>pending.push({payload,resolve,reject}))}});
    h.render();await h.flush();h.render();await h.flush();
    const a={_id:'a',customer:'audit-bill',date:'2026-10-01',breakfastQty:1,lunchQty:0,dinnerQty:0,extraItems:[],remark:'A'},b={...a,_id:'b',date:'2026-10-02',dinnerQty:2,remark:'B'};
    h.slots[2]=[a,b];h.render();const buttons=h.nodes(node=>node.type==='button'&&JSON.stringify(node.props.children).includes('Sav'));
    const first=buttons[0].props.onClick();await buttons[0].props.onClick();const second=buttons[1].props.onClick();assert.equal(pending.length,2);h.render();assert.equal(h.slots[5].size,2);
    pending[1].resolve({data:{...b,_id:'saved-b'}});await second;h.render();assert.equal(h.slots[5].size,1);assert(h.slots[5].has('a'));assert.equal(h.slots[2][1]._id,'saved-b');assert.equal(h.slots[2][1].isDirty,false);assert(h.nodes(node=>node.props?.role==='status').some(node=>node.props.children==='Saved'));assert.equal(h.slots[2][0],a);
    pending[0].reject(Error('Fixture row A failure'));await first;h.render();assert.equal(h.slots[5].size,0);assert.equal(h.slots[2][0],a);assert.equal(h.slots[2][1].remark,'B');h.dispose();
  });
  await check('every static internal link in active source resolves to a defined frontend route',async()=>{
    const app=fs.readFileSync(path.join(root,'frontend/src/App.jsx'),'utf8');
    const patterns=[...app.matchAll(/path="([^"]+)"/g)].map(match=>match[1]).filter(route=>route!=='*').map(route=>new RegExp('^'+route.replace(/:[^/]+/g,'[^/]+').replace(/\*/g,'.*')+'/?$'));
    let links=0;function walk(dir){for(const entry of fs.readdirSync(dir,{withFileTypes:true})){const file=path.join(dir,entry.name);if(entry.isDirectory())walk(file);else if(/\.(jsx|js)$/.test(entry.name)&&!entry.name.includes('git-reference')){const text=fs.readFileSync(file,'utf8');for(const match of text.matchAll(/(?:to=|navigate\(|path:\s*)["'](\/[^"']*)["']/g)){const target=match[1].split(/[?#]/)[0]||'/';assert(patterns.some(re=>re.test(target)),file+' broken link '+target);links++;}}}}walk(path.join(root,'frontend/src'));assert(links>50);console.log('  '+links+' internal links matched');
  });
  console.log('PASS '+checks+' component/flow regression groups (isolated JSX harness; not a live browser test).');
})().catch(error=>{console.error(error);process.exitCode=1;});
