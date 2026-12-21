import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'
import { createSSRApp, onServerPrefetch } from 'vue'
import { renderToString } from 'vue/server-renderer'

const vite = await createServer({ server: { middlewareMode: true, hmr: false }, appType: 'custom' })
after(() => vite.close())
const file = fileURLToPath(new URL('../../shared/PolicyAgreement.vue', import.meta.url))
const { default: Agreement } = await vite.ssrLoadModule(file)

function prompt(surface, status, release = {}) {
  const data = {
    pending: true, subject: { can_sign: true },
    changes: [{version:3, summary:'Newest note'}, {version:2, summary:'Older note'}],
    current: { id: 42, version: 3, effective_at: '2026-12-20 00:00:00', ...release },
    ...status,
  }
  const api = async () => ({ success: true, data })
  const app = createSSRApp({
    ...Agreement,
    setup(props, context) {
      const view = Agreement.setup(props, context)
      onServerPrefetch(() => view.load())
      return view
    },
  }, { identity: 1, surface, api, router: {} })
  return renderToString(app)
}

test('first signature keeps the current terms and required action without a change history', async () => {
  for (const surface of ['dashboard', 'marketplace', 'provider_site']) {
    const html = await prompt(surface, {previous_version:0})
    assert.doesNotMatch(html, /What changed|Earlier changes|Newest note|Older note/)
    assert.match(html, /Read full terms/)
    assert.match(html, /Version 3/)
    assert.match(html, /Accept and continue/)
    assert.match(html, /closedby="none"/)
  }
})

test('returning signers still see all updates since their last accepted version', async () => {
  const html = await prompt('dashboard', {previous_version:1})
  assert.match(html, /What changed/)
  assert.match(html, /Newest note/)
  assert.match(html, /Earlier changes/)
  assert.match(html, /Older note/)
})

test('a targeted rate review keeps its own summary and full review link', async () => {
  const html = await prompt('dashboard', {previous_version:0, changes:[{version:3, summary:'New venue rate'}]},
    {scope:'fees', label:'Venue rates'})
  assert.match(html, /New venue rate/)
  assert.match(html, /See rate changes/)
})

test('older status responses distinguish general signatures from private addenda', async () => {
  const privateOnly = [{version:1, label:'Business terms'}]
  assert.doesNotMatch(await prompt('dashboard', {history:[]}), /What changed/)
  assert.doesNotMatch(await prompt('dashboard', {history:privateOnly}), /What changed/)
  assert.match(await prompt('dashboard', {history:[...privateOnly, {version:1}]}), /What changed/)
})
