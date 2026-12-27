// Local build only. Every API response is synthetic, including PG synchronization.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const root=path.resolve(__dirname,'../frontend/dist');
const out=path.resolve(__dirname,'../.local/screens');
fs.mkdirSync(out,{recursive:true});
const counts={lunch:37,dinner:9}, refresh={state:'current',updated:1798309800};
const review={_id:'fixture',customerName:'Sample reviewer',reviewText:'The lunch was fresh and the portions were generous.',rating:4,meal:'lunch',status:'Approved',verified:true,total:46,createdAt:'2026-12-20',reply:'Thank you for sharing your feedback.'};
const samples=[review,{...review,_id:'second',customerName:'Demo customer',rating:5,meal:'dinner',reviewText:'Dinner arrived on time. The rotis were warm and soft.',reply:null,total:132},{...review,_id:'third',customerName:'Guest reviewer',rating:5,meal:null,reviewText:'I especially liked the dal and rice.',verified:false,total:null,reply:null}];
const summary={total:3,average:4.67,verified:2,products:{lunch:1,dinner:1},distribution:{4:1,5:2,3:0,2:0,1:0},refresh,pages:1};
const routes=[
  ['public','/','What our customers say'],
  ['customer','/customer/reviews','My reviews'],
  ['admin','/website-reviews','Website Reviews'],
  ['staff','/employee/dashboard','Daily attendance'],
  ['pg','/customers?view=pg','Add your first PG student']
];
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try {
 for(const [portal,url,title] of routes) {
  const context=await browser.newContext({viewport:{width:320,height:920},reducedMotion:'reduce',serviceWorkers:'block'});
  const page=await context.newPage();
  const errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  let reads=0;
  await page.addInitScript(key=>{if(key)sessionStorage.setItem(key,'fixture')},({customer:'customerToken',admin:'token',pg:'token',staff:'employeeToken'})[portal]);
  await page.route('**/*',async route=>{
    const req=route.request(),u=new URL(req.url()),p=u.pathname;
    if(p.startsWith('/api/')){
      let data=[],extra={};
      if(p.endsWith('/website-settings'))data={websiteEnabled:true,testimonialsEnabled:true};
      if(p.endsWith('/website-reviews/public')){reads++;data=samples.map(({status,...r})=>r);extra={summary};}
      if(p.endsWith('/website-reviews')){data=samples.map((r,i)=>({...r,counts:i===0?counts:i===1?{dinner:132}:{},status:i===1?'Pending':'Approved'}));extra={summary};}
      if(p.endsWith('/customer-portal/reviews'))data={counts,refresh,reviews:[review]};
      if(p.endsWith('/employee-portal/dashboard'))data={employee:{name:'Sample staff',joiningDate:'2026-01-01'},userId:'DEMO',cycles:[],payroll:{settings:{},periodStart:'2026-12-01',periodEnd:'2026-12-31'},attendance:[],cashEntries:[],salaryPayments:[],advanceRecoveries:[],today:'2026-12-27'};
      if(p.endsWith('/pg'))data={students:[],charges:[],payments:[],messages:[]};
      if(p.endsWith('/pg/templates'))data={reminder:'UNKNOWN',receipt:'UNKNOWN'};
      return route.fulfill({json:{success:true,data,...extra},headers:{'access-control-allow-origin':'*','access-control-allow-headers':'authorization,content-type,idempotency-key'}});
    }
    if(u.origin!=='http://127.0.0.1:5887')return route.abort();
    const file=path.resolve(root,'.'+p);
    if(!file.startsWith(root+path.sep)||!fs.existsSync(file)||!fs.statSync(file).isFile())return route.fulfill({path:path.join(root,'index.html')});
    return route.fulfill({path:file});
  });
  await page.goto('http://127.0.0.1:5887'+url);
  page.setDefaultTimeout(6000);
  try {
    await page.getByRole('heading',{name:title,exact:true}).first().waitFor();
    if(portal==='public')await page.locator('#testimonials').scrollIntoViewIfNeeded();
    if(['public','admin','customer'].includes(portal))await page.getByText(/Lifetime tiffins recorded/).first().waitFor();
    await page.evaluate(()=>document.fonts.ready);
    for(const width of [320,360,390,430,768,1024,1280,1440,1920]){
      await page.setViewportSize({width,height:920});
      await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(()=>r()))));
      await page.evaluate(()=>{window.scrollTo(0,0);document.querySelector('.om-admin-shell main')?.scrollTo(0,0);});
      const overflow=await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
      if(overflow>0)errors.push(width+'px overflow '+overflow);
      if(['public','customer','admin'].includes(portal)){
        const box=await page.locator('.rv-wrap').boundingBox();
        if(portal!=='public') await page.setViewportSize({width,height:Math.ceil(box.y+box.height+70)});
        await page.evaluate(()=>{window.scrollTo(0,0);document.querySelector('.om-admin-shell main')?.scrollTo(0,0);});
        const clip=await page.locator('.rv-wrap').boundingBox();
        await page.screenshot({fullPage:true,clip,path:path.join(out,portal+'-detail-'+width+'.png'),animations:'disabled'});
      }

      await page.screenshot({fullPage:true,path:path.join(out,portal+'-'+width+'.png'),animations:'disabled'});
    }
    if(portal==='public'){
      assert.equal(reads,1);
      await page.getByLabel('All meals').focus();
      await page.keyboard.press('Tab');
      assert.equal(await page.evaluate(()=>document.activeElement.getAttribute('aria-label')),'All ratings');
    }
    if(portal==='customer'){
      await page.getByText('Write a review').click();
      await page.getByRole('radio',{name:'4 out of 5'}).check();
      await page.getByRole('checkbox').last().check();
      await page.locator('.rv-wrap').screenshot({path:path.join(out,'editor.png')});
    }
    if(portal==='admin')await page.getByLabel('All statuses').selectOption('Pending');
  } catch(e){errors.push(e.message.slice(0,210));}
  console.log(portal,errors.length?errors:'PASS nine widths',reads);
  if(errors.length)process.exitCode=1;
  await context.close();
 }
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
