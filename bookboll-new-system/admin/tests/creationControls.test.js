import test from 'node:test'
import assert from 'node:assert/strict'
import { setupComponent, setupPricingSheet } from './helpers/componentSetup.mjs'
import * as storefrontSort from '../src/lib/storefrontSort.js'
import * as photoOrder from '../src/lib/photoOrder.js'

function setup(t, file, props, extraImports) {
  const component = setupComponent(file, props, extraImports)
  t.after(component.stop)
  return component
}

test('searching filter options preserves independent multiple selections and clears the entire filter', t => {
  const { state, props } = setup(t, 'MultiSelect', { modelValue: [], options: [{value:1,label:'Qatar'}, {value:2,label:'Pakistan'}, {value:3,label:'United Arab Emirates'}], placeholder:'All countries', maxDisplay:2 })
  state.query.value = 'qa'
  assert.deepEqual(state.matches.value.map(o => o.value), [1])
  state.toggle(1); state.query.value = 'PAK'; state.toggle(2)
  assert.deepEqual(props.modelValue,[1,2])
  assert.deepEqual(state.matches.value.map(o => o.value),[2])
  state.query.value = 'no results'
  assert.equal(state.matches.value.length,0)
  assert.equal(state.selected.value.length,2)
  state.toggle(1)
  assert.deepEqual(props.modelValue,[2])
})

test('a payment filter fits above the mobile keyboard and restores focus without scrolling', t => {
  const { state } = setup(t, 'MultiSelect', {modelValue:[], options:[], placeholder:'All currencies'})
  const originalWindow = globalThis.window
  globalThis.window = { innerWidth:390, innerHeight:844, visualViewport:{width:390, height:315, offsetTop:50} }
  t.after(() => {
    if (originalWindow === undefined) delete globalThis.window
    else globalThis.window = originalWindow
  })
  let focusOptions
  state.trigger.value = {
    getBoundingClientRect: () => ({top:150, bottom:194, left:25, width:346}),
    focus: options => { focusOptions = options },
  }
  state.open.value = true
  state.positionDropdown()
  assert.equal(state.dropdownStyle.value.top, '62px')
  assert.equal(state.dropdownStyle.value.maxHeight, '291px')
  state.close()
  assert.equal(state.open.value, false)
  assert.deepEqual(focusOptions,{preventScroll:true})
})

test('photo control emits the complete reordered gallery and announces its cover', t => {
  const { state, props } = setup(t, 'PhotoOrderEditor', { modelValue:['a','b','c'] }, {'../lib/photoOrder.js':photoOrder})
  state.move(2,0)
  assert.deepEqual(props.modelValue,['c','a','b'])
  assert.match(state.announcement.value,/set as the cover/)
  state.remove(1)
  assert.deepEqual(props.modelValue,['c','b'])
})

test('photo dragging stages an order and only commits on drop; cancellation preserves the gallery', t => {
  const { state, props, events } = setup(t, 'PhotoOrderEditor', {modelValue:['a','b','c']}, {'../lib/photoOrder.js':photoOrder})
  const key = key => ({key,preventDefault(){},stopPropagation(){}})
  state.keyDrag(key(' '),2)
  state.keyDrag(key('Home'),2)
  assert.equal(state.drag.value.to,0)
  assert.deepEqual(props.modelValue,['a','b','c'])
  state.keyDrag(key('Escape'),2)
  assert.equal(events.length,0)
  assert.equal(state.drag.value,null)
  state.keyDrag(key('Enter'),2)
  state.keyDrag(key('ArrowLeft'),2)
  state.keyDrag(key('Enter'),2)
  assert.deepEqual(props.modelValue,['a','c','b'])
  assert.equal(events.length,1)
})

test('pointer drop outside the gallery cancels, and a touch drop commits the indicated order', t => {
  const { state, props } = setup(t, 'PhotoOrderEditor', {modelValue:['a','b','c']}, {'../lib/photoOrder.js':photoOrder})
  state.drag.value={from:0,to:2,keyboard:false,overGallery:false}
  state.stopDrag()
  assert.deepEqual(props.modelValue,['a','b','c'])
  state.drag.value={from:2,to:0,keyboard:false,overGallery:true}
  state.stopDrag()
  assert.deepEqual(props.modelValue,['c','a','b'])
  assert.match(state.announcement.value,/cover/)
})

test('select all covers matching options and preserves selections outside the search', t => {
  const { state, props } = setup(t, 'MultiSelect', {modelValue:['outside'],options:[{value:'outside',label:'Qatar'},{value:'a',label:'North club'},{value:'b',label:'North court'}],placeholder:'All venues',maxDisplay:2})
  state.query.value='North'
  assert.equal(state.allMatchesSelected.value,false)
  state.toggle('a')
  assert.equal(state.someMatchesSelected.value,true)
  assert.equal(state.allMatchesSelected.value,false)
  state.toggleAllMatches(true)
  assert.deepEqual(props.modelValue,['outside','a','b'])
  assert.equal(state.allMatchesSelected.value,true)
  state.toggleAllMatches(false)
  assert.deepEqual(props.modelValue,['outside'])
  state.query.value=''
  state.toggleAllMatches(true)
  assert.deepEqual(props.modelValue,['outside','a','b'])
  state.toggleAllMatches(true)
  assert.equal(props.modelValue.length,3)
  state.toggleAllMatches(false)
  assert.deepEqual(props.modelValue,[])
  state.query.value='no results'
  assert.equal(state.allMatchesSelected.value,false)
})

test('separate admin sort choices persist and must be read back before reporting success', async t => {
  let server={space:'recommended',venue:'name'}, writes=[]
  const api={fetchStorefrontSort:async()=>({...server}),saveStorefrontSortValue:async(view,value)=>{writes.push([view,value]);server[view]=value;return {success:true}}}
  const {state}=setup(t,'StorefrontOrderSettings',{marketplace:true},{'../lib/paymentAccounts.js':api,'../lib/storefrontSort.js':storefrontSort})
  await state.load()
  state.current.value.space='price_desc';state.current.value.venue='newest'
  await state.save()
  assert.deepEqual(writes,[['space','price_desc'],['venue','newest']])
  assert.equal(state.changed.value,false)
  assert.equal(state.message.value,'Default orders saved.')
})

test('an older server that ignores a sort change cannot produce a success message', async t => {
  const api={fetchStorefrontSort:async()=>({space:'recommended',venue:'recommended'}),saveStorefrontSortValue:async()=>({success:true})}
  const {state}=setup(t,'StorefrontOrderSettings',{marketplace:false},{'../lib/paymentAccounts.js':api,'../lib/storefrontSort.js':storefrontSort})
  await state.load();state.current.value.venue='price_asc';await state.save()
  assert.equal(state.message.value,'')
  assert.match(state.error.value,/could not be confirmed/)
  assert.equal(state.changed.value,true)
})

const press = { pointerType: 'mouse', button: 0, preventDefault() {} }
const monday = { r: 9, c: 0 }

test('touch scrolling cancels a paint gesture and a completed tap commits once', t => {
  const { state, events, listeners } = setupPricingSheet(t)
  const touch = { ...press, pointerType: 'touch' }
  state.chooseBrush(150)
  state.start(touch, monday)
  state.updateDrag({r:10,c:0})
  listeners.get('pointercancel')()
  assert.deepEqual(events, [])
  assert.equal(listeners.size,0)
  state.start(touch, monday)
  listeners.get('pointerup')()
  assert.equal(events.length,1)
  assert.equal(events[0][0],'update:pricing')
  const [group] = events[0][1].groups
  assert.deepEqual([group.price,group.start_time,group.end_time,String(group.days)],[150,'09:00','10:00','1'])
  assert.equal(state.drag.value,null)
})

test('mouse drag paints intervening hours once, undo restores base pricing', t => {
  const { state, events, listeners } = setupPricingSheet(t)
  state.chooseBrush(150)
  state.start({...press,button:2},monday)
  assert.equal(listeners.size,0)
  state.start(press,monday)
  state.updateDrag({r:11,c:0})
  listeners.get('pointerup')()
  state.finish()
  assert.equal(events.length,1)
  const [group] = events[0][1].groups
  assert.deepEqual([group.price,group.start_time,group.end_time,String(group.days)],[150,'09:00','12:00','1'])
  state.history('undo')
  assert.deepEqual(events[1],['update:pricing',{base:100,groups:[]}])
})

test('keyboard editing rejects zero and applies a positive price to the selected day', t => {
  const { state, events } = setupPricingSheet(t)
  state.select({r:9,c:1})
  state.keydown({target:null,key:'0',preventDefault(){}})
  const enter = {key:'Enter',preventDefault(){},stopPropagation(){}}
  state.editKey(enter)
  assert.equal(events.length,0)
  assert.match(state.error.value,/greater than zero/)
  state.editValue.value='150'
  state.editKey(enter)
  const [group] = events[0][1].groups
  assert.deepEqual([group.price,group.start_time,group.end_time,String(group.days)],[150,'09:00','10:00','2'])
})

test('copying hours requires confirmation and creates independent day periods', async t => {
  let answer = false
  const { state, props, events } = setup(t, 'WeeklyHours', {
    modelValue: [{ day_of_week: 1, is_open: true, periods: [{ open_time: '10:00', close_time: '17:00' }] }],
    parentHours: [], showInherit: false, slotDuration: 60,
  }, { '../lib/confirm.js': { askConfirm: async () => answer } })
  await state.clone(1)
  assert.equal(events.length, 0)
  answer = true
  await state.clone(1)
  assert.equal(props.modelValue.length, 7)
  assert.ok(props.modelValue.every(day => day.periods[0].open_time === '10:00'))
  props.modelValue[0].periods[0].open_time = '11:00'
  assert.equal(props.modelValue[1].periods[0].open_time, '10:00')
})

const period = (open_time, close_time) => ({ open_time, close_time })
const day = (day_of_week, ...periods) => ({ day_of_week, is_open: !!periods.length, periods })

test('multiple breaks create distinct time ranges and preserve midnight in both editors', t => {
  const monday = day(1, period('00:00', '00:00'))
  for (const showInherit of [false, true]) {
    const { state, props } = setup(t, 'WeeklyHours', { modelValue:[monday], parentHours:[monday], showInherit })
    const current = () => props.modelValue[0]
    assert.equal(state.nextRange(current()), null)
    state.addBreak(current())
    state.addBreak(current())
    assert.deepEqual(current().periods, [
      period('00:00', '06:00'), period('06:15', '12:00'), period('12:15', '00:00'),
    ])
    assert.equal(state.breakLabel(current(), 2), '15 min break')
    assert.equal(state.venueTimes(current(), 1, false).includes('06:00'), false)
    assert.equal(state.venueTimes(current(), 1, true).includes('12:15'), false)
    assert.equal(state.venueTimes(current(), 2, true).at(-1), '00:00')
    state.showGrid()
    assert.equal(state.gridStep.value, 15)
    assert.equal(state.slotIsOpen(1, '12:00'), false)
    state.toggleSlot(1, '12:00')
    assert.deepEqual(current().periods, [period('00:00', '06:00'), period('06:15', '00:00')])
  }
})

test('booking availability respects venue breaks, closed days and partial grid cells', async t => {
  const monday = day(1, period('07:00', '12:15'), period('14:00', '19:00'))
  const tuesday = day(2, period('09:00', '17:00'))
  const { state, props, events } = setup(t, 'WeeklyHours', {
    modelValue:[], parentHours:[monday, tuesday, day(3)], showInherit:true,
  }, { '../lib/confirm.js': { askConfirm: async () => true } })
  state.toggleOpen(3, true)
  state.toggleSlot(1, '12:00')
  assert.equal(events.length, 0)
  state.toggleOpen(1, true)
  assert.deepEqual(props.modelValue[0], monday)
  assert.equal(state.venueTimes(monday, 0, true).at(-1), '12:15')
  assert.equal(state.venueTimes(monday, 1, false)[0], '14:00')
  assert.equal(state.nextRange(monday), null)
  state.removePeriod(1, 1)
  state.addVenueRange(props.modelValue[0])
  assert.deepEqual(props.modelValue[0].periods[1], period('14:00', '15:00'))
  state.useAllHours(1)
  await state.clone(1)
  assert.deepEqual(props.modelValue[1], day(2, period('09:00', '12:15'), period('14:00', '17:00')))
  assert.ok(props.modelValue.slice(2).every(row => !row.is_open && !row.periods.length))
})

test('a final grid cell ends at midnight without adding duplicate late-night hours', t => {
  const { state, props } = setup(t, 'WeeklyHours', { modelValue:[], parentHours:[], showInherit:false })
  state.gridStep.value = 15
  state.toggleSlot(1, '23:45')
  assert.deepEqual(props.modelValue[0].periods, [period('23:45', '00:00')])
  assert.equal(state.breakIndex(props.modelValue[0]), -1)
  state.addVenueRange(props.modelValue[0])
  assert.deepEqual(props.modelValue[0].periods, [period('00:00', '01:00'), period('23:45', '00:00')])
})
