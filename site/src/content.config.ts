import { defineCollection, z } from 'astro:content';
import { pagesLoader, repoDocsLoader } from '../scripts/docs.mjs';

// Editorial copy: one markdown file per page, written by content-lead.
// The route comes from the file name unless `slug` overrides it.
const pages = defineCollection({
  loader: pagesLoader(),
  schema: z.object({
    title: z.string(),
    description: z.string(),
    lang: z.string(),
    order: z.number().int(),
    nav_label: z.string().optional(),
    slug: z.string().optional(),
    tutorials: z
      .array(
        z.object({
          number: z.number().int(),
          slug: z.string(),
          title: z.string(),
          builds: z.string(),
          minutes: z.number().int(),
          requires: z.string(),
        }),
      )
      .optional(),
  }),
});

// Technical documents rendered from the repository itself, never copied.
const repoDocs = defineCollection({
  loader: repoDocsLoader(),
  schema: z.object({
    title: z.string(),
    route: z.string(),
    label: z.string(),
    kind: z.enum(['doc', 'index']),
    source: z.string().nullable(),
    minutes: z.number().nullable(),
    description: z.string(),
  }),
});

export const collections = { pages, repoDocs };
