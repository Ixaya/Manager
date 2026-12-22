/**
 * Markdown tables for `/docs/design-tokens`, generated at build time from the
 * vendored `@ixaya/manager-design-tokens` 0.1.0 data in `src/design-tokens/`.
 *
 * The page carries `<!-- design-tokens:<id> -->` markers instead of values, so
 * no number in it is typed by hand. Rendering refuses to happen when the JSON
 * and the stylesheet that ship together disagree: a table nobody re-ran is a
 * table that lies.
 */

import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

export const DESIGN_TOKENS_DIR = 'src/design-tokens';

const DIRECTIVE = /<!--\s*design-tokens:([a-z-]+)\s*-->/g;
const TYPOGRAPHY = { family: 'font-family', size: 'font-size', weight: 'font-weight', line: 'line-height', tracking: 'tracking' };
const MOTION = { duration: 'duration', easing: 'easing' };

const dash = (inside) => inside.replaceAll('.', '-');

/** JSON path -> CSS custom property name, per group. `one` gets the path inside the group. */
const GROUPS = [
	{ key: 'color', label: 'Colour', themed: true, one: (inside) => `color-${dash(inside)}` },
	{ key: 'shadow', label: 'Shadow', themed: true, one: (inside) => `shadow-${dash(inside)}` },
	{
		key: 'typography',
		label: 'Typography',
		themed: false,
		one: (inside) => {
			const [head, ...rest] = inside.split('.');
			return `${TYPOGRAPHY[head]}-${rest.join('-')}`;
		},
	},
	{ key: 'space', label: 'Space', themed: false, one: (inside) => `space-${dash(inside)}` },
	{ key: 'radius', label: 'Radius', themed: false, one: (inside) => `radius-${dash(inside)}` },
	{ key: 'breakpoint', label: 'Breakpoints', themed: false, one: (inside) => `breakpoint-${dash(inside)}` },
	{ key: 'size', label: 'Size', themed: false, one: (inside) => `size-${dash(inside)}` },
	{ key: 'z', label: 'Stacking order', themed: false, one: (inside) => `z-${dash(inside)}` },
	{
		key: 'motion',
		label: 'Motion',
		themed: false,
		one: (inside) => {
			const [head, ...rest] = inside.split('.');
			return `${MOTION[head]}-${rest.join('-')}`;
		},
	},
];

const fail = (message) => {
	throw new Error(`design-tokens: ${message}`);
};

function readJson(directory, name) {
	const file = path.join(directory, name);
	if (!existsSync(file)) fail(`${name} is not vendored at ${directory}`);
	try {
		return JSON.parse(readFileSync(file, 'utf8'));
	} catch (error) {
		return fail(`${name} is not valid JSON (${error.message})`);
	}
}

function leaves(node, prefix = '', out = []) {
	for (const [key, value] of Object.entries(node ?? {})) {
		const inside = prefix ? `${prefix}.${key}` : key;
		if (value && typeof value === 'object' && !Array.isArray(value)) leaves(value, inside, out);
		else out.push({ inside, value: String(value) });
	}
	return out;
}

/** Every `--mgr-*: value;` the vendored stylesheet declares, with all its values. */
function declarations(text) {
	const map = new Map();
	for (const match of text.matchAll(/(--[a-z0-9-]+)\s*:\s*([^;}]+)/g)) {
		const name = match[1];
		const value = match[2].trim();
		if (!map.has(name)) map.set(name, []);
		if (!map.get(name).includes(value)) map.get(name).push(value);
	}
	return map;
}

const escapeHtml = (text) =>
	String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').trim();

function minimum(value) {
	const number = Number(value);
	return Number.isInteger(number) ? String(number) : number.toFixed(1);
}

/**
 * The whole page's generated material: the token tables, the contrast table and
 * the two sentences that carry their counts. Throws instead of publishing a
 * table whose numbers do not match the vendored stylesheet.
 */
export function designTokensData(directory) {
	const tokens = readJson(directory, 'tokens.json');
	const contrast = readJson(directory, 'contrast.json');
	const css = declarations(readFileSync(path.join(directory, 'index.css'), 'utf8'));

	const prefix = tokens.meta?.prefix;
	if (!prefix) fail('tokens.json has no meta.prefix');
	if (!tokens.color?.light || !tokens.color?.dark) fail('tokens.json has no color.light / color.dark pair');

	const variables = [];
	const groups = [];
	for (const group of GROUPS) {
		const node = tokens[group.key];
		if (!node) fail(`tokens.json has no "${group.key}" group`);

		const themed = Boolean(group.themed);
		const light = leaves(themed ? node.light : node);
		const dark = themed ? leaves(node.dark) : light;
		if (themed) {
			const wanted = light.map((leaf) => leaf.inside).join(',');
			if (wanted !== dark.map((leaf) => leaf.inside).join(',')) {
				fail(`"${group.key}" does not carry the same paths in both themes`);
			}
		}

		const rows = light.map((leaf, index) => ({
			variable: `--${prefix}-${group.one(leaf.inside)}`,
			source: `${group.key}.${leaf.inside}`,
			light: leaf.value,
			dark: themed ? dark[index].value : null,
		}));
		for (const row of rows) {
			const values = css.get(row.variable);
			if (!values) fail(`${row.variable} (${row.source}) is not declared in index.css`);
			for (const value of [row.light, row.dark]) {
				if (value !== null && !values.includes(value)) {
					fail(`${row.variable} declares no "${value}" in index.css, so the vendored files drifted`);
				}
			}
		}
		groups.push({ ...group, rows });
		variables.push(...rows);
	}

	const declared = new Set(css.keys());
	for (const row of variables) declared.delete(row.variable);
	if (declared.size > 0) {
		fail(`index.css declares ${[...declared].slice(0, 3).join(', ')} and tokens.json does not, so the vendored files drifted`);
	}

	const pairs = Number(contrast.pairs);
	const modes = Array.isArray(contrast.modes) ? contrast.modes : [];
	if (!Number.isInteger(pairs) || pairs < 1) fail('contrast.json has no pair count');
	if (modes.join(',') !== 'light,dark') fail(`contrast.json measures ${modes.join('/') || 'no mode'}, the page reports light and dark`);
	if (!Array.isArray(contrast.rows) || contrast.rows.length !== pairs * modes.length) {
		fail(`contrast.json has ${contrast.rows?.length ?? 0} rows for ${pairs} pairs in ${modes.length} themes`);
	}
	if (contrast.ok !== true || contrast.rows.some((row) => row.ok !== true)) {
		const below = contrast.rows.filter((row) => row.ok !== true).map((row) => `${row.fg} on ${row.bg} (${row.mode})`);
		fail(`${below.length} contrast measurement(s) below AA: ${below.join(', ')}`);
	}

	const measured = [];
	for (const row of contrast.rows) {
		const id = `${row.fg}|${row.bg}|${row.min}`;
		let pair = measured.find((item) => item.id === id);
		if (!pair) {
			pair = { id, fg: row.fg, bg: row.bg, min: row.min, values: {} };
			measured.push(pair);
		}
		pair.values[row.mode] = { ratio: row.ratio, ok: row.ok };
	}
	for (const pair of measured) {
		if (!pair.values.light || !pair.values.dark) fail(`the pair ${pair.fg} on ${pair.bg} is measured in only one theme`);
	}

	const measurements = contrast.rows.length;
	const tightest = measured
		.flatMap((pair) => modes.map((mode) => ({ pair, mode, min: pair.min, ...pair.values[mode] })))
		.reduce((worst, current) => (current.ratio / current.min < worst.ratio / worst.min ? current : worst));

	const table = (head, rows) =>
		[
			'<table class="token-table">',
			'<thead>',
			`<tr>${head.map((title) => `<th>${title}</th>`).join('')}</tr>`,
			'</thead>',
			'<tbody>',
			...rows.map((cells) => `<tr>${cells.join('')}</tr>`),
			'</tbody>',
			'</table>',
		].join('\n');

	const tokensMarkdown = groups
		.map((group) => {
			const themed = Boolean(group.themed);
			const head = themed ? ['Variable', 'Light', 'Dark'] : ['Variable', 'Value'];
			const name = (row) =>
				`<td><code>${escapeHtml(row.variable)}</code><br><span class="token-source">${escapeHtml(row.source)}</span></td>`;
			const value = (title, text) =>
				`<td data-label="${title}"><span class="token-value"><code>${escapeHtml(text)}</code></span></td>`;
			const rows = group.rows.map((row) =>
				themed ? [name(row), value('Light', row.light), value('Dark', row.dark)] : [name(row), value('Value', row.light)],
			);
			const note = themed ? `${group.rows.length} variables, a value per theme` : `${group.rows.length} variables, the same in both themes`;
			return `**${group.label}** — ${note}\n\n${table(head, rows)}`;
		})
		.join('\n\n');

	const contrastMarkdown = table(
		['Pair', 'Minimum', 'Light', 'Dark'],
		measured.map((pair) => [
			`<td><code>${escapeHtml(pair.fg)}</code> on <code>${escapeHtml(pair.bg)}</code></td>`,
			`<td data-label="Minimum">${minimum(pair.min)}:1</td>`,
			`<td data-label="Light">${pair.values.light.ratio.toFixed(2)}:1 ${pair.values.light.ok ? 'pass' : 'FAIL'}</td>`,
			`<td data-label="Dark">${pair.values.dark.ratio.toFixed(2)}:1 ${pair.values.dark.ok ? 'pass' : 'FAIL'}</td>`,
		]),
	);

	const themed = variables.filter((row) => row.dark !== null).length;
	const tokensSummary =
		`${variables.length} CSS custom properties: ${themed} of them (${groups
			.filter((group) => group.themed)
			.map((group) => `${group.rows.length} ${group.label.toLowerCase()}`)
			.join(' and ')}) carry a value per theme, and the other ${variables.length - themed} are the same in both.`;

	const contrastSummary =
		`${pairs} pairs × ${modes.length} themes = ${measurements} measurements, every one at or above WCAG 2.2 AA — ` +
		`4.5:1 for text, 3:1 for the boundary of a control and for a focus indicator. The tightest margin today is ` +
		`\`${tightest.pair.fg}\` on \`${tightest.pair.bg}\` in ${tightest.mode}: ${tightest.ratio.toFixed(2)}:1 against a ` +
		`${minimum(tightest.min)}:1 minimum. A pair below its minimum stops the package's build before the stylesheet ` +
		`is written, so a low-contrast pairing cannot ship.`;

	return {
		name: tokens.meta?.name ?? '@ixaya/manager-design-tokens',
		version: tokens.meta?.version ?? null,
		counts: { variables: variables.length, themed, pairs, measurements, modes: modes.length },
		groups,
		variables,
		measured,
		tokensMarkdown,
		contrastMarkdown,
		tokensSummary,
		contrastSummary,
	};
}

/** Replaces the page's markers with the generated material. Unknown marker: build fails. */
export function expandDesignTokenDirectives(markdown, directory) {
	if (!markdown.includes('<!-- design-tokens:')) return markdown;
	const data = designTokensData(directory);
	return markdown.replace(DIRECTIVE, (whole, id) => {
		switch (id) {
			case 'summary':
				return data.tokensSummary;
			case 'tokens':
				return data.tokensMarkdown;
			case 'contrast-summary':
				return data.contrastSummary;
			case 'contrast':
				return data.contrastMarkdown;
			default:
				return fail(`unknown directive "${id}" in the page`);
		}
	});
}
