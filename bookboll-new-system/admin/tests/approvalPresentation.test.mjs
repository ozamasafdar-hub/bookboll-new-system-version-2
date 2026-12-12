import test from 'node:test'
import assert from 'node:assert/strict'
import {reviewComparison,submissionKind,safeReviewUrl,sameReviewValue,reviewText} from '../src/lib/approvalPresentation.js'

test('new submissions and empty staged objects are not mislabelled as edits',()=>{
  assert.equal(submissionKind({pending_content:{}}),'new')
  assert.equal(submissionKind({previous_snapshot:{name:'Earlier'}}),'resubmission')
  assert.equal(submissionKind({pending_content:{name:'Proposed'}}),'edit')
})
test('staged snapshots show only actual differences, including removed content',()=>{
  const fields=reviewComparison({name:'Court',description:'Old',photos:['/old.png'],pending_content:{name:'Court',description:'',photos:[]}})
  assert.deepEqual(fields.filter(f=>f.changed).map(f=>f.key),['description','photos'])
  assert.equal(fields.find(f=>f.key==='description').before,'Old')
  assert.equal(fields.find(f=>f.key==='description').after,'')
})
test('full resubmissions compare against the earlier snapshot without inventing missing history',()=>{
  const changes=reviewComparison({name:'New',base_price:120,capacity:4,previous_snapshot:{name:'Old',base_price:'100'}}).filter(f=>f.changed)
  assert.deepEqual(changes.map(f=>f.key),['name','base_price'])
  assert.equal(changes[1].before,'100')
})
test('equivalent numeric data and object property order do not produce false changes',()=>{
  assert.equal(sameReviewValue({price:100,name:'Court'},{name:'Court',price:'100'}),true)
  assert.equal(sameReviewValue(false,0),false)
  assert.equal(sameReviewValue(null,''),true)
  assert.equal(sameReviewValue(['Mon','Tue'],['Tue','Mon']),false)
})
test('image and map previews only accept web or local absolute URLs',()=>{
  assert.equal(safeReviewUrl('javascript:alert(1)'),'')
  assert.equal(safeReviewUrl('data:text/html,test'),'')
  assert.equal(safeReviewUrl('//untrusted.example/image.png'),'')
  assert.equal(safeReviewUrl('/storage/example.png'),'/storage/example.png')
  assert.equal(safeReviewUrl('https://example.com/image.png'),'https://example.com/image.png')
})
test('review values preserve zero, disabled values and currency context',()=>{
  assert.equal(reviewText(0,'base_price','QAR'),'QAR 0.00')
  assert.equal(reviewText(false),'Disabled')
  assert.equal(reviewText(60,'slot_duration'),'60 minutes')
  assert.equal(reviewText(null),'Not provided')
})
