// Exact thousandths of a unit and integer paise. Never round the requested quantity.
export const units = ["plate","piece","tiffin","kg","g","L","ml","packet","box","dozen"];
const families = [{kg:1000,g:1},{L:1000,ml:1},{dozen:12,piece:1}];
export const family = unit => families.find(group => Object.hasOwn(group,unit));
export const unitKey = value => {
  const raw=String(value??"").trim(), key=raw.toLowerCase();
  return new Map(Object.entries({kilogram:"kg",kilograms:"kg",gram:"g",grams:"g",l:"L",litre:"L",liter:"L",millilitre:"ml",milliliter:"ml",pieces:"piece",pcs:"piece",pc:"piece"})).get(key) || (units.includes(key)?key:raw);
};
export function paise(input) {
  const match=/^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(String(input));
  return match ? Number(match[1])*100+Number((match[2]||"").padEnd(2,"0")) : null;
}
export const rupees=n=>n==null?"—":(n/100).toLocaleString("en-IN",{style:"currency",currency:"INR"});
function milli(value){
  const m=/^(\d{1,9})(?:\.(\d{1,3}))?$/.exec(String(value));
  return m?BigInt(m[1])*1000n+BigInt((m[2]||"").padEnd(3,"0")):0n;
}
const decimal=q=>String(q/1000n)+(q%1000n?"."+String(q%1000n).padStart(3,"0").replace(/0+$/,""):"");
function factors(base,unit){
  const group=family(base);
  if (!base||!unit||(base!==unit&&(!group||group!==family(unit)))) throw Error("Choose compatible units.");
  return [BigInt(group?.[base]??1),BigInt(group?.[unit]??1)];
}
export function convert(row,unit){
  const [a,b]=factors(row.unit,unit);
  const q=milli(row.quantity)*a;
  // a is the current unit's physical multiplier.
  if(q%b||(!["kg","g","L","ml"].includes(unit)&&q/b%1000n))throw Error("This quantity cannot be shown exactly in "+unit+". Keep "+row.unit+".");
  return decimal(q/b);
}
export function line(row){
  try {
    const rate=paise(row.rate),[base,factor]=factors(row.baseUnit,row.unit);
    if(!rate)throw Error("Enter a positive rate with up to two decimals.");
    const numerator=BigInt(rate)*factor,scale=1000n*base;
    let q=milli(row.quantity);
    if(row.mode==="amount"){
      const wanted=paise(row.requested);
      if(!wanted)throw Error("Enter the requested amount.");
      const value=BigInt(wanted)*scale;
      if(value%numerator)throw Error("No exact quantity at this rate. Change the amount or choose a smaller unit.");
      q=value/numerator;
    }
    if(q<=0n||q>999999999999n||q*factor>100000n*scale)throw Error("Enter a valid quantity with up to three decimals.");
    if(q%1000n&&(row.pricing==="package"||!["kg","g","L","ml"].includes(row.unit)))throw Error("This item requires a whole quantity. Change the quantity or amount.");
    const result=(q*numerator+scale/2n)/scale;
    if(result<1n||result>999999999n)throw Error("The line amount is outside the billing limit.");
    const converted=Number(numerator)/Number(base)/100;
    return {quantity:decimal(q),linePaise:Number(result),per:(numerator%base?"≈ ":"")+"₹"+converted.toLocaleString("en-IN",{maximumFractionDigits:6})+" / "+row.unit};
  }catch(e){return {error:e.message,linePaise:null,quantity:""}}
}
export function calculate(d){
  const items=d.items.map(line);
  const subtotal=items.reduce((s,x)=>s+(x.linePaise||0),0);
  const [delivery,other,discount]=[d.delivery,d.other,d.discount].map(v=>paise(v||0));
  const percent=d.discountType==="percent";
  const invalid=items.some(i=>i.error)||!items.length||subtotal>999999999||[delivery,other,discount].includes(null)||(percent&&discount>10000);
  const deduction=invalid?0:percent?Math.floor((subtotal*discount+5000)/10000):discount;
  const total=subtotal+delivery+other-deduction;
  return {items,subtotal,delivery,other,deduction,total:invalid||deduction>subtotal||total<1||total>999999999?null:total};
}