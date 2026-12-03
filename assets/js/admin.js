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

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-copy]');
		if (!btn) return;
		var source = document.querySelector(btn.getAttribute('data-copy'));
		if (!source) return;
		var label = btn.textContent;
		copy(source.value).then(function () {
			btn.textContent = 'Copied!';
		}, function () {
			btn.textContent = 'Copy failed';
		}).then(function () {
			setTimeout(function () { btn.textContent = label; }, 1800);
		});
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
