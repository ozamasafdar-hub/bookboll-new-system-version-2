import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as slots from '../../src/lib/slots.js'
import * as pricingSetup from '../../src/lib/pricingSetup.js'

export function setupComponent(file, props, extraImports = {}) {
  const source = readFileSync(new URL(`../../src/components/${file}.vue`, import.meta.url), 'utf8')
  let code = compileScript(parse(source).descriptor, { id: 'creation-controls' }).content
  for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
    if (node.type === 'ImportDeclaration') {
      const declarations = node.specifiers.map(s => `const ${s.local.name} = imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name)}];`).join('\n')
      code = code.slice(0, node.start) + declarations + code.slice(node.end)
    } else if (node.type === 'ExportDefaultDeclaration') code = code.slice(0, node.start) + 'return ' + code.slice(node.declaration.start)
  }
  code = code.replaceAll('import.meta.env', '({})')
  const noop = () => {}
  const imports = new Proxy({ vue, ...extraImports }, { get: (target, key) => target[key] || new Proxy({}, { get: () => noop }) })
  const scope = vue.effectScope()
  const events = []
  const reactiveProps = vue.reactive(props)
  const state = scope.run(() => new Function('imports', code)(imports).setup(reactiveProps, {
    expose: noop,
    emit: (event, value) => { events.push([event, value]); if (event.startsWith('update:')) reactiveProps[event.slice(7)] = value },
  }))
  return { state, events, props: reactiveProps, stop: () => scope.stop() }
}
export function setupPricingGrid(overrides = {}) {
  const errors = []
  const props = {
    groups: [], hours: [], venueHours: [], customSlots: [], startTimeMode: 'auto',
    basePrice: 100, slotDuration: 60, pattern: 'B', currency: 'QAR', ...overrides,
  }
  const component = setupComponent('PricingGrid', props, {
    '../lib/slots': slots,
    '../lib/pricingSetup.js': pricingSetup,
    '../lib/toast.js': { useToast: () => ({ error: message => errors.push(message) }) },
  })
  return { ...component, errors }
}
