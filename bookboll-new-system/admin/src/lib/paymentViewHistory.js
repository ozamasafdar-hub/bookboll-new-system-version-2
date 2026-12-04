// Browsers can retain history.state on disk. Store only a reference there;
// searches and filters belong to this signed-in account in this tab.
const STORE = 'bb_payment_views_v1'
const ENTRY = 'bbPaymentView'
const MAX_ENTRIES = 30

export function paymentViewScope(user, support) {
  if (!user?.id || support?.invalid) return ''
  return JSON.stringify([user.id, user.business_id, user.owner_user_id, user.role, user.country_id, support?.session_id])
}
export function paymentEntryId(history) { return history?.state?.[ENTRY] || null }
export function clearPaymentViews() {
  try { sessionStorage.removeItem(STORE) } catch { /* browser storage is optional */ }
}
function entries(storage, scope) {
  const raw = storage.getItem(STORE)
  if (!raw) return []
  const data = JSON.parse(raw)
  if (data.scope === scope && Array.isArray(data.entries)) return data.entries
  storage.removeItem(STORE)
  return []
}
export function readPaymentView(scope, path, history, storage) {
  if (!scope) return null
  try {
    const id = paymentEntryId(history)
    return entries(storage || sessionStorage,scope).find(entry => entry.id === id && entry.path === path)?.view || null
  } catch { return null }
}
function storeView(scope, path, view, id, storage) {
  if (!scope) return null
  try {
    const tab = storage || sessionStorage
    const previous = entries(tab,scope)
    tab.setItem(STORE, JSON.stringify({scope,entries:[
      {id,path,view}, ...previous.filter(entry=>entry.id!==id).slice(0,MAX_ENTRIES-1),
    ]}))
    return id
  } catch { return null }
}
export function paymentRegisterLocation(scope, path, view, storage) {
  const id = storeView(scope, path, view, crypto.randomUUID(), storage)
  return id ? {path, state:{[ENTRY]:id}} : {path}
}
export function writePaymentView(scope, path, view, history, storage) {
  if (!scope || (history?.state?.current && history.state.current !== path)) return null
  try {
    const id = storeView(scope, path, view, paymentEntryId(history) || crypto.randomUUID(), storage)
    if (id && !paymentEntryId(history)) history.replaceState({...history.state,[ENTRY]:id}, '')
    return id
  } catch { return paymentEntryId(history) }
}
