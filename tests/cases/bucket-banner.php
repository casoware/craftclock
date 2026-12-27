<?php
/**
 * The availability banner: what it says about products, and that the page of a
 * product hides its stock text only for a banner that says the same.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

const IN_STOCK      = 'This cable is in stock for immediate shipment.';
const MADE_TO_ORDER = 'This cable is made to order. Current Production Lead Time: 2-3 Weeks';
const MIXED         = 'Some lengths ship immediately. Make a selection below.';

$managed = static fn( int $stock, string $backorders = 'no' ): array => array( 'manage_stock' => true, 'stock_quantity' => $stock, 'backorders' => $backorders );
/** Give a product a mode, or null for the tag, and other properties. */
$change  = static function ( WC_Product $product, ?string $mode, array $props = array() ): WC_Product {
	if ( $mode ) {
		Stock::set_availability( $product, $mode, null );
	}
	return save_product( $product, $props );
};
/** A variable product whose variations are lists of a mode and properties, or of the two counts. */
$variable = static function ( array $variations, array $props = array() ) use ( $change ): WC_Product {
	list( $product, $children ) = variable_product( $props, array_map( static fn( int $i ): string => "$i m", range( 1, count( $variations ) ) ) );
	foreach ( $variations as $i => $variation ) {
		is_int( $variation[0] ) ? set_buckets( $children[ $i ], ...$variation ) : $change( $children[ $i ], ...$variation );
	}
	return reload_product( $product );
};
$banner = static function ( ?WC_Product $product ): string {
	$GLOBALS['product'] = $product ? reload_product( $product ) : null;
	$html               = do_shortcode( '[cwcc_availability_banner]' );
	unset( $GLOBALS['product'] );
	return trim( visible_text( preg_replace( '/<span class="cwcc-banner-icon".*?<\/span>/', '', $html ) ) );
};

// One item.
$grouped = save_product( new WC_Product_Grouped(), array( 'name' => 'Set', 'children' => array( simple_product()->get_id() ) ) );
foreach ( array(
	'follows, no tag'            => array( IN_STOCK, simple_product() ),
	'follows, tag'               => array( MADE_TO_ORDER, simple_product( array( 'tagged' => true ) + $managed( 5 ) ) ),
	'in stock only, tag'         => array( IN_STOCK, $change( simple_product( array( 'tagged' => true ) ), 'ready' ) ),
	'made to order only'         => array( MADE_TO_ORDER, $change( simple_product(), 'made_to_order' ) ),
	'both counts'                => array( IN_STOCK, bucket_product( 2, 5 ) ),
	'both counts, none in stock' => array( MADE_TO_ORDER, bucket_product( 0, 5 ) ),
	'both counts, none at all'   => array( '', bucket_product( 0, 0 ) ),
	'sold out'                   => array( '', simple_product( $managed( 0 ) ) ),
	'on backorder'               => array( '', simple_product( $managed( 0, 'notify' ) ) ),
	'no price'                   => array( '', simple_product( array( 'regular_price' => '' ) ) ),
	'grouped'                    => array( '', $grouped ),
	'no product'                 => array( '', null ),
) as $name => list( $expected, $product ) ) {
	check( $name, $expected, $banner( $product ) );
}
$held = bucket_product( 1, 5 );
wc_reserve_stock_for_order( create_order( array( array( $held, 1 ) ), 'pending' ) );
check( 'the unit in stock is held for another shopper', MADE_TO_ORDER, $banner( $held ) );

// Variations. Those that nobody can buy do not count for the banner.
$ready    = array( 'ready' );
$made     = array( 'made_to_order' );
$sold_out = array( 'ready', $managed( 0 ) );
$waiting  = array( 'ready', $managed( 0, 'notify' ) );
$disabled = array( 'made_to_order', array( 'status' => 'private' ) );
foreach ( array(
	// Banner, variations, properties of the product.
	'all in stock'                    => array( IN_STOCK, array( $ready, $ready ) ),
	'all made to order'               => array( MADE_TO_ORDER, array( $made, array( 0, 3 ) ) ),
	'all by tag'                      => array( MADE_TO_ORDER, array( array( null ), array( null ) ), array( 'tagged' => true ) ),
	'differ'                          => array( MIXED, array( array( 1, 1 ), $made ) ),
	'differ, one by tag'              => array( MIXED, array( array( null ), $ready ), array( 'tagged' => true ) ),
	'in stock and sold out'           => array( IN_STOCK, array( $ready, $sold_out ) ),
	'made to order and sold out'      => array( MADE_TO_ORDER, array( $made, $sold_out ) ),
	'made to order and not published' => array( IN_STOCK, array( $ready, $disabled ) ),
	'in stock and on backorder'       => array( '', array( $ready, $waiting ) ),
	'all sold out'                    => array( '', array( $sold_out, $sold_out ) ),
) as $name => $case ) {
	$product = $variable( $case[1], $case[2] ?? array() );
	check( $name, $case[0], $banner( $product ) );
}
set_settings( array( 'banner_mixed_text' => '', 'lead_time' => '' ) );
$mixed = $variable( array( array( 2, 5 ), $made, $sold_out ) );
check( 'no text for this state', '', $banner( $mixed ) );
check( 'no second line without a lead time', 'This cable is made to order.', $banner( bucket_product( 0, 1 ) ) );
reset_store();

// The page: inside of another shortcode in the short description, as in a paragraph, and without a banner.
$page = static function ( WC_Product $product, string $excerpt ): string {
	save_product( reload_product( $product ), array( 'short_description' => $excerpt ) );
	$html = ( new Shopper() )->get( get_permalink( $product->get_id() ) )['body'];
	return strstr( $html, 'wp-block-woocommerce-related-products', true ) ?: $html;
};
$simple = bucket_product( 2, 5 );
$html   = $page( $simple, '[cwcc_availability_banner]' );
check( 'simple product: banner, covered stock text, data', array( 1, 1, true ), array( substr_count( $html, 'class="cwcc-banner cwcc-banner-in-stock cwcc-banner-covers"' ), substr_count( $html, 'cwcc-covered' ), str_contains( $html, '{"state":"in_stock","ready":2,"beyond":"made_to_order","note":"Only 2 available to ship immediately"}' ) ) );
$html = $page( $mixed, '[cwcc_availability_banner]' );
check( 'variable product: nothing is covered without the script', array( 1, 0, true ), array( substr_count( $html, 'class="cwcc-banner cwcc-banner-mixed"' ), substr_count( $html, 'cwcc-covered' ), str_contains( $html, 'cwccBanners' ) ) );
$html = $page( $simple, 'No banner.' );
check( 'without a banner', array( false, false, true ), array( str_contains( $html, 'cwcc-covered' ), str_contains( $html, 'cwccBanners' ), str_contains( visible_text( $html ), 'In Stock' ) ) );
set_settings( array( 'hide_stock_line' => false ) );
check( 'the stock text stays if the store wants that', false, str_contains( $page( $simple, '[cwcc_availability_banner]' ), 'cwcc-covered' ) );
reset_store();

add_shortcode( 'test_note', static fn(): string => do_shortcode( "<div class=\"note\">\n<strong>Note</strong>\n\n[cwcc_availability_banner]\n\n</div>" ) );
$GLOBALS['product'] = reload_product( $simple );
$html               = apply_filters( 'woocommerce_short_description', "[test_note]\n\nMore about it.\n\n[cwcc_availability_banner]\n\nIt says [cwcc_availability_banner] here." );
unset( $GLOBALS['product'] );
check( 'in another shortcode, alone and in a paragraph', array( 3, 0, 0, 2 ), array( substr_count( $html, 'cwcc-banner-icon' ), preg_match_all( '/<p>\s*<\/p>/', $html ), preg_match_all( '/<br/', $html ), substr_count( $html, '<p>' ) ) );

// More than 30 variations: WooCommerce loads the chosen one by request, and what the banner needs comes along.
$request  = ( new Shopper() )->post( '/?wc-ajax=get_variation', array( 'product_id' => $mixed->get_id(), 'attribute_length' => '2 m' ) )['json'];
check( 'a variation by request', array( 'state' => 'made_to_order' ), $request['cwcc_banner'] );

// Pages of other cases list related products at random.
$page( $simple, '' );
$page( $mixed, '' );
