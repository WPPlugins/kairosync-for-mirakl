(function () {
	'use strict';
	var cfg = window.kairosyncAdmin || {};

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = String(s == null ? '' : s);
		return d.innerHTML;
	}

	function render(box, res) {
		if (!res || !res.success) {
			box.innerHTML = '<span class="ks-fail">' + esc((res && res.data && res.data.message) || cfg.i18n.error) + '</span>';
			return;
		}
		var d = res.data, html = '<strong class="' + (d.ok ? 'ks-ok' : 'ks-fail') + '">' + esc(d.message) + '</strong>';
		if (d.shop && d.shop.shop_name) {
			html += '<br>Shop: ' + esc(d.shop.shop_name) + ' (#' + esc(d.shop.shop_id) + ')';
		}
		if (d.checks && d.checks.length) {
			html += '<ul>';
			d.checks.forEach(function (c) {
				html += '<li class="' + (c.ok ? 'ks-ok' : 'ks-fail') + '">' + (c.ok ? '✔ ' : '✖ ') + esc(c.label) + (c.ok ? '' : ' — ' + esc(c.message)) + '</li>';
			});
			html += '</ul>';
		}
		box.innerHTML = html;
	}

	function test(params, box) {
		box.textContent = cfg.i18n.testing;
		var body = new URLSearchParams(params);
		body.append('action', 'kairosync_test_connection');
		body.append('nonce', cfg.nonce);
		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (j) { render(box, j); })
			.catch(function () { render(box, null); });
	}

	function renderPreview(box, res) {
		if (!res || !res.success) {
			box.innerHTML = '<span class="ks-fail">' + esc((res && res.data && res.data.message) || (cfg.i18n && cfg.i18n.simError) || '') + '</span>';
			return;
		}
		var d = res.data || {}, rows = d.rows || [], i18n = cfg.i18n || {};
		var html = renderWarnings(d.warnings || {}, i18n);
		if (!rows.length) {
			box.innerHTML = html + '<p>' + esc(i18n.empty) + '</p>';
			return;
		}
		html += '<table class="widefat striped kairosync-table kairosync-preview"><thead><tr>';
		html += '<th>' + esc(i18n.sku) + '</th><th>' + esc(i18n.name) + '</th><th>' + esc(i18n.stockWc) + '</th><th>' + esc(i18n.stockCalc) + '</th><th>' + esc(i18n.price) + '</th>';
		html += '</tr></thead><tbody>';
		rows.forEach(function (row) {
			html += '<tr><td><code>' + esc(row.sku) + '</code></td><td>' + esc(row.name) + '</td><td>' + esc(row.stock_wc) + '</td><td>' + esc(row.stock_calculated) + '</td><td>' + esc(row.price || '—') + '</td></tr>';
		});
		html += '</tbody></table>';
		box.innerHTML = html;
	}

	function renderWarnings(warnings, i18n) {
		var groups = [
			['empty_sku', i18n.emptySku],
			['duplicate_sku', i18n.dupSku],
			['grouped_parents', i18n.grouped],
			['grouped_children_no_sku', i18n.groupedChild]
		];
		var items = [];
		groups.forEach(function (g) {
			var rows = warnings[g[0]] || [];
			if (!rows.length) { return; }
			var bits = rows.slice(0, 12).map(function (row) {
				return row.sku ? (row.sku + (row.name ? ' (' + row.name + ')' : '')) : (row.name || ('#' + (row.id || '')));
			});
			items.push('<li>' + esc(g[1] || g[0]) + ': ' + esc(bits.join(', ')) + '</li>');
		});
		if (!items.length) { return ''; }
		return '<div class="notice notice-warning inline kairosync-catalog-warnings"><p><strong>' + esc(i18n.warnings || '') + '</strong></p><ul>' + items.join('') + '</ul></div>';
	}

	function simulate(connectionId, box) {
		box.textContent = (cfg.i18n && cfg.i18n.simulating) || '';
		var body = new URLSearchParams();
		body.append('action', 'kairosync_simulate_stock');
		body.append('nonce', cfg.nonce);
		body.append('connection_id', connectionId);
		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (j) { renderPreview(box, j); })
			.catch(function () { renderPreview(box, null); });
	}

	function applyPreset(forceUrl) {
		var sel = document.getElementById('ks-marketplace');
		if (!sel) { return; }
		var opt = sel.options[sel.selectedIndex];
		var url = opt ? (opt.getAttribute('data-url') || '') : '';
		var name = opt ? (opt.getAttribute('data-label') || opt.text) : '';
		var prev = sel.dataset.prevLabel || '';
		var label = document.getElementById('ks-label');
		var urlField = document.getElementById('ks-base-url');
		if (label && (!label.dataset.touched || !label.value)) {
			if (!label.value || label.value === prev) {
				if (sel.value !== 'custom') {
					label.value = name;
				}
			}
		}
		if (urlField && url && (forceUrl || !urlField.value)) {
			urlField.value = url;
		}
		sel.dataset.prevLabel = name;
	}

	document.addEventListener('click', function (e) {
		var saved = e.target.closest && e.target.closest('.kairosync-test-saved');
		if (saved) {
			var id = saved.getAttribute('data-connection');
			test({ connection_id: id }, document.querySelector('.kairosync-result[data-for="' + id + '"]'));
			return;
		}
		if (e.target.id === 'kairosync-test-form') {
			var f = document.getElementById('kairosync-connection-form');
			test({
				base_url: f.elements.base_url.value,
				api_key: f.elements.api_key.value,
				shop_id: f.elements.shop_id.value,
				edit_id: f.elements.connection_id.value
			}, document.querySelector('.kairosync-result[data-for="form"]'));
		}
	});

	var simulateForm = document.getElementById('kairosync-simulate-form');
	if (simulateForm) {
		simulateForm.addEventListener('submit', function (e) {
			if (!cfg.ajaxUrl) { return; }
			e.preventDefault();
			var sel = document.getElementById('ks-simulate-connection');
			simulate(sel ? sel.value : '', document.getElementById('kairosync-simulate-result'));
		});
	}

	var sel = document.getElementById('ks-marketplace');
	if (sel) {
		var current = sel.options[sel.selectedIndex];
		sel.dataset.prevLabel = current ? (current.getAttribute('data-label') || current.text) : '';
		sel.addEventListener('change', function () { applyPreset(true); });
		var l = document.getElementById('ks-label');
		if (l) {
			if (l.value) { l.dataset.touched = '1'; }
			l.addEventListener('input', function () { l.dataset.touched = l.value ? '1' : ''; });
		}
		var urlField = document.getElementById('ks-base-url');
		if (urlField && !urlField.value) {
			applyPreset(false);
		}
	}
})();
