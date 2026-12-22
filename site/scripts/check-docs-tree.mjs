// Runs the site's own frontmatter parser and heading rules over the new docs tree.
// Usage: node site/scripts/../..: from the repo root, `node <this file>`
import { readFileSync, readdirSync, existsSync } from 'node:fs';
import path from 'node:path';
import { parseFrontmatter, stripFencedBlocks } from './docs.mjs';

const DOCS = path.resolve('site/src/content/docs');
let checked = 0;
let failures = 0;

for (const dir of ['guides', 'use-cases']) {
  const abs = path.join(DOCS, dir);
  if (!existsSync(abs)) continue;
  for (const name of readdirSync(abs).filter((n) => n.endsWith('.md')).sort()) {
    const file = path.join(abs, name);
    const text = readFileSync(file, 'utf8');
    const { data, body } = parseFrontmatter(text);
    const problems = [];
    for (const key of ['title', 'description', 'lang', 'nav_label', 'order', 'group']) {
      if (!data[key]) problems.push(`missing ${key}`);
    }
    if (data.lang !== 'en') problems.push(`lang=${data.lang}`);
    if (!/^\d+$/.test(String(data.order))) problems.push(`order not an integer: ${data.order}`);
    if (data.description && data.description.length > 160) problems.push(`description ${data.description.length}`);
    const headings = (stripFencedBlocks(body).match(/^#\s+\S/gm) ?? []).length;
    if (headings !== 1) problems.push(`${headings} level-one headings`);
    checked += 1;
    if (problems.length) {
      failures += 1;
      console.log(`${dir}/${name}: ${problems.join('; ')}`);
    } else {
      console.log(`${dir}/${name}: ok  [${data.group} #${data.order}] ${data.nav_label} — ${data.description.length} chars`);
    }
  }
}

console.log(`\nchecked ${checked}, failed ${failures}`);
if (failures) process.exitCode = 1;
