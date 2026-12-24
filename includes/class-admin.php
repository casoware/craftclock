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
	private const PANEL_ID      = 'cwcc_availability_data';
	private const TABLE_ACTION  = 'cwcc_availability_table';

	/**
	 * Register admin hooks.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// Product editor: Availability tab.
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_product_panel' ) );
		add_action( 'wp_ajax_' . self::TABLE_ACTION, array( __CLASS__, 'send_variations_table' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_row' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_variation_rows' ), 20 );

		// Product editor: variation panels. The inventory hook sits in a section that is hidden while
		// "Manage stock?" is off, so the fields use the pricing hook, which is always visible.
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'render_variation_fields' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation_fields' ), 10, 2 );

		add_filter( 'woocommerce_admin_stock_html', array( __CLASS__, 'add_counts_to_stock_html' ), 10, 2 );

		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_order_item_meta' ) );
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'render_order_item_split' ), 10, 2 );
	}

	/**
	 * Load the script and styles on the product editor.
	 */
	public static function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}

		wp_enqueue_style( 'cwcc-admin', CWCC_URL . 'assets/css/admin.css', array(), CWCC_VERSION );
		wp_enqueue_script( 'cwcc-admin', CWCC_URL . 'assets/js/admin.js', array( 'jquery', 'wc-admin-variation-meta-boxes' ), CWCC_VERSION, true );
	}

	/**
	 * Add the Availability tab after Inventory.
	 *
	 * @param array $tabs Product data tabs.
	 * @return array
	 */
	public static function add_product_tab( array $tabs ): array {
		$tabs['cwcc_availability'] = array(
			'label'    => __( 'Availability', 'casoware-craftclock' ),
			'target'   => self::PANEL_ID,
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 25,
		);
		return $tabs;
	}

	/**
	 * Render the tab. The table of a variable product loads when the tab is opened.
	 */
	public static function render_product_panel(): void {
		global $product_object;

		if ( ! $product_object instanceof \WC_Product ) {
			return;
		}

		$labels = self::state_labels();
		?>
		<div id="<?php echo esc_attr( self::PANEL_ID ); ?>" class="panel woocommerce_options_panel hidden"
			data-product="<?php echo esc_attr( $product_object->get_id() ); ?>"
			data-action="<?php echo esc_attr( self::TABLE_ACTION ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::TABLE_ACTION ) ); ?>"
			data-states="<?php echo esc_attr( wp_json_encode( $labels ) ); ?>"
			data-stock-management="<?php echo esc_attr( self::is_stock_management_on() ? '1' : '0' ); ?>"
			data-no-stock="<?php echo esc_attr( self::no_stock_amount() ); ?>"
			data-tagged="<?php echo esc_attr( Stock::has_tag( $product_object ) ? '1' : '0' ); ?>">
			<input type="hidden" id="cwcc-availability-changes" name="<?php echo esc_attr( self::CHANGES_FIELD ); ?>" value="" autocomplete="off">
			<div class="options_group show_if_simple" data-cwcc-type="simple">
				<?php self::render_stock_management_warning(); ?>
				<table class="cwcc-availability">
					<thead><?php self::render_column_headings( false ); ?></thead>
					<tbody><?php self::render_row( $product_object, false ); ?></tbody>
				</table>
			</div>
			<div class="options_group show_if_variable" data-cwcc-type="variable"></div>
		</div>
		<?php
	}

	/**
	 * Ajax: current product mode and variations table. Also used after WooCommerce saves variations on its own.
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
	 * Render the product mode and one row for each variation.
	 */
	private static function render_variations_table( \WC_Product $product ): void {
		$mode = Stock::get_own_mode( $product );
		$mode = 'buckets' === $mode ? 'follow' : $mode; // Buckets have no meaning on a variable product.

		self::render_stock_management_warning();

		if (
			self::is_stock_management_on() &&
			$product->get_manage_stock( 'edit' ) &&
			'no' === $product->get_backorders( 'edit' ) &&
			$product->get_stock_quantity( 'edit' ) <= self::no_stock_amount()
		) {
			self::render_warning( __( 'Stock is tracked for the whole product and is 0, so the shop lists the product as out of stock. Turn off Stock management in the Inventory tab.', 'casoware-craftclock' ) );
		}

		$children = $product->get_children();
		_prime_post_caches( $children );
		$variations = array_filter( array_map( 'wc_get_product', $children ) );
		?>
		<p class="form-field cwcc-product-mode">
			<label for="cwcc-product-mode"><?php esc_html_e( 'Product', 'casoware-craftclock' ); ?></label>
			<select id="cwcc-product-mode" data-id="<?php echo esc_attr( $product->get_id() ); ?>" data-was="<?php echo esc_attr( $mode ); ?>">
				<?php self::render_options( self::product_modes(), $mode ); ?>
			</select>
			<?php echo wc_help_tip( __( 'Used by every variation set to Follow product.', 'casoware-craftclock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</p>
		<?php if ( $variations ) : ?>
			<div class="cwcc-scroll">
				<table class="cwcc-availability">
					<thead>
						<?php self::render_column_headings( true ); ?>
						<tr class="cwcc-fill">
							<td></td>
							<td class="cwcc-fill-target" data-all="<?php esc_attr_e( 'Fill all', 'casoware-craftclock' ); ?>" data-selected="<?php /* translators: %d: number of selected rows */ esc_attr_e( 'Fill %d selected', 'casoware-craftclock' ); ?>"><?php esc_html_e( 'Fill all', 'casoware-craftclock' ); ?></td>
							<td>
								<select data-fill="availability" aria-label="<?php esc_attr_e( 'Availability', 'casoware-craftclock' ); ?>">
									<?php self::render_options( array( '' => __( 'No change', 'casoware-craftclock' ) ) + self::variation_modes(), '' ); ?>
								</select>
							</td>
							<td><input type="number" step="any" data-fill="stock" aria-label="<?php esc_attr_e( 'Ready to ship', 'casoware-craftclock' ); ?>"></td>
							<td><input type="number" step="1" min="0" data-fill="quantity" aria-label="<?php esc_attr_e( 'Made to order', 'casoware-craftclock' ); ?>"></td>
							<td><button type="button" class="button cwcc-apply"><?php esc_html_e( 'Apply', 'casoware-craftclock' ); ?></button></td>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $variations as $variation ) {
							self::render_row( $variation, true );
						}
						?>
					</tbody>
				</table>
			</div>
			<?php
		endif;
	}

	/**
	 * Render the column headings.
	 */
	private static function render_column_headings( bool $for_variations ): void {
		?>
		<tr>
			<?php if ( $for_variations ) : ?>
				<th class="cwcc-check"><input type="checkbox" class="cwcc-select-all" aria-label="<?php esc_attr_e( 'Select all', 'casoware-craftclock' ); ?>"></th>
				<th><?php esc_html_e( 'Variation', 'casoware-craftclock' ); ?></th>
			<?php endif; ?>
			<th><?php esc_html_e( 'Availability', 'casoware-craftclock' ); ?></th>
			<?php // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
			<th><?php echo esc_html__( 'Ready to ship', 'casoware-craftclock' ) . wc_help_tip( __( 'Units on the shelf: the WooCommerce stock quantity. Sold first.', 'casoware-craftclock' ) ); ?></th>
			<th><?php echo esc_html__( 'Made to order', 'casoware-craftclock' ) . wc_help_tip( __( 'How many more can be sold with a lead time. Used by stock buckets.', 'casoware-craftclock' ) ); ?></th>
			<?php // phpcs:enable ?>
			<th><?php esc_html_e( 'State', 'casoware-craftclock' ); ?></th>
		</tr>
		<?php
	}

	/**
	 * Render the row of a variation or simple product. The data attributes hold the values the user started from.
	 */
	private static function render_row( \WC_Product $product, bool $is_variation ): void {
		$mode     = Stock::get_own_mode( $product );
		$managed  = true === $product->get_manage_stock( 'edit' );
		$stock    = $managed ? (string) wc_stock_amount( $product->get_stock_quantity( 'edit' ) ) : '';
		$quantity = (string) Stock::get_made_to_order_quantity( $product );
		$state    = Stock::get_state( $product );
		$name     = $is_variation ? self::variation_name( $product ) : $product->get_name();
		?>
		<tr class="cwcc-row" data-id="<?php echo esc_attr( $product->get_id() ); ?>"
			data-availability="<?php echo esc_attr( $mode ); ?>"
			data-stock="<?php echo esc_attr( $stock ); ?>"
			data-quantity="<?php echo esc_attr( $quantity ); ?>"
			data-managed="<?php echo esc_attr( $managed ? '1' : '0' ); ?>"
			data-in-stock="<?php echo esc_attr( $product->is_in_stock() ? '1' : '0' ); ?>"
			data-backorders="<?php echo esc_attr( $product->backorders_allowed() ? '1' : '0' ); ?>">
			<?php if ( $is_variation ) : ?>
				<td class="cwcc-check"><input type="checkbox" class="cwcc-select" aria-label="<?php echo esc_attr( $name ); ?>"></td>
				<td class="cwcc-name"><?php echo esc_html( $name ); ?><?php if ( '' !== $product->get_sku( 'edit' ) ) : ?><small><?php echo esc_html( $product->get_sku( 'edit' ) ); ?></small><?php endif; ?></td>
			<?php endif; ?>
			<td>
				<select data-field="availability" aria-label="<?php esc_attr_e( 'Availability', 'casoware-craftclock' ); ?>">
					<?php self::render_options( $is_variation ? self::variation_modes() : self::simple_modes(), $mode ); ?>
				</select>
			</td>
			<td><input type="number" step="any" data-field="stock" value="<?php echo esc_attr( $stock ); ?>" aria-label="<?php esc_attr_e( 'Ready to ship', 'casoware-craftclock' ); ?>"></td>
			<td><input type="number" step="1" min="0" data-field="quantity" value="<?php echo esc_attr( $quantity ); ?>" aria-label="<?php esc_attr_e( 'Made to order', 'casoware-craftclock' ); ?>"></td>
			<td><span class="cwcc-state cwcc-state-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( self::state_labels()[ $state ] ?? $state ); ?></span></td>
		</tr>
		<?php
	}

	/**
	 * Save the product's own row (simple product) or mode (variable product) with the rest of the product.
	 *
	 * @param \WC_Product $product Product about to be saved, with the submitted values set.
	 */
	public static function save_product_row( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$change = self::submitted_changes()[ $product->get_id() ] ?? array();
		unset( $change['stock'] ); // The simple product row edits WooCommerce's own quantity field.
		self::apply_change( $product, $change, $product->get_name() );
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
				$id,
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
	 * Rows submitted by the Availability tab: one JSON field, so many variations do not reach max_input_vars.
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
			'stock'        => __( 'Ready to ship', 'casoware-craftclock' ),
			'quantity'     => __( 'Made to order', 'casoware-craftclock' ),
		);
		$stock  = $product->get_stock_quantity( 'edit' );
		$stored = array(
			'availability' => Stock::get_own_mode( $product ),
			'stock'        => null === $stock ? '' : (string) wc_stock_amount( $stock ),
			'quantity'     => (string) Stock::get_made_to_order_quantity( $product ),
		);
		$modes  = $product->is_type( 'variable' ) ? self::product_modes() : self::variation_modes();
		$new    = array();

		if ( $product->is_type( 'variable' ) && 'buckets' === $stored['availability'] ) {
			$stored['availability'] = 'follow'; // As shown in the tab.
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
		$quantity = Stock::get_made_to_order_quantity( $variation );

		echo '<div class="cwcc-variation-fields">';
		woocommerce_wp_select(
			array(
				'id'            => "cwcc_availability{$loop}",
				'name'          => "cwcc_availability[{$loop}]",
				'class'         => 'cwcc-variation-mode select short',
				'value'         => $mode,
				'label'         => __( 'Availability', 'casoware-craftclock' ),
				'options'       => self::variation_modes(),
				'desc_tip'      => true,
				'description'   => __( 'Stock buckets sell the stock quantity first, then the made-to-order quantity.', 'casoware-craftclock' ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => "cwcc_made_to_order_quantity{$loop}",
				'name'              => "cwcc_made_to_order_quantity[{$loop}]",
				'value'             => $quantity,
				'label'             => __( 'Made-to-order quantity', 'casoware-craftclock' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
				'desc_tip'          => true,
				'description'       => __( 'How many more can be sold with a lead time once the stock quantity is 0.', 'casoware-craftclock' ),
				'wrapper_class'     => 'form-row form-row-last cwcc-variation-quantity' . ( 'buckets' === $mode ? '' : ' hidden' ),
			)
		);
		printf( '<input type="hidden" name="cwcc_original_availability[%d]" value="%s">', (int) $loop, esc_attr( $mode ) );
		printf( '<input type="hidden" name="cwcc_original_made_to_order_quantity[%d]" value="%s">', (int) $loop, esc_attr( (string) $quantity ) );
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
	 * Show both counts in the products list and the stock report.
	 *
	 * @param string      $html    WooCommerce's text, for example "<mark>In stock</mark> (2)".
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function add_counts_to_stock_html( $html, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return $html;
		}

		if ( Stock::is_bucket( $product ) ) {
			$counts = self::counts_text( wc_stock_amount( $product->get_stock_quantity() ), Stock::get_made_to_order_quantity( $product ) );
		} elseif ( $product->is_type( 'variable' ) ) {
			$counts = self::variations_counts_text( $product );
		} else {
			return $html;
		}

		// The counts replace WooCommerce's number, which is only the ready part or an unused product-level stock.
		return '' === $counts ? $html : preg_replace( '/ \([^()<>]*\)$/', '', (string) $html ) . '<br><small>' . esc_html( $counts ) . '</small>';
	}

	/**
	 * Totals over the bucket variations of a product, or an empty string if it has none.
	 */
	private static function variations_counts_text( \WC_Product $product ): string {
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

		if ( 0 === $buckets ) {
			return '';
		}

		$counts = self::counts_text( $ready, $made );
		return count( $children ) === $buckets
			? $counts
			/* translators: 1: counts such as "2 ready, 5 made to order", 2: number of variations with stock buckets, 3: number of variations */
			: sprintf( __( '%1$s in %2$d of %3$d variations', 'casoware-craftclock' ), $counts, $buckets, count( $children ) );
	}

	/**
	 * Both counts as text.
	 *
	 * @param int|float $ready Ready to ship.
	 * @param int       $made  Made to order.
	 */
	private static function counts_text( $ready, int $made ): string {
		/* translators: 1: units ready to ship, 2: units that can be made to order */
		return sprintf( __( '%1$s ready, %2$s made to order', 'casoware-craftclock' ), $ready, $made );
	}

	/**
	 * Hide the raw split on the order screen. render_order_item_split() shows it as text.
	 *
	 * @param array $keys Hidden order line meta keys.
	 * @return array
	 */
	public static function hide_order_item_meta( array $keys ): array {
		return array_values( array_unique( array_merge( $keys, array( '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', '_cwcc_ready_taken', '_cwcc_made_to_order_taken' ) ) ) );
	}

	/**
	 * Show what was promised for an order line, on the order screen only.
	 *
	 * @param int            $item_id Order line ID.
	 * @param \WC_Order_Item $item    Order line.
	 */
	public static function render_order_item_split( $item_id, $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $item->meta_exists( '_cwcc_ready_quantity' ) ) {
			return;
		}

		$parts = array(
			__( 'Ready to ship:', 'casoware-craftclock' ) => (int) $item->get_meta( '_cwcc_ready_quantity' ),
			__( 'Made to order:', 'casoware-craftclock' ) => (int) $item->get_meta( '_cwcc_made_to_order_quantity' ),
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

	private static function render_stock_management_warning(): void {
		if ( ! self::is_stock_management_on() ) {
			self::render_warning( __( 'Stock management is off in WooCommerce > Settings > Products > Inventory. Stock buckets need it.', 'casoware-craftclock' ) );
		}
	}

	private static function render_warning( string $message ): void {
		echo '<div class="inline notice notice-warning cwcc-warning"><p>' . esc_html( $message ) . '</p></div>';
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
		return array(
			'follow'        => __( 'Follow product', 'casoware-craftclock' ),
			'ready'         => __( 'Ready to ship', 'casoware-craftclock' ),
			'made_to_order' => __( 'Made to order', 'casoware-craftclock' ),
			'buckets'       => __( 'Stock buckets', 'casoware-craftclock' ),
		);
	}

	/**
	 * Modes of a simple product.
	 *
	 * @return array<string, string>
	 */
	private static function simple_modes(): array {
		return array( 'follow' => __( 'Follow tag', 'casoware-craftclock' ) ) + self::variation_modes();
	}

	/**
	 * Modes of a variable product. Quantities belong to its variations.
	 *
	 * @return array<string, string>
	 */
	private static function product_modes(): array {
		return array_diff_key( self::simple_modes(), array( 'buckets' => '' ) );
	}

	/**
	 * Text for each state.
	 *
	 * @return array<string, string>
	 */
	private static function state_labels(): array {
		return array(
			'ready_to_ship' => __( 'Ready to ship', 'casoware-craftclock' ),
			'made_to_order' => __( 'Made to order', 'casoware-craftclock' ),
			'out_of_stock'  => __( 'Out of stock', 'casoware-craftclock' ),
		);
	}
}
