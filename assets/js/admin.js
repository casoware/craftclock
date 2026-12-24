/* Product editor: the Availability tab and the availability fields in the variation panels. */
(function ($) {
	'use strict';

	$(function () {
		var $panel = $('#cwcc_availability_data');
		if (!$panel.length) {
			return;
		}

		var $editor = $('#woocommerce-product-data');
		var $changes = $('#cwcc-availability-changes').val('');
		var $simple = $panel.find('[data-cwcc-type="simple"]');
		var $variable = $panel.find('[data-cwcc-type="variable"]');
		var states = $panel.data('states');
		var stockManagement = 1 === $panel.data('stock-management');
		var noStock = Number($panel.data('no-stock'));
		var tagged = 1 === $panel.data('tagged');
		var stale = true; // The variations table has to be loaded, again, before it is shown.
		var request = null;
		var lastSelected = null;

		function isVariable() {
			return 0 === String($('#product-type').val()).indexOf('variable');
		}

		function was($row, field) {
			return String($row.attr('data-' + field));
		}

		function field($row, name) {
			return $row.find('[data-field="' + name + '"]');
		}

		/* ---- One row ---- */

		function isManaged($row) {
			return $row.closest($simple).length ? $('#_manage_stock').is(':checked') : '1' === was($row, 'managed');
		}

		function stateOf($row) {
			var mode = field($row, 'availability').val();
			var stock = Number(field($row, 'stock').val());
			var productMode = $variable.find('#cwcc-product-mode').val();
			var available;

			if ('buckets' === mode && stockManagement) {
				if (stock > 0) {
					return 'ready_to_ship';
				}
				return Number(field($row, 'quantity').val()) > 0 ? 'made_to_order' : 'out_of_stock';
			}

			available = stockManagement && isManaged($row)
				? stock > noStock || '1' === was($row, 'backorders')
				: '1' === was($row, 'in-stock');
			if (!available) {
				return 'out_of_stock';
			}

			if ('buckets' === mode) { // Not counted while stock management is off.
				mode = Number(field($row, 'quantity').val()) > 0 ? 'made_to_order' : 'ready';
			}
			if ('follow' === mode && $row.closest($variable).length) {
				mode = productMode;
			}
			if ('follow' === mode) {
				mode = tagged ? 'made_to_order' : 'ready';
			}
			return 'made_to_order' === mode ? 'made_to_order' : 'ready_to_ship';
		}

		function changesOf($row) {
			var row = {};
			$row.find('[data-field]:enabled').each(function () {
				var name = $(this).attr('data-field');
				var value = $(this).val();
				// The simple product's stock is saved by WooCommerce's own field.
				if (value !== was($row, name) && !('stock' === name && $row.closest($simple).length)) {
					row[name] = [was($row, name), value];
				}
			});
			return row;
		}

		function refreshRow($row) {
			var buckets = 'buckets' === field($row, 'availability').val();
			var $stock = field($row, 'stock');
			var state;

			$stock.prop('disabled', !stockManagement || !(buckets || isManaged($row)));
			field($row, 'quantity').prop('disabled', !buckets);
			if (buckets && stockManagement && '' === $stock.val()) {
				$stock.val('0');
			}

			$row.find('[data-field]').each(function () {
				$(this).toggleClass('cwcc-changed', !this.disabled && $(this).val() !== was($row, $(this).attr('data-field')));
			});

			// Untouched rows keep the state from the server.
			if ($row.data('touched')) {
				state = stateOf($row);
				$row.find('.cwcc-state').attr('class', 'cwcc-state cwcc-state-' + state).text(states[state]);
			}
		}

		function touch($rows) {
			$rows.each(function () {
				refreshRow($(this).data('touched', true));
			});
			writeChanges();
		}

		/* Keep the submitted field current: WooCommerce submits the form from code, too. */
		function writeChanges() {
			var rows = {};
			var $mode = $variable.find('#cwcc-product-mode');

			if (isVariable() && $mode.length && $mode.val() !== was($mode, 'was')) {
				rows[$mode.attr('data-id')] = { availability: [was($mode, 'was'), $mode.val()] };
			}
			(isVariable() ? $variable : $simple).find('.cwcc-row').each(function () {
				var row = changesOf($(this));
				if (!$.isEmptyObject(row)) {
					rows[$(this).attr('data-id')] = row;
				}
			});
			$changes.val($.isEmptyObject(rows) ? '' : JSON.stringify(rows));
		}

		/* ---- Simple product: its stock is the quantity field in the Inventory tab ---- */

		function lockManageStock() {
			var buckets = !isVariable() && 'buckets' === field($simple, 'availability').val();
			var $manage = $('#_manage_stock');

			if (buckets && !$manage.is(':checked') && $simple.find('.cwcc-row').data('touched')) {
				$('#_stock').val(field($simple, 'stock').val());
				$manage.prop('checked', true).trigger('change');
			}
			$manage.prop('disabled', buckets && $manage.is(':checked'));
			$('[name="_backorders"]').prop('disabled', buckets);
		}

		$simple.on('change input', '[data-field="stock"]', function () {
			$('#_stock').val($(this).val());
		});
		$('#_stock').on('change input', function () {
			field($simple, 'stock').val($(this).val());
			touch($simple.find('.cwcc-row'));
		});
		$('#_manage_stock').on('change', function () {
			if (!isVariable()) {
				if ($(this).is(':checked')) {
					field($simple, 'stock').val($('#_stock').val());
				}
				refreshRow($simple.find('.cwcc-row'));
			}
		});

		/* ---- Variations table ---- */

		function loadTable() {
			var pending = {};

			stale = false;
			$variable.find('.cwcc-row').each(function () {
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
				var $mode = $variable.find('#cwcc-product-mode');
				var modeWas = $mode.attr('data-was');
				var mode = $mode.val();

				$variable.html(html);
				$mode = $variable.find('#cwcc-product-mode');
				if (modeWas === $mode.attr('data-was')) {
					$mode.val(mode);
				}

				// Put back edits that are not saved, unless the stored value has changed since.
				$variable.find('.cwcc-row').each(function () {
					var $row = $(this);
					$.each(pending[$row.attr('data-id')] || {}, function (name, pair) {
						if (pair[0] === was($row, name)) {
							field($row, name).val(pair[1]);
							$row.data('touched', true);
						}
					});
					refreshRow($row);
				});
				lastSelected = null;
				writeChanges();
				$(document.body).trigger('init_tooltips');
			}).fail(function (xhr, status) {
				stale = true;
				if ('abort' !== status) {
					$variable.empty();
				}
			}).always(function () {
				$panel.unblock();
			});
		}

		$editor.on('click', '.cwcc_availability_tab a', function () {
			if (stale && isVariable()) {
				loadTable();
			}
		});

		// WooCommerce saves, adds and removes variations on its own while the page is open.
		$editor.on('woocommerce_variations_saved woocommerce_variations_added woocommerce_variations_removed woocommerce_variations_loaded', function () {
			stale = true;
		});

		function selectedRows() {
			return $variable.find('.cwcc-select:checked').closest('.cwcc-row');
		}

		function showFillTarget() {
			var count = selectedRows().length;
			var $target = $variable.find('.cwcc-fill-target');
			$target.text(count ? $target.attr('data-selected').replace('%d', count) : $target.attr('data-all'));
			$variable.find('.cwcc-select-all').prop({
				checked: count > 0 && count === $variable.find('.cwcc-row').length,
				indeterminate: count > 0 && count < $variable.find('.cwcc-row').length
			});
		}

		$variable.on('click', '.cwcc-select', function (event) {
			var $boxes = $variable.find('.cwcc-select');
			var index = $boxes.index(this);
			if (event.shiftKey && null !== lastSelected) {
				$boxes.slice(Math.min(index, lastSelected), Math.max(index, lastSelected) + 1).prop('checked', this.checked);
			}
			lastSelected = index;
			showFillTarget();
		});
		$variable.on('change', '.cwcc-select-all', function () {
			$variable.find('.cwcc-select').prop('checked', this.checked);
			showFillTarget();
		});

		function fill() {
			var $rows = selectedRows();
			$rows = $rows.length ? $rows : $variable.find('.cwcc-row');

			// Availability first: it decides which quantities a row has.
			$.each(['availability', 'stock', 'quantity'], function (i, name) {
				var value = $variable.find('[data-fill="' + name + '"]').val();
				if ('' !== value) {
					$rows.each(function () {
						field($(this), name).filter(':enabled').val(value);
						refreshRow($(this));
					});
				}
			});
			touch($rows);
			$variable.find('[data-fill]').val('');
		}

		$variable.on('click', '.cwcc-apply', fill);
		$panel.on('keydown', 'input', function (event) {
			if ('Enter' === event.key) { // Would submit the product form.
				event.preventDefault();
				if ($(this).is('[data-fill]')) {
					fill();
				}
			}
		});

		$variable.on('change', '#cwcc-product-mode', function () {
			$(this).toggleClass('cwcc-changed', $(this).val() !== was($(this), 'was'));
			touch($variable.find('.cwcc-row'));
		});
		$panel.on('change input', '[data-field]', function () {
			touch($(this).closest('.cwcc-row'));
			lockManageStock();
		});

		$(document.body).on('woocommerce-product-type-change', function () {
			lockManageStock();
			writeChanges();
		});

		refreshRow($simple.find('.cwcc-row'));
		lockManageStock();

		/* ---- Fields in the variation panels ---- */

		// Buckets need managed stock without backorders. The server sets both.
		function lockVariation($variation, buckets) {
			var $manage = $variation.find('.variable_manage_stock');
			$variation.find('.cwcc-variation-quantity').toggleClass('hidden', !buckets);
			$manage.prop('disabled', buckets && $manage.is(':checked'));
			$variation.find('select[name^="variable_backorders"]').prop('disabled', buckets);
		}

		$editor.on('change', '.cwcc-variation-mode', function () {
			var $variation = $(this).closest('.woocommerce_variation');
			var buckets = 'buckets' === $(this).val();
			if (buckets) {
				$variation.find('.variable_manage_stock:not(:checked)').prop('checked', true).trigger('change');
				$variation.find('select[name^="variable_backorders"]').val('no');
			}
			lockVariation($variation, buckets);
		});
		$editor.on('woocommerce_variations_loaded woocommerce_variations_added', function () {
			$editor.find('.cwcc-variation-mode').each(function () {
				lockVariation($(this).closest('.woocommerce_variation'), 'buckets' === $(this).val());
			});
		});
	});
})(jQuery);
