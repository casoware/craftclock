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
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'render_order_item_split' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'render_version_notice' ) );

		// WooCommerce, and with it its version, loads after this plugin.
		add_action( 'plugins_loaded', array( __CLASS__, 'add_availability_hooks' ) );
	}

	/**
	 * Register everything that shows or changes the availability of an item.
	 */
	public static function add_availability_hooks(): void {
		if ( ! Stock::is_supported() ) {
			return;
		}

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// Inventory tab. This hook runs also when stock management is off; the script puts the fields next to WooCommerce's own.
		add_action( 'woocommerce_product_options_stock_status', array( __CLASS__, 'render_product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_fields' ), PHP_INT_MAX );

		// Variation panels. The inventory hook sits in a section that is hidden while "Manage stock?" is off,
		// so the fields use the pricing hook, which is always visible, and the script moves the quantity.
		add_action( 'woocommerce_variation_header', array( __CLASS__, 'render_variation_badge' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'render_variation_fields' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation_fields' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_variable_product_before_variations', array( __CLASS__, 'render_variations_tab_warnings' ) );

		// Table for many variations.
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_bulk_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_bulk_panel' ) );
		add_action( 'wp_ajax_' . self::TABLE_ACTION, array( __CLASS__, 'send_variations_table' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_variation_rows' ), 20 );

		// Quick and bulk edit. WooCommerce saves with priority 10.
		add_action( 'quick_edit_custom_box', array( __CLASS__, 'render_seen_stock' ), 10, 2 );
		add_action( 'woocommerce_product_bulk_and_quick_edit', array( __CLASS__, 'watch_list_edit' ), 9 );
		add_action( 'woocommerce_product_bulk_edit_end', array( __CLASS__, 'render_bulk_edit_field' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'save_bulk_edit' ) );

		add_filter( 'woocommerce_admin_stock_html', array( __CLASS__, 'add_badge_to_stock_html' ), 10, 2 );
	}

	/**
	 * Say why the availability fields are missing with an older WooCommerce.
	 */
	public static function render_version_notice(): void {
		$screen  = get_current_screen();
		$screens = array( 'plugins', 'product', 'edit-product', Settings::SCREEN_ID );
		if ( Stock::is_supported() || ! defined( 'WC_VERSION' ) || ! $screen || ! in_array( $screen->id, $screens, true ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: required WooCommerce version, 2: installed WooCommerce version */
					__( 'Casoware CraftClock: Availability per product needs WooCommerce %1$s or newer, because older versions cannot keep both counts from being oversold. This store has %2$s. Until you update WooCommerce, only the made-to-order tag is used, and items set to “In stock first, then made to order” sell only what is in stock.', 'casoware-craftclock' ),
					Stock::MINIMUM_WOOCOMMERCE,
					WC_VERSION
				)
			)
		);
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
		if ( 'edit-product' === $screen->id ) {
			// The template of the row and its copy: which of the two there is depends on whose click handler runs first.
			wp_add_inline_script( 'inline-edit-post', "jQuery( function ( $ ) { $( '#the-list' ).on( 'click', '.editinline', function () { $( 'input[name=\"cwcc_seen_stock\"]' ).attr( 'value', $( this ).closest( 'tr' ).find( '[id^=\"woocommerce_inline_\"] .stock' ).text() ); } ); } );" );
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
		$quantity = (string) Stock::get_own_quantity( $product_object );
		$variable = $product_object->is_type( 'variable' );
		$totals   = $variable ? self::variation_totals( $product_object ) : null;
		$context  = array(
			'texts'           => self::shopper_texts(),
			'fields'          => self::field_texts(),
			'stockManagement' => self::is_stock_management_on(),
			'noStock'         => self::no_stock_amount(),
			'tagged'          => Stock::has_tag( $product_object ),
			'buckets'         => $totals && $totals['buckets'] > 0,
			'sharing'         => $totals['sharing'] ?? null,
			'variations'      => $totals['all'] ?? 0,
		);

		echo '<div id="cwcc-product-fields" class="show_if_simple show_if_variable" data-context="' . esc_attr( wp_json_encode( $context ) ) . '">';
		woocommerce_wp_select(
			array(
				'id'            => 'cwcc_product_availability',
				'value'         => $mode,
				'label'         => __( 'Availability', 'casoware-craftclock' ),
				'options'       => self::product_modes(),
				'desc_tip'      => true,
				'description'   => __( 'Follow the made-to-order tag: made to order if the product has the tag.', 'casoware-craftclock' ) . ' ' . self::choices_help(),
				'wrapper_class' => 'show_if_simple show_if_variable',
			)
		);
		// The script puts this one in place of the other for a variable product.
		printf(
			'<span class="cwcc-variable-tip%s">%s</span>',
			$variable ? '' : ' cwcc-off',
			wc_help_tip( __( 'The default for variations set to Follow product. A variation with a choice of its own ignores it. In stock first, then made to order: the quantity of the product is the number of units that can be made, for all of them together. Units on the shelf are counted on the variations.', 'casoware-craftclock' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes the text.
		);
		woocommerce_wp_text_input( self::quantity_field( 'cwcc_product_made_to_order_quantity', 'cwcc_product_made_to_order_quantity', $quantity, 'show_if_simple' ) );
		self::render_summary( 'p', 'form-field show_if_simple' );
		self::render_product_stock_warnings( $product_object );
		if ( $totals ) {
			self::render_shared_stock( $product_object, $totals );
		}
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
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		if ( ! isset( $_POST['cwcc_product_availability'] ) || ! $product->is_type( array( 'simple', 'variable' ) ) ) {
			if ( Stock::has_bucket_meta( $product->get_id() ) || Stock::has_pool_meta( $product->get_id() ) ) {
				self::apply_form( $product, array(), $product->get_name() ); // The item gets another type. Its count can still have changed.
			}
			return;
		}

		$value = static fn( string $field ): string => isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';

		$change = array( 'availability' => array( $value( 'cwcc_original_product_availability' ), $value( 'cwcc_product_availability' ) ) );
		if ( $product->is_type( 'simple' ) && isset( $_POST['cwcc_product_made_to_order_quantity'] ) ) {
			$change['quantity'] = array( $value( 'cwcc_original_product_made_to_order_quantity' ), $value( 'cwcc_product_made_to_order_quantity' ) );
		}
		// phpcs:enable

		self::apply_form( $product, $change, $product->get_name() );
	}

	/**
	 * Apply what a form of WooCommerce's says about an item, and save the item here when a count or the mode changes.
	 *
	 * WooCommerce saves the item right after this. That is too late for the counts: an order could take units between
	 * the comparison and that save. So both happen while orders wait.
	 *
	 * @param \WC_Product $product Product with the submitted values set. It was loaded before orders had to wait.
	 * @param array       $change  As for apply_change().
	 * @param string      $name    Name for messages.
	 * @param mixed       $seen    Quantity in stock that the user saw. Null when WooCommerce has compared it with the one it loaded.
	 */
	private static function apply_form( \WC_Product $product, array $change, string $name, $seen = null ): void {
		$save = static fn() => Stock::locked(
			array( $product->get_id() ),
			static function () use ( $product, $change, $name, $seen ): void {
				$fresh   = self::load_fresh( $product->get_id() ) ?: $product;
				$changed = self::apply_change( $product, $change, $name, $fresh );

				// Also when the item gets or loses its two counts now: units can have been sold until this moment.
				if ( in_array( 'buckets', array( Stock::get_own_mode( $fresh ), Stock::get_own_mode( $product ) ), true ) || Stock::get_pool_id( $product ) ) {
					$loaded = wc_stock_amount( $seen ?? $product->get_data()['stock_quantity'] );
					$stored = wc_stock_amount( $fresh->get_stock_quantity( 'edit' ) );
					$new    = wc_stock_amount( $product->get_stock_quantity( 'edit' ) );
					if ( $loaded !== $stored && $new !== $stored ) {
						$product->set_stock_quantity( $stored );
						if ( $new !== $loaded && $product->get_manage_stock() ) {
							self::add_conflict( $name, Stock::is_pool( $product ) ? self::field_texts()['pool'] : __( 'Quantity in stock', 'casoware-craftclock' ), (string) $stored );
						}
						$changed = true;
					}
					$changed = $changed || array_key_exists( 'stock_quantity', $product->get_changes() );
				}

				if ( $changed ) {
					$product->save();
				}
			}
		);
		try {
			$save();
		} catch ( Busy ) {
			self::add_busy( $name );
			if ( array_key_exists( 'stock_quantity', $product->get_changes() ) && true === $product->get_manage_stock( 'edit' ) && ( Stock::has_two_counts( $product->get_id() ) || Stock::has_pool_meta( $product->get_id() ) ) ) {
				$product->set_stock_quantity( Stock::read_exact_quantities( $product )['ready'] );
				Stock::skip_count( $product );
			}
		}
	}

	/**
	 * Quick edit does not send the number the user saw. The script puts it here when the row opens.
	 *
	 * @param string $column    Column.
	 * @param string $post_type Post type.
	 */
	public static function render_seen_stock( $column, $post_type ): void {
		if ( 'price' === $column && 'product' === $post_type ) {
			echo '<input type="hidden" name="cwcc_seen_stock" value="">';
		}
	}

	/**
	 * Before WooCommerce applies quick or bulk edit to an item. It has not checked the nonce yet, and does not save without it.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function watch_list_edit( $product_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! Stock::has_bucket_meta( (int) $product_id ) && ! Stock::has_pool_meta( (int) $product_id ) && empty( $_REQUEST['cwcc_bulk_edit_availability'] ) ) {
			return;
		}
		if ( ! empty( $_REQUEST['woocommerce_quick_edit'] ) ) {
			$seen = isset( $_REQUEST['cwcc_seen_stock'] ) && is_numeric( $_REQUEST['cwcc_seen_stock'] ) ? wc_stock_amount( sanitize_text_field( wp_unslash( $_REQUEST['cwcc_seen_stock'] ) ) ) : null;
			$save = static function ( $product ) use ( &$save, $product_id, $seen ): void {
				if ( $product->get_id() === (int) $product_id && true === $product->get_manage_stock( 'edit' ) ) {
					remove_action( 'woocommerce_before_product_object_save', $save, 5 );
					self::apply_form( $product, array(), $product->get_name(), $seen );
				}
			};
			add_action( 'woocommerce_before_product_object_save', $save, 5 );
		} elseif ( empty( $_REQUEST['change_stock'] ) ) {
			// Bulk edit writes the count that it loaded, also when it has to change something else.
			add_filter(
				'woocommerce_update_product_stock_query',
				static fn( $sql, $id, $stock, $operation ) => (int) $id === (int) $product_id && 'set' === $operation
					? $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->postmeta} SET meta_value = meta_value WHERE post_id = %d AND meta_key = '_stock'", $id )
					: $sql,
				10,
				4
			);
		}
		// phpcs:enable
	}

	/**
	 * Availability in WooCommerce's part of bulk edit, to set many products at once.
	 */
	public static function render_bulk_edit_field(): void {
		?>
		<label>
			<span class="title"><?php esc_html_e( 'Availability', 'casoware-craftclock' ); ?></span>
			<span class="input-text-wrap">
				<select class="cwcc-bulk-edit" name="cwcc_bulk_edit_availability">
					<?php self::render_options( array( '' => __( '— No change —', 'casoware-craftclock' ) ) + self::product_modes(), '' ); ?>
				</select>
			</span>
		</label>
		<?php
	}

	/**
	 * WooCommerce has checked the nonce and the capability, and has saved its own fields.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function save_bulk_edit( $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
		$mode = isset( $_REQUEST['cwcc_bulk_edit_availability'] ) ? sanitize_key( wp_unslash( $_REQUEST['cwcc_bulk_edit_availability'] ) ) : '';
		if ( ! isset( self::product_modes()[ $mode ] ) || ! $product->is_type( array( 'simple', 'variable' ) ) ) {
			return;
		}
		try {
			Stock::locked(
				array( $product->get_id() ),
				static function () use ( $product, $mode ): void {
					$fresh = self::load_fresh( $product->get_id() );
					if ( $fresh && Stock::get_own_mode( $fresh ) !== $mode ) {
						Stock::set_availability( $fresh, $mode, null );
						$fresh->save();
					}
				}
			);
		} catch ( Busy ) {
			self::add_busy( $product->get_name() );
		}
	}

	/**
	 * Load an item past the caches of this request.
	 */
	private static function load_fresh( int $id ): ?\WC_Product {
		clean_post_cache( $id );
		\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
		return wc_get_product( $id ) ?: null;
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
			<?php self::render_product_stock_warnings( $product_object ); ?>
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
			self::render_warning( __( 'Stock management is off in WooCommerce > Settings > Products > Inventory. Items set to “In stock first, then made to order” are not for sale without it.', 'casoware-craftclock' ) );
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
						<th class="cwcc-check" data-label="<?php esc_attr_e( 'Select all', 'casoware-craftclock' ); ?>"><input type="checkbox" class="cwcc-select-all" aria-label="<?php esc_attr_e( 'Select all', 'casoware-craftclock' ); ?>"></th>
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
						<td class="cwcc-in-stock" data-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"><input type="number" step="any" data-fill="stock" aria-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"></td>
						<td class="cwcc-can-be-made" data-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"><input type="number" step="1" min="0" data-fill="quantity" aria-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"></td>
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
		$quantity = (string) Stock::get_own_quantity( $variation );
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
			<td class="cwcc-in-stock" data-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"><input type="number" step="any" data-field="stock" value="<?php echo esc_attr( $stock ); ?>" aria-label="<?php esc_attr_e( 'In stock', 'casoware-craftclock' ); ?>"></td>
			<td class="cwcc-can-be-made" data-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"><input type="number" step="1" min="0" data-field="quantity" value="<?php echo esc_attr( $quantity ); ?>" aria-label="<?php esc_attr_e( 'Can be made', 'casoware-craftclock' ); ?>"></td>
			<td class="cwcc-shoppers-see" data-label="<?php esc_attr_e( 'Shoppers see', 'casoware-craftclock' ); ?>"><?php self::render_summary( 'span', '', false ); ?></td>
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
			try {
				Stock::locked(
					array( $id ),
					static function () use ( $id, $change ): void {
						$variation = self::load_fresh( $id );
						if ( $variation instanceof \WC_Product_Variation && self::apply_change( $variation, $change, self::variation_name( $variation ) ) ) {
							$variation->save();
						}
					}
				);
			} catch ( Busy ) {
				$variation = wc_get_product( $id );
				self::add_busy( $variation instanceof \WC_Product_Variation ? self::variation_name( $variation ) : "#$id" );
			}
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
	 * @param array       $change  Field => array( value the user saw, new value ). "has_pool": see Stock::set_availability().
	 * @param string      $name    Name for messages.
	 * @param \WC_Product $fresh   The same item with its stored values, if $product has others already.
	 * @return bool Whether anything was set.
	 */
	private static function apply_change( \WC_Product $product, array $change, string $name, ?\WC_Product $fresh = null ): bool {
		$labels = array(
			'availability' => __( 'Availability', 'casoware-craftclock' ),
			'stock'        => __( 'Quantity in stock', 'casoware-craftclock' ),
			'quantity'     => __( 'Can be made to order', 'casoware-craftclock' ),
		);
		$fresh ??= $product;
		$chosen  = $change['availability'][1] ?? null;
		$stock   = true === $fresh->get_manage_stock( 'edit' ) ? $fresh->get_stock_quantity( 'edit' ) : null; // An old number can still be stored.
		$stored  = array(
			'availability' => Stock::get_own_mode( $fresh ),
			'stock'        => null === $stock ? '' : (string) wc_stock_amount( $stock ),
			'quantity'     => (string) Stock::get_own_quantity( $fresh ),
		);
		$modes   = $product->is_type( 'variation' ) ? self::variation_modes() : self::product_modes();
		$new     = array();

		$was_variable = $fresh->is_type( 'variable' );
		if ( $product->is_type( 'variable' ) !== $was_variable && 'buckets' === $stored['availability'] ) {
			// The number of the product means something else with the other type, so the mode ends unless it is chosen again.
			$stored['availability'] = 'follow';
			if ( isset( $change['availability'] ) ) {
				$change['availability'][0] = 'follow';
			}
		}

		// Only "In stock first, then made to order" shows this count. In the other modes it stays as it is stored.
		if ( null !== $chosen && 'buckets' !== $chosen ) {
			unset( $change['quantity'] );
		}
		$shown = self::shown_mode( $fresh, $chosen ?? $stored['availability'] );
		if ( 'made_to_order' === $shown ) {
			$labels['stock'] = $labels['quantity'];
		}
		// A variation that uses the pool counts its own units when it has a number, and only then.
		$uses_pool = 'buckets' === $shown && 'follow' === ( $chosen ?? $stored['availability'] ) && $product->is_type( 'variation' );

		foreach ( array_intersect_key( $change, $labels ) as $field => list( $seen, $value ) ) {
			if ( 'quantity' === $field && '' === $value ) {
				$value = '0';
			}
			$valid = match ( $field ) {
				'availability' => isset( $modes[ $value ] ),
				'stock'        => is_numeric( $value ) || ( '' === $value && $uses_pool ),
				'quantity'     => rest_is_integer( $value ) && $value >= 0,
			};

			if ( ! $valid ) {
				/* translators: 1: product or variation, 2: field label, 3: submitted value */
				self::add_error( sprintf( __( '%1$s: %2$s was not saved. "%3$s" is not a valid value.', 'casoware-craftclock' ), $name, $labels[ $field ], $value ) );
				continue;
			}

			$value = match ( $field ) {
				'availability' => $value,
				'stock'        => '' === $value ? '' : (string) wc_stock_amount( $value ),
				'quantity'     => (string) (int) $value,
			};

			if ( $value === $stored[ $field ] || $value === $seen ) {
				continue;
			}

			if ( $seen !== $stored[ $field ] ) {
				$current = 'availability' === $field ? ( $modes[ $stored[ $field ] ] ?? $stored[ $field ] ) : $stored[ $field ];
				self::add_conflict( $name, $labels[ $field ], $current );
				continue;
			}

			$new[ $field ] = $value;
		}

		$mode = $new['availability'] ?? null;
		if ( null === $mode && 'buckets' === $stored['availability'] && $product->is_type( array( 'simple', 'variable', 'variation' ) ) ) {
			$mode = 'buckets'; // Buckets need managed stock without backorders, also when the submitted form says otherwise.
		}

		try {
			Stock::set_availability( $product, $mode, isset( $new['quantity'] ) ? (int) $new['quantity'] : null, $change['has_pool'] ?? null );
		} catch ( \InvalidArgumentException $exception ) {
			self::add_error( $name . ': ' . $exception->getMessage() );
			if ( Stock::REFUSED_UNDER_POOL === $exception->getCode() ) {
				// WooCommerce saves a variation's form anyway, filled in for that choice: stock management locked and so not sent.
				$product->set_manage_stock( $fresh->get_manage_stock( 'edit' ) );
				$product->set_stock_quantity( $fresh->get_stock_quantity( 'edit' ) );
				$product->set_stock_status( $fresh->get_stock_status( 'edit' ) );
				$product->set_backorders( $fresh->get_backorders( 'edit' ) );
				$product->set_low_stock_amount( $fresh->get_low_stock_amount( 'edit' ) );
			}
			return false;
		}

		if ( isset( $new['stock'] ) && $uses_pool ) {
			$product->set_manage_stock( '' !== $new['stock'] );
		}
		if ( isset( $new['stock'] ) && true === $product->get_manage_stock( 'edit' ) ) {
			$product->set_stock_quantity( wc_stock_amount( $new['stock'] ) );
		}

		return array() !== $new;
	}

	/**
	 * The mode that decides which counts the editor shows for an item: its own, or the one of the product it follows.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param string      $mode    Mode chosen for it.
	 * @return string "follow" when the tag decides.
	 */
	private static function shown_mode( \WC_Product $product, string $mode ): string {
		$parent = 'follow' === $mode && $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : null;
		return $parent ? Stock::get_own_mode( $parent ) : $mode;
	}

	/**
	 * Say that a value was not saved because someone else changed it.
	 */
	private static function add_conflict( string $name, string $label, string $current ): void {
		/* translators: 1: product or variation, 2: field label, 3: current value */
		self::add_error( sprintf( __( '%1$s: %2$s was not saved, because it has changed to %3$s since you opened the page.', 'casoware-craftclock' ), $name, $label, '' === $current ? '-' : $current ) );
	}

	private static function add_busy( string $name ): void {
		/* translators: %s: product or variation */
		self::add_error( sprintf( __( '%s: availability and quantities were not saved, because orders are using the item right now. Please try again.', 'casoware-craftclock' ), $name ) );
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
		$quantity = (string) Stock::get_own_quantity( $variation );

		echo '<div class="cwcc-variation-fields">';
		woocommerce_wp_select(
			array(
				'id'            => "cwcc_availability{$loop}",
				'name'          => "cwcc_availability[{$loop}]",
				'class'         => 'cwcc-variation-mode',
				'value'         => $mode,
				'label'         => __( 'Availability', 'casoware-craftclock' ),
				'options'       => self::variation_modes(),
				'desc_tip'      => true,
				'description'   => __( 'Follow product: the choice on the Inventory tab of the product.', 'casoware-craftclock' ) . ' ' . self::choices_help(),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
		woocommerce_wp_text_input( self::quantity_field( "cwcc_made_to_order_quantity{$loop}", "cwcc_made_to_order_quantity[{$loop}]", $quantity, 'form-row form-row-last' ) );
		// In place of that field for a variation that uses the number of its product. The script fills it.
		printf(
			'<p class="form-row form-row-last cwcc-pool cwcc-off"><label>%1$s</label> %2$s <span class="cwcc-pool-count"></span></p>',
			esc_html__( 'Can be made to order', 'casoware-craftclock' ),
			wc_help_tip( __( 'One number for all variations. Change it on the Inventory tab of the product.', 'casoware-craftclock' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes the text.
		);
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

		$change = array( 'availability' => array( $value( 'cwcc_original_availability' ), $value( 'cwcc_availability' ) ) );
		if ( isset( $_POST['cwcc_made_to_order_quantity'][ $loop ] ) ) {
			$change['quantity'] = array( $value( 'cwcc_original_made_to_order_quantity' ), $value( 'cwcc_made_to_order_quantity' ) );
		}
		// With Update, WooCommerce saves the changed variations before the product. The script sends what the product gets.
		if ( isset( $_POST['cwcc_product_choice'] ) ) {
			$change['has_pool'] = 'buckets' === sanitize_key( wp_unslash( $_POST['cwcc_product_choice'] ) );
		}
		// phpcs:enable

		self::apply_form( $variation, $change, self::variation_name( $variation ) );
	}

	/**
	 * Show the counts in the products list and the stock report, for items that can be made to order.
	 * The others stay as WooCommerce shows them.
	 *
	 * @param string      $html    WooCommerce's text, for example "<mark>In stock</mark> (2)".
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function add_badge_to_stock_html( $html, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return $html;
		}

		// The tag alone changes what "In stock" says, and no other status.
		$is_tagged = '' === Stock::get_mode( $product ) && Stock::has_tag( $product );
		if ( $is_tagged && ! $product->is_type( 'variable' ) && ( ! $product->is_type( array( 'simple', 'variation' ) ) || ! $product->is_in_stock() || $product->is_on_backorder() ) ) {
			return $html;
		}

		$on_shelf = true; // Whether "In stock" is right.
		if ( $product->is_type( 'variable' ) ) {
			$totals = self::variation_totals( $product );
			if ( Stock::is_pool( $product ) ) {
				$badge = self::badge(
					'buckets',
					self::counts_text( $totals['ready'], $totals['made'] ),
					/* translators: 1: number of variations that sell units that can be made for the whole product, 2: number of variations */
					sprintf( __( 'One number of units that can be made, shared by %1$d of %2$d variations', 'casoware-craftclock' ), $totals['drawing'], $totals['all'] )
				);
				$on_shelf = $totals['ready'] > 0;
			} elseif ( $totals['buckets'] > 0 ) {
				$badge = self::badge(
					'buckets',
					self::counts_text( $totals['ready'], $totals['made'] ),
					/* translators: 1: number of variations that sell from stock first and are then made to order, 2: number of variations */
					sprintf( __( 'In stock first, then made to order: %1$d of %2$d variations', 'casoware-craftclock' ), $totals['buckets'], $totals['all'] )
				);
				$warning  = self::get_product_stock_warning( $product );
				$badge   .= '' === $warning ? '' : '<br>' . self::badge( 'warning', __( 'Product stock is used up', 'casoware-craftclock' ), $warning );
				$on_shelf = $totals['ready'] > 0 || $totals['buckets'] < $totals['all'];
			} elseif ( $is_tagged && ( ! $product->is_in_stock() || $product->is_on_backorder() ) ) {
				return $html;
			} elseif ( $totals['made_to_order'] > 0 && $totals['made_to_order'] === $totals['all'] ) {
				$badge    = self::badge( 'made_to_order', self::made_to_order_text( $totals['limit'] ) );
				$on_shelf = false;
			} elseif ( $totals['made_to_order'] > 0 ) {
				/* translators: 1: number of variations that are made to order, 2: number of variations */
				return "$html<br>" . self::badge( 'made_to_order', sprintf( __( 'Made to order: %1$d of %2$d variations', 'casoware-craftclock' ), $totals['made_to_order'], $totals['all'] ) );
			} else {
				return $html;
			}
		} elseif ( $is_tagged || in_array( Stock::get_mode( $product ), array( 'made_to_order', 'buckets' ), true ) ) {
			$badge    = self::badge_html( $product );
			$on_shelf = Stock::is_bucket( $product ) && Stock::get_ready_quantity( $product ) > 0;
		} else {
			return $html;
		}

		// The badge has the counts. WooCommerce's number is only a part, or product-level stock that is not used.
		$html = (string) preg_replace( '/ \([^()<>]*\)$/', '', (string) $html );
		if ( ! $on_shelf && $product->is_in_stock() && ! $product->is_on_backorder() ) {
			$html = (string) preg_replace( '/^<mark[^>]*>[^<]*<\/mark>/', '', $html );
		}
		return '' === $html ? $badge : "$html<br>$badge";
	}

	/**
	 * Badge with the mode of an item, or its counts.
	 */
	private static function badge_html( \WC_Product $product ): string {
		if ( Stock::is_bucket( $product ) ) {
			$made = Stock::get_made_to_order_quantity( $product );
			return self::badge(
				'buckets',
				Stock::has_pool_only( $product ) ? self::made_to_order_text( $made ) : self::counts_text( wc_stock_amount( $product->get_stock_quantity() ), $made ),
				Stock::get_pool_id( $product ) ? __( 'The units that can be made are shared by all variations', 'casoware-craftclock' ) : self::product_modes()['buckets']
			);
		}

		$mode  = Stock::get_own_mode( $product );
		$shown = Stock::get_mode( $product );
		$limit = true === $product->managing_stock() ? wc_stock_amount( $product->get_stock_quantity() ) : null; // Not the stock of the whole product.
		if ( 'follow' !== $mode || ! $product->is_type( 'variation' ) ) {
			$mode = 'follow' === $mode && Stock::has_tag( $product ) ? 'made_to_order' : $mode;
			return self::badge( $mode, 'made_to_order' === $mode ? self::made_to_order_text( $limit ) : self::product_modes()[ $mode ] );
		}
		if ( 'made_to_order' === $shown ) {
			return self::badge( 'follow', self::made_to_order_text( $limit, __( 'Follows product: made to order', 'casoware-craftclock' ) ) );
		}
		return self::badge(
			'follow',
			'' === $shown && Stock::has_tag( $product ) ? __( 'Follows product: made to order', 'casoware-craftclock' ) : __( 'Follows product: in stock', 'casoware-craftclock' )
		);
	}

	/**
	 * What the variations of a product add up to.
	 *
	 * @return array{all: int, buckets: int, ready: int|float, made: int, drawing: int, made_to_order: int, limit: int|float|null, sharing: array<string, int>}
	 *         Variations; those with both counts, and their counts, with the pool counted once; those that use the pool; those set to made to order only, and how many
	 *         units of them can be made, or null without a limit; and by their own choice, those that use the stock of
	 *         the whole product while it has one.
	 */
	private static function variation_totals( \WC_Product $product ): array {
		$children = $product->get_children();
		$counted  = self::is_stock_management_on();
		$shared   = $counted && true === $product->get_manage_stock( 'edit' );
		$followed = Stock::get_own_mode( $product );
		$followed = 'follow' === $followed && Stock::has_tag( $product ) ? 'made_to_order' : $followed;
		$totals   = array(
			'all'           => count( $children ),
			'buckets'       => 0,
			'ready'         => 0,
			'made'          => 0,
			'drawing'       => 0,
			'made_to_order' => 0,
			'limit'         => 0,
			'sharing'       => array(
				'follow'        => 0,
				'ready'         => 0,
				'made_to_order' => 0,
			),
		);
		$no_limit   = false;
		$uses_share = false;
		$is_pool    = Stock::is_pool( $product );

		// Read from the meta cache, in one query for each product: loading 200 variation objects would slow the list down.
		update_meta_cache( 'post', $children );
		foreach ( $children as $id ) {
			$own     = get_post_meta( $id, Stock::MODE_META, true ) ?: 'follow';
			$mode    = 'follow' === $own ? $followed : $own;
			$managed = $counted && 'yes' === get_post_meta( $id, '_manage_stock', true );
			$stock   = $managed ? max( 0, wc_stock_amount( get_post_meta( $id, '_stock', true ) ) ) : 0;

			if ( ! $managed && isset( $totals['sharing'][ $own ] ) ) {
				++$totals['sharing'][ $own ];
			}
			if ( $is_pool && ( 'follow' === $own || ( ! $managed && 'buckets' !== $own ) ) ) {
				++$totals['drawing'];
				$totals['ready'] += $stock;
			} elseif ( 'buckets' === $mode && $managed ) {
				++$totals['buckets'];
				$totals['ready'] += $stock;
				$totals['made']  += max( 0, (int) get_post_meta( $id, Stock::QUANTITY_META, true ) );
			} elseif ( 'made_to_order' === $mode ) {
				++$totals['made_to_order'];
				$totals['limit'] += $stock;
				$uses_share       = $uses_share || ( ! $managed && $shared );
				$no_limit         = $no_limit || ( ! $managed && ! $shared );
			}
		}

		if ( $is_pool ) {
			$totals['made'] += max( 0, (int) $product->get_stock_quantity( 'edit' ) );
		}
		if ( $uses_share ) {
			$totals['limit'] += max( 0, wc_stock_amount( $product->get_stock_quantity( 'edit' ) ) );
		}
		if ( $no_limit ) {
			$totals['limit'] = null;
		}
		return $totals;
	}

	/**
	 * Whether a product has variations that sell from both counts.
	 */
	private static function has_bucket_variations( \WC_Product $product ): bool {
		return $product->is_type( 'variable' ) && self::variation_totals( $product )['buckets'] > 0;
	}

	private static function badge( string $mode, string $text, string $title = '' ): string {
		// In a narrow column a line may end between the parts, never between a number and what it counts.
		$parts = explode( ' · ', esc_html( $text ) );
		$html  = count( $parts ) < 2 ? $parts[0] : '<span>' . implode( ' ·</span> <span>', $parts ) . '</span>';
		return '<span class="cwcc-badge cwcc-badge-' . esc_attr( $mode ) . '"' . ( '' === $title ? '' : ' title="' . esc_attr( $title ) . '"' ) . '>' . $html . '</span>';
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
	 * "Made to order", with the number that limits sales if there is one.
	 *
	 * @param int|float|null $limit Units that can be made, or null without a limit.
	 * @param string         $text  Text to use instead of "Made to order".
	 */
	private static function made_to_order_text( $limit, string $text = '' ): string {
		$text = '' === $text ? __( 'Made to order', 'casoware-craftclock' ) : $text;
		/* translators: 1: "Made to order", 2: units that can be made to order */
		return null === $limit ? $text : sprintf( __( '%1$s · %2$s can be made', 'casoware-craftclock' ), $text, $limit );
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
	 * Attribute values of a variation, or its ID when it has no attributes. WooCommerce leaves out the values in names of
	 * variations with three attributes or more, and always those that stand for any value.
	 */
	public static function variation_name( \WC_Product $variation ): string {
		$values = array();
		foreach ( $variation->get_attributes() as $name => $value ) {
			$values[] = '' === $value
				/* translators: %s: name of an attribute, for example "Color" */
				? sprintf( __( 'Any %s', 'casoware-craftclock' ), wc_attribute_label( $name, $variation ) )
				: wc_get_formatted_variation( array( "attribute_$name" => $value ), true, false );
		}
		return $values ? wp_strip_all_tags( implode( ', ', $values ) ) : '#' . $variation->get_id();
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
	 * What is wrong when a variable product tracks stock on its own and has none left: WooCommerce then lists the
	 * whole product by that stock. An empty string when nothing is.
	 *
	 * @param \WC_Product $product Variable product.
	 * @return string out-of-stock, on-backorder or an empty string.
	 */
	private static function get_product_stock_problem( \WC_Product $product ): string {
		if ( true !== $product->managing_stock() || $product->get_stock_quantity() > self::no_stock_amount() || Stock::is_pool( $product ) ) {
			return '';
		}
		return $product->backorders_allowed() ? 'on-backorder' : 'out-of-stock';
	}

	/**
	 * Text for it, also for the REST API.
	 *
	 * @param \WC_Product $product Variable product.
	 * @return string Empty when there is no problem.
	 */
	public static function get_product_stock_warning( \WC_Product $product ): string {
		$problem = self::get_product_stock_problem( $product );
		return '' === $problem ? '' : self::product_stock_warnings()[ $problem ];
	}

	/**
	 * @return array<string, string>
	 */
	private static function product_stock_warnings(): array {
		return array(
			'out-of-stock' => __( 'Stock is tracked for the whole product and is used up, so the shop lists the product as out of stock, whatever its variations have. Turn off Stock management on the Inventory tab of the product.', 'casoware-craftclock' ),
			'on-backorder' => __( 'Stock is tracked for the whole product and is used up, so the shop lists the product as on backorder, whatever its variations have. Turn off Stock management on the Inventory tab of the product.', 'casoware-craftclock' ),
		);
	}

	/**
	 * Render both warnings. Only the one that applies is visible, and the script follows what the user changes.
	 */
	private static function render_product_stock_warnings( \WC_Product $product ): void {
		$problem = self::has_bucket_variations( $product ) ? self::get_product_stock_problem( $product ) : '';
		foreach ( self::product_stock_warnings() as $key => $message ) {
			self::render_warning( $message, "cwcc-product-$key" . ( $key === $problem ? '' : ' cwcc-off' ) );
		}
	}

	/**
	 * Say below the quantity of a variable product which variations use it, and warn when it counts different things.
	 * From the last save. The script moves both to the quantity, which is visible only while the product has one.
	 *
	 * @param \WC_Product $product Variable product.
	 * @param array       $totals  From variation_totals().
	 */
	private static function render_shared_stock( \WC_Product $product, array $totals ): void {
		$sharing = $totals['sharing'];
		$count   = array_sum( $sharing );
		$mode    = Stock::get_own_mode( $product );
		$made    = in_array( $mode, array( 'made_to_order', 'buckets' ), true ) || ( 'ready' !== $mode && Stock::has_tag( $product ) ); // What those that follow are.
		$sharing[ $made ? 'made_to_order' : 'ready' ] += $sharing['follow'];

		printf(
			'<span class="description cwcc-shared-stock">%s</span>',
			esc_html(
				$count > 0
					/* translators: 1: number of variations that use the quantity of the product, 2: number of variations */
					? sprintf( __( 'Shared by %1$d of %2$d variations: those that do not manage their own stock.', 'casoware-craftclock' ), $count, $totals['all'] )
					: __( 'Not used: every variation counts its own stock. Turn off Stock management here.', 'casoware-craftclock' )
			)
		);
		// Instead of that text while the quantity is the number of units that can be made for all of them.
		printf(
			'<span class="description cwcc-pool-help cwcc-off">%s</span>',
			esc_html__( 'For the variations that follow the product. Units on the shelf are counted on each variation and sell first.', 'casoware-craftclock' )
		);
		self::render_warning(
			__( 'Some of these variations are in stock and some are made to order, but this quantity counts their units as one number. Turn on “Manage stock?” on the variations to count them separately.', 'casoware-craftclock' ),
			'cwcc-shared-mixed' . ( $sharing['ready'] > 0 && $sharing['made_to_order'] > 0 ? '' : ' cwcc-off' )
		);
	}

	/**
	 * Warnings above the variations.
	 */
	public static function render_variations_tab_warnings(): void {
		global $product_object;

		if ( $product_object instanceof \WC_Product ) {
			self::render_product_stock_warnings( $product_object );
		}
	}

	/**
	 * What the choices mean that products and variations have in common.
	 */
	private static function choices_help(): string {
		return __( 'In stock only: never made to order. Made to order only: always made to order. In stock first, then made to order: two numbers, units in stock and units that can be made.', 'casoware-craftclock' );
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
			/* translators: %s: number of units that can be made to order */
			'none_to_make'  => __( 'Out of stock: %s can be made', 'casoware-craftclock' ),
			/* translators: %s: number of units that can be made to order */
			'none_shared'   => __( 'Out of stock: %s can be made for the whole product', 'casoware-craftclock' ),
			/* translators: 1: number of units that can be made to order, 2: number of units that still counts as out of stock */
			'few_to_make'   => __( 'Out of stock: %1$s can be made, and WooCommerce counts %2$s or fewer as out of stock', 'casoware-craftclock' ),
			'not_counted'   => __( 'Turn on stock management in WooCommerce > Settings > Products > Inventory to sell this item.', 'casoware-craftclock' ),
		);
	}

	/**
	 * What the script calls WooCommerce's stock fields in the modes that use them for something else.
	 *
	 * @return array<string, string>
	 */
	private static function field_texts(): array {
		return array(
			'stock'          => __( 'Quantity in stock (ready to ship)', 'casoware-craftclock' ),
			'made'           => __( 'Can be made to order', 'casoware-craftclock' ),
			'pool'           => __( 'Units that can be made, for all variations', 'casoware-craftclock' ),
			'poolHelp'       => __( 'One number for all variations. Change it on the Inventory tab of the product.', 'casoware-craftclock' ),
			'unshared'       => __( 'This variation does not use the shared number of the product.', 'casoware-craftclock' ),
			'useShared'      => __( 'Use the shared number', 'casoware-craftclock' ),
			'help'           => __( 'Out of stock at 0. For no limit, turn off Stock management.', 'casoware-craftclock' ),
			'helpVariation'  => __( 'Out of stock at 0. For no limit, turn off “Manage stock?”.', 'casoware-craftclock' ),
			'forSale'        => __( 'Can be ordered', 'casoware-craftclock' ),
			/* translators: %s: number of units */
			'stockToMade'    => __( 'Check this number: %s was the quantity in stock. It now counts units that can be made to order.', 'casoware-craftclock' ),
			/* translators: %s: number of units */
			'madeToStock'    => __( 'Check this number: %s was the quantity that can be made. It now counts units in stock, ready to ship.', 'casoware-craftclock' ),
			'rowStock'       => __( 'In stock', 'casoware-craftclock' ),
			'rowMade'        => __( 'Can be made', 'casoware-craftclock' ),
			'rowStockToMade' => __( 'Check: was in stock', 'casoware-craftclock' ),
			'rowMadeToStock' => __( 'Check: was can be made', 'casoware-craftclock' ),
			'noLimit'        => __( 'No limit', 'casoware-craftclock' ),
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
	 * Modes of a product. On a variable product the last one shares the quantity of the product between its variations.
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
