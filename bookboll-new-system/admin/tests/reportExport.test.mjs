import test from 'node:test'
import assert from 'node:assert/strict'
import { reportFilters, reportFields, matchingGroups, downloadReport } from '../src/lib/reportExport.js'

test('preserves actual filters without consuming the current page or analytics',()=>{
  const input={status:['confirmed'],page:2,per_page:25,with_activity:1,search:'',city_id:[],currency:['QAR'],sort:'created_at'}
  assert.deepEqual(reportFilters(input),{status:['confirmed'],currency:['QAR'],sort:'created_at'})
  assert.equal(input.page,2)
})
const groups={Booking:{id:'Booking ID',date:'Booking date'},Customer:{name:'Name',phone:'Phone'}}
test('drops revoked and stale fields, keeps contact optional and handles broken preferences',()=>{
  assert.deepEqual(reportFields(groups,['id'],'["treasury","phone","phone"]'),['phone'])
  for (const stored of [null,'{}','[','["treasury"]']) assert.deepEqual(reportFields(groups,['id'],stored),['id'])
})
test('group search handles group names, individual fields and translated labels',()=>{
  assert.equal(matchingGroups(groups,'CUSTOMER')[0].fields.length,2)
  assert.deepEqual(matchingGroups(groups,'phone')[0].fields,[['phone','Phone']])
  assert.equal(matchingGroups(groups,'هاتف',s=>s==='Phone'?'هاتف':s).length,1)
})
test('a failed batch prevents downloading a partial file',async()=>{
  const paths=[]
  const api={apiFetch:async path=>{
    paths.push(path)
    return path.endsWith('prepare')?{success:true,data:{token:'test',batches:3}}:{success:false,message:'Expired'}
  }}
  await assert.rejects(downloadReport(api,'/report',{},new AbortController().signal,()=>{}),/Expired/)
  assert.deepEqual(paths,['/report/prepare','/report/next'])
})
