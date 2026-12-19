import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileStyle } from '@vue/compiler-sfc'

test('contrast palettes apply to their cards without changing the page theme variables', () => {
  for (const name of ['AppDownloadCard']) {
    const {descriptor}=parse(readFileSync(new URL(`../src/components/${name}.vue`,import.meta.url),'utf8'))
    const css=compileStyle({source:descriptor.styles[0].content,id:'data-v-theme-check',scoped:true}).code
    const rules=css.match(/html\.[^{}]+\{[^}]+\}/g)
    assert.ok(rules?.length)
    for (const rule of rules) assert.match(rule.split('{')[0],/\[data-v-theme-check\]/)
  }
})

test('open notification inboxes take priority over app prompts in either reading direction', () => {
  const card = readFileSync(new URL('../src/components/AppDownloadCard.vue', import.meta.url), 'utf8')
  const bell = readFileSync(new URL('../src/customer/components/NotificationBell.vue', import.meta.url), 'utf8')
  assert.match(card, /querySelectorAll\([^\n]*\.nb-panel, \.ab-panel/)
  assert.match(bell, /\.nb-panel\s*\{[^}]*inset-inline-end:\s*0;/)
})
