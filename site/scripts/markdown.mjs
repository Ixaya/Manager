/**
 * Markdown pre-processing shared by the content loaders.
 *
 * Astro's markdown processor has no remark plugin slot in this version, so the
 * build directives are resolved here, on the source text:
 *
 * - `<!-- gate(card): … -->` and `<!-- render(path) -->` are instructions for
 *   whoever builds the site, not content: they are removed before rendering.
 * - `<!-- snippets:<id> -->` is replaced by the fenced commands of a repository
 *   document, so a page never restates a command the docs already own.
 * - `<!-- tabs: Composer | Without Composer -->` turns the fenced blocks that
 *   follow it into one tabbed group: one step, two ways.
 * - `<!-- figure(diagrams/x.svg | A caption) -->` inlines a diagram from
 *   `public/` and captions it. Inlined, not `<img>`: the labels inside the
 *   drawing stay real, selectable, searchable text instead of a picture of
 *   text, and the SVG's own `<title>`/`<desc>` name it for a screen reader.
 *
 * Every `h2`/`h3` also gets its own anchor here. The build has no rehype slot
 * (Astro's default Markdown processor is not unified), so the anchor is written
 * into the heading before rendering; its slug follows the same rule the
 * processor uses for the `id`, and `check-build.mjs` fails if the two ever
 * diverge.
 */

import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

const DIRECTIVE_COMMENT = /<!--\s*(?:gate|render)\([\s\S]*?-->\s*/g;
const SNIPPET_COMMENT = /<!--\s*snippets:([a-z0-9-]+)\s*-->/g;
const FIGURE_COMMENT = /<!--\s*figure\(([^|)]*)\s*\|\s*([\s\S]*?)\)\s*-->/g;
const HEADING = /^(#{2,3})\s+(.+?)\s*$/;

function escapeHtml(text) {
  return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

/** Attribute values also carry quotes: an unescaped `"` ends the attribute. */
function escapeAttribute(text) {
  return escapeHtml(text).replace(/"/g, '&quot;');
}

/** The text a rendered heading shows, with its inline markdown resolved. */
function headingText(source) {
  return source
    .replace(/`([^`]*)`/g, '$1')
    .replace(/!\[[^\]]*\]\([^)]*\)/g, '')
    .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/<[^>]+>/g, '')
    .replace(/\*\*([^*]+)\*\*/g, '$1')
    .replace(/\*([^*]+)\*/g, '$1')
    .replace(/(^|\W)__([^_]+)__(?=\W|$)/g, '$1$2')
    .replace(/(^|\W)_([^_]+)_(?=\W|$)/g, '$1$2')
    .trim();
}

/** The heading id the Markdown processor generates: punctuation out, spaces to dashes. */
export function slugify(text) {
  let slug = '';
  for (const character of String(text).toLowerCase()) {
    if (character === ' ') slug += '-';
    else if (/[\p{L}\p{N}_-]/u.test(character)) slug += character;
  }
  return slug;
}

export function stripBuildComments(markdown) {
  return markdown.replace(DIRECTIVE_COMMENT, '').replace(/\n{3,}/g, '\n\n');
}

/**
 * A link of its own on every section heading. Its text is drawn by CSS, so the
 * heading's text (and the "on this page" list built from it) does not change.
 */
export function expandHeadingAnchors(markdown) {
  const seen = new Map();
  let fence = false;
  return markdown
    .split('\n')
    .map((line) => {
      if (/^\s*```/.test(line)) {
        fence = !fence;
        return line;
      }
      if (fence) return line;
      const match = HEADING.exec(line);
      if (!match) return line;
      const label = headingText(match[2]);
      if (!label) return line;
      const base = slugify(label);
      const count = seen.get(base);
      seen.set(base, count === undefined ? 0 : count + 1);
      const slug = count === undefined ? base : `${base}-${count + 1}`;
      const anchor = `<a class="heading-anchor" href="#${slug}" aria-label="${escapeAttribute(`Link to this section: ${label}`)}"></a>`;
      // No space before the anchor: a trailing space would become part of the
      // heading's id (`requirements-`), and the link would point nowhere.
      return `${match[1]} ${match[2]}${anchor}`;
    })
    .join('\n');
}

export function expandSnippets(markdown, snippets) {
  return markdown.replace(SNIPPET_COMMENT, (_match, id) => {
    const blocks = snippets[id];
    if (!blocks) {
      throw new Error(`unknown snippet "${id}": known snippets are ${Object.keys(snippets).join(', ')}`);
    }
    return blocks.map((block) => ['```bash', block.code, '```'].join('\n')).join('\n\n');
  });
}

/**
 * The alternatives the `tabs` directive announces, as the same group the
 * quickstart renders. It is a radio set: it switches with no JavaScript, and the
 * arrow keys move between variants because that is what a radio group does.
 *
 * The blocks are collected line by line, blank lines between them included: a
 * `.replace()` over the whole document stops at the first blank line, and a
 * directive that silently keeps only half of its variants is worse than none.
 */
export function expandCodeTabs(markdown) {
  const lines = markdown.split('\n');
  const output = [];
  let counter = 0;

  for (let index = 0; index < lines.length; index += 1) {
    const directive = /^<!--\s*tabs:\s*(.+?)\s*-->$/.exec(lines[index].trim());
    if (!directive) {
      output.push(lines[index]);
      continue;
    }
    const labels = directive[1]
      .split('|')
      .map((label) => label.trim())
      .filter(Boolean);
    const blocks = [];
    let cursor = index + 1;
    while (cursor < lines.length) {
      if (lines[cursor].trim() === '') {
        cursor += 1;
        continue;
      }
      const opening = /^```([A-Za-z0-9+-]*)\s*$/.exec(lines[cursor]);
      if (!opening) break;
      const code = [];
      let closing = cursor + 1;
      while (closing < lines.length && !/^```\s*$/.test(lines[closing])) {
        code.push(lines[closing]);
        closing += 1;
      }
      blocks.push({ lang: opening[1] || 'text', code: code.join('\n') });
      cursor = closing + 1;
    }
    if (blocks.length === 0) {
      output.push(lines[index]);
      continue;
    }
    if (blocks.length !== labels.length) {
      throw new Error(
        `tabs directive "${directive[1]}" has ${labels.length} label(s) for ${blocks.length} code block(s)`,
      );
    }
    counter += 1;
    const group = `code-tabs-doc-${counter}`;
    const parts = blocks.map((block, blockIndex) => {
      const id = `${group}-${blockIndex}`;
      const checked = blockIndex === 0 ? ' checked' : '';
      return (
        `<input class="code-tabs__radio" type="radio" name="${group}" id="${id}"${checked}>` +
        `<label class="code-tabs__label" for="${id}">${escapeHtml(labels[blockIndex])}</label>` +
        `<div class="code-tabs__panel"><pre><code class="language-${escapeHtml(block.lang)}">${escapeHtml(block.code)}</code></pre></div>`
      );
    });
    output.push(
      `<div class="code-tabs" role="group" aria-label="${escapeAttribute(labels.join(', '))}">${parts.join('')}</div>`,
    );
    // A raw HTML block ends at a blank line: without it the next heading is
    // appended to the widget and rendered as text.
    output.push('');
    index = cursor - 1;
  }

  return output.join('\n');
}

export function prepareMarkdown(markdown, snippets, publicDirectory) {
  return expandFigures(
    expandHeadingAnchors(expandCodeTabs(expandSnippets(stripBuildComments(markdown), snippets))),
    publicDirectory,
  );
}

/**
 * A caption is one line of prose that may quote a path, so `code` is the only
 * markup it carries: everything else is escaped. Markdown inside a raw HTML
 * block is not processed, so the backticks have to be resolved here.
 */
function captionHtml(caption) {
  return escapeHtml(caption)
    .replace(/`([^`]+)`/g, '<code>$1</code>');
}

/**
 * Inlines a diagram authored under `public/`. The SVG carries its own
 * `<title>` and `<desc>`, which is what names it for a screen reader once it is
 * part of the page; nothing is added here that the file does not already say.
 *
 * The result is one line on purpose: a raw HTML block in Markdown ends at a
 * blank line, and an indented continuation would be read as code.
 */
export function expandFigures(markdown, publicDirectory) {
  if (!markdown.includes('<!-- figure(')) return markdown;
  if (!publicDirectory) throw new Error('figure directive: no public directory was passed to prepareMarkdown');
  return markdown.replace(FIGURE_COMMENT, (_match, file, caption) => {
    const relative = file.trim().replace(/^\/+/, '');
    if (!relative.endsWith('.svg')) {
      throw new Error(`figure("${relative}"): only an .svg is inlined, a bitmap would not stay readable`);
    }
    const absolute = path.join(publicDirectory, relative);
    if (!existsSync(absolute)) {
      throw new Error(`figure("${relative}"): there is no file at public/${relative}`);
    }
    const svg = readFileSync(absolute, 'utf8').trim().replace(/\n\s*/g, ' ');
    if (!/<title[^>]*>\S/.test(svg) || !/<desc[^>]*>\S/.test(svg)) {
      throw new Error(`figure("${relative}"): the SVG needs a <title> and a <desc> to be announced`);
    }
    return `<figure class="diagram" data-pagefind-ignore>${svg}<figcaption>${captionHtml(caption.trim())}</figcaption></figure>\n`;
  });
}
