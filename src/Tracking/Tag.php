<?php
/**
 * Pinterest for WooCommerce Tracking. Pinterest Tag.
 *
 * @package     Pinterest_For_WooCommerce/Classes/
 * @version     1.0.0
 */

namespace Automattic\WooCommerce\Pinterest\Tracking;

use Automattic\WooCommerce\Pinterest\Tracking;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Category;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Checkout;
use Automattic\WooCommerce\Pinterest\Tracking\Data\None;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Product;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Search;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class adds PinterestTag tracker support.
 *
 * @class   Tag
 * @version x.x.x
 */
class Tag extends Tracker {

	private const TAG_ID_SLUG    = '%%TAG_ID%%';
	private const USER_DATA_SLUG = '%%USER_DATA%%';

	/**
	 * The base tracking snippet.
	 * Documentation: https://help.pinterest.com/en/business/article/install-the-pinterest-tag
	 *
	 * @var string
	 */
	private static $base_tag = "  !function(e){if(!window.pintrk){window.pintrk=function(){window.pintrk.queue.push(Array.prototype.slice.call(arguments))};var n=window.pintrk;n.queue=[],n.version=\"3.0\";var t=document.createElement(\"script\");t.async=!0,t.src=e;var r=document.getElementsByTagName(\"script\")[0];r.parentNode.insertBefore(t,r)}}(\"https://s.pinimg.com/ct/core.js\");\n\n  pintrk('load', '" . self::TAG_ID_SLUG . "', " . self::USER_DATA_SLUG . " );\n  pintrk('page');";

	/**
	 * The noscript base tracking snippet.
	 * Documentation: https://help.pinterest.com/en/business/article/install-the-pinterest-tag
	 *
	 * @var string
	 */
	private static $noscript_base_tag = '<!-- Pinterest Pixel Base Code --><noscript><img height="1" width="1" style="display:none;" alt="" src="https://ct.pinterest.com/v3/?tid=' . self::TAG_ID_SLUG . '&noscript=1" /></noscript><!-- End Pinterest Pixel Base Code -->';

	/**
	 * A list of events that are to be printed out.
	 *
	 * @var string[]
	 */
	private static $events = array();

	/**
	 * A list of events that are to be stored.
	 *
	 * @var array
	 */
	private static $deferred_events = array();

	/**
	 * Initialises hooks a tracker need to operate.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wp_footer', array( $this, 'print_script' ) );
		add_action( 'wp_footer', array( $this, 'print_noscript' ) );
		add_action( 'shutdown', array( $this, 'save_deferred_events' ) );
	}

	/**
	 * Disables hooks a tracker could set.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function disable_hooks() {
		remove_action( 'wp_footer', array( $this, 'print_script' ) );
		remove_action( 'wp_footer', array( $this, 'print_noscript' ) );
		remove_action( 'shutdown', array( $this, 'save_deferred_events' ) );
	}

	/**
	 * Renders Pinterest Tag script part.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function print_script() {
		$active_tag = Pinterest_For_Woocommerce()::get_setting( 'tracking_tag' );
		if ( ! $active_tag ) {
			return;
		}
		$user_data = array( 'np' => 'woocommerce' );

		if ( Pinterest_For_Woocommerce()::get_setting( 'enhanced_match_support' ) ) {
			$email       = self::maybe_get_hashed_customer_email();
			$external_id = static::maybe_get_hashed_customer_external_id();

			if ( ! empty( $email ) ) {
				$user_data['em'] = $email;
			}

			if ( false !== $external_id ) {
				$user_data['external_id'] = $external_id;
			}
		}

		$script = str_replace(
			array( self::TAG_ID_SLUG, self::USER_DATA_SLUG ),
			array( sanitize_key( $active_tag ), wp_json_encode( $user_data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) ),
			self::$base_tag
		);
		echo "<!-- Pinterest Pixel Base Code -->\n";
		wp_print_inline_script_tag( $script, array( 'type' => 'text/javascript' ) );
		echo "<!-- End Pinterest Pixel Base Code -->\n";

		$events = array_merge(
			self::$events,
			static::load_deferred_events()
		);
		if ( ! empty( $events ) ) {
			// Consent plugins block the base tag by its pinimg.com URL, which this script does not contain.
			wp_print_inline_script_tag( self::guard_event_code( implode( PHP_EOL, $events ) ) );
		}

		wp_print_inline_script_tag( '', array( 'id' => 'pinterest-tag-placeholder' ) );
	}

	/**
	 * Renders Pinterest Tag <noscript/> part.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function print_noscript() {
		$active_tag = Pinterest_For_Woocommerce()::get_setting( 'tracking_tag' );
		if ( ! $active_tag ) {
			return;
		}
		$noscript = str_replace( self::TAG_ID_SLUG, sanitize_key( $active_tag ), self::$noscript_base_tag );
		echo $noscript; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped --- Printing hardcoded JS tracking code.
	}

	/**
	 * Generates Pinterest Tag event call.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name. e.g. Checkout, AddToCart, etc.
	 * @param array  $data       Corresponding event data object.
	 *
	 * @return string A generated event call.
	 */
	private static function get_event_code( string $event_name, array $data ) {
		if ( Tracking::EVENT_PAGE_VISIT === $event_name ) {
			return PageVisit::get_tag_event_code( $data );
		}

		$data_string = empty( $data ) ? null : wp_json_encode( $data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
		return sprintf(
			'pintrk( \'track\', \'%s\' %s);',
			$event_name,
			empty( $data_string ) ? '' : ', ' . $data_string
		);
	}

	/**
	 * Loads deferred event from the storage.
	 *
	 * @since 1.4.0
	 *
	 * @return array
	 */
	public static function load_deferred_events() {
		$transient_key = self::get_deferred_events_transient_key();
		if ( ! $transient_key ) {
			return array();
		}

		$async_events = get_transient( $transient_key );
		if ( ! $async_events ) {
			return array();
		}

		delete_transient( $transient_key );
		return $async_events;
	}

	/**
	 * Adds event into the list of events to be delayed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name. e.g. Checkout, AddToCart, etc.
	 * @param array  $data       Corresponding event data object.
	 *
	 * @return true
	 */
	public static function add_deferred_event( string $event_name, array $data ) {
		self::$deferred_events[] = self::get_event_code( $event_name, $data );
		return true;
	}

	/**
	 * Adds event into the list of events to be rendered.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name. e.g. Checkout, AddToCart, etc.
	 * @param array  $data       Corresponding event data object.
	 *
	 * @return true
	 */
	public static function add_event( string $event_name, array $data ) {
		self::$events[] = self::get_event_code( $event_name, $data );
		return true;
	}

	/**
	 * Saves events to be rendered the next page load.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public static function save_deferred_events() {
		$transient_key = self::get_deferred_events_transient_key();
		if ( ! $transient_key ) {
			return;
		}

		$existing_events       = static::load_deferred_events();
		self::$deferred_events = array_merge( $existing_events, self::$deferred_events );

		if ( ! empty( self::$deferred_events ) ) {
			set_transient( $transient_key, self::$deferred_events, DAY_IN_SECONDS );
		}
	}

	/**
	 * Tracks event.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name. e.g. Checkout, AddToCart, etc.
	 * @param Data   $data       Corresponding event data object.
	 *
	 * @return bool
	 */
	public function track_event( string $event_name, Data $data ) {
		$data = $this->prepare_request_data( $event_name, $data );
		if ( wp_doing_ajax() ) {
			return self::maybe_add_fragment( $event_name, $data );
		}

		/**
		 * If the cart redirect is enabled, force add the event to the deferred events list
		 * because if redirect is enabled, the cart page will be reloaded and the event will get lost.
		 */
		$is_redirect    = 'yes' === get_option( 'woocommerce_cart_redirect_after_add' );
		$is_add_to_cart = Tracking::EVENT_ADD_TO_CART === $event_name;
		if ( $is_redirect && $is_add_to_cart ) {
			return static::add_deferred_event( $event_name, $data );
		}

		return static::add_event( $event_name, $data );
	}

	/**
	 * Prepares event data for the request.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name. e.g. Checkout, AddToCart, etc.
	 * @param Data   $data       Corresponding event data object.
	 *
	 * @return array Event data.
	 */
	public function prepare_request_data( string $event_name, Data $data ) {
		$event_name = static::EVENT_MAP[ $event_name ] ?? '';
		$method     = "get_{$event_name}_data";
		if ( method_exists( $this, $method ) ) {
			$prepared_data = call_user_func( array( $this, $method ), $data );
		} else {
			$prepared_data = array(
				'event_id' => $data->get_event_id(),
			);
		}
		return $prepared_data;
	}

	/**
	 * Prepares data for search event.
	 *
	 * @see Tag::prepare_request_data()
	 * @since 1.4.0
	 *
	 * @param Search $data Search tracking data.
	 *
	 * @return array Prepared request data.
	 */
	private function get_search_data( Search $data ) {
		return array(
			'event_id'     => $data->get_event_id(),
			'search_query' => $data->get_search_query(),
		);
	}

	/**
	 * Prepares data for page visit event.
	 *
	 * @see Tag::prepare_request_data()
	 * @since 1.4.0
	 *
	 * @param Product|None $data Product tracking data.
	 *
	 * @return array Prepared request data.
	 */
	private function get_page_visit_data( Data $data ) {
		if ( $data instanceof None ) {
			return array(
				'event_id' => $data->get_event_id(),
			);
		}

		return array(
			'event_id'      => $data->get_event_id(),
			'product_id'    => $data->get_id(),
			'product_name'  => $data->get_name(),
			'product_price' => $data->get_price(),
			'currency'      => $data->get_currency(),
			'line_items'    => array( $this->get_line_item( $data ) ),
		);
	}

	/**
	 * Prepares data for view category event.
	 *
	 * @see Tag::prepare_request_data()
	 * @since 1.4.0
	 *
	 * @param Category $data Category tracking data.
	 *
	 * @return array Prepared request data.
	 */
	private function get_view_category_data( Category $data ) {
		return array(
			'event_id'         => $data->get_event_id(),
			'product_category' => $data->get_id(),
			'category_name'    => $data->get_name(),
		);
	}

	/**
	 * Prepares data for checkout event.
	 *
	 * @see Tag::prepare_request_data()
	 * @since 1.4.0
	 *
	 * @param Checkout $data Checkout tracking data.
	 *
	 * @return array Prepared request data.
	 */
	private function get_checkout_data( Checkout $data ) {
		return array(
			'event_id'       => $data->get_event_id(),
			'order_id'       => $data->get_order_id(),
			'value'          => $data->get_price(),
			'order_quantity' => $data->get_quantity(),
			'currency'       => $data->get_currency(),
			'line_items'     => array_map( array( $this, 'get_line_item' ), $data->get_items() ),
		);
	}

	/**
	 * Prepares data for add to cart event.
	 *
	 * @see Tag::prepare_request_data()
	 * @since 1.4.0
	 *
	 * @param Product $data Product tracking data.
	 *
	 * @return array Prepared request data.
	 */
	private function get_add_to_cart_data( Product $data ) {
		return array(
			'event_id'       => $data->get_event_id(),
			'product_id'     => $data->get_id(),
			'product_name'   => $data->get_name(),
			'value'          => $data->get_price() * $data->get_quantity(),
			'order_quantity' => $data->get_quantity(),
			'currency'       => $data->get_currency(),
			'line_items'     => array( $this->get_line_item( $data ) ),
		);
	}

	/**
	 * Prepares a product for the line_items event data.
	 *
	 * Pinterest documents the product fields of an event inside line_items,
	 * with string product IDs as in its examples. The category and brand are
	 * left out when the product has none.
	 *
	 * @link https://help.pinterest.com/en/business/article/add-event-codes
	 * @since x.x.x
	 *
	 * @param Product $item Product tracking data.
	 *
	 * @return array<string, mixed> Line item data.
	 */
	private function get_line_item( Product $item ) {
		$quantity  = $item->get_quantity();
		$line_item = array(
			'product_id'       => (string) $item->get_id(),
			'product_name'     => $item->get_name(),
			'product_price'    => (float) $item->get_price(),
			// Numeric strings become numbers; fractional quantities stay as they are.
			'product_quantity' => is_numeric( $quantity ) ? 0 + $quantity : $quantity,
		);

		if ( '' !== (string) $item->get_category() ) {
			$line_item['product_category'] = (string) $item->get_category();
		}

		if ( '' !== (string) $item->get_brand() ) {
			$line_item['product_brand'] = (string) $item->get_brand();
		}

		return $line_item;
	}

	/**
	 * @return mixed
	 */
	public static function get_active_tag() {
		return Pinterest_For_Woocommerce()::get_setting( 'tracking_tag' );
	}

	/**
	 * Get the formatted warning message for the potential conflicting tags.
	 *
	 * @since 1.4.0
	 *
	 * @return string The warning message.
	 */
	public static function get_third_party_tags_warning_message() {

		$third_party_tags = self::get_third_party_installed_tags();

		if ( empty( $third_party_tags ) ) {
			return '';
		}

		return sprintf(
		/* Translators: 1: Conflicting plugins, 2: Plugins Admin page opening tag, 3: Pinterest settings opening tag, 4: Closing anchor tag */
			esc_html__( 'The following installed plugin(s) can potentially cause problems with tracking: %1$s. %2$sRemove conflicting plugins%4$s or %3$smanage tracking settings%4$s.', 'pinterest-for-woocommerce' ),
			implode( ', ', $third_party_tags ),
			sprintf( '<a href="%s" target="_blank">', esc_url( admin_url( 'plugins.php' ) ) ),
			sprintf( '<a href="%s" target="_blank">', esc_url( wc_admin_url( '&path=/pinterest/settings' ) ) ),
			'</a>',
		);
	}

	/**
	 * Detect if there are other tags installed on the site.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, string> The list of installed tags.
	 */
	public static function get_third_party_installed_tags() {

		$third_party_tags = array();

		if ( defined( 'GTM4WP_VERSION' ) ) {
			$third_party_tags['gtm'] = 'Google Tag Manager';
		}

		if ( defined( 'PYS_PINTEREST_VERSION' ) ) {
			$third_party_tags['pys'] = 'Pixel Your Site - Pinterest Addon';
		}

		if ( class_exists( PinterestPlugin::class ) ) {
			$third_party_tags['softblues'] = 'Pinterest for WooCommerce by Softblues';
		}

		return $third_party_tags;
	}

	/**
	 * Returns the MD5 hash of the current customer's lowercase email, if any.
	 *
	 * @return string Hashed email, or an empty string if not available.
	 */
	private static function maybe_get_hashed_customer_email() {
		$user_email = static::get_normalized_customer_email();
		return '' !== $user_email ? md5( $user_email ) : '';
	}

	/**
	 * Returns the transient key for deferred events based on user session.
	 *
	 * @return string
	 */
	private static function get_deferred_events_transient_key() {
		if ( is_object( WC()->session ) ) {
			return 'pinterest_for_woocommerce_async_events_' . md5( WC()->session->get_customer_id() );
		}
		return '';
	}

	/**
	 * Runs event code only when the Pinterest base tag has defined `pintrk`.
	 *
	 * A consent plugin can block the base tag while still letting event scripts run.
	 *
	 * @since 1.6.3
	 *
	 * @param string $code Event JavaScript.
	 * @return string Guarded event JavaScript.
	 */
	private static function guard_event_code( string $code ) {
		return sprintf( "if ( typeof window.pintrk === 'function' ) {\n\t%s\n}", $code );
	}

	/**
	 * Adds a fragment to trigger Pinterest Tag event on add to cart event.
	 *
	 * The call is guarded because WooCommerce injects fragments with jQuery, which runs the script
	 * even when a consent plugin has blocked the base tag and `pintrk` is undefined.
	 *
	 * @since 1.4.0
	 *
	 * @param string $event_name Event name.
	 * @param array  $data       Event data.
	 * @return bool
	 */
	private static function maybe_add_fragment( string $event_name, array $data ) {
		if ( Tracking::EVENT_ADD_TO_CART === $event_name ) {
			$event = self::guard_event_code( self::get_event_code( $event_name, $data ) );
			add_filter(
				'woocommerce_add_to_cart_fragments',
				function ( $fragments ) use ( $event ) {
					$fragments['script#pinterest-tag-placeholder'] = wp_get_inline_script_tag( $event, array( 'id' => 'pinterest-tag-placeholder' ) );
					return $fragments;
				}
			);
		}
		return true;
	}
}
