const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const seo = require('../src/services/publicSeo.json');
const dist = path.resolve(__dirname,'../dist');
const titles = new Set();
for (const [route,page] of Object.entries(seo.pages)) {
  const html = fs.readFileSync(path.join(dist,route==='/'?'seo-home.html':'seo-'+route.slice(1)+'.html'),'utf8');
  assert(html.includes(`href="${seo.origin+route}"`));
  assert(html.includes('content="index,follow"'));
  assert(!html.includes('content="noindex,follow"'));
  assert(/<h1\b/.test(html) && html.includes('Gandhinagar'));
  assert(html.includes('google-site-verification'));
  assert(!titles.has(page.title)); titles.add(page.title);
  const schema = JSON.parse(html.match(/data-public-business>(.*?)<\/script>/s)[1]);
  assert.equal(schema.telephone,'+917016297983');
  assert.equal(schema.address.postalCode,'382006');
  assert(!schema.aggregateRating, 'Do not invent self-serving review stars');
}
assert(fs.readFileSync(path.join(dist,'index.html'),'utf8').includes('content="noindex,follow"'));
const sitemap = fs.readFileSync(path.join(dist,'sitemap.xml'),'utf8');
assert.equal((sitemap.match(/<loc>/g)||[]).length,Object.keys(seo.pages).length);
assert(!/customer|admin|login|bill|payment/.test(sitemap));
assert(fs.readFileSync(path.join(dist,'robots.txt'),'utf8').includes(seo.origin+'/sitemap.xml'));
console.log('PASS canonical public URLs, verified contact/schema, private noindex and sitemap.');

const home = fs.readFileSync(path.join(dist,'seo-home.html'),'utf8');
assert(home.includes('data-prerendered'));
assert(home.includes('id="home"') && home.includes('Explore Tiffin Plans'));
assert(!/<link[^>]+rel="stylesheet"/.test(home));
console.log('PASS homepage design rendered in initial HTML with inline styles.');

const about = fs.readFileSync(path.join(dist,'seo-about.html'),'utf8');
for(const text of ['data-prerendered','About OM Tiffin Services in Gandhinagar','Your customer account','Before starting your tiffin service','Bhuneshwari Society','href="/plans"','href="/menu"','href="/contact"']) assert(about.includes(text), 'About HTML must include real public content: '+text);
assert(!about.includes('Loading your workspace'), 'About must not be a loading fallback');
assert.equal((about.match(/<h1\b/g)||[]).length,1);
assert(sitemap.includes('<loc>'+seo.origin+'/about</loc><lastmod>2026-10-18</lastmod>'));
console.log('PASS complete About content and internal links available before JavaScript, with a single heading and meaningful lastmod.');

const policies = {
  'privacy-policy': ['Customer information', 'How we use customer information'],
  'terms-and-conditions': ['1st through the 15th', '16th through the last day', 'ordinary cash withdrawals'],
  'refund-policy': ['original payment method', 'Failed UPI merchant payments', 'Failed online card payments', 'T+5 calendar days'],
};
for (const [slug, expected] of Object.entries(policies)) {
  const html = fs.readFileSync(path.join(dist,`seo-${slug}.html`),'utf8');
  assert.equal((html.match(/<h1\b/g)||[]).length,1);
  for (const text of ['data-prerendered','within 48 hours','href="tel:'+seo.phone+'"',...expected]) {
    assert(html.includes(text), `Missing initial policy content on /${slug}: ${text}`);
  }
  assert(home.includes(`href="/${slug}"`), `Homepage should link to /${slug}`);
  assert(sitemap.includes(`<loc>${seo.origin}/${slug}</loc>`));
}
console.log('PASS the three policies have public links, substantive initial HTML and contact details.');

const manifest = JSON.parse(fs.readFileSync(path.join(dist,'.vite/manifest.json'),'utf8'));
for (const [file,entry] of [['seo-home','Home'],['seo-menu','Menu'],['index',null]]) {
  const html = fs.readFileSync(path.join(dist,file+'.html'),'utf8');
  const hints = [...html.matchAll(/<link rel="(?:modulepreload|preload)"[^>]*href="([^"]+)"/g)].map(m=>m[1]);
  assert.equal(hints.length,new Set(hints).size,'Duplicate resource hint in '+file);
  for (const href of hints) {
    assert(href.startsWith('/assets/') && fs.existsSync(path.join(dist,href)),href);
    assert(!/OnlinePayments-|WebsiteOrders-|Dashboard-|RevenueChart-|financeExport-/.test(href),href);
  }
  const key = entry ? 'src/pages/'+entry+'.jsx' : 'src/PrivateRoot.jsx';
  assert(hints.includes('/'+manifest[key].file),file);
  if (entry) assert(!hints.includes('/'+manifest['src/PrivateRoot.jsx'].file));
}
console.log('PASS current release preload targets, route boundaries and unique static hints.');
