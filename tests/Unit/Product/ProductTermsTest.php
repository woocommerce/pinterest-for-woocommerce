<?php

namespace Automattic\WooCommerce\Pinterest\Tests\Unit\Product;

use Automattic\WooCommerce\Pinterest\Logger;
use Automattic\WooCommerce\Pinterest\Product\ProductTerms;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Product categories and brand sent to Pinterest.
 *
 * @version x.x.x
 */
class ProductTermsTest extends WC_Unit_Test_Case {

	/**
	 * Categories are plain text names joined with commas, with no links or HTML entities.
	 */
	public function test_category_list_is_plain_text_names() {
		$product = WC_Helper_Product::create_simple_product();
		$garden  = wp_insert_term( 'Home & Garden', 'product_cat' );
		$sale    = wp_insert_term( 'Sale', 'product_cat' );
		wp_set_object_terms( $product->get_id(), array( $garden['term_id'], $sale['term_id'] ), 'product_cat' );

		$this->assertSame( 'Home & Garden, Sale', ProductTerms::get_category_list( $product ) );
	}

	/**
	 * Variations have no terms of their own, so the parent's categories and brand are used.
	 */
	public function test_variation_uses_parent_terms() {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$category  = wp_insert_term( 'Shirts', 'product_cat' );
		$brand     = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $parent->get_id(), $category['term_id'], 'product_cat' );
		wp_set_object_terms( $parent->get_id(), $brand['term_id'], 'product_brand' );

		$this->assertSame( 'Shirts', ProductTerms::get_category_list( $variation ) );
		$this->assertSame( 'Acme', ProductTerms::get_brand( $variation ) );
	}

	/**
	 * The brand text decodes HTML entities, while the raw brand keeps the stored name for the feed.
	 */
	public function test_brand_text_decodes_entities() {
		$product = WC_Helper_Product::create_simple_product();
		$brand   = wp_insert_term( 'Smith & Sons', 'product_brand' );
		wp_set_object_terms( $product->get_id(), $brand['term_id'], 'product_brand' );

		$this->assertSame( 'Smith &amp; Sons', ProductTerms::get_brand( $product ) );
		$this->assertSame( 'Smith & Sons', ProductTerms::get_brand_text( $product ) );
	}

	/**
	 * The feed's brand filter also applies to the brand sent in tracking events.
	 */
	public function test_brand_filter_applies() {
		$product = WC_Helper_Product::create_simple_product();
		$brand   = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $product->get_id(), $brand['term_id'], 'product_brand' );

		add_filter(
			'pinterest_for_woocommerce_product_brand',
			function ( $name, $filtered_product ) use ( $product ) {
				$this->assertSame( $product->get_id(), $filtered_product->get_id() );
				return $name . ' Corp';
			},
			10,
			2
		);

		$this->assertSame( 'Acme Corp', ProductTerms::get_brand_text( $product ) );
	}

	/**
	 * A filter that returns null removes the brand.
	 */
	public function test_brand_filter_returning_null_yields_empty_string() {
		$product = WC_Helper_Product::create_simple_product();
		$brand   = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $product->get_id(), $brand['term_id'], 'product_brand' );

		add_filter( 'pinterest_for_woocommerce_product_brand', '__return_null' );

		$this->assertSame( '', ProductTerms::get_brand( $product ) );
	}

	/**
	 * A filter that returns an array or an object yields no brand instead of "Array" or a fatal error.
	 *
	 * @dataProvider non_scalar_brands
	 *
	 * @param mixed $filtered Filtered brand value.
	 */
	public function test_brand_filter_returning_non_scalar_yields_empty_string( $filtered ) {
		$product = WC_Helper_Product::create_simple_product();
		$brand   = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $product->get_id(), $brand['term_id'], 'product_brand' );

		add_filter(
			'pinterest_for_woocommerce_product_brand',
			function () use ( $filtered ) {
				return $filtered;
			}
		);

		$this->assertSame( '', ProductTerms::get_brand_text( $product ) );
	}

	/**
	 * Non-scalar brand filter results.
	 *
	 * @return array
	 */
	public function non_scalar_brands() {
		return array(
			'array'  => array( array( 'Acme' ) ),
			'object' => array( new \stdClass() ),
		);
	}

	/**
	 * A brand filter callback that throws leaves the brand out of tracking
	 * events instead of interrupting the shopper request.
	 */
	public function test_brand_text_omits_brand_when_filter_throws() {
		$product = WC_Helper_Product::create_simple_product();
		$brand   = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $product->get_id(), $brand['term_id'], 'product_brand' );

		add_filter(
			'pinterest_for_woocommerce_product_brand',
			static function () {
				throw new \RuntimeException( 'Feed-only dependency unavailable.' );
			}
		);

		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'log' )
			->with(
				'error',
				$this->logicalAnd(
					$this->stringContains( 'RuntimeException' ),
					$this->logicalNot( $this->stringContains( 'Feed-only dependency unavailable.' ) )
				),
				$this->isType( 'array' )
			);

		$previous_logger = Logger::$logger;
		Logger::$logger  = $logger;
		try {
			$this->assertSame( '', ProductTerms::get_brand_text( $product ) );
		} finally {
			Logger::$logger = $previous_logger;
		}
	}

	/**
	 * Only variations read their categories from the parent. Another product with a
	 * parent keeps its own categories.
	 */
	public function test_non_variation_with_parent_keeps_own_categories() {
		$parent  = WC_Helper_Product::create_simple_product();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_parent_id( $parent->get_id() );
		$product->save();
		$boots       = wp_insert_term( 'Boots', 'product_cat' );
		$accessories = wp_insert_term( 'Accessories', 'product_cat' );
		wp_set_object_terms( $product->get_id(), $boots['term_id'], 'product_cat' );
		wp_set_object_terms( $parent->get_id(), $accessories['term_id'], 'product_cat' );

		$this->assertSame( 'Boots', ProductTerms::get_category_list( $product ) );
	}
}
