import { getEntry, render } from 'astro:content';
import { site } from './manifest';

/** Editorial copy for a route, written by content-lead in `src/content/pages/`. */
export async function editorial(route: string) {
  const page = site.pages.find((item) => item.route === route);
  if (!page) {
    throw new Error(`missing copy: no page in src/content/pages/ is published at ${route} (run "npm run check")`);
  }
  const entry = await getEntry('pages', page.key);
  if (!entry) {
    throw new Error(`missing copy: src/content/pages/${page.key}.md`);
  }
  const { Content } = await render(entry);
  return { page, entry, Content };
}

/** A repository document from the build manifest, rendered by Astro's markdown pipeline. */
export async function documentEntry(id: string) {
  const entry = await getEntry('repoDocs', id.replace(/^\//, ''));
  if (!entry) {
    throw new Error(`missing document: "${id}" is not in the build manifest (see scripts/docs.mjs)`);
  }
  const { Content, headings } = await render(entry);
  return { entry, Content, headings };
}
