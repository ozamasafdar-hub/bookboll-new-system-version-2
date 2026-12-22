export function validHeadcount(value) {
  return Number.isInteger(value) && value > 0 && value <= 2147483647
}

export function shareUrl(base, token, arabic) {
  if (!/^[a-f0-9]{64}$/.test(token)) return ''
  return base + (arabic ? '/ar' : '') + '/invitation#invite=' + token
}

export function takeInvitation(location, history) {
  if (!/\/invitation\/?$/.test(location.pathname)) return
  if (location.hash.startsWith('#trial=')) {
    const offer = location.hash.slice(7)
    history.replaceState({ ...history.state, invitation:null,
      trial:/^[1-9][0-9]{0,17}\.[a-f0-9]{64}$/.test(offer) ? offer : null }, '', location.pathname + location.search)
    return
  }
  if (!location.hash.startsWith('#invite=')) return
  if (history.state?.trial) history.replaceState({ ...history.state, trial:null }, '')
  const credential = location.hash.slice(8)
  // Remove the fragment before the router, analytics or login can copy it.
  history.replaceState({ ...history.state, invitation: /^[a-f0-9]{64}$/.test(credential) ? credential : null },
    '', location.pathname + location.search)
}
