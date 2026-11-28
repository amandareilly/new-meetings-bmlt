/**
 * New Meetings BMLT: the meeting details popup.
 *
 * A list printed with the popup on carries its meetings as JSON in script.new-meetings-popup-data, and each
 * meeting name has data-nm-meeting="<id>" (a link to the details page, or a button when there is none).
 * Clicking it opens a popup built here with textContent only; every URL is checked again before use.
 * A modified click (new tab, new window) still follows the link. Escape, the close button or a click
 * outside the card closes it, and focus goes back to the name that opened it.
 */
(function () {
	'use strict';

	var L = window.NewMeetingsPopup || {};
	var label = function (key, fallback) {
		return typeof L[key] === 'string' && L[key] !== '' ? L[key] : fallback;
	};
	var cache = typeof WeakMap === 'function' ? new WeakMap() : null;
	var current = null;
	var seq = 0;

	function meetingsFor(list) {
		if (cache && cache.has(list)) {
			return cache.get(list);
		}
		var data = {};
		var block = list.querySelector('script.new-meetings-popup-data');
		if (block) {
			try {
				data = JSON.parse(block.textContent || '{}') || {};
			} catch (e) {
				data = {};
			}
		}
		if (cache) {
			cache.set(list, data);
		}
		return data;
	}

	function safeUrl(value, protocols) {
		if (typeof value !== 'string' || value === '') {
			return '';
		}
		try {
			var url = new URL(value, window.location.href);
			return protocols.indexOf(url.protocol) === -1 ? '' : url.href;
		} catch (e) {
			return '';
		}
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (typeof text === 'string' && text !== '') {
			node.textContent = text;
		}
		return node;
	}

	function action(href, text, className, external) {
		var a = el('a', 'nm-popup-action ' + className, text);
		a.href = href;
		if (external) {
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.appendChild(el('span', 'nm-popup-sr', ' ' + label('newTab', '(opens in a new tab)')));
		}
		return a;
	}

	function build(m) {
		var id = 'nm-popup-title-' + (++seq);
		var root = el('div', 'nm-popup-root');
		var backdrop = el('div', 'nm-popup-backdrop');
		var card = el('div', 'nm-popup');
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-modal', 'true');
		card.setAttribute('aria-labelledby', id);
		card.tabIndex = -1;

		var close = el('button', 'nm-popup-close');
		close.type = 'button';
		close.setAttribute('aria-label', label('close', 'Close'));
		close.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>';
		card.appendChild(close);

		var head = el('div', 'nm-popup-head');
		if (m.since) {
			head.appendChild(el('p', 'nm-popup-badge', m.since));
		}
		var title = el('h2', 'nm-popup-title', m.name || '');
		title.id = id;
		head.appendChild(title);
		if (m.when) {
			head.appendChild(el('p', 'nm-popup-when', m.when));
		}
		if (m.area) {
			head.appendChild(el('p', 'nm-popup-area', m.area));
		}
		card.appendChild(head);

		var address = Array.isArray(m.address) ? m.address : [];
		if (m.place || address.length || m.info) {
			var where = el('div', 'nm-popup-section nm-popup-location');
			if (m.place) {
				where.appendChild(el('p', 'nm-popup-place', m.place));
			}
			if (address.length) {
				var addr = el('p', 'nm-popup-address');
				address.forEach(function (line, i) {
					if (i > 0) {
						addr.appendChild(document.createElement('br'));
					}
					addr.appendChild(document.createTextNode(String(line)));
				});
				where.appendChild(addr);
			}
			if (m.info) {
				where.appendChild(el('p', 'nm-popup-info', m.info));
			}
			card.appendChild(where);
		}

		var virtual = safeUrl(m.virtual, ['https:', 'http:']);
		var phone = typeof m.phone === 'string' ? m.phone.replace(/[^0-9+,#*]/g, '') : '';
		if (virtual || phone || m.virtual_info) {
			var online = el('div', 'nm-popup-section nm-popup-online');
			online.appendChild(el('p', 'nm-popup-label', label('virtual', 'Online meeting')));
			if (m.virtual_info) {
				online.appendChild(el('p', 'nm-popup-info', m.virtual_info));
			}
			if (m.phone) {
				online.appendChild(el('p', 'nm-popup-phone', m.phone));
			}
			card.appendChild(online);
		}

		if (m.comments) {
			card.appendChild(el('p', 'nm-popup-section nm-popup-comments', m.comments));
		}

		var actions = el('div', 'nm-popup-actions');
		var directions = safeUrl(m.directions, ['https:']);
		if (virtual) {
			actions.appendChild(action(virtual, label('join', 'Join online'), 'nm-popup-primary', true));
		}
		if (directions) {
			actions.appendChild(action(directions, label('directions', 'Get directions'), virtual ? 'nm-popup-secondary' : 'nm-popup-primary', true));
		}
		if (phone) {
			actions.appendChild(action('tel:' + phone, label('phone', 'Join by phone'), 'nm-popup-secondary', false));
		}
		var details = safeUrl(m.details, ['https:', 'http:']);
		if (details) {
			actions.appendChild(action(details, label('details', 'Full meeting details'), 'nm-popup-link', false));
		}
		if (actions.childNodes.length) {
			card.appendChild(actions);
		}

		root.appendChild(backdrop);
		root.appendChild(card);
		return { root: root, card: card, close: close, backdrop: backdrop };
	}

	function focusable(card) {
		return Array.prototype.filter.call(
			card.querySelectorAll('a[href], button:not([disabled])'),
			function (n) {
				return n.offsetParent !== null || n === document.activeElement;
			}
		);
	}

	function onKey(e) {
		if (!current) {
			return;
		}
		if (e.key === 'Escape' || e.key === 'Esc') {
			e.preventDefault();
			closePopup();
			return;
		}
		if (e.key !== 'Tab') {
			return;
		}
		var items = focusable(current.card);
		if (!items.length) {
			e.preventDefault();
			current.card.focus();
			return;
		}
		var first = items[0];
		var last = items[items.length - 1];
		if (e.shiftKey && (document.activeElement === first || document.activeElement === current.card)) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && document.activeElement === last) {
			e.preventDefault();
			first.focus();
		}
	}

	function setInert(on, keep) {
		Array.prototype.forEach.call(document.body.children, function (child) {
			if (child === keep || child.tagName === 'SCRIPT') {
				return;
			}
			if (on) {
				if (!child.hasAttribute('inert')) {
					child.setAttribute('inert', '');
					child.setAttribute('data-nm-inert', '');
				}
			} else if (child.hasAttribute('data-nm-inert')) {
				child.removeAttribute('inert');
				child.removeAttribute('data-nm-inert');
			}
		});
	}

	function reducedMotion() {
		return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	}

	function openPopup(meeting, opener) {
		if (current) {
			closePopup(true);
		}
		var p = build(meeting);
		p.opener = opener;
		p.overflow = document.documentElement.style.overflow;
		document.body.appendChild(p.root);
		document.documentElement.style.overflow = 'hidden';
		setInert(true, p.root);
		p.close.addEventListener('click', function () {
			closePopup();
		});
		p.backdrop.addEventListener('click', function () {
			closePopup();
		});
		document.addEventListener('keydown', onKey, true);
		current = p;
		// The next frame, so the opening transition runs.
		window.requestAnimationFrame(function () {
			p.root.classList.add('is-open');
			p.card.focus({ preventScroll: true });
		});
	}

	function closePopup(instant) {
		if (!current) {
			return;
		}
		var p = current;
		current = null;
		document.removeEventListener('keydown', onKey, true);
		setInert(false);
		document.documentElement.style.overflow = p.overflow;
		var done = function () {
			if (p.root.parentNode) {
				p.root.parentNode.removeChild(p.root);
			}
		};
		if (instant || reducedMotion()) {
			done();
		} else {
			p.root.classList.remove('is-open');
			p.root.classList.add('is-closing');
			window.setTimeout(done, 200);
		}
		if (p.opener && document.contains(p.opener) && typeof p.opener.focus === 'function') {
			p.opener.focus({ preventScroll: true });
		}
	}

	document.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
			return;
		}
		var opener = e.target && e.target.closest ? e.target.closest('[data-nm-meeting]') : null;
		var list = opener ? opener.closest('.new-meetings') : null;
		if (!list) {
			return;
		}
		var meeting = meetingsFor(list)[opener.getAttribute('data-nm-meeting')];
		if (!meeting || typeof meeting !== 'object') {
			return; // No data: a link follows its href, as without the popup.
		}
		e.preventDefault();
		openPopup(meeting, opener);
	});
})();
