<?php
/**
 * Resolves the product category and brand sent to Pinterest.
 *
 * @package Pinterest_For_WooCommerce/Classes/
 */

namespace Automattic\WooCommerce\Pinterest\Product;

use Automattic\WooCommerce\Pinterest\Logger;
use Throwable;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a product's categories and brand from the WooCommerce `product_cat`
 * and `product_brand` taxonomies.
 *
 * Variations have no terms of their own, so both are read from the parent
 * product.
 *
 * @since x.x.x
 * @version x.x.x
 */
class ProductTerms {

	/**
	 * Returns the name of the product's brand.
	 *
	 * The brand is the first `product_brand` term, passed through the
	 * `pinterest_for_woocommerce_product_brand` filter. As in the product feed,
	 * a product with a parent reads the parent's brand.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string The brand name, or an empty string when the product has no brand.
	 */
	public static function get_brand( WC_Product $product ): string {
		$id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms = wc_get_object_terms( $id, 'product_brand' );
		$term  = reset( $terms );

		if ( ! $term instanceof \WP_Term ) {
			return '';
		}

		/**
		 * Filters the brand value sent to Pinterest in the product feed and tracking events.
		 *
		 * @since 1.4.27
		 * @param string     $brand   The brand name.
		 * @param WC_Product $product The product.
		 */
		$brand = apply_filters( 'pinterest_for_woocommerce_product_brand', $term->name, $product );

		return self::to_text( $brand );
	}

	/**
	 * Returns the product's brand as plain text, as tracking events send it.
	 *
	 * Tracking events are built during shopper requests such as add to cart and
	 * checkout. A brand filter callback that throws there leaves the brand out
	 * of the event instead of interrupting the request.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string The brand name with HTML entities decoded, or an empty string when the product has no brand.
	 */
	public static function get_brand_text( WC_Product $product ): string {
		try {
			return self::decode( static::get_brand( $product ) );
		} catch ( Throwable $e ) {
			Logger::log(
				sprintf(
					'Product [%1$d] brand omitted from tracking after %2$s.',
					$product->get_id(),
					get_class( $e )
				),
				'error'
			);
			return '';
		}
	}

	/**
	 * Returns the product's category names, joined with commas, as tracking events send them.
	 *
	 * Term names are stored with HTML entities encoded, so they are decoded to plain text.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string The category names, or an empty string when the product has no category.
	 */
	public static function get_category_list( WC_Product $product ): string {
		$id    = $product instanceof \WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
		$terms = wc_get_object_terms( $id, 'product_cat' );

		if ( empty( $terms ) ) {
			return '';
		}

		$names = array();
		foreach ( wp_list_pluck( $terms, 'name' ) as $name ) {
			$names[] = self::decode( (string) $name );
		}

		return implode( ', ', $names );
	}

	/**
	 * Decodes the HTML entities of a stored name to plain text.
	 *
	 * @param string $name Name as stored.
	 *
	 * @return string Plain text name.
	 */
	private static function decode( string $name ): string {
		return html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Converts a filtered brand to text.
	 *
	 * A filter can return false or null to remove the brand. Objects with a
	 * `__toString()` method are converted to their string. Arrays and other
	 * objects cannot be sent as a brand, so they are dropped rather than cast.
	 *
	 * @param mixed $value Filtered brand.
	 *
	 * @return string The brand, or an empty string.
	 */
	private static function to_text( $value ): string {
		$is_stringable = is_object( $value ) && method_exists( $value, '__toString' );
		if ( empty( $value ) || ( ! is_scalar( $value ) && ! $is_stringable ) ) {
			return '';
		}

		return (string) $value;
	}
}
