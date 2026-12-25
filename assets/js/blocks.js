(function () {
	'use strict';

	if (
		!window.wp ||
		!window.wp.plugins ||
		!window.wp.element ||
		!window.wc ||
		!window.wc.blocksCheckout
	) {
		return;
	}

	var registerPlugin = window.wp.plugins.registerPlugin;
	var createElement = window.wp.element.createElement;
	var useEffect = window.wp.element.useEffect;
	var ExperimentalOrderMeta = window.wc.blocksCheckout.ExperimentalOrderMeta;

	if (!registerPlugin || !createElement || !ExperimentalOrderMeta) {
		return;
	}

	function read(data, prefix, key, fallback) {
		var value = data[prefix + key];
		return value === undefined || value === null ? fallback : value;
	}

	function noticeStyle(data, prefix) {
		return {
			boxSizing: 'border-box',
			backgroundColor: read(data, prefix, 'background_color', '#eef5e4'),
			borderLeft: read(data, prefix, 'accent_width', 5) + 'px solid ' + read(data, prefix, 'accent_color', '#7bb861'),
			borderRadius: read(data, prefix, 'border_radius', 0) + 'px',
			color: read(data, prefix, 'text_color', '#000000'),
			fontSize: read(data, prefix, 'font_size', 0.95) + 'em',
			lineHeight: String(read(data, prefix, 'line_height', 1.45)),
			marginTop: read(data, prefix, 'margin_top', 12) + 'px',
			marginBottom: read(data, prefix, 'margin_bottom', 0) + 'px',
			padding: read(data, prefix, 'padding_vertical', 14) + 'px ' + read(data, prefix, 'padding_horizontal', 18) + 'px'
		};
	}

	function MadeToOrderNotice(props) {
		var extensions = props && props.extensions ? props.extensions : {};
		var data = extensions['casoware-craftclock'] || {};
		var context = props && props.context ? props.context : 'woocommerce/checkout';
		var prefix = context === 'woocommerce/cart' ? 'cart_' : 'checkout_';
		var title;
		var text;
		var children = [];

		if (!data.has_made_to_order || !read(data, prefix, 'enabled', true)) {
			return null;
		}

		title = read(data, prefix, 'title', '');
		text = read(data, prefix, 'text', '');

		if (!title && !text) {
			return null;
		}

		if (title) {
			children.push(createElement('strong', { key: 'title' }, title));
		}

		if (text) {
			children.push(
				createElement(
					'p',
					{ key: 'text', style: { whiteSpace: 'pre-line' } },
					text
				)
			);
		}

		return createElement(
			'div',
			{
				className: 'cwcc-order-notice',
				role: 'note',
				style: noticeStyle(data, prefix)
			},
			children
		);
	}

	// Sends along what this page shows, so that the store can tell the shopper when it has changed.
	function ShownValues(props) {
		var data = (props.extensions || {})['casoware-craftclock'] || {};
		var units = data.made_to_order_units;
		var leadTime = data.lead_time;
		var isCheckout = props.context === 'woocommerce/checkout';

		useEffect(function () {
			var checkout = isCheckout && window.wp.data && window.wp.data.dispatch('wc/store/checkout');
			if (checkout && checkout.setExtensionData) {
				checkout.setExtensionData('casoware-craftclock', {
					made_to_order_units: units === undefined ? null : units,
					lead_time: leadTime === undefined ? null : leadTime
				});
			}
		}, [isCheckout, units, leadTime]);

		return null;
	}

	function render() {
		return createElement(
			ExperimentalOrderMeta,
			null,
			createElement(MadeToOrderNotice, null),
			createElement(ShownValues, null)
		);
	}

	registerPlugin('casoware-craftclock', {
		render: render,
		scope: 'woocommerce-checkout'
	});
})();
