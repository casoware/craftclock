/*
 * Product editor and order screen: ask before saving whether the customers who wait for an item are told. Loaded only if
 * somebody waits. A save without an answer is safe: the server tells nobody then and puts the item on its list.
 */
(function ($) {
	'use strict';

	$(function () {
		var data = window.cwccWaitingCustomers;
		var texts = data.texts;
		var form = document.getElementById('post');
		var dialog = null;
		var given = null; // The answer for the product that is being submitted: { items, fields: name => value }.
		var held = null; // While a question about variation panels is open: { answered, saved }, two Deferreds.

		/* ---- The question ---- */

		function createDialog() {
			var $dialog = $('<dialog class="cwcc-dialog" aria-labelledby="cwcc-dialog-title" aria-describedby="cwcc-dialog-text"></dialog>');
			$dialog.append(
				$('<h2 id="cwcc-dialog-title" tabindex="-1"></h2>').text(texts.title),
				$('<div id="cwcc-dialog-text"></div>').append($('<p></p>').text(texts.intro), '<ul></ul>', $('<p></p>').text(texts.no)),
				$('<div class="cwcc-dialog-buttons"></div>').append(
					'<button type="button" class="button" value="yes"></button>',
					'<button type="button" class="button" value="no"></button>',
					'<button type="button" class="button" value=""></button>'
				)
			);
			return $dialog.appendTo(document.body)[0];
		}

		/* Call back with the fields for the answer, or with null when the user cancels. Buttons: yes, no, cancel. */
		function ask(items, buttons, callback) {
			var $list;
			var answer = null;

			dialog = dialog || createDialog();
			$list = $(dialog).find('ul').empty();
			$.each(items, function (i, item) {
				var text = (1 === item.waiting ? texts.one : texts.many).replace('%1$s', function () { return item.name; }).replace('%2$s', item.waiting);
				$('<li></li>').text(text + (item.offer && texts[item.offer.state] ? ' (' + texts[item.offer.state] + ')' : '')).appendTo($list);
			});
			$(dialog).find('button').each(function (i) {
				$(this).text(buttons[i]);
			});
			$(dialog).off('.cwcc').on('click.cwcc', 'button', function () {
				answer = this.value;
				dialog.close();
			}).one('close.cwcc', function () { // Also after the Escape key.
				var fields = {};
				if (answer) {
					fields[data.answerField] = answer;
					fields[data.itemsField] = $.map(items, function (item) { return item.id; }).join(',');
				}
				callback(answer ? fields : null);
			});
			dialog.showModal();
			$(dialog).find('h2').trigger('focus'); // No button is preselected.
		}

		function addToForm(fields) {
			$.each(fields, function (name, text) {
				$(form).find('input[type="hidden"][name="' + name + '"]').remove();
				$('<input type="hidden">').attr('name', name).val(text).appendTo(form);
			});
		}

		function submitForm(button) {
			if (button) {
				form.requestSubmit(button);
			} else {
				form.requestSubmit();
			}
		}

		if (data.lines) {
			watchOrder();
			return;
		}

		/* ---- Order screen: a refund, or the status Cancelled ---- */

		/* The items that come back with these lines, each once. */
		function findReturned(isReturned) {
			var found = {};
			$.each(data.lines, function (line, items) {
				if (isReturned(line)) {
					$.each(items, function (i, item) {
						found[item.id] = item;
					});
				}
			});
			// An item that is in the question about all variations of its product needs no other.
			return $.map(found, function (item) {
				var isPart = Object.keys(found).some(function (ids) {
					return ids !== String(item.id) && -1 !== $.inArray(String(item.id), ids.split(','));
				});
				return isPart ? null : item;
			});
		}

		/*
		 * Both events run before WooCommerce's own handlers. After an answer the same click or submit runs again, and
		 * WooCommerce does the rest: it confirms the refund, sends it and saves the order. If anything fails here, the
		 * event goes on without an answer.
		 */
		function watchOrder() {
			var isAsked = false; // While the event runs again.

			function askFirst(event, items, buttons, repeat) {
				if (!items.length) {
					return;
				}
				ask(items, buttons, function (fields) {
					if (fields) {
						isAsked = true;
						try {
							repeat(fields);
						} finally {
							isAsked = false;
						}
					}
				});
				event.preventDefault(); // Only once the question is there.
				event.stopImmediatePropagation();
			}

			document.addEventListener('click', function (event) {
				var button = $(event.target).closest('#woocommerce-order-items button.do-api-refund, #woocommerce-order-items button.do-manual-refund')[0];
				if (isAsked || !button || !$('#restock_refunded_items').is(':checked:enabled')) {
					return;
				}
				askFirst(event, findReturned(function (line) {
					return parseFloat($('tr[data-order_item_id="' + line + '"] input.refund_order_item_qty').val()) > 0;
				}), texts.refund, function (fields) {
					var add = function (event, request, options) {
						if (/(^|&)action=woocommerce_refund_line_items(&|$)/.test(String(options.data || ''))) {
							options.data += '&' + $.param(fields);
						}
					};
					$(document).on('ajaxSend', add);
					try {
						button.click(); // WooCommerce sends its request before this returns, or not at all.
					} finally {
						$(document).off('ajaxSend', add);
					}
				});
			}, true);

			form = document.getElementById('order') || form; // With orders stored as posts it is the form of the post.
			document.addEventListener('submit', function (event) {
				if (isAsked || !form || event.target !== form || 'wc-cancelled' !== $('#order_status').val()) {
					return;
				}
				askFirst(event, findReturned(function () { return true; }), texts.cancel, function (fields) {
					addToForm(fields);
					submitForm(event.submitter);
				});
			}, true);
		}

		/* ---- Product editor: which waiting customers a save is about ---- */

		function value($scope, selector) {
			return $scope.find(selector).first().val() || '';
		}

		function number(text) {
			return Number(text) || 0;
		}

		function isVariable() {
			return 0 === String($('#product-type').val()).indexOf('variable');
		}

		/* What an item will offer. The summary "Shoppers see" follows every field that decides about it. */
		function read($summary, mode, stock, quantity, backorder) {
			var match = /cwcc-state-(\w+)/.exec($summary.attr('class') || '');
			return match && {
				state: match[1],
				ready: number(stock),
				made: 'buckets' === mode ? number(quantity) : 0,
				backorder: backorder
			};
		}

		/* Without a count, the merchant sets the stock status. More units on backorder count as units. */
		function onBackorder(counted, stock, status) {
			return counted ? number(stock) <= 0 : 'onbackorder' === status;
		}

		/* Whether a variation will sell the units that can be made for the whole product, and how many there are then. */
		function usesPool(mode, counted) {
			return isVariable() && 'buckets' === $('#cwcc_product_availability').val() && ('follow' === mode || (!counted && 'buckets' !== mode));
		}

		function poolSize() {
			return Math.max(0, number($('#_stock').val()));
		}

		/* The offer of a variation with its own units and those of the product. */
		function readShared(ready) {
			var pool = poolSize();
			return { state: ready > 0 ? 'ready_to_ship' : pool > 0 ? 'made_to_order' : 'out_of_stock', ready: ready, made: pool, backorder: false, shares: true };
		}

		function sharedStock() {
			return isVariable() && $('#_manage_stock').is(':checked') ? $('#_stock').val() : 0;
		}

		function readProduct() {
			return $('#_regular_price').val() && read(
				$('#cwcc-product-fields, #inventory_product_data').find('.cwcc-summary'),
				$('#cwcc_product_availability').val(),
				$('#_manage_stock').is(':checked') ? $('#_stock').val() : 0,
				$('#cwcc_product_made_to_order_quantity').val(),
				onBackorder($('#_manage_stock').is(':checked'), $('#_stock').val(), $('[name="_stock_status"]').filter('select, :checked').val())
			);
		}

		function readPanel($panel) {
			if (!$panel.find('[name^="variable_enabled"]').is(':checked') || !value($panel, '[name^="variable_regular_price"]')) {
				return null;
			}
			if (usesPool(value($panel, '.cwcc-variation-mode'), $panel.find('.variable_manage_stock').is(':checked'))) {
				return readShared($panel.find('.variable_manage_stock').is(':checked') ? number(value($panel, '[name^="variable_stock["]')) : 0);
			}
			return read(
				$panel.find('.cwcc-summary'),
				value($panel, '.cwcc-variation-mode'),
				$panel.find('.variable_manage_stock').is(':checked') ? value($panel, '[name^="variable_stock["]') : sharedStock(),
				value($panel, '[name^="cwcc_made_to_order_quantity["]'),
				onBackorder($panel.find('.variable_manage_stock').is(':checked'), value($panel, '[name^="variable_stock["]'), value($panel, '[name^="variable_stock_status"]'))
			);
		}

		function readRow($row) {
			var $stock = $row.find('[data-field="stock"]');
			var item = data.items[$row.attr('data-id')];
			if (item && item.listed && usesPool(value($row, '[data-field="availability"]'), '1' === $row.attr('data-managed'))) {
				return readShared($stock.is(':enabled') ? number($stock.val()) : 0);
			}
			return item && item.listed && read(
				$row.find('.cwcc-summary'),
				value($row, '[data-field="availability"]'),
				$stock.is(':enabled') ? $stock.val() : sharedStock(),
				value($row, '[data-field="quantity"]'),
				$stock.is(':enabled') ? onBackorder(true, $stock.val()) : item.backorder
			);
		}

		/* Whether the product will be public. "Save draft" and "Publish" are different buttons. */
		function willBePublic(button) {
			var date = function (prefix) {
				return new Date($('#' + prefix + 'aa').val(), $('#' + prefix + 'mm').val() - 1, $('#' + prefix + 'jj').val(), $('#' + prefix + 'hh').val(), $('#' + prefix + 'mn').val());
			};
			if ('private' === $('[name="visibility"]:checked').val()) {
				return false;
			}
			if (data.published) {
				return 'publish' === ($('#post_status').val() || 'publish');
			}
			return !(button && 'save-post' === button.id) && !(date('') > date('cur_'));
		}

		/* The variations that sell the units that can be made for the whole product become one question about the product. */
		function joinShared(found) {
			var others = [];
			var all = { id: [], name: data.name, waiting: 0, offer: { state: 'made_to_order' }, parts: [] };
			var variations = 0;
			$.each(found, function (i, item) {
				if (!item.offer.shares && item.id !== data.product) {
					others.push(item);
					return;
				}
				all.id.push(item.id);
				all.parts.push(item);
				all.waiting += item.waiting;
				variations += item.id === data.product ? 0 : 1;
			});
			all.waiting -= Math.max(0, variations - 1) * data.repeated; // People who wait for any variation.
			all.id = all.id.join(',');
			return [all].concat(others);
		}

		/* Items that somebody waits for, and that this save makes available or gives more units. */
		function findItems(onlyPanels, button) {
			var isPublic = onlyPanels ? data.published : willBePublic(button);
			var offers = {};
			var found = [];
			var anyVariation = false;
			var isAboutPool = false;

			if (!isPublic) {
				return found;
			}
			if (!onlyPanels) {
				if (isVariable()) {
					// Variations that are not on the page change only with the stock of the product, or with its publication.
					$.each(data.items, function (id, item) {
						var stock = item.shared ? number(sharedStock()) : item.ready;
						if (Number(id) !== data.product && item.follows && 'buckets' === $('#cwcc_product_availability').val()) {
							offers[id] = item.listed && readShared(item.own);
						} else if (Number(id) !== data.product && item.listed && ('out_of_stock' !== item.state || stock > item.ready)) {
							offers[id] = { state: 'out_of_stock' === item.state ? item.sold_as : item.state, ready: stock, made: item.made_to_order, backorder: item.backorder };
						}
					});
					$('.cwcc-row').each(function () {
						offers[$(this).attr('data-id')] = readRow($(this));
					});
				} else if ('simple' === $('#product-type').val()) {
					offers[data.product] = readProduct();
				}
			}
			if (isVariable()) {
				$('.woocommerce_variation.variation-needs-update').each(function () {
					offers[value($(this), '.variable_post_id')] = readPanel($(this));
				});
			}

			$.each(offers, function (id, offer) {
				var item = data.items[id];
				var available = offer && 'out_of_stock' !== offer.state;
				var isRaised = item && poolSize() > item.number;
				var isMore;
				anyVariation = anyVariation || (available && Number(id) !== data.product);
				if (!item || !available) {
					return;
				}
				if (Boolean(offer.shares) !== item.shares) {
					isMore = isRaised; // The same number means something else now. That gives nobody more units.
				} else {
					isMore = offer.ready > item.ready || offer.made > item.made_to_order || (item.backorder && !offer.backorder);
				}
				if (!item.for_sale || isMore) {
					found.push({ id: Number(id), name: item.name, waiting: item.waiting, offer: offer });
					isAboutPool = isAboutPool || (offer.shares && offer.made > 0 && (!item.for_sale || isRaised));
				}
			});
			// A product as a whole becomes available with its first variation.
			if (isVariable() && data.items[data.product] && !data.items[data.product].for_sale && anyVariation) {
				found.unshift({ id: data.product, name: data.items[data.product].name, waiting: data.items[data.product].waiting, offer: { state: '' } });
			}
			return isAboutPool ? joinShared(found) : found;
		}

		/* Whether the answer that was given for the product is about these items, as they are now. */
		function isAnswered(items) {
			var split = function (list) {
				return $.map(list, function (item) { return item.parts || item; });
			};
			var known = given ? $.map(split(given.items), JSON.stringify) : [];
			return given && $.grep(split(items), function (item) { return -1 === $.inArray(JSON.stringify(item), known); }).length === 0;
		}

		/* ---- Update and Publish ---- */

		// Before every other handler: WooCommerce saves the variation panels first, and one answer counts for everything.
		document.addEventListener('submit', function (event) {
			var button = event.submitter;
			var items;

			if (!form || event.target !== form) {
				return;
			}
			items = findItems(false, button);
			if (!items.length || isAnswered(items)) {
				return;
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			ask(items, texts.buttons, function (fields) {
				if (!fields) {
					return;
				}
				given = { items: items, fields: fields };
				addToForm(fields);
				submitForm(button);
			});
		}, true);

		/* ---- Variation panels ---- */

		function isAction(options, pattern) {
			return new RegExp('(^|&)action=(' + pattern + ')(&|$)').test(String(options.data || ''));
		}

		/* A request that waits for the question. */
		function later(options, before, after) {
			var request = null;
			return {
				send: function (headers, complete) {
					before.done(function (fields) {
						request = new XMLHttpRequest();
						request.open(options.type, options.url, true);
						$.each(headers, function (name, text) {
							request.setRequestHeader(name, text);
						});
						request.onload = function () {
							complete(request.status, request.statusText, { text: request.responseText }, request.getAllResponseHeaders());
							after();
						};
						request.onerror = function () {
							complete(0, 'error');
							after();
						};
						request.send(options.data + (fields ? '&' + $.param(fields) : ''));
					}).fail(function () {
						complete(0, 'canceled');
					});
				},
				abort: function () {
					if (request) {
						request.abort();
					}
				}
			};
		}

		// WooCommerce saves the panels with "Save changes", before it turns the page, adds or removes a variation, and with
		// the product. All of that is this one request. What it sends right after it has to wait, too.
		$.ajaxTransport('+*', function (options) {
			var items;
			if (held && isAction(options, 'woocommerce_\\w+')) {
				return later(options, held.saved, $.noop);
			}
			if (!isAction(options, 'woocommerce_save_variations')) {
				return undefined;
			}
			items = findItems(true);
			if (!items.length) {
				return undefined;
			}
			if (isAnswered(items)) { // Asked when the product was submitted.
				options.data += '&' + $.param(given.fields);
				return undefined;
			}

			held = { answered: $.Deferred(), saved: $.Deferred() };
			ask(items, texts.buttons, function (fields) {
				var current = held;
				if (fields) {
					current.answered.resolve(fields);
					return;
				}
				held = null;
				current.answered.reject();
				current.saved.reject();
				restorePage();
			});
			return later(options, held.answered, function () {
				var current = held;
				held = null;
				current.saved.resolve();
			});
		});

		/* The page of variations stays when its changes were not saved. */
		function restorePage() {
			var $variations = $('.woocommerce_variations');
			var page = Number($variations.attr('data-page')) || 1;
			var $links = $('.variations-pagenav');
			$links.find('.page-selector').val(page);
			$links.find('.first-page, .prev-page').toggleClass('disabled', 1 === page);
			$links.find('.next-page, .last-page').toggleClass('disabled', page === Number($variations.attr('data-total_pages')));
		}

		/* ---- After a save that does not load the page again ---- */

		$(document).on('ajaxComplete', function (event, request, options) {
			if (!isAction(options, 'woocommerce_save_variations|woocommerce_bulk_edit_variations')) {
				return;
			}
			if (given && isAction(options, 'woocommerce_save_variations') && 200 === request.status) {
				return; // Part of an update, and the product itself is saved next.
			}
			given = null;
			$.post(window.ajaxurl, { action: data.action, security: data.nonce, product_id: data.product }).done(function (response) {
				if (response && response.success) {
					data.items = response.data;
				}
			});
		});
	});
})(jQuery);
