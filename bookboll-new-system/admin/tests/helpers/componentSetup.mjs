import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as slots from '../../src/lib/slots.js'
import * as pricingSheet from '../../src/lib/pricingSheet.js'

export function setupComponent(file, props, extraImports = {}) {
  const source = readFileSync(new URL(`../../src/components/${file}.vue`, import.meta.url), 'utf8')
  const { descriptor, errors } = parse(source, { filename: file + '.vue' })
  if (errors.length) throw errors[0]
  let code = compileScript(descriptor, { id: 'creation-controls' }).content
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
export function setupPricingSheet(t) {
  const listeners = new Map()
  const original = {}
  for (const [name, value] of Object.entries({
    document: {
      addEventListener: (key, listener) => listeners.set(key, listener),
      removeEventListener: key => listeners.delete(key),
    },
    requestAnimationFrame: () => 1,
    cancelAnimationFrame: () => {},
  })) {
    original[name] = Object.getOwnPropertyDescriptor(globalThis, name)
    Object.defineProperty(globalThis, name, { configurable: true, value })
  }
  const component = setupComponent('PricingSheet', { groups: [], basePrice: 100, currency: 'QAR' }, {
    vue: { ...vue, onBeforeUnmount: fn => t.after(fn) },
    '../lib/slots': slots,
    '../lib/pricingSheet.js': pricingSheet,
  })
  t.after(() => {
    component.stop()
    for (const [key, descriptor] of Object.entries(original)) {
      if (descriptor) Object.defineProperty(globalThis, key, descriptor)
      else delete globalThis[key]
    }
  })
  return { ...component, listeners }
}
