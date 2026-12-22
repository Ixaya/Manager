import { site } from './manifest';
import type { ManifestDoc } from './manifest';

export interface DocGroup {
  id: string;
  label: string;
  entries: ManifestDoc[];
}

/**
 * The reading order grouped by intention, in the order the manifest lists it.
 * The sidebar and the index both render this, so a group can never be drawn in
 * one place and missing from the other.
 */
export function groupDocs(labels: Record<string, string>, docs: ManifestDoc[] = site.docs): DocGroup[] {
  const groups: DocGroup[] = [];
  for (const entry of docs) {
    let group = groups.find((item) => item.id === entry.section);
    if (!group) {
      group = { id: entry.section, label: labels[entry.section] ?? entry.section, entries: [] };
      groups.push(group);
    }
    group.entries.push(entry);
  }
  return groups;
}

/** The page before and after `route` in the reading order. */
export function neighbours(route: string, docs: ManifestDoc[] = site.docs) {
  const index = docs.findIndex((entry) => entry.route === route);
  return {
    previous: index > 0 ? docs[index - 1] : null,
    next: index >= 0 && index < docs.length - 1 ? docs[index + 1] : null,
  };
}
