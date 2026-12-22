/*
 * Playground behaviours, loaded on /playground and /registry only.
 *
 * Nothing here invents a framework answer: the HTTP responses are the ones
 * captured from a real instance (the run published on /demo) and the manifest
 * checker applies the field rules of the module contract. The authoritative
 * check for a manifest is `manager/tools modules verify` on the machine that
 * holds the project, not this page.
 */
(function () {
	'use strict';

	/* ------------------------------------- /registry: replay the module registry */

	var registry = document.getElementById('registry-root');
	if (registry) {
		var buttons = Array.prototype.slice.call(registry.querySelectorAll('.choice'));
		var panels = Array.prototype.slice.call(registry.querySelectorAll('.exchange'));

		var show = function (index) {
			buttons.forEach(function (button, position) {
				button.setAttribute('aria-pressed', position === index ? 'true' : 'false');
			});
			panels.forEach(function (panel, position) {
				panel.dataset.hidden = position === index ? 'false' : 'true';
			});
		};

		buttons.forEach(function (button, index) {
			button.addEventListener('click', function () {
				show(index);
			});
		});

		if (panels.length > 1) show(0);
		return;
	}

	var root = document.getElementById('playground-root');
	if (!root) return;

	/* -------------------------------------------------------- replayed answers */

	var CASES = [
		{
			command: 'curl -sS -i http://127.0.0.1:8940/',
			response:
				'HTTP/1.1 200 OK\nContent-type: text/html; charset=UTF-8\n\n<!DOCTYPE html>\n<html lang="en">\n<head>\n\t<meta charset="utf-8">\n\t<meta name="viewport" content="width=device-width, initial-scale=1">\n\t<title>Your project is running</title>\n</head>\n<body>\n<header></header>\n<h1>Your project is running</h1>\n<p>This page comes from your project: the <code>site</code> module, rendered inside the scaffold\'s layout.</p>\n<p>Edit it at <code>application/modules/site/views/home.php</code>.</p>\n<footer></footer>\n</body>\n</html>',
			caption:
				'The whole page: one heading, two paragraphs, and the layout\u2019s empty header and footer. The scaffold ships no CSS and no theme, deliberately.'
		},
		{
			command: 'curl -sS -i http://127.0.0.1:8940/manager/api/health_checks',
			response:
				'HTTP/1.1 200 OK\nContent-Type: application/json; charset=utf-8\n\n{"status":1,"message":"API running"}',
			caption:
				'The health endpoint a probe should call. It needs the schema, which is why the last install step is bash bin/cli_run.sh manager/tools/migrate.'
		},
		{
			command: 'curl -sS -i http://127.0.0.1:8940/auth/api/login',
			response:
				'HTTP/1.1 405 Method Not Allowed\nContent-Type: application/json; charset=utf-8\n\n{"status":false,"error":"Unknown method"}',
			caption:
				'The shipped login endpoint is a POST. Asking it with GET is refused by the REST layer, which is the fastest way to confirm the layer is wired.'
		},
		{
			command: 'curl -sS -i http://127.0.0.1:8940/no-such-page',
			response:
				'HTTP/1.1 404 Not Found\nContent-Type: application/json\n\n{"status":0,"message":"The page you requested was not found.","error":{"heading":"404 Page Not Found"}}',
			caption: 'Anything else is the framework\u2019s own JSON 404, not an HTML error page.'
		}
	];

	var commandEl = document.getElementById('api-command');
	var responseEl = document.getElementById('api-response');
	var captionEl = document.getElementById('api-caption');

	function showCase(index) {
		var item = CASES[index];
		if (!item || !commandEl || !responseEl) return;
		commandEl.textContent = item.command;
		responseEl.textContent = item.response;
		if (captionEl) captionEl.textContent = item.caption;
		var buttons = root.querySelectorAll('.choice');
		for (var i = 0; i < buttons.length; i++) {
			buttons[i].setAttribute('aria-pressed', String(buttons[i].getAttribute('data-case') === String(index)));
		}
	}

	var choices = root.querySelectorAll('.choice');
	for (var c = 0; c < choices.length; c++) {
		choices[c].addEventListener('click', function () {
			showCase(Number(this.getAttribute('data-case')));
		});
	}
	showCase(0);

	/* ------------------------------------------------------- manifest checker */

	var KNOWN = [
		'name',
		'contract',
		'version',
		'manager',
		'title',
		'description',
		'license',
		'requires',
		'provides',
		'tables',
		'entrypoint'
	];

	var SAMPLE = {
		name: 'notes',
		contract: 1,
		version: '0.1.0',
		manager: '^2.5',
		title: 'Notes',
		description: 'A small notebook module used as a starting point.',
		license: 'MIT',
		provides: { search: ['deterministic'] },
		tables: ['notes_']
	};

	function isArray(value) {
		return Object.prototype.toString.call(value) === '[object Array]';
	}

	function checkManifest(raw) {
		var errors = [];
		var data;
		try {
			data = JSON.parse(raw);
		} catch (error) {
			return { errors: ['Not valid JSON: ' + error.message] };
		}
		if (typeof data !== 'object' || data === null || isArray(data)) {
			return { errors: ['The manifest must be a JSON object.'] };
		}

		Object.keys(data).forEach(function (key) {
			if (KNOWN.indexOf(key) === -1) {
				errors.push(
					'Unknown field "' +
						key +
						'". Unknown fields are errors, not ignored: a misspelled optional field would disable a feature silently.'
				);
			}
		});

		if (typeof data.name !== 'string') errors.push('name: required, a string.');
		else if (!/^[a-z][a-z0-9_]{1,40}$/.test(data.name))
			errors.push('name: "' + data.name + '" must match [a-z][a-z0-9_]{1,40} and equal the directory name.');

		if (data.contract !== 1)
			errors.push('contract: ' + JSON.stringify(data.contract) + ' \u2014 this framework understands contract 1 only.');

		if (typeof data.version !== 'string') errors.push('version: required, MAJOR.MINOR.PATCH.');
		else if (!/^\d+\.\d+\.\d+$/.test(data.version))
			errors.push('version: "' + data.version + '" is not MAJOR.MINOR.PATCH.');

		if (typeof data.manager !== 'string') errors.push('manager: required, a version constraint such as "^2.5".');
		else if (!/^[\^~=<>0-9xX*.\s|,-]+$/.test(data.manager))
			errors.push('manager: "' + data.manager + '" does not look like a Composer version constraint.');

		if (typeof data.title !== 'string') errors.push('title: required, a human-readable name.');
		else if (data.title.length > 60) errors.push('title: ' + data.title.length + ' characters; the limit is 60.');

		if (typeof data.description !== 'string') errors.push('description: required, one sentence.');
		else if (data.description.length > 160)
			errors.push('description: ' + data.description.length + ' characters; the limit is 160.');

		if (typeof data.license !== 'string') errors.push('license: required, an SPDX identifier.');
		else if (!/^[A-Za-z0-9.+-]+$/.test(data.license))
			errors.push('license: "' + data.license + '" is not an SPDX identifier.');

		if (data.tables !== undefined && !isArray(data.tables)) errors.push('tables: must be an array of prefixes.');

		return { errors: errors };
	}

	function renderResult(target, errors, okText) {
		if (!target) return;
		target.innerHTML = '';
		var verdict = document.createElement('p');
		verdict.className = 'verdict ' + (errors.length === 0 ? 'ok' : 'bad');
		verdict.textContent =
			errors.length === 0
				? okText
				: errors.length + ' problem' + (errors.length === 1 ? '' : 's') + ' found \u2014 the registry would refuse this manifest.';
		target.appendChild(verdict);
		if (errors.length > 0) {
			var list = document.createElement('ul');
			errors.forEach(function (item) {
				var li = document.createElement('li');
				li.textContent = item;
				list.appendChild(li);
			});
			target.appendChild(list);
		}
	}

	var manifestEl = document.getElementById('manifest');
	var outEl = document.getElementById('validate-out');
	var validateBtn = document.getElementById('validate-btn');

	if (manifestEl) manifestEl.value = JSON.stringify(SAMPLE, null, '\t');

	if (validateBtn && manifestEl) {
		validateBtn.addEventListener('click', function () {
			renderResult(outEl, checkManifest(manifestEl.value).errors, 'No problems: this manifest satisfies contract 1.');
		});
	}

	var sampleBtn = document.getElementById('sample-btn');
	if (sampleBtn && manifestEl)
		sampleBtn.addEventListener('click', function () {
			manifestEl.value = JSON.stringify(SAMPLE, null, '\t');
			renderResult(outEl, [], 'Press Validate to see the rules applied.');
		});

	var brokenBtn = document.getElementById('broken-btn');
	if (brokenBtn && manifestEl)
		brokenBtn.addEventListener('click', function () {
			manifestEl.value = JSON.stringify(
				{
					name: 'Notes',
					contract: 2,
					version: '0.1.0',
					manager: '^2.5',
					title: new Array(65).join('x'),
					description: 'An invalid name, a contract this framework does not know, and an unknown field.',
					license: 'MIT',
					colour: 'blue'
				},
				null,
				'\t'
			);
			renderResult(outEl, [], 'Press Validate to see what the registry rejects.');
		});

	/* ------------------------------------------------------ skeleton generator */

	var genOut = document.getElementById('gen-out');
	var genTabs = document.getElementById('gen-tabs');
	var genCaption = document.getElementById('gen-caption');
	var genDownload = document.getElementById('gen-download');
	var generated = [];

	function classCase(value) {
		return value
			.split(/[_\s-]+/)
			.filter(Boolean)
			.map(function (part) {
				return part.charAt(0).toUpperCase() + part.slice(1);
			})
			.join('');
	}

	function readValue(id, fallback) {
		var el = document.getElementById(id);
		var value = el && el.value ? el.value.trim() : '';
		return value || fallback;
	}

	function buildFiles() {
		var name = readValue('gen-name', 'module');
		var title = readValue('gen-title', classCase(name));
		var description = readValue('gen-description', 'A module.');
		var license = readValue('gen-license', 'MIT');
		var controller = classCase(name);
		var table = name + '_items';

		var manifest = {
			name: name,
			contract: 1,
			version: '0.1.0',
			manager: '^2.5',
			title: title,
			description: description,
			license: license,
			tables: [name + '_']
		};

		var head = "<?php\ndefined('BASEPATH') OR exit('No direct script access allowed');\n\n";

		return [
			{ path: 'module.json', body: JSON.stringify(manifest, null, '\t') },
			{
				path: 'controllers/' + controller + '.php',
				body:
					head +
					'class ' +
					controller +
					' extends APP_Rest_Controller\n{\n\tpublic function index_get()\n\t{\n\t\t$this->respond(array(\'status\' => 1, \'module\' => \'' +
					name +
					"');\n\t}\n}"
			},
			{
				path: 'migrations/postgresql/001_create_' + table + '.php',
				body:
					head +
					'class Migration_Create_' +
					table +
					' extends CI_Migration\n{\n\tpublic function up()\n\t{\n\t\t$this->dbforge->add_field(array(\n\t\t\t\'id\'   => array(\'type\' => \'SERIAL\', \'auto_increment\' => TRUE),\n\t\t\t\'body\' => array(\'type\' => \'TEXT\', \'null\' => TRUE),\n\t\t));\n\t\t$this->dbforge->add_key(\'id\', TRUE);\n\t\t$this->dbforge->create_table(\'' +
					table +
					"', TRUE);\n\t}\n\n\tpublic function down()\n\t{\n\t\t$this->dbforge->drop_table('" +
					table +
					"', TRUE);\n\t}\n}"
			},
			{
				path: 'language/english/' + name + '_lang.php',
				body: head + "$lang['" + name + "_title'] = '" + title + "';\n$lang['" + name + "_empty'] = 'Nothing here yet.';"
			},
			{
				path: 'language/spanish/' + name + '_lang.php',
				body: head + "$lang['" + name + "_title'] = '" + title + "';\n$lang['" + name + "_empty'] = 'Todav\u00eda no hay nada.';"
			}
		];
	}

	function selectFile(index) {
		var file = generated[index];
		if (!file || !genOut) return;
		genOut.textContent = '// ' + file.path + '\n\n' + file.body;
		if (!genTabs) return;
		var tabs = genTabs.querySelectorAll('.tab');
		for (var i = 0; i < tabs.length; i++) {
			tabs[i].setAttribute('aria-selected', String(Number(tabs[i].getAttribute('data-index')) === index));
		}
	}

	var genBtn = document.getElementById('gen-btn');
	if (genBtn && genTabs) {
		genBtn.addEventListener('click', function () {
			generated = buildFiles();
			genTabs.hidden = false;
			genTabs.innerHTML = '';
			generated.forEach(function (file, index) {
				var tab = document.createElement('button');
				tab.type = 'button';
				tab.className = 'tab';
				tab.setAttribute('data-index', String(index));
				tab.textContent = file.path;
				tab.addEventListener('click', function () {
					selectFile(index);
				});
				genTabs.appendChild(tab);
			});
			selectFile(0);
			if (genDownload) genDownload.disabled = false;
			var problems = checkManifest(generated[0].body).errors;
			if (genCaption)
				genCaption.textContent =
					problems.length === 0
						? 'Files for the module above. The manifest passes the same rules the checker applies.'
						: 'Careful: this manifest does not pass the rules \u2014 ' + problems[0];
		});
	}

	if (genDownload)
		genDownload.addEventListener('click', function () {
			if (!generated[0]) return;
			var blob = new Blob([generated[0].body], { type: 'application/json' });
			var url = URL.createObjectURL(blob);
			var link = document.createElement('a');
			link.href = url;
			link.download = 'module.json';
			document.body.appendChild(link);
			link.click();
			document.body.removeChild(link);
			URL.revokeObjectURL(url);
		});
})();
