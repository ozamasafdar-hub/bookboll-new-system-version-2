// A single in-flight read shared by bootstrap and authentication. Never reuse a
// response after an account/support token change or beyond this page startup.
export function createStartupRead(read, now = Date.now) {
  let pending = null
  return {
    prime(token) {
      if (!token) return
      pending = { token, started: now(), result: read(token) }
    },
    take(token) {
      const current = pending
      pending = null
      return current && current.token === token && now() - current.started < 15000
        ? current.result : read(token)
    },
  }
}
