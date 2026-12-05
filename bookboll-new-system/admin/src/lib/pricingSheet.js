import { groupDays } from './pricingSetup.js'

export const SHEET_DAYS = [1, 2, 3, 4, 5, 6, 0]
export const minutes = t => { const [h, m] = String(t || '00:00').split(':').map(Number); return h * 60 + m }
export const clock = n => n >= 1440 ? '00:00' : String(Math.floor(n / 60)).padStart(2, '0') + ':' + String(n % 60).padStart(2, '0')
const endOf = g => minutes(g.end_time) || 1440
export function pricingRows(groups = []) {
  return [...new Set([...Array.from({ length: 96 }, (_, i) => i * 15), ...groups.flatMap(g => [minutes(g.start_time), endOf(g)])])]
    .filter(n => Number.isFinite(n) && n >= 0 && n < 1440).sort((a, b) => a - b)
}
export function priceGroupAt(groups, day, start) {
  const id = g => Number.isFinite(Number(g.id)) ? Number(g.id) : Number.MAX_SAFE_INTEGER
  return groups.filter(g => groupDays(g).includes(day) && start >= minutes(g.start_time) && start < endOf(g))
    .sort((a, b) => (Number(a.sort_order) || 0) - (Number(b.sort_order) || 0) || id(a) - id(b))[0] || null
}
export const priceAt = (groups, base, rows, r, c) => Number(priceGroupAt(groups, SHEET_DAYS[c], rows[r])?.price ?? base)
export const rectangle = (a, b) => ({ r1: Math.min(a.r, b.r), r2: Math.max(a.r, b.r), c1: Math.min(a.c, b.c), c2: Math.max(a.c, b.c) })
export function cellsIn(rect) {
  const cells = []
  for (let r = rect.r1; r <= rect.r2; r++) for (let c = rect.c1; c <= rect.c2; c++) cells.push({ r, c })
  return cells
}
export const contains = (rect, r, c) => r >= rect.r1 && r <= rect.r2 && c >= rect.c1 && c <= rect.c2
export const cellKey = (r, c) => r + ':' + c
export function validPrice(value, base) {
  if (String(value).trim() === '') return Number(base)
  if (!/^\d+(\.\d{1,2})?$/.test(String(value).trim())) throw new Error('Enter a valid price with up to two decimal places.')
  const price = Number(value)
  if (!Number.isFinite(price) || price > 99999999) throw new Error('Enter a price below 100,000,000.')
  if (price <= 0) throw new Error('Enter a price greater than zero.')
  return price
}
// Rebuild only affected groups. All untouched days, time boundaries, names and
// precedence survive a sheet edit. Values remain in the existing pricing groups.
function runs(cells, rows) {
  const blocks = new Map()
  for (let c = 0; c < 7; c++) {
    let start = null
    for (let r = 0; r <= rows.length; r++) {
      const included = r < rows.length && cells.has(cellKey(r, c))
      if (included && start === null) start = r
      if (!included && start !== null) {
        const key = rows[start] + '-' + (rows[r] ?? 1440)
        if (!blocks.has(key)) blocks.set(key, { start_time: clock(rows[start]), end_time: clock(rows[r] ?? 1440), days: [] })
        blocks.get(key).days.push(SHEET_DAYS[c]); start = null
      }
    }
  }
  return [...blocks.values()].map(b => ({ ...b, days: b.days.sort((a, b) => a - b).join(',') }))
}
let sequence = 0
const newId = () => 'tmp-sheet-' + Date.now() + '-' + (++sequence)
export function writePrices(groups, base, rows, edits) {
  const assignments = new Map()
  for (const { r, c, price } of edits) {
    if (!Number.isInteger(r) || r < 0 || r >= rows.length || !Number.isInteger(c) || c < 0 || c >= 7) throw new Error('The selection extends outside the price sheet.')
    assignments.set(cellKey(r, c), validPrice(price, base))
  }
  if (!assignments.size) return groups
  const result = []
  const byPrice = new Map()
  for (const [key, price] of assignments) if (price !== Number(base)) {
    if (!byPrice.has(price)) byPrice.set(price, new Set())
    byPrice.get(price).add(key)
  }
  for (const group of groups) {
    const squares = new Set()
    let affected = false
    for (let c = 0; c < 7; c++) if (groupDays(group).includes(SHEET_DAYS[c])) {
      for (let r = 0; r < rows.length; r++) if (rows[r] >= minutes(group.start_time) && rows[r] < endOf(group)) {
        const key = cellKey(r, c)
        if (assignments.has(key)) affected = true
        else squares.add(key)
      }
    }
    // Coalesce generated sheet groups of this price across repeated edits.
    const generated = /^Sheet /.test(group.name || '') && (Number(group.sort_order) || 0) === 0
      && [...squares].every(key => { const [r,c] = key.split(':').map(Number); return priceGroupAt(groups, SHEET_DAYS[c], rows[r]) === group })
    if (generated && byPrice.has(Number(group.price))) {
      for (const key of squares) byPrice.get(Number(group.price)).add(key)
    } else if (!affected) result.push({ ...group })
    else runs(squares, rows).forEach((block, i) => result.push({ ...group, ...block, id: i ? newId() : group.id }))
  }
  for (const [price, squares] of byPrice) runs(squares, rows).forEach(block => result.push({
    ...block, id: newId(), name: 'Sheet ' + price, price, sort_order: 0,
  }))
  return result
}
export function clipboardMatrix(text, base) {
  const lines = String(text).replace(/\r\n?/g, '\n').replace(/\n+$/, '').split('\n').map(line => line.split('\t'))
  const width = lines[0].length
  if (lines.some(line => line.length !== width)) throw new Error('Paste a rectangular selection of prices.')
  return lines.map(line => line.map(value => validPrice(value, base)))
}
export function pasteEdits(matrix, target, rowCount) {
  const height = target.r2 - target.r1 + 1, width = target.c2 - target.c1 + 1
  const tile = height % matrix.length === 0 && width % matrix[0].length === 0
  const h = tile ? height : matrix.length, w = tile ? width : matrix[0].length
  if (target.r1 < 0 || target.c1 < 0 || target.r1 >= rowCount || target.c1 >= 7) throw new Error('Choose a cell inside the price sheet.')
  return cellsIn({ r1: target.r1, c1: target.c1, r2: Math.min(rowCount - 1, target.r1 + h - 1), c2: Math.min(6, target.c1 + w - 1) })
    .map(({ r, c }) => ({ r, c, price: matrix[(r - target.r1) % matrix.length][(c - target.c1) % matrix[0].length] }))
}
export function rangeMatrix(groups, base, rows, rect) {
  return Array.from({ length: rect.r2 - rect.r1 + 1 }, (_, i) =>
    Array.from({ length: rect.c2 - rect.c1 + 1 }, (_, j) => priceAt(groups, base, rows, rect.r1 + i, rect.c1 + j)))
}
export function fillEdits(groups, base, rows, source, target) {
  const matrix = rangeMatrix(groups, base, rows, source), h = matrix.length, w = matrix[0].length
  return cellsIn(target).filter(({ r, c }) => !contains(source, r, c)).map(({ r, c }) => ({
    r, c, price: matrix[((r - source.r1) % h + h) % h][((c - source.c1) % w + w) % w],
  }))
}
export function moveEdits(groups, base, rows, source, r, c, copy = false) {
  const target = { r1: r, c1: c, r2: r + source.r2 - source.r1, c2: c + source.c2 - source.c1 }
  if (target.r2 >= rows.length || target.c2 >= 7 || r < 0 || c < 0) throw new Error('The moved selection extends outside the price sheet.')
  const pasted = pasteEdits(rangeMatrix(groups, base, rows, source), target, rows.length)
  return { target, edits: [...(copy ? [] : cellsIn(source).map(cell => ({ ...cell, price: base }))), ...pasted] }
}

// The sheet shows hours; precise legacy group boundaries remain intact until an
// edit explicitly replaces that hour. Checkout still resolves the booking start.
export const HOURLY_ROWS = Array.from({ length: 24 }, (_, i) => i * 60)
export function rebasePrices(groups, oldBase, newBase) {
  if (!(newBase < oldBase)) return groups
  const rows = pricingRows(groups), fallback = []
  for (let r = 0; r < rows.length; r++) for (let c = 0; c < 7; c++)
    if (!priceGroupAt(groups, SHEET_DAYS[c], rows[r])) fallback.push({r,c,price:oldBase})
  return [...groups, ...writePrices([], newBase, rows, fallback)]
}
export function editPricing(groups, base, displayRows, edits) {
  const validated = edits.map(e => ({...e, price:validPrice(e.price, base)}))
  const nextBase = Math.min(Number(base), ...validated.map(e => e.price))
  const precise = pricingRows(groups), expanded = []
  for (const edit of validated) {
    if (!Number.isInteger(edit.r) || edit.r < 0 || edit.r >= displayRows.length || !Number.isInteger(edit.c) || edit.c < 0 || edit.c > 6)
      throw new Error('The selection extends outside the price sheet.')
    const start = displayRows[edit.r], end = displayRows[edit.r + 1] ?? 1440
    precise.forEach((minute,r) => { if (minute >= start && minute < end) expanded.push({...edit,r}) })
  }
  return {base:nextBase, groups:writePrices(rebasePrices(groups, Number(base), nextBase), nextBase, precise, expanded)}
}
export function hourHasMixedPrices(groups, base, hour, column) {
  const prices = pricingRows(groups).filter(t => t >= hour && t < hour + 60)
    .map(t => Number(priceGroupAt(groups, SHEET_DAYS[column], t)?.price ?? base))
  return new Set(prices).size > 1
}
