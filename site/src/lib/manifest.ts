import manifest from '../generated/manifest.json';

export interface ManifestPage {
  key: string;
  route: string;
  lang: string;
  title: string;
  description: string;
  navLabel: string;
  order: number;
  gates: { card: string; text: string }[];
}

export interface ManifestDocument {
  id: string;
  route: string;
  label: string;
  title: string;
  kind: 'doc' | 'index';
  nav: string | null;
}

export interface SiteManifest {
  site: { name: string; url: string; defaultLocale: string; product: string; repository: string };
  locales: { code: string; label: string }[];
  version: { tag: string; label: string; origin: string } | null;
  versionedRoot: string | null;
  pages: ManifestPage[];
  nav: { route: string; label: string }[];
  routes: string[];
  documents: ManifestDocument[];
  tutorials: { id: string; route: string; label: string; title: string }[];
  contract: { id: string; route: string } | null;
  license: { source: string } | null;
  unpublished: { route: string; reason: string }[];
  errors: string[];
  notices: string[];
}

/** Written by `scripts/docs.mjs` before `astro build`. */
export const site = manifest as unknown as SiteManifest;
