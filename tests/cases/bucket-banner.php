<?php
/**
 * The availability banner and the status in the variation dropdown: what they say about products, and that the page of a
 * product hides its stock text only for a banner that says the same. That of a sold-out item stays.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

const IN_STOCK      = 'This item is in stock for immediate shipment.';
const MADE_TO_ORDER = 'This item is made to order. Current Production Lead Time: 2-3 Weeks';
const MIXED         = 'Some options ship immediately. Make a selection below.';
const UNAVAILABLE   = 'This item is currently unavailable.';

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
/** Texts of the options after the first, without the option names: every option starts with its own. */
$options = static function ( WC_Product $product, string $attribute = 'Length' ): array {
	$html = capture( static fn() => wc_dropdown_variation_attribute_options( array( 'product' => reload_product( $product ), 'attribute' => $attribute, 'selected' => '' ) ) );
	preg_match_all( '/<option value="([^"]+)"[^>]*>([^<]*)</', $html, $match );
	return array_map( static fn( string $value, string $text ): string => str_starts_with( $text, $value ) ? substr( $text, strlen( $value ) ) : "changed: $text", $match[1], $match[2] );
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
	'both counts, none at all'   => array( UNAVAILABLE, bucket_product( 0, 0 ) ),
	'sold out'                   => array( UNAVAILABLE, simple_product( $managed( 0 ) ) ),
	'on backorder'               => array( '', simple_product( $managed( 0, 'notify' ) ) ),
	'no price'                   => array( '', simple_product( array( 'regular_price' => '' ) ) ),
	'sold out and no price'      => array( '', simple_product( array( 'regular_price' => '' ) + $managed( 0 ) ) ),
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
	// Banner, status of the options, variations, properties of the product.
	'all in stock'                    => array( IN_STOCK, array( '', '' ), array( $ready, $ready ) ),
	'all made to order'               => array( MADE_TO_ORDER, array( '', '' ), array( $made, array( 0, 3 ) ) ),
	'all by tag'                      => array( MADE_TO_ORDER, array( '', '' ), array( array( null ), array( null ) ), array( 'tagged' => true ) ),
	'differ'                          => array( MIXED, array( 'In Stock', 'Made to Order' ), array( array( 1, 1 ), $made ) ),
	'differ, one by tag'              => array( MIXED, array( 'Made to Order', 'In Stock' ), array( array( null ), $ready ), array( 'tagged' => true ) ),
	'in stock and sold out'           => array( IN_STOCK, array( 'In Stock', 'Out of stock' ), array( $ready, $sold_out ) ),
	'made to order and sold out'      => array( MADE_TO_ORDER, array( 'Made to Order', 'Out of stock' ), array( $made, $sold_out ) ),
	'made to order and not published' => array( IN_STOCK, array( '', '' ), array( $ready, $disabled ) ),
	'in stock and on backorder'       => array( '', array( 'In Stock', 'Available on backorder' ), array( $ready, $waiting ) ),
	'all sold out'                    => array( UNAVAILABLE, array( '', '' ), array( $sold_out, $sold_out ) ),
	'sold out and on backorder'       => array( '', array( 'Out of stock', 'Available on backorder' ), array( $sold_out, $waiting ) ),
) as $name => $case ) {
	$product = $variable( $case[2], $case[3] ?? array() );
	check( $name, array( $case[0], array_map( static fn( string $status ): string => $status ? " · $status" : '', $case[1] ) ), array( $banner( $product ), $options( $product ) ) );
}

// Nothing to choose: only the stock status of the product can say that it is sold out.
foreach ( array( 'outofstock' => UNAVAILABLE, 'instock' => '' ) as $status => $expected ) {
	$empty = save_product( new WC_Product_Variable(), array( 'name' => 'No variations' ) );
	$empty->set_stock_status( $status );
	$empty->save();
	// Saving a variable product without variations does not keep every status.
	update_post_meta( $empty->get_id(), '_stock_status', $status );
	check( "no variations, $status", $expected, $banner( $empty ) );
}

set_settings( array( 'banner_out_of_stock_text' => '' ) );
check( 'no text for sold out', array( '', '' ), array( $banner( simple_product( $managed( 0 ) ) ), $banner( $variable( array( $sold_out, $sold_out ) ) ) ) );
set_settings( array( 'banner_out_of_stock_text' => 'Sold out, sorry.' ) );
check( 'own text for sold out', 'Sold out, sorry.', $banner( simple_product( $managed( 0 ) ) ) );
reset_store();

set_settings( array( 'option_status' => false, 'banner_mixed_text' => '', 'lead_time' => '' ) );
$mixed = $variable( array( array( 2, 5 ), $made, $sold_out ) );
check( 'no status, no text for this state', array( '', array( '', '', '' ) ), array( $banner( $mixed ), $options( $mixed ) ) );
check( 'no second line without a lead time', 'This item is made to order.', $banner( bucket_product( 0, 1 ) ) );
reset_store();

// Two attributes: the status is in the first whose choice alone decides. An empty value is a variation for any.
$both = static function ( array $variations ) use ( $change, $options ): array {
	$attributes = array();
	foreach ( array( 'Color' => array( 'Red', 'Blue' ), 'Length' => array( '1 m', '2 m', '5 & 6 m' ) ) as $name => $values ) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( $name );
		$attribute->set_options( $values );
		$attribute->set_variation( true );
		$attributes[] = $attribute;
	}
	$product = save_product( new WC_Product_Variable(), array( 'name' => 'Cable', 'attributes' => $attributes ) );
	foreach ( $variations as list( $color, $length, $mode ) ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'color' => $color, 'length' => $length ) );
		$change( $variation, $mode, array( 'regular_price' => '10' ) );
	}
	$product = reload_product( $product );
	return array( $options( $product, 'Color' ), $options( $product, 'Length' ) );
};
$nothing = array( '', '' );
check( 'length decides', array( $nothing, array( ' · In Stock', ' · Made to Order' ) ), $both( array( array( 'Red', '1 m', 'ready' ), array( 'Blue', '1 m', 'ready' ), array( 'Red', '2 m', 'made_to_order' ), array( 'Blue', '2 m', 'made_to_order' ) ) ) );
check( 'for any color', array( array(), array( ' · In Stock', ' · Made to Order' ) ), array_replace( $both( array( array( '', '1 m', 'ready' ), array( '', '2 m', 'made_to_order' ) ) ), array( array() ) ) );
check( 'only both together decide', array( $nothing, $nothing ), $both( array( array( 'Red', '1 m', 'ready' ), array( 'Blue', '1 m', 'made_to_order' ), array( 'Red', '2 m', 'made_to_order' ), array( 'Blue', '2 m', 'ready' ) ) ) );
check( 'both would do: the first', array( array( ' · In Stock', ' · Made to Order' ), $nothing ), $both( array( array( 'Red', '1 m', 'ready' ), array( 'Blue', '2 m', 'made_to_order' ) ) ) );

// Names elsewhere stay as they are.
$child = wc_get_product( $mixed->get_children()[0] );
check( 'name in the cart', '1 m', array_values( wc_get_product_variation_attributes( $child->get_id() ) )[0] );
$shopper = new Shopper();
$shopper->add( $child );
check( 'variation in the cart', array( '1 m' ), array_column( $shopper->cart()['items'][0]['variation'], 'value' ) );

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
// Sold out: there is no form, and the stock text of WooCommerce stays.
$gone = simple_product( $managed( 0 ) );
$html = $page( $gone, '[cwcc_availability_banner]' );
check( 'sold-out product: banner and the stock text', array( 1, 0, 0, true ), array( substr_count( $html, 'class="cwcc-banner cwcc-banner-out-of-stock"' ), substr_count( $html, 'cwcc-covered' ), substr_count( $html, '<form class="cart"' ), str_contains( visible_text( $html ), 'Out of stock' ) ) );
$one = $variable( array( $ready, $sold_out ) );
$html = $page( $one, '[cwcc_availability_banner]' );
preg_match( '/window\.cwccBanners \|\| \{\}, (.*) \);/', $html, $match );
$data = json_decode( $match[1] ?? '', true )[ $one->get_id() ] ?? array();
list( $in, $out ) = $one->get_children();
check( 'one of two sold out: before a choice and for each', array( 'in_stock', 'in_stock', array( 'state' => 'out_of_stock', 'keeps_line' => true ), 'This item is currently unavailable.' ), array( $data['start'] ?? null, $data['items'][ $in ]['state'] ?? null, $data['items'][ $out ] ?? null, $data['looks']['out_of_stock']['lines'][0] ?? null ) );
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
