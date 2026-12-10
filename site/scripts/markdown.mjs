/**
 * Markdown pre-processing shared by the content loaders.
 *
 * Astro's markdown processor has no remark plugin slot in this version, so the
 * two build directives the copy uses are resolved here, on the source text:
 *
 * - `<!-- gate(card): … -->` and `<!-- render(path) -->` are instructions for
 *   whoever builds the site, not content: they are removed before rendering.
 * - `<!-- snippets:<id> -->` is replaced by the fenced commands of a repository
 *   document, so a page never restates a command the docs already own.
 */

const DIRECTIVE_COMMENT = /<!--\s*(?:gate|render)\([\s\S]*?-->\s*/g;
const SNIPPET_COMMENT = /<!--\s*snippets:([a-z0-9-]+)\s*-->/g;

export function stripBuildComments(markdown) {
  return markdown.replace(DIRECTIVE_COMMENT, '').replace(/\n{3,}/g, '\n\n');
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

export function prepareMarkdown(markdown, snippets) {
  return expandSnippets(stripBuildComments(markdown), snippets);
}
