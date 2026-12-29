<?php
/**
 * Settings, defaults and the settings screen.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Settings {
	private const OPTION_NAME  = 'cwcc_settings';
	private const OPTION_GROUP = 'cwcc_settings';
	private const PAGE_SLUG    = 'casoware-craftclock';
	private const MENU_SLUG    = 'casoware'; // The menu that all Casoware plugins share. Whichever loads first adds it.
	public const SCREEN_ID     = self::MENU_SLUG . '_page_' . self::PAGE_SLUG;
	private const CAPABILITY   = 'manage_woocommerce';
	private const DOCS_URL     = 'https://casoware.github.io/craftclock/';
	private const AREAS        = array( 'cart', 'checkout', 'order', 'email' );
	// The Casoware symbol in one color. WordPress replaces the fill with the colors of the admin menu.
	private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><path fill="#a7aaad" fill-rule="evenodd" d="M18.5 0H81.5A18.5 18.5 0 0 1 100 18.5V81.5A18.5 18.5 0 0 1 81.5 100H18.5A18.5 18.5 0 0 1 0 81.5V18.5A18.5 18.5 0 0 1 18.5 0ZM18.5 9H81.5A9.5 9.5 0 0 1 91 18.5V81.5A9.5 9.5 0 0 1 81.5 91H18.5A9.5 9.5 0 0 1 9 81.5V18.5A9.5 9.5 0 0 1 18.5 9Z"/><rect fill="#a7aaad" x="8" y="45" width="15" height="10"/><rect fill="#a7aaad" x="45" y="77" width="10" height="15"/><path fill="#a7aaad" d="M69.80 30.20A28 28 0 1 0 69.80 69.80L58.49 58.49A12 12 0 1 1 58.49 41.51Z"/></svg>';
	// Tabs of the screen, and the settings that each one saves.
	private const TABS = array(
		'general'      => array( 'tag_slug', 'lead_time', 'made_to_order_label', 'show_in_stock', 'availability_label', 'in_stock_value' ),
		'availability' => array( 'ready_text', 'made_to_order_text', 'limited_text', 'switched_text', 'mixed_text', 'restock_made_to_order_to' ),
		'product'      => array( 'banner_in_stock_icon', 'banner_in_stock_text', 'banner_made_to_order_icon', 'banner_made_to_order_text', 'banner_lead_time_text', 'banner_mixed_icon', 'banner_mixed_text', 'banner_out_of_stock_icon', 'banner_out_of_stock_text', 'banner_style_mode', 'banner_style', 'hide_stock_line', 'option_status' ),
		'notice'       => array( 'global_title', 'global_text', 'global_style' ),
		'placements'   => array( 'areas', 'admin_summary_enabled', 'admin_summary_text' ),
		'restock'      => array( 'restock_emails' ), // Only while a plugin that keeps waiting customers is connected.
	);

	/**
	 * Register settings hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_menu', array( __CLASS__, 'remove_empty_menu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'option_page_capability_' . self::OPTION_GROUP, array( __CLASS__, 'get_capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CWCC_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'add_plugin_row_links' ), 10, 2 );
	}

	/**
	 * Capability for opening and saving the settings screen.
	 *
	 * WordPress requires manage_options for options.php unless a settings group says otherwise.
	 *
	 * @return string
	 */
	public static function get_capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$style = self::default_style();
		$areas = array();

		foreach ( self::AREAS as $area ) {
			$areas[ $area ] = array(
				'mode'       => 'global',
				'style_mode' => 'global',
				'title'      => '',
				'text'       => '',
				'style'      => $style,
			);
		}

		return array(
			'tag_slug'                  => 'made-to-order',
			'lead_time'                 => '',
			'made_to_order_label'       => __( 'Made to Order', 'casoware-craftclock' ),
			'show_in_stock'             => true,
			'availability_label'        => __( 'Availability', 'casoware-craftclock' ),
			'in_stock_value'            => __( 'In Stock', 'casoware-craftclock' ),
			'global_title'              => '{made_to_order_label}{lead_time_suffix}',
			'global_text'               => __( 'Please be advised that your order contains items made to order. Quoted shipping times begin after production of your order is completed. All items on the order will ship together.', 'casoware-craftclock' ),
			'global_style'              => $style,
			'areas'                     => $areas,
			'admin_summary_enabled'     => true,
			'admin_summary_text'        => '{made_to_order_label}{lead_time_suffix}',
			// Items with an availability of their own.
			'ready_text'                => '{in_stock_value}',
			'made_to_order_text'        => '{made_to_order_label}{lead_time_suffix}',
			'limited_text'              => __( 'Only {ready_quantity} available to ship immediately', 'casoware-craftclock' ),
			'switched_text'             => __( 'Made to order because this order contains other made-to-order items', 'casoware-craftclock' ),
			'mixed_text'                => __( 'In-stock items on this order ship together with the made-to-order items once those are finished. To get them sooner, please place a separate order for them.', 'casoware-craftclock' ),
			'restock_made_to_order_to'  => 'made_to_order',
			// Product page. The states of the banner are part of the keys, see Availability_Banner.
			'banner_in_stock_icon'      => '🚚',
			'banner_in_stock_text'      => __( 'This item is in stock for immediate shipment.', 'casoware-craftclock' ),
			'banner_made_to_order_icon' => '⏱️',
			'banner_made_to_order_text' => __( 'This item is made to order.', 'casoware-craftclock' ),
			'banner_lead_time_text'     => __( 'Current Production Lead Time: {lead_time}', 'casoware-craftclock' ),
			'banner_mixed_icon'         => '📦',
			'banner_mixed_text'         => __( 'Some options ship immediately. Make a selection below.', 'casoware-craftclock' ),
			'banner_out_of_stock_icon'  => '🚫',
			'banner_out_of_stock_text'  => __( 'This item is currently unavailable.', 'casoware-craftclock' ),
			'banner_style_mode'         => 'custom',
			'banner_style'              => array_merge(
				$style,
				array(
					'padding_vertical'   => 5,
					'padding_horizontal' => 5,
					'margin_top'         => 5,
					'margin_bottom'      => 15,
				)
			),
			'hide_stock_line'           => true,
			'option_status'             => true,
			'restock_emails'            => 'ask',
		);
	}

	/**
	 * Get merged settings.
	 *
	 * @return array
	 */
	public static function get_all(): array {
		$defaults = self::defaults();
		$saved    = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return self::merge_settings( $defaults, $saved );
	}

	/**
	 * Get a top-level setting.
	 *
	 * @param string $key Setting key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$settings = self::get_all();
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * Resolve a notice area with global/custom content and formatting applied.
	 *
	 * @param string $area Area key.
	 * @param string $lead_time Lead time to interpolate, normally current or snapshotted.
	 * @param string $label Made-to-order label the order was placed with. Empty for the current one.
	 * @return array
	 */
	public static function get_area_config( string $area, string $lead_time, string $label = '' ): array {
		$settings = self::with_label( self::get_all(), $label );
		$area_raw = isset( $settings['areas'][ $area ] ) && is_array( $settings['areas'][ $area ] )
			? $settings['areas'][ $area ]
			: array();

		$mode       = $area_raw['mode'] ?? 'global';
		$style_mode = $area_raw['style_mode'] ?? 'global';
		$enabled    = 'disabled' !== $mode;

		$title = 'custom' === $mode ? (string) ( $area_raw['title'] ?? '' ) : (string) $settings['global_title'];
		$text  = 'custom' === $mode ? (string) ( $area_raw['text'] ?? '' ) : (string) $settings['global_text'];
		$style = 'custom' === $style_mode && isset( $area_raw['style'] ) && is_array( $area_raw['style'] )
			? self::sanitize_style( $area_raw['style'], $settings['global_style'] )
			: $settings['global_style'];

		return array(
			'enabled' => $enabled,
			'title'   => self::interpolate( $title, $lead_time, $settings ),
			'text'    => self::interpolate( $text, $lead_time, $settings ),
			'style'   => $style,
		);
	}

	/**
	 * Resolve admin summary text.
	 *
	 * @param string $lead_time Snapshotted lead time.
	 * @param string $label Made-to-order label the order was placed with. Empty for the current one.
	 * @return string
	 */
	public static function get_admin_summary_text( string $lead_time, string $label = '' ): string {
		$settings = self::with_label( self::get_all(), $label );
		return self::interpolate( (string) $settings['admin_summary_text'], $lead_time, $settings );
	}

	/**
	 * Look of the availability banner.
	 */
	public static function get_banner_style(): array {
		$settings = self::get_all();
		return self::sanitize_style( 'global' === $settings['banner_style_mode'] ? $settings['global_style'] : $settings['banner_style'], $settings['global_style'] );
	}

	/**
	 * Resolve one of the texts for the product page and for items with a mode.
	 *
	 * @param string $key Setting key: one that ends in "_text", but none of a notice.
	 * @param int    $ready_quantity Units ready to ship.
	 * @return string
	 */
	public static function get_product_text( string $key, int $ready_quantity = 0 ): string {
		$settings = self::get_all();
		$text     = str_replace( '{ready_quantity}', (string) $ready_quantity, (string) $settings[ $key ] );
		return self::interpolate( $text, (string) $settings['lead_time'], $settings );
	}

	/**
	 * Register WordPress setting.
	 */
	public static function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Add the Casoware menu above WooCommerce, unless another Casoware plugin has done that.
	 */
	public static function add_menu(): void {
		if ( isset( $GLOBALS['admin_page_hooks'][ self::MENU_SLUG ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress colors only icons in this form.
		add_menu_page( 'Casoware', 'Casoware', self::CAPABILITY, self::MENU_SLUG, '', 'data:image/svg+xml;base64,' . base64_encode( self::MENU_ICON ), '55.4' );
	}

	/**
	 * Add the settings screen to it.
	 */
	public static function add_settings_page(): void {
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Casoware CraftClock', 'casoware-craftclock' ),
			'CraftClock' . Waiting_Customers::get_menu_count(),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' ),
			2
		);
		remove_submenu_page( self::MENU_SLUG, self::MENU_SLUG ); // WordPress repeats the menu as its first entry. It has no page.
	}

	/**
	 * Remove the Casoware menu for a user who can open none of its entries. Every Casoware plugin does this.
	 */
	public static function remove_empty_menu(): void {
		if ( empty( $GLOBALS['submenu'][ self::MENU_SLUG ] ) ) {
			remove_menu_page( self::MENU_SLUG );
		}
	}

	/**
	 * Load the styles of the settings screen, and WooCommerce's help tips.
	 */
	public static function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || self::SCREEN_ID !== $screen->id ) {
			return;
		}

		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'cwcc-settings', CWCC_URL . 'assets/css/settings.css', array(), CWCC_VERSION );

		// As WooCommerce starts them on its own screens, and also when a tip gets the focus.
		wp_enqueue_script( 'wc-jquery-tiptip' );
		wp_add_inline_script( 'wc-jquery-tiptip', "jQuery( function ( $ ) { $( '.cwcc-settings .woocommerce-help-tip' ).tipTip( { attribute: 'data-tip', fadeIn: 50, fadeOut: 50, delay: 200, keepAlive: true } ).on( 'focus', function () { $( this ).trigger( 'mouseenter' ); } ).on( 'blur', function () { $( this ).trigger( 'mouseleave' ); } ); } );" );
	}

	/**
	 * Address of the settings screen.
	 *
	 * @param string $tab Tab, or empty for the first one.
	 * @return string
	 */
	public static function get_url( string $tab = '' ): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . ( '' === $tab ? '' : '&tab=' . $tab ) );
	}

	/**
	 * Add Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function add_plugin_action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::get_url() ) . '">' . esc_html__( 'Settings', 'casoware-craftclock' ) . '</a>' );
		return $links;
	}

	/**
	 * Add the documentation to the links below the plugin's description.
	 *
	 * @param array  $links Links of a plugin.
	 * @param string $file  Main file of that plugin.
	 * @return array
	 */
	public static function add_plugin_row_links( $links, $file ) {
		if ( plugin_basename( CWCC_FILE ) === $file ) {
			$links['docs'] = '<a href="' . esc_url( self::DOCS_URL ) . '" aria-label="' . esc_attr__( 'Casoware CraftClock documentation', 'casoware-craftclock' ) . '">' . esc_html__( 'Docs', 'casoware-craftclock' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Sanitize what is about to be saved.
	 *
	 * A form of the settings screen says which tab it is. The settings of the other tabs then stay as they are.
	 * Without a tab the input is the whole option. That includes what this returns: WordPress sanitizes a new option twice.
	 *
	 * @param mixed $input Raw input.
	 * @return array All settings.
	 */
	public static function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = self::sanitize_all( $input );
		$tab   = $input['tab'] ?? '';
		if ( ! is_string( $tab ) || ! isset( self::TABS[ $tab ] ) ) {
			return $clean;
		}

		$stored = array_intersect_key( self::get_all(), $clean );
		return array_replace( $stored, array_intersect_key( $clean, array_flip( self::TABS[ $tab ] ) ) );
	}

	/**
	 * Sanitize all settings. What the input does not have gets its default.
	 */
	private static function sanitize_all( array $input ): array {
		$defaults = self::defaults();
		$output   = $defaults;

		$output['tag_slug']              = sanitize_title( (string) ( $input['tag_slug'] ?? $defaults['tag_slug'] ) );
		$output['lead_time']             = sanitize_text_field( (string) ( $input['lead_time'] ?? $defaults['lead_time'] ) );
		$output['made_to_order_label']   = sanitize_text_field( (string) ( $input['made_to_order_label'] ?? $defaults['made_to_order_label'] ) );
		$output['show_in_stock']         = ! empty( $input['show_in_stock'] );
		$output['availability_label']    = sanitize_text_field( (string) ( $input['availability_label'] ?? $defaults['availability_label'] ) );
		$output['in_stock_value']        = sanitize_text_field( (string) ( $input['in_stock_value'] ?? $defaults['in_stock_value'] ) );
		$output['global_title']          = sanitize_text_field( (string) ( $input['global_title'] ?? $defaults['global_title'] ) );
		$output['global_text']           = sanitize_textarea_field( (string) ( $input['global_text'] ?? $defaults['global_text'] ) );
		$output['global_style']          = self::sanitize_style( $input['global_style'] ?? array(), $defaults['global_style'] );
		$output['admin_summary_enabled'] = ! empty( $input['admin_summary_enabled'] );
		$output['admin_summary_text']    = sanitize_text_field( (string) ( $input['admin_summary_text'] ?? $defaults['admin_summary_text'] ) );

		foreach ( array( 'ready_text', 'made_to_order_text', 'limited_text', 'switched_text', 'banner_in_stock_icon', 'banner_in_stock_text', 'banner_made_to_order_icon', 'banner_made_to_order_text', 'banner_lead_time_text', 'banner_mixed_icon', 'banner_mixed_text', 'banner_out_of_stock_icon', 'banner_out_of_stock_text' ) as $key ) {
			$output[ $key ] = sanitize_text_field( (string) ( $input[ $key ] ?? $defaults[ $key ] ) );
		}
		$output['mixed_text']               = sanitize_textarea_field( (string) ( $input['mixed_text'] ?? $defaults['mixed_text'] ) );
		$output['restock_made_to_order_to'] = 'ready' === ( $input['restock_made_to_order_to'] ?? '' ) ? 'ready' : 'made_to_order';
		$output['banner_style_mode']        = 'global' === ( $input['banner_style_mode'] ?? '' ) ? 'global' : 'custom';
		$output['banner_style']             = self::sanitize_style( $input['banner_style'] ?? array(), $defaults['banner_style'] );
		$output['hide_stock_line']          = ! empty( $input['hide_stock_line'] );
		$output['option_status']            = ! empty( $input['option_status'] );
		$output['restock_emails']           = 'send' === ( $input['restock_emails'] ?? '' ) ? 'send' : 'ask';

		foreach ( self::AREAS as $area ) {
			$raw = isset( $input['areas'][ $area ] ) && is_array( $input['areas'][ $area ] )
				? $input['areas'][ $area ]
				: array();

			$mode = (string) ( $raw['mode'] ?? 'global' );
			if ( ! in_array( $mode, array( 'global', 'custom', 'disabled' ), true ) ) {
				$mode = 'global';
			}

			$style_mode = (string) ( $raw['style_mode'] ?? 'global' );
			if ( ! in_array( $style_mode, array( 'global', 'custom' ), true ) ) {
				$style_mode = 'global';
			}

			$output['areas'][ $area ] = array(
				'mode'       => $mode,
				'style_mode' => $style_mode,
				'title'      => sanitize_text_field( (string) ( $raw['title'] ?? '' ) ),
				'text'       => sanitize_textarea_field( (string) ( $raw['text'] ?? '' ) ),
				'style'      => self::sanitize_style( $raw['style'] ?? array(), $defaults['global_style'] ),
			);
		}

		return $output;
	}

	/**
	 * Render the settings screen: one tab at a time, each with a form of its own.
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses what is shown.
		$current = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		$labels  = array(
			'general'      => __( 'General', 'casoware-craftclock' ),
			'availability' => __( 'Availability', 'casoware-craftclock' ),
			'product'      => __( 'Product page', 'casoware-craftclock' ),
			'notice'       => __( 'Notice', 'casoware-craftclock' ),
			'placements'   => __( 'Placements', 'casoware-craftclock' ),
		);
		if ( has_filter( 'cwcc_waiting_customers' ) ) {
			$labels['restock'] = __( 'Restock emails', 'casoware-craftclock' );
		}
		$current = isset( $labels[ $current ] ) ? $current : 'general';
		?>
		<div class="wrap cwcc-settings">
			<h1><?php esc_html_e( 'Casoware CraftClock', 'casoware-craftclock' ); ?></h1>
			<?php settings_errors(); ?>
			<?php if ( ! class_exists( 'WooCommerce' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'WooCommerce is not active. Nothing on this screen has an effect without it.', 'casoware-craftclock' ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings', 'casoware-craftclock' ); ?>">
				<?php foreach ( $labels as $tab => $label ) : ?>
					<a href="<?php echo esc_url( self::get_url( $tab ) ); ?>" class="nav-tab<?php echo $tab === $current ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'restock' === $current ) {
				Waiting_Customers::render_list();
			}
			?>

			<?php // The browser cannot show what is wrong with a number in a hidden field, and would not save without a word. The server limits numbers. ?>
			<form method="post" action="options.php" novalidate>
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[tab]" value="<?php echo esc_attr( $current ); ?>">
				<?php
				match ( $current ) {
					'general'      => self::render_general_tab( self::get_all() ),
					'availability' => self::render_availability_tab( self::get_all() ),
					'product'      => self::render_product_tab( self::get_all() ),
					'notice'       => self::render_notice_tab( self::get_all() ),
					'placements'   => self::render_placements_tab( self::get_all() ),
					'restock'      => self::render_restock_tab( self::get_all() ),
				};
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	private static function render_general_tab( array $settings ): void {
		$tag_problem = '';
		if ( '' !== $settings['tag_slug'] && taxonomy_exists( 'product_tag' ) && ! term_exists( $settings['tag_slug'], 'product_tag' ) ) {
			$tag_problem = '<span class="cwcc-attention">' . esc_html__( 'No product tag has this slug.', 'casoware-craftclock' )
				. '</span> <a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=product_tag&post_type=product' ) ) . '">' . esc_html__( 'Product tags', 'casoware-craftclock' ) . '</a>';
		}
		$lead_time_problem = '' === $settings['lead_time'] ? '<span class="cwcc-attention">' . esc_html__( 'Not set. Items are shown as made to order, without a time.', 'casoware-craftclock' ) . '</span>' : '';
		?>
		<table class="form-table" role="presentation">
			<?php
			self::render_text_row( 'tag_slug', __( 'Made-to-order tag slug', 'casoware-craftclock' ), $settings['tag_slug'], __( 'Products with this product tag are made to order, with all their variations. An Availability set on a product or variation wins over the tag.', 'casoware-craftclock' ), $tag_problem );
			self::render_text_row( 'lead_time', __( 'Production lead time', 'casoware-craftclock' ), $settings['lead_time'], __( 'Plain text, for example “6-8 Weeks”. The shortcode [cwcc_lead_time] shows it anywhere.', 'casoware-craftclock' ), $lead_time_problem );
			self::render_text_row( 'made_to_order_label', __( 'Made-to-order label', 'casoware-craftclock' ), $settings['made_to_order_label'], __( 'Shown on items that are made to order, and used for {made_to_order_label}.', 'casoware-craftclock' ) );
			self::render_group_row(
				'cwcc-show-in-stock',
				__( 'In-stock line items', 'casoware-craftclock' ),
				'',
				static fn() => self::render_checkbox( 'show_in_stock', __( 'Show an in-stock status on cart and checkout line items', 'casoware-craftclock' ), $settings['show_in_stock'] )
			);
			self::render_text_row( 'availability_label', __( 'Availability field label', 'casoware-craftclock' ), $settings['availability_label'], __( 'In front of the in-stock value. Also in front of the made-to-order label when no lead time is set.', 'casoware-craftclock' ) );
			self::render_text_row( 'in_stock_value', __( 'In-stock field value', 'casoware-craftclock' ), $settings['in_stock_value'] );
			?>
		</table>
		<?php
	}

	private static function render_availability_tab( array $settings ): void {
		?>
		<p>
			<?php
			esc_html_e( 'For products and variations whose Availability is set.', 'casoware-craftclock' );
			echo ' ';
			self::render_placeholders( array( '{in_stock_value}', '{made_to_order_label}', '{lead_time}', '{lead_time_suffix}' ) );
			?>
		</p>
		<table class="form-table" role="presentation">
			<?php
			self::render_text_row( 'ready_text', __( 'Product page: in stock', 'casoware-craftclock' ), $settings['ready_text'], __( 'Leave empty to show the stock text of WooCommerce.', 'casoware-craftclock' ), '', true );
			self::render_text_row( 'made_to_order_text', __( 'Product page: made to order', 'casoware-craftclock' ), $settings['made_to_order_text'], __( 'Leave empty to show nothing.', 'casoware-craftclock' ), '', true );
			self::render_text_row( 'limited_text', __( 'Note: more than are in stock', 'casoware-craftclock' ), $settings['limited_text'], __( 'On the product page and on cart lines. {ready_quantity} is the number of units in stock. Leave empty to show nothing.', 'casoware-craftclock' ), '', true );
			self::render_text_row( 'switched_text', __( 'Note: other items are made to order', 'casoware-craftclock' ), $settings['switched_text'], __( 'On cart lines. Leave empty to show nothing.', 'casoware-craftclock' ), '', true );
			self::render_textarea_row( 'cwcc-mixed-text', __( 'Added to the cart and checkout notice', 'casoware-craftclock' ), '[mixed_text]', $settings['mixed_text'], __( 'When something in the cart could ship sooner in an order of its own. Leave empty to show nothing.', 'casoware-craftclock' ) );
			self::render_row(
				'cwcc-restock-made-to-order-to',
				__( 'Refunded made-to-order units', 'casoware-craftclock' ),
				__( 'For refunds with “Restock refunded items”, when the availability is “In stock first, then made to order”. The units of a cancelled order always return to the count they came from.', 'casoware-craftclock' ),
				static function () use ( $settings ): void {
					?>
					<select id="cwcc-restock-made-to-order-to" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[restock_made_to_order_to]">
						<option value="made_to_order" <?php selected( $settings['restock_made_to_order_to'], 'made_to_order' ); ?>><?php esc_html_e( 'Can be made to order again', 'casoware-craftclock' ); ?></option>
						<option value="ready" <?php selected( $settings['restock_made_to_order_to'], 'ready' ); ?>><?php esc_html_e( 'Are ready to ship', 'casoware-craftclock' ); ?></option>
					</select>
					<?php
				}
			);
			?>
		</table>
		<?php
	}

	private static function render_product_tab( array $settings ): void {
		?>
		<p><?php self::render_placeholders( array( '{in_stock_value}', '{made_to_order_label}', '{lead_time}', '{lead_time_suffix}' ) ); ?></p>
		<section class="cwcc-area" aria-labelledby="cwcc-banner">
			<h2><span id="cwcc-banner"><?php esc_html_e( 'Availability banner', 'casoware-craftclock' ); ?></span> <?php self::render_tip( __( 'Put the shortcode [cwcc_availability_banner] in the short description of a product. The banner follows the chosen variation and quantity. Nothing is shown for an item that is on backorder.', 'casoware-craftclock' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::render_banner_row( 'in_stock', __( 'In stock', 'casoware-craftclock' ), __( 'Icon and text. Leave the text empty to show no banner.', 'casoware-craftclock' ), $settings );
				self::render_banner_row( 'made_to_order', __( 'Made to order', 'casoware-craftclock' ), __( 'Icon and text. Leave the text empty to show no banner. When more units are chosen than are in stock, the note from the Availability tab follows.', 'casoware-craftclock' ), $settings );
				self::render_text_row( 'banner_lead_time_text', __( 'Made to order: second line', 'casoware-craftclock' ), $settings['banner_lead_time_text'], __( 'Left out while no lead time is set.', 'casoware-craftclock' ), '', true );
				self::render_banner_row( 'mixed', __( 'Variations differ', 'casoware-craftclock' ), __( 'Icon and text. Shown until a variation is chosen, when some are in stock and some are made to order. Leave the text empty to show no banner.', 'casoware-craftclock' ), $settings );
				self::render_banner_row( 'out_of_stock', __( 'Out of stock', 'casoware-craftclock' ), __( 'Icon and text. Shown for a sold-out item, and before a choice only when every variation is sold out. The “Out of stock” text of WooCommerce stays. Leave the text empty to show no banner.', 'casoware-craftclock' ), $settings );
				self::render_group_row(
					'cwcc-banner-formatting',
					__( 'Formatting', 'casoware-craftclock' ),
					'',
					static fn() => self::render_choice(
						'[banner_style_mode]',
						array(
							'global' => __( 'Use global', 'casoware-craftclock' ),
							'custom' => __( 'Own', 'casoware-craftclock' ),
						),
						$settings['banner_style_mode']
					),
					'cwcc-banner',
					'cwcc-formatting-choice'
				);
				self::render_style_rows( 'cwcc-banner', '[banner_style]', $settings['banner_style'], 'cwcc-own-style' );
				self::render_group_row(
					'cwcc-hide-stock-line',
					__( 'Stock text', 'casoware-craftclock' ),
					__( 'The text under the price would say the same twice. “Out of stock” and backorder texts always stay, and so does the text on product pages without a banner.', 'casoware-craftclock' ),
					static fn() => self::render_checkbox( 'hide_stock_line', __( 'Hide it where a banner says in stock or made to order', 'casoware-craftclock' ), $settings['hide_stock_line'] )
				);
				?>
			</table>
		</section>
		<section class="cwcc-area" aria-labelledby="cwcc-dropdown">
			<h2 id="cwcc-dropdown"><?php esc_html_e( 'Variation dropdown', 'casoware-craftclock' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::render_group_row(
					'cwcc-option-status',
					__( 'Status', 'casoware-craftclock' ),
					__( 'For example “Large · In Stock”. Only when the variations differ. With several dropdowns, only in the first one whose choice alone decides. Themes that replace the dropdown with buttons may not show it.', 'casoware-craftclock' ),
					static fn() => self::render_checkbox( 'option_status', __( 'Show in each choice whether it is in stock or made to order', 'casoware-craftclock' ), $settings['option_status'] )
				);
				?>
			</table>
		</section>
		<?php
	}

	/**
	 * Render the icon and the text of one state of the banner.
	 */
	private static function render_banner_row( string $state, string $label, string $tip, array $settings ): void {
		self::render_group_row(
			'cwcc-banner-' . strtr( $state, '_', '-' ),
			$label,
			$tip,
			static function () use ( $state, $settings ): void {
				foreach ( array(
					'icon' => __( 'Icon', 'casoware-craftclock' ),
					'text' => __( 'Text', 'casoware-craftclock' ),
				) as $part => $name ) {
					printf(
						'<input class="cwcc-banner-%1$s-field" type="text" name="%2$s" value="%3$s" aria-label="%4$s">',
						esc_attr( $part ),
						esc_attr( self::OPTION_NAME . "[banner_{$state}_{$part}]" ),
						esc_attr( $settings[ "banner_{$state}_{$part}" ] ),
						esc_attr( $name )
					);
				}
			}
		);
	}

	private static function render_notice_tab( array $settings ): void {
		?>
		<p><?php self::render_placeholders(); ?></p>
		<table class="form-table" role="presentation">
			<?php
			self::render_text_row( 'global_title', __( 'Title', 'casoware-craftclock' ), $settings['global_title'], '', '', true );
			self::render_textarea_row( 'cwcc-global-text', __( 'Message', 'casoware-craftclock' ), '[global_text]', $settings['global_text'] );
			self::render_style_rows( 'cwcc-global', '[global_style]', $settings['global_style'] );
			?>
		</table>
		<?php
	}

	private static function render_placements_tab( array $settings ): void {
		self::render_area_section( 'cart', __( 'Cart', 'casoware-craftclock' ), __( 'In the totals column of the Cart block, or above the totals of the classic cart.', 'casoware-craftclock' ), $settings['areas']['cart'] );
		self::render_area_section( 'checkout', __( 'Checkout', 'casoware-craftclock' ), __( 'In the order summary of the Checkout block, or above the payment methods of the classic checkout.', 'casoware-craftclock' ), $settings['areas']['checkout'] );
		self::render_area_section( 'order', __( 'Order page', 'casoware-craftclock' ), __( 'Below the order table, on the order confirmation and in the customer’s account.', 'casoware-craftclock' ), $settings['areas']['order'] );
		self::render_area_section( 'email', __( 'Emails', 'casoware-craftclock' ), __( 'Below the order table in order emails. Plain-text emails get the title and message without formatting.', 'casoware-craftclock' ), $settings['areas']['email'] );
		?>
		<section class="cwcc-area" aria-labelledby="cwcc-admin-summary">
			<h2 id="cwcc-admin-summary"><?php esc_html_e( 'Admin order screen', 'casoware-craftclock' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::render_group_row(
					'cwcc-admin-summary-choice',
					__( 'Summary', 'casoware-craftclock' ),
					'',
					static fn() => self::render_checkbox( 'admin_summary_enabled', __( 'Show one line about made-to-order items', 'casoware-craftclock' ), $settings['admin_summary_enabled'] ),
					'cwcc-admin-summary',
					'cwcc-summary-choice'
				);
				self::render_text_row( 'admin_summary_text', __( 'Summary text', 'casoware-craftclock' ), $settings['admin_summary_text'], '', self::get_placeholders_html(), true, 'cwcc-own-content' );
				?>
			</table>
		</section>
		<?php
	}

	private static function render_restock_tab( array $settings ): void {
		?>
		<table class="form-table" role="presentation">
			<?php
			self::render_group_row(
				'cwcc-restock-emails',
				__( 'Before customers are told that an item is back', 'casoware-craftclock' ),
				__( 'Ask me: no email goes out without your answer, whatever brings the units back. Where nobody can be asked at once, the item waits in the list above. Otherwise the notifier decides alone, and there are no questions and no list.', 'casoware-craftclock' ),
				static function () use ( $settings ): void {
					self::render_choice(
						'[restock_emails]',
						array(
							'ask'  => __( 'Ask me', 'casoware-craftclock' ),
							'send' => __( 'Send as the notifier does', 'casoware-craftclock' ),
						),
						$settings['restock_emails']
					);
				}
			);
			?>
		</table>
		<?php
		$connected = Back_In_Stock_Notifier::describe();
		if ( '' !== $connected ) {
			echo '<p class="description">' . esc_html( $connected ) . '</p>';
		}
	}

	/**
	 * Render one placement. Fields that the choices do not use are hidden with CSS alone, and still submitted.
	 */
	private static function render_area_section( string $area, string $label, string $tip, array $settings ): void {
		$id      = 'cwcc-' . $area;
		$setting = '[areas][' . $area . ']';
		?>
		<section class="cwcc-area" aria-labelledby="<?php echo esc_attr( $id ); ?>">
			<h2><span id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></span> <?php self::render_tip( $tip ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::render_group_row(
					"$id-content",
					__( 'Content', 'casoware-craftclock' ),
					'',
					static fn() => self::render_choice(
						$setting . '[mode]',
						array(
							'global'   => __( 'Use global', 'casoware-craftclock' ),
							'custom'   => __( 'Own', 'casoware-craftclock' ),
							'disabled' => __( 'Don’t show here', 'casoware-craftclock' ),
						),
						$settings['mode']
					),
					$id,
					'cwcc-content-choice'
				);
				self::render_row(
					"$id-title",
					__( 'Title', 'casoware-craftclock' ),
					'',
					static fn() => self::render_text_input( "$id-title", $setting . '[title]', $settings['title'], true ),
					'cwcc-own-content'
				);
				self::render_textarea_row( "$id-text", __( 'Message', 'casoware-craftclock' ), $setting . '[text]', $settings['text'], '', esc_html__( 'With no title and no message, no notice is shown.', 'casoware-craftclock' ) . ' ' . self::get_placeholders_html(), 'cwcc-own-content' );
				self::render_group_row(
					"$id-formatting",
					__( 'Formatting', 'casoware-craftclock' ),
					'',
					static fn() => self::render_choice(
						$setting . '[style_mode]',
						array(
							'global' => __( 'Use global', 'casoware-craftclock' ),
							'custom' => __( 'Own', 'casoware-craftclock' ),
						),
						$settings['style_mode']
					),
					$id,
					'cwcc-formatting-choice'
				);
				self::render_style_rows( $id, $setting . '[style]', $settings['style'], 'cwcc-own-style' );
				?>
			</table>
		</section>
		<?php
	}

	/**
	 * Render the controls for the look of a notice.
	 */
	private static function render_style_rows( string $id, string $setting, array $style, string $classes = '' ): void {
		$name   = self::OPTION_NAME . $setting;
		$color  = static function ( string $key, string $label ) use ( $name, $style ): void {
			printf( '<label>%s <input type="color" name="%s" value="%s"></label>', esc_html( $label ), esc_attr( $name . "[$key]" ), esc_attr( $style[ $key ] ) );
		};
		$number = static function ( string $key, string $label, string $unit, float $min, float $max, float $step ) use ( $name, $style ): void {
			printf(
				'<label>%s <input type="number" min="%s" max="%s" step="%s" name="%s" value="%s"> %s</label>',
				esc_html( $label ),
				esc_attr( (string) $min ),
				esc_attr( (string) $max ),
				esc_attr( (string) $step ),
				esc_attr( $name . "[$key]" ),
				esc_attr( $style[ $key ] ),
				esc_html( $unit )
			);
		};
		$rows   = array(
			'colors'  => array(
				__( 'Colors', 'casoware-craftclock' ),
				static function () use ( $color ): void {
					$color( 'background_color', __( 'Background', 'casoware-craftclock' ) );
					$color( 'accent_color', __( 'Accent', 'casoware-craftclock' ) );
					$color( 'text_color', __( 'Text', 'casoware-craftclock' ) );
				},
			),
			'border'  => array(
				__( 'Border', 'casoware-craftclock' ),
				static function () use ( $number ): void {
					$number( 'accent_width', __( 'Accent width', 'casoware-craftclock' ), 'px', 0, 20, 1 );
					$number( 'border_radius', __( 'Border radius', 'casoware-craftclock' ), 'px', 0, 50, 1 );
				},
			),
			'padding' => array(
				__( 'Padding', 'casoware-craftclock' ),
				static function () use ( $number ): void {
					$number( 'padding_vertical', __( 'Vertical', 'casoware-craftclock' ), 'px', 0, 100, 1 );
					$number( 'padding_horizontal', __( 'Horizontal', 'casoware-craftclock' ), 'px', 0, 100, 1 );
				},
			),
			'margin'  => array(
				__( 'Margin', 'casoware-craftclock' ),
				static function () use ( $number ): void {
					$number( 'margin_top', __( 'Top', 'casoware-craftclock' ), 'px', 0, 100, 1 );
					$number( 'margin_bottom', __( 'Bottom', 'casoware-craftclock' ), 'px', 0, 100, 1 );
				},
			),
			'text'    => array(
				__( 'Typography', 'casoware-craftclock' ),
				static function () use ( $number ): void {
					$number( 'font_size', __( 'Font size', 'casoware-craftclock' ), 'em', 0.5, 3, 0.05 );
					$number( 'line_height', __( 'Line height', 'casoware-craftclock' ), '', 1, 3, 0.05 );
				},
			),
		);
		foreach ( $rows as $key => list( $label, $fields ) ) {
			self::render_group_row( "$id-style-$key", $label, '', $fields, '' === $classes ? '' : $id, $classes );
		}
	}

	/**
	 * Render the row of a single field.
	 *
	 * @param string   $id      ID of the field.
	 * @param string   $label   Label.
	 * @param string   $tip     Help, or empty.
	 * @param callable $field   Prints the field.
	 * @param string   $classes Classes of the row.
	 */
	private static function render_row( string $id, string $label, string $tip, callable $field, string $classes = '' ): void {
		printf( '<tr class="%s"><th scope="row"><label for="%s">%s</label> ', esc_attr( $classes ), esc_attr( $id ), esc_html( $label ) );
		self::render_tip( $tip );
		echo '</th><td>';
		$field();
		echo '</td></tr>';
	}

	/**
	 * Render a row of several fields that have labels of their own.
	 *
	 * @param string   $id         ID for the label of the row.
	 * @param string   $label      Label of the row.
	 * @param string   $tip        Help, or empty.
	 * @param callable $fields     Prints the fields.
	 * @param string   $section_id ID of the heading above, if the label is not enough on its own.
	 * @param string   $classes    Classes of the row.
	 */
	private static function render_group_row( string $id, string $label, string $tip, callable $fields, string $section_id = '', string $classes = '' ): void {
		printf( '<tr class="%s"><th scope="row"><span id="%s">%s</span> ', esc_attr( $classes ), esc_attr( $id ), esc_html( $label ) );
		self::render_tip( $tip );
		printf( '</th><td><fieldset class="cwcc-group" aria-labelledby="%s">', esc_attr( trim( "$section_id $id" ) ) );
		$fields();
		echo '</fieldset></td></tr>';
	}

	/**
	 * Render the row of a text setting. $note is HTML for below the field.
	 */
	private static function render_text_row( string $key, string $label, string $value, string $tip = '', string $note = '', bool $wide = false, string $classes = '' ): void {
		$id = 'cwcc-' . str_replace( '_', '-', $key );
		self::render_row(
			$id,
			$label,
			$tip,
			static function () use ( $id, $key, $value, $wide, $note ): void {
				self::render_text_input( $id, "[$key]", $value, $wide, '' !== $note );
				self::render_note( $id, $note );
			},
			$classes
		);
	}

	private static function render_text_input( string $id, string $setting, string $value, bool $wide, bool $has_note = false ): void {
		printf(
			'<input id="%1$s" class="%2$s" type="text" name="%3$s" value="%4$s"%5$s>',
			esc_attr( $id ),
			esc_attr( $wide ? 'large-text' : 'regular-text' ),
			esc_attr( self::OPTION_NAME . $setting ),
			esc_attr( $value ),
			$has_note ? ' aria-describedby="' . esc_attr( $id ) . '-note"' : ''
		);
	}

	private static function render_textarea_row( string $id, string $label, string $setting, string $value, string $tip = '', string $note = '', string $classes = '' ): void {
		self::render_row(
			$id,
			$label,
			$tip,
			static function () use ( $id, $setting, $value, $note ): void {
				printf(
					'<textarea id="%1$s" class="large-text" rows="3" name="%2$s"%4$s>%3$s</textarea>',
					esc_attr( $id ),
					esc_attr( self::OPTION_NAME . $setting ),
					esc_textarea( $value ),
					'' === $note ? '' : ' aria-describedby="' . esc_attr( $id ) . '-note"'
				);
				self::render_note( $id, $note );
			},
			$classes
		);
	}

	private static function render_note( string $id, string $note ): void {
		if ( '' !== $note ) {
			printf( '<p class="description" id="%s-note">%s</p>', esc_attr( $id ), wp_kses_post( $note ) );
		}
	}

	private static function render_checkbox( string $key, string $label, $checked ): void {
		printf( '<label><input type="checkbox" name="%s" value="1"%s> %s</label>', esc_attr( self::OPTION_NAME . "[$key]" ), checked( $checked, true, false ), esc_html( $label ) );
	}

	/**
	 * Render radio buttons.
	 *
	 * @param string                $setting  Setting.
	 * @param array<string, string> $options  Value => label.
	 * @param string                $selected Current value.
	 */
	private static function render_choice( string $setting, array $options, string $selected ): void {
		foreach ( $options as $value => $label ) {
			printf( '<label><input type="radio" name="%s" value="%s"%s> %s</label>', esc_attr( self::OPTION_NAME . $setting ), esc_attr( $value ), checked( $selected, $value, false ), esc_html( $label ) );
		}
	}

	/**
	 * Render WooCommerce's help tip, or the text itself without WooCommerce.
	 */
	private static function render_tip( string $tip ): void {
		if ( '' !== $tip ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes the text.
			echo function_exists( 'wc_help_tip' ) ? wc_help_tip( $tip ) : '<span class="description">' . esc_html( $tip ) . '</span>';
		}
	}

	private static function get_placeholders_html( array $placeholders = array( '{lead_time}', '{lead_time_suffix}', '{made_to_order_label}' ) ): string {
		return esc_html__( 'Placeholders:', 'casoware-craftclock' ) . ' <code>' . implode( '</code> <code>', array_map( 'esc_html', $placeholders ) ) . '</code>';
	}

	private static function render_placeholders( ?array $placeholders = null ): void {
		echo wp_kses_post( $placeholders ? self::get_placeholders_html( $placeholders ) : self::get_placeholders_html() );
	}

	/**
	 * Default notice styling.
	 */
	private static function default_style(): array {
		return array(
			'background_color'   => '#eef5e4',
			'accent_color'       => '#7bb861',
			'text_color'         => '#000000',
			'accent_width'       => 5,
			'border_radius'      => 0,
			'padding_vertical'   => 14,
			'padding_horizontal' => 18,
			'margin_top'         => 12,
			'margin_bottom'      => 0,
			'font_size'          => 0.95,
			'line_height'        => 1.45,
		);
	}

	/**
	 * Sanitize a style array.
	 */
	private static function sanitize_style( $style, array $fallback ): array {
		$style = is_array( $style ) ? $style : array();

		return array(
			'background_color'   => self::sanitize_color( $style['background_color'] ?? $fallback['background_color'], $fallback['background_color'] ),
			'accent_color'       => self::sanitize_color( $style['accent_color'] ?? $fallback['accent_color'], $fallback['accent_color'] ),
			'text_color'         => self::sanitize_color( $style['text_color'] ?? $fallback['text_color'], $fallback['text_color'] ),
			'accent_width'       => self::sanitize_number( $style['accent_width'] ?? $fallback['accent_width'], 0, 20, $fallback['accent_width'], 0 ),
			'border_radius'      => self::sanitize_number( $style['border_radius'] ?? $fallback['border_radius'], 0, 50, $fallback['border_radius'], 0 ),
			'padding_vertical'   => self::sanitize_number( $style['padding_vertical'] ?? $fallback['padding_vertical'], 0, 100, $fallback['padding_vertical'], 0 ),
			'padding_horizontal' => self::sanitize_number( $style['padding_horizontal'] ?? $fallback['padding_horizontal'], 0, 100, $fallback['padding_horizontal'], 0 ),
			'margin_top'         => self::sanitize_number( $style['margin_top'] ?? $fallback['margin_top'], 0, 100, $fallback['margin_top'], 0 ),
			'margin_bottom'      => self::sanitize_number( $style['margin_bottom'] ?? $fallback['margin_bottom'], 0, 100, $fallback['margin_bottom'], 0 ),
			'font_size'          => self::sanitize_number( $style['font_size'] ?? $fallback['font_size'], 0.5, 3, $fallback['font_size'], 2 ),
			'line_height'        => self::sanitize_number( $style['line_height'] ?? $fallback['line_height'], 1, 3, $fallback['line_height'], 2 ),
		);
	}

	private static function sanitize_color( $value, string $fallback ): string {
		$color = sanitize_hex_color( (string) $value );
		return $color ?: $fallback;
	}

	private static function sanitize_number( $value, float $min, float $max, float $fallback, int $precision ) {
		if ( ! is_numeric( $value ) ) {
			$value = $fallback;
		}
		$value = max( $min, min( $max, (float) $value ) );
		$value = round( $value, $precision );
		return 0 === $precision ? (int) $value : $value;
	}

	private static function with_label( array $settings, string $label ): array {
		return '' === $label ? $settings : array_merge( $settings, array( 'made_to_order_label' => $label ) );
	}

	/**
	 * Replace supported placeholders.
	 */
	private static function interpolate( string $text, string $lead_time, array $settings ): string {
		$lead_time        = trim( $lead_time );
		$lead_time_suffix = '' !== $lead_time ? ': ' . $lead_time : '';

		return strtr(
			$text,
			array(
				'{lead_time}'           => $lead_time,
				'{lead_time_suffix}'    => $lead_time_suffix,
				'{made_to_order_label}' => (string) $settings['made_to_order_label'],
				'{in_stock_value}'      => (string) $settings['in_stock_value'],
			)
		);
	}

	/**
	 * Recursively merge saved settings over defaults while preserving new keys.
	 */
	private static function merge_settings( array $defaults, array $saved ): array {
		foreach ( $saved as $key => $value ) {
			if ( is_array( $value ) && isset( $defaults[ $key ] ) && is_array( $defaults[ $key ] ) ) {
				$defaults[ $key ] = self::merge_settings( $defaults[ $key ], $value );
			} else {
				$defaults[ $key ] = $value;
			}
		}
		return $defaults;
	}
}
