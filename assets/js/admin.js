/* Product editor: availability beside WooCommerce's stock fields, and the table for many variations. */
(function ($) {
	'use strict';

	$(function () {
		var $product = $('#cwcc-product-fields');
		if (!$product.length) {
			return;
		}

		var $editor = $('#woocommerce-product-data');
		var context = $product.data('context');
		var texts = context.texts;

		/* ---- What shoppers see ---- */

		var $productMode = $('#cwcc_product_availability');

		function isVariable() {
			return 0 === String($('#product-type').val()).indexOf('variable');
		}

		function hasUnits() {
			return Number($('#_stock').val()) > context.noStock;
		}

		function productHasStock() {
			return hasUnits() || allowsBackorders();
		}

		function allowsBackorders() {
			var $field = $('[name="_backorders"]');
			return 'no' !== ($field.is('select') ? $field.val() : $field.filter(':checked').val());
		}

		/**
		 * item: mode, isVariation, stock, quantity, and available (for sale by WooCommerce's stock alone).
		 * Returns the state and the text for it.
		 */
		function describe(item) {
			var mode = item.mode;
			var stock = Number(item.stock);
			var state;

			if ('follow' === mode && item.isVariation) {
				mode = $productMode.val();
			}
			if ('follow' === mode) {
				mode = context.tagged ? 'made_to_order' : 'ready';
			}

			if ('buckets' === mode && !context.stockManagement) {
				return { state: 'out_of_stock', text: texts.out_of_stock + (item.isRow ? '' : '. ' + texts.not_counted) }; // The table has a notice.
			}
			if ('buckets' === mode) {
				if (stock > 0 && Number(item.quantity) > 0) {
					return {
						state: 'ready_to_ship',
						text: (1 === stock ? texts.then_one : texts.then)
							.replace('%1$s', texts.ready_to_ship)
							.replace('%2$s', stock)
							.replace('%3$s', texts.made_to_order)
					};
				}
				state = stock > 0 ? 'ready_to_ship' : Number(item.quantity) > 0 ? 'made_to_order' : 'out_of_stock';
			} else if (!item.available) {
				state = 'out_of_stock';
			} else {
				state = 'made_to_order' === mode ? 'made_to_order' : 'ready_to_ship';
			}
			return { state: state, text: texts[state] };
		}

		function show($summary, item) {
			var result = describe(item);
			$summary.attr('class', 'cwcc-summary cwcc-state-' + result.state).text(result.text);
		}

		/* The stock quantity is the first of two counts, so its label says which one. */
		function labelStock($field, buckets) {
			var $label = $field.find('label').first();
			if (undefined === $label.data('cwcc-label')) {
				$label.data('cwcc-label', $label.text());
			}
			$label.toggleClass('cwcc-stock-label', buckets).text(buckets ? context.stockLabel : $label.data('cwcc-label'));
		}

		/* ---- Inventory tab ---- */

		var $manageStock = $('#_manage_stock');
		var $stockField = $('._stock_field');
		var $quantityField = $product.find('.cwcc-quantity-field');
		var $summaryLine = $product.find('.cwcc-summary-line');
		var $modeField = $productMode.closest('.form-field');
		var bucketsBeforeVariable = false;

		$('._manage_stock_field').after($modeField);
		$stockField.after($quantityField);
		$modeField.after($product.find('.cwcc-warning'));

		function refreshProduct() {
			var variable = isVariable();
			var buckets;

			// The counts of a variable product belong to its variations.
			$productMode.find('option[value="buckets"]').prop({ hidden: variable, disabled: variable });
			if (variable && 'buckets' === $productMode.val()) {
				bucketsBeforeVariable = true;
				$productMode.val('follow');
			} else if (!variable && bucketsBeforeVariable) {
				bucketsBeforeVariable = false;
				$productMode.val('buckets');
			}
			buckets = 'buckets' === $productMode.val();

			// Both counts need managed stock without backorders. The server sets both, too.
			if (buckets && $manageStock.length && !$manageStock.is(':checked')) {
				$('#_stock').val($('[name="_original_stock"]').val());
				$manageStock.prop('checked', true).trigger('change');
			}
			$manageStock.prop('disabled', buckets);
			$('[name="_backorders"]').prop('disabled', buckets);
			$('._backorders_field').toggleClass('cwcc-off', buckets);

			labelStock($stockField, buckets);
			$quantityField.toggleClass('cwcc-off', !buckets);
			$summaryLine.insertAfter(buckets && $stockField.length ? $quantityField : $modeField);
			show($summaryLine.find('.cwcc-summary'), {
				mode: $productMode.val(),
				stock: $('#_stock').val(),
				quantity: $quantityField.find('input').val(),
				available: $manageStock.is(':checked') ? productHasStock() : 'outofstock' !== $('[name="_stock_status"]').filter('select, :checked').val()
			});

			showProductStockWarning();
		}

		/* Stock of the whole product decides how the shop lists it, also when variations have their own counts. */
		function showProductStockWarning() {
			var tracked = isVariable() && $manageStock.is(':checked') && !hasUnits();
			var buckets = context.buckets || $editor.find('.cwcc-variation-mode, .cwcc-row [data-field="availability"]').filter(function () {
				return 'buckets' === $(this).val();
			}).length > 0;
			$('.cwcc-product-out-of-stock').toggleClass('cwcc-off', !tracked || !buckets || allowsBackorders());
			$('.cwcc-product-on-backorder').toggleClass('cwcc-off', !tracked || !buckets || !allowsBackorders());
		}

		/* ---- Variation panels ---- */

		function refreshVariation($variation, changed) {
			var $mode = $variation.find('.cwcc-variation-mode');
			var $manage = $variation.find('.variable_manage_stock');
			var $stock = $variation.find('[name^="variable_stock["]');
			var $stockField = $stock.closest('.form-field');
			var $quantityField = $variation.find('.cwcc-quantity-field');
			var $summaryLine = $variation.find('.cwcc-summary-line');
			var $backorders = $variation.find('[name^="variable_backorders"]');
			var buckets = 'buckets' === $mode.val();
			var available;

			if (!$mode.length) {
				return;
			}

			if (changed && buckets && !$manage.is(':checked')) {
				$manage.prop('checked', true).trigger('change');
			}
			if (buckets) {
				$backorders.val('no');
			}
			$manage.prop('disabled', buckets && $manage.is(':checked'));
			$backorders.prop('disabled', buckets).closest('.form-field').toggleClass('cwcc-off', buckets);

			// Next to the stock quantity, where the backorders field was.
			if ($stockField.length && !$stockField.next().is($quantityField)) {
				$stockField.after($quantityField);
			}
			labelStock($stockField, buckets);
			$quantityField.toggleClass('cwcc-off', !buckets);
			$summaryLine.insertAfter(buckets && $manage.is(':checked') ? $quantityField : $mode.closest('.form-field'));

			if ($manage.is(':checked')) {
				available = Number($stock.val()) > context.noStock || 'no' !== $backorders.val();
			} else if ($manageStock.is(':checked')) {
				available = productHasStock();
			} else {
				available = 'outofstock' !== $variation.find('[name^="variable_stock_status"]').val();
			}
			show($summaryLine.find('.cwcc-summary'), {
				mode: $mode.val(),
				isVariation: true,
				stock: $stock.val(),
				quantity: $quantityField.find('input').val(),
				available: available
			});
			if (changed) {
				showProductStockWarning();
			}
		}

		function refreshVariations() {
			$('#variable_product_options').find('.woocommerce_variation').each(function () {
				refreshVariation($(this), false);
			});
			showProductStockWarning();
		}

		$editor.on('change', '.cwcc-variation-mode', function () {
			refreshVariation($(this).closest('.woocommerce_variation'), true);
		});
		$editor.on('change input', '.woocommerce_variation :input', function () {
			refreshVariation($(this).closest('.woocommerce_variation'), false);
		});
		$editor.on('woocommerce_variations_loaded woocommerce_variations_added', refreshVariations);

		/* ---- Table for many variations ---- */

		var $panel = $('#cwcc_bulk_availability');
		var $table = $panel.find('.cwcc-table');
		var $changes = $('#cwcc-availability-changes').val('');
		var stale = true; // The table has to be loaded, again, before it is shown.
		var request = null;
		var lastSelected = null;

		function was($row, name) {
			return String($row.attr('data-' + name));
		}

		function field($row, name) {
			return $row.find('[data-field="' + name + '"]');
		}

		function changesOf($row) {
			var changes = {};
			$row.find('[data-field]:enabled').each(function () {
				var name = $(this).attr('data-field');
				if ($(this).val() !== was($row, name)) {
					changes[name] = [was($row, name), $(this).val()];
				}
			});
			return changes;
		}

		function refreshRow($row) {
			var buckets = 'buckets' === field($row, 'availability').val();
			var managed = context.stockManagement && (buckets || '1' === was($row, 'managed'));
			var $stock = field($row, 'stock').prop('disabled', !managed);

			field($row, 'quantity').prop('disabled', !buckets);
			if (managed && '' === $stock.val()) {
				$stock.val('0');
			}
			$row.find('[data-field]').each(function () {
				$(this).toggleClass('cwcc-changed', !this.disabled && $(this).val() !== was($row, $(this).attr('data-field')));
			});
			show($row.find('.cwcc-summary'), {
				mode: field($row, 'availability').val(),
				isVariation: true,
				isRow: true,
				stock: $stock.val(),
				quantity: field($row, 'quantity').val(),
				available: managed ? Number($stock.val()) > context.noStock || '1' === was($row, 'backorders') : '1' === was($row, 'in-stock')
			});
		}

		/* Keep the submitted field current: WooCommerce submits the form from code, too. */
		function writeChanges() {
			var rows = {};
			if (isVariable()) {
				$table.find('.cwcc-row').each(function () {
					var changes = changesOf($(this));
					if (!$.isEmptyObject(changes)) {
						rows[$(this).attr('data-id')] = changes;
					}
				});
			}
			$changes.val($.isEmptyObject(rows) ? '' : JSON.stringify(rows));
		}

		function refreshRows($rows) {
			$rows.each(function () {
				refreshRow($(this));
			});
			writeChanges();
			showProductStockWarning();
		}

		function loadTable() {
			var pending = {};

			stale = false;
			$table.find('.cwcc-row').each(function () {
				pending[$(this).attr('data-id')] = changesOf($(this));
			});
			if (request) {
				request.abort();
			}

			$panel.block({ message: null, overlayCSS: { background: '#fff', opacity: 0.6 } });
			request = $.post(window.ajaxurl, {
				action: $panel.data('action'),
				security: $panel.data('nonce'),
				product_id: $panel.data('product')
			}).done(function (html) {
				$table.html(html);

				// Put back edits that are not saved, unless the stored value has changed since.
				$table.find('.cwcc-row').each(function () {
					var $row = $(this);
					$.each(pending[$row.attr('data-id')] || {}, function (name, pair) {
						if (pair[0] === was($row, name)) {
							field($row, name).val(pair[1]);
						}
					});
				});
				lastSelected = null;
				refreshRows($table.find('.cwcc-row'));
			}).fail(function () {
				stale = true;
			}).always(function () {
				$panel.unblock();
			});
		}

		$editor.on('click', '.cwcc_bulk_tab a', function () {
			if (stale) {
				loadTable();
			}
		});

		// WooCommerce saves, adds and removes variations on its own while the page is open.
		$editor.on('woocommerce_variations_saved woocommerce_variations_added woocommerce_variations_removed woocommerce_variations_loaded', function () {
			stale = true;
		});

		function selectedRows() {
			return $table.find('.cwcc-select:checked').closest('.cwcc-row');
		}

		function showFillTarget() {
			var count = selectedRows().length;
			var total = $table.find('.cwcc-row').length;
			var $target = $table.find('.cwcc-fill-target');
			$target.text(count ? $target.attr('data-selected').replace('%d', count) : $target.attr('data-all'));
			$table.find('.cwcc-select-all').prop({ checked: count > 0 && count === total, indeterminate: count > 0 && count < total });
		}

		function fill() {
			var $rows = selectedRows();
			$rows = $rows.length ? $rows : $table.find('.cwcc-row');

			// Availability first: it decides which counts a row has.
			$.each(['availability', 'stock', 'quantity'], function (i, name) {
				var value = $table.find('[data-fill="' + name + '"]').val();
				if ('' !== value) {
					$rows.each(function () {
						field($(this), name).filter(':enabled').val(value);
						refreshRow($(this));
					});
				}
			});
			writeChanges();
			showProductStockWarning();
			$table.find('[data-fill]').val('');
		}

		$table.on('click', '.cwcc-select', function (event) {
			var $boxes = $table.find('.cwcc-select');
			var index = $boxes.index(this);
			if (event.shiftKey && null !== lastSelected) {
				$boxes.slice(Math.min(index, lastSelected), Math.max(index, lastSelected) + 1).prop('checked', this.checked);
			}
			lastSelected = index;
			showFillTarget();
		});
		$table.on('change', '.cwcc-select-all', function () {
			$table.find('.cwcc-select').prop('checked', this.checked);
			showFillTarget();
		});
		$table.on('click', '.cwcc-apply', fill);
		$table.on('keydown', 'input', function (event) {
			if ('Enter' === event.key) { // Would submit the product form.
				event.preventDefault();
				if ($(this).is('[data-fill]')) {
					fill();
				}
			}
		});
		$table.on('change input', '[data-field]', function () {
			refreshRows($(this).closest('.cwcc-row'));
		});

		/* ---- The product's fields decide about everything that follows them ---- */

		function refreshAll() {
			refreshProduct();
			refreshVariations();
			refreshRows($table.find('.cwcc-row'));
		}

		$('#inventory_product_data').on(
			'change input',
			'#cwcc_product_availability, #cwcc_product_made_to_order_quantity, #_manage_stock, #_stock, [name="_backorders"], [name="_stock_status"]',
			refreshAll
		);
		$(document.body).on('woocommerce-product-type-change', refreshAll);
		refreshAll();
	});
})(jQuery);
