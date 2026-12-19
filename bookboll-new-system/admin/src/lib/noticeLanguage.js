import { appLang } from './autoTranslate.js'
import arabic from '../locales/notifications.ar.json'

export const tr = (en, ar) => appLang.value === 'ar' ? ar : en
export function local(value) {
  if (!value || appLang.value !== 'ar') return value
  return Object.hasOwn(arabic, value) ? arabic[value] : value
}
export function reference(value) {
  return value.replace(/^(.+?)(?= #| ••|$)/, prefix => local(prefix))
}
export function searchTerm(value) {
  const term = value.trim().replace(/[٠-٩]/g, d => String(d.charCodeAt(0) - 1632))
  if (appLang.value !== 'ar') return term
  const [prefix, number] = term.split(/\s*#\s*/)
  const match = Object.keys(arabic).find(key => arabic[key] === prefix)
  return match ? match + (number ? ' #'+number : '') : term
}
