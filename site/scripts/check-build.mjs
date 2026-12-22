/**
 * Build gate for the generated site. Runs after `astro build` and fails on:
 * broken internal links, subresources from another origin, client-side
 * JavaScript, a missing `lang`/`alt`, and colour pairs below WCAG AA.
 */
import { readFileSync, readdirSync, existsSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { buildManifest, REPO_ROOT } from './docs.mjs';

const SITE_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const DIST = path.join(SITE_ROOT, 'dist');
const MANIFEST = buildManifest();
const SITE_HOST = new URL(MANIFEST.site.url).host;
const UNPUBLISHED = new Map(MANIFEST.unpublished.map((item) => [item.route, item.reason]));
// Pages whose body is rendered from Markdown: every section heading there must
// carry its own link, so the count is exact.
const MARKDOWN_ROUTES = new Set(MANIFEST.documents.map((document) => document.route.replace(/\/$/, '')));

const problems = [];
const notes = [];

function walk(directory, extension) {
  if (!existsSync(directory)) return [];
  return readdirSync(directory, { withFileTypes: true }).flatMap((item) => {
    const absolute = path.join(directory, item.name);
    if (item.isDirectory()) return walk(absolute, extension);
    return item.name.endsWith(extension) ? [absolute] : [];
  });
}

if (!existsSync(DIST) || !statSync(DIST).isDirectory()) {
  console.error('check-build: dist/ does not exist, run "astro build" first');
  process.exit(1);
}

const htmlFiles = walk(DIST, '.html');
const cssFiles = walk(DIST, '.css');
let linkCount = 0;
let imageCount = 0;
const redirects = [];

/**
 * A published template build is an application, not a page: its HTML is a shell
 * with an empty container, its `<h1>` is drawn by JavaScript after a session is
 * confirmed, and its assets are its own compiled bundle. It gets the checks that
 * make sense for what it is — noindex, an empty container, and a budget — instead
 * of the ones written for a document (see the template-build section below).
 */
const TEMPLATE_BUILD = /^\/templates\/[a-z][a-z0-9-]*\/?$/;

/* ------------------------------------------------------------- per page */

for (const file of htmlFiles) {
  const relative = `/${path.relative(DIST, file).replace(/index\.html$/, '').replace(/\\/g, '/')}`;
  const html = readFileSync(file, 'utf8');
  // A generated redirect stub is not a page: it carries no content of its own.
  const redirect = /<meta http-equiv="refresh" content="0;url=([^"]+)"/.exec(html);

  if (redirect) {
    redirects.push(relative);
    const target = path.join(DIST, redirect[1].replace(/^\//, ''), 'index.html');
    if (!existsSync(target)) problems.push(`${relative}: redirects to ${redirect[1]}, which was not built`);
    if (!/<link rel="canonical" href="https?:\/\//.test(html)) problems.push(`${relative}: redirect without canonical`);
  } else if (!TEMPLATE_BUILD.test(relative)) {
    const lang = /<html[^>]*\slang="([^"]*)"/.exec(html);
    if (!lang) problems.push(`${relative}: <html> has no lang attribute`);
    else if (lang[1] !== 'en') problems.push(`${relative}: lang="${lang[1]}" but the published locale is "en"`);

    const title = /<title>([^<]*)<\/title>/.exec(html);
    if (!title || title[1].trim() === '') problems.push(`${relative}: empty <title>`);

    const description = /<meta name="description" content="([^"]*)"/.exec(html);
    if (!description || description[1].trim() === '') problems.push(`${relative}: empty meta description`);

    const h1s = html.match(/<h1[\s>]/g) ?? [];
    if (h1s.length !== 1) problems.push(`${relative}: ${h1s.length} <h1> elements, expected exactly 1`);
  }

  // No script of its own: the site is static, and the only client script is the
  // documentation bundle (search, copy buttons, mobile panel). Anything else
  // shipped as JavaScript is a regression, not a feature.
  const scripts = html.match(/<script[^>]*>/g) ?? [];
  for (const tag of scripts) {
    const src = /\ssrc="([^"]+)"/.exec(tag);
    if (!src) {
      problems.push(`${relative}: inline <script> — the site ships no inline JavaScript`);
      continue;
    }
    if (
      !src[1].startsWith('/site/docs.js') &&
      !src[1].startsWith('/pagefind/') &&
      src[1] !== '/site/playground.js' &&
      !(TEMPLATE_BUILD.test(relative) && src[1].startsWith(`${relative.replace(/\/$/, '')}/assets/`))
    ) {
      problems.push(`${relative}: <script src="${src[1]}"> is not the documentation bundle nor the playground bundle`);
    }
  }

  if (relative.startsWith('/docs')) {
    if (!html.includes('src="/site/docs.js"')) {
      problems.push(`${relative}: documentation page without the search bundle`);
    }
    if (!html.includes('data-pagefind-meta="section')) {
      problems.push(`${relative}: documentation page without the section the search results need`);
    }
  }

  // A heading link whose slug drifted from the heading's id would scroll nowhere.
  for (const match of html.matchAll(/<a class="heading-anchor" href="#([^"]+)"/g)) {
    if (!html.includes(`id="${match[1]}"`)) {
      problems.push(`${relative}: heading link #${match[1]} points at no id on the page`);
    }
  }
  if (MARKDOWN_ROUTES.has(relative.replace(/\/$/, '') || '/')) {
    const anchored = (html.match(/class="heading-anchor"/g) ?? []).length;
    const headings = (html.match(/<h[23][\s>]/g) ?? []).length;
    if (anchored !== headings) {
      problems.push(`${relative}: ${headings} section heading(s) but ${anchored} of them have their own link`);
    }
  }

  for (const match of html.matchAll(/<img\b[^>]*>/g)) {
    imageCount += 1;
    const tag = match[0];
    const alt = /\salt="([^"]*)"/.exec(tag);
    // `alt=""` is how WCAG marks a decorative image (H67): the header glyph sits in
    // a link the wordmark already names, so announcing it again is the defect.
    // A missing attribute is still a problem: nobody decided anything there.
    if (!alt) problems.push(`${relative}: <img> without alt text: ${tag.slice(0, 80)}`);
  }

  for (const match of html.matchAll(/<(script|link|img|iframe|source|video|audio)\b[^>]*?(?:src|href)="(https?:\/\/[^"]+)"/g)) {
    const url = new URL(match[2]);
    if (url.host !== SITE_HOST) {
      problems.push(`${relative}: subresource from another origin (${url.host}): ${match[2]}`);
    }
  }

  for (const match of html.matchAll(/<a\b[^>]*\shref="([^"]+)"/g)) {
    const href = match[1];
    if (/^(https?:|mailto:|tel:|#)/.test(href)) continue;
    if (!href.startsWith('/')) {
      problems.push(`${relative}: relative link "${href}" — internal links are absolute so the check can resolve them`);
      continue;
    }
    linkCount += 1;
    const clean = href.split('#')[0].split('?')[0];
    if (clean === '' || clean === '/') {
      if (!existsSync(path.join(DIST, 'index.html'))) problems.push(`${relative}: broken link ${href}`);
      continue;
    }
    const withoutSlash = clean.replace(/\/$/, '');
    const candidates = [
      path.join(DIST, `${withoutSlash}.html`),
      path.join(DIST, withoutSlash, 'index.html'),
      path.join(DIST, withoutSlash),
    ];
    if (!candidates.some((candidate) => existsSync(candidate) && statSync(candidate).isFile())) {
      const unpublished = UNPUBLISHED.get(clean.replace(/\/$/, ''));
      problems.push(
        unpublished
          ? `${relative}: link ${href} is not published — ${unpublished}`
          : `${relative}: broken link ${href}`,
      );
    }
  }
}

/* --------------------------------------------------------------- assets */

const cssSources = [
  ...cssFiles.map((file) => ({ name: path.relative(DIST, file), text: readFileSync(file, 'utf8') })),
  ...htmlFiles.map((file) => ({
    name: `${path.relative(DIST, file)} (inline <style>)`,
    text: [...readFileSync(file, 'utf8').matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map((match) => match[1]).join('\n'),
  })),
];

for (const source of cssSources) {
  if (/@import\s+url\(\s*["']?https?:/i.test(source.text)) problems.push(`${source.name}: remote CSS @import`);
  if (/url\(\s*["']?https?:/i.test(source.text)) problems.push(`${source.name}: remote asset url()`);
  if (/@font-face/i.test(source.text)) problems.push(`${source.name}: @font-face — the site uses system fonts only`);
}

/* ------------------------------------------------- search payload (budget) */

const searchDirectory = path.join(DIST, 'pagefind');
let searchBytes = 0;
if (existsSync(searchDirectory)) {
  for (const file of walk(searchDirectory, '')) searchBytes += statSync(file).size;
}
const searchScript = path.join(DIST, 'site/docs.js');
const searchScriptBytes = existsSync(searchScript) ? statSync(searchScript).size : 0;
const size = (bytes) => `${(bytes / 1024).toFixed(1)} kB`;

if (MANIFEST.docs.length > 0 && searchBytes === 0) {
  problems.push('search: dist/pagefind does not exist — the documentation is published without its index');
} else if (searchBytes > 1024 * 1024) {
  problems.push(`search: the index is ${size(searchBytes)}, above the 1024 kB budget`);
}
if (searchScriptBytes === 0) {
  problems.push('search: dist/site/docs.js is missing — no copy button and no search on any documentation page');
} else if (searchScriptBytes > 16 * 1024) {
  problems.push(`search: site/docs.js is ${size(searchScriptBytes)}, above the 16 kB budget`);
} else {
  notes.push(`search payload: index ${size(searchBytes)}, script ${size(searchScriptBytes)} (fetched only when a reader types)`);
}

/* --------------------------------------------------- playground (own budget) */

// The playground is interactive by definition, so it ships script — but it is a
// second, explicit bundle with its own budget, loaded on /playground only. It
// must never be folded into the documentation bundle: a reader of /docs pays for
// nothing it does not use.
const playgroundScript = path.join(DIST, 'site/playground.js');
if (existsSync(playgroundScript)) {
  const bytes = statSync(playgroundScript).size;
  if (bytes > 24 * 1024) {
    problems.push(`playground: site/playground.js is ${size(bytes)}, above the 24 kB budget`);
  } else {
    notes.push(`playground payload: ${size(bytes)} (loaded on /playground only)`);
  }
}

/* ------------------------------------------------- template builds (budget) */

// A template build is a published application: a shell whose container is empty
// until a session is confirmed, noindexed, and compiled into chunks of its own.
// The page rules above are written for a document and would ask it for an <h1> in
// the HTML, which is exactly what this application cannot have. What it does have
// to prove is what makes it safe to publish: nothing in the container, no search
// engine welcome, and a payload that stays inside a budget.
const templateBuilds = [...new Set(
  htmlFiles
    .map((file) => `/${path.relative(DIST, file).replace(/index\.html$/, '').replace(/\\/g, '/')}`)
    .filter((relative) => TEMPLATE_BUILD.test(relative)),
)];

if (templateBuilds.length === 0) {
  problems.push('templates: no template build is published under /templates/<name>/');
}

for (const relative of templateBuilds) {
  const directory = path.join(DIST, relative);
  const html = readFileSync(path.join(directory, 'index.html'), 'utf8');

  const container = /<div id="app">([\s\S]*?)<\/div>/.exec(html);
  if (!container) problems.push(`${relative}: no #app container — a template build mounts there`);
  else if (container[1].trim() !== '') {
    problems.push(`${relative}: ${JSON.stringify(container[1].trim().slice(0, 40))} is inside #app: a cache would serve it`);
  }
  if (!/<meta name="robots" content="noindex/.test(html)) {
    problems.push(`${relative}: a signed-in surface is published without noindex`);
  }
  if (!/<html lang="en"/.test(html)) problems.push(`${relative}: <html> does not declare its language`);

  const bytes = walk(directory, '').reduce((sum, file) => sum + statSync(file).size, 0);
  if (bytes > 512 * 1024) {
    problems.push(`${relative}: ${size(bytes)} of assets, above the 512 kB budget`);
  } else {
    notes.push(`${relative}: template build, ${size(bytes)} of assets, container empty and noindexed`);
  }
}

/* --------------------------------------------------------- design tokens */

function luminance(hex) {
  const clean = hex.replace('#', '');
  const channels = [0, 2, 4].map((offset) => parseInt(clean.slice(offset, offset + 2), 16) / 255);
  const [r, g, b] = channels.map((value) => (value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(foreground, background) {
  const [light, dark] = [luminance(foreground), luminance(background)].sort((a, b) => b - a);
  return (light + 0.05) / (dark + 0.05);
}

const tokens = readFileSync(path.join(SITE_ROOT, 'src/styles/tokens.css'), 'utf8');
const token = (name) => {
  const match = new RegExp(`${name}:\\s*(#[0-9a-fA-F]{6})`).exec(tokens);
  return match ? match[1] : null;
};

const pairs = [
  ['--color-ink', '--color-paper', 4.5],
  ['--color-ink', '--color-paper-sunken', 4.5],
  ['--color-ink-soft', '--color-paper', 4.5],
  ['--color-ink-soft', '--color-paper-sunken', 4.5],
  ['--color-accent', '--color-paper', 4.5],
  ['--color-accent-strong', '--color-paper', 4.5],
  ['--color-paper', '--color-accent', 4.5],
  ['--color-accent-strong', '--color-paper-sunken', 4.5],
  ['--color-code-ink', '--color-code-surface', 4.5],
  // Table rules carry the structure of the data, so they need 1.4.11's 3:1.
  // --color-line is a decorative separator and is deliberately not tested here;
  // the focus ring uses --color-accent, which is.
  ['--color-line-strong', '--color-paper', 3],
  ['--color-accent', '--color-paper-sunken', 3],
];

let contrastCount = 0;
for (const [foreground, background, minimum] of pairs) {
  const fg = token(foreground);
  const bg = token(background);
  if (!fg || !bg) {
    problems.push(`contrast: token ${fg ? background : foreground} is not defined as a hex colour`);
    continue;
  }
  contrastCount += 1;
  const ratio = contrast(fg, bg);
  if (ratio < minimum) {
    problems.push(`contrast: ${foreground} on ${background} is ${ratio.toFixed(2)}:1, below ${minimum}:1`);
  } else {
    notes.push(`contrast ok: ${foreground} on ${background} = ${ratio.toFixed(2)}:1 (min ${minimum})`);
  }
}

/* ---------------------------------------------------------------- diagrams */

// A diagram may only draw with the site's own colours, so every ink-on-paper
// pair it uses is one of the pairs measured above. Type has a floor too: the
// plate is 420 units wide and a phone shows it smaller, so a label below 14 is
// already under 11 px on the screen the reader holds.
const DIAGRAM_DIR = path.join(SITE_ROOT, 'public/diagrams');
const DIAGRAM_TOKENS = [
  '--color-paper',
  '--color-paper-sunken',
  '--color-ink',
  '--color-ink-soft',
  '--color-line',
  '--color-line-strong',
  '--color-accent',
];
const diagramPalette = new Map();
for (const name of DIAGRAM_TOKENS) {
  const value = token(name);
  if (!value) problems.push(`diagram: token ${name} is not a hex colour, so a drawing cannot reuse it`);
  else diagramPalette.set(value.toLowerCase(), name);
}
const diagramFiles = existsSync(DIAGRAM_DIR)
  ? readdirSync(DIAGRAM_DIR).filter((name) => name.endsWith('.svg')).sort()
  : [];
const pageSources = htmlFiles.map((file) => readFileSync(file, 'utf8')).join('\n');
for (const file of diagramFiles) {
  const source = readFileSync(path.join(DIAGRAM_DIR, file), 'utf8');
  const title = /<title id="([^"]+)"/.exec(source);
  if (!title) problems.push(`diagram ${file}: no <title> with an id, so nothing names it`);
  else if (!pageSources.includes(`id="${title[1]}"`)) {
    problems.push(`diagram ${file}: not inlined in any built page — a drawing nobody sees is not documentation`);
  }
  if (!/<desc[^>]*>[^<]/.test(source)) problems.push(`diagram ${file}: no <desc>, so what it shows is unsaid`);
  const colours = new Set([...source.matchAll(/(?:fill|stroke)="(#[0-9a-fA-F]{6})"/g)].map((match) => match[1].toLowerCase()));
  for (const colour of colours) {
    if (!diagramPalette.has(colour)) {
      problems.push(`diagram ${file}: ${colour} is not a design token — the drawing would escape the palette`);
    }
  }
  const sizes = [...source.matchAll(/font-size="([0-9.]+)"/g)].map((match) => Number(match[1]));
  for (const size of sizes) {
    if (size < 11) problems.push(`diagram ${file}: type at ${size} px is below the 11 px floor`);
  }
  if (colours.size > 0 && sizes.length > 0) {
    notes.push(
      `diagram ${file}: ${colours.size} token colours, type from ${Math.min(...sizes)} px, ` +
        `title "${title ? title[1] : '?'}"`,
    );
  }
}

/* --------------------------------------------------------------- report */

const expectedRoutes = MANIFEST.routes;
for (const route of expectedRoutes) {
  const target = route === '/'
    ? path.join(DIST, 'index.html')
    : path.join(DIST, route.replace(/^\//, ''), 'index.html');
  if (!existsSync(target)) problems.push(`manifest lists ${route} but ${path.relative(DIST, target)} was not built`);
}

/* --------------------------------------------------------------- sitemap */

const sitemapFile = path.join(DIST, 'sitemap.xml');
if (!existsSync(sitemapFile)) {
  problems.push('sitemap.xml was not built');
} else {
  const sitemap = readFileSync(sitemapFile, 'utf8');
  const listed = [...sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)].map((match) => new URL(match[1]).pathname.replace(/\/$/, '') || '/');
  const published = new Set(MANIFEST.routes.map((route) => route.replace(/\/$/, '') || '/'));
  for (const entry of listed) {
    if (!published.has(entry)) problems.push(`sitemap.xml lists ${entry}, which the build did not publish`);
  }
  for (const route of published) {
    if (!listed.includes(route)) problems.push(`sitemap.xml does not list ${route}`);
  }
  for (const match of sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)) {
    if (new URL(match[1]).origin !== new URL(MANIFEST.site.url).origin) {
      problems.push(`sitemap.xml points at another origin: ${match[1]}`);
    }
  }
  notes.push(`sitemap: ${listed.length} URLs on ${new URL(MANIFEST.site.url).origin}`);
}

for (const note of notes) console.log(`  ${note}`);
console.log(
  `check-build: ${htmlFiles.length} pages (${redirects.length} redirect${redirects.length === 1 ? '' : 's'}), ${linkCount} internal links, ${imageCount} images, ${contrastCount} contrast pairs`,
);

if (problems.length > 0) {
  console.error(`\ncheck-build: ${problems.length} problem(s):`);
  for (const problem of problems) console.error(`  ${problem}`);
  process.exit(1);
}

console.log('check-build: ok');
