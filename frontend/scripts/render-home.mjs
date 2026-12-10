import { readFileSync, writeFileSync } from "node:fs";
import { renderHome, renderAbout, renderPolicy } from "../.prerender/prerender.js";
writeFileSync(new URL("../.prerender/home.html", import.meta.url), renderHome());
console.log("Rendered public homepage without network requests or private data.");

writeFileSync(new URL("../.prerender/about.html", import.meta.url), await renderAbout());
console.log("Rendered full public About page without network requests or private data.");

const seo = JSON.parse(readFileSync(new URL("../src/services/publicSeo.json", import.meta.url), "utf8"));
for (const [path, page] of Object.entries(seo.pages)) {
  if (page.sections) writeFileSync(new URL(`../.prerender${path}.html`, import.meta.url), renderPolicy(path));
}
