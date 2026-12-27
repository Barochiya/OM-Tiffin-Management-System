import test from "node:test";
import assert from "node:assert/strict";
import {calculate,convert,line} from "./manualPricing.js";

test("Physical quantity and paise survive a change of unit",()=>{
  for(const [baseUnit,unit,quantity,expected,rate] of [
    ["kg","g","0.5","500","800"],["L","ml","1.75","1750","60"],["dozen","piece","2","24","120"]
  ]){
    const row={baseUnit,unit:baseUnit,quantity,rate};
    const converted={...row,unit,quantity:convert(row,unit)};
    assert.equal(converted.quantity,expected);
    assert.equal(convert(converted,baseUnit),quantity);
    assert.equal(line(converted).linePaise,line(row).linePaise);
    assert.ok(line(row).linePaise>0);
  }
  assert.throws(()=>convert({unit:"g",quantity:"1"},"ml"));
  assert.throws(()=>convert({unit:"piece",quantity:"1"},"dozen"));
});

test("Amount entry is exact or rejected",()=>{
  for(const [requested,quantity] of [["80","100"],["100","125"],["200","250"],["300","375"],["400","500"],["500","625"],["800","1000"]]){
    const row={baseUnit:"kg",unit:"g",rate:"800",mode:"amount",requested};
    assert.equal(line(row).quantity,quantity);
    assert.equal(line({...row,mode:"quantity",quantity}).linePaise,Number(requested)*100);
  }
  assert.ok(line({baseUnit:"kg",unit:"g",rate:"777",requested:"100",mode:"amount"}).error);
  assert.ok(line({baseUnit:"piece",unit:"piece",rate:"10",quantity:"0.1"}).error);
});

test("Half-up rounding, large totals and invalid discounts",()=>{
  const row={baseUnit:"kg",unit:"kg",rate:"1",quantity:"0.005"};
  assert.equal(line(row).linePaise,1);
  const items=Array(100).fill({...row,quantity:"1",rate:"99999.99"});
  assert.equal(calculate({items}).total,999999900);
  assert.equal(calculate({items,delivery:"1"}).total,null);
  assert.equal(calculate({items,discountType:"percent",discount:"100.01"}).total,null);
});
