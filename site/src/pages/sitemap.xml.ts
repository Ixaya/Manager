import type { APIRoute } from 'astro';
import { site } from '../lib/manifest';

// Written at build time from the same manifest the pages come from, so the
// sitemap can never list a route the build did not emit.
export const GET: APIRoute = () => {
	const origin = site.site.url;
	const urls = site.routes
		.filter((route) => route !== '/404')
		.map((route) => `  <url><loc>${new URL(route, origin).href}</loc></url>`)
		.join('\n');

	const body = `<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
${urls}
</urlset>
`;

	return new Response(body, {
		headers: { 'Content-Type': 'application/xml; charset=utf-8' },
	});
};
