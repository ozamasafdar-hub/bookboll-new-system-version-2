export function validHeadcount(value) {
  return Number.isInteger(value) && value > 0 && value <= 2147483647
}

export function shareUrl(base, token, arabic) {
  if (!/^[a-f0-9]{64}$/.test(token)) return ''
  return base + (arabic ? '/ar' : '') + '/invitation#invite=' + token
}

export function takeInvitation(location, history) {
  if (!/\/invitation\/?$/.test(location.pathname) || !location.hash.startsWith('#invite=')) return
  const credential = location.hash.slice(8)
  // Remove the fragment before the router, analytics or login can copy it.
  history.replaceState({ ...history.state, invitation: /^[a-f0-9]{64}$/.test(credential) ? credential : null },
    '', location.pathname + location.search)
}
