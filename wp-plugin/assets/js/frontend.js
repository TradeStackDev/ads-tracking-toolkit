/**
 * Ads Tracking Toolkit — thin browser script.
 *
 * Fires Meta Pixel ViewContent / Purchase events with the same event_id the
 * server uses (so Meta deduplicates browser + Conversions API events), triggers
 * the Google Ads purchase conversion + GA4/GTM dataLayer push, and posts the
 * Purchase to the WordPress REST endpoint as a fallback. The event server
 * deduplicates repeated event_ids, so double delivery is safe.
 */
(function () {
	'use strict';

	var config = window.ATT_CONFIG || {};
	var page = config.page || null;
	if (!page) {
		return;
	}

	function log() {
		if (config.debug && window.console && typeof window.console.log === 'function') {
			var args = Array.prototype.slice.call(arguments);
			window.console.log.apply(window.console, ['[ATT]'].concat(args));
		}
	}

	function readCookie(name) {
		var escaped = name.replace(/([.*+?^${}()|[\]\\])/g, '\\$1');
		var match = document.cookie.match(new RegExp('(?:^|; )' + escaped + '=([^;]*)'));
		return match ? decodeURIComponent(match[1]) : '';
	}

	function sessionGet(key) {
		try {
			return window.sessionStorage.getItem(key);
		} catch (e) {
			return null;
		}
	}

	function sessionSet(key, value) {
		try {
			window.sessionStorage.setItem(key, value);
		} catch (e) {
			/* storage unavailable (private mode) — ignore */
		}
	}

	function toNumber(value, fallback) {
		var n = Number(value);
		return isFinite(n) ? n : fallback;
	}

	var custom = page.customData || {};
	var contentIds = Array.isArray(custom.content_ids) ? custom.content_ids.map(String) : [];
	var contents = Array.isArray(custom.contents)
		? custom.contents.map(function (item) {
				var entry = {
					id: String(item.id),
					quantity: Math.max(1, toNumber(item.quantity, 1)),
					item_price: toNumber(item.item_price, 0)
				};
				if (item.title) {
					entry.title = String(item.title);
				}
				return entry;
			})
		: [];
	var value = toNumber(custom.value, 0);
	var currency = custom.currency || 'USD';
	var numItems = toNumber(custom.num_items, 0);

	function firePixel(eventName, params, eventId) {
		if (!config.enableMetaPixel || typeof window.fbq !== 'function') {
			return;
		}
		if (eventId) {
			window.fbq('track', eventName, params, { eventID: eventId });
		} else {
			window.fbq('track', eventName, params);
		}
		log('pixel', eventName, eventId, params);
	}

	if (page.type === 'view_content') {
		firePixel(
			'ViewContent',
			{
				content_ids: contentIds,
				content_name: custom.content_name || undefined,
				content_type: custom.content_type || 'product',
				contents: contents,
				value: value,
				currency: currency
			},
			page.eventId
		);
		return;
	}

	if (page.type !== 'purchase') {
		return;
	}

	var orderId = String(page.orderId || custom.order_id || '');

	firePixel(
		'Purchase',
		{
			value: value,
			currency: currency,
			content_ids: contentIds,
			content_type: custom.content_type || 'product',
			contents: contents,
			num_items: numItems,
			order_id: orderId
		},
		page.eventId
	);

	// Google Ads browser conversion — once per order per session.
	var gadsKey = 'att_gads_' + page.eventId;
	if (
		config.enableGoogleTag &&
		config.googleConversionId &&
		config.googleConversionLabel &&
		typeof window.gtag === 'function' &&
		!sessionGet(gadsKey)
	) {
		window.gtag('event', 'conversion', {
			send_to: config.googleConversionId + '/' + config.googleConversionLabel,
			value: value,
			currency: currency,
			transaction_id: orderId
		});
		sessionSet(gadsKey, '1');
		log('google conversion', orderId);
	}

	// GA4 / GTM dataLayer purchase push — once per order per session.
	var dlKey = 'att_dl_' + page.eventId;
	if (!sessionGet(dlKey)) {
		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push({
			event: 'purchase',
			event_id: page.eventId,
			ecommerce: {
				transaction_id: orderId,
				value: value,
				currency: currency,
				items: contents.map(function (item) {
					return {
						item_id: item.id,
						item_name: item.title || item.id,
						price: item.item_price,
						quantity: item.quantity
					};
				})
			}
		});
		sessionSet(dlKey, '1');
	}

	// Server-side REST fallback — uses the identical event_id so the event server
	// deduplicates if the WooCommerce payment hook already delivered this Purchase.
	if (!config.restUrl) {
		return;
	}

	var user = page.userData || {};
	var gclid = '';
	try {
		var params = new URLSearchParams(window.location.search);
		gclid = params.get('gclid') || '';
	} catch (e) {
		gclid = '';
	}
	if (!gclid) {
		gclid = readCookie('_gcl_aw');
		if (gclid.indexOf('.') !== -1) {
			gclid = gclid.split('.').pop();
		}
	}

	var payload = {
		event_name: 'Purchase',
		event_id: page.eventId,
		event_source_url: window.location.href,
		order_id: orderId,
		user_data: {
			email: user.email || '',
			phone: user.phone || '',
			first_name: user.first_name || '',
			last_name: user.last_name || '',
			city: user.city || '',
			state: user.state || '',
			zip: user.zip || '',
			country: user.country || '',
			external_id: user.external_id || '',
			fbp: readCookie('_fbp'),
			fbc: readCookie('_fbc'),
			gclid: gclid
		},
		custom_data: {
			currency: currency,
			value: value,
			order_id: orderId,
			contents: contents,
			content_ids: contentIds,
			content_type: custom.content_type || 'product',
			num_items: numItems
		}
	};

	var headers = { 'Content-Type': 'application/json' };
	if (config.nonce) {
		headers['X-WP-Nonce'] = config.nonce;
	}

	try {
		var request = window.fetch(config.restUrl, {
			method: 'POST',
			headers: headers,
			credentials: 'same-origin',
			keepalive: true,
			body: JSON.stringify(payload)
		});
		if (request && typeof request.then === 'function') {
			request
				.then(function (response) {
					return response.json().catch(function () {
						return null;
					});
				})
				.then(function (body) {
					log('purchase REST fallback', body);
				})
				.catch(function (error) {
					log('purchase REST fallback failed', error);
				});
		}
	} catch (e) {
		log('purchase REST fallback threw', e);
	}
})();
