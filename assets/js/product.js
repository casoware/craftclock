/**
 * Product page: when more units are chosen than are ready to ship, the stock text says so. The availability banner follows
 * the chosen variation and quantity.
 *
 * window.cwccProducts has, by product or variation id, the number of ready units and the text to show beyond it.
 * window.cwccBanners has, by product id: "covers", whether the banner replaces the stock text; "start", the state before
 * anything is chosen; "looks", icon and lines by state; and "items", by product or variation id: "state"; "ready", with the
 * state "beyond" that number and a "note" why; and "keeps_line", when the stock text says something of its own.
 */
(function () {
	'use strict';

	var items = window.cwccProducts || {};
	var banners = window.cwccBanners || {};
	var STOCK = '.stock, .wc-block-components-product-stock-indicator';
	var ROW = 'tr, .wp-block-woocommerce-add-to-cart-with-options-grouped-product-item';

	function update(element, item, quantity) {
		var node = element && element.firstChild;

		if (!node || node.nodeType !== 3) {
			return;
		}

		// Change the text node and never replace it: the blocks keep writing to the same node.
		if (element.cwccText !== undefined && node.data === element.cwccText) {
			node.data = element.cwccOriginal;
		}
		element.cwccText = undefined;

		// Without a text of its own the stock text still goes: it is not true for this many.
		if (item && quantity && parseFloat(quantity.value) > item.ready) {
			element.cwccOriginal = node.data;
			element.cwccText = item.text;
			element.setAttribute('aria-live', 'polite');
			element.style.whiteSpace = 'pre-line';
			node.data = item.text;
		}
	}

	function getBanners(productId) {
		return Array.prototype.slice.call(document.querySelectorAll('.cwcc-banner[data-product="' + parseInt(productId, 10) + '"]'));
	}

	function showState(element, look, state, note) {
		var text = element.querySelector('.cwcc-banner-text');
		var icon = element.querySelector('.cwcc-banner-icon');
		var shown = element.cwccShown === undefined ? element.getAttribute('data-state') + '\n' : element.cwccShown;

		element.cwccShown = state + '\n' + note;
		if (shown === element.cwccShown || !text || !icon) {
			return; // Nothing changes, and nothing is announced.
		}

		element.className = element.className.replace(/ cwcc-banner-(in-stock|made-to-order|mixed|out-of-stock)/g, '');
		element.hidden = !look;
		if (look) {
			element.className += ' cwcc-banner-' + state.replace(/_/g, '-');
			icon.textContent = look.icon;
		}
		text.textContent = '';
		(look ? look.lines.concat(note || []) : []).forEach(function (line, i) {
			var span = document.createElement('span');
			span.textContent = line;
			text.appendChild(document.createTextNode(i ? ' ' : ''));
			text.appendChild(span);
		});
	}

	/** ID of the chosen variation, or of a product without variations. Empty while a choice is missing. */
	function getChosenId(form, product, variation) {
		if (!variation) {
			return product ? product.value : '';
		}
		// The blocks leave the variation in its field when a choice is cleared.
		return Array.prototype.some.call(form.querySelectorAll('[name^="attribute_"]'), function (field) {
			return !field.value;
		}) ? '' : variation.value;
	}

	/** Whether the variation form waits for the chosen variation. Until then nothing is chosen, but the choice was not cleared either. */
	function isLoading(form) {
		return !!window.jQuery && !!window.jQuery(form).data('blockUI.isBlocked');
	}

	function updateBanners(form, line, productId, id, quantity) {
		var data = banners[productId];
		var item = data && (parseInt(id, 10) ? data.items[id] : { state: data.start, keeps_line: true });
		var isBeyond = item && item.ready && quantity && parseFloat(quantity.value) > item.ready;
		var state = item ? (isBeyond ? item.beyond : item.state) : '';
		var look = data && data.looks[state];
		// The stock text can be newer than this page. What it says about an item that is not in stock always stays.
		var isCovered = !!look && data.covers && !item.keeps_line && (!line || !/out-of-stock|on-backorder/.test(line.className));

		if (!data || (!parseInt(id, 10) && isLoading(form))) {
			return;
		}
		if (line) {
			(line.closest('p') || line).classList.toggle('cwcc-covered', isCovered); // Themes put a label in front of the text.
		}
		getBanners(productId).forEach(function (element) {
			element.classList.toggle('cwcc-banner-covers', isCovered);
			showState(element, look, state, (isBeyond && item.note) || '');
		});
	}

	function updateForm(form) {
		var rows = form.querySelectorAll('input[name^="quantity["]');
		var variation = form.querySelector('input[name="variation_id"]');
		var product = form.querySelector('[name="add-to-cart"]');
		var quantity = form.querySelector('input[name="quantity"]');
		var id = getChosenId(form, product, variation);
		var line;

		if (rows.length) {
			// A grouped product: each row has a product, a quantity and a stock text of its own.
			Array.prototype.forEach.call(rows, function (quantity) {
				var row = quantity.closest(ROW);
				update(row && row.querySelector(STOCK), items[parseInt(quantity.name.slice(9), 10)], quantity);
			});
			return;
		}
		// The classic form of a simple product has the text next to it.
		line = form.querySelector(STOCK) || (form.parentNode && form.parentNode.querySelector(STOCK));
		update(line, items[id], quantity);
		if (product) {
			updateBanners(form, line, product.value, id, quantity);
		}
	}

	function updateAll() {
		Array.prototype.forEach.call(document.querySelectorAll('form.cart, form.wc-block-add-to-cart-with-options'), updateForm);
	}

	function schedule() {
		updateAll();
		window.setTimeout(updateAll, 200); // The blocks and the variation form change the page a little later.
	}

	// One banner of each product announces its changes, however many there are.
	Object.keys(banners).forEach(function (id) {
		var text = (getBanners(id)[0] || document.createElement('i')).querySelector('.cwcc-banner-text');
		if (text) {
			text.setAttribute('aria-live', 'polite');
			text.setAttribute('aria-atomic', 'true');
		}
	});

	['input', 'change', 'click'].forEach(function (name) {
		document.addEventListener(name, schedule);
	});
	if (window.jQuery) {
		window.jQuery(document)
			.on('found_variation', function (event, variation) {
				var banner = variation && variation.cwcc_banner !== undefined && banners[window.jQuery(event.target).data('product_id')];
				if (banner) {
					banner.items[variation.variation_id] = variation.cwcc_banner;
				}
				schedule();
			})
			.on('show_variation hide_variation ajaxComplete', schedule);
	}
	schedule();
})();
