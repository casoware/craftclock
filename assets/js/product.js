/**
 * Product page: when more units are chosen than are ready to ship, the stock text says so.
 *
 * window.cwccProducts has, by product or variation id, the number of ready units and the text to show beyond it.
 */
(function () {
	'use strict';

	var items = window.cwccProducts || {};

	function update(form) {
		var variation = form.querySelector('input[name="variation_id"]');
		var product = variation || form.querySelector('[name="add-to-cart"]');
		var quantity = form.querySelector('input[name="quantity"]');
		var selector = '.stock, .wc-block-components-product-stock-indicator';
		// The classic form of a simple product has the text next to it.
		var element = form.querySelector(selector) || (form.parentNode && form.parentNode.querySelector(selector));
		var node = element && element.firstChild;
		var item = product && items[product.value];

		if (!node || node.nodeType !== 3) {
			return;
		}

		// Change the text node and never replace it: the blocks keep writing to the same node.
		if (element.cwccText !== undefined && node.data === element.cwccText) {
			node.data = element.cwccOriginal;
		}
		element.cwccText = undefined;

		if (item && item.text && quantity && parseFloat(quantity.value) > item.ready) {
			element.cwccOriginal = node.data;
			element.cwccText = item.text;
			element.setAttribute('aria-live', 'polite');
			element.style.whiteSpace = 'pre-line';
			node.data = item.text;
		}
	}

	function updateAll() {
		Array.prototype.forEach.call(document.querySelectorAll('form.cart, form.wc-block-add-to-cart-with-options'), update);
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
