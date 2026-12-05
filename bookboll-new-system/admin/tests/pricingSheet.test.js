import test from 'node:test'
import assert from 'node:assert/strict'
import { pricingRows, priceAt, writePrices, clipboardMatrix, pasteEdits, rangeMatrix, fillEdits, moveEdits, editPricing, HOURLY_ROWS, hourHasMixedPrices } from '../src/lib/pricingSheet.js'
const group=(changes={})=>({id:1,name:'Evening',price:300,start_time:'18:00',end_time:'22:00',days:'1,2',sort_order:0,...changes})
test('start-time prices keep seam boundaries and never apply a later window to an earlier start',()=>{
 const groups=[group({start_time:'18:10',end_time:'19:05'})], rows=pricingRows(groups)
 assert.ok(rows.includes(1090));assert.ok(rows.includes(1145))
 assert.equal(priceAt(groups,250,rows,rows.indexOf(1080),0),250)
 assert.equal(priceAt(groups,250,rows,rows.indexOf(1090),0),300)
 assert.equal(priceAt(groups,250,rows,rows.indexOf(1145),0),250)
})
test('multi-price paste rewrites atomically and preserves every price outside the selection',()=>{
 const groups=[group(),group({id:2,name:'Weekend',price:400,start_time:'00:00',end_time:'00:00',days:'0,6'})], rows=pricingRows(groups)
 const edits=pasteEdits(clipboardMatrix('310\t320\n330\t250\n',250),{r1:72,r2:72,c1:0,c2:0},rows.length)
 const next=writePrices(groups,250,rows,edits)
 for(let r=0;r<rows.length;r++)for(let c=0;c<7;c++){
  const edit=edits.find(e=>e.r===r&&e.c===c)
  assert.equal(priceAt(next,250,rows,r,c),edit?.price??priceAt(groups,250,rows,r,c),r+':'+c)
 }
 assert.equal(next.find(g=>g.name==='Weekend').id,2)
})
test('clearing overlap falls to base, with precedence elsewhere unchanged',()=>{
 const groups=[group(),group({id:2,price:400,sort_order:1,days:'1'})], rows=pricingRows(groups)
 const next=writePrices(groups,250,rows,[{r:72,c:0,price:250}])
 assert.equal(priceAt(next,250,rows,72,0),250)
 assert.equal(priceAt(next,250,rows,73,0),300)
 assert.equal(priceAt(next,250,rows,72,1),300)
})
test('fill handle repeats a two-row pattern in both directions',()=>{
 const rows=pricingRows(),groups=writePrices([],100,rows,[{r:4,c:2,price:125},{r:5,c:2,price:150}])
 const source={r1:4,r2:5,c1:2,c2:2},target={r1:2,r2:9,c1:2,c2:2}
 const next=writePrices(groups,100,rows,fillEdits(groups,100,rows,source,target))
 assert.deepEqual(rangeMatrix(next,100,rows,target).flat(),[125,150,125,150,125,150,125,150])
})
test('drag moving overlapping cells snapshots source and clears only the old source',()=>{
 const rows=pricingRows(),groups=writePrices([],100,rows,[{r:0,c:0,price:125},{r:1,c:0,price:150}]),source={r1:0,r2:1,c1:0,c2:0}
 const op=moveEdits(groups,100,rows,source,1,0)
 const next=writePrices(groups,100,rows,op.edits)
 assert.deepEqual(rangeMatrix(next,100,rows,{r1:0,r2:2,c1:0,c2:0}).flat(),[100,125,150])
 const copied=writePrices(groups,100,rows,moveEdits(groups,100,rows,source,0,1,true).edits)
 assert.deepEqual(rangeMatrix(copied,100,rows,{r1:0,r2:1,c1:0,c2:1}),[[125,125],[150,150]])
})
test('paste tiles compatible selections and rejects partial malformed or out-of-grid edits',()=>{
 assert.equal(pasteEdits([[125]],{r1:0,r2:2,c1:0,c2:2},96).length,9)
 for(const text of ['0','125\tno','125\t130\n140','-3','125.123'])assert.throws(()=>clipboardMatrix(text,100))
 assert.deepEqual(pasteEdits([[125,150]],{r1:0,r2:0,c1:6,c2:6},96),[{r:0,c:6,price:125}])
 assert.throws(()=>writePrices([],100,pricingRows(),[{r:0,c:0,price:150},{r:1,c:0,price:0}]))
 assert.deepEqual(clipboardMatrix('\t125',100),[[100,125]])
})
test('repeated sheet edits coalesce without repricing unrelated named groups',()=>{
 const rows=pricingRows();let groups=[group({days:'1',start_time:'00:00',end_time:'00:30',sort_order:0})]
 groups=writePrices(groups,250,rows,[{r:0,c:0,price:400}])
 groups=writePrices(groups,250,rows,[{r:1,c:0,price:400}])
 assert.equal(groups.length,1)
 assert.equal(groups[0].start_time,'00:00');assert.equal(groups[0].end_time,'00:30')
})

test('hourly edits retain every untouched quarter-hour and irregular boundary',()=>{
 const groups=[group({start_time:'18:10',end_time:'19:05'})], rows=pricingRows(groups)
 assert.equal(HOURLY_ROWS.length,24)
 assert.equal(hourHasMixedPrices(groups,250,1080,0),true)
 const next=editPricing(groups,250,HOURLY_ROWS,[{r:19,c:0,price:350}])
 for(let r=0;r<rows.length;r++)for(let c=0;c<7;c++)
   assert.equal(priceAt(next.groups,next.base,rows,r,c),c===0&&rows[r]>=1140&&rows[r]<1200?350:priceAt(groups,250,rows,r,c))
})
test('lowering a price updates the base while preserving all other prices',()=>{
 const groups=[group()], rows=pricingRows(groups)
 const next=editPricing(groups,250,HOURLY_ROWS,[{r:0,c:0,price:100}])
 assert.equal(next.base,100)
 for(let r=0;r<rows.length;r++)for(let c=0;c<7;c++)
   assert.equal(priceAt(next.groups,next.base,rows,r,c),c===0&&rows[r]<60?100:priceAt(groups,250,rows,r,c),r+':'+c)
 assert.throws(()=>editPricing(groups,250,HOURLY_ROWS,[{r:0,c:0,price:0}]))
})
test('large paste clips at bottom and right edges without wrapping or rejecting',()=>{
 const edits=pasteEdits([[120,130,140],[150,160,170],[180,190,200]],{r1:22,r2:22,c1:5,c2:5},24)
 assert.deepEqual(edits,[{r:22,c:5,price:120},{r:22,c:6,price:130},{r:23,c:5,price:150},{r:23,c:6,price:160}])
 const next=editPricing([],100,HOURLY_ROWS,edits)
 assert.equal(priceAt(next.groups,next.base,HOURLY_ROWS,23,6),160)
 assert.equal(priceAt(next.groups,next.base,HOURLY_ROWS,23,0),100)
 assert.throws(()=>moveEdits([],100,HOURLY_ROWS,{r1:0,r2:2,c1:0,c2:2},23,6))
})
