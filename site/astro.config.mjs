// @ts-check
import { defineConfig } from 'astro/config';
import { buildManifest } from './scripts/docs.mjs';

const manifest = buildManifest();

// `/docs` only exists when a released tag backs the versioned documentation.
const redirects = manifest.version ? { '/docs': `${manifest.versionedRoot}/` } : {};

// https://docs.astro.build/en/reference/configuration-reference/
export default defineConfig({
  site: manifest.site.url,
  output: 'static',
  trailingSlash: 'ignore',
  build: { format: 'directory' },
  markdown: {
    // No third-party theme name in the source: code blocks are styled by tokens.css.
    syntaxHighlight: false,
  },
  redirects,
});
