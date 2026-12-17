/**
 * QA Kit front-end toolbar.
 *
 * Every check returns { items: [{ level, text, detail, el, selector, indent }] }.
 * Levels: error, warn, info, pass. The panel and the AI report both render from that shape,
 * after sortItems() puts the items in that order.
 *
 * On a WordPress site the plugin prints window.qaKitData before this script. Without it,
 * the bookmarklet loaded QA Kit on a site of any kind (see the README): the checks that
 * need WordPress are left out, and the panel opens straight away.
 */
(function () {
	'use strict';

	// A second bookmarklet click, or the bookmarklet on a site that already runs QA Kit.
	if (window.qaKit) return;

	// Where the bookmarklet loads QA Kit from: the latest GitHub release, through jsDelivr.
	var CDN_SCRIPT = 'https://cdn.jsdelivr.net/gh/TrueMarket/qa-kit/assets/js/toolbar.js';

	var WP = !!window.qaKitData;
	var D = window.qaKitData || webData(document.currentScript);

	var IGNORE = '#qa-kit-host, #qa-kit-highlight, #wpadminbar, #qa-kit-capture';
	var results = {};
	var state = { items: [] };
	var root, panel, body, tabsEl, activeTab = 'summary';

	// Panel width in px. DEFAULT_WIDTH matches .panel in toolbar.css.
	var MIN_WIDTH = 320;
	var DEFAULT_WIDTH = 460;
	var WIDTH_KEY = 'qaKitPanelWidth';

	var CHECKS = {
		a11y: { label: 'Accessibility', run: checkA11y },
		structure: { label: 'Structure', run: checkStructure },
		seo: { label: 'SEO', run: checkSeo },
		acf: { label: 'ACF', run: checkAcf },
		images: { label: 'Images', run: checkImages },
		performance: { label: 'Performance', run: checkPerformance },
		errors: { label: 'Errors', run: checkErrors },
		breakpoints: { label: 'Breakpoints', run: checkBreakpoints }
	};
	if (!WP) delete CHECKS.acf;

	/* ------------------------------------------------------------------ */
	/* Sites without the plugin                                            */
	/* ------------------------------------------------------------------ */

	// Page data in place of what the plugin prints. The stylesheet and axe load from beside
	// this script, with its query string (the bookmarklet's hourly cache buster).
	function webData(script) {
		var src = new URL(script && script.src ? script.src : CDN_SCRIPT);
		function asset(path) {
			var u = new URL(path, src);
			u.search = src.search;
			return u.toString();
		}
		return {
			version: '',
			cssUrl: asset('../css/toolbar.css'),
			axeUrl: asset('../vendor/axe.min.js'),
			adminUrl: '',
			env: '',
			breakpoints: [375, 768, 1024, 1440],
			page: { object: document.title.trim() || location.pathname, template: '', files: [], theme: '' },
			acf: null,
			phpErrors: []
		};
	}

	// The plugin catches errors from the start of the page. The bookmarklet can only
	// catch them from now on, so failed requests come from the performance timeline.
	function captureErrors() {
		var errors = window.__qaKitErrors = window.__qaKitErrors || [];
		function push(o) { if (errors.length < 100) errors.push(o); }
		window.addEventListener('error', function (ev) {
			if (ev.target && ev.target !== window) return;
			if (/^ResizeObserver loop/.test(ev.message || '')) return;
			push({ type: 'js', message: ev.message, source: (ev.filename || '') + ':' + (ev.lineno || 0) });
		}, true);
		window.addEventListener('unhandledrejection', function (ev) {
			push({ type: 'promise', message: String(ev.reason && ev.reason.message || ev.reason) });
		});
		var consoleError = console.error;
		console.error = function () {
			try { push({ type: 'console', message: Array.prototype.map.call(arguments, String).join(' ') }); } catch (e) { /* ignore */ }
			return consoleError.apply(console, arguments);
		};
	}

	// Requests that came back 4xx or 5xx. Browsers only give the status for same-origin
	// requests and those the server allows with CORS, and not every browser gives it.
	function failedRequests() {
		return performance.getEntriesByType('resource').filter(function (r) {
			return r.responseStatus >= 400;
		});
	}

	// Best guess at what built the page, for the summary and the AI report.
	function platform() {
		var generators = qsa('meta[name="generator"]').map(function (m) { return (m.getAttribute('content') || '').trim(); }).filter(Boolean);
		if (generators.length) return generators.join(', ');
		if (window.Shopify) return 'Shopify';
		if (window.Static && window.Static.SQUARESPACE_CONTEXT) return 'Squarespace';
		if (window.__NEXT_DATA__ || window.__next_f) return 'Next.js';
		if (window.__NUXT__) return 'Nuxt';
		return '';
	}

	// Hint text: the WordPress fix, or the general one for any other site.
	function hint(wp, web) {
		return WP ? wp : web;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function ignored(el) {
		return !!(el && el.closest && el.closest(IGNORE));
	}

	function qsa(sel, ctx) {
		return Array.prototype.filter.call((ctx || document).querySelectorAll(sel), function (el) {
			return !ignored(el);
		});
	}

	function selectorFor(el) {
		if (!el || !el.tagName) return '';
		var parts = [];
		var node = el;
		for (var depth = 0; node && node.nodeType === 1 && depth < 4; depth++) {
			var part = node.tagName.toLowerCase();
			if (node.id) {
				parts.unshift(part + '#' + node.id);
				break;
			}
			var cls = (node.getAttribute('class') || '').trim().split(/\s+/).filter(Boolean).slice(0, 2);
			if (cls.length) part += '.' + cls.join('.');
			parts.unshift(part);
			node = node.parentElement;
		}
		return parts.join(' > ');
	}

	// Exact path from <body>, to find an element again in another copy of the page.
	// selectorFor() is for reading, and can match several elements.
	function pathTo(el) {
		var parts = [];
		for (var node = el; node && node.localName !== 'body'; node = node.parentElement) {
			var n = 1;
			for (var s = node.previousElementSibling; s; s = s.previousElementSibling) {
				if (s.localName === node.localName) n++;
			}
			parts.unshift(CSS.escape(node.localName) + ':nth-of-type(' + n + ')');
		}
		return ['body'].concat(parts).join(' > ');
	}

	function visible(el) {
		var r = el.getBoundingClientRect();
		if (r.width === 0 && r.height === 0) return false;
		var cs = getComputedStyle(el);
		return cs.visibility !== 'hidden' && cs.display !== 'none';
	}

	// Screen-reader-only patterns: a 1x1 box, or clipped by the element or an ancestor.
	function visuallyHidden(el, rect, win) {
		if (rect.width <= 1 && rect.height <= 1) return true;
		for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
			var cs = win.getComputedStyle(n);
			if (cs.clip && cs.clip !== 'auto') return true;
			if (/inset\(\s*50%/.test(cs.clipPath || '')) return true;
		}
		return false;
	}

	// Whether fixed and absolute elements inside this one are positioned from it, not from the page.
	function holdsFixed(cs) {
		return ['transform', 'translate', 'scale', 'rotate', 'filter', 'backdropFilter', 'perspective'].some(function (p) {
			return cs[p] && cs[p] !== 'none';
		}) || /transform|filter|perspective/.test(cs.willChange) || /paint|layout|strict|content/.test(cs.contain);
	}

	// The right edge of the part of an element that is not cut off by a container, such as a
	// slider. What is cut off cannot make the page scroll sideways.
	function reachRight(el, win) {
		var html = el.ownerDocument.documentElement;
		var right = el.getBoundingClientRect().right;
		var position = win.getComputedStyle(el).position;
		for (var n = el.parentElement; n && n !== html; n = n.parentElement) {
			// Overflow set on <body> applies to the whole window, unless <html> sets its own.
			if (n.localName === 'body' && win.getComputedStyle(html).overflowX === 'visible') break;
			var cs = win.getComputedStyle(n);
			// A fixed or absolute element escapes the containers it is not positioned from.
			if (position === 'fixed' && !holdsFixed(cs)) continue;
			if (position === 'absolute' && cs.position === 'static' && !holdsFixed(cs)) continue;
			if (cs.overflowX !== 'visible' && cs.display !== 'inline' && cs.display !== 'contents') {
				right = Math.min(right, n.getBoundingClientRect().right);
			}
			position = cs.position;
		}
		return right;
	}

	function navLabel(n) {
		var ids = (n.getAttribute('aria-labelledby') || '').trim();
		if (ids) {
			return ids.split(/\s+/).map(function (id) {
				var ref = document.getElementById(id);
				return ref ? ref.textContent : '';
			}).join(' ').trim();
		}
		return (n.getAttribute('aria-label') || '').trim();
	}

	// AI reports leave out info items, which are mostly reminders and statistics. Set
	// extra.report on one the AI needs: detail for a warning, something to test by hand, or a
	// check that could not run.
	function item(level, text, detail, el, extra) {
		var it = { level: level, text: text, detail: detail || '', el: el || null, selector: el ? selectorFor(el) : '' };
		if (extra) for (var k in extra) it[k] = extra[k];
		return it;
	}

	function kb(bytes) {
		return Math.round(bytes / 1024) + ' KB';
	}

	function counts(items) {
		var c = { error: 0, warn: 0, info: 0, pass: 0 };
		items.forEach(function (i) { c[i.level]++; });
		return c;
	}

	var RANK = { error: 0, warn: 1, info: 2, pass: 3 };

	function sortBy(list, key) {
		return list.map(function (x, i) { return { x: x, i: i, k: key(x) }; })
			.sort(function (a, b) { return a.k - b.k || a.i - b.i; })
			.map(function (o) { return o.x; });
	}

	// Orders items errors first, then warnings, info and passes, keeping the
	// original order within a level. Indented rows stay under the row above them
	// (an ACF group, a breakpoint finding) and the block ranks by its most severe
	// row. The heading outline keeps page order at the end.
	function sortItems(items) {
		var blocks = [];
		var outline = [];
		items.forEach(function (it) {
			if (it.outline) outline.push(it);
			else if (it.indent && blocks.length) blocks[blocks.length - 1].children.push(it);
			else blocks.push({ head: it, children: [] });
		});
		var rank = function (it) { return RANK[it.level]; };
		var sorted = [];
		sortBy(blocks, function (b) {
			return Math.min.apply(null, [b.head].concat(b.children).map(rank));
		}).forEach(function (b) {
			sorted.push(b.head);
			sorted.push.apply(sorted, sortBy(b.children, rank));
		});
		return sorted.concat(outline);
	}

	function loadScript(src) {
		return new Promise(function (resolve, reject) {
			var s = document.createElement('script');
			s.src = src;
			s.async = true;
			s.setAttribute('data-qa-kit', '');
			s.onload = resolve;
			s.onerror = function () { reject(new Error('Could not load ' + src)); };
			document.head.appendChild(s);
		});
	}

	function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		// Fallback for http:// local sites.
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.style.cssText = 'position:fixed;left:-9999px;top:0';
		document.body.appendChild(ta);
		ta.select();
		var ok = document.execCommand('copy');
		ta.remove();
		return ok ? Promise.resolve() : Promise.reject(new Error('Copy failed'));
	}

	function frameUrl() {
		var u = new URL(location.href);
		u.hash = '';
		// Tells the plugin to leave out the admin bar and toolbar. The bookmarklet never runs in a frame.
		if (WP) u.searchParams.set('qa-kit-frame', '1');
		return u.toString();
	}

	/* ------------------------------------------------------------------ */
	/* Checks                                                              */
	/* ------------------------------------------------------------------ */

	// The element an axe result points at, when it is in this document.
	function axeElement(node) {
		var target = typeof node.target[0] === 'string' ? node.target[0] : '';
		try { return target ? document.querySelector(target) : null; } catch (e) { return null; }
	}

	// SVG images are usually icons and decorative shapes, so they are not flagged for missing
	// alt text. An SVG that is the only content of a link or button still fails axe's link-name
	// or button-name rule. Lazy-loading scripts often put an SVG placeholder in src and the real
	// image in data-src, so that is checked first.
	function isSvgImage(img) {
		if (!img || img.tagName !== 'IMG') return false;
		var src = img.getAttribute('data-src') || img.getAttribute('data-lazy-src') || img.currentSrc || img.getAttribute('src') || '';
		return /^data:image\/svg\+xml/i.test(src) || /\.svg([?#]|$)/i.test(src);
	}

	// axe lets a skip link sit outside the landmarks, and checks that its target exists, only when
	// no link to another page comes before it. WordPress prints the admin bar first, and axe counts
	// its links even though the bar is excluded, so the bar waits at the end of the page while axe
	// runs. An empty element holds its place, so axe's nth-child selectors stay right.
	function withAdminBarLast(run) {
		var bar = document.getElementById('wpadminbar');
		if (!bar) return run();

		var place = document.createElement(bar.tagName);
		place.style.display = 'none';

		// Moving an element drops the focus inside it.
		function keepFocus(move) {
			var focused = bar.contains(document.activeElement) ? document.activeElement : null;
			move();
			if (focused) focused.focus({ preventScroll: true });
		}

		keepFocus(function () {
			bar.replaceWith(place);
			document.body.appendChild(bar);
		});
		return Promise.resolve().then(run).finally(function () {
			keepFocus(function () { place.replaceWith(bar); });
		});
	}

	function checkA11y() {
		var ready = window.axe ? Promise.resolve() : loadScript(D.axeUrl);
		return ready.then(function () {
			return withAdminBarLast(function () {
				return window.axe.run(
					{ exclude: [['#qa-kit-host'], ['#qa-kit-highlight'], ['#wpadminbar']] },
					{ resultTypes: ['violations', 'incomplete'] }
				);
			});
		}).then(function (res) {
			var items = [];
			// SVG images are not flagged for missing alt text (see isSvgImage).
			res.violations.forEach(function (v) {
				if (v.id === 'image-alt') v.nodes = v.nodes.filter(function (n) { return !isSvgImage(axeElement(n)); });
			});
			res.violations = res.violations.filter(function (v) { return v.nodes.length; });
			res.violations.forEach(function (v) {
				var level = v.impact === 'critical' || v.impact === 'serious' ? 'error' : 'warn';
				v.nodes.slice(0, 5).forEach(function (n, idx) {
					var target = typeof n.target[0] === 'string' ? n.target[0] : '';
					var el = axeElement(n);
					items.push(item(
						level,
						v.help + ' (' + v.id + ', ' + v.impact + ')',
						idx === 0 ? n.failureSummary.replace(/\s+/g, ' ').trim() + ' ' + v.helpUrl : n.failureSummary.replace(/\s+/g, ' ').trim(),
						el,
						{ selector: target }
					));
				});
				if (v.nodes.length > 5) {
					items.push(item(level, v.help + ': ' + (v.nodes.length - 5) + ' more elements'));
				}
			});
			res.incomplete.slice(0, 15).forEach(function (v) {
				items.push(item('info', 'Needs manual review: ' + v.help + ' (' + v.id + ')', v.nodes.length + ' element(s). ' + v.helpUrl, null, { report: true }));
			});
			if (!res.violations.length) items.unshift(item('pass', 'No automated accessibility violations found'));
			items.push(item('info', 'Automated checks catch roughly a third of issues. Also test keyboard-only navigation, focus order and a screen reader.'));
			return { items: items };
		});
	}

	function checkStructure() {
		var items = [];

		// Heading outline.
		var headings = qsa('h1, h2, h3, h4, h5, h6, [role="heading"]').filter(visible);
		var h1s = headings.filter(function (h) { return levelOf(h) === 1; });
		if (h1s.length === 0) items.push(item('error', 'No H1 on the page'));
		if (h1s.length > 1) items.push(item('warn', h1s.length + ' H1 elements (expected 1)', '', h1s[1]));

		var prev = 0;
		var outline = [];
		headings.forEach(function (h) {
			var lvl = levelOf(h);
			var text = textOf(h);
			if (!text) items.push(item('error', 'Empty H' + lvl, '', h));
			if (prev && lvl > prev + 1) items.push(item('warn', 'Skipped heading level: H' + prev + ' to H' + lvl, text, h));
			outline.push(item('info', 'H' + lvl + ': ' + (text || '(empty)').slice(0, 90), '', h, { indent: lvl - 1, outline: true }));
			prev = lvl;
		});

		// Landmarks.
		var mains = qsa('main, [role="main"]').filter(visible);
		if (!mains.length) items.push(item('error', 'No <main> landmark'));
		if (mains.length > 1) items.push(item('warn', mains.length + ' visible <main> landmarks (expected 1)', '', mains[1]));
		if (!qsa('header, [role="banner"]').length) items.push(item('warn', 'No <header> / banner landmark'));
		if (!qsa('footer, [role="contentinfo"]').length) items.push(item('warn', 'No <footer> / contentinfo landmark'));
		var navs = qsa('nav, [role="navigation"]');
		if (navs.length > 1) {
			navs.forEach(function (n) {
				var label = navLabel(n);
				if (!label) {
					items.push(item('warn', 'Multiple <nav> elements: this one needs an aria-label', '', n));
				} else if (/^[\d\s]+$/.test(label)) {
					items.push(item('warn', 'Multiple <nav> elements: label "' + label + '" does not describe this one', 'Use a name such as "Footer" or "Social links".', n));
				}
			});
		}
		if (!qsa('a[href^="#"]').some(function (a) { return /skip/i.test(a.textContent); })) {
			items.push(item('warn', 'No skip link found (e.g. "Skip to content")'));
		}

		// Semantics.
		qsa('div[onclick], span[onclick], div[role="button"], span[role="button"]').forEach(function (el) {
			items.push(item('error', 'Clickable ' + el.tagName.toLowerCase() + ': use a <button> or <a>', '', el));
		});
		qsa('a:not([href])').filter(visible).forEach(function (el) {
			items.push(item('warn', '<a> without href (not focusable)', el.textContent.trim().slice(0, 60), el));
		});
		// Usually a placeholder URL. role="button" means it acts as a button on purpose, such as a menu drop-down.
		qsa('a[href="#"], a[href^="javascript:"]').filter(function (el) {
			return el.getAttribute('role') !== 'button' && visible(el);
		}).forEach(function (el, idx) {
			var text = el.textContent.trim().slice(0, 60);
			// The advice is the same for every link, so only the first one carries it.
			if (idx === 0) text += (text ? '. ' : '') + 'Add the real URL, or use a <button> if it does something on this page.';
			items.push(item('warn', 'Link goes nowhere (href="' + el.getAttribute('href') + '")', text, el));
		});
		var stacked = qsa('br + br').filter(function (br) {
			// Only flag when nothing but whitespace sits between the two breaks.
			var n = br.previousSibling;
			while (n && n.nodeType === 3) {
				if (n.textContent.trim()) return false;
				n = n.previousSibling;
			}
			return n && n.nodeName === 'BR';
		});
		if (stacked.length) items.push(item('warn', stacked.length + ' stacked <br> tags used for spacing', '', stacked[0].parentElement));
		var emptyP = qsa('p').filter(function (p) { return !p.textContent.trim() && !p.querySelector('img, iframe, video, svg, input'); });
		if (emptyP.length) items.push(item('warn', emptyP.length + ' empty <p> elements (often stray ' + hint('wpautop or editor', 'editor') + ' output)', '', emptyP[0]));
		qsa('table').forEach(function (t) {
			if (!t.querySelector('th')) items.push(item('warn', 'Table without <th> headers (layout table or missing headers?)', '', t));
		});

		var divs = qsa('div').length;
		var semantic = qsa('main, header, footer, nav, section, article, aside, figure, ul, ol').length;
		items.push(item('info', divs + ' <div> vs ' + semantic + ' semantic elements', 'A high ratio can mean div soup. Check sections, articles and lists are marked up as such.'));

		if (!items.some(function (i) { return i.level === 'error' || i.level === 'warn'; })) {
			items.unshift(item('pass', 'Heading outline and landmarks look good'));
		}
		return { items: items.concat(outline) };
	}

	function textOf(h) {
		var c = h.cloneNode(true);
		Array.prototype.forEach.call(c.querySelectorAll('.qa-kit-hlabel'), function (l) { l.remove(); });
		return c.textContent.trim().replace(/\s+/g, ' ');
	}

	function levelOf(h) {
		if (h.getAttribute('role') === 'heading') return parseInt(h.getAttribute('aria-level') || '2', 10);
		return parseInt(h.tagName.charAt(1), 10);
	}

	function meta(name) {
		var el = document.querySelector('meta[name="' + name + '"], meta[property="' + name + '"]');
		return el ? (el.getAttribute('content') || '').trim() : null;
	}

	function checkSeo() {
		var items = [];

		var title = document.title.trim();
		if (!title) items.push(item('error', 'Missing <title>'));
		else items.push(item(title.length < 30 || title.length > 60 ? 'warn' : 'pass', 'Title: ' + title.length + ' characters (aim for 30 to 60)', title));

		var desc = meta('description');
		if (!desc) items.push(item('error', 'Missing meta description'));
		else items.push(item(desc.length < 70 || desc.length > 160 ? 'warn' : 'pass', 'Meta description: ' + desc.length + ' characters (aim for 70 to 160)', desc));

		var canonical = document.querySelector('link[rel="canonical"]');
		if (!canonical) items.push(item('warn', 'No canonical link'));
		else {
			var here = location.origin + location.pathname;
			var href = canonical.href.split('#')[0].split('?')[0];
			items.push(item(href === here ? 'pass' : 'info', 'Canonical: ' + canonical.href, href === here ? '' : 'Differs from the current URL. Fine if intentional.'));
		}

		var robots = meta('robots') || '';
		if (/noindex/i.test(robots)) {
			if (WP) items.push(item(D.env === 'production' ? 'error' : 'info', 'Robots meta: ' + robots, 'Expected on staging. Must be removed on production.'));
			else items.push(item('warn', 'Robots meta: ' + robots, 'Search engines will not index this page. Expected on a staging site, wrong on the live one.'));
		}
		if (WP && !D.blogPublic) items.push(item('info', 'Search engine visibility is set to discourage indexing', 'Turn this off at launch (Settings > Reading).'));

		var h1 = qsa('h1').filter(visible).length;
		if (h1 !== 1) items.push(item(h1 ? 'warn' : 'error', h1 + ' visible H1 elements (expected 1)'));

		if (!document.documentElement.getAttribute('lang')) items.push(item('error', 'Missing lang attribute on <html>'));
		if (!document.querySelector('meta[name="viewport"]')) items.push(item('error', 'Missing viewport meta tag'));
		if (!document.querySelector('link[rel~="icon"]')) items.push(item('warn', 'No favicon link'));

		// Open Graph only shapes the preview when a link is shared, not rankings. A missing
		// og:image is the one that shows (no picture); the rest fall back to the page's own
		// title, meta description and URL, so they're listed together as info.
		var ogMissing = [];
		['og:title', 'og:description', 'og:image', 'og:url', 'og:type'].forEach(function (p) {
			var v = meta(p);
			if (v) items.push(item('pass', p + ': ' + v.slice(0, 90)));
			else if (p === 'og:image') items.push(item('warn', 'og:image missing, so shared links show no preview image'));
			else ogMissing.push(p);
		});
		if (ogMissing.length) {
			var ogList = ogMissing.length > 1 ? ogMissing.slice(0, -1).join(', ') + ' or ' + ogMissing[ogMissing.length - 1] : ogMissing[0];
			items.push(item('info', 'No ' + ogList + '. Share previews fall back to the page title, meta description and URL.'));
		}
		if (!meta('twitter:card')) items.push(item('info', 'No twitter:card meta (falls back to Open Graph)'));

		var ld = qsa('script[type="application/ld+json"]');
		if (!ld.length) items.push(item('warn', 'No JSON-LD structured data'));
		ld.forEach(function (s) {
			try {
				var data = JSON.parse(s.textContent);
				var types = [];
				(function walk(o) {
					if (Array.isArray(o)) return o.forEach(walk);
					if (o && typeof o === 'object') {
						if (o['@type']) types.push([].concat(o['@type']).join('/'));
						if (o['@graph']) walk(o['@graph']);
					}
				})(data);
				items.push(item('pass', 'JSON-LD: ' + (types.join(', ') || 'no @type')));
			} catch (e) {
				items.push(item('error', 'Invalid JSON-LD: ' + e.message));
			}
		});

		// SVG images are not counted (see isSvgImage).
		var imgs = qsa('img');
		var raster = imgs.filter(function (i) { return !isSvgImage(i); });
		var noAlt = raster.filter(function (i) { return !i.hasAttribute('alt'); });
		var emptyAlt = raster.filter(function (i) { return i.getAttribute('alt') === ''; });
		var svgNoAlt = imgs.filter(function (i) { return isSvgImage(i) && !i.hasAttribute('alt'); });
		if (noAlt.length) items.push(item('error', noAlt.length + ' of ' + raster.length + ' image(s) missing an alt attribute', '', noAlt[0]));
		if (emptyAlt.length) items.push(item('info', emptyAlt.length + ' image(s) with alt="" (fine only if decorative)', '', emptyAlt[0]));
		if (svgNoAlt.length) items.push(item('info', svgNoAlt.length + ' SVG image(s) without alt, not flagged as SVGs are usually decorative', '', svgNoAlt[0]));

		var generic = /^(click here|here|read more|learn more|more|link|this)$/i;
		qsa('a[href]').filter(function (a) {
			return generic.test(a.textContent.trim()) && !a.getAttribute('aria-label');
		}).slice(0, 10).forEach(function (a) {
			items.push(item('warn', 'Generic link text: "' + a.textContent.trim() + '"', a.href, a));
		});

		var links = qsa('a[href]');
		var external = links.filter(function (a) { return a.hostname && a.hostname !== location.hostname; });
		items.push(item('info', links.length + ' links: ' + (links.length - external.length) + ' internal, ' + external.length + ' external'));

		return { items: items };
	}

	function checkAcf() {
		var items = [];
		if (D.acf === null) return { items: [item('info', 'ACF is not active', '', null, { report: true })] };
		if (!D.acf.length) return { items: [item('info', 'No ACF field groups are assigned to this page', '', null, { report: true })] };
		D.acf.forEach(function (group) {
			// The report needs the group to place its empty fields.
			var hasEmpty = group.fields.some(function (f) { return f.empty; });
			items.push(item('info', 'Group: ' + group.title + ' (' + group.key + ')', group.fields.length + ' fields', null, { group: true, report: hasEmpty }));
			group.fields.forEach(function (f) {
				var label = f.label + ' (' + f.name + ', ' + f.type + ')';
				if (f.empty && f.required) items.push(item('error', 'Required but empty: ' + label, '', null, { indent: 1 }));
				else if (f.empty) items.push(item('warn', 'Empty: ' + label, 'Check the template handles this gracefully.', null, { indent: 1 }));
				else items.push(item('pass', label, f.preview, null, { indent: 1 }));
			});
		});
		items.push(item('info', 'Run the ACF audit (Tools > QA Kit > ACF audit, or wp qa-kit acf-audit) to find fields that are defined but never used in the theme, and vice versa.'));
		return { items: items };
	}

	function checkImages() {
		var items = [];
		var dpr = window.devicePixelRatio || 1;
		var imgs = qsa('img');
		imgs.forEach(function (img) {
			var src = img.currentSrc || img.src;
			var name = src.split('/').pop().split('?')[0];
			if (img.complete && img.naturalWidth === 0) {
				items.push(item('error', 'Broken image: ' + name, src, img));
				return;
			}
			if (!img.complete) return;
			var rect = img.getBoundingClientRect();
			var top = rect.top + window.scrollY;

			if (rect.width > 0) {
				var needed = rect.width * dpr;
				if (img.naturalWidth > needed * 1.5 && img.naturalWidth - needed > 300) {
					items.push(item('warn', 'Oversized: ' + name, img.naturalWidth + 'px wide, shown at ' + Math.round(rect.width) + 'px (' + Math.round(needed) + 'px at ' + dpr + 'x)', img));
				}
			}
			if (!img.getAttribute('width') || !img.getAttribute('height')) {
				items.push(item('warn', 'No width/height attributes: ' + name, 'Causes layout shift while loading.', img));
			}
			if (!img.srcset && img.naturalWidth > 800) {
				items.push(item('info', 'No srcset: ' + name, hint('Use wp_get_attachment_image() so WordPress outputs responsive sizes.', 'Add srcset and sizes so smaller screens download a smaller file.'), img));
			}
			if (img.loading === 'lazy' && top < window.innerHeight && rect.width > 0) {
				items.push(item('warn', 'Lazy-loaded above the fold: ' + name, 'Delays LCP. Remove loading="lazy" or set fetchpriority="high" on the hero image.', img));
			}
			if (img.loading !== 'lazy' && top > window.innerHeight * 2) {
				items.push(item('info', 'Not lazy-loaded below the fold: ' + name, '', img));
			}
			var entry = performance.getEntriesByName(src)[0];
			var size = entry ? (entry.encodedBodySize || entry.transferSize || 0) : 0;
			if (size > 300 * 1024) {
				items.push(item('warn', 'Heavy file: ' + name + ' (' + kb(size) + ')', '', img));
			} else if (size > 100 * 1024 && /\.(jpe?g|png)$/i.test(name)) {
				items.push(item('info', name + ' is ' + kb(size) + ': WebP or AVIF would be smaller', '', img));
			}
		});
		if (!items.length) items.push(item('pass', imgs.length + ' images checked, no issues'));
		else items.unshift(item('info', imgs.length + ' images checked'));
		return { items: items };
	}

	function observe(type) {
		return new Promise(function (resolve) {
			var entries = [];
			try {
				var po = new PerformanceObserver(function (list) { entries = entries.concat(list.getEntries()); });
				po.observe({ type: type, buffered: true });
				setTimeout(function () { po.disconnect(); resolve(entries); }, 150);
			} catch (e) {
				resolve(null);
			}
		});
	}

	function checkPerformance() {
		return Promise.all([observe('largest-contentful-paint'), observe('layout-shift')]).then(function (res) {
			var items = [];
			var nav = performance.getEntriesByType('navigation')[0];
			if (nav) {
				var ttfb = Math.round(nav.responseStart);
				items.push(item(ttfb > 800 ? 'warn' : 'pass', 'Server response (TTFB): ' + ttfb + ' ms', ttfb > 800 ? hint('Slow PHP or no page cache. Check queries with Query Monitor.', 'Slow server or no page cache.') : ''));
				items.push(item('info', 'DOMContentLoaded ' + Math.round(nav.domContentLoadedEventEnd) + ' ms, load ' + Math.round(nav.loadEventEnd) + ' ms'));
			}

			var lcp = res[0];
			if (lcp && lcp.length) {
				var last = lcp[lcp.length - 1];
				var ms = Math.round(last.startTime);
				items.push(item(ms > 4000 ? 'error' : ms > 2500 ? 'warn' : 'pass', 'Largest Contentful Paint: ' + ms + ' ms (good under 2500)', last.element ? 'LCP element: ' + selectorFor(last.element) : '', last.element && !ignored(last.element) ? last.element : null));
			}
			var shifts = res[1];
			if (shifts) {
				var cls = shifts.filter(function (s) { return !s.hadRecentInput; }).reduce(function (a, s) { return a + s.value; }, 0);
				items.push(item(cls > 0.25 ? 'error' : cls > 0.1 ? 'warn' : 'pass', 'Cumulative Layout Shift: ' + cls.toFixed(3) + ' (good under 0.1)'));
			}

			var resources = performance.getEntriesByType('resource').filter(function (r) {
				return r.name.indexOf('qa-kit') === -1;
			});
			var byType = {};
			var total = 0;
			var hosts = {};
			resources.forEach(function (r) {
				var size = r.transferSize || r.encodedBodySize || 0;
				var t = r.initiatorType === 'link' && /\.css/.test(r.name) ? 'css' : r.initiatorType;
				byType[t] = (byType[t] || 0) + size;
				total += size;
				try {
					var h = new URL(r.name).hostname;
					if (h !== location.hostname) hosts[h] = true;
				} catch (e) { /* ignore */ }
			});
			items.push(item('info', resources.length + ' requests, ' + kb(total) + ' total', Object.keys(byType).map(function (t) { return t + ' ' + kb(byType[t]); }).join(', ')));
			if ((byType.script || 0) > 500 * 1024) items.push(item('warn', 'JavaScript weighs ' + kb(byType.script), hint('Check for plugins loading scripts on every page.', 'Check for scripts loaded on every page that only some pages need.')));
			var third = Object.keys(hosts);
			if (third.length) items.push(item('info', third.length + ' third-party hosts', third.join(', ')));

			qsa('head script[src]:not([async]):not([defer]):not([type="module"]):not([data-qa-kit])').forEach(function (s) {
				items.push(item('warn', 'Render-blocking script in <head>: ' + s.src.split('/').pop().split('?')[0], hint('Load with defer, or enqueue in the footer with wp_enqueue_script( ..., true ).', 'Load it with defer or async, or move it to the end of <body>.')));
			});

			var nodes = document.getElementsByTagName('*').length;
			items.push(item(nodes > 1500 ? 'warn' : 'pass', 'DOM size: ' + nodes + ' elements (aim for under 1500)'));
			items.push(item('info', hint('Local timings are not representative. Run PageSpeed Insights against staging for real numbers.', 'Timings depend on your connection and browser cache. Run PageSpeed Insights for comparable numbers.')));
			return { items: items };
		});
	}

	function checkErrors() {
		var items = [];
		var reported = {};
		(D.phpErrors || []).forEach(function (e) {
			items.push(item(e.type === 'Warning' ? 'error' : 'warn', 'PHP ' + e.type + ': ' + e.message, e.file + ':' + e.line));
		});
		(window.__qaKitErrors || []).forEach(function (e) {
			var label = { js: 'JS error', promise: 'Unhandled promise rejection', console: 'console.error', resource: 'Failed request' }[e.type] || e.type;
			if (e.type === 'resource') reported[e.source] = true;
			items.push(item('error', label + ': ' + e.message, e.source || ''));
		});
		// Also catches fetch and AJAX calls that came back 4xx or 5xx (admin-ajax.php, the REST
		// API), which fire no error event. QA Kit's own files and breakpoint frames are left out:
		// on a 404 page the frames load a 404 too.
		var frame = frameUrl();
		failedRequests().forEach(function (r) {
			if (reported[r.name] || r.name.indexOf('qa-kit') !== -1 || r.name === frame) return;
			items.push(item('error', 'Failed request (HTTP ' + r.responseStatus + '): ' + r.name.split('/').pop().split('?')[0], r.name));
		});
		if (!items.length) items.push(item('pass', WP ? 'No PHP notices, JS errors or failed requests captured' : 'No JS errors or failed requests captured'));
		if (!WP) items.push(item('info', 'JS errors thrown before QA Kit opened are not captured. Reload with the browser console open to see them.', '', null, { report: true }));
		return { items: items };
	}

	// Resolves once the frame has loaded and its scripts have had a moment to run, or after 20 seconds.
	function frameReady(f) {
		return new Promise(function (resolve) {
			setTimeout(resolve, 20000);
			f.addEventListener('load', function () { setTimeout(resolve, 600); }, { once: true });
		});
	}

	function loadFrame(width, container) {
		var f = document.createElement('iframe');
		f.style.cssText = 'position:absolute;left:-20000px;top:0;width:' + width + 'px;height:900px;border:0;';
		f.setAttribute('aria-hidden', 'true');
		var ready = frameReady(f);
		f.src = frameUrl();
		container.appendChild(f);
		return ready.then(function () { return f; });
	}

	function inspectFrame(f, width) {
		var items = [];
		var doc;
		try { doc = f.contentDocument; } catch (e) { doc = null; }
		if (!doc || !doc.body) {
			return [item('info', width + 'px: could not load the page in a frame (X-Frame-Options?)', '', null, { report: true })];
		}
		// Lets a row outline its elements in the preview, by path because this frame is removed.
		function show(kind, els) {
			return els.length ? { width: width, kind: kind, paths: els.map(pathTo) } : null;
		}
		var sw = doc.documentElement.scrollWidth;
		if (sw > width + 1) {
			var offenders = Array.prototype.filter.call(doc.body.querySelectorAll('*'), function (el) {
				var r = el.getBoundingClientRect();
				if (r.width === 0 || r.right <= width + 1 || reachRight(el, f.contentWindow) <= width + 1) return false;
				var p = el.parentElement;
				return !p || reachRight(p, f.contentWindow) <= width + 1;
			});
			items.push(item('error', width + 'px: horizontal scroll, page is ' + sw + 'px wide',
				offenders.length ? '' : 'No element is wide enough to cause it. Check for long words or URLs that do not wrap, and ::before and ::after elements.', null, { show: show('overflow', offenders) }));
			offenders.slice(0, 5).forEach(function (el) {
				items.push(item('error', width + 'px: element overflows the viewport', selectorFor(el) + ' (right edge ' + Math.round(el.getBoundingClientRect().right) + 'px)', null, { selector: selectorFor(el), indent: 1, show: show('overflow', [el]) }));
			});
		} else {
			items.push(item('pass', width + 'px: no horizontal scroll'));
		}
		if (width < 600) {
			var small = Array.prototype.filter.call(doc.body.querySelectorAll('p, li, a, span, td, label, small, button'), function (el) {
				return el.childNodes.length && el.textContent.trim() && parseFloat(f.contentWindow.getComputedStyle(el).fontSize) < 12 && el.getBoundingClientRect().width > 0;
			});
			if (small.length) items.push(item('warn', width + 'px: ' + small.length + ' text elements under 12px', selectorFor(small[0]), null, { show: show('text', small) }));
			var tiny = Array.prototype.filter.call(doc.body.querySelectorAll('a, button, input, select'), function (el) {
				var r = el.getBoundingClientRect();
				if (!(r.width > 0 && r.height > 0 && (r.width < 24 || r.height < 24))) return false;
				// Links in running text are exempt from the target size rule (WCAG 2.5.8).
				if (el.tagName === 'A' && el.closest('p')) return false;
				return !visuallyHidden(el, r, f.contentWindow);
			});
			if (tiny.length) {
				items.push(item('warn', width + 'px: ' + tiny.length + ' tap targets smaller than 24x24px', '', null, { show: show('tap', tiny) }));
				tiny.slice(0, 10).forEach(function (el) {
					var r = el.getBoundingClientRect();
					items.push(item('info', width + 'px: small tap target', Math.round(r.width) + 'x' + Math.round(r.height) + 'px', null, { selector: selectorFor(el), indent: 1, report: true, show: show('tap', [el]) }));
				});
				if (tiny.length > 10) items.push(item('info', width + 'px: ' + (tiny.length - 10) + ' more small tap targets', '', null, { indent: 1, report: true, show: show('tap', tiny.slice(10)) }));
			}
		}
		return items;
	}

	function checkBreakpoints() {
		var holder = document.createElement('div');
		holder.id = 'qa-kit-frames';
		holder.style.cssText = 'position:absolute;left:0;top:0;width:0;height:0;overflow:hidden;';
		root.appendChild(holder);
		return Promise.all(D.breakpoints.map(function (w) {
			return loadFrame(w, holder).then(function (f) { return inspectFrame(f, w); });
		})).then(function (groups) {
			holder.remove();
			var items = [].concat.apply([], groups);
			var canShow = items.some(function (it) { return it.show; });
			items.push(item('info', 'Automated checks only catch overflow and sizing. Open the preview to eyeball each breakpoint.' +
				(canShow ? ' Click a finding above to see it outlined.' : '')));
			return { items: items };
		});
	}

	/* ------------------------------------------------------------------ */
	/* Panel UI                                                            */
	/* ------------------------------------------------------------------ */

	function build() {
		if (root) return;
		var host = document.createElement('div');
		host.id = 'qa-kit-host';
		document.body.appendChild(host);
		root = host.attachShadow({ mode: 'open' });
		root.innerHTML =
			'<style>.panel:not(.open){display:none}.panel:not(.styled){visibility:hidden}</style>' +
			'<link rel="stylesheet" href="' + esc(D.cssUrl) + '">' +
			'<div class="panel' + (WP ? '' : ' web') + '" role="dialog" aria-label="QA Kit" tabindex="-1">' +
			'<div class="resize" role="separator" aria-orientation="vertical" aria-label="Resize QA Kit panel" aria-valuemin="' + MIN_WIDTH + '" tabindex="0" title="Drag to resize. Double-click to reset."></div>' +
			'<div class="hd"><strong>QA Kit</strong><span class="ver">' + esc(D.version) + '</span>' +
			'<button class="run-all" type="button">Run all</button>' +
			'<button class="close" type="button" aria-label="Close QA Kit">&times;</button></div>' +
			'<nav class="tabs" aria-label="Checks"></nav>' +
			'<div class="body" tabindex="-1"></div>' +
			'<div class="ft"><button class="report" type="button">Copy full report for AI</button>' +
			(D.adminUrl ? '<a href="' + esc(D.adminUrl) + '">Prompts and site checks</a>' : '') + '</div>' +
			'</div>';
		panel = root.querySelector('.panel');
		// Hidden until its stylesheet loads, so it does not flash unstyled. Shown unstyled if that fails.
		// It cannot take focus while hidden, so open() leaves that to this.
		var css = root.querySelector('link');
		var styled = function () {
			panel.classList.add('styled');
			if (focusWhenStyled) {
				focusWhenStyled = false;
				panel.focus({ preventScroll: true });
			}
		};
		css.addEventListener('load', styled);
		css.addEventListener('error', styled);
		body = root.querySelector('.body');
		tabsEl = root.querySelector('.tabs');
		root.querySelector('.close').addEventListener('click', close);
		root.querySelector('.run-all').addEventListener('click', function () { runAll(); });
		root.querySelector('.report').addEventListener('click', copyFullReport);
		renderTabs();
		body.addEventListener('click', onBodyClick);
		initResize();
	}

	/* Panel width: drag the left edge, or focus it and use the arrow keys. */

	function setWidth(w) {
		var max = document.documentElement.clientWidth;
		w = Math.round(Math.max(MIN_WIDTH, Math.min(w, max)));
		panel.style.width = w + 'px';
		var handle = root.querySelector('.resize');
		handle.setAttribute('aria-valuenow', w);
		handle.setAttribute('aria-valuemax', max);
		dockPreview();
		return w;
	}

	// 0 clears the saved width. Storage can throw when blocked, which just means it is not remembered.
	function saveWidth(w) {
		try {
			if (w) localStorage.setItem(WIDTH_KEY, String(w));
			else localStorage.removeItem(WIDTH_KEY);
		} catch (e) { /* ignore */ }
	}

	function initResize() {
		var handle = root.querySelector('.resize');
		var saved = 0;
		try { saved = parseInt(localStorage.getItem(WIDTH_KEY), 10) || 0; } catch (e) { /* ignore */ }
		setWidth(saved || DEFAULT_WIDTH);

		handle.addEventListener('pointerdown', function (e) {
			if (e.button !== 0) return;
			e.preventDefault();
			var startX = e.clientX;
			var startW = panel.offsetWidth;
			var width = startW;
			var html = document.documentElement;
			var userSelect = html.style.userSelect;
			html.style.userSelect = 'none';
			handle.setPointerCapture(e.pointerId);
			handle.classList.add('dragging');

			function move(ev) {
				// The handle is on the left edge, so moving left makes the panel wider.
				width = setWidth(startW + startX - ev.clientX);
			}
			function end() {
				handle.removeEventListener('pointermove', move);
				handle.removeEventListener('pointerup', end);
				handle.removeEventListener('pointercancel', end);
				handle.classList.remove('dragging');
				html.style.userSelect = userSelect;
				if (width !== startW) saveWidth(width);
			}
			handle.addEventListener('pointermove', move);
			handle.addEventListener('pointerup', end);
			handle.addEventListener('pointercancel', end);
		});

		handle.addEventListener('keydown', function (e) {
			var step = e.shiftKey ? 100 : 20;
			if (e.key === 'ArrowLeft') saveWidth(setWidth(panel.offsetWidth + step));
			else if (e.key === 'ArrowRight') saveWidth(setWidth(panel.offsetWidth - step));
			else return;
			e.preventDefault();
		});

		handle.addEventListener('dblclick', function () {
			setWidth(DEFAULT_WIDTH);
			saveWidth(0);
		});
	}

	// Opening moves keyboard focus into the panel, and closing it from inside the panel
	// (Escape or the close button) gives focus back to where it was.
	var returnFocus = null;
	var focusWhenStyled = false;

	function open(tab) {
		build();
		var wasOpen = panel.classList.contains('open');
		panel.classList.add('open');
		if (tab) show(tab);
		else render();
		if (wasOpen) return;
		returnFocus = document.activeElement;
		if (panel.classList.contains('styled')) panel.focus({ preventScroll: true });
		else focusWhenStyled = true;
	}

	function close() {
		var inside = root && root.activeElement;
		if (panel) panel.classList.remove('open');
		closePreview();
		focusWhenStyled = false;
		if (inside && returnFocus && returnFocus.focus && document.contains(returnFocus)) returnFocus.focus({ preventScroll: true });
		returnFocus = null;
	}

	function renderTabs() {
		var html = tab('summary', 'Summary', null);
		Object.keys(CHECKS).forEach(function (id) {
			html += tab(id, CHECKS[id].label, results[id]);
		});
		tabsEl.innerHTML = html;
		Array.prototype.forEach.call(tabsEl.querySelectorAll('button'), function (b) {
			b.addEventListener('click', function () { show(b.getAttribute('data-tab')); });
		});
	}

	function tab(id, label, res) {
		// Badges say in words, for screen readers, what their number or symbol means.
		var badge = '';
		if (res && res.items) {
			var c = counts(res.items);
			if (c.error) badge = '<span class="b error">' + c.error + '<span class="sr"> ' + (c.error === 1 ? 'error' : 'errors') + '</span></span>';
			else if (c.warn) badge = '<span class="b warn">' + c.warn + '<span class="sr"> ' + (c.warn === 1 ? 'warning' : 'warnings') + '</span></span>';
			else badge = '<span class="b pass"><span aria-hidden="true">&#10003;</span><span class="sr"> passed</span></span>';
		} else if (res && res.running) {
			badge = '<span class="b run"><span aria-hidden="true">&hellip;</span><span class="sr"> running</span></span>';
		}
		var current = activeTab === id;
		return '<button type="button" data-tab="' + id + '" class="' + (current ? 'active' : '') + '"' + (current ? ' aria-current="true"' : '') + '>' + esc(label) + badge + '</button>';
	}

	function show(id) {
		activeTab = id;
		// A finding's preview can be open beside the panel, over the page the other tabs point at.
		if (id !== 'breakpoints') closePreview();
		if (id !== 'summary' && !results[id]) {
			runCheck(id);
		}
		renderTabs();
		render();
	}

	// Check id => promise of its results, while it runs.
	var running = {};

	function runCheck(id) {
		results[id] = { running: true };
		renderTabs();
		if (activeTab === id) render();
		var run = Promise.resolve()
			.then(function () { return CHECKS[id].run(); })
			.catch(function (e) { return { items: [item('error', 'Check failed: ' + e.message)] }; })
			.then(function (res) {
				// Re-run started a newer run of this check while this one ran: its results win.
				if (running[id] !== run) return running[id];
				delete running[id];
				if (res && res.items) res.items = sortItems(res.items);
				results[id] = res;
				renderTabs();
				if (activeTab === id || activeTab === 'summary') render();
				return res;
			});
		running[id] = run;
		return run;
	}

	// A check's results, running it only when it has none and is not running already.
	function ensureCheck(id) {
		if (running[id]) return running[id];
		return results[id] ? Promise.resolve(results[id]) : runCheck(id);
	}

	function runAll() {
		open('summary');
		return Promise.all(Object.keys(CHECKS).map(runCheck)).then(function () { render(); });
	}

	function render() {
		if (!body) return;
		if (activeTab === 'summary') return renderSummary();
		var res = results[activeTab];
		var html = '<div class="tab-head"><h2>' + esc(CHECKS[activeTab].label) + '</h2>' +
			'<button type="button" class="rerun" data-rerun="' + activeTab + '">Re-run</button>';
		if (activeTab === 'structure') html += '<button type="button" class="outline-toggle">Label headings on page</button>';
		if (activeTab === 'breakpoints') html += '<button type="button" class="preview-open">Open preview</button>';
		html += '<button type="button" class="copy-tab"' + (!res || res.running ? ' disabled' : '') + '>Copy for AI</button>';
		html += '</div>';
		if (!res || res.running) {
			html += '<p class="muted">Running&hellip;</p>';
		} else {
			html += renderItems(res.items);
		}
		body.innerHTML = html;
	}

	function renderItems(items) {
		state.items = items;
		return '<ul class="items">' + items.map(function (it, i) {
			var clickable = it.el || it.show ? ' clickable' : '';
			var style = it.indent ? ' style="padding-left:' + (10 + it.indent * 14) + 'px"' : '';
			return '<li class="item ' + it.level + clickable + (it.group ? ' group' : '') + '" data-i="' + i + '"' + style + '>' +
				'<span class="lvl">' + (it.level === 'warn' ? 'warning' : it.level) + '</span>' +
				// A finding that can be shown is a button, so it works from the keyboard too.
				'<div>' + (clickable
					? '<button type="button" class="t locate" title="' + (it.show ? 'Show in a preview' : 'Show on the page') + '">' + esc(it.text) + '</button>'
					: '<div class="t">' + esc(it.text) + '</div>') +
				(it.detail ? '<div class="d">' + esc(it.detail) + '</div>' : '') +
				(it.selector ? '<code>' + esc(it.selector) + '</code>' : '') +
				'</div></li>';
		}).join('') + '</ul>';
	}

	function renderSummary() {
		var html = '<div class="tab-head"><h2>Summary</h2></div>' +
			'<dl class="ctx"><dt>Page</dt><dd>' + esc(D.page.object) + '</dd>' +
			(WP
				? '<dt>Template</dt><dd><code>' + esc(D.page.template || 'unknown') + '</code></dd>' +
					'<dt>Environment</dt><dd>' + esc(D.env) + '</dd>'
				: '<dt>Built with</dt><dd>' + esc(platform() || 'unknown') + '</dd>') +
			'</dl>';
		var ran = Object.keys(CHECKS).filter(function (id) { return results[id]; });
		if (!ran.length) {
			html += '<p class="muted">Pick a tab to run one check, or run them all.</p><button type="button" class="primary run-all-inline">Run all checks</button>';
		} else {
			html += '<table class="sum"><thead><tr><th>Check</th><th>Errors</th><th>Warnings</th></tr></thead><tbody>';
			Object.keys(CHECKS).forEach(function (id) {
				var r = results[id];
				var c = r && r.items ? counts(r.items) : null;
				html += '<tr data-tab="' + id + '"><td>' + esc(CHECKS[id].label) + '</td>' +
					'<td class="' + (c && c.error ? 'error' : '') + '">' + (r ? (r.running ? '&hellip;' : c.error) : '-') + '</td>' +
					'<td class="' + (c && c.warn ? 'warn' : '') + '">' + (r ? (r.running ? '&hellip;' : c.warn) : '-') + '</td></tr>';
			});
			html += '</tbody></table>';
		}
		if (D.page.files.length) html += '<h3>Theme files rendered</h3><ul class="files">' + D.page.files.map(function (f) { return '<li><code>' + esc(f) + '</code></li>'; }).join('') + '</ul>';
		body.innerHTML = html;
	}

	function onBodyClick(e) {
		var t = e.target;
		if (t.closest('.run-all-inline')) return runAll();
		var rerun = t.closest('[data-rerun]');
		if (rerun) return runCheck(rerun.getAttribute('data-rerun'));
		if (t.closest('.outline-toggle')) return toggleOutline();
		if (t.closest('.preview-open')) return openPreview(D.breakpoints, 0.5, 1000);
		var copyBtn = t.closest('.copy-tab');
		if (copyBtn) return copyReport([activeTab], copyBtn, 'Copy for AI');
		var row = t.closest('tr[data-tab]');
		if (row) return show(row.getAttribute('data-tab'));
		var li = t.closest('.item.clickable');
		if (li) {
			var it = state.items[parseInt(li.getAttribute('data-i'), 10)];
			if (it && it.show) showInPreview(it.show);
			else if (it && it.el) highlight(it.el);
		}
	}

	function highlight(el) {
		el.scrollIntoView({ behavior: 'smooth', block: 'center' });
		setTimeout(function () {
			var old = document.getElementById('qa-kit-highlight');
			if (old) old.remove();
			var r = el.getBoundingClientRect();
			var box = document.createElement('div');
			box.id = 'qa-kit-highlight';
			box.style.cssText = 'position:absolute;z-index:2147483646;pointer-events:none;outline:3px solid #e11d48;outline-offset:2px;background:rgba(225,29,72,.12);transition:opacity .4s;' +
				'left:' + (r.left + scrollX) + 'px;top:' + (r.top + scrollY) + 'px;width:' + Math.max(r.width, 4) + 'px;height:' + Math.max(r.height, 4) + 'px';
			document.body.appendChild(box);
			setTimeout(function () { box.style.opacity = '0'; }, 2200);
			setTimeout(function () { box.remove(); }, 2700);
		}, 350);
	}

	var outlineOn = false;
	function toggleOutline() {
		outlineOn = !outlineOn;
		qsa('h1, h2, h3, h4, h5, h6').forEach(function (h) {
			var existing = h.querySelector(':scope > .qa-kit-hlabel');
			if (existing) existing.remove();
			if (outlineOn) {
				var tag = document.createElement('span');
				tag.className = 'qa-kit-hlabel';
				tag.textContent = h.tagName;
				tag.style.cssText = 'display:inline-block;margin-right:6px;padding:1px 5px;font:600 11px/1.4 monospace;color:#fff;background:#7c3aed;border-radius:3px;vertical-align:middle;';
				h.insertBefore(tag, h.firstChild);
			}
		});
		var btn = root.querySelector('.outline-toggle');
		if (btn) btn.textContent = outlineOn ? 'Hide heading labels' : 'Label headings on page';
	}

	var ZOOMS = [0.35, 0.5, 0.75, 1];

	// widths: the breakpoints to show. scale: the zoom to start at, from ZOOMS.
	// height: the height of each frame in px, before zoom.
	function openPreview(widths, scale, height) {
		closePreview();
		var wrap = document.createElement('div');
		wrap.className = 'preview';
		wrap.innerHTML = '<div class="preview-bar"><strong>Breakpoints</strong>' +
			'<label>Zoom <select class="zoom">' + ZOOMS.map(function (z) { return '<option value="' + z + '">' + z * 100 + '%</option>'; }).join('') + '</select></label>' +
			'<button type="button" class="preview-close">Close</button></div><div class="frames"></div>';
		var frames = wrap.querySelector('.frames');
		widths.forEach(function (w) {
			var fig = document.createElement('figure');
			fig.innerHTML = '<figcaption>' + w + 'px</figcaption><div class="fwrap"><iframe title="' + w + 'px preview" src="' + esc(frameUrl()) + '" width="' + w + '" height="' + height + '"></iframe></div>';
			frames.appendChild(fig);
		});
		function applyScale() {
			Array.prototype.forEach.call(frames.querySelectorAll('.fwrap'), function (fw, i) {
				var w = widths[i];
				fw.style.width = (w * scale) + 'px';
				fw.style.height = (height * scale) + 'px';
				fw.firstChild.style.transform = 'scale(' + scale + ')';
			});
		}
		applyScale();
		wrap.querySelector('.zoom').value = String(scale);
		wrap.querySelector('.zoom').addEventListener('change', function (e) { scale = parseFloat(e.target.value); applyScale(); });
		wrap.querySelector('.preview-close').addEventListener('click', closePreview);
		root.appendChild(wrap);
		return wrap;
	}

	function closePreview() {
		var p = root && root.querySelector('.preview');
		if (p) p.remove();
		spot = null;
	}

	// The preview opened from a finding: its elements, its one frame and what is outlined in it.
	var spot = null;

	// What each kind of finding calls its elements, and the measurement to give for one of them.
	var KINDS = {
		tap: {
			label: 'small tap targets',
			measure: function (el, r) { return Math.round(r.width) + 'x' + Math.round(r.height) + 'px'; }
		},
		text: {
			label: 'text elements under 12px',
			measure: function (el, r, win) { return Math.round(parseFloat(win.getComputedStyle(el).fontSize) * 10) / 10 + 'px text'; }
		},
		overflow: {
			label: 'elements past the right edge of the screen',
			measure: function (el, r, win) { return Math.round(r.width) + 'px wide, right edge at ' + Math.round(r.right + win.scrollX) + 'px'; }
		}
	};

	// Outlines a finding's elements in a live preview at the width they were found at. They can
	// look different on the page itself, or not be there at all (a mobile menu button).
	// show: { width, kind, paths }, with a kind from KINDS and paths from pathTo().
	function showInPreview(show) {
		var reuse = spot && spot.width === show.width && (!spot.ready || frameHref(spot.frame) === spot.href);
		if (!reuse) {
			// Short enough to fit under the bars, so only the page in the frame scrolls.
			var scale = fitZoom(show.width);
			var wrap = openPreview([show.width], scale, Math.round(Math.max(400, innerHeight - 160) / scale));
			wrap.querySelector('.preview-bar').insertAdjacentHTML('afterend', '<p class="preview-note" role="status">Loading&hellip;</p>');
			var s = spot = { width: show.width, scale: scale, wrap: wrap, frame: wrap.querySelector('iframe'), ready: false, href: '', marked: [] };
			dockPreview();
			frameReady(s.frame).then(function () {
				if (spot !== s) return; // Closed, or another preview opened.
				s.ready = true;
				s.href = frameHref(s.frame);
				outlineShown();
			});
		}
		spot.show = show;
		if (spot.ready) outlineShown();
	}

	// Following a link in the preview leaves the page the paths are for. Reading the address
	// throws when the link went to another site.
	function frameHref(f) {
		try { return f.contentWindow.location.href.split('#')[0]; } catch (e) { return ''; }
	}

	// Space for a frame in the window, less its padding and a scrollbar.
	function previewRoom(besidePanel) {
		return document.documentElement.clientWidth - (besidePanel ? panel.offsetWidth : 0) - 50;
	}

	// The largest zoom that fits beside the panel without shrinking the frame below the size of a
	// phone, or else the largest that fits in the window.
	function fitZoom(width) {
		var beside = ZOOMS.filter(function (z) { return width * z <= previewRoom(true) && (z === 1 || width * z >= 375); });
		var over = ZOOMS.filter(function (z) { return width * z <= previewRoom(false); });
		return beside.pop() || over.pop() || ZOOMS[0];
	}

	// Keeps a finding's preview beside the panel when there is room, so the next finding can be
	// picked from the list. Otherwise it covers the panel.
	function dockPreview() {
		if (!spot) return;
		var fits = spot.width * spot.scale <= previewRoom(true);
		spot.wrap.style.right = fits ? panel.offsetWidth + 'px' : '0';
	}

	function outlineShown() {
		var s = spot;
		var show = s.show;
		var win = s.frame.contentWindow;
		var doc = null;
		try { doc = win.document; } catch (e) { /* ignore */ }

		s.marked.forEach(function (el) {
			['outline', 'outline-offset', 'box-shadow'].forEach(function (p) { el.style.removeProperty(p); });
		});
		var els = s.marked = doc ? show.paths.map(function (p) { return doc.querySelector(p); }).filter(Boolean) : [];
		var note = s.wrap.querySelector('.preview-note');
		if (!els.length) {
			note.textContent = 'Not found in the preview. The page may have changed, so re-run the check.';
			return;
		}

		// Set on the elements, not drawn over them, so the outlines follow when a menu opens.
		// The white ring beside the red one keeps it visible on any background. An element that
		// overflows is outlined on the inside, because its outer edges can all be off screen.
		var px = 1 / s.scale; // One pixel after zoom.
		var overflow = show.kind === 'overflow';
		els.forEach(function (el) {
			el.style.setProperty('outline', 3 * px + 'px solid #e11d48', 'important');
			el.style.setProperty('outline-offset', (overflow ? -3 : 2) * px + 'px', 'important');
			el.style.setProperty('box-shadow', '0 0 0 ' + 2 * px + 'px #fff', 'important');
		});

		function scrollToEl(el) {
			// From the top, because nothing scrolls to an element in a fixed header, and many
			// headers hide on the way down.
			win.scrollTo({ top: 0, behavior: 'instant' });
			el.scrollIntoView({ behavior: 'instant', block: el.getBoundingClientRect().height > win.innerHeight ? 'start' : 'center' });
			// That can also pull an off-canvas menu into view sideways, which visitors cannot do.
			win.scrollTo({ left: 0, behavior: 'instant' });
			if (!overflow) return;
			// On a page that does scroll sideways, go to an element that starts past the right edge.
			var r = el.getBoundingClientRect();
			var edge = doc.documentElement.clientWidth;
			if (r.left > edge - 24) win.scrollTo({ left: Math.min(r.left, r.right - edge), behavior: 'instant' });
		}

		// Whether an element that was scrolled to can be seen: not hidden, clipped, off screen or
		// under something else. Looks at the middle of the part that is on screen.
		function canSee(el) {
			// Text that wraps has a box for each line, and the space around them is not the element.
			var r = Array.prototype.filter.call(el.getClientRects(), function (b) { return b.width && b.height; })[0];
			if (!r) return false;
			var hit = doc.elementFromPoint(
				(Math.max(r.left, 0) + Math.min(r.right, doc.documentElement.clientWidth)) / 2,
				(Math.max(r.top, 0) + Math.min(r.bottom, win.innerHeight)) / 2
			);
			return !!hit && el.contains(hit);
		}
		scrollToEl(els[0]);

		// A moment later, so a header that was hidden has slid back in.
		setTimeout(function () {
			if (spot !== s || s.show !== show) return; // Closed, or another finding picked.
			var seen = els.filter(function (el) {
				scrollToEl(el);
				return canSee(el);
			});
			var hidden = els.length - seen.length;
			scrollToEl(seen[0] || els[0]);

			var kind = KINDS[show.kind];
			var why = '';
			if (hidden) {
				why = (els.length > 1 ? ' ' + hidden + ' of these' : ' It') + ' can\'t be seen right now. ' + (overflow
					? 'Invisible or covered elements can still make the page scroll.'
					: 'To see anything in a menu or submenu, open the menu here.');
			}
			if (els.length === 1) {
				// What overflows is often a whole section, so its text says little.
				var name = overflow ? '' : (els[0].textContent.trim() || els[0].getAttribute('aria-label') || '').replace(/\s+/g, ' ').slice(0, 60);
				note.textContent = selectorFor(els[0]).split(' > ').pop() + (name ? ' "' + name + '"' : '') + ', ' +
					kind.measure(els[0], els[0].getBoundingClientRect(), win) + '.' + why;
			} else {
				note.textContent = els.length + ' ' + kind.label + ' outlined.' + why;
			}
		}, 500);
	}

	/* ------------------------------------------------------------------ */
	/* AI report                                                           */
	/* ------------------------------------------------------------------ */

	// ids: the checks to include. One id gives a report scoped to that tab.
	function buildReport(ids) {
		var scoped = ids.length === 1 ? CHECKS[ids[0]].label : '';
		var files = D.page.files; // Empty in web mode, and can be for a block theme.
		var lines = [];
		lines.push('# QA Kit report' + (scoped ? ': ' + scoped : ''));
		lines.push('');
		lines.push('- URL: ' + location.href);
		lines.push('- Page: ' + D.page.object);
		if (WP) {
			lines.push('- Template: `' + (D.page.template || 'unknown') + '`');
			lines.push('- Theme: ' + D.page.theme);
			lines.push('- Environment: ' + D.env);
		} else {
			lines.push('- Built with: ' + (platform() || 'unknown'));
		}
		lines.push('- Viewport when tested: ' + innerWidth + 'x' + innerHeight + ' @' + (devicePixelRatio || 1) + 'x');
		if (files.length) {
			lines.push('');
			lines.push('## Theme files that rendered this page');
			files.forEach(function (f) { lines.push('- `' + f + '`'); });
		}

		ids.forEach(function (id) {
			var r = results[id];
			if (!r || !r.items) return;
			var c = counts(r.items);
			lines.push('');
			lines.push('## ' + CHECKS[id].label + ' (' + c.error + ' errors, ' + c.warn + ' warnings)');
			var passes = 0;
			r.items.forEach(function (it) {
				if (it.outline) return;
				if (it.level === 'pass' && id !== 'seo') { passes++; return; }
				if (it.level === 'info' && !it.report) return;
				var line = '- [' + it.level + '] ' + it.text;
				if (it.detail) line += ' | ' + it.detail;
				if (it.selector) line += ' | `' + it.selector + '`';
				lines.push(line);
			});
			if (passes) lines.push('- ' + passes + ' checks passed');
			if (id === 'structure') {
				lines.push('');
				lines.push('Heading outline:');
				r.items.filter(function (i) { return i.outline; }).forEach(function (i) {
					lines.push(new Array(i.indent + 1).join('  ') + '- ' + i.text);
				});
			}
		});

		lines.push('');
		lines.push('---');
		lines.push('');
		if (WP) {
			lines.push(scoped
				? 'You are reviewing the ' + scoped + ' findings from an automated QA run on the WordPress page above. Other checks are not included.'
				: 'You are reviewing automated QA findings for the WordPress page above.');
			lines.push('');
			lines.push('1. For each error and warning, find the likely cause. ' + (files.length
				? 'Start with the theme files listed above, then check the rest of the theme (functions.php and its includes, CSS, JavaScript) and the active plugins.'
				: 'Check the theme (templates, functions.php and its includes, CSS, JavaScript) and the active plugins.') +
				' Give a specific fix: the file and code change, or the admin screen and setting to change.');
			lines.push('2. Mark anything that is expected on a ' + D.env + ' site, or is a false positive, and say why. These need no action.');
		} else {
			lines.push(scoped
				? 'You are reviewing the ' + scoped + ' findings from an automated QA run on the web page above. Other checks are not included. You have the page URL, not its source code.'
				: 'You are reviewing automated QA findings for the web page above. You have the page URL, not its source code.');
			lines.push('');
			lines.push('1. For each error and warning, give the likely cause and a specific fix: the HTML, CSS or JavaScript change, or where to change it in the platform that built the site (Webflow, Shopify, Squarespace...).');
			lines.push('2. Mark anything that is a false positive, or expected on a staging site, and say why. These need no action.');
		}
		lines.push('3. Sort the fixes into two lists, each in priority order: errors first, then warnings that affect users most.');
		lines.push(WP
			? '   - **I can fix:** the fixes you can make yourself with the files and tools you have, one line each.'
			: '   - **I can fix:** the fixes you can make yourself, if you do have the site\'s code or access to the platform that built it, one line each.');
		lines.push('   - **For you to do:** a checklist of everything else, one action per line, saying where to make it' +
			(WP ? ' (often content, media or plugin settings in the WordPress admin)' : '') +
			'. End it with any items marked "Needs manual review" and anything else these automated checks cannot catch that is worth testing by hand on this page.');
		lines.push('4. Finish by offering to make the fixes in your list, so the developer can reply "yes" to all of them or name the ones they want. Do not edit any files before they answer. If you cannot make any of the fixes, leave out that list and the offer.');
		return lines.join('\n');
	}

	function copyFullReport() {
		return copyReport(Object.keys(CHECKS), root.querySelector('.report'), 'Copy full report for AI');
	}

	// Runs the checks that have no results yet (waiting for any already running), then
	// copies their report.
	function copyReport(ids, btn, label) {
		var waited = ids.some(function (id) { return !results[id] || results[id].running; });
		if (waited) btn.textContent = 'Running checks…';
		return Promise.all(ids.map(ensureCheck)).then(function () {
			var report = buildReport(ids);
			return copyText(report).then(function () {
				btn.textContent = 'Copied!';
			}, function () {
				// Browsers only let a page copy shortly after a click. When the checks took
				// that long, the next click copies straight away.
				if (waited) {
					btn.textContent = 'Checks done: click to copy';
					return true;
				}
				btn.textContent = 'Copy failed: select the text below';
				var old = body.querySelector('.report-text');
				if (old) old.remove();
				body.querySelector('.tab-head').insertAdjacentHTML('afterend', '<textarea class="report-text" readonly>' + esc(report) + '</textarea>');
			});
		}).then(function (keep) {
			if (!keep) setTimeout(function () { btn.textContent = label; }, 2500);
		});
	}

	/* ------------------------------------------------------------------ */
	/* Admin bar wiring and start-up                                       */
	/* ------------------------------------------------------------------ */

	function toggle() {
		return panel && panel.classList.contains('open') ? close() : open();
	}

	document.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('#wp-admin-bar-qa-kit > a, #wp-admin-bar-qa-kit .ab-submenu a');
		if (!a) return;
		var href = a.getAttribute('href') || '';
		if (href.indexOf('#qa-kit') !== 0) return;
		e.preventDefault();
		var id = href.replace('#qa-kit', '').replace(/^-/, '');
		if (!id) return toggle();
		if (id === 'all') return runAll();
		if (id === 'report') { open('summary'); return copyFullReport(); }
		if (id === 'breakpoints') { open('breakpoints'); return; }
		open(id);
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && panel && panel.classList.contains('open')) close();
	});

	// The bookmarklet calls toggle() on a second click. A script driving a browser can run
	// every check with runAll() and read the markdown report with report().
	window.qaKit = {
		toggle: toggle,
		runAll: runAll,
		report: function () { return buildReport(Object.keys(CHECKS)); }
	};

	if (!WP) {
		captureErrors();
		open();
	}
})();
