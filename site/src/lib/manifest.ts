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

/** One page of the documentation, in reading order. */
export interface ManifestDoc {
  route: string;
  label: string;
  title: string;
  summary: string | null;
  kind: 'doc' | 'index';
  section: string;
}

export interface ManifestVersion {
  tag: string;
  label: string;
  root: string;
  current: boolean;
}

export interface QuickstartStep {
  id: string;
  title: string;
  tabs: { label: string; code: string; lang: string }[];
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
  docs: ManifestDoc[];
  versions: ManifestVersion[];
  quickstart: QuickstartStep[];
  tutorials: { id: string; route: string; label: string; title: string }[];
  contract: { id: string; route: string } | null;
  license: { source: string } | null;
  unpublished: { route: string; reason: string }[];
  errors: string[];
  notices: string[];
}

/** Written by `scripts/docs.mjs` before `astro build`. */
export const site = manifest as unknown as SiteManifest;
