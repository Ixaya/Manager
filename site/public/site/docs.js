/*
 * Documentation behaviours, loaded on documentation pages only.
 *
 * Nothing here is required to read a page: the tabs are a radio group and work
 * without script, the navigation is a <details> element, and no control is
 * rendered before the script that makes it work. What the script adds is the
 * static search (Pagefind, indexed at build time, no service), the copy button
 * of every code block, and the collapsed navigation panel on a phone.
 */
(function () {
	'use strict';

	var root = document.documentElement;
	root.classList.add('js');

	var strings = {};
	try {
		strings = JSON.parse(root.getAttribute('data-doc-strings') || '{}');
	} catch (error) {
		strings = {};
	}
	var copyStrings = strings.copy || {};
	var searchStrings = strings.search || {};

	/* ------------------------------------------------------------- navigation */

	var panel = document.querySelector('[data-doc-panel]');
	if (panel && window.matchMedia) {
		var narrow = window.matchMedia('(max-width: 63.99rem)');
		var syncPanel = function () {
			panel.open = !narrow.matches;
			revealCurrent();
		};
		syncPanel();
		if (narrow.addEventListener) narrow.addEventListener('change', syncPanel);
		else if (narrow.addListener) narrow.addListener(syncPanel);
	}

	/* The page you are on is marked, and the panel is scrolled to it: on a long
	   tree the active page is otherwise below the fold of its own navigation. */
	function revealCurrent() {
		if (!panel || !panel.open) return;
		var active = panel.querySelector('.doc-nav a[aria-current="page"]');
		if (!active) return;
		var panelBox = panel.getBoundingClientRect();
		var activeBox = active.getBoundingClientRect();
		if (activeBox.top < panelBox.top || activeBox.bottom > panelBox.bottom) {
			panel.scrollTop = Math.max(0, active.offsetTop - panel.clientHeight / 2);
		}
	}

	/* ------------------------------------------------------------ copy button */

	function textOf(block) {
		var code = block.querySelector('code');
		return (code || block).textContent || '';
	}

	function labelFor(block) {
		var first = textOf(block).split('\n')[0] || '';
		first = first.replace(/^\s*(#|\$|\/\/)\s*/, '').trim().slice(0, 60);
		return first ? (copyStrings.copy || 'Copy') + ': ' + first : copyStrings.copy || 'Copy';
	}

	function selectAndCopy(block, done, failed) {
		var text = textOf(block);
		var clipboard = navigator.clipboard;
		if (clipboard && clipboard.writeText) {
			clipboard.writeText(text).then(done, function () {
				selectText(block);
				failed();
			});
			return;
		}
		selectText(block);
		failed();
	}

	function selectText(block) {
		try {
			var range = document.createRange();
			range.selectNodeContents(block);
			var selection = window.getSelection();
			selection.removeAllRanges();
			selection.addRange(range);
		} catch (error) {
			/* selection is a courtesy, not a requirement */
		}
	}

	function addCopyButtons() {
		var blocks = document.querySelectorAll('.prose pre');
		Array.prototype.forEach.call(blocks, function (block) {
			if (!block.parentNode || block.parentNode.getAttribute('data-copy-host') === 'true') return;
			var host = document.createElement('div');
			host.className = 'code-block';
			host.setAttribute('data-copy-host', 'true');
			block.parentNode.insertBefore(host, block);
			host.appendChild(block);

			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'code-copy';
			button.textContent = copyStrings.copy || 'Copy';
			button.setAttribute('aria-label', labelFor(block));
			button.addEventListener('click', function () {
				selectAndCopy(
					block,
					function () {
						button.textContent = copyStrings.copied || 'Copied';
						button.setAttribute('data-state', 'done');
						window.setTimeout(function () {
							button.textContent = copyStrings.copy || 'Copy';
							button.removeAttribute('data-state');
						}, 1600);
					},
					function () {
						button.textContent = copyStrings.failed || 'Copy failed';
						button.setAttribute('data-state', 'failed');
					},
				);
			});
			host.appendChild(button);
		});
	}

	/* ---------------------------------------------------------------- search */

	var search = document.querySelector('[data-doc-search]');
	var input = search && search.querySelector('[data-doc-search-input]');
	var status = search && search.querySelector('[data-doc-search-status]');
	var list = search && search.querySelector('[data-doc-search-results]');
	var pagefind = null;
	var sequence = 0;

	function loadIndex() {
		if (!pagefind) {
			pagefind = import('/pagefind/pagefind.js').catch(function (error) {
				pagefind = null;
				throw error;
			});
		}
		return pagefind;
	}

	function clearResults(message) {
		if (list) list.textContent = '';
		if (status) status.textContent = message || '';
	}

	function renderResults(term, records) {
		if (!list) return;
		list.textContent = '';
		if (records.length === 0) {
			clearResults(searchStrings.empty || 'No page matches');
			return;
		}
		records.forEach(function (record) {
			var item = document.createElement('li');
			var link = document.createElement('a');
			link.href = record.url;
			link.textContent = record.meta && record.meta.title ? record.meta.title : record.url;

			var meta = document.createElement('span');
			meta.className = 'doc-search__result-meta meta';
			var section = record.meta && record.meta.section ? record.meta.section : '';
			meta.textContent = section ? section + ' · ' + record.url : record.url;

			item.appendChild(link);
			item.appendChild(meta);

			if (record.excerpt) {
				var excerpt = document.createElement('p');
				excerpt.className = 'doc-search__excerpt';
				excerpt.innerHTML = record.excerpt;
				item.appendChild(excerpt);
			}

			var subResults = (record.sub_results || []).filter(function (sub) {
				return sub.url && sub.url !== record.url;
			}).slice(0, 2);
			if (subResults.length > 0) {
				var subList = document.createElement('ul');
				subList.className = 'doc-search__sub';
				subResults.forEach(function (sub) {
					var subItem = document.createElement('li');
					var subLink = document.createElement('a');
					subLink.href = sub.url;
					subLink.textContent = sub.title || sub.url;
					subItem.appendChild(subLink);
					subList.appendChild(subItem);
				});
				item.appendChild(subList);
			}

			list.appendChild(item);
		});
		var count = records.length;
		if (status) {
			status.textContent =
				count + ' ' + (count === 1 ? searchStrings.one || 'result' : searchStrings.count || 'results') +
				(term ? '' : '');
		}
	}

	function query(term) {
		var current = ++sequence;
		if (!term) {
			clearResults('');
			return;
		}
		if (status) status.textContent = searchStrings.loading || 'Searching…';
		loadIndex()
			.then(function (api) {
				return api.search(term).then(function (result) {
					return Promise.all(
						(result.results || []).slice(0, 8).map(function (hit) {
							return hit.data();
						}),
					);
				});
			})
			.then(function (records) {
				if (current !== sequence) return;
				renderResults(term, records);
			})
			.catch(function () {
				if (current !== sequence) return;
				clearResults(searchStrings.failed || 'Search is unavailable on this page');
			});
	}

	if (input) {
		var timer = null;
		input.addEventListener('input', function () {
			window.clearTimeout(timer);
			var term = input.value.trim();
			timer = window.setTimeout(function () {
				query(term);
			}, 140);
		});
		input.addEventListener('focus', function () {
			if (input.value.trim()) loadIndex().catch(function () {});
		});
		input.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				input.value = '';
				clearResults('');
				input.blur();
				return;
			}
			if (event.key === 'ArrowDown' && list) {
				var first = list.querySelector('a');
				if (first) {
					event.preventDefault();
					first.focus();
				}
			}
		});
		document.addEventListener('keydown', function (event) {
			if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey) return;
			var target = event.target;
			var tag = target && target.tagName ? target.tagName.toLowerCase() : '';
			if (tag === 'input' || tag === 'textarea' || tag === 'select' || (target && target.isContentEditable)) return;
			event.preventDefault();
			input.focus();
			input.select();
		});
	}

	/* ------------------------------------------------------------------- run */

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', addCopyButtons);
	} else {
		addCopyButtons();
	}
})();
