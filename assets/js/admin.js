/* QA Kit admin page: copy buttons, table filters and confirm buttons. */
(function () {
	'use strict';

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-confirm]');
		if (btn && !window.confirm(btn.getAttribute('data-confirm'))) e.preventDefault();
	});

	function copy(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.style.cssText = 'position:fixed;left:-9999px;top:0';
		document.body.appendChild(ta);
		ta.select();
		var ok = document.execCommand('copy');
		ta.remove();
		return ok ? Promise.resolve() : Promise.reject();
	}

	// data-copy names a textarea to copy; data-copy-text holds the text itself.
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-copy], [data-copy-text]');
		if (!btn) return;
		var text = btn.getAttribute('data-copy-text');
		if (text === null) {
			var source = document.querySelector(btn.getAttribute('data-copy'));
			if (!source) return;
			text = source.value;
		}
		var label = btn.textContent;
		copy(text).then(function () {
			btn.textContent = 'Copied!';
		}, function () {
			btn.textContent = 'Copy failed';
		}).then(function () {
			setTimeout(function () { btn.textContent = label; }, 1800);
		});
	});

	// View / Hide buttons that show the table row named by aria-controls (a prompt's text).
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-toggle-row]');
		if (!btn) return;
		var row = document.getElementById(btn.getAttribute('aria-controls'));
		if (!row) return;
		var show = row.hidden;
		row.hidden = !show;
		btn.setAttribute('aria-expanded', String(show));
		btn.textContent = show ? 'Hide' : 'View';
		if (show) row.querySelector('textarea').focus();
	});

	// The bookmarklet button is for dragging to the bookmarks bar. Clicking it here would open QA Kit on this admin page.
	document.addEventListener('click', function (e) {
		var link = e.target.closest('.qa-kit-bookmarklet');
		if (!link) return;
		e.preventDefault();
		var label = link.textContent;
		link.textContent = 'Drag me to your bookmarks bar';
		setTimeout(function () { link.textContent = label; }, 1800);
	});

	// "Show ..." checkboxes that hide rows of a table until ticked.
	function hideUntilChecked(toggleId, selector, className) {
		var toggle = document.getElementById(toggleId);
		var table = document.querySelector(selector);
		if (!toggle || !table) return;
		var apply = function () { table.classList.toggle(className, !toggle.checked); };
		toggle.addEventListener('change', apply);
		apply();
	}
	hideUntilChecked('qa-kit-show-used', '.qa-kit-audit', 'hide-used');
	hideUntilChecked('qa-kit-ssp-show-all', '.qa-kit-ssp', 'hide-done');
})();
