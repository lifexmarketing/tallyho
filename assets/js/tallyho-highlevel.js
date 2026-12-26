/*!
 * Tallyho Form Tracking: HighLevel iframe forms.
 *
 * Static file, configured by window.tallyhoHighLevel (same for every visitor),
 * so it is safe to cache. Loaded after tallyho.js, only when the option is on.
 *
 * When HighLevel accepts a form submission, the form's iframe posts two
 * messages to this page:
 *   ["set-sticky-contacts", "_ud", <contact details>, <location>, <contact>]
 *   ["set-sticky-contacts", "embedded_iframe_<id>", <id>, <location>, <contact>]
 * Only the second is used. The first holds personal data and is never read
 * past its name. HighLevel doesn't document these messages, so if tracking
 * stops on every site at once, check them first.
 *
 * Forms are recognized by the iframe's /widget/form/<id> path, not its domain,
 * so white-label domains work without any setup. Calendars post the same
 * message but use a different path, so they are ignored.
 *
 * A form set to redirect sends the visitor away right after its message, which
 * could cut GTM's tags off. The conversion is therefore kept in sessionStorage
 * and held briefly: if the page is still here it is pushed here, otherwise the
 * next page pushes it. Both use the same event_id, so it can't be sent twice.
 */
(function () {
	'use strict';

	var config = window.tallyhoHighLevel || {};
	var names = config.forms || {};
	var PENDING_KEY = 'tallyho_hl_pending';
	var PENDING_TTL = 120000; // Same 2 minutes as the Gravity Forms redirect cookie.
	var HOLD_MS = 1500;       // Time for a redirect to start.
	var LEAVING_MS = 10000;   // If a started navigation never finishes, push here after all.
	var REPEAT_MS = 10000;    // A second message from the same form this soon is the same submission.
	var FORM_PATH = /^\/widget\/form\/([A-Za-z0-9_-]{6,64})\/?$/;

	var lastSeen = {};
	var held = null;
	var timer = null;

	function optedOut() {
		try { return window.navigator.globalPrivacyControl === true; } catch (e) { return false; }
	}

	function send(data) {
		return !!(window.tallyho && typeof window.tallyho.push === 'function' && window.tallyho.push(data));
	}

	function formId(el) {
		try {
			var m = FORM_PATH.exec(new URL(el.getAttribute('src') || '', window.location.href).pathname);
			return m ? m[1] : '';
		} catch (e) { return ''; }
	}

	// The browser sets event.source, so a message can't claim to come from an
	// iframe it didn't come from. The origin isn't compared with the src,
	// since a white-label domain may redirect to another host.
	function senderIframe(source) {
		if (!source) { return null; }
		var els = document.getElementsByTagName('iframe');
		for (var i = 0; i < els.length; i++) {
			if (els[i].contentWindow === source) { return els[i]; }
		}
		return null;
	}

	function isSuccess(d) {
		return Array.isArray(d) && d[0] === 'set-sticky-contacts' && typeof d[1] === 'string' && d[1].indexOf('embedded_iframe_') === 0;
	}

	// HighLevel's message has no submission ID, so make one.
	function newId() {
		var out = Date.now().toString(36);
		try {
			var b = window.crypto.getRandomValues(new Uint8Array(8));
			for (var i = 0; i < b.length; i++) { out += ('0' + b[i].toString(16)).slice(-2); }
		} catch (e) {
			out += Math.random().toString(36).slice(2, 12) + 'x';
		}
		return out;
	}

	function store(data) {
		try {
			window.sessionStorage.setItem(PENDING_KEY, JSON.stringify({ at: Date.now(), data: data }));
			return true;
		} catch (e) { return false; }
	}

	function clearStored() {
		try { window.sessionStorage.removeItem(PENDING_KEY); } catch (e) { /* nothing stored */ }
	}

	function release() {
		window.clearTimeout(timer);
		if (!held) { return; }
		var data = held;
		held = null;
		clearStored();
		send(data);
	}

	// A conversion the previous page was holding when it was left.
	function sendStored() {
		var raw = null;
		try { raw = window.sessionStorage.getItem(PENDING_KEY); } catch (e) { return; }
		if (!raw) { return; }
		// Delete first, whatever happens next, so it can never fire twice.
		clearStored();
		try {
			var p = JSON.parse(raw);
			var age = Date.now() - p.at;
			if (p.data && age >= 0 && age <= PENDING_TTL) {
				p.data.delivery = 'redirect';
				send(p.data);
			}
		} catch (e) { /* unreadable: ignore */ }
	}

	function onMessage(e) {
		if (!isSuccess(e.data)) { return; }
		var el = senderIframe(e.source);
		var id = el ? formId(el) : '';
		if (!id) { return; }

		var now = Date.now();
		if (lastSeen[id] && now - lastSeen[id] < REPEAT_MS) { return; }
		lastSeen[id] = now;

		// Another form was still being held: send it before replacing it.
		release();

		var data = {
			source: 'highlevel',
			site: config.site || '',
			form_id: id,
			entry_id: newId(),
			form_title: (el.getAttribute('data-form-name') || el.getAttribute('title') || '').replace(/\s+/g, ' ').trim().slice(0, 100),
			conversion_name: Object.prototype.hasOwnProperty.call(names, id) ? String(names[id]) : '',
			delivery: 'iframe',
			meta_handled_by: ''
		};

		// Store nothing for opted-out visitors; push() logs the skip. If
		// storage is blocked there is nothing to hand to the next page.
		if (optedOut() || !store(data)) {
			clearStored();
			send(data);
			return;
		}
		held = data;
		timer = window.setTimeout(release, HOLD_MS);
	}

	window.addEventListener('message', onMessage);

	// Leaving: let the next page send it. Some links (mailto:, downloads) fire
	// this without leaving, so still push here if the page is around later.
	window.addEventListener('beforeunload', function () {
		if (!held) { return; }
		window.clearTimeout(timer);
		timer = window.setTimeout(release, LEAVING_MS);
	});

	sendStored();
})();
