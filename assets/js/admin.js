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
		var labels = context.fields;

		/* ---- What shoppers see ---- */

		var $productMode = $('#cwcc_product_availability');
		var savedProductMode = $('[name="cwcc_original_product_availability"]').val();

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

		/* The mode that applies to a variation: its own, or the product's. Still "follow" when the tag decides. */
		function variationMode(mode, productMode) {
			return 'follow' === mode ? productMode || $productMode.val() : mode;
		}

		/* Whether the product's quantity is the number of units that can be made for a variation with this choice. */
		function usesPool(mode, counted) {
			return isVariable() && 'buckets' === $productMode.val() && ('follow' === mode || ('made_to_order' === mode && !counted));
		}

		/* The same with the tag looked up. */
		function withTag(mode) {
			return 'follow' === mode ? (context.tagged ? 'made_to_order' : 'ready') : mode;
		}

		/**
		 * item: mode (for a variation the one that applies), available (for sale by WooCommerce's stock alone),
		 * stock, and whether that is counted for the item or shared by the whole product; quantity.
		 * Returns the state and the text for it.
		 */
		function describe(item) {
			var mode = withTag(item.mode);
			var stock = Number(item.stock);
			var state;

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
			} else if (!item.available && 'made_to_order' === mode && (item.counted || item.shared)) {
				return {
					state: 'out_of_stock',
					text: (stock > 0 ? texts.few_to_make : item.shared ? texts.none_shared : texts.none_to_make)
						.replace('%1$s', stock)
						.replace('%2$s', context.noStock)
						.replace('%s', stock)
				};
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

		/* ---- WooCommerce's stock fields ---- */

		/* Whether WooCommerce's quantity counts units on the shelf or units that can be made. */
		function unitsOf(mode) {
			return 'made_to_order' === withTag(mode) ? 'made' : 'stock';
		}

		/**
		 * When a mode is chosen that gives the number another meaning, return the meaning it had until the number is changed.
		 * $input keeps what the number meant when it was entered; saved holds the stored number and its meaning.
		 */
		function formerUnits($input, units, saved) {
			var entered = $input.data('cwcc-entered') || saved;
			if (entered.value !== $input.val()) {
				entered = { value: $input.val(), units: units };
			}
			$input.data('cwcc-entered', entered);
			return entered.units !== units && 0 !== Number(entered.value) ? entered.units : '';
		}

		/**
		 * Label, help and check note for the quantity. A mode that comes from the tag leaves WooCommerce's label. For the
		 * product itself, isProduct says so: a variable one counts units that can be made when it has both counts.
		 */
		function labelStock($input, mode, saved, help, isProduct) {
			var $field = $input.closest('.form-field');
			var $label = $field.find('label').first();
			var pool = isProduct && isVariable() && 'buckets' === mode;
			var made = 'made_to_order' === mode;
			var former = formerUnits($input, pool ? 'made' : unitsOf(mode), { value: saved.stock, units: isProduct && savedVariable && 'buckets' === saved.mode ? 'made' : unitsOf(saved.mode) });

			if (!$input.length) {
				return;
			}
			if (undefined === $label.data('cwcc-label')) {
				$label.data('cwcc-label', $label.text());
				$field.append(
					$('<span class="description cwcc-stock-help"></span>').text(help),
					$('<span class="description cwcc-stock-check" role="status"></span>')
				);
			}
			$label.toggleClass('cwcc-stock-label', 'buckets' === mode).text(pool ? labels.pool : made ? labels.made : 'buckets' === mode ? labels.stock : $label.data('cwcc-label'));
			$field.find('.woocommerce-help-tip').toggleClass('cwcc-off', made || pool);
			$field.find('.cwcc-stock-help').toggleClass('cwcc-off', !made);
			$field.find('.cwcc-stock-check').toggleClass('cwcc-off', !former).text(former ? ('stock' === former ? labels.stockToMade : labels.madeToStock).replace('%s', $input.val()) : '');
		}

		/* Hide a field that is about units on the shelf, unless it is in use: then it still has an effect. */
		function hideUnused($field, hide, used) {
			if (used) {
				$field.data('cwcc-used', true);
			}
			$field.toggleClass('cwcc-off', hide && !$field.data('cwcc-used'));
		}

		/**
		 * Two counts need managed stock, so turn it on for them. When that mode is left again before saving, turn it off,
		 * unless it was on before. While the mode is chosen the box is locked, so nobody can have ticked it meanwhile.
		 */
		function holdManaged($box, buckets) {
			if (buckets && !$box.is(':checked')) {
				$box.data('cwcc-ticked', true).prop('checked', true).trigger('change');
			} else if (!buckets && $box.data('cwcc-ticked')) {
				$box.removeData('cwcc-ticked').prop('checked', false).trigger('change');
			}
		}

		/* "In stock" as a stock status only means that the item is for sale. */
		function labelStatus($fields, made) {
			$fields.each(function () {
				var $field = $(this);
				var $text = $field.is('select') ? $field.find('option[value="instock"]') : $field.filter('[value="instock"]').parent();
				var node = $text.contents().last()[0];
				if (!node || 3 !== node.nodeType) {
					return;
				}
				if (undefined === $text.data('cwcc-label')) {
					$text.data('cwcc-label', node.nodeValue);
				}
				node.nodeValue = made ? ' ' + labels.forSale : $text.data('cwcc-label');
			});
		}

		/* ---- Inventory tab ---- */

		var $manageStock = $('#_manage_stock');
		var $stockField = $('._stock_field');
		var $quantityField = $product.find('.cwcc-quantity-field');
		var $summaryLine = $product.find('.cwcc-summary-line');
		var $modeField = $productMode.closest('.form-field');
		var savedVariable = isVariable();
		var wasVariable = savedVariable;
		var bucketsBefore = false;

		$('._manage_stock_field').after($modeField);
		$stockField.after($quantityField);
		$modeField.after($product.find('.cwcc-warning').not('.cwcc-shared-mixed'));

		var $simpleTip = $modeField.find('.woocommerce-help-tip');
		var $variableTip = $product.find('.cwcc-variable-tip').insertAfter($simpleTip);
		var $sharedStock = $product.find('.cwcc-shared-stock').appendTo($stockField);
		var $poolHelp = $product.find('.cwcc-pool-help').appendTo($stockField);
		var $sharedMixed = $product.find('.cwcc-shared-mixed').insertAfter($stockField);

		function refreshProduct() {
			var variable = isVariable();
			var $stock = $('#_stock');
			var buckets;
			var made;
			var counted;

			// With another type of product the quantity counts something else, so this mode has to be chosen again. Back with
			// the type it was chosen for, it returns.
			if (variable !== wasVariable) {
				wasVariable = variable;
				if ('buckets' === $productMode.val()) {
					bucketsBefore = true;
					$productMode.val('follow');
				} else if (bucketsBefore) {
					bucketsBefore = false;
					$productMode.val('buckets');
				}
			}
			buckets = 'buckets' === $productMode.val();
			made = 'made_to_order' === $productMode.val();

			// Both counts need managed stock without backorders. The server sets both, too.
			if (buckets && $manageStock.length && !$manageStock.is(':checked') && $stock.val() === $stock.prop('defaultValue')) {
				$stock.val($('[name="_original_stock"]').val()); // Not the number WooCommerce suggests for new products.
			}
			holdManaged($manageStock, buckets);
			$manageStock.prop('disabled', buckets);
			$('[name="_backorders"]').prop('disabled', buckets);
			hideUnused($('._backorders_field'), made, allowsBackorders());
			if (buckets) {
				$('._backorders_field').addClass('cwcc-off');
			}
			hideUnused($('._low_stock_amount_field'), made, '' !== ($('#_low_stock_amount').val() || ''));
			labelStatus($('[name="_stock_status"]'), made);

			labelStock($stock, $productMode.val(), { mode: savedProductMode, stock: $('[name="_original_stock"]').val() }, labels.help, true);
			// A count that is not shown is not submitted either, so it stays as it is.
			$quantityField.toggleClass('cwcc-off', !buckets || variable).find('input').prop('disabled', !buckets || variable);
			counted = $manageStock.is(':checked');
			$summaryLine.insertAfter(!$stockField.length ? $modeField : buckets ? $quantityField : made && counted ? $stockField : $modeField);
			show($summaryLine.find('.cwcc-summary'), {
				mode: $productMode.val(),
				stock: $stock.val(),
				counted: counted,
				quantity: $quantityField.find('input').val(),
				available: counted ? productHasStock() : 'outofstock' !== $('[name="_stock_status"]').filter('select, :checked').val()
			});

			$simpleTip.toggleClass('cwcc-off', variable);
			$variableTip.toggleClass('cwcc-off', !variable);
			showProductStockWarning();
			showSharedStock();
		}

		/* Which variations use the quantity is from the last save. What the ones that follow the product are changes here. */
		function showSharedStock() {
			var sharing = context.sharing;
			var show = isVariable() && $manageStock.is(':checked');
			var followers = sharing ? sharing.follow : 0;
			var pool = 'buckets' === $productMode.val();
			var made = pool || 'made_to_order' === withTag($productMode.val());
			$sharedStock.toggleClass('cwcc-off', !show || pool || !context.variations);
			$poolHelp.toggleClass('cwcc-off', !show || !pool);
			$sharedMixed.toggleClass('cwcc-off', !show || !sharing ||
				!(sharing.ready + (made ? 0 : followers)) || !(sharing.made_to_order + (made ? followers : 0)));
		}

		/* Stock of the whole product decides how the shop lists it, also when variations have their own counts. */
		function showProductStockWarning() {
			var tracked = isVariable() && $manageStock.is(':checked') && !hasUnits() && 'buckets' !== $productMode.val();
			var buckets = context.buckets || $editor.find('.cwcc-variation-mode, .cwcc-row [data-field="availability"]').filter(function () {
				return 'buckets' === $(this).val();
			}).length > 0;
			$('.cwcc-product-out-of-stock').toggleClass('cwcc-off', !tracked || !buckets || allowsBackorders());
			$('.cwcc-product-on-backorder').toggleClass('cwcc-off', !tracked || !buckets || !allowsBackorders());
		}

		/* ---- A number that the variations share ---- */

		function isShared() {
			return isVariable() && 'buckets' === $productMode.val();
		}

		/**
		 * Under a shared number no variation gets two counts of its own: offer that choice only where it is saved. One
		 * that was chosen and is not saved goes back to saved. Returns whether that happened.
		 */
		function offerBoth($select, saved) {
			var $option = $select.data('cwcc-both') || $select.find('option[value="buckets"]');
			var taken;

			$select.data('cwcc-both', $option);
			if (!isShared() || 'buckets' === saved) {
				if (!$option.parent().length) {
					$select.append($option);
				}
				return false;
			}
			taken = 'buckets' === $select.val();
			// Removed, because Safari offers hidden options. Not selected, or it would be again when it comes back.
			$option.detach().prop('selected', false);
			if (taken) {
				$select.val(saved);
			}
			return taken;
		}

		/* A variation that keeps two counts of its own under a shared number: say so in $scope, after $after. */
		function warnUnshared($scope, $after, chosen) {
			var $warning = $scope.find('.cwcc-unshared');
			if (!$warning.length) {
				$warning = $('<div class="cwcc-warning cwcc-unshared" role="status"><p></p><button type="button" class="button cwcc-use-shared"></button></div>');
				$warning.find('p').text(labels.unshared);
				$warning.find('button').text(labels.useShared);
			}
			$warning.toggleClass('cwcc-off', !isShared() || 'buckets' !== chosen).insertAfter($after);
		}

		$editor.on('click', '.cwcc-use-shared', function () {
			$(this).closest('.woocommerce_variation, .cwcc-row').find('.cwcc-variation-mode, [data-field="availability"]')
				.val('follow').trigger('change').trigger('focus');
		});

		// With Update, WooCommerce saves the changed variations first and the product after them: send the choice that the
		// product is about to get. Otherwise the stored one counts, which someone else may have changed since.
		$editor.on('woocommerce_variations_save_variations_on_submit', function () {
			$editor.find('.cwcc-product-choice').remove();
			if ($productMode.val() !== savedProductMode) {
				$editor.find('.variation-needs-update').append($('<input type="hidden" class="cwcc-product-choice" name="cwcc_product_choice">').val($productMode.val()));
			}
		});
		// Its "Save changes" button leaves the product as it is.
		$editor.on('woocommerce_variations_save_variations_button', function () {
			$editor.find('.cwcc-product-choice').remove();
		});

		/* ---- Variation panels ---- */

		function refreshVariation($variation, changed) {
			var $mode = $variation.find('.cwcc-variation-mode');
			var $manage = $variation.find('.variable_manage_stock');
			// Before anything reads the choice: it can be taken back, with the stock management that it turned on.
			if (offerBoth($mode, $variation.find('[name^="cwcc_original_availability"]').val())) {
				holdManaged($manage, false);
			}
			var $stock = $variation.find('[name^="variable_stock["]');
			var $stockField = $stock.closest('.form-field');
			var $quantityField = $variation.find('.cwcc-quantity-field');
			var $summaryLine = $variation.find('.cwcc-summary-line');
			var $backorders = $variation.find('[name^="variable_backorders"]');
			var $lowStock = $variation.find('[name^="variable_low_stock_amount"]');
			var pool = usesPool($mode.val(), $manage.is(':checked'));
			var mode = pool ? 'buckets' : variationMode($mode.val());
			var buckets = 'buckets' === mode && !pool; // Both numbers of its own.
			var made = 'made_to_order' === mode;
			var $pool = $variation.find('.cwcc-pool');
			var counted;
			var shared;
			var available;

			if (!$mode.length) {
				return;
			}

			if (changed) {
				holdManaged($manage, buckets);
			}
			$manage.prop('disabled', buckets && $manage.is(':checked'));
			$backorders.prop('disabled', buckets);
			hideUnused($backorders.closest('.form-field'), made, 'no' !== $backorders.val());
			if (buckets || pool) {
				$backorders.closest('.form-field').addClass('cwcc-off');
			}
			hideUnused($lowStock.closest('.form-field'), made, '' !== ($lowStock.val() || ''));
			labelStatus($variation.find('[name^="variable_stock_status"]'), made);
			counted = $manage.is(':checked');
			shared = !counted && $manageStock.is(':checked');
			$variation.find('[name^="variable_stock_status"]').closest('.form-field').toggleClass('cwcc-off', pool);

			// Next to the stock quantity, where the backorders field was.
			if ($stockField.length && !$stockField.next().is($quantityField)) {
				$stockField.after($quantityField);
			}
			$pool.toggleClass('cwcc-off', !pool).toggleClass('form-row-last', counted).toggleClass('form-row-full', !counted);
			$pool.insertAfter(counted ? $quantityField : $mode.closest('.form-field')).find('.cwcc-pool-count').text(Math.max(0, Number($('#_stock').val())));
			labelStock(
				$stock,
				mode,
				{
					mode: variationMode($variation.find('[name^="cwcc_original_availability"]').val(), savedProductMode),
					stock: $variation.find('[name^="variable_original_stock"]').val()
				},
				labels.helpVariation
			);
			$quantityField.toggleClass('cwcc-off', !buckets).find('input').prop('disabled', !buckets);
			$summaryLine.insertAfter(pool ? $pool : counted && buckets ? $quantityField : counted && made ? $stockField : $mode.closest('.form-field'));
			warnUnshared($variation, $summaryLine, $mode.val());
			if (pool) {
				show($summaryLine.find('.cwcc-summary'), { mode: mode, stock: counted ? $stock.val() : 0, quantity: $('#_stock').val() });
				return;
			}

			if (counted) {
				available = Number($stock.val()) > context.noStock || 'no' !== $backorders.val();
			} else if (shared) {
				available = productHasStock();
			} else {
				available = 'outofstock' !== $variation.find('[name^="variable_stock_status"]').val();
			}
			show($summaryLine.find('.cwcc-summary'), {
				mode: mode,
				stock: shared ? $('#_stock').val() : $stock.val(),
				counted: counted,
				shared: shared,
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

		/* The fields a row has with a mode: WooCommerce's quantity in one of the two columns, and the second count. */
		function fieldsOf($row, chosen) {
			var mode = withTag(variationMode(chosen));
			var managed = '1' === was($row, 'managed');
			var counted = context.stockManagement && ('buckets' === mode || managed);
			if (usesPool(chosen, managed)) {
				// A number in stock is optional: with one the variation counts its own units.
				return { mode: 'buckets', counted: context.stockManagement && 'follow' === chosen, units: 'stock', quantity: false, pool: true };
			}
			return { mode: mode, counted: counted, units: unitsOf(mode), quantity: 'buckets' === mode };
		}

		function refreshRow($row) {
			offerBoth(field($row, 'availability'), was($row, 'availability'));

			var fields = fieldsOf($row, field($row, 'availability').val());
			var $stock = field($row, 'stock').prop('disabled', !fields.counted);
			var $cells = $row.find('.cwcc-in-stock, .cwcc-can-be-made');
			var $cell = $cells.filter('made' === fields.units ? '.cwcc-can-be-made' : '.cwcc-in-stock');
			var shared = !fields.counted && $manageStock.is(':checked');
			var available;
			var former;

			field($row, 'quantity').prop('disabled', !fields.quantity);
			if (fields.counted && !fields.pool && '' === $stock.val()) {
				$stock.val('0');
			}
			if (!$cell.has($stock).length) {
				if ($stock.is(':focus')) {
					$stock.trigger('blur'); // Moving it would do that halfway, and its change event comes back here.
				}
				$cell.append($stock);
			}
			$stock.attr('aria-label', 'made' === fields.units ? labels.rowMade : labels.rowStock);

			available = fields.counted ? Number($stock.val()) > context.noStock || '1' === was($row, 'backorders') : shared ? productHasStock() : '1' === was($row, 'in-stock');
			former = formerUnits($stock, fields.units, { value: was($row, 'stock'), units: unitsOf(variationMode(was($row, 'availability'), savedProductMode)) });
			$cells.find('small').remove();
			if (fields.pool) {
				$('<small class="cwcc-pool-count"></small>').text(Math.max(0, Number($('#_stock').val()))).attr('title', labels.poolHelp).appendTo($cells.filter('.cwcc-can-be-made'));
			} else if (fields.counted && former) {
				$('<small class="cwcc-stock-check"></small>')
					.text('stock' === former ? labels.rowStockToMade : labels.rowMadeToStock)
					.attr('title', ('stock' === former ? labels.stockToMade : labels.madeToStock).replace('%s', $stock.val()))
					.appendTo($cell);
			} else if ('made_to_order' === fields.mode && !fields.counted && !shared && available) {
				$('<small></small>').text(labels.noLimit).appendTo($cell);
			}

			markEmpty($row);
			warnUnshared($row, field($row, 'availability'), field($row, 'availability').val());

			$row.find('[data-field]').each(function () {
				$(this).toggleClass('cwcc-changed', !this.disabled && $(this).val() !== was($row, $(this).attr('data-field')));
			});
			show($row.find('.cwcc-summary'), {
				mode: fields.mode,
				isRow: true,
				stock: shared && !fields.pool ? $('#_stock').val() : fields.pool && !fields.counted ? 0 : $stock.val(),
				counted: fields.counted,
				shared: shared,
				quantity: fields.pool ? $('#_stock').val() : field($row, 'quantity').val(),
				available: available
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
			showFillFields();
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
			showFillFields();
		}

		function fillRows() {
			var $rows = selectedRows();
			return $rows.length ? $rows : $table.find('.cwcc-row');
		}

		/* On a phone each cell has its own label, which has to go with the number. */
		function markEmpty($row) {
			$row.find('.cwcc-in-stock, .cwcc-can-be-made').each(function () {
				$(this).toggleClass('cwcc-empty', !$(this).find('input:enabled, small').length);
			});
		}

		/* Offer a number only if a row to be filled has it, with the availability it will have. */
		function showFillFields() {
			var $fill = $table.find('[data-fill="availability"]');
			offerBoth($fill, ''); // Back to "No change".
			var chosen = $fill.val();
			var stock = false;
			var made = false;
			fillRows().each(function () {
				var fields = fieldsOf($(this), chosen || field($(this), 'availability').val());
				stock = stock || (fields.counted && 'stock' === fields.units);
				made = made || fields.quantity || (fields.counted && 'made' === fields.units);
			});
			$table.find('[data-fill="stock"]').prop('disabled', !stock);
			$table.find('[data-fill="quantity"]').prop('disabled', !made);
			markEmpty($table.find('.cwcc-fill'));
		}

		function fill() {
			var $rows = fillRows();
			var value = function (name) {
				return $table.find('[data-fill="' + name + '"]:enabled').val() || '';
			};
			var values = { availability: value('availability'), '.cwcc-in-stock': value('stock'), '.cwcc-can-be-made': value('quantity') };

			$rows.each(function () {
				var $row = $(this);
				// Availability first: it decides which numbers a row has, and in which column.
				if ('' !== values.availability) {
					field($row, 'availability').val(values.availability);
					refreshRow($row);
				}
				$.each(['.cwcc-in-stock', '.cwcc-can-be-made'], function (i, column) {
					if ('' !== values[column]) {
						$row.find(column).find('input:enabled').val(values[column]);
					}
				});
				refreshRow($row);
			});
			$table.find('[data-fill]').val('');
			writeChanges();
			showFillFields();
			showProductStockWarning();
		}

		$table.on('change', '[data-fill="availability"]', showFillFields);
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
