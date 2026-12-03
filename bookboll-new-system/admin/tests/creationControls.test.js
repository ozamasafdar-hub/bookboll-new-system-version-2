import test from 'node:test'
import assert from 'node:assert/strict'
import { setupComponent, setupPricingGrid } from './helpers/componentSetup.mjs'
import * as storefrontSort from '../src/lib/storefrontSort.js'
import * as photoOrder from '../src/lib/photoOrder.js'

function setup(t, file, props, extraImports) {
  const component = setupComponent(file, props, extraImports)
  t.after(component.stop)
  return component
}
function pricing(t) {
  const result = setupPricingGrid({ hours: [
    { day_of_week: 1, is_open: true, periods: [{ open_time: '09:00', close_time: '18:00' }] },
    { day_of_week: 2, is_open: false, periods: [] },
  ] })
  t.after(result.stop)
  result.state.directPriceInput.value = 150
  return result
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

/* Painted squares live in pricing GROUPS here, not in a separate `cells` array:
 * the grid pools each price's squares and cuts them back into hour-range
 * rectangles, so a contiguous drag is one group rather than one row per hour. */
const painted = (groups) => groups.map(g => [g.price, g.start_time, g.end_time, String(g.days)])

test('touch scroll does not paint prices; a completed tap paints once', t => {
  const { state, props } = pricing(t)
  const first = { day: 1, slot: '09:00' }, second = { day: 1, slot: '10:00' }
  state.onPointerDown({ pointerType: 'touch', button: 0 }, first)
  state.onPointerEnter({ pointerType: 'touch', buttons: 1 }, second)
  state.endPaint() // the browser cancels the gesture when the grid scrolls
  assert.equal(props.groups.length, 0)
  state.onPointerDown({ pointerType: 'touch', button: 0 }, first)
  state.onClick({ detail: 1 }, first) // touch compatibility click with no pointerType
  assert.deepEqual(painted(props.groups), [[150, '09:00', '10:00', '1']])
  assert.equal(state.painting.value, false)
})

test('mouse click and drag paint once without the click erasing the price', t => {
  const { state, props } = pricing(t)
  const first = { day: 1, slot: '09:00' }, second = { day: 1, slot: '10:00' }
  state.onPointerDown({ pointerType: 'mouse', button: 2 }, first)
  assert.equal(props.groups.length, 0)
  const press = { pointerType: 'mouse', button: 0, preventDefault() {} }
  state.onPointerDown(press, first)
  state.onPointerEnter({ pointerType: 'mouse', buttons: 1 }, second)
  state.endPaint()
  // Both hours merge into one rectangle, and the click that ends the drag must
  // not be read as a second press — that would erase what was just painted.
  assert.deepEqual(painted(props.groups), [[150, '09:00', '11:00', '1']])
  state.onClick({ detail: 1 }, first) // legacy MouseEvent
  assert.deepEqual(painted(props.groups), [[150, '09:00', '11:00', '1']])
  state.onPointerDown(press, first)
  state.endPaint()
  state.onClick({ pointerType: 'mouse', detail: 1 }, first)
  assert.deepEqual(painted(props.groups), [[150, '10:00', '11:00', '1']])
})

test('keyboard activation respects closed times and minimum price', t => {
  const { state, props, errors } = pricing(t)
  const closed = { day: 2, slot: '09:00', reason: 'listing' }
  const open = { day: 1, slot: '09:00' }
  state.explainClosed(closed)
  assert.match(errors.at(-1), /closed in this listing/)
  state.onClick({ detail: 0 }, closed)
  assert.equal(props.groups.length, 0)
  state.directPriceInput.value = 50
  state.onClick({ detail: 0 }, open)
  assert.equal(props.groups.length, 0)
  assert.equal(state.priceInputError.value, true)
  state.directPriceInput.value = 150
  state.onClick({ detail: 0 }, open)
  assert.deepEqual(painted(props.groups), [[150, '09:00', '10:00', '1']])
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
