/**
 * Site configuration shared by the build scripts and the pages.
 * Copy never lives here: it lives in `src/content/pages/*.md`.
 */

export const SITE = {
  name: 'Ixaya Manager',
  // Single source for the canonical host: the owner confirmed
  // https://manager.ixaya.org (2026-12-09); SITE_URL overrides it at build time.
  // No other file may hardcode a host.
  url: (process.env.SITE_URL || 'https://manager.ixaya.org').replace(/\/+$/, ''),
  defaultLocale: 'en',
  product: 'Manager',
  repository: 'https://github.com/Ixaya/Manager',
};

/** Only published locales emit pages; a copy file must carry a matching `lang`. */
export const LOCALES = [
  { code: 'en', label: 'English', published: true },
];

/** Routes the site cannot exist without. A missing one fails the build. */
export const REQUIRED_ROUTES = ['/', '/how-it-works', '/start', '/modules', '/license', '/demo'];

/** Linked from the footer only, as the site map places it. */
export const FOOTER_ROUTES = ['/license'];

/** Repository documents the site renders, never copies. */
export const DOC_DIRS = {
  setup: 'system/docs/setup.md',
  upgrading: 'system/docs/upgrading',
  skills: 'system/skills',
  tutorials: 'sample/docs/tutorials',
  contract: 'framework/docs/modules/contract-v1.md',
  license: 'LICENSE',
  // Pages written for the site itself (support matrix, task guides). They are
  // not part of a release, so they are never gated by the version guard.
  siteDocs: 'site/src/content/docs',
  guides: 'site/src/content/docs/guides',
};

/**
 * Code snippets injected from a repository document. Copy references one with
 * `<!-- snippets:<id> -->` on its own line; the markdown pipeline replaces the
 * comment with the document's own fenced commands.
 */
export const SNIPPETS = {
  'setup-install': {
    source: 'system/docs/setup.md',
    sections: ['## 1. Install the package', '## 2. Scaffold your project'],
  },
};
