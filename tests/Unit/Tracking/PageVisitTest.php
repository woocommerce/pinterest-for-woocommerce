<?php

namespace Automattic\WooCommerce\Pinterest\Tracking;

use Automattic\WooCommerce\Pinterest\API\Base;
use Automattic\WooCommerce\Pinterest\Logger;
use Automattic\WooCommerce\Pinterest\Tracking;
use Pinterest_For_Woocommerce;
use ReflectionProperty;
use WC_Helper_Product;
use WP_UnitTestCase;

/**
 * Tests for cache-safe PageVisit tracking.
 *
 * @version x.x.x
 */
class PageVisitTest extends WP_UnitTestCase {

	/**
	 * Original User-Agent value.
	 *
	 * @var string|null
	 */
	private $original_user_agent;

	/**
	 * Original remote address value.
	 *
	 * @var string|null
	 */
	private $original_remote_address;

	/** @var ReflectionProperty The API client's request-local cache. */
	private $token_cache;

	/** @var mixed The original token cache. */
	private $original_token;

	/**
	 * Set up tracking settings and a human browser request.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->token_cache = new ReflectionProperty( Base::class, 'token' );
		if ( PHP_VERSION_ID < 80100 ) {
			$this->token_cache->setAccessible( true );
		}
		$this->original_token = $this->token_cache->getValue();
		$this->token_cache->setValue( null, null );
		Pinterest_For_Woocommerce::save_token_data( array( 'access_token' => 'test-access-token' ) );

		// Snapshot raw request values for verbatim restoration in tearDown.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		$this->original_user_agent     = $_SERVER['HTTP_USER_AGENT'] ?? null;
		$this->original_remote_address = $_SERVER['REMOTE_ADDR'] ?? null;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/140.0.0.0';
		$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
		$_POST                      = array();

		Pinterest_For_Woocommerce::save_settings(
			array(
				'track_conversions'      => true,
				'track_conversions_capi' => true,
				'tracking_advertiser'    => 'PFW-123456789',
			)
		);
	}

	/**
	 * Restore request globals and filters.
	 */
	public function tearDown(): void {
		$this->token_cache->setValue( null, $this->original_token );
		$_POST          = array();
		Logger::$logger = null;
		remove_all_filters( 'pre_http_request' );

		if ( function_exists( 'WC' ) && isset( WC()->session ) ) {
			WC()->session->__unset( 'pinterest_for_woocommerce_click_id' );
		}

		if ( null === $this->original_user_agent ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $this->original_user_agent;
		}

		if ( null === $this->original_remote_address ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->original_remote_address;
		}

		parent::tearDown();
	}

	/**
	 * Public beacon hooks are registered for logged-in and logged-out visitors.
	 */
	public function test_registers_public_beacon_hooks() {
		$this->assertNotFalse( has_action( 'wp_ajax_' . PageVisit::AJAX_ACTION, array( PageVisit::class, 'handle_request' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_nopriv_' . PageVisit::AJAX_ACTION, array( PageVisit::class, 'handle_request' ) ) );
	}

	/**
	 * The rendered event contains runtime ID generation, not a cached PHP ID.
	 */
	public function test_tag_event_code_generates_event_id_in_browser() {
		$code = PageVisit::get_tag_event_code(
			array(
				'event_id'   => 'page_frozen_in_cache',
				'product_id' => 123,
			)
		);

		$this->assertStringNotContainsString( 'page_frozen_in_cache', $code );
		$this->assertStringContainsString( 'window.crypto.randomUUID', $code );
		$this->assertStringContainsString( 'eventData.event_id=eventId', $code );
		$this->assertStringContainsString( 'pintrk("track","PageVisit",eventData)', $code );
		$this->assertStringContainsString( PageVisit::AJAX_ACTION, $code );
		$this->assertStringNotContainsString( 'requestData.append("product_id"', $code );
		$this->assertStringNotContainsString( '_wpnonce', $code );
	}

	/**
	 * Tag-only tracking does not add an unnecessary server beacon.
	 */
	public function test_tag_event_code_omits_beacon_when_capi_is_disabled() {
		Pinterest_For_Woocommerce::save_setting( 'track_conversions_capi', false );

		$code = PageVisit::get_tag_event_code( array( 'event_id' => '' ) );

		$this->assertStringContainsString( 'var eventData={};', $code );
		$this->assertStringContainsString( 'pintrk("track","PageVisit",eventData)', $code );
		$this->assertStringNotContainsString( PageVisit::AJAX_ACTION, $code );
		$this->assertStringNotContainsString( 'sendBeacon', $code );
	}

	/**
	 * The standalone beacon generates the event ID in the browser and never calls pintrk.
	 *
	 * @return void
	 */
	public function test_print_beacon_script_omits_pintrk() {
		ob_start();
		PageVisit::print_beacon_script();
		$code = ob_get_clean();

		$this->assertStringStartsWith( '<script', $code );
		$this->assertStringContainsString( '(function(){var eventId="page_"+', $code );
		$this->assertStringContainsString( '}());', $code );
		$this->assertStringEndsWith( "</script>\n", $code );
		$this->assertStringContainsString( 'requestData.append("action","' . PageVisit::AJAX_ACTION . '")', $code );
		$this->assertStringContainsString( 'sendBeacon', $code );
		$this->assertMatchesRegularExpression( '/function sendPageVisit\(\)\{.*sendBeacon.*window\.fetch.*\}\}if\(document\.prerendering\)/', $code );
		$this->assertStringContainsString( '"prerenderingchange",sendPageVisit,{once:true}', $code );
		$this->assertStringContainsString( '}else{sendPageVisit();}', $code );
		$this->assertStringNotContainsString( 'pintrk', $code );
	}

	/**
	 * The standalone beacon prints nothing when the Conversions API is disabled.
	 */
	public function test_print_beacon_script_prints_nothing_when_capi_is_disabled() {
		Pinterest_For_Woocommerce::save_setting( 'track_conversions_capi', false );

		ob_start();
		PageVisit::print_beacon_script();

		$this->assertSame( '', ob_get_clean() );
	}

	/** Native script attributes also apply to the standalone CAPI beacon. */
	public function test_beacon_uses_wordpress_script_attributes() {
		$attributes = static function ( $attributes ) {
			$attributes['nonce'] = 'pinterest-beacon-test';
			return $attributes;
		};
		add_filter( 'wp_inline_script_attributes', $attributes );
		ob_start();
		PageVisit::print_beacon_script();
		$output = ob_get_clean();
		$this->assertStringContainsString( 'nonce="pinterest-beacon-test"', $output );
		$this->assertStringContainsString( 'requestData.append("action","' . PageVisit::AJAX_ACTION . '")', $output );
	}

	/**
	 * A nonce-free beacon sends one matching PageVisit event to CAPI.
	 */
	public function test_beacon_dispatches_page_visit_without_nonce() {
		$product         = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 25 ) );
		$spoofed_product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 50 ) );
		$source_url      = add_query_arg( 'campaign', 'pinterest', $product->get_permalink() );
		$requests        = 0;

		add_filter(
			'pre_http_request',
			function ( $response, $parsed_args ) use ( $product, $source_url, &$requests ) {
				++$requests;
				$body  = json_decode( $parsed_args['body'], true );
				$event = $body['data'][0];

				$this->assertSame( 'page_1234567890abcdef', $event['event_id'] );
				$this->assertSame( 'page_visit', $event['event_name'] );
				$this->assertSame( $source_url, $event['event_source_url'] );
				$this->assertSame( array( (string) $product->get_id() ), $event['custom_data']['content_ids'] );

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'events' => array( array( 'status' => 'processed' ) ),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			2
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => $source_url,
			'product_id'       => (string) $spoofed_product->get_id(),
		);

		PageVisit::handle_request();

		$this->assertSame( 1, $requests );
	}

	/**
	 * A product rendered through a query route keeps attribution when the URL lookup fails.
	 */
	public function test_signed_beacon_keeps_product_attribution_for_query_route() {
		$product   = WC_Helper_Product::create_simple_product();
		$another   = WC_Helper_Product::create_simple_product();
		$source    = add_query_arg(
			array(
				'post_type' => 'product',
				'name'      => $product->get_slug(),
			),
			home_url( '/' )
		);
		$other     = add_query_arg( 'name', $another->get_slug(), $source );
		$events    = array();
		$http_mock = static function ( $response, $args ) use ( &$events ) {
			$events[] = json_decode( $args['body'], true )['data'][0];
			return array(
				'body'     => wp_json_encode( array( 'events' => array( array( 'status' => 'processed' ) ) ) ),
				'response' => array( 'code' => 200 ),
			);
		};

		$this->go_to( $source );
		$this->assertSame( $product->get_id(), get_queried_object_id() );
		$this->assertSame( 0, url_to_postid( $source ) );

		ob_start();
		PageVisit::print_beacon_script();
		$script = ob_get_clean();
		$this->assertSame( 1, preg_match( '/requestData.append\("product_token","([a-f0-9]{64})"\)/', $script, $matches ) );

		add_filter( 'pre_http_request', $http_mock, 10, 2 );
		try {
			$_POST = array(
				'event_id'         => 'page_1234567890abcdef',
				'event_source_url' => add_query_arg( 'epik', 'click-id-on-cached-page', $source ),
				'product_id'       => (string) $product->get_id(),
				'product_token'    => $matches[1],
			);
			PageVisit::handle_request();

			$_POST['event_id']         = 'page_1234567890abcdeg';
			$_POST['event_source_url'] = $other;
			PageVisit::handle_request();
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertCount( 2, $events );
		$this->assertSame( array( (string) $product->get_id() ), $events[0]['custom_data']['content_ids'] );
		$this->assertArrayNotHasKey( 'custom_data', $events[1] );
	}

	/**
	 * PageVisit tracks the initial selection in the Tag and signed CAPI beacon.
	 *
	 * @dataProvider initial_variation_cases
	 * @param array       $defaults  Default product attributes.
	 * @param array       $query     Variation attributes in the landing URL.
	 * @param string|null $selection Expected variation color, or null for the parent.
	 * @param bool        $tag_active Whether to enable the browser Tag.
	 * @param bool        $submitted Whether the page was rendered after a form submission.
	 */
	public function test_page_visit_tracks_initial_variation( array $defaults, array $query, $selection, bool $tag_active, bool $submitted = false ) {
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes(
			array(
				WC_Helper_Product::create_product_attribute_object( 'color', array( 'red', 'blue' ) ),
				WC_Helper_Product::create_product_attribute_object( 'size', array( 'm' ) ),
			)
		);
		$product->set_default_attributes( $defaults );
		$product->save();
		$variations = array(
			'red'  => WC_Helper_Product::create_product_variation_object(
				$product->get_id(),
				'red-shirt',
				10,
				array(
					'pa_color' => 'red',
					'pa_size'  => 'm',
				)
			),
			'blue' => WC_Helper_Product::create_product_variation_object(
				$product->get_id(),
				'blue-shirt',
				20,
				array(
					'pa_color' => 'blue',
					'pa_size'  => '',
				)
			),
		);
		$expected   = null === $selection ? $product : $variations[ $selection ];
		$source     = add_query_arg( $query, $product->get_permalink() );
		$this->go_to( $source );
		if ( $submitted ) {
			$_POST = array(
				'attribute_pa_color' => 'blue',
				'attribute_pa_size'  => 'm',
			);
		}

		Pinterest_For_Woocommerce::save_settings(
			array(
				'track_conversions'      => true,
				'track_conversions_capi' => true,
				'tracking_advertiser'    => 'PFW-123456789',
				'tracking_tag'           => $tag_active ? 'test-tag' : '',
			)
		);
		$tag        = new Tag();
		$tracking   = new Tracking( array( $tag, new Conversions( new Data\User( '127.0.0.1', 'test' ) ) ) );
		$tag_events = new \ReflectionProperty( Tag::class, 'events' );
		$tag_events->setAccessible( true );
		$saved_events = $tag_events->getValue();
		$tag_events->setValue( null, array() );

		ob_start();
		try {
			$tracking->handle_page_visit();
			if ( $tag_active ) {
				$tag->print_script();
			}
		} finally {
			$script = ob_get_clean();
			$tag_events->setValue( null, $saved_events );
		}

		if ( $tag_active ) {
			$this->assertSame( 1, substr_count( $script, 'pintrk("track","PageVisit",eventData)' ) );
			$this->assertStringContainsString( '"product_id":' . $expected->get_id() . ',', $script );
			$this->assertStringContainsString( 'eventData.event_id=eventId', $script );
		}
		$this->assertSame( 1, preg_match( '/requestData.append\("product_id","(\d+)"\)/', $script, $id ) );
		$this->assertSame( (string) $expected->get_id(), $id[1] );
		$this->assertSame( 1, preg_match( '/requestData.append\("product_token","([a-f0-9]{64})"\)/', $script, $token ) );
		$this->assertStringContainsString( 'requestData.append("event_id",eventId)', $script );

		$events = array();
		add_filter(
			'pre_http_request',
			static function ( $response, $args ) use ( &$events ) {
				$events[] = json_decode( $args['body'], true )['data'][0];
				return array(
					'body'     => wp_json_encode( array( 'events' => array( array( 'status' => 'processed' ) ) ) ),
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			2
		);
		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => add_query_arg( 'epik', 'cached-visit', $source ),
			'product_id'       => $id[1],
			'product_token'    => $token[1],
		);
		PageVisit::handle_request();

		$this->assertCount( 1, $events );
		$this->assertSame( 'page_1234567890abcdef', $events[0]['event_id'] );
		$this->assertSame( array( (string) $expected->get_id() ), $events[0]['custom_data']['content_ids'] );
	}

	/** @return array Initial variation selection cases. */
	public function initial_variation_cases() {
		$defaults  = array(
			'pa_color' => 'red',
			'pa_size'  => 'm',
		);
		$blue_link = array(
			'attribute_pa_color' => 'blue',
			'attribute_pa_size'  => 'm',
		);
		return array(
			'variation link overrides default' => array( $defaults, $blue_link, 'blue', true ),
			'default selection'                => array( $defaults, array(), 'red', true ),
			'CAPI only'                        => array( array(), $blue_link, 'blue', false ),
			'no selection'                     => array( array(), array(), null, true ),
			'partial wildcard selection'       => array( array(), array( 'attribute_pa_color' => 'blue' ), null, true ),
			'invalid selection'                => array( $defaults, array( 'attribute_pa_color' => 'green' ), null, true ),
			'form submission'                  => array( $defaults, array(), null, true, true ),
		);
	}

	/**
	 * A tampered token or a malformed product ID does not attribute the visit.
	 */
	public function test_signed_beacon_rejects_tampered_product_reference() {
		$product   = WC_Helper_Product::create_simple_product();
		$source    = add_query_arg(
			array(
				'post_type' => 'product',
				'name'      => $product->get_slug(),
			),
			home_url( '/' )
		);
		$events    = array();
		$http_mock = static function ( $response, $args ) use ( &$events ) {
			$events[] = json_decode( $args['body'], true )['data'][0];
			return array(
				'body'     => wp_json_encode( array( 'events' => array( array( 'status' => 'processed' ) ) ) ),
				'response' => array( 'code' => 200 ),
			);
		};

		$this->go_to( $source );

		ob_start();
		PageVisit::print_beacon_script();
		$script = ob_get_clean();
		$this->assertSame( 1, preg_match( '/requestData.append\("product_token","([a-f0-9]{64})"\)/', $script, $matches ) );

		$token    = $matches[1];
		$tampered = substr( $token, 0, -1 ) . ( 'a' === substr( $token, -1 ) ? 'b' : 'a' );
		$cases    = array(
			'tampered token'      => array( (string) $product->get_id(), $tampered ),
			'exponent product ID' => array( $product->get_id() . 'e0', $token ),
			'array product ID'    => array( array( (string) $product->get_id() ), $token ),
		);

		add_filter( 'pre_http_request', $http_mock, 10, 2 );
		try {
			foreach ( $cases as $case => list( $product_id, $product_token ) ) {
				$_POST = array(
					'event_id'         => 'page_1234567890abcdef',
					'event_source_url' => $source,
					'product_id'       => $product_id,
					'product_token'    => $product_token,
				);
				PageVisit::handle_request();
				$this->assertArrayNotHasKey( 'custom_data', end( $events ), $case );
			}
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertCount( 3, $events );
	}

	/**
	 * A draft product or a variation of a draft parent reached through the URL
	 * fallback, and a product unpublished after its page was signed, send a
	 * generic PageVisit without product details.
	 */
	public function test_beacon_omits_unpublished_product_details() {
		$draft     = WC_Helper_Product::create_simple_product( true, array( 'status' => 'draft' ) );
		$product   = WC_Helper_Product::create_simple_product();
		$source    = add_query_arg(
			array(
				'post_type' => 'product',
				'name'      => $product->get_slug(),
			),
			home_url( '/' )
		);
		$events    = array();
		$http_mock = static function ( $response, $args ) use ( &$events ) {
			$events[] = json_decode( $args['body'], true )['data'][0];
			return array(
				'body'     => wp_json_encode( array( 'events' => array( array( 'status' => 'processed' ) ) ) ),
				'response' => array( 'code' => 200 ),
			);
		};

		$this->go_to( $source );
		ob_start();
		PageVisit::print_beacon_script();
		$script = ob_get_clean();
		$this->assertSame( 1, preg_match( '/requestData.append\("product_token","([a-f0-9]{64})"\)/', $script, $matches ) );

		$product->set_status( 'draft' );
		$product->save();

		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_status( 'draft' );
		$parent->save();
		$variation_id = $parent->get_children()[0];

		add_filter( 'pre_http_request', $http_mock, 10, 2 );
		try {
			$_POST = array(
				'event_id'         => 'page_1234567890abcdef',
				'event_source_url' => add_query_arg(
					array(
						'post_type' => 'product',
						'p'         => $draft->get_id(),
					),
					home_url( '/' )
				),
			);
			PageVisit::handle_request();

			$_POST = array(
				'event_id'         => 'page_1234567890abcdeg',
				'event_source_url' => $source,
				'product_id'       => (string) $product->get_id(),
				'product_token'    => $matches[1],
			);
			PageVisit::handle_request();

			$_POST = array(
				'event_id'         => 'page_1234567890abcdeh',
				'event_source_url' => add_query_arg(
					array(
						'post_type' => 'product_variation',
						'p'         => $variation_id,
					),
					home_url( '/' )
				),
			);
			PageVisit::handle_request();
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertCount( 3, $events );
		$this->assertArrayNotHasKey( 'custom_data', $events[0] );
		$this->assertArrayNotHasKey( 'custom_data', $events[1] );
		$this->assertArrayNotHasKey( 'custom_data', $events[2] );
	}

	/**
	 * A stored password on a product or its parent keeps both PageVisit payloads generic.
	 */
	public function test_protected_product_page_visit_omits_product_details() {
		$product   = WC_Helper_Product::create_simple_product();
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$tag       = new Tag();
		$capi      = new Conversions( new Data\User( '127.0.0.1', 'test' ) );

		foreach ( array( $product, $parent ) as $protected ) {
			wp_update_post(
				array(
					'ID'            => $protected->get_id(),
					'post_password' => $protected === $parent ? '0' : 'local-product-password',
				)
			);
		}

		foreach ( array( $product, $parent, $variation ) as $visited ) {
			$this->assertSame( 'publish', $visited->get_status() );
			$data = PageVisit::get_product_event_data( 'page_event', $visited );
			$this->assertSame(
				array( 'event_id' => 'page_event' ),
				$tag->prepare_request_data( Tracking::EVENT_PAGE_VISIT, $data )
			);
			$this->assertArrayNotHasKey(
				'custom_data',
				$capi->prepare_request_data( Tracking::EVENT_PAGE_VISIT, $data )
			);
		}
	}

	/**
	 * An authorized user previewing an unpublished product, or a variation of
	 * one, renders a generic PageVisit, while a published product keeps its details.
	 */
	public function test_unpublished_product_page_visit_has_no_product_details() {
		$published = WC_Helper_Product::create_simple_product();
		$draft     = WC_Helper_Product::create_simple_product( true, array( 'status' => 'draft' ) );
		$private   = WC_Helper_Product::create_simple_product( true, array( 'status' => 'private' ) );
		$parent    = WC_Helper_Product::create_variation_product();
		$parent->set_status( 'draft' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );

		$this->assertSame( 'publish', $variation->get_status() );
		$this->assertInstanceOf( Data\Product::class, PageVisit::get_product_event_data( 'page_event', $published ) );
		$this->assertInstanceOf( Data\None::class, PageVisit::get_product_event_data( 'page_event', $draft ) );
		$this->assertInstanceOf( Data\None::class, PageVisit::get_product_event_data( 'page_event', $private ) );
		$this->assertInstanceOf( Data\None::class, PageVisit::get_product_event_data( 'page_event', $variation ) );
	}

	/**
	 * A first landing on `?epik=...` reports the click ID even though the beacon
	 * request itself carries no query parameter, cookie, or session value yet.
	 */
	public function test_beacon_reads_click_id_from_source_url() {
		$product    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 25 ) );
		$source_url = add_query_arg( 'epik', 'landing-click-id', $product->get_permalink() );
		$requests   = 0;

		add_filter(
			'pre_http_request',
			function ( $response, $parsed_args ) use ( &$requests ) {
				++$requests;
				$body = json_decode( $parsed_args['body'], true );

				$this->assertSame( 'landing-click-id', $body['data'][0]['user_data']['click_id'] );

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'events' => array( array( 'status' => 'processed' ) ),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			2
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => $source_url,
		);

		PageVisit::handle_request();

		$this->assertSame( 1, $requests );
		$this->assertSame( 'landing-click-id', WC()->session->get( 'pinterest_for_woocommerce_click_id' ) );
	}

	/**
	 * An over-length `epik` value on the landing URL is discarded rather than
	 * stored and forwarded to the Conversions API.
	 */
	public function test_beacon_discards_over_length_click_id_from_source_url() {
		$product    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 25 ) );
		$source_url = add_query_arg( 'epik', str_repeat( 'a', 513 ), $product->get_permalink() );
		$requests   = 0;

		add_filter(
			'pre_http_request',
			function ( $response, $parsed_args ) use ( &$requests ) {
				++$requests;
				$body = json_decode( $parsed_args['body'], true );

				$this->assertArrayNotHasKey( 'click_id', $body['data'][0]['user_data'] );

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'events' => array( array( 'status' => 'processed' ) ),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			2
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => $source_url,
		);

		PageVisit::handle_request();

		$this->assertSame( 1, $requests );
		$this->assertNull( WC()->session->get( 'pinterest_for_woocommerce_click_id' ) );
	}

	/**
	 * Malformed browser event IDs are rejected before CAPI dispatch.
	 */
	public function test_beacon_rejects_invalid_event_id() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'pfw_test_blocked', 'Unexpected HTTP request in test.' );
			}
		);

		$_POST = array(
			'event_id'         => 'cached-id',
			'event_source_url' => home_url( '/shop/' ),
		);

		PageVisit::handle_request();

		$this->assertSame( 0, $requests );
	}

	/**
	 * A beacon from a visitor who refused marketing consent for the Conversions API is dropped.
	 *
	 * @return void
	 */
	public function test_beacon_rejected_when_conversions_api_consent_refused() {
		Pinterest_For_Woocommerce::save_setting( 'enable_debug_logging', true );
		add_filter( 'woocommerce_pinterest_disable_conversions_api_user_consent', '__return_true' );

		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'pfw_test_blocked', 'Unexpected HTTP request in test.' );
			}
		);

		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'log' )
			->with(
				'debug',
				'PageVisit beacon rejected: marketing consent for the Conversions API is not given.',
				array( 'source' => 'pinterest-for-woocommerce-conversions' )
			);
		Logger::$logger = $logger;

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => home_url( '/shop/' ),
		);

		PageVisit::handle_request();

		$this->assertSame( 0, $requests );
	}

	/**
	 * Dropped beacons leave a debug log entry in the conversions log.
	 */
	public function test_rejected_beacon_is_logged() {
		Pinterest_For_Woocommerce::save_setting( 'enable_debug_logging', true );

		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'log' )
			->with(
				'debug',
				'PageVisit beacon rejected: event_id is malformed.',
				array( 'source' => 'pinterest-for-woocommerce-conversions' )
			);
		Logger::$logger = $logger;

		$_POST = array(
			'event_id'         => 'cached-id',
			'event_source_url' => home_url( '/shop/' ),
		);

		PageVisit::handle_request();
	}

	/**
	 * Protocol-relative source URLs are rejected even when the host matches.
	 */
	public function test_beacon_rejects_protocol_relative_source_url() {
		$this->assert_source_url_rejected( '//' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/shop/' );
	}

	/**
	 * Source URLs carrying user info are rejected.
	 */
	public function test_beacon_rejects_source_url_with_user_info() {
		$this->assert_source_url_rejected( str_replace( '://', '://visitor@', home_url( '/shop/' ) ) );
	}

	/**
	 * Uppercase schemes are valid URLs and must not be rejected.
	 */
	public function test_beacon_accepts_uppercase_scheme_in_source_url() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode( array( 'events' => array( array( 'status' => 'processed' ) ) ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			}
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => str_replace( array( 'http://', 'https://' ), array( 'HTTP://', 'HTTPS://' ), home_url( '/shop/' ) ),
		);

		PageVisit::handle_request();

		$this->assertSame( 1, $requests );
	}

	/**
	 * Over-long source URLs are rejected.
	 */
	public function test_beacon_rejects_over_long_source_url() {
		$this->assert_source_url_rejected( home_url( '/' . str_repeat( 'a', 2048 ) . '/' ) );
	}

	/**
	 * Non-scalar required beacon fields are rejected before sanitization or dispatch.
	 */
	public function test_beacon_rejects_non_scalar_fields() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'pfw_test_blocked', 'Unexpected HTTP request in test.' );
			}
		);

		$valid_request = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => home_url( '/shop/' ),
		);

		foreach ( array_keys( $valid_request ) as $field ) {
			$_POST           = $valid_request;
			$_POST[ $field ] = array( 'invalid' );
			PageVisit::handle_request();
		}

		$this->assertSame( 0, $requests );
	}

	/**
	 * A non-product URL produces a generic PageVisit event.
	 */
	public function test_beacon_ignores_product_id_for_non_product_url() {
		$product    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 25 ) );
		$page_id    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$source_url = get_permalink( $page_id );
		$requests   = 0;

		add_filter(
			'pre_http_request',
			function ( $response, $parsed_args ) use ( $source_url, &$requests ) {
				++$requests;
				$body  = json_decode( $parsed_args['body'], true );
				$event = $body['data'][0];

				$this->assertSame( $source_url, $event['event_source_url'] );
				$this->assertArrayNotHasKey( 'custom_data', $event );

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'events' => array( array( 'status' => 'processed' ) ),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			2
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => $source_url,
			'product_id'       => (string) $product->get_id(),
		);

		PageVisit::handle_request();

		$this->assertSame( 1, $requests );
	}

	/**
	 * Sends an otherwise valid beacon with the given source URL and asserts no CAPI request is made.
	 *
	 * @param string $source_url Event source URL to post.
	 */
	private function assert_source_url_rejected( string $source_url ) {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'pfw_test_blocked', 'Unexpected HTTP request in test.' );
			}
		);

		$_POST = array(
			'event_id'         => 'page_1234567890abcdef',
			'event_source_url' => $source_url,
		);

		PageVisit::handle_request();

		$this->assertSame( 0, $requests );
	}
}
