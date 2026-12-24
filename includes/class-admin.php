<?php
/**
 * Availability in the product editor, the products list, the stock report and the order screen.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private const CHANGES_FIELD = 'cwcc_availability_changes';
	private const PANEL_ID      = 'cwcc_bulk_availability';
	private const TABLE_ACTION  = 'cwcc_availability_table';

	/**
	 * Register admin hooks.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// Inventory tab. This hook runs also when stock management is off; the script puts the fields next to WooCommerce's own.
		add_action( 'woocommerce_product_options_stock_status', array( __CLASS__, 'render_product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_fields' ) );

		// Variation panels. The inventory hook sits in a section that is hidden while "Manage stock?" is off,
		// so the fields use the pricing hook, which is always visible, and the script moves the quantity.
		add_action( 'woocommerce_variation_header', array( __CLASS__, 'render_variation_badge' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'render_variation_fields' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation_fields' ), 10, 2 );

		// Table for many variations.
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_bulk_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_bulk_panel' ) );
		add_action( 'wp_ajax_' . self::TABLE_ACTION, array( __CLASS__, 'send_variations_table' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_variation_rows' ), 20 );

		add_filter( 'woocommerce_admin_stock_html', array( __CLASS__, 'add_badge_to_stock_html' ), 10, 2 );

		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'render_order_item_split' ), 10, 2 );
	}

	/**
	 * Load the script on the product editor, and the styles also where the badges are.
	 */
	public static function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'product', 'edit-product', 'woocommerce_page_wc-reports' ), true ) ) {
			return;
		}

		wp_enqueue_style( 'cwcc-admin', CWCC_URL . 'assets/css/admin.css', array(), CWCC_VERSION );
		if ( 'product' === $screen->id ) {
			wp_enqueue_script( 'cwcc-admin', CWCC_URL . 'assets/js/admin.js', array( 'jquery', 'wc-admin-variation-meta-boxes' ), CWCC_VERSION, true );
		}
	}

	/**
	 * Render mode, made-to-order quantity and summary in the Inventory tab.
	 */
	public static function render_product_fields(): void {
		global $product_object;

		if ( ! $product_object instanceof \WC_Product ) {
			return;
		}

		$mode     = Stock::get_own_mode( $product_object );
		$quantity = (string) Stock::get_made_to_order_quantity( $product_object );
		$context  = array(
			'texts'           => self::shopper_texts(),
			'stockLabel'      => __( 'Quantity in stock (ready to ship)', 'casoware-craftclock' ),
			'stockManagement' => self::is_stock_management_on(),
			'noStock'         => self::no_stock_amount(),
			'tagged'          => Stock::has_tag( $product_object ),
		);

		echo '<div id="cwcc-product-fields" class="show_if_simple show_if_variable" data-context="' . esc_attr( wp_json_encode( $context ) ) . '">';
		woocommerce_wp_select(
			array(
				'id'            => 'cwcc_product_availability',
				'value'         => $mode,
				'label'         => __( 'Availability', 'casoware-craftclock' ),
				'options'       => self::product_modes(),
				'desc_tip'      => true,
				'description'   => __( 'For a variable product, this applies to every variation set to Follow product.', 'casoware-craftclock' ),
				'wrapper_class' => 'show_if_simple show_if_variable',
			)
		);
		woocommerce_wp_text_input( self::quantity_field( 'cwcc_product_made_to_order_quantity', 'cwcc_product_made_to_order_quantity', $quantity, 'show_if_simple' ) );
		self::render_summary( 'p', 'form-field show_if_simple' );
		self::render_product_stock_warnings( $product_object );
		printf( '<input type="hidden" name="cwcc_original_product_availability" value="%s">', esc_attr( $mode ) );
		printf( '<input type="hidden" name="cwcc_original_product_made_to_order_quantity" value="%s">', esc_attr( $quantity ) );
		echo '</div>';
	}

	/**
	 * Set the Inventory tab's values before WooCommerce saves the product. It has checked the nonce and capability.
	 *
	 * @param \WC_Product $product Product about to be saved, with the submitted values set.
	 */
	public static function save_product_fields( $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! $product instanceof \WC_Product || ! isset( $_POST['cwcc_product_availability'] ) || ! $product->is_type( array( 'simple', 'variable' ) ) ) {
			return;
		}

		$value = static fn( string $field ): string => isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		// phpcs:enable

		$change = array( 'availability' => array( $value( 'cwcc_original_product_availability' ), $value( 'cwcc_product_availability' ) ) );
		if ( $product->is_type( 'simple' ) ) {
			$change['quantity'] = array( $value( 'cwcc_original_product_made_to_order_quantity' ), $value( 'cwcc_product_made_to_order_quantity' ) );
		}
		self::apply_change( $product, $change, $product->get_name() );
	}

	/**
	 * Add the tab with the table, after Variations.
	 *
	 * @param array $tabs Product data tabs.
	 * @return array
	 */
	public static function add_bulk_tab( array $tabs ): array {
		$tabs['cwcc_bulk'] = array(
			'label'    => __( 'Bulk availability', 'casoware-craftclock' ),
			'target'   => self::PANEL_ID,
			'class'    => array( 'show_if_variable' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Render the tab. Its table loads when it is opened.
	 */
	public static function render_bulk_panel(): void {
		global $product_object;

		if ( ! $product_object instanceof \WC_Product ) {
			return;
		}
		?>
		<div id="<?php echo esc_attr( self::PANEL_ID ); ?>" class="panel woocommerce_options_panel hidden"
			data-product="<?php echo esc_attr( $product_object->get_id() ); ?>"
			data-action="<?php echo esc_attr( self::TABLE_ACTION ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::TABLE_ACTION ) ); ?>">
			<input type="hidden" id="cwcc-availability-changes" name="<?php echo esc_attr( self::CHANGES_FIELD ); ?>" value="" autocomplete="off">
			<div class="cwcc-table"></div>
		</div>
		<?php
	}

	/**
	 * Ajax: the variations table. Also used after WooCommerce saves variations on its own.
	 */
	public static function send_variations_table(): void {
		check_ajax_referer( self::TABLE_ACTION, 'security' );

		$product_id = absint( $_POST['product_id'] ?? 0 );
		if ( 'product' !== get_post_type( $product_id ) || ! current_user_can( 'edit_product', $product_id ) ) {
			wp_die( -1, 403 );
		}

		// The type chosen in the editor may not be saved yet.
		self::render_variations_table( wc_get_product_object( 'variable', $product_id ) );
		wp_die();
	}

	/**
	 * Render one row for each variation.
	 */
	private static function render_variations_table( \WC_Product $product ): void {
		if ( ! self::is_stock_management_on() ) {
			self::render_warning( __( 'Stock management is off in WooCommerce > Settings > Products > Inventory. "In stock first, then made to order" needs it.', 'casoware-craftclock' ) );
		}

		$children = $product->get_children();
		_prime_post_caches( $children );
		$variations = array_filter( array_map( 'wc_get_product', $children ) );
		if ( ! $variations ) {
			self::render_warning( __( 'This product has no variations yet.', 'casoware-craftclock' ) );
			return;
		}
		?>
		<div class="cwcc-scroll">
			<table>
				<thead>
					<tr>
						<th class="cwcc-check"><input type="checkbox" class="cwcc-select-all" aria-label="<?php esc_attr_e( 'Select all', 'casoware-craftclock' ); ?>"></th>
						<th><?php esc_html_e( 'Variation', 'casoware-craftclock' ); ?></th>
						<th><?php esc_html_e( 'Availability', 'casoware-craftclock' ); ?></th>
						<th><?php esc_html_e( 'In stock', 'casoware-craftclock' ); ?></th>
						<th><?php esc_html_e( 'Can be made', 'casoware-craftclock' ); ?></th>
						<th><?php esc_html_e( 'Shoppers see', 'casoware-craftclock' ); ?></th>
					</tr>
					<tr class="cwcc-fill">
						<td></td>
						<td class="cwcc-fill-target" data-all="<?php esc_attr_e( 'Fill all', 'casoware-craftclock' ); ?>" data-selected="<?php /* translators: %d: number of selected rows */ esc_attr_e( 'Fill %d selected', 'casoware-craftclock' ); ?>"><?php esc_html_e( 'Fill all', 'casoware-craftclock' ); ?></td>
						<td>
							<select data-fill="availability" aria-label="<?php esc_attr_e( 'Availability', 'casoware-craftclock' ); ?>">
								<?php self::render_options( array( '' => __( 'No change', 'casoware-craftclock' ) ) + self::variation_modes(), '' ); ?>
							</select>
						</td>
						<td><input type="number" step="any" data-fill="stock" aria-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"></td>
						<td><input type="number" step="1" min="0" data-fill="quantity" aria-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"></td>
						<td><button type="button" class="button cwcc-apply"><?php esc_html_e( 'Apply', 'casoware-craftclock' ); ?></button></td>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $variations as $variation ) {
						self::render_row( $variation );
					}
					?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the row of a variation. The data attributes hold the values the user started from.
	 */
	private static function render_row( \WC_Product $variation ): void {
		$mode     = Stock::get_own_mode( $variation );
		$managed  = true === $variation->get_manage_stock( 'edit' );
		$stock    = $managed ? (string) wc_stock_amount( $variation->get_stock_quantity( 'edit' ) ) : '';
		$quantity = (string) Stock::get_made_to_order_quantity( $variation );
		$name     = self::variation_name( $variation );
		$sku      = $variation->get_sku( 'edit' );
		?>
		<tr class="cwcc-row" data-id="<?php echo esc_attr( $variation->get_id() ); ?>"
			data-availability="<?php echo esc_attr( $mode ); ?>"
			data-stock="<?php echo esc_attr( $stock ); ?>"
			data-quantity="<?php echo esc_attr( $quantity ); ?>"
			data-managed="<?php echo esc_attr( $managed ? '1' : '0' ); ?>"
			data-in-stock="<?php echo esc_attr( $variation->is_in_stock() ? '1' : '0' ); ?>"
			data-backorders="<?php echo esc_attr( $variation->backorders_allowed() ? '1' : '0' ); ?>">
			<td class="cwcc-check"><input type="checkbox" class="cwcc-select" aria-label="<?php echo esc_attr( $name ); ?>"></td>
			<td class="cwcc-name"><?php echo esc_html( $name ); ?><?php if ( '' !== $sku ) : ?><small><?php echo esc_html( $sku ); ?></small><?php endif; ?></td>
			<td>
				<select data-field="availability" aria-label="<?php esc_attr_e( 'Availability', 'casoware-craftclock' ); ?>">
					<?php self::render_options( self::variation_modes(), $mode ); ?>
				</select>
			</td>
			<td><input type="number" step="any" data-field="stock" value="<?php echo esc_attr( $stock ); ?>" aria-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"></td>
			<td><input type="number" step="1" min="0" data-field="quantity" value="<?php echo esc_attr( $quantity ); ?>" aria-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"></td>
			<td><?php self::render_summary( 'span', '', false ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Save the variation rows the user changed.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function save_variation_rows( $product_id ): void {
		foreach ( self::submitted_changes() as $id => $change ) {
			if ( $id === (int) $product_id || wp_get_post_parent_id( $id ) !== (int) $product_id ) {
				continue;
			}

			// Orders wait for the lock, and the values are read again under it. So no sale falls between reading and saving.
			Stock::locked(
				array( $id ),
				static function () use ( $id, $change ): void {
					clean_post_cache( $id );
					\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );

					$variation = wc_get_product( $id );
					if ( $variation instanceof \WC_Product_Variation && self::apply_change( $variation, $change, self::variation_name( $variation ) ) ) {
						$variation->save();
					}
				}
			);
		}
	}

	/**
	 * Rows submitted by the table: one JSON field, so many variations do not reach max_input_vars.
	 * WooCommerce has checked the nonce and the capability before the hooks that use this.
	 *
	 * @return array<int, array<string, array{0: string, 1: string}>> Product ID => field => array( value on page load, new value ).
	 */
	private static function submitted_changes(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above. apply_change() validates each value.
		$json = isset( $_POST[ self::CHANGES_FIELD ] ) ? wp_unslash( $_POST[ self::CHANGES_FIELD ] ) : '';
		$rows = is_string( $json ) ? json_decode( $json, true ) : null;

		$changes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $id => $fields ) {
			foreach ( is_array( $fields ) ? $fields : array() as $field => $pair ) {
				if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) && is_scalar( $pair[0] ) && is_scalar( $pair[1] ) ) {
					$changes[ absint( $id ) ][ $field ] = array( trim( (string) $pair[0] ), trim( (string) $pair[1] ) );
				}
			}
		}
		return $changes;
	}

	/**
	 * Set changed values on a product that is saved afterwards.
	 *
	 * A value is written only if the stored one is still what the user saw. Otherwise a sale or another
	 * editor changed it meanwhile, and the user is told instead.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $change  Field => array( value the user saw, new value ).
	 * @param string      $name    Name for messages.
	 * @return bool Whether anything was set.
	 */
	private static function apply_change( \WC_Product $product, array $change, string $name ): bool {
		$labels = array(
			'availability' => __( 'Availability', 'casoware-craftclock' ),
			'stock'        => __( 'Quantity in stock', 'casoware-craftclock' ),
			'quantity'     => __( 'Can be made to order', 'casoware-craftclock' ),
		);
		$stock  = $product->get_stock_quantity( 'edit' );
		$stored = array(
			'availability' => Stock::get_own_mode( $product ),
			'stock'        => null === $stock ? '' : (string) wc_stock_amount( $stock ),
			'quantity'     => (string) Stock::get_made_to_order_quantity( $product ),
		);
		$modes  = $product->is_type( 'variation' ) ? self::variation_modes() : self::product_modes();
		$new    = array();

		if ( $product->is_type( 'variable' ) && 'buckets' === $stored['availability'] ) {
			$stored['availability'] = 'follow'; // Has no meaning there, and the editor shows it that way.
		}
		if ( $product->is_type( 'variable' ) ) {
			unset( $modes['buckets'] );
		}

		foreach ( array_intersect_key( $change, $labels ) as $field => list( $seen, $value ) ) {
			$valid = match ( $field ) {
				'availability' => isset( $modes[ $value ] ),
				'stock'        => is_numeric( $value ),
				'quantity'     => rest_is_integer( $value ) && $value >= 0,
			};

			if ( ! $valid ) {
				/* translators: 1: product or variation, 2: field label, 3: submitted value */
				self::add_error( sprintf( __( '%1$s: %2$s was not saved. "%3$s" is not a valid value.', 'casoware-craftclock' ), $name, $labels[ $field ], $value ) );
				continue;
			}

			$value = match ( $field ) {
				'availability' => $value,
				'stock'        => (string) wc_stock_amount( $value ),
				'quantity'     => (string) (int) $value,
			};

			if ( $value === $stored[ $field ] || $value === $seen ) {
				continue;
			}

			if ( $seen !== $stored[ $field ] ) {
				$current = 'availability' === $field ? ( $modes[ $stored[ $field ] ] ?? $stored[ $field ] ) : $stored[ $field ];
				/* translators: 1: product or variation, 2: field label, 3: current value */
				self::add_error( sprintf( __( '%1$s: %2$s was not saved, because it has changed to %3$s since you opened the page.', 'casoware-craftclock' ), $name, $labels[ $field ], '' === $current ? '-' : $current ) );
				continue;
			}

			$new[ $field ] = $value;
		}

		$mode = $new['availability'] ?? null;
		if ( null === $mode && 'buckets' === $stored['availability'] && $product->is_type( array( 'simple', 'variation' ) ) ) {
			$mode = 'buckets'; // Buckets need managed stock without backorders, also when the submitted form says otherwise.
		}

		try {
			Stock::set_availability( $product, $mode, isset( $new['quantity'] ) ? (int) $new['quantity'] : null );
		} catch ( \InvalidArgumentException $exception ) {
			self::add_error( $name . ': ' . $exception->getMessage() );
			return false;
		}

		if ( isset( $new['stock'] ) && true === $product->get_manage_stock( 'edit' ) ) {
			$product->set_stock_quantity( wc_stock_amount( $new['stock'] ) );
		}

		return array() !== $new;
	}

	/**
	 * Show a message after the save, the way WooCommerce does.
	 */
	private static function add_error( string $message ): void {
		if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error( esc_html( $message ) );
		}
	}

	/**
	 * Show the mode in a variation's row, which is collapsed most of the time.
	 *
	 * @param \WP_Post $variation_post Variation post.
	 */
	public static function render_variation_badge( $variation_post ): void {
		$variation = wc_get_product( $variation_post );
		if ( $variation instanceof \WC_Product_Variation ) {
			echo wp_kses_post( self::badge_html( $variation ) );
		}
	}

	/**
	 * Render the fields in a variation's panel.
	 *
	 * @param int      $loop           Position in the list.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation_post Variation post.
	 */
	public static function render_variation_fields( $loop, $variation_data, $variation_post ): void {
		$variation = wc_get_product( $variation_post );
		if ( ! $variation instanceof \WC_Product_Variation ) {
			return;
		}

		$loop     = (int) $loop;
		$mode     = Stock::get_own_mode( $variation );
		$quantity = (string) Stock::get_made_to_order_quantity( $variation );

		echo '<div class="cwcc-variation-fields">';
		woocommerce_wp_select(
			array(
				'id'            => "cwcc_availability{$loop}",
				'name'          => "cwcc_availability[{$loop}]",
				'class'         => 'cwcc-variation-mode',
				'value'         => $mode,
				'label'         => __( 'Availability', 'casoware-craftclock' ),
				'options'       => self::variation_modes(),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
		woocommerce_wp_text_input( self::quantity_field( "cwcc_made_to_order_quantity{$loop}", "cwcc_made_to_order_quantity[{$loop}]", $quantity, 'form-row form-row-last' ) );
		self::render_summary( 'p', 'form-row form-row-full' );
		printf( '<input type="hidden" name="cwcc_original_availability[%d]" value="%s">', (int) $loop, esc_attr( $mode ) );
		printf( '<input type="hidden" name="cwcc_original_made_to_order_quantity[%d]" value="%s">', (int) $loop, esc_attr( $quantity ) );
		echo '</div>';
	}

	/**
	 * Set the panel's values before WooCommerce saves the variation. It has checked the nonce and capability.
	 *
	 * @param \WC_Product_Variation $variation Variation about to be saved.
	 * @param int                   $loop      Position in the submitted fields.
	 */
	public static function save_variation_fields( $variation, $loop ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! $variation instanceof \WC_Product || ! isset( $_POST['cwcc_availability'][ $loop ] ) ) {
			return;
		}

		$value = static fn( string $field ): string => isset( $_POST[ $field ][ $loop ] ) && is_scalar( $_POST[ $field ][ $loop ] )
			? trim( sanitize_text_field( wp_unslash( $_POST[ $field ][ $loop ] ) ) )
			: '';
		// phpcs:enable

		self::apply_change(
			$variation,
			array(
				'availability' => array( $value( 'cwcc_original_availability' ), $value( 'cwcc_availability' ) ),
				'quantity'     => array( $value( 'cwcc_original_made_to_order_quantity' ), $value( 'cwcc_made_to_order_quantity' ) ),
			),
			self::variation_name( $variation )
		);
	}

	/**
	 * Show mode and counts in the products list and the stock report. Items without a mode stay as they are.
	 *
	 * @param string      $html    WooCommerce's text, for example "<mark>In stock</mark> (2)".
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function add_badge_to_stock_html( $html, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return $html;
		}

		$badge = $product->is_type( 'variable' ) ? self::variations_badge_html( $product ) : '';
		if ( '' !== $badge || Stock::is_bucket( $product ) ) {
			// The badge has the counts. WooCommerce's number is only a part, or product-level stock that is not used.
			$html = preg_replace( '/ \([^()<>]*\)$/', '', (string) $html );
		}
		if ( '' === $badge && '' !== Stock::get_mode( $product ) ) {
			$badge = self::badge_html( $product );
		}
		return '' === $badge ? $html : "$html<br>$badge";
	}

	/**
	 * Badge with the mode of an item, or its counts.
	 */
	private static function badge_html( \WC_Product $product ): string {
		if ( Stock::is_bucket( $product ) ) {
			return self::badge(
				'buckets',
				self::counts_text( wc_stock_amount( $product->get_stock_quantity() ), Stock::get_made_to_order_quantity( $product ) ),
				self::product_modes()['buckets']
			);
		}

		$mode = Stock::get_own_mode( $product );
		if ( 'follow' !== $mode || ! $product->is_type( 'variation' ) ) {
			return self::badge( $mode, self::product_modes()[ $mode ] );
		}

		$followed      = Stock::get_mode( $product );
		$made_to_order = 'made_to_order' === $followed || ( '' === $followed && Stock::has_tag( $product ) );
		return self::badge(
			'follow',
			$made_to_order ? __( 'Follows product: made to order', 'casoware-craftclock' ) : __( 'Follows product: in stock', 'casoware-craftclock' )
		);
	}

	/**
	 * Badge with the totals over the variations that sell from both counts, or an empty string if there are none.
	 */
	private static function variations_badge_html( \WC_Product $product ): string {
		if ( ! self::is_stock_management_on() ) {
			return '';
		}

		$children = $product->get_children();
		$buckets  = 0;
		$ready    = 0;
		$made     = 0;

		// Read from the meta cache, in one query for each product: loading 200 variation objects would slow the list down.
		update_meta_cache( 'post', $children );
		foreach ( $children as $id ) {
			if ( 'buckets' === get_post_meta( $id, Stock::MODE_META, true ) && 'yes' === get_post_meta( $id, '_manage_stock', true ) ) {
				++$buckets;
				$ready += max( 0, wc_stock_amount( get_post_meta( $id, '_stock', true ) ) );
				$made  += max( 0, (int) get_post_meta( $id, Stock::QUANTITY_META, true ) );
			}
		}

		return 0 === $buckets ? '' : self::badge(
			'buckets',
			self::counts_text( $ready, $made ),
			/* translators: 1: number of variations that sell from stock first and are then made to order, 2: number of variations */
			sprintf( __( 'In stock first, then made to order: %1$d of %2$d variations', 'casoware-craftclock' ), $buckets, count( $children ) )
		);
	}

	private static function badge( string $mode, string $text, string $title = '' ): string {
		return '<span class="cwcc-badge cwcc-badge-' . esc_attr( $mode ) . '"' . ( '' === $title ? '' : ' title="' . esc_attr( $title ) . '"' ) . '>' . esc_html( $text ) . '</span>';
	}

	/**
	 * Both counts as text.
	 *
	 * @param int|float $ready In stock.
	 * @param int       $made  Can be made to order.
	 */
	private static function counts_text( $ready, int $made ): string {
		/* translators: 1: units in stock, 2: units that can be made to order */
		return sprintf( __( '%1$s in stock · %2$s can be made', 'casoware-craftclock' ), $ready, $made );
	}

	/**
	 * Show what was promised for an order line, on the order screen only.
	 *
	 * @param int            $item_id Order line ID.
	 * @param \WC_Order_Item $item    Order line.
	 */
	public static function render_order_item_split( $item_id, $item ): void {
		$promise = $item instanceof \WC_Order_Item_Product ? Order_Stock::get_promise( $item ) : null;
		if ( ! $promise ) {
			return;
		}

		$parts = array(
			__( 'In stock:', 'casoware-craftclock' )      => $promise['ready'],
			__( 'Made to order:', 'casoware-craftclock' ) => $promise['made_to_order'],
		);
		foreach ( array_filter( $parts ) as $label => $quantity ) {
			// WooCommerce's class for the small lines under the item name.
			echo '<div class="wc-order-item-sku cwcc-order-item-split"><strong>' . esc_html( $label ) . '</strong> ' . esc_html( (string) $quantity ) . '</div>';
		}
	}

	/**
	 * Attribute values of a variation, or its ID when it has none.
	 */
	private static function variation_name( \WC_Product $variation ): string {
		$name = wp_strip_all_tags( wc_get_formatted_variation( $variation, true, false ) );
		return '' === $name ? '#' . $variation->get_id() : $name;
	}

	private static function is_stock_management_on(): bool {
		return 'yes' === get_option( 'woocommerce_manage_stock' );
	}

	/**
	 * WooCommerce's out of stock threshold.
	 */
	private static function no_stock_amount(): int {
		return absint( get_option( 'woocommerce_notify_no_stock_amount', 0 ) );
	}

	/**
	 * Warnings that the script shows while a variable product tracks stock on its own and has none.
	 * Its status then comes from that stock. Backorders are only worth a warning when variations have their own counts.
	 */
	private static function render_product_stock_warnings( \WC_Product $product ): void {
		self::render_warning( __( 'Stock is tracked for the whole product and is 0, so the shop lists the product as out of stock, whatever its variations have. Turn off Stock management here.', 'casoware-craftclock' ), 'cwcc-product-out-of-stock cwcc-off' );
		if ( $product->is_type( 'variable' ) && '' !== self::variations_badge_html( $product ) ) {
			self::render_warning( __( 'Stock is tracked for the whole product and is 0, so the product is listed as on backorder, whatever its variations have. Turn off Stock management here.', 'casoware-craftclock' ), 'cwcc-product-on-backorder cwcc-off' );
		}
	}

	/**
	 * Arguments of the made-to-order quantity input.
	 */
	private static function quantity_field( string $id, string $name, string $value, string $wrapper_class ): array {
		return array(
			'id'                => $id,
			'name'              => $name,
			'value'             => $value,
			'label'             => __( 'Can be made to order', 'casoware-craftclock' ),
			'type'              => 'number',
			'custom_attributes' => array(
				'min'  => '0',
				'step' => '1',
			),
			'desc_tip'          => true,
			'description'       => __( 'How many more can be sold with the lead time. Counts down with each sale.', 'casoware-craftclock' ),
			'wrapper_class'     => $wrapper_class . ' cwcc-quantity-field',
		);
	}

	/**
	 * Render the line that the script fills with what shoppers see.
	 */
	private static function render_summary( string $tag, string $classes, bool $with_label = true ): void {
		printf(
			'<%1$s class="%2$s">%3$s<span class="cwcc-summary" aria-live="polite"></span></%1$s>',
			tag_escape( $tag ),
			esc_attr( trim( $classes . ' cwcc-summary-line' ) ),
			$with_label ? '<strong>' . esc_html__( 'Shoppers see:', 'casoware-craftclock' ) . '</strong> ' : ''
		);
	}

	/**
	 * Texts for the summary, as the shop shows them. A product page text left empty falls back to the text in the cart.
	 *
	 * @return array<string, string>
	 */
	private static function shopper_texts(): array {
		return array(
			'ready_to_ship' => Settings::get_product_text( 'ready_text' ) ?: (string) Settings::get( 'in_stock_value' ),
			'made_to_order' => Settings::get_product_text( 'made_to_order_text' ) ?: (string) Settings::get( 'made_to_order_label' ),
			'out_of_stock'  => __( 'Out of stock', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own text.
			/* translators: 1: text while units are in stock, 2: number of units, 3: text for made-to-order units */
			'then_one'      => __( '%1$s, after %2$s unit: %3$s', 'casoware-craftclock' ),
			/* translators: 1: text while units are in stock, 2: number of units, 3: text for made-to-order units */
			'then'          => __( '%1$s, after %2$s units: %3$s', 'casoware-craftclock' ),
			'counts_off'    => __( 'The counts are not used while stock management is off in WooCommerce > Settings > Products > Inventory.', 'casoware-craftclock' ),
		);
	}

	private static function render_warning( string $message, string $classes = '' ): void {
		echo '<div class="cwcc-warning ' . esc_attr( $classes ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Render select options.
	 *
	 * @param array<string, string> $options Value => label.
	 */
	private static function render_options( array $options, string $selected ): void {
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $selected, $value, false ), esc_html( $label ) );
		}
	}

	/**
	 * Modes of a variation.
	 *
	 * @return array<string, string>
	 */
	private static function variation_modes(): array {
		return array( 'follow' => __( 'Follow product', 'casoware-craftclock' ) ) + self::product_modes();
	}

	/**
	 * Modes of a product. The script removes the last one for a variable product, whose variations have the counts.
	 *
	 * @return array<string, string>
	 */
	private static function product_modes(): array {
		return array(
			'follow'        => __( 'Follow the made-to-order tag', 'casoware-craftclock' ),
			'ready'         => __( 'In stock only', 'casoware-craftclock' ),
			'made_to_order' => __( 'Made to order only', 'casoware-craftclock' ),
			'buckets'       => __( 'In stock first, then made to order', 'casoware-craftclock' ),
		);
	}
}
