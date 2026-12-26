/*!
 * Tallyho Form Tracking: click IDs (formerly Trace IDs).
 *
 * Static file, configured by window.tallyhoClickIds (same for every visitor),
 * so it is safe to cache. Captures click IDs from the URL into first-party
 * cookies, fills Gravity Forms click ID fields, and optionally appends click
 * IDs to HighLevel iframes.
 *
 * Global Privacy Control is checked on every use, never cached, since a visitor
 * can change the setting mid-session. Opted-out visitors get nothing stored,
 * earlier cookies removed, fields blanked, iframes untouched. Do Not Track is
 * deliberately not honored.
 */
(function () {
	'use strict';

	var config = window.tallyhoClickIds || {};
	var trackers = config.trackers || [];
	if (!trackers.length) { return; }

	// HighLevel's own domains, plus its embed path on any other domain, since
	// agencies serve these embeds from white-label domains.
	var HL_DOMAINS = ['gohighlevel.com', 'leadconnectorhq.com', 'msgsndr.com'];
	var HL_PATH = /^\/widget\/(form|survey|quiz|booking|bookings|group)\/[A-Za-z0-9_-]+/;

	// Global Privacy Control only; Do Not Track is deliberately not honored.
	// Read directly rather than through window.isTrackingOptOut, which another
	// plugin may define to include DNT.
	function optedOut() {
		try {
			return window.navigator.globalPrivacyControl === true;
		} catch (e) {
			return false;
		}
	}

	// A malformed %-sequence must not throw and halt the whole script.
	function safeDecode(s) {
		try { return decodeURIComponent(s); } catch (e) { return s; }
	}
	function getParam(name) {
		var m = new RegExp('[?&]' + name + '=([^&#]*)').exec(window.location.search);
		return m ? safeDecode(m[1].replace(/\+/g, ' ')) : null;
	}
	function readCookie(name) {
		var m = document.cookie.match('(^|;)\\s*' + name + '\\s*=\\s*([^;]+)');
		return m ? safeDecode(m[m.length - 1]) : null;
	}
	// Falls back to the unprefixed cookie Trace IDs used before 1.5.3.
	function getCookie(t) {
		return readCookie(t.cookie) || readCookie(t.param);
	}
	function setCookie(name, val, days) {
		var exp = new Date(Date.now() + days * 864e5).toUTCString();
		document.cookie = name + '=' + encodeURIComponent(val) + '; expires=' + exp + '; path=/; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
	}
	function deleteCookie(name) {
		document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; SameSite=Lax';
	}
	// This script may run after DOMContentLoaded (e.g. a delay-JS plugin).
	function onReady(fn) {
		if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
		else { fn(); }
	}

	// Capture URL params into cookies. With GPC on, store nothing and
	// remove our cookies from earlier visits. The legacy unprefixed cookie is
	// left alone because other plugins (e.g. HandL) may own it.
	function capture() {
		var out = optedOut();
		trackers.forEach(function (t) {
			if (out) { deleteCookie(t.cookie); return; }
			var val = getParam(t.param);
			if (val) { setCookie(t.cookie, val, t.expiry); }
		});
	}

	// Always writes, even when empty, so a value baked into cached HTML is
	// never submitted by another visitor.
	function populateFields() {
		var out = optedOut();
		trackers.forEach(function (t) {
			var stored = out ? '' : (getCookie(t) || '');
			var els = document.querySelectorAll('input[data-trace-param="' + t.param + '"]');
			for (var i = 0; i < els.length; i++) { els[i].value = stored; }
		});
	}

	function isHLSrc(src) {
		if (!src || src === 'about:blank') { return false; }
		try {
			var url = new URL(src, window.location.href);
			var host = url.hostname;
			return HL_PATH.test(url.pathname) || HL_DOMAINS.some(function (d) {
				return host === d || host.slice(-(d.length + 1)) === '.' + d;
			});
		} catch (e) { return false; }
	}

	// Checks src, data-lazy-src (WP Rocket) and data-src so lazy-loaded
	// iframes are handled before the lazy loader swaps the attribute to src.
	function hlAttr(el) {
		var attrs = ['src', 'data-lazy-src', 'data-src'];
		for (var i = 0; i < attrs.length; i++) {
			if (isHLSrc(el.getAttribute(attrs[i]))) { return attrs[i]; }
		}
		return null;
	}

	function tagIframe(el) {
		if (el.tagName !== 'IFRAME' || optedOut()) { return; }
		var attr = hlAttr(el);
		if (!attr) { return; }
		var src = el.getAttribute(attr);
		var parts = [];
		trackers.forEach(function (t) {
			if (src.indexOf(t.param + '=') !== -1) { return; }
			var val = getCookie(t);
			if (val) { parts.push(encodeURIComponent(t.param) + '=' + encodeURIComponent(val)); }
		});
		if (!parts.length) { return; }
		el.setAttribute(attr, src + (src.indexOf('?') !== -1 ? '&' : '?') + parts.join('&'));
	}

	function tagIframes(root) {
		var els = (root || document).querySelectorAll('iframe');
		for (var i = 0; i < els.length; i++) { tagIframe(els[i]); }
	}

	capture();

	onReady(function () {
		populateFields();
		// GF fires gform_post_render through jQuery, which a native listener never sees.
		if (window.jQuery) { window.jQuery(document).on('gform_post_render', populateFields); }
	});
	// Native equivalent, GF 2.9+.
	document.addEventListener('gform/post_render', populateFields);

	if (config.highlevel) {
		onReady(function () { tagIframes(document); });
		// Catch iframes injected after page load (page builders, lazy rendering).
		if (typeof window.MutationObserver === 'function') {
			new window.MutationObserver(function (mutations) {
				mutations.forEach(function (m) {
					for (var i = 0; i < m.addedNodes.length; i++) {
						var node = m.addedNodes[i];
						if (node.nodeType !== 1) { continue; }
						if (node.tagName === 'IFRAME') { tagIframe(node); }
						else if (node.querySelectorAll) { tagIframes(node); }
					}
				});
			}).observe(document.documentElement, { childList: true, subtree: true });
		}
	}

	// Small surface for testing and other LifeX integrations.
	window.tallyho = window.tallyho || {};
	window.tallyho.clickIds = { populate: populateFields, tagIframes: tagIframes };
})();
