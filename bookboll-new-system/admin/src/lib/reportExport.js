// Only field names are remembered. A server-supplied identity separates businesses and roles.
export function reportFilters(params) {
  const skip = new Set(['page','per_page','with_activity','activity_summary','with_directory_count','analytics_only'])
  return Object.fromEntries(Object.entries(params).filter(([key,v]) => !skip.has(key) && v != null && String(v).trim()))
}

export function reportFields(groups, defaults, stored) {
  const allowed = Object.keys(Object.assign({}, ...Object.values(groups)))
  let fields
  try { fields = JSON.parse(stored) } catch {}
  const valid = Array.isArray(fields) ? allowed.filter(k => fields.includes(k)) : []
  return valid.length ? valid : allowed.filter(k => defaults.includes(k))
}

export function matchingGroups(groups, search, translate = value => value) {
  const term = search.trim().toLowerCase()
  return Object.entries(groups).map(([name,fields]) => ({
    name, fields: Object.entries(fields).filter(([,label]) =>
      [name,label,translate(name),translate(label)].some(value => value.toLowerCase().includes(term)))
  })).filter(group => group.fields.length)
}

export async function downloadReport(api, path, body, signal, progress) {
  const post = async (step, payload) => {
    const res = await api.apiFetch(path+'/'+step,{method:'POST',body:payload,signal})
    if (!res.success) throw Error(res.message || 'Export unavailable')
    return res.data
  }
  const { token, batches } = await post('prepare',body)
  let ready = 0
  for (let batch=0; batch<batches; batch++) {
    const data = await post('next',{token,batch})
    ready += data.count
    progress(ready)
  }
  const response = await fetch(api.API_BASE+path+'/download',{
    method:'POST',signal,body:JSON.stringify({token}),
    headers:{Authorization:'Bearer '+api.getAdminToken(),Accept:'application/json',from:'admin-web','Content-Type':'application/json'}
  })
  if (!response.ok || !response.headers.get('content-disposition')?.includes('attachment')) {
    const json = await response.json().catch(()=>null)
    throw Error(json?.message || 'Could not download the file. Please try again.')
  }
  const file = await response.blob()
  if (signal.aborted) return
  const link = document.createElement('a')
  link.href = URL.createObjectURL(file)
  link.download = response.headers.get('content-disposition').match(/filename="?([\w.-]+)/)?.[1] || 'export.'+body.format
  link.click()
  setTimeout(()=>URL.revokeObjectURL(link.href),30000)
}
