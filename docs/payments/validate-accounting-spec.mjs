// Specification checks only: no application, network or external payment operations.
// Run: node docs/payments/validate-accounting-spec.mjs
import { readFileSync, existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';

const base = dirname(fileURLToPath(import.meta.url));
const names = ['ACCOUNTING_POSTING_SPEC.md', 'ACCOUNTING_ACCEPTANCE_CRITERIA.md', 'ACCOUNTING_POLICY_DECISIONS.md'];
const documents = new Map(names.map(name => [name, readFileSync(resolve(base, name), 'utf8')]));
const rawExamples = readFileSync(resolve(base, 'accounting-posting-examples.json'), 'utf8');
const examples = JSON.parse(rawExamples);
const errors = [];
const check = (condition, message) => { if (!condition) errors.push(message); };
const definitions = [
  ['flow', 'ACCOUNTING_POSTING_SPEC.md', /^\| (F\d{2}) \|/gm, 26],
  ['confirmed_rule', 'ACCOUNTING_POSTING_SPEC.md', /^\| (C\d{2}) \|/gm, 12],
  ['template', 'ACCOUNTING_POSTING_SPEC.md', /^### (T\d{2}) /gm, 19],
  ['decision', 'ACCOUNTING_POLICY_DECISIONS.md', /^### (D\d{2}) /gm, 12],
  ['acceptance', 'ACCOUNTING_ACCEPTANCE_CRITERIA.md', /^\| (AC\d{2}) \|/gm, 78],
  ['invariant', 'ACCOUNTING_ACCEPTANCE_CRITERIA.md', /^\| (I\d{2}) \|/gm, 12],
];
const ids = new Set();
const counts = {};
for (const [kind, name, pattern, count] of definitions) {
  const found = [...documents.get(name).matchAll(pattern)].map(m => m[1]);
  counts[kind] = found.length;
  check(found.length === count && new Set(found).size === count, kind + ': incomplete or duplicate definitions');
  found.forEach(id => ids.add(id));
}
let events = 0, lines = 0, localLinks = 0;
const exampleIds = new Set();
const eventKeys = new Set();
for (const s of examples.scenarios) {
  check(!exampleIds.has(s.id), s.id + ': duplicate scenario');
  exampleIds.add(s.id);
  const balances = new Map();
  for (const e of s.events) {
    events++;
    check(!eventKeys.has(e.key), e.key + ': duplicate event key');
    eventKeys.add(e.key);
    const totals = new Map();
    for (const l of e.lines) {
      lines++;
      check(Number.isSafeInteger(l.amount_minor) && l.amount_minor > 0, e.key + ': invalid minor units');
      check(['debit', 'credit'].includes(l.side), e.key + ': invalid side');
      check(/^[A-Z]{3}$/.test(l.currency), e.key + ': invalid currency');
      const n = l.amount_minor * (l.side === 'debit' ? 1 : -1);
      const key = l.currency + '/' + l.account;
      totals.set(l.currency, (totals.get(l.currency) || 0) + n);
      balances.set(key, (balances.get(key) || 0) + n);
    }
    for (const [currency, total] of totals) check(total === 0, e.key + ': ' + currency + ' out by ' + total);
  }
  const expected = new Map(Object.entries(s.expected_end_balances).flatMap(([currency, accounts]) =>
    Object.entries(accounts).map(([account, n]) => [currency + '/' + account, n])));
  for (const key of new Set([...balances.keys(), ...expected.keys()])) {
    check((balances.get(key) || 0) === (expected.get(key) || 0),
      s.id + ': ' + key + ' actual ' + (balances.get(key) || 0) + ', expected ' + (expected.get(key) || 0));
  }
}
for (const [name, text] of documents) {
  for (const match of text.matchAll(/\b(?:AC|F|T|D|I|C)\d{2}\b/g)) {
    check(ids.has(match[0]), name + ': undefined reference ' + match[0]);
  }
  for (const match of text.matchAll(/\bEX\d{2}[A-Z]?\b/g)) {
    check(exampleIds.has(match[0]), name + ': undefined example ' + match[0]);
  }
  for (const match of text.matchAll(/\]\(([^)]+)\)/g)) {
    const target = match[1];
    if (/^(https?:|#)/.test(target)) continue;
    localLinks++;
    const [path, anchor] = target.split('#');
    const absolute = resolve(base, path);
    check(existsSync(absolute), name + ': missing local link ' + target);
    if (anchor && existsSync(absolute) && path.endsWith('.md')) {
      const linked = readFileSync(absolute, 'utf8');
      const anchors = [...linked.matchAll(/^#{1,6} (.+)$/gm)].map(m =>
        m[1].trim().toLowerCase().replace(/[^\p{L}\p{N}_\-\s]/gu, '').replace(/\s/g, '-'));
      check(anchors.includes(anchor), name + ': missing anchor ' + target);
    }
  }
}
console.log(JSON.stringify({
  scope: 'Document references and illustrative posting arithmetic only; not application or external settlement tests.',
  definitions: counts,
  scenarios: examples.scenarios.length,
  events,
  posting_lines: lines,
  local_links_checked: localLinks,
  example_sha256: createHash('sha256').update(rawExamples).digest('hex'),
  errors,
}, null, 2));
if (errors.length) process.exitCode = 1;
