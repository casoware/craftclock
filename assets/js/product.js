/**
 * Product page: when more units are chosen than are ready to ship, the stock text says so.
 *
 * window.cwccProducts has, by product or variation id, the number of ready units and the text to show beyond it.
 */
(function () {
	'use strict';

	var items = window.cwccProducts || {};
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

	function updateForm(form) {
		var rows = form.querySelectorAll('input[name^="quantity["]');
		var product = form.querySelector('input[name="variation_id"]') || form.querySelector('[name="add-to-cart"]');

		if (rows.length) {
			// A grouped product: each row has a product, a quantity and a stock text of its own.
			Array.prototype.forEach.call(rows, function (quantity) {
				var row = quantity.closest(ROW);
				update(row && row.querySelector(STOCK), items[parseInt(quantity.name.slice(9), 10)], quantity);
			});
			return;
		}
		// The classic form of a simple product has the text next to it.
		update(
			form.querySelector(STOCK) || (form.parentNode && form.parentNode.querySelector(STOCK)),
			product && items[product.value],
			form.querySelector('input[name="quantity"]')
		);
	}

	function updateAll() {
		Array.prototype.forEach.call(document.querySelectorAll('form.cart, form.wc-block-add-to-cart-with-options'), updateForm);
	}

	function schedule() {
		updateAll();
		window.setTimeout(updateAll, 200); // The blocks and the variation form change the page a little later.
	}

	['input', 'change', 'click'].forEach(function (name) {
		document.addEventListener(name, schedule);
	});
	if (window.jQuery) {
		window.jQuery(document).on('show_variation hide_variation', schedule);
	}
	schedule();
})();
