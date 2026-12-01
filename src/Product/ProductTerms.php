<?php
/**
 * Resolves the product category and brand sent to Pinterest.
 *
 * @package Pinterest_For_WooCommerce/Classes/
 */

namespace Automattic\WooCommerce\Pinterest\Product;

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
 */
class ProductTerms {

	/**
	 * Returns the name of the product's brand.
	 *
	 * The brand is the first `product_brand` term, passed through the
	 * `pinterest_for_woocommerce_product_brand` filter.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string The brand name, or an empty string when the product has no brand.
	 */
	public static function get_brand( WC_Product $product ): string {
		$terms = wc_get_object_terms( self::get_term_object_id( $product ), 'product_brand' );

		if ( empty( $terms ) ) {
			return '';
		}

		/**
		 * Filters the brand value sent to Pinterest in the product feed and tracking events.
		 *
		 * @since 1.4.27
		 * @param string     $brand   The brand name.
		 * @param WC_Product $product The product.
		 */
		$brand = apply_filters( 'pinterest_for_woocommerce_product_brand', $terms[0]->name, $product );

		// A filter can return false or null to remove the brand.
		return empty( $brand ) ? '' : (string) $brand;
	}

	/**
	 * Returns the product's brand as plain text, as tracking events send it.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string The brand name with HTML entities decoded, or an empty string when the product has no brand.
	 */
	public static function get_brand_text( WC_Product $product ): string {
		return self::decode( static::get_brand( $product ) );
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
		$terms = wc_get_object_terms( self::get_term_object_id( $product ), 'product_cat' );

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
	 * Returns the ID of the product that holds the terms.
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return int The parent ID for variations, otherwise the product ID.
	 */
	private static function get_term_object_id( WC_Product $product ): int {
		return $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
	}
}
