import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
import {parse,compileScript} from '@vue/compiler-sfc'
import {parse as parseJs} from '@babel/parser'
import * as vue from 'vue'
import * as dates from '../src/lib/calendarDate.js'
const source=readFileSync(new URL('../src/pages/SpecialDays.vue',import.meta.url),'utf8')
let compiled=compileScript(parse(source).descriptor,{id:'special-day-selection'}).content
for(const node of parseJs(compiled,{sourceType:'module'}).program.body.slice().reverse()){
 if(node.type==='ImportDeclaration'){
  const vars=node.specifiers.map(s=>'const '+s.local.name+'=imports['+JSON.stringify(node.source.value)+']['+JSON.stringify(s.type==='ImportDefaultSpecifier'?'default':s.imported.name)+'];').join('\n')
  compiled=compiled.slice(0,node.start)+vars+compiled.slice(node.end)
 }else if(node.type==='ExportDefaultDeclaration')compiled=compiled.slice(0,node.start)+'return '+compiled.slice(node.declaration.start)
}
function setup(t){
 const scope=vue.effectScope();t.after(()=>scope.stop())
 const noop=()=>{}
 const imports=new Proxy({
  vue:{...vue,onMounted:noop},
  'vue-router':{useRoute:()=>({query:{}})},
  '../lib/calendarDate.js':dates,
  '../lib/currentUser.js':{useCurrentUser:()=>({isSuperAdmin:vue.ref(true),isCountryAdmin:vue.ref(false),currentOwnerUserId:vue.ref(null),isProviderScoped:vue.ref(false),scopeLocations:x=>x})}
 },{get:(target,key)=>target[key]||new Proxy({},{get:()=>noop})})
 return scope.run(()=>new Function('imports',compiled)(imports).setup({}, {expose:noop}))
}
test('schedule page initializes and multi-select stays inside the displayed scope',async t=>{
 const s=setup(t)
 assert.equal(s.selectedRows.value.length,0)
 s.period.value='upcoming'
 const date='2099-04-20'
 s.locations.value=[{id:'1',name:'Arena'},{id:'2',name:'Elsewhere'}]
 s.listings.value=[{id:'10',location_id:'1',name:'Court'}]
 s.days.value=[
  {id:'a',date,location_id:'1',listing_id:null,is_closed:true,name:'Closure'},
  {id:'b',date,location_id:'1',listing_id:'10',is_closed:false,name:'Custom'},
  {id:'c',date,location_id:'2',listing_id:null,is_closed:true,name:'Other'},
 ]
 await vue.nextTick()
 s.venueFilter.value='1';await vue.nextTick()
 s.toggleVisible(true)
 assert.deepEqual(s.selectedRowIds.value,['a','b'])
 s.editSelected()
 assert.deepEqual(s.bulkRows.value.map(row=>[row.id,row.date,row.listing_id]),[['a',date,null],['b',date,'10']])
 s.kindFilter.value='custom';await vue.nextTick()
 assert.deepEqual(s.selectedRowIds.value,['b'])
 s.venueFilter.value='2';await vue.nextTick()
 assert.deepEqual(s.selectedRowIds.value,[])
 assert.equal(s.allVisibleSelected.value,false)
})
