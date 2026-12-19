/**
 * Every text on the NDI screens must exist in Sinhala and Tamil (UI/UX §13). Run: node scripts/check-ndi-i18n.mjs
 * Reports texts missing from a dictionary, translations whose {placeholders} differ, entries no screen uses any more,
 * and English written straight into a screen instead of through t(). Exits 1 when it finds any.
 * --list prints the texts still to translate, one JSON string per line.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../src/ndi');
const files = fs.readdirSync(root, { recursive: true }).map(f => path.join(root, String(f))).filter(f => /\.tsx?$/.test(f) && !/i18n[\\/]/.test(f));
const keys = new Map();
const raw = [];
// Shown as they are in every language.
const SAME = new Set(['CEYSTEM', 'CEYCODE', 'English', 'SHA-256', 'PDF', 'Excel', 'CSV', 'AI']);
// Attributes people read or hear.
const SPOKEN = new Set(['label', 'title', 'aria-label', 'placeholder', 'helperText', 'note', 'alt', 'save', 'empty']);
const english = s => /[A-Za-z]{2,}/.test(s) && !SAME.has(s.trim());

for (const file of files) {
  const source = ts.createSourceFile(file, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true, file.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
  const at = node => `${path.relative(root, file)}:${source.getLineAndCharacterOfPosition(node.getStart()).line + 1}`;
  const add = node => {
    if (ts.isStringLiteralLike(node)) keys.set(node.text, at(node));
    else if (ts.isConditionalExpression(node)) { add(node.whenTrue); add(node.whenFalse); }
  };
  const visit = node => {
    if (ts.isCallExpression(node) && ts.isIdentifier(node.expression)) {
      if (node.expression.text === 't' && node.arguments[0]) add(node.arguments[0]);
      if (node.expression.text === 'texts' && node.arguments[0] && ts.isObjectLiteralExpression(node.arguments[0])) node.arguments[0].properties.forEach(p => ts.isPropertyAssignment(p) && add(p.initializer));
    }
    // The navigation list holds its English labels and translates them when it renders.
    if (ts.isVariableDeclaration(node) && node.name.getText() === 'NAV') node.initializer.elements.forEach(e => e.properties.forEach(p => p.name?.getText() === 'label' && add(p.initializer)));
    if (ts.isJsxText(node) && english(node.text)) raw.push(`${at(node)} ${node.text.trim().slice(0, 80)}`);
    if (ts.isJsxAttribute(node) && node.initializer && ts.isStringLiteral(node.initializer) && SPOKEN.has(node.name.getText()) && english(node.initializer.text)) raw.push(`${at(node)} ${node.name.getText()}="${node.initializer.text}"`);
    ts.forEachChild(node, visit);
  };
  visit(source);
}

const load = lang => {
  const out = {};
  const source = ts.createSourceFile(lang, fs.readFileSync(path.join(root, 'i18n', `${lang}.ts`), 'utf8'), ts.ScriptTarget.Latest, true);
  const visit = node => { if (ts.isPropertyAssignment(node) && ts.isStringLiteralLike(node.initializer)) out[node.name.text] = node.initializer.text; ts.forEachChild(node, visit); };
  visit(source);
  return out;
};
const holes = s => [...new Set(s.match(/\{\w+\}/g) ?? [])].sort().join();

const dicts = { si: load('si'), ta: load('ta') };
if (process.argv.includes('--list')) {
  [...keys.keys()].filter(k => !dicts.si[k] || !dicts.ta[k]).sort().forEach(k => console.log(JSON.stringify(k)));
  process.exit(0);
}
const problems = raw.map(r => `not translated: ${r}`);
for (const [lang, dict] of Object.entries(dicts)) {
  for (const [key, place] of keys) {
    if (!dict[key]?.trim()) problems.push(`${lang} missing: "${key}" (${place})`);
    else if (holes(key) !== holes(dict[key])) problems.push(`${lang} placeholders differ: "${key}"`);
  }
  for (const key of Object.keys(dict)) if (!keys.has(key)) problems.push(`${lang} unused: "${key}"`);
}
problems.forEach(p => console.log(p));
console.log(`${keys.size} texts, ${problems.length} problems`);
process.exit(problems.length ? 1 : 0);
