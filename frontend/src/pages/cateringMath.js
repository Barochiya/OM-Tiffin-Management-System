import {paise} from "./manualPricing";
export const meals=["Breakfast","Lunch","Dinner"];
export const whole=value=>/^[1-9]\d{0,5}$/.test(String(value))?Number(value):0;
export const lineTotal=row=>whole(row.quantity)*(paise(row.rate)||0);
// Integer paise throughout. The server recalculates and refuses a different total.
export function cateringTotals(d){
  const subtotal=d.items.reduce((sum,row)=>sum+lineTotal(row),0);
  const [delivery,service,other,discount]=[d.delivery,d.serviceCharge,d.otherCharges,d.discount].map(v=>paise(v===""||v==null?0:v));
  const percent=d.discountType==="percent";
  const invalid=!d.items.length||d.items.some(row=>!lineTotal(row))||[delivery,service,other,discount].includes(null)||(percent&&discount>10000);
  const deduction=invalid?0:percent?Math.floor((subtotal*discount+5000)/10000):discount;
  const total=subtotal+delivery+service+other-deduction;
  return {subtotal,delivery,service,other,deduction,total:invalid||deduction>subtotal||total<1||total>999999999?null:total};
}
export const blankDish=()=>({description:"",quantity:"",unit:"plate",rate:"",pricing:"item",meal:"Lunch",included:[],about:"",instructions:""});
export const blankExtra=()=>({...blankDish(),unit:"piece",pricing:"extra"});
export const fromPackage=(p,quantity="")=>({...blankDish(),packageId:p._id,description:p.name,rate:String(p.price),meal:p.meal,about:p.description||"",included:p.included.map(v=>({...v})),quantity});
