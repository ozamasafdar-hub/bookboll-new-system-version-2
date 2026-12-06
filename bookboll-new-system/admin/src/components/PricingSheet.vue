<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import { MousePointer2, Paintbrush, Undo2, Redo2, Move, Copy, Pencil } from 'lucide-vue-next'
import { fmt12 } from '../lib/slots'
import { markDirty } from '../lib/unsavedGuard.js'
import { SHEET_DAYS, clock, HOURLY_ROWS, hourHasMixedPrices, priceAt, rectangle, cellsIn, contains, cellKey,
  editPricing, clipboardMatrix, pasteEdits, rangeMatrix, fillEdits, moveEdits } from '../lib/pricingSheet.js'
const props = defineProps({ groups: { type: Array, required: true }, basePrice: { type: Number, default: 0 }, currency: String })
const emit = defineEmits(['update:pricing'])
const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const root = ref(null), scroller = ref(null), input = ref(null)
const rows = ref(HOURLY_ROWS)
const active = ref({ r: 0, c: 0 }), anchor = ref({ r: 0, c: 0 })
const ranges = ref([rectangle(active.value, active.value)])
const chosenPrice = ref(Number(props.basePrice))
const brush = ref(null), editor = ref(null), editValue = ref(''), error = ref(''), notice = ref('')
const drag = ref(null), preview = ref(null), painted = new Map()
const undo = ref([]), redo = ref([])
const snapshot = () => ({base:Number(props.basePrice),groups:props.groups})
let expected = JSON.stringify(snapshot()), clipboardCut = null
watch(() => [props.groups, props.basePrice], () => {
  const fingerprint = JSON.stringify(snapshot())
  if (fingerprint !== expected) { undo.value = []; redo.value = []; expected = fingerprint }
}, { deep: true })
watch(() => [props.groups, props.basePrice, active.value.r, active.value.c], () => { chosenPrice.value = value(active.value.r,active.value.c) }, {deep:true})
const primary = computed(() => ranges.value[ranges.value.length - 1])
const selected = computed(() => new Set(ranges.value.flatMap(cellsIn).map(p => cellKey(p.r, p.c))))
const palette = computed(() => [Number(props.basePrice), ...[...new Set(props.groups.map(g => Number(g.price)))]
  .filter(p => Number.isFinite(p) && p !== Number(props.basePrice)).sort((a,b) => a-b)])
const mixedCells = computed(() => new Set(rows.value.flatMap((time,r) => DAYS.map((_,c) => hourHasMixedPrices(props.groups,props.basePrice,time,c) ? cellKey(r,c) : null).filter(Boolean))))
const ladder = computed(() => palette.value.slice(1))
const COLORS = ['#148572', '#b68012', '#c96029', '#a63a64']
function tint(price) {
  const i = ladder.value.indexOf(Number(price))
  return i < 0 ? 'var(--text-muted)' : COLORS[Math.round(i * (COLORS.length - 1) / Math.max(1, ladder.value.length - 1))]
}
function value(r,c) { return priceAt(props.groups, props.basePrice, rows.value, r,c) }
function cellStyle(r,c) {
  const p = value(r,c), custom = p !== Number(props.basePrice)
  return { gridRow: r+2, gridColumn: c+2, color: custom ? tint(p) : undefined, background: custom ? tint(p) + '16' : undefined }
}
const address = p => String.fromCharCode(65+p.c) + (p.r+1)
const rangeAddress = rect => address({r:rect.r1,c:rect.c1}) + (rect.r1===rect.r2 && rect.c1===rect.c2 ? '' : ':'+address({r:rect.r2,c:rect.c2}))
function outline(rect) { return { gridRow: (rect.r1+2)+' / '+(rect.r2+3), gridColumn: (rect.c1+2)+' / '+(rect.c2+3) } }
function title(r,c) { return DAYS[c] + ' ' + fmt12(clock(rows.value[r])) + ' start · ' + props.currency + ' ' + value(r,c) }
function focus() { nextTick(() => root.value?.focus({ preventScroll: true })) }
function select(p, extend=false, add=false) {
  if (!extend) anchor.value = p
  active.value = p
  chosenPrice.value = value(p.r,p.c)
  const range = rectangle(anchor.value, p)
  ranges.value = add ? [...ranges.value, range] : [range]
}
function apply(edits, message='Prices updated') {
  try {
    const next = editPricing(props.groups, props.basePrice, rows.value, edits)
    if (JSON.stringify(next) === JSON.stringify(snapshot())) return true
    undo.value = [...undo.value.slice(-49), JSON.parse(JSON.stringify(snapshot()))]
    redo.value = []
    expected = JSON.stringify(next); emit('update:pricing', next); markDirty()
    error.value = ''; notice.value = next.base < Number(props.basePrice) ? 'Base price lowered to '+next.base+'. Other prices are unchanged.' : message
    return true
  } catch (e) { error.value = e.message; return false }
}
function history(direction) {
  if (editor.value) return
  const from = direction==='undo' ? undo : redo, to = direction==='undo' ? redo : undo
  if (!from.value.length) return
  to.value.push(JSON.parse(JSON.stringify(snapshot())))
  const next = from.value.pop()
  expected = JSON.stringify(next); emit('update:pricing', next); markDirty(); error.value=''
  notice.value = direction==='undo' ? 'Change undone' : 'Change redone'; focus()
}
function beginEdit(initial=null) {
  brush.value = null; error.value=''
  editor.value = { ...active.value }
  editValue.value = initial === null ? String(value(active.value.r,active.value.c)) : initial
  nextTick(() => { input.value?.focus(); if (initial === null) input.value?.select() })
}
function commit(all=false) {
  if (!editor.value) return true
  const p = { ...editor.value }
  const targets = all ? [...selected.value].map(key => { const [r,c]=key.split(':').map(Number); return {r,c} }) : [p]
  if (!apply(targets.map(cell => ({ ...cell, price: editValue.value })))) { nextTick(() => input.value?.focus()); return false }
  editor.value = null; focus(); return true
}
function walk(dr,dc,extend=false) {
  const p = {r:Math.max(0, Math.min(rows.value.length-1,active.value.r+dr)),c:Math.max(0,Math.min(6,active.value.c+dc))}
  select(p,extend)
  nextTick(() => root.value?.querySelector('[data-r="'+p.r+'"][data-c="'+p.c+'"]')?.scrollIntoView({block:'nearest',inline:'nearest'}))
}
function tabWalk(back) {
  let index=active.value.r*7+active.value.c+(back?-1:1)
  index=Math.max(0,Math.min(rows.value.length*7-1,index));select({r:Math.floor(index/7),c:index%7});focus()
}
function editKey(e) {
  if(e.key==='Escape'){e.preventDefault();e.stopPropagation();editor.value=null;error.value='';focus()}
  else if(e.key==='Enter'||e.key==='Tab'){
    e.preventDefault();e.stopPropagation()
    if(commit(e.ctrlKey||e.metaKey)) {
      if(e.key==='Tab')tabWalk(e.shiftKey)
      else if(!e.ctrlKey&&!e.metaKey)walk(e.shiftKey?-1:1,0)
    }
  }
}
function keydown(e) {
  if(e.target!==root.value) return
  const mod=e.ctrlKey||e.metaKey
  if(mod && ['c','x','v'].includes(e.key.toLowerCase()))return // native clipboard events
  if(mod && e.key.toLowerCase()==='a'){e.preventDefault();ranges.value=[{r1:0,r2:rows.value.length-1,c1:0,c2:6}];return}
  if(mod && ['z','y'].includes(e.key.toLowerCase())){e.preventDefault();history(e.shiftKey||e.key.toLowerCase()==='y'?'redo':'undo');return}
  const arrows={ArrowUp:[-1,0],ArrowDown:[1,0],ArrowLeft:[0,-1],ArrowRight:[0,1]}
  if(arrows[e.key]){e.preventDefault();walk(...arrows[e.key],e.shiftKey);return}
  if(e.key==='Tab'){e.preventDefault();tabWalk(e.shiftKey);return}
  if(e.key==='Home'||e.key==='End'){e.preventDefault();select({r:mod?(e.key==='Home'?0:rows.value.length-1):active.value.r,c:e.key==='Home'?0:6},e.shiftKey);return}
  if(e.key==='Enter'||e.key==='F2'){e.preventDefault();beginEdit();return}
  if(e.key==='Delete'||e.key==='Backspace'){e.preventDefault();apply([...selected.value].map(k=>{const [r,c]=k.split(':').map(Number);return {r,c,price:props.basePrice}}),'Selection reset to base price');return}
  if(e.key==='Escape'){e.preventDefault();e.stopPropagation();brush.value=null;clipboardCut=null;error.value='';select(active.value);return}
  if(!mod && /^\d$/.test(e.key)){e.preventDefault();beginEdit(e.key)}
}
function copyText(cut=false) {
  if(ranges.value.length!==1){error.value='Copy one rectangular selection at a time.';return null}
  const text=rangeMatrix(props.groups,props.basePrice,rows.value,primary.value).map(line=>line.join('\t')).join('\n')
  clipboardCut=cut?{source:{...primary.value},text,fingerprint:JSON.stringify(snapshot())}:null
  notice.value=cut?'Cut selected prices. Paste to move them.':'Prices copied';return text
}
function onCopy(e,cut=false) {
  if(editor.value || e.target!==root.value)return
  const text=copyText(cut)
  e.preventDefault();if(text!==null)e.clipboardData.setData('text/plain',text)
}
async function copyButton() {
  const text=copyText()
  if(text!==null)try{await navigator.clipboard.writeText(text);focus()}catch{error.value='Press Ctrl+C (or ⌘C) to copy the selection.';focus()}
}
function onPaste(e) {
  if(editor.value || e.target!==root.value)return
  e.preventDefault()
  try {
    if(ranges.value.length!==1)throw new Error('Choose one destination before pasting.')
    const text=e.clipboardData.getData('text/plain'), matrix=clipboardMatrix(text,props.basePrice)
    const edits=pasteEdits(matrix,primary.value,rows.value.length)
    if(clipboardCut && clipboardCut.text===text && clipboardCut.fingerprint===JSON.stringify(snapshot())){
      const source = clipboardCut.source
      const moved = edits.map(cell => ({r:source.r1+(cell.r-primary.value.r1)%matrix.length,c:source.c1+(cell.c-primary.value.c1)%matrix[0].length,price:props.basePrice}))
      edits.unshift(...moved)
    }
    if(apply(edits,'Prices pasted')){
      // Destination bounds come from the paste, not from a cut source.
      const destination=pasteEdits(matrix,primary.value,rows.value.length)
      ranges.value=[rectangle(destination[0],destination[destination.length-1])];clipboardCut=null
    }
  }catch(e){error.value=e.message}
}
let lastPoint=null, animation=0
function cellFromEvent(e) {
  const node=document.elementFromPoint(e.clientX,e.clientY)?.closest('[data-r][data-c]')
  if(!node || !root.value?.contains(node))return null
  return {r:Number(node.dataset.r),c:Number(node.dataset.c)}
}
function start(e,p,kind='select') {
  if(e.button!==0 || editor.value && !commit())return
  e.preventDefault();focus();error.value=''
  if(kind==='select'){
    if(brush.value!==null){kind='paint';painted.clear();painted.set(cellKey(p.r,p.c),{...p,price:brush.value});select(p)}
    else select(p,e.shiftKey,e.ctrlKey||e.metaKey)
  }
  drag.value={kind,source:{...primary.value},start:p,add:e.ctrlKey||e.metaKey,copy:e.ctrlKey||e.metaKey}
  lastPoint=e;document.addEventListener('pointermove',pointerMove);document.addEventListener('pointerup',finish);document.addEventListener('pointercancel',cancelDrag)
  animation=requestAnimationFrame(autoScroll)
}
function pointerMove(e) {
  if(!drag.value)return
  lastPoint=e
  const p=cellFromEvent(e); if(!p)return
  updateDrag(p,e.ctrlKey||e.metaKey)
}
function updateDrag(p,copy=false){
  const d=drag.value; if(!d)return
  if(d.kind==='select'){
    active.value=p
    const next=rectangle(anchor.value,p)
    ranges.value=d.add?[...ranges.value.slice(0,-1),next]:[next]
  }else if(d.kind==='paint'){
    // Include intervening cells even when the pointer skips a narrow row.
    const previous=d.last||d.start
    for(const cell of cellsIn(rectangle(previous,p)))painted.set(cellKey(cell.r,cell.c),{...cell,price:brush.value})
    d.last=p;preview.value=rectangle(d.start,p)
  }else if(d.kind==='fill'){
    const s=d.source
    // Excel-like extension along the axis travelled furthest.
    const dr=p.r<s.r1?s.r1-p.r:p.r>s.r2?p.r-s.r2:0, dc=p.c<s.c1?s.c1-p.c:p.c>s.c2?p.c-s.c2:0
    preview.value=dr>=dc?{...s,r1:Math.min(s.r1,p.r),r2:Math.max(s.r2,p.r)}:{...s,c1:Math.min(s.c1,p.c),c2:Math.max(s.c2,p.c)}
  }else{
    const r=Math.max(0,Math.min(rows.value.length-1-(d.source.r2-d.source.r1),p.r-d.start.r+d.source.r1))
    const c=Math.max(0,Math.min(6-(d.source.c2-d.source.c1),p.c-d.start.c+d.source.c1))
    preview.value={r1:r,c1:c,r2:r+d.source.r2-d.source.r1,c2:c+d.source.c2-d.source.c1};d.copy=copy
  }
}
function autoScroll(){
  if(!drag.value)return
  const el=scroller.value, box=el?.getBoundingClientRect(), e=lastPoint
  if(box && e){
    const dy=e.clientY>box.bottom-28?14:e.clientY<box.top+50?-14:0
    const dx=e.clientX>box.right-24?14:e.clientX<box.left+24?-14:0
    if(dy||dx){
      el.scrollTop+=dy;el.scrollLeft+=dx
      const p=cellFromEvent({clientX:Math.min(box.right-5,Math.max(box.left+85,e.clientX)),clientY:Math.min(box.bottom-5,Math.max(box.top+45,e.clientY))})
      if(p)updateDrag(p,e.ctrlKey||e.metaKey)
    }
  }
  animation=requestAnimationFrame(autoScroll)
}
function clearDrag(){drag.value=null;preview.value=null;lastPoint=null;cancelAnimationFrame(animation);document.removeEventListener('pointermove',pointerMove);document.removeEventListener('pointerup',finish);document.removeEventListener('pointercancel',cancelDrag)}
function cancelDrag(){painted.clear();clearDrag()}
function finish(){
  const d=drag.value,target=preview.value; if(!d)return
  if(d.kind==='paint')apply([...painted.values()])
  if(d.kind==='fill'&&target){if(apply(fillEdits(props.groups,props.basePrice,rows.value,d.source,target),'Prices filled'))ranges.value=[target]}
  if(d.kind==='move'&&target)try{
    const operation=moveEdits(props.groups,props.basePrice,rows.value,d.source,target.r1,target.c1,d.copy)
    if(apply(operation.edits,d.copy?'Selection copied':'Selection moved')){ranges.value=[operation.target];active.value={r:target.r1,c:target.c1};anchor.value={...active.value}}
  }catch(e){error.value=e.message}
  clearDrag();focus()
}
function selectColumn(c){if(editor.value&&!commit())return;ranges.value=[{r1:0,r2:rows.value.length-1,c1:c,c2:c}];active.value={r:0,c};anchor.value={...active.value};focus()}
function selectRow(r){if(editor.value&&!commit())return;ranges.value=[{r1:r,r2:r,c1:0,c2:6}];active.value={r,c:0};anchor.value={...active.value};focus()}
function chooseBrush(price){if(editor.value&&!commit())return;chosenPrice.value=price;brush.value=brush.value===price?null:price;focus()}
onBeforeUnmount(clearDrag)
</script>
<template>
  <div class="price-sheet">
    <div class="sheet-palette">
      <div class="palette-heading"><Paintbrush :size="15"/><span>Quick paint</span></div>
      <button type="button" class="price-pill select-pill" :class="{chosen:brush===null}" :aria-pressed="brush===null" @click="brush=null;focus()"><MousePointer2 :size="14"/>Select cells</button>
      <button v-for="price in palette" :key="price" type="button" class="price-pill" :class="{chosen:chosenPrice===price,brushing:brush===price}" :style="{'--price-color':tint(price)}" :aria-pressed="chosenPrice===price" @click="chooseBrush(price)">
        <span class="price-dot"></span>{{currency}} {{price}}<small v-if="price===Number(basePrice)">Base</small>
      </button>
    </div>
    <div class="sheet-tools">
      <span class="sheet-address">{{ranges.map(rangeAddress).join(', ')}}</span>
      <span class="sheet-mode">{{brush===null?'Select cells, then type a price':'Painting '+currency+' '+brush}}</span>
      <div class="sheet-actions">
        <button type="button" class="sheet-edit" aria-label="Edit selected price" title="Edit selected price" @click="beginEdit()"><Pencil :size="15"/></button>
        <button type="button" aria-label="Copy selected prices" title="Copy · Ctrl+C" @click="copyButton"><Copy :size="15"/></button>
        <button type="button" aria-label="Undo price change" title="Undo · Ctrl+Z" :disabled="!undo.length" @click="history('undo')"><Undo2 :size="16"/></button>
        <button type="button" aria-label="Redo price change" title="Redo · Ctrl+Shift+Z" :disabled="!redo.length" @click="history('redo')"><Redo2 :size="16"/></button>
      </div>
    </div>
    <div ref="scroller" class="sheet-scroll">
      <div ref="root" class="sheet-grid" role="grid" aria-label="Weekly start-time prices" tabindex="0"
           :aria-rowcount="rows.length+1" aria-colcount="8" :aria-multiselectable="true" :aria-activedescendant="'price-cell-'+active.r+'-'+active.c"
           :class="{painting:brush!==null}" :style="{gridTemplateRows:'40px repeat('+rows.length+', 32px)'}"
           @keydown="keydown" @copy="onCopy" @cut="onCopy($event,true)" @paste="onPaste">
        <div class="sheet-corner">Start time</div>
        <button v-for="(day,c) in DAYS" :key="day" type="button" tabindex="-1" role="columnheader" class="sheet-day" :style="{gridColumn:c+2,gridRow:1}" @click="selectColumn(c)"><small>{{String.fromCharCode(65+c)}}</small>{{day}}</button>
        <template v-for="(time,r) in rows" :key="time">
          <button type="button" tabindex="-1" role="rowheader" class="sheet-time" :class="{hour:time%60===0}" :style="{gridRow:r+2,gridColumn:1}" @click="selectRow(r)"><small>{{r+1}}</small>{{fmt12(clock(time))}}</button>
          <div v-for="(_,c) in DAYS" :id="'price-cell-'+r+'-'+c" :key="r+':'+c" role="gridcell" class="sheet-cell" :class="{selected:selected.has(cellKey(r,c)),active:active.r===r&&active.c===c,base:value(r,c)===Number(basePrice),painted:drag?.kind==='paint'&&painted.has(cellKey(r,c))}"
               :data-r="r" :data-c="c" :style="cellStyle(r,c)" :aria-label="title(r,c)" :title="mixedCells.has(cellKey(r,c)) ? 'Multiple prices within this hour. Edit here to replace the hour, or use Time group view for exact times.' : title(r,c)"  :aria-selected="selected.has(cellKey(r,c))"
               @pointerdown="start($event,{r,c})" @dblclick="select({r,c});beginEdit()">
            <input v-if="editor?.r===r&&editor?.c===c" :ref="el => input = el" v-model="editValue" inputmode="decimal" class="sheet-input" :aria-label="'Price for '+DAYS[c]+' '+fmt12(clock(time))" @pointerdown.stop @keydown="editKey" @blur="commit()"/>
            <span v-else>{{value(r,c)}}<small v-if="mixedCells.has(cellKey(r,c))" class="mixed-price" aria-label="Multiple prices within this hour"> *</small></span>
          </div>
        </template>
        <div v-for="(range,i) in ranges" :key="'selection'+i" class="sheet-selection" :style="outline(range)">
          <template v-if="i===ranges.length-1&&brush===null&&!editor">
            <button type="button" tabindex="-1" class="sheet-move" aria-label="Drag selected prices to move or hold Control to copy" title="Drag to move · Ctrl to copy" @pointerdown.stop="start($event,{r:range.r1,c:range.c1},'move')"><Move :size="12"/></button>
            <button type="button" tabindex="-1" class="sheet-fill" aria-label="Drag to fill prices" title="Drag to copy prices into adjacent cells" @pointerdown.stop="start($event,{r:range.r2,c:range.c2},'fill')"></button>
          </template>
        </div>
        <div v-if="preview" class="sheet-preview" :style="outline(preview)"></div>
      </div>
    </div>
    <div class="sheet-footer"><span>{{selected.size}} {{selected.size===1?'cell':'cells'}} selected</span><span>{{currency}} per booking · priced by start time</span></div>
    <p v-if="error" class="sheet-error" role="alert">{{error}}</p>
    <p v-if="mixedCells.size" class="sheet-help">* Multiple prices within this hour. Use Time group view for exact times; editing a cell replaces the whole hour.</p>
    <p class="sheet-help">Double-click or type to edit · Shift / Ctrl to select · Ctrl+C / V to copy / paste · Drag the corner to fill</p>
    <span class="sr-only" role="status">{{notice}}</span>
  </div>
</template>
<style scoped>
.price-sheet{border:1px solid var(--border);border-radius:10px;overflow:hidden;background:var(--surface)}
.sheet-palette{display:flex;align-items:center;gap:7px;flex-wrap:wrap;padding:12px;background:var(--surface)}
.palette-heading{display:flex;gap:6px;align-items:center;font-size:12px;color:var(--text-muted);margin-inline-end:4px}
.price-pill{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;min-height:32px;font-size:12px;border:1px solid var(--border);border-radius:7px;background:var(--surface);color:var(--text)}
.price-pill.chosen{border-color:var(--primary);box-shadow:0 0 0 1px var(--primary);background:var(--primary-soft);color:var(--primary-ink)}
.price-pill.brushing{border-style:dashed}.mixed-price{font-weight:700}.price-pill small{font-size:10px;color:var(--text-muted);padding-inline-start:3px}.price-dot{width:7px;height:7px;background:var(--price-color);border-radius:50%}
.sheet-tools{display:flex;gap:10px;align-items:center;background:var(--bg);border-block:1px solid var(--border);padding:7px 10px}
.sheet-address{font:600 12px monospace;border:1px solid var(--border);border-radius:4px;padding:4px 8px;min-width:56px;background:var(--surface);max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sheet-mode{font-size:12px;color:var(--text-muted)}.sheet-actions{display:flex;gap:4px;margin-inline-start:auto}.sheet-actions button{display:grid;place-items:center;width:28px;height:28px;border-radius:4px;color:var(--text-muted)}.sheet-actions button:hover:not(:disabled){color:var(--primary);background:var(--primary-soft)}.sheet-actions button:disabled{opacity:.35}
.sheet-scroll{overflow:auto;max-height:490px;overscroll-behavior:contain}
.sheet-grid{position:relative;display:grid;grid-template-columns:105px repeat(7,minmax(67px,1fr));min-width:600px;outline:0;user-select:none}
.sheet-corner,.sheet-day{position:sticky;top:0;background:var(--bg);z-index:5;border-bottom:1px solid var(--border)}
.sheet-corner{left:0;z-index:6;display:flex;align-items:center;padding:0 12px;font-size:11px;font-weight:600;color:var(--text-muted)}
.sheet-day{display:flex;flex-direction:column;justify-content:center;gap:1px;align-items:center;font-size:12px;font-weight:600;border-inline-start:1px solid var(--border)}
.sheet-day small{font-size:9px;color:var(--text-muted);font-weight:400}
.sheet-time{position:sticky;left:0;z-index:4;display:flex;align-items:center;justify-content:space-between;gap:4px;background:var(--bg);border-bottom:1px solid var(--border);padding:0 8px;font-size:10px;color:var(--text-muted);font-variant-numeric:tabular-nums}
.sheet-time.hour{color:var(--text);font-weight:600}.sheet-time small{font-size:9px;opacity:.55;font-weight:400}
.sheet-cell{position:relative;display:flex;align-items:center;justify-content:center;border-inline-start:1px solid var(--border);border-bottom:1px solid var(--border);font-size:12px;font-variant-numeric:tabular-nums;cursor:cell;touch-action:pan-x pan-y}
.sheet-cell.base{color:var(--text-muted)}.sheet-cell.selected:after{content:'';position:absolute;inset:0;background:var(--primary);opacity:.08;pointer-events:none}
.sheet-cell.active{box-shadow:inset 0 0 0 1px var(--primary)}
.painting .sheet-cell{cursor:crosshair}.sheet-cell.painted:after{content:'';position:absolute;inset:0;background:var(--primary);opacity:.16}
.sheet-selection,.sheet-preview{pointer-events:none;z-index:3;border:2px solid var(--primary);position:relative;min-width:0;min-height:0}
.sheet-grid:not(:focus-within) .sheet-selection{border-color:var(--text-muted);opacity:.6}
.sheet-preview{border:2px dashed var(--primary);background:color-mix(in srgb,var(--primary) 8%,transparent);z-index:3}
.sheet-fill{position:absolute;bottom:-5px;right:-5px;pointer-events:auto;width:9px;height:9px;min-height:0;padding:0;background:var(--primary);border:1px solid var(--surface);cursor:crosshair;z-index:4}
.sheet-move{position:absolute;top:2px;left:2px;pointer-events:auto;display:grid;place-items:center;width:18px;height:13px;padding:0;min-height:0;background:var(--primary);color:white;border-radius:3px;cursor:grab}
.sheet-input{position:absolute!important;inset:0;width:100%!important;height:100%;border:0!important;border-radius:0!important;text-align:center;padding:0 3px!important;background:var(--surface)!important;color:var(--text)!important;font-size:12px!important;z-index:4;outline:2px solid var(--primary)!important;user-select:text}
.sheet-footer{display:flex;justify-content:space-between;gap:8px;padding:9px 12px;border-top:1px solid var(--border);font-size:11px;color:var(--text-muted);background:var(--bg)}
.sheet-help{padding:8px 12px;margin:0;font-size:11px;line-height:1.6;color:var(--text-muted)}
.sheet-error{margin:0;padding:9px 12px;background:var(--danger-bg);color:var(--danger-ink);font-size:12px}
.sr-only{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap}
@media(max-width:760px){.sheet-mode{display:none}.sheet-palette{padding:10px}.price-pill{min-height:38px}.sheet-actions button{width:34px;height:34px}.sheet-footer{flex-wrap:wrap}.sheet-scroll{max-height:430px}}
</style>
