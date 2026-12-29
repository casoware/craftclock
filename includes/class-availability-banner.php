<?php
/**
 * The shortcode [cwcc_availability_banner]: a box that says whether a product is in stock, made to order or sold out.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Availability_Banner {
	private const SHORTCODE = 'cwcc_availability_banner';

	/** Banners that follow the product form of this page: whether the stock text is covered from the start, by product ID. */
	private static array $following = array();

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_filter( 'render_block_core/post-excerpt', array( __CLASS__, 'render_in_excerpt' ), 10, 3 );

		add_filter( 'woocommerce_get_stock_html', array( __CLASS__, 'cover_stock_text' ), 20, 2 );
		add_filter( 'render_block_woocommerce/product-stock-indicator', array( __CLASS__, 'cover_stock_block' ), 20, 3 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'add_to_requested_variation' ), 20, 3 );
	}

	/**
	 * The banner for the product of the page, or of the current place in a list.
	 */
	public static function shortcode(): string {
		$product = $GLOBALS['product'] ?? null;
		return self::render( $product instanceof \WC_Product ? $product : self::get_product( get_the_ID() ) );
	}

	/**
	 * The excerpt block of WordPress, which block themes use for the short description, prints shortcodes as they are.
	 *
	 * @param string    $html  Block.
	 * @param array     $block Parsed block.
	 * @param \WP_Block $instance Block with its context.
	 * @return string
	 */
	public static function render_in_excerpt( $html, $block, $instance ) {
		$tag = '[' . self::SHORTCODE . ']';
		return str_contains( (string) $html, $tag ) ? str_replace( $tag, self::render( self::get_product( $instance->context['postId'] ?? 0 ) ), $html ) : $html;
	}

	private static function get_product( $id ): ?\WC_Product {
		return $id && function_exists( 'wc_get_product' ) && 'product' === get_post_type( $id ) ? ( wc_get_product( $id ) ?: null ) : null;
	}

	/**
	 * Only inline elements, on one line: a short description can have the shortcode inside of a paragraph, and paragraphs can
	 * be made around it afterwards.
	 */
	private static function render( ?\WC_Product $product ): string {
		if ( ! $product || $product->is_type( array( 'grouped', 'external' ) ) ) {
			return '';
		}
		$items = Product_Page::get_items( $product );
		$looks = self::get_looks();
		$state = self::get_start_state( $product, $items );
		$used  = array_merge( array( $state ), array_column( $items, 'state' ), array_column( $items, 'beyond' ) );
		if ( ! array_intersect( $used, array_keys( $looks ) ) ) {
			return ''; // On backorder, for example. No choice changes that.
		}

		$is_following = is_product() && get_queried_object_id() === $product->get_id();
		$look         = $looks[ $state ] ?? null;
		if ( ! $look && ! $is_following ) {
			return '';
		}

		// Without the script the choice of a variation is not followed, so the banner covers nothing until the script says so.
		$covers = $look && isset( $items[ $product->get_id() ] ) && ! $items[ $product->get_id() ]['keeps_line'] && Settings::get( 'hide_stock_line' );
		self::enqueue_style();
		if ( $is_following && ! isset( self::$following[ $product->get_id() ] ) ) {
			self::$following[ $product->get_id() ] = $covers;
			Product_Page::enqueue_script(
				'cwccBanners',
				array(
					$product->get_id() => array(
						'covers' => (bool) Settings::get( 'hide_stock_line' ),
						'start'  => $state,
						'looks'  => $looks,
						'items'  => array_map( array( __CLASS__, 'get_script_item' ), $items ),
					),
				)
			);
		}

		$lines = array_map( static fn( string $line ): string => '<span>' . esc_html( $line ) . '</span>', $look['lines'] ?? array() );
		return sprintf(
			'<span class="cwcc-banner%s%s"%s%s><span class="cwcc-banner-icon" aria-hidden="true">%s</span><span class="cwcc-banner-text">%s</span></span>',
			$look ? ' cwcc-banner-' . strtr( $state, '_', '-' ) : '',
			$is_following && $covers ? ' cwcc-banner-covers' : '',
			$is_following ? ' data-product="' . $product->get_id() . '" data-state="' . esc_attr( $state ) . '"' : '',
			$look ? '' : ' hidden',
			esc_html( $look['icon'] ?? '' ),
			implode( ' ', $lines )
		);
	}

	/**
	 * What the banner says before anything is chosen. That some variations are in stock and some made to order is true only if
	 * there is one of each that can be bought. Sold out is true only if nothing can be bought because of the stock.
	 *
	 * @param \WC_Product $product Product.
	 * @param array[]     $items   Its items from Product_Page::get_items().
	 * @return string A state, or "mixed". Empty for no banner.
	 */
	private static function get_start_state( \WC_Product $product, array $items ): string {
		$all    = array_unique( array_column( $items, 'state' ) );
		$states = array_values( array_diff( $all, array( 'out_of_stock' ) ) );
		if ( ! $states ) {
			// Every item for sale is sold out, or the product is and has no variation to choose.
			return $all || ( $product instanceof \WC_Product_Variable && ! $product->is_in_stock() ) ? 'out_of_stock' : '';
		}
		if ( count( $states ) < 2 ) {
			return $states[0];
		}
		return array_diff( array( 'in_stock', 'made_to_order' ), $states ) ? '' : 'mixed';
	}

	/**
	 * Icon and lines of text by state. A state without a text has no banner.
	 *
	 * @return array<string, array{icon: string, lines: string[]}>
	 */
	private static function get_looks(): array {
		$looks = array();
		foreach ( array( 'in_stock', 'made_to_order', 'mixed', 'out_of_stock' ) as $state ) {
			$lines = array( Settings::get_product_text( "banner_{$state}_text" ) );
			if ( 'made_to_order' === $state && '' !== Plugin::get_lead_time() ) {
				$lines[] = Settings::get_product_text( 'banner_lead_time_text' );
			}
			if ( '' !== $lines[0] ) {
				$looks[ $state ] = array(
					'icon'  => (string) Settings::get( "banner_{$state}_icon" ),
					'lines' => array_values( array_filter( $lines, 'strlen' ) ),
				);
			}
		}
		return $looks;
	}

	/**
	 * What the script needs to know about an item from Product_Page::get_item().
	 */
	private static function get_script_item( array $item ): array {
		return array_filter( array_diff_key( $item, array( 'status' => 0 ) ) );
	}

	private static function enqueue_style(): void {
		if ( wp_style_is( 'cwcc-product' ) ) {
			return;
		}
		$rules = '';
		foreach ( Settings::get_banner_style() as $key => $value ) {
			$rules .= '--cwcc-banner-' . strtr( $key, '_', '-' ) . ':' . $value . match ( $key ) {
				'background_color', 'accent_color', 'text_color', 'line_height' => '',
				'font_size' => 'em',
				default     => 'px',
			} . ';';
		}
		wp_enqueue_style( 'cwcc-product', CWCC_URL . 'assets/css/product.css', array(), CWCC_VERSION );
		wp_add_inline_style( 'cwcc-product', ".cwcc-banner{{$rules}}" );
	}

	/**
	 * Mark the stock text of a product whose banner says the same. The style hides it only while such a banner is on the page:
	 * the shortcode can also have run for something else, such as the description for search engines. The script marks the text
	 * of variations.
	 *
	 * @param string      $html    Stock text.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function cover_stock_text( $html, $product ) {
		return $product instanceof \WC_Product && ! empty( self::$following[ $product->get_id() ] ) ? self::add_class( $html ) : $html;
	}

	/**
	 * The same for the block with the stock text.
	 *
	 * @param string    $html     Block.
	 * @param array     $block    Parsed block.
	 * @param \WP_Block $instance Block with its context.
	 * @return string
	 */
	public static function cover_stock_block( $html, $block, $instance ) {
		return empty( self::$following[ $instance->context['postId'] ?? 0 ] ) ? $html : self::add_class( $html );
	}

	private static function add_class( $html ): string {
		$tags = new \WP_HTML_Tag_Processor( (string) $html );
		if ( $tags->next_tag() ) {
			$tags->add_class( 'cwcc-covered' );
		}
		return $tags->get_updated_html();
	}

	/**
	 * A product with many variations loads the chosen one by request. The page can be older, from a cache, so the request also
	 * brings what the banner needs.
	 *
	 * @param array                 $data      Data of the variation.
	 * @param \WC_Product           $product   Its product.
	 * @param \WC_Product_Variation $variation Variation.
	 * @return array
	 */
	public static function add_to_requested_variation( $data, $product, $variation ) {
		if ( is_array( $data ) && doing_action( 'wc_ajax_get_variation' ) ) {
			$item                = Product_Page::get_item( $variation );
			$data['cwcc_banner'] = $item ? self::get_script_item( $item ) : null;
		}
		return $data;
	}
}
