/**
 * Build-time pipeline for the site.
 *
 * The site never copies technical content: it renders the repository's own
 * markdown at build time. This module discovers those documents, validates
 * that every document a page links to actually exists, and exposes the result
 * both to Astro (as a content-collection loader) and to the build gate
 * (`node scripts/docs.mjs`).
 */
import { readFileSync, writeFileSync, mkdirSync, existsSync, readdirSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SITE, LOCALES, REQUIRED_ROUTES, FOOTER_ROUTES, SNIPPETS, DOC_DIRS } from '../src/config/site.mjs';
import { prepareMarkdown, expandCodeTabs, expandHeadingAnchors } from './markdown.mjs';
import { DESIGN_TOKENS_DIR, designTokensData, expandDesignTokenDirectives } from './design-tokens-tables.mjs';

const SITE_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const REPO_ROOT = path.resolve(SITE_ROOT, '..');
const COPY_DIR = 'src/content/pages';

/**
 * Sources the versioned URL renders. A release URL may only ever carry their
 * committed content, so their working-tree state is part of the version guard.
 */
const VERSIONED_SOURCES = ['system/docs', 'system/skills'];

/**
 * The documentation is read by intention, in this order: the sidebar, the index
 * and the previous/next links are all derived from one reading list, so a page
 * that is added to the manifest cannot be missing from any of the three. The
 * labels for these ids live in `src/i18n/` (UI copy, not build data).
 */
export const DOC_SECTIONS = ['start', 'tutorials', 'guides', 'use-cases', 'reference', 'upgrading'];

/**
 * The quickstart on the documentation index. The commands are never written
 * here: each step names the section of the setup document it is taken from, and
 * a missing section fails the build instead of shipping a stale command.
 */
export const QUICKSTART = [
  {
    id: 'install',
    title: 'Install the package',
    source: 'system/docs/setup.md',
    section: '## 1. Install the package',
    tabs: [
      { label: 'Already required — check first', block: 0 },
      { label: 'Otherwise install it', block: 1 },
    ],
  },
  {
    id: 'scaffold',
    title: 'Scaffold the project',
    source: 'system/docs/setup.md',
    section: '## 2. Scaffold your project',
    tabs: [{ label: 'Copy the scaffold once', block: 0 }],
  },
  {
    id: 'start',
    title: 'Build the images and bring up the stack',
    source: 'system/docs/setup.md',
    section: '## 8. Build the images and bring up the stack',
    tabs: [{ label: 'Through the wrapper, never `docker compose`', block: 0 }],
  },
  {
    id: 'migrate',
    title: 'Run migrations',
    source: 'system/docs/setup.md',
    section: '## 9. Run migrations',
    tabs: [{ label: 'The schema is created by the package', block: 0 }],
  },
];


/* ------------------------------------------------------------------ helpers */

/** Parses the flat YAML subset used by this repository (scalars and block scalars). */
export function parseFrontmatter(text) {
  const opening = /^---\r?\n/.exec(text);
  if (!opening) return { data: {}, body: text };
  const end = text.indexOf('\n---', opening[0].length);
  if (end === -1) return { data: {}, body: text };
  const raw = text.slice(opening[0].length, end);
  const bodyStart = text.indexOf('\n', end + 4);
  const body = bodyStart === -1 ? '' : text.slice(bodyStart + 1);
  const data = {};
  const lines = raw.split('\n');
  for (let i = 0; i < lines.length; i += 1) {
    const match = /^([A-Za-z0-9_-]+):\s*(.*)$/.exec(lines[i]);
    if (!match) continue;
    const [, key, rawValue] = match;
    if (rawValue === '>' || rawValue === '|' || rawValue === '>-' || rawValue === '|-') {
      const collected = [];
      while (i + 1 < lines.length && (/^\s+\S/.test(lines[i + 1]) || lines[i + 1].trim() === '')) {
        i += 1;
        collected.push(lines[i].trim());
      }
      data[key] = rawValue.startsWith('>')
        ? collected.join(' ').replace(/\s+/g, ' ').trim()
        : collected.join('\n').trim();
    } else {
      data[key] = rawValue.replace(/^["'](.*)["']$/, '$1').trim();
      // A list of flat objects (`tutorials:` in the copy) starts on the next line.
      if (data[key] === '' && i + 1 < lines.length && /^\s*-\s+\w+:/.test(lines[i + 1])) {
        const items = [];
        let current = null;
        while (i + 1 < lines.length && /^\s*-\s+\w+:/.test(lines[i + 1])) {
          i += 1;
          const itemMatch = /^\s*-\s+(\w+):\s*(.*)$/.exec(lines[i]);
          current = { [itemMatch[1]]: itemMatch[2].replace(/^["'](.*)["']$/, '$1').trim() };
          items.push(current);
          while (i + 1 < lines.length && /^\s{2,}\w+:/.test(lines[i + 1]) && !/^\s*-\s/.test(lines[i + 1])) {
            i += 1;
            const fieldMatch = /^\s+(\w+):\s*(.*)$/.exec(lines[i]);
            current[fieldMatch[1]] = fieldMatch[2].replace(/^["'](.*)["']$/, '$1').trim();
          }
        }
        data[key] = items;
      }
    }
  }
  return { data, body };
}

/** First level-one heading of a markdown body, without the leading `# `. */
export function firstHeading(body) {
  const match = /^#\s+(.+)$/m.exec(body);
  return match ? match[1].trim() : null;
}

/** Markdown with fenced code removed, so `#` inside a shell block is not a heading. */
export function stripFencedBlocks(body) {
  return body.replace(/^```[\s\S]*?^```\s*$/gm, '');
}

/** Body of a level-two markdown section, without the heading line itself. */
export function markdownSection(body, heading) {
  const lines = body.split('\n');
  const start = lines.findIndex((line) => line.trim() === heading);
  if (start === -1) return null;
  const rest = lines.slice(start + 1);
  const end = rest.findIndex((line) => /^##\s+/.test(line));
  return (end === -1 ? rest : rest.slice(0, end)).join('\n').trim();
}

/** Fenced code blocks of a markdown body, with their language. */
export function fencedBlocks(body) {
  const blocks = [];
  const pattern = /^```([A-Za-z0-9+-]*)\n([\s\S]*?)\n```\s*$/gm;
  let match = pattern.exec(body);
  while (match) {
    blocks.push({ lang: match[1] || 'text', code: match[2] });
    match = pattern.exec(body);
  }
  return blocks;
}

/** First paragraph of a markdown body, trimmed to a meta-description length. */
export function summarize(markdown, limit = 155) {
  const text = markdown
    .replace(/^---[\s\S]*?---\s*/, '')
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/^#{1,6}\s+.*$/gm, ' ')
    .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
    .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/[*_`>]/g, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  if (text.length <= limit) return text;
  const cut = text.slice(0, limit);
  const lastSpace = cut.lastIndexOf(' ');
  return `${cut.slice(0, lastSpace > 60 ? lastSpace : limit).replace(/[,;:.\-–—]$/, '')}…`;
}

function repoPath(relativePath) {
  return path.join(REPO_ROOT, relativePath);
}

function readRepoFile(relativePath) {
  const absolute = repoPath(relativePath);
  if (!existsSync(absolute)) return null;
  return { absolute, text: readFileSync(absolute, 'utf8') };
}

function listFiles(relativeDir, filter) {
  const absolute = repoPath(relativeDir);
  if (!existsSync(absolute) || !statSync(absolute).isDirectory()) return [];
  return readdirSync(absolute)
    .filter(filter)
    .sort()
    .map((name) => path.posix.join(relativeDir, name));
}

function collapse(text) {
  return text.replace(/\s+/g, ' ').trim();
}

function git(args) {
  try {
    return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
  } catch {
    return null;
  }
}

/* ------------------------------------------------------------------ version */

/**
 * The route root `/docs/v{tag}/` is a released tag, never a guess:
 * `SITE_DOC_VERSION` wins (that is what deployment sets), otherwise HEAD must
 * sit exactly on a tag. A tag that is not the commit at HEAD fails the build:
 * a release URL may only ever carry the content of its own tag.
 */
export function resolveVersion() {
  const requested = (process.env.SITE_DOC_VERSION || '').trim().replace(/^v/, '');
  let tag = requested || null;
  let origin = requested ? 'SITE_DOC_VERSION' : null;
  if (!tag) {
    const exact = git(['describe', '--tags', '--exact-match', 'HEAD']);
    if (exact) {
      tag = exact.replace(/^v/, '');
      origin = 'git tag at HEAD';
    }
  }
  if (!tag) {
    return {
      version: null,
      error: null,
      notice: 'no release tag at HEAD and SITE_DOC_VERSION is unset: the versioned /docs/v{tag}/ tree and the Docs menu entry are not published',
    };
  }
  if (!/^\d+\.\d+\.\d+$/.test(tag)) {
    return {
      version: null,
      error: `SITE_DOC_VERSION "${tag}" is not a release tag: expected x.y.z (for example 2.4.3)`,
      notice: null,
    };
  }
  const tagged =
    git(['rev-parse', '--verify', '--quiet', `refs/tags/v${tag}^{commit}`]) ||
    git(['rev-parse', '--verify', '--quiet', `refs/tags/${tag}^{commit}`]);
  if (!tagged) {
    return {
      version: null,
      error: `release tag ${tag} does not exist in this repository: /docs/v${tag}/ would publish content no tag backs`,
      notice: null,
    };
  }
  const head = git(['rev-parse', 'HEAD']);
  if (head !== tagged) {
    return {
      version: null,
      error: `HEAD is ${String(head).slice(0, 7)}, not release tag ${tag} (${tagged.slice(0, 7)}): /docs/v${tag}/ is immutable and is not published from a working tree that differs from its tag`,
      notice: null,
    };
  }
  const dirty = git(['status', '--porcelain', '--untracked-files=all', '--', ...VERSIONED_SOURCES]);
  if (dirty === null) {
    return {
      version: null,
      error: `cannot read the working-tree state of ${VERSIONED_SOURCES.join(', ')}: /docs/v${tag}/ is published only from the content of its own tag`,
      notice: null,
    };
  }
  if (dirty) {
    const lines = dirty.split('\n').map((line) => line.trim()).filter(Boolean);
    const shown = lines.slice(0, 5).join('; ');
    const rest = lines.length > 5 ? ` (+${lines.length - 5} more)` : '';
    return {
      version: null,
      error: `${VERSIONED_SOURCES.join(' and ')} carry changes that are not in release tag ${tag}: ${shown}${rest}: /docs/v${tag}/ is immutable and is not published from a working tree that differs from its tag`,
      notice: null,
    };
  }
  return {
    version: { tag, label: `v${tag}`, origin },
    error: null,
    notice: null,
  };
}

/* ----------------------------------------------------------------- manifest */

/**
 * A document heading read as a navigation label: "Manager Auth (Ion Auth stack)"
 * reads "Auth" in a sidebar, and the parenthetical stays in the page title.
 */
function humanLabel(title, fallback) {
  const base = String(title || fallback)
    .replace(/\s*\([^)]*\)\s*$/, '')
    .replace(/^Manager\s+/i, '')
    .trim();
  return base || String(fallback);
}

/**
 * Pages written for the site itself: the support matrix, the task guides and the
 * use cases. They are not part of a release, so they are published whatever the
 * version guard says about `system/`. A file's own `title` is required: a page
 * with no heading cannot be listed anywhere.
 *
 * `group` in the frontmatter decides the section; the directory is the fallback,
 * so a guide dropped in `guides/` lands under "Guides by task" with no other
 * edit. `order` is the reader's sequence inside its group, not the alphabet.
 */
function siteDocuments(errors) {
  const root = repoPath(DOC_DIRS.siteDocs);
  const results = [];
  if (!existsSync(root)) return results;

  const groupOf = (prefix, data) => {
    if (data.group) return String(data.group).trim();
    if (prefix === 'guides/') return 'guides';
    if (prefix === 'use-cases/') return 'use-cases';
    return 'reference';
  };

  const walk = (directory, prefix) => {
    const entries = readdirSync(directory, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name));
    for (const item of entries) {
      const absolute = path.join(directory, item.name);
      if (item.isDirectory()) {
        walk(absolute, `${prefix}${item.name}/`);
        continue;
      }
      if (!item.name.endsWith('.md') || item.name === 'README.md') continue;
      const relative = path.posix.join(DOC_DIRS.siteDocs, prefix, item.name);
      const { data, body } = parseFrontmatter(readFileSync(absolute, 'utf8'));
      const name = item.name.replace(/\.md$/, '');
      const title = data.title || firstHeading(body);
      if (!title) {
        errors.push(`content: ${relative} has no title in its frontmatter or in its first heading`);
        continue;
      }
      results.push({
        id: `/docs/${prefix}${name}`,
        route: `/docs/${prefix}${name}`,
        kind: 'doc',
        nav: groupOf(prefix, data),
        label: data.nav_label || humanLabel(title, name),
        title,
        summary: data.description || summarize(body),
        source: relative,
        order: data.order ? Number(data.order) : null,
      });
    }
  };

  walk(root, '');
  return results;
}

/** Commands of the quickstart, taken verbatim from the setup document. */
function quickstartSteps(errors) {
  const steps = [];
  for (const step of QUICKSTART) {
    const file = readRepoFile(step.source);
    if (!file) {
      errors.push(`missing source: ${step.source} is required for the quickstart step "${step.id}"`);
      continue;
    }
    const section = markdownSection(file.text, step.section);
    if (section === null) {
      errors.push(`missing source: ${step.source} has no section "${step.section}" (quickstart step "${step.id}")`);
      continue;
    }
    const blocks = fencedBlocks(section).filter((block) => ['bash', 'sh', 'shell', 'console'].includes(block.lang));
    const tabs = [];
    for (const tab of step.tabs) {
      const block = blocks[tab.block];
      if (!block) {
        errors.push(
          `missing source: ${step.source} "${step.section}" has ${blocks.length} shell block(s), the quickstart step "${step.id}" needs #${tab.block + 1}`,
        );
        continue;
      }
      tabs.push({ label: tab.label, code: block.code, lang: block.lang });
    }
    if (tabs.length > 0) steps.push({ id: step.id, title: step.title, tabs });
  }
  return steps;
}

let cached = null;

/** Everything the site may publish, and everything it must refuse to publish. */
export function buildManifest() {
  if (cached) return cached;

  const errors = [];
  const notices = [];
  const documents = [];
  const publishedLocales = new Set(LOCALES.filter((locale) => locale.published).map((locale) => locale.code));

  const { version, error, notice } = resolveVersion();
  if (error) errors.push(error);
  if (notice) notices.push(notice);

  // ---------------------------------------------------------- editorial copy
  const copyFiles = existsSync(path.join(SITE_ROOT, COPY_DIR))
    ? readdirSync(path.join(SITE_ROOT, COPY_DIR))
        .filter((name) => name.endsWith('.md') && name !== 'README.md')
        .sort()
    : [];
  const pages = [];
  const orders = new Map();
  for (const file of copyFiles) {
    const relative = `${COPY_DIR}/${file}`;
    const text = readFileSync(path.join(SITE_ROOT, relative), 'utf8');
    const { data, body } = parseFrontmatter(text);
    const key = path.basename(file, '.md');
    const lang = data.lang || SITE.defaultLocale;
    if (!publishedLocales.has(lang)) {
      notices.push(`skipped ${relative}: lang "${lang}" is not published`);
      continue;
    }
    const route = data.slug ? `/${data.slug.replace(/^\/+|\/+$/g, '')}` : key === 'home' ? '/' : `/${key}`;

    for (const field of ['title', 'description', 'lang', 'order']) {
      if (!data[field]) errors.push(`copy: site/${relative} has no "${field}" in its frontmatter`);
    }
    if (data.description && data.description.length > 160) {
      errors.push(`copy: site/${relative} description is ${data.description.length} characters, the limit is 160`);
    }
    const headings = (stripFencedBlocks(body).match(/^#\s+\S/gm) ?? []).length;
    if (headings !== 1) {
      errors.push(`copy: site/${relative} has ${headings} level-one headings, exactly one is required`);
    }
    if (data.order) {
      const order = Number(data.order);
      if (orders.has(order)) {
        errors.push(`copy: site/${relative} repeats order ${order} (already used by ${orders.get(order)})`);
      } else {
        orders.set(order, relative);
      }
    }
    const gates = [...text.matchAll(/<!--\s*gate\(([^)]+)\):?([\s\S]*?)-->/g)].map((match) => ({
      card: match[1].trim(),
      text: collapse(match[2]),
    }));

    pages.push({
      key,
      file: relative,
      route,
      lang,
      title: data.title ?? key,
      description: data.description ?? '',
      navLabel: data.nav_label ?? data.title ?? key,
      order: data.order ? Number(data.order) : 999,
      gates,
      body,
    });
  }

  const routes = new Set(['/']);
  for (const page of pages) {
    if (page.gates.length > 0) {
      notices.push(`publication gate on ${page.route}: ${page.gates.map((gate) => gate.card).join(', ')}`);
    }
  }

  // ------------------------------------------------------------- /license
  const licenseFile = readRepoFile(DOC_DIRS.license);
  if (!licenseFile) {
    errors.push(
      `missing source: ${DOC_DIRS.license} does not exist at the repository root: /license is not published without it`,
    );
  } else {
    const licensePage = pages.find((page) => page.route === '/license');
    const quoted = licensePage ? fencedBlocks(licensePage.body).find((block) => /^MIT License$/m.test(block.code)) : null;
    if (licensePage && quoted) {
      if (collapseBlock(quoted.code) !== collapseBlock(licenseFile.text)) {
        errors.push(
          `copy: site/${licensePage.file} quotes licence text that differs from ${DOC_DIRS.license}; the page must show the repository's own text`,
        );
      } else {
        notices.push(`licence text in site/${licensePage.file} matches ${DOC_DIRS.license}`);
      }
    }
  }

  // --------------------------------------------------- /modules/contract
  const contractFile = readRepoFile(DOC_DIRS.contract);
  if (!contractFile) {
    notices.push(`missing optional source: ${DOC_DIRS.contract}: /modules/contract is not published (card t_17cb4e00)`);
  }

  // ------------------------------------------------- versioned documentation
  let versionedRoot = null;
  if (version) {
    versionedRoot = `/docs/${version.label}`;

    const setupFile = readRepoFile(DOC_DIRS.setup);
    if (!setupFile) {
      errors.push(`missing source: ${DOC_DIRS.setup} is required for ${versionedRoot}/setup`);
    } else {
      const { body } = parseFrontmatter(setupFile.text);
      documents.push({
        id: `${versionedRoot}/setup`,
        route: `${versionedRoot}/setup`,
        kind: 'doc',
        nav: 'setup',
        label: 'Setup',
        title: firstHeading(body) || 'Setup',
        source: DOC_DIRS.setup,
      });
    }

    const upgrades = [];
    for (const file of listFiles(DOC_DIRS.upgrading, (name) => name.endsWith('.md'))) {
      const name = path.posix.basename(file, '.md');
      if (!/^\d+\.\d+\.\d+$/.test(name)) {
        notices.push(`skipped ${file}: not a release note (expected x.y.z.md)`);
        continue;
      }
      const { body } = parseFrontmatter(readRepoFile(file).text);
      upgrades.push({
        id: `${versionedRoot}/upgrading/${name}`,
        route: `${versionedRoot}/upgrading/${name}`,
        kind: 'doc',
        nav: 'upgrading',
        label: name,
        title: firstHeading(body) || `Upgrading to ${name}`,
        source: file,
        version: name,
      });
    }
    upgrades.sort((a, b) => b.version.localeCompare(a.version, undefined, { numeric: true }));
    if (upgrades.length > 0) {
      documents.push({
        id: `${versionedRoot}/upgrading`,
        route: `${versionedRoot}/upgrading`,
        kind: 'index',
        nav: 'upgrading',
        label: 'Upgrade notes',
        title: 'Upgrade notes',
        body: [
          '# Upgrade notes',
          '',
          `Behaviour changes between releases, rendered from \`${DOC_DIRS.upgrading}/\`.`,
          '',
          ...upgrades.map((item) => `- [${item.title}](${item.route})`),
          '',
        ].join('\n'),
      });
      documents.push(...upgrades);
    } else {
      notices.push(`no release notes under ${DOC_DIRS.upgrading}/: ${versionedRoot}/upgrading is not published`);
    }

    const skills = [];
    const skillsRoot = repoPath(DOC_DIRS.skills);
    if (existsSync(skillsRoot)) {
      const directories = readdirSync(skillsRoot, { withFileTypes: true })
        .filter((item) => item.isDirectory())
        .sort((a, b) => a.name.localeCompare(b.name));
      for (const entry of directories) {
        const relative = path.posix.join(DOC_DIRS.skills, entry.name, 'SKILL.md');
        const file = readRepoFile(relative);
        if (!file) continue;
        const { data, body } = parseFrontmatter(file.text);
        const summary = data.description ? `${data.description.split(/(?<=\.)\s/)[0].replace(/\.$/, '')}.` : null;
        const title = firstHeading(body) || data.name || entry.name;
        skills.push({
          id: `${versionedRoot}/skills/${entry.name}`,
          route: `${versionedRoot}/skills/${entry.name}`,
          kind: 'doc',
          nav: 'skills',
          // Read by a person, not by an agent: "Auth", not "mgr-auth".
          label: humanLabel(title, entry.name),
          title,
          source: relative,
          summary,
        });
      }
    }
    if (skills.length > 0) {
      documents.push({
        id: `${versionedRoot}/skills`,
        route: `${versionedRoot}/skills`,
        kind: 'index',
        nav: 'skills',
        label: 'Skills',
        title: 'Skills',
        body: [
          '# Skills',
          '',
          `Conventions shipped inside the package (\`${DOC_DIRS.skills}/\`), published as written.`,
          '',
          ...skills.map((item) => `- [${item.label}](${item.route}) — ${item.summary ?? item.title}`),
          '',
        ].join('\n'),
      });
      documents.push(...skills);
    } else {
      notices.push(`no skills under ${DOC_DIRS.skills}/: ${versionedRoot}/skills is not published`);
    }

    const sections = [];
    if (documents.some((item) => item.nav === 'setup')) sections.push(`- [Setup](${versionedRoot}/setup) — install the package and scaffold a project`);
    if (documents.some((item) => item.nav === 'upgrading' && item.kind === 'index')) sections.push(`- [Upgrade notes](${versionedRoot}/upgrading) — behaviour changes between releases`);
    if (documents.some((item) => item.nav === 'skills' && item.kind === 'index')) sections.push(`- [Skills](${versionedRoot}/skills) — conventions shipped with the package`);
    documents.unshift({
      id: versionedRoot,
      route: versionedRoot,
      kind: 'index',
      nav: null,
      label: version.label,
      title: `Documentation ${version.label}`,
      body: [
        `# Documentation ${version.label}`,
        '',
        `Rendered from the repository at release \`${version.tag}\`.`,
        '',
        ...sections,
        '',
      ].join('\n'),
    });
    routes.add(versionedRoot);
    for (const document of documents) routes.add(document.route);
  }

  // ------------------------------------------------------------- tutorials
  const tutorials = [];
  for (const file of listFiles(DOC_DIRS.tutorials, (name) => /^\d{2}-.+\.md$/.test(name))) {
    const name = path.posix.basename(file, '.md');
    const { data, body } = parseFrontmatter(readRepoFile(file).text);
    tutorials.push({
      id: `/tutorials/${name}`,
      route: `/tutorials/${name}`,
      kind: 'doc',
      label: name,
      title: data.title || firstHeading(body) || name,
      summary: data.summary || null,
      minutes: data.minutes ? Number(data.minutes) : null,
      source: file,
    });
  }

  // ------------------------------------------------- conditional availability
  const unavailable = new Map();
  if (tutorials.length === 0) {
    unavailable.set('/tutorials', `no document under ${DOC_DIRS.tutorials}/ yet (card t_388b2f7f)`);
  } else {
    for (const tutorial of tutorials) routes.add(tutorial.route);
    // The index renders its rows from tutorials.md; a document with no row, or a
    // row whose document is gone, would silently desynchronise the two.
    const indexPage = pages.find((page) => page.route === '/tutorials');
    if (indexPage) {
      const listed = new Set(
        [...indexPage.body.matchAll(/^\s+slug:\s*"?([^"\s]+)"?/gm)].map((match) => match[1].trim()),
      );
      for (const tutorial of tutorials) {
        const name = tutorial.route.replace('/tutorials/', '');
        if (listed.size > 0 && !listed.has(name)) {
          errors.push(`copy: site/${indexPage.file} has no row in its "tutorials" list for ${DOC_DIRS.tutorials}/${name}.md`);
        }
      }
    }
  }
  if (!contractFile) {
    unavailable.set('/modules/contract', `${DOC_DIRS.contract} does not exist yet (card t_17cb4e00)`);
  }

  for (const page of pages) {
    if (unavailable.has(page.route)) {
      notices.push(`copy for ${page.route} is present but the page stays unpublished: ${unavailable.get(page.route)}`);
      continue;
    }
    routes.add(page.route);
  }

  for (const required of REQUIRED_ROUTES) {
    if (!pages.some((page) => page.route === required)) {
      errors.push(`missing copy: no page in site/${COPY_DIR}/ is published at ${required}`);
    }
  }

  // ------------------------------------------------------------------- menu
  const nav = pages
    .filter(
      (page) =>
        routes.has(page.route) &&
        page.route !== '/' &&
        page.route.split('/').filter(Boolean).length === 1 &&
        !FOOTER_ROUTES.includes(page.route),
    )
    .sort((a, b) => a.order - b.order)
    .map((page) => ({ route: page.route, label: page.navLabel }));
  // The index is published with or without a release, so it is a route of the
  // site either way — the menu entry and the sitemap both read from here.
  routes.add('/docs');
  const before = nav.findIndex((item) => item.route === '/modules');
  nav.splice(before === -1 ? nav.length : before, 0, { route: '/docs', label: 'Docs' });

  // ---------------------------------------------------------------- snippets
  const snippets = {};
  for (const [id, definition] of Object.entries(SNIPPETS)) {
    const file = readRepoFile(definition.source);
    if (!file) {
      errors.push(`missing source: ${definition.source} is required for snippet "${id}"`);
      continue;
    }
    const blocks = [];
    for (const heading of definition.sections) {
      const section = markdownSection(file.text, heading);
      if (section === null) {
        errors.push(`missing source: ${definition.source} has no section "${heading}" (snippet "${id}")`);
        continue;
      }
      for (const block of fencedBlocks(section)) {
        if (!['bash', 'sh', 'shell', 'console'].includes(block.lang)) continue;
        blocks.push({ code: block.code, caption: heading.replace(/^##\s+/, '') });
      }
    }
    snippets[id] = blocks;
  }

  // Documents the loader renders: versioned docs, tutorials and the contract.
  const contractEntry = contractFile
    ? { id: '/modules/contract', route: '/modules/contract', kind: 'doc', label: 'Module contract v1', title: 'Module contract v1', source: DOC_DIRS.contract, stripTitle: true }
    : null;
  if (contractEntry) documents.push(contractEntry);
  documents.push(...tutorials);

  // --------------------------------------------------- site pages + reading order
  const sitePages = siteDocuments(errors);
  // The token tables are written by the build from the vendored package data, so a
  // vendored file that drifted has to fail `docs.mjs`, not render a wrong table.
  const rendersTokens = sitePages.some(
    (page) => existsSync(repoPath(page.source)) && readFileSync(repoPath(page.source), 'utf8').includes('<!-- design-tokens:'),
  );
  if (rendersTokens) {
    try {
      designTokensData(path.join(SITE_ROOT, DESIGN_TOKENS_DIR));
    } catch (error) {
      errors.push(error.message);
    }
  }
  const byOrder = (a, b) => (a.order ?? 999) - (b.order ?? 999) || a.label.localeCompare(b.label);
  const siteGuides = sitePages.filter((page) => page.nav === 'guides').sort(byOrder);
  const siteUseCases = sitePages.filter((page) => page.nav === 'use-cases').sort(byOrder);
  const siteReference = sitePages
    .filter((page) => page.nav !== 'guides' && page.nav !== 'use-cases')
    .sort(byOrder);
  // Pages written for the site itself describe the framework as it is, not a
  // release: a tagged build and an untagged one publish exactly the same ones.
  if (sitePages.length > 0) {
    documents.push(...sitePages);
    for (const page of sitePages) routes.add(page.route);
  }

  // Pages that exist only as a plain `src/pages/*.astro` never pass through the
  // copy loop above, so nothing else would register them. The sitemap is painted
  // from this set: a page missing here is served but never listed, which is what
  // happened to `/registry` until card t_6229d375.
  routes.add('/registry');

  // One ordered list drives the sidebar, the index and the previous/next links.
  const reading = [];
  const append = (entries, section) => {
    for (const entry of entries) {
      reading.push({
        route: entry.route,
        label: entry.label,
        title: entry.title,
        summary: entry.summary ?? null,
        kind: entry.kind ?? 'doc',
        section,
      });
    }
  };
  if (version) {
    append([{ route: '/docs', label: 'Overview', title: 'Documentation', kind: 'index' }], 'start');
    append(documents.filter((document) => document.route === versionedRoot || document.nav === 'setup'), 'start');
    append(documents.filter((document) => document.route.startsWith('/tutorials/')), 'tutorials');
    append(siteGuides, 'guides');
    append(siteUseCases, 'use-cases');
    append(siteReference, 'reference');
    // A skill is a per-task guide until the written guides exist; once they do,
    // the same pages stay as the package's own reference.
    append(
      documents.filter((document) => document.nav === 'skills'),
      siteGuides.length > 0 ? 'reference' : 'guides',
    );
    append(contractEntry ? [contractEntry] : [], 'reference');
    append(documents.filter((document) => document.nav === 'upgrading'), 'upgrading');
  } else {
    // Without a released tag there is no versioned tree to open the reading order
    // with, but the pages the site writes itself are published all the same, so
    // they still need their order: sidebar and previous/next links come from here.
    append(siteGuides, 'guides');
    append(siteUseCases, 'use-cases');
    append(siteReference, 'reference');
  }

  cached = {
    site: SITE,
    locales: LOCALES.filter((locale) => locale.published),
    version,
    versionedRoot,
    pages,
    nav,
    documents,
    docs: reading,
    versions: version ? [{ tag: version.tag, label: version.label, root: versionedRoot, current: true }] : [],
    quickstart: version ? quickstartSteps(errors) : [],
    tutorials,
    snippets,
    contract: contractEntry,
    license: licenseFile ? { source: DOC_DIRS.license } : null,
    unpublished: [...unavailable.entries()].map(([route, reason]) => ({ route, reason })),
    routes: [...routes].sort(),
    errors,
    notices,
  };
  return cached;
}

const collapseBlock = (text) => text.replace(/\r\n/g, '\n').replace(/[ \t]+$/gm, '').trim();

/* ------------------------------------------------------------ astro loader */

/**
 * Content-collection loader for the editorial copy: renders each page through
 * Astro's markdown processor after resolving the build directives it carries.
 */
export function pagesLoader() {
  return {
    name: 'editorial-pages',
    load: async (context) => {
      const { store, parseData, renderMarkdown, logger, watcher } = context;
      const manifest = buildManifest();
      const directory = path.join(SITE_ROOT, COPY_DIR);

      const loadAll = async () => {
        const files = existsSync(directory)
          ? readdirSync(directory).filter((name) => name.endsWith('.md') && name !== 'README.md').sort()
          : [];
        for (const file of files) {
          const absolute = path.join(directory, file);
          const text = readFileSync(absolute, 'utf8');
          const { data, body } = parseFrontmatter(text);
          const id = path.basename(file, '.md');
          // The parser returns strings; the schema wants numbers for these keys.
          if (data.order !== undefined && data.order !== '') data.order = Number(data.order);
          if (Array.isArray(data.tutorials)) {
            data.tutorials = data.tutorials.map((row) => ({
              ...row,
              number: Number(row.number),
              minutes: Number(row.minutes),
            }));
          }
          const markdown = prepareMarkdown(body, manifest.snippets, path.join(SITE_ROOT, 'public'));
          const rendered = await renderMarkdown(markdown, { fileURL: new URL(`file://${absolute}`) });
          await store.set({
            id,
            data: await parseData({ id, data }),
            body: markdown,
            rendered,
            filePath: path.posix.join(COPY_DIR, file),
          });
        }
      };

      await loadAll();
      if (watcher) {
        watcher.on('change', (changed) => {
          if (changed.startsWith(directory)) {
            logger.info('copy changed, reloading editorial pages');
            loadAll().catch((error) => logger.error(String(error)));
          }
        });
      }
    },
  };
}

/**
 * Content-collection loader: one entry per published repository document,
 * rendered through Astro's own markdown pipeline (no HTML is authored here).
 */
export function repoDocsLoader() {
  return {
    name: 'repo-docs',
    load: async ({ store, parseData, renderMarkdown, logger }) => {
      const manifest = buildManifest();
      for (const document of manifest.documents) {
        let markdown = document.body ?? null;
        let fileURL;
        if (markdown === null) {
          const absolute = repoPath(document.source);
          if (!existsSync(absolute)) {
            throw new Error(`missing source: ${document.source} is listed for ${document.route} but does not exist`);
          }
          markdown = readFileSync(absolute, 'utf8');
          fileURL = new URL(`file://${absolute}`);
          if (document.kind === 'doc') markdown = parseFrontmatter(markdown).body;
          // The page's own copy already carries the title.
          if (document.stripTitle) markdown = markdown.replace(/^#\s+.*\n/, '');
        }
        markdown = expandHeadingAnchors(
          expandDesignTokenDirectives(expandCodeTabs(markdown), path.join(SITE_ROOT, DESIGN_TOKENS_DIR)),
        );
        const rendered = await renderMarkdown(markdown, fileURL ? { fileURL } : undefined);
        // Collection ids are path-like without the leading slash.
        const entryId = document.id.replace(/^\//, '');
        await store.set({
          id: entryId,
          data: await parseData({
            id: entryId,
            data: {
              title: document.title,
              route: document.route,
              label: document.label,
              kind: document.kind,
              source: document.source ?? null,
              minutes: document.minutes ?? null,
              // The frontmatter owns the description it wrote for search engines;
              // `summarize()` is only the fallback for documents that carry none.
              description: document.summary ?? summarize(markdown),
            },
          }),
          body: markdown,
          rendered,
          filePath: document.source ?? undefined,
        });
        logger.info(`rendered ${document.route} from ${document.source ?? 'generated index'}`);
      }
    },
  };
}

/* ---------------------------------------------------------------------- CLI */

/**
 * Writes the parts of the manifest the pages need as JSON: page components read
 * it instead of touching the filesystem, which keeps the prerender bundle free
 * of build-time paths.
 */
export function writeManifestJson(manifest = buildManifest()) {
  const directory = path.join(SITE_ROOT, 'src/generated');
  mkdirSync(directory, { recursive: true });
  const data = {
    site: manifest.site,
    locales: manifest.locales,
    version: manifest.version,
    versionedRoot: manifest.versionedRoot,
    pages: manifest.pages.map(({ key, route, lang, title, description, navLabel, order, gates }) => ({
      key,
      route,
      lang,
      title,
      description,
      navLabel,
      order,
      gates,
    })),
    nav: manifest.nav,
    routes: manifest.routes,
    documents: manifest.documents.map(({ id, route, label, title, kind, nav }) => ({ id, route, label, title, kind, nav: nav ?? null })),
    docs: manifest.docs,
    versions: manifest.versions,
    quickstart: manifest.quickstart,
    tutorials: manifest.tutorials.map(({ id, route, label, title }) => ({ id, route, label, title })),
    contract: manifest.contract ? { id: manifest.contract.id, route: manifest.contract.route } : null,
    license: manifest.license ? { source: manifest.license.source } : null,
    unpublished: manifest.unpublished,
    errors: manifest.errors,
    notices: manifest.notices,
  };
  const file = path.join(directory, 'manifest.json');
  writeFileSync(file, `${JSON.stringify(data, null, 2)}\n`);
  return file;
}

export function formatManifest(manifest = buildManifest()) {
  const lines = [];
  lines.push(`site: ${manifest.site.url}`);
  lines.push(
    manifest.version
      ? `docs version: ${manifest.version.tag} -> /docs/${manifest.version.label}/ (from ${manifest.version.origin})`
      : 'docs version: none',
  );
  lines.push(`routes (${manifest.routes.length}):`);
  for (const route of manifest.routes) lines.push(`  ${route}`);
  lines.push(`menu: ${manifest.nav.map((item) => `${item.label} -> ${item.route}`).join(' · ')}`);
  lines.push(`reading order (${manifest.docs.length}):`);
  let section = null;
  for (const entry of manifest.docs) {
    if (entry.section !== section) {
      section = entry.section;
      lines.push(`  [${section}]`);
    }
    lines.push(`    ${entry.route} — ${entry.label}`);
  }
  lines.push(`quickstart steps: ${manifest.quickstart.length}, published versions: ${manifest.versions.length}`);
  lines.push(`documents rendered: ${manifest.documents.length}, tutorials: ${manifest.tutorials.length}`);
  for (const notice of manifest.notices) lines.push(`notice: ${notice}`);
  for (const error of manifest.errors) lines.push(`error: ${error}`);
  return lines.join('\n');
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const manifest = buildManifest();
  process.stdout.write(`${formatManifest(manifest)}\n`);
  if (manifest.errors.length > 0) process.exitCode = 1;
  writeManifestJson(manifest);
}
