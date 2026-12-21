<?php

namespace Automattic\WooCommerce\Pinterest;

use Automattic\WooCommerce\Pinterest\Tracking\Conversions;
use Automattic\WooCommerce\Pinterest\Tracking\Data;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Checkout;
use Automattic\WooCommerce\Pinterest\Tracking\Data\None;
use Automattic\WooCommerce\Pinterest\Tracking\Data\User;
use Automattic\WooCommerce\Pinterest\Tracking\PageVisit;
use Automattic\WooCommerce\Pinterest\Tracking\Tag;
use Automattic\WooCommerce\Pinterest\Tracking\Tracker;
use Pinterest_For_Woocommerce;
use WC_Helper_Product;

/**
 * Tests the Tracking class.
 *
 * @version x.x.x
 */
class TrackingTest extends \WP_UnitTestCase {

	/**
	 * Original $_SERVER['HTTP_USER_AGENT'] value, restored after each test.
	 *
	 * @var string|null
	 */
	private $original_user_agent;

	/**
	 * Per-test setup. Snapshots the inbound User-Agent so tests can mutate it
	 * freely and have it restored in tearDown.
	 */
	public function setUp(): void {
		parent::setUp();
		// Snapshot raw value for verbatim restoration in tearDown.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$this->original_user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
		$this->reset_cart_state();
	}

	/**
	 * Empties the cart and the AddToCart repeat guard so tests start clean.
	 */
	private function reset_cart_state() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( isset( WC()->cart ) ) {
			WC()->cart->empty_cart();
		}
		if ( isset( WC()->session ) ) {
			WC()->session->__unset( 'pinterest_for_woocommerce_add_to_cart_signatures' );
		}
	}

	/**
	 * Builds a throwaway cart the way express checkout simulators do: no session
	 * hooks, never WC()->cart.
	 *
	 * @return \WC_Cart
	 */
	private function get_isolated_cart() {
		add_filter( 'woocommerce_cart_session_initialize', '__return_false' );
		$cart = new \WC_Cart();
		remove_filter( 'woocommerce_cart_session_initialize', '__return_false' );

		return $cart;
	}

	/**
	 * Builds a tracker that records the events handed to it.
	 *
	 * @return Tracker
	 */
	private function get_recording_tracker() {
		return new class() extends Tracker {
			/**
			 * @var array Tracked event calls.
			 */
			private $tracked_events = array();

			/**
			 * Records a tracked event call.
			 *
			 * @param string $event_name Event name.
			 * @param Data   $data       Event data.
			 * @return true
			 */
			public function track_event( string $event_name, Data $data ) {
				$this->tracked_events[] = array(
					'event_name' => $event_name,
					'data'       => $data,
				);
				return true;
			}

			/**
			 * Gets recorded tracked event calls.
			 *
			 * @return array
			 */
			public function get_tracked_events() {
				return $this->tracked_events;
			}
		};
	}

	/**
	 * Per-test cleanup. Restores the inbound User-Agent and removes any
	 * filters added by tests on the crawler-detection hook.
	 */
	public function tearDown(): void {
		if ( null === $this->original_user_agent ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $this->original_user_agent;
		}

		remove_all_filters( 'pinterest_for_woocommerce_is_crawler_request' );
		$this->reset_cart_state();
		$this->reset_tag_events();

		parent::tearDown();
	}

	function test_tracking_adds_actions_monitoring() {
		$tracking = new Tracking();

		$this->assertEquals( 10, has_action( 'wp_footer', array( $tracking, 'handle_page_visit' ) ) );
		$this->assertEquals( 10, has_action( 'wp_footer', array( $tracking, 'handle_view_category' ) ) );
		$this->assertEquals( 10, has_action( 'woocommerce_add_to_cart', array( $tracking, 'handle_add_to_cart' ) ) );
		$this->assertEquals( 10, has_action( 'woocommerce_cart_item_removed', array( $tracking, 'handle_cart_item_removed' ) ) );
		$this->assertEquals( 10, has_action( 'woocommerce_after_cart_item_quantity_update', array( $tracking, 'handle_cart_item_quantity_update' ) ) );
		$this->assertEquals( 10, has_action( 'woocommerce_cart_emptied', array( $tracking, 'handle_cart_emptied' ) ) );
		$this->assertEquals( 10, has_action( 'woocommerce_before_thankyou', array( $tracking, 'handle_checkout' ) ) );
		$this->assertEquals( 10, has_action( 'wp_footer', array( $tracking, 'handle_search' ) ) );
	}

	public function test_trackers_are_empty_on_init() {
		$tracking = new Tracking();

		$this->assertEquals( array(), $tracking->get_trackers() );
	}

	public function test_tracker_is_added() {
		$tracking = new Tracking();

		$pinterest_tag_tracker = new Tag();
		$tracking->add_tracker( $pinterest_tag_tracker );

		$this->assertEquals( array( Tag::class => $pinterest_tag_tracker ), $tracking->get_trackers() );

		$this->assertEquals( 10, has_action( 'wp_footer', array( $pinterest_tag_tracker, 'print_script' ) ) );
		$this->assertEquals( 10, has_action( 'wp_footer', array( $pinterest_tag_tracker, 'print_noscript' ) ) );
		$this->assertEquals( 10, has_action( 'shutdown', array( $pinterest_tag_tracker, 'save_deferred_events' ) ) );
	}

	public function test_tracker_is_removed() {
		$tracking = new Tracking();

		$pinterest_tag_tracker = new Tag();
		$tracking->add_tracker( $pinterest_tag_tracker );

		$this->assertEquals( array( Tag::class => $pinterest_tag_tracker ), $tracking->get_trackers() );

		$tracking->remove_tracker( Tag::class );

		$this->assertEquals( array(), $tracking->get_trackers() );
		$this->assertFalse( has_action( 'wp_footer', array( $pinterest_tag_tracker, 'print_script' ) ) );
		$this->assertFalse( has_action( 'wp_footer', array( $pinterest_tag_tracker, 'print_noscript' ) ) );
		$this->assertFalse( has_action( 'shutdown', array( $pinterest_tag_tracker, 'save_deferred_events' ) ) );
	}

	public function test_tracking_calls_trackers() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$tracking = new Tracking();

		$pinterest_tag_tracker = $this->createMock( Tag::class );
		$tracking->add_tracker( $pinterest_tag_tracker );

		$data = new None( 'event_id' );
		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );

		$tracking->track_event( 'test', $data );
	}

	public function test_tracking_calls_multiple_trackers() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );

		$data = new None( 'event_id' );
		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );
		$pinterest_capi_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );

		$tracking->track_event( 'test', $data );
	}

	/**
	 * Crawler requests must skip the Conversions (CAPI) tracker while still
	 * dispatching to the Tag tracker. Browser-side rendering needs to keep
	 * happening so cached HTML carries Tag JS for real users.
	 */
	public function test_crawler_request_skips_conversions_tracker_only() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );

		$data = new None( 'event_id' );

		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );
		$pinterest_capi_tracker->expects( $this->never() )
			->method( 'track_event' );

		$tracking->track_event( 'test', $data );
	}

	/**
	 * Only speculative AddToCart events skip CAPI; Tag dispatch stays unchanged.
	 *
	 * @dataProvider speculative_tracking_events
	 * @param string $purpose     Speculation header value.
	 * @param string $event_name  Tracking event name.
	 * @param bool   $expect_capi Whether CAPI should receive the event.
	 * @return void
	 */
	public function test_speculative_request_tracking( $purpose, $event_name, $expect_capi ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$original                    = $_SERVER['HTTP_SEC_PURPOSE'] ?? null;
		$_SERVER['HTTP_SEC_PURPOSE'] = $purpose;
		try {
			Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );
			$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/140.0.0.0';
			$tag                        = $this->createMock( Tag::class );
			$conversions                = $this->createMock( Conversions::class );
			$data                       = new None( 'speculative-event' );
			$tag->expects( $this->once() )->method( 'track_event' )->with( $event_name, $data );
			$conversions->expects( $expect_capi ? $this->once() : $this->never() )->method( 'track_event' )->with( $event_name, $data );
			$tracking = new Tracking( array( $tag, $conversions ) );
			$tracking->track_event( $event_name, $data );
		} finally {
			if ( null === $original ) {
				unset( $_SERVER['HTTP_SEC_PURPOSE'] );
			} else {
				$_SERVER['HTTP_SEC_PURPOSE'] = $original;
			}
		}
	}

	/** @return array Speculative and ordinary event dispatch expectations. */
	public function speculative_tracking_events() {
		return array(
			array( 'prefetch', Tracking::EVENT_ADD_TO_CART, false ),
			array( 'prefetch;prerender', Tracking::EVENT_ADD_TO_CART, false ),
			array( 'navigate', Tracking::EVENT_ADD_TO_CART, true ),
			array( '', Tracking::EVENT_ADD_TO_CART, true ),
			array( 'prefetch;prerender', Tracking::EVENT_VIEW_CATEGORY, true ),
			array( 'prefetch;prerender', Tracking::EVENT_SEARCH, true ),
			array( 'prefetch;prerender', Tracking::EVENT_CHECKOUT, true ),
			array( '', Tracking::EVENT_VIEW_CATEGORY, true ),
			array( '', Tracking::EVENT_SEARCH, true ),
			array( '', Tracking::EVENT_CHECKOUT, true ),
			array( 'prefetch;prerender', Tracking::EVENT_PAGE_VISIT, false ),
		);
	}

	/**
	 * Non-crawler requests must dispatch to BOTH trackers (regression guard
	 * against an over-broad skip).
	 */
	public function test_non_crawler_request_fires_all_trackers() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );

		$data = new None( 'event_id' );

		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );
		$pinterest_capi_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );

		$tracking->track_event( 'test', $data );
	}

	/**
	 * A cached store prints the Tag for every visitor and leaves blocking it to
	 * the consent plugin, so refused marketing consent must still stop the
	 * server-side Conversions API dispatch for the current request.
	 *
	 * @return void
	 */
	public function test_conversions_api_consent_refusal_skips_conversions_tracker_only() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

		add_filter( 'woocommerce_pinterest_disable_conversions_api_user_consent', '__return_true' );

		$tag         = $this->createMock( Tag::class );
		$conversions = $this->createMock( Conversions::class );
		$tracking    = new Tracking( array( $tag, $conversions ) );
		$data        = new None( 'event_id' );

		$tag->expects( $this->once() )
			->method( 'track_event' )
			->with( Tracking::EVENT_SEARCH, $data );
		$conversions->expects( $this->never() )
			->method( 'track_event' );

		$tracking->track_event( Tracking::EVENT_SEARCH, $data );
	}

	/**
	 * PageVisit CAPI is sent by the browser beacon, not during HTML rendering.
	 */
	public function test_page_visit_skips_synchronous_conversions_tracker() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0';

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );

		$data = new None( '' );

		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( Tracking::EVENT_PAGE_VISIT, $data );
		$pinterest_capi_tracker->expects( $this->never() )
			->method( 'track_event' );

		$tracking->track_event( Tracking::EVENT_PAGE_VISIT, $data );
	}

	/**
	 * Without an active Tag the Tag tracker is skipped, so the CAPI beacon is
	 * printed by the page visit handler itself, once and without a pintrk call.
	 */
	public function test_page_visit_prints_beacon_when_tag_inactive_and_capi_enabled() {
		$output = $this->render_footer( '', true );

		$this->assertSame( 1, substr_count( $output, PageVisit::AJAX_ACTION ) );
		$this->assertSame( 1, substr_count( $output, 'var eventId="page_"+' ) );
		$this->assertStringNotContainsString( 'pintrk(', $output );
		$this->assertStringNotContainsString( 'https://s.pinimg.com/ct/core.js', $output );
		$this->assertStringNotContainsString( 'pinterest-tag-placeholder', $output );
	}

	/**
	 * Without a Tag and without the Conversions API there is nothing to print.
	 */
	public function test_page_visit_prints_nothing_when_tag_inactive_and_capi_disabled() {
		$output = $this->render_footer( '', false );

		$this->assertStringNotContainsString( PageVisit::AJAX_ACTION, $output );
		$this->assertStringNotContainsString( 'var eventId=', $output );
		$this->assertStringNotContainsString( 'pintrk(', $output );
	}

	/**
	 * The standalone beacon is deliberately not crawler-gated: HTML rendered for
	 * a crawler can be served to humans from a full-page cache, and the handler
	 * filters on the User-Agent of the beacon request itself.
	 */
	public function test_page_visit_beacon_prints_for_crawler_render_when_tag_inactive() {
		$output = $this->render_footer( '', true, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' );

		$this->assertSame( 1, substr_count( $output, PageVisit::AJAX_ACTION ) );
		$this->assertStringNotContainsString( 'pintrk(', $output );
	}

	/**
	 * With an active Tag the beacon is printed once, inside the Tag event code.
	 */
	public function test_page_visit_beacon_printed_once_when_tag_active() {
		$output = $this->render_footer( 'WD7AFW51GS', true );

		$this->assertSame( 1, substr_count( $output, PageVisit::AJAX_ACTION ) );
		$this->assertStringContainsString( 'pintrk("track","PageVisit",eventData);', $output );
		$this->assertStringContainsString( 'requestData.append("event_id",eventId)', $output );
		$this->assertStringContainsString( "pintrk('load', 'wd7afw51gs'", $output );
		$this->assertStringContainsString( 'pinterest-tag-placeholder', $output );
	}

	/**
	 * Renders wp_footer and returns the captured output.
	 *
	 * @param string $tracking_tag Tag ID setting, empty for no active Tag.
	 * @param bool   $capi         Whether the Conversions API is enabled.
	 * @param string $user_agent   Visitor User-Agent, a desktop browser by default.
	 *
	 * @return string
	 */
	private function render_footer( string $tracking_tag, bool $capi, string $user_agent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0' ) {
		Pinterest_For_Woocommerce::save_settings(
			array(
				'tracking_tag'           => $tracking_tag,
				'track_conversions'      => true,
				'track_conversions_capi' => $capi,
				'tracking_advertiser'    => 'PFW-123456789',
			)
		);
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		$this->reset_tag_events();

		$tracking = new Tracking( array( new Tag() ) );
		if ( $capi ) {
			$tracking->add_tracker( new Conversions( new User( '127.0.0.1', 'test-agent' ) ) );
		}

		// Core hooks a deprecated function on wp_footer which the test case would report.
		remove_action( 'wp_footer', 'the_block_template_skip_link' );

		ob_start();
		/**
		 * Renders the storefront footer, where the trackers print their output.
		 *
		 * @since 1.5.4
		 */
		do_action( 'wp_footer' );
		$output = ob_get_clean();

		$this->reset_tag_events();

		return $output;
	}

	/**
	 * Empties the static list of Tag events, which would otherwise leak into other tests.
	 */
	private function reset_tag_events() {
		$events = new \ReflectionProperty( Tag::class, 'events' );
		$events->setAccessible( true );
		$events->setValue( null, array() );
	}

	/**
	 * The `pinterest_for_woocommerce_is_crawler_request` filter must be able
	 * to flag an otherwise-human UA as a crawler and skip CAPI.
	 */
	public function test_filter_can_force_crawler_classification() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0.0.0';

		add_filter( 'pinterest_for_woocommerce_is_crawler_request', '__return_true' );

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );

		$data = new None( 'event_id' );

		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );
		$pinterest_capi_tracker->expects( $this->never() )
			->method( 'track_event' );

		$tracking->track_event( 'test', $data );
	}

	public function test_tracking_calls_no_detached_trackers() {
		Pinterest_For_Woocommerce::save_settings( array( 'tracking_tag' => 'WD7AFW51GS' ) );

		$tracking = new Tracking();

		$pinterest_tag_tracker  = $this->createMock( Tag::class );
		$pinterest_capi_tracker = $this->createMock( Conversions::class );

		$tracking->add_tracker( $pinterest_tag_tracker );
		$tracking->add_tracker( $pinterest_capi_tracker );
		$tracking->remove_tracker( get_class( $pinterest_capi_tracker ) );

		$data = new None( 'event_id' );
		$pinterest_tag_tracker->expects( $this->once() )
			->method( 'track_event' )
			->with( 'test', $data );
		$pinterest_capi_tracker->expects( $this->never() )
			->method( 'track_event' )
			->with( 'test', $data );

		$tracking->track_event( 'test', $data );
	}

	/**
	 * Tests that checkout tracking uses the paid order line unit price when a
	 * 100% discount drops the line total to zero.
	 */
	public function test_checkout_uses_paid_order_item_unit_price() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_subtotal( 40 );
		$item->set_total( 0 );
		$order->add_item( $item );
		$order->set_total( 0 );
		$order->save();

		$captured = null;
		$tracker  = $this->createMock( Tracker::class );
		$tracker->expects( $this->once() )
			->method( 'track_event' )
			->with(
				Tracking::EVENT_CHECKOUT,
				$this->callback(
					function ( Checkout $checkout ) use ( &$captured ) {
						$captured = $checkout;
						return true;
					}
				)
			);

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );

		$items = $captured->get_items();
		$this->assertCount( 1, $items );
		$this->assertEqualsWithDelta( 0.0, (float) $captured->get_price(), 0.0001 );
		$this->assertSame( 2, $items[0]->get_quantity() );
		$this->assertEqualsWithDelta( 0.0, (float) $items[0]->get_price(), 0.0001 );
	}

	/**
	 * Tests that checkout tracking divides the paid line total by quantity
	 * for partial discounts, rather than re-reading the catalog price.
	 */
	public function test_checkout_uses_partially_discounted_per_unit_price() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_subtotal( 40 );
		$item->set_total( 20 );
		$order->add_item( $item );
		$order->set_total( 20 );
		$order->save();

		$captured = null;
		$tracker  = $this->createMock( Tracker::class );
		$tracker->expects( $this->once() )
			->method( 'track_event' )
			->with(
				Tracking::EVENT_CHECKOUT,
				$this->callback(
					function ( Checkout $checkout ) use ( &$captured ) {
						$captured = $checkout;
						return true;
					}
				)
			);

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );

		$items = $captured->get_items();
		$this->assertCount( 1, $items );
		$this->assertEqualsWithDelta( 20.0, (float) $captured->get_price(), 0.0001 );
		$this->assertSame( 2, $items[0]->get_quantity() );
		$this->assertEqualsWithDelta( 10.0, (float) $items[0]->get_price(), 0.0001 );
	}

	/**
	 * Tests that checkout tracking excludes tax from the paid line unit price.
	 */
	public function test_checkout_uses_paid_order_item_unit_price_excluding_tax() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_subtotal( 40 );
		$item->set_total( 20 );
		$item->set_total_tax( 4 );
		$order->add_item( $item );
		$order->set_total( 24 );
		$order->save();

		$captured = null;
		$tracker  = $this->createMock( Tracker::class );
		$tracker->expects( $this->once() )
			->method( 'track_event' )
			->with(
				Tracking::EVENT_CHECKOUT,
				$this->callback(
					function ( Checkout $checkout ) use ( &$captured ) {
						$captured = $checkout;
						return true;
					}
				)
			);

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );

		$items = $captured->get_items();
		$this->assertCount( 1, $items );
		$this->assertEqualsWithDelta( 20.0, (float) $captured->get_price(), 0.0001 );
		$this->assertSame( 2, $items[0]->get_quantity() );
		$this->assertEqualsWithDelta( 10.0, (float) $items[0]->get_price(), 0.0001 );
	}

	/**
	 * Tests that checkout tracking excludes shipping from the order value.
	 */
	public function test_checkout_value_excludes_shipping() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_subtotal( 40 );
		$item->set_total( 20 );
		$order->add_item( $item );

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( 5 );
		$order->add_item( $shipping );

		$order->set_shipping_total( 5 );
		$order->set_total( 25 );
		$order->save();

		$captured = null;
		$tracker  = $this->createMock( Tracker::class );
		$tracker->expects( $this->once() )
			->method( 'track_event' )
			->with(
				Tracking::EVENT_CHECKOUT,
				$this->callback(
					function ( Checkout $checkout ) use ( &$captured ) {
						$captured = $checkout;
						return true;
					}
				)
			);

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );

		$items = $captured->get_items();
		$this->assertCount( 1, $items );
		$this->assertEqualsWithDelta( 20.0, (float) $captured->get_price(), 0.0001 );
		$this->assertSame( 2, $items[0]->get_quantity() );
		$this->assertEqualsWithDelta( 10.0, (float) $items[0]->get_price(), 0.0001 );
	}

	/**
	 * Test that checkout event ids remain stable for a given order.
	 */
	public function test_checkout_event_id_is_deterministic_for_order() {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 15,
			)
		);
		$order   = wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_currency( 'USD' );
		$order->calculate_totals();
		$order->save();

		$tracker  = new class() extends Tracker {
			/**
			 * @var array Tracked event calls.
			 */
			private $tracked_events = array();

			/**
			 * Records a tracked event call.
			 *
			 * @param string $event_name Event name.
			 * @param Data   $data       Event data.
			 * @return true
			 */
			public function track_event( string $event_name, Data $data ) {
				$this->tracked_events[] = array(
					'event_name' => $event_name,
					'data'       => $data,
				);
				return true;
			}

			/**
			 * Gets recorded tracked event calls.
			 *
			 * @return array
			 */
			public function get_tracked_events() {
				return $this->tracked_events;
			}
		};
		$tracking = new Tracking( array( $tracker ) );

		$tracking->handle_checkout( $order->get_id() );
		$tracking->handle_checkout( $order->get_id() );

		$expected_event_id = 'checkout_' . $order->get_id();
		$tracked_events    = $tracker->get_tracked_events();

		$this->assertCount( 2, $tracked_events );
		$this->assertSame( Tracking::EVENT_CHECKOUT, $tracked_events[0]['event_name'] );
		$this->assertSame( Tracking::EVENT_CHECKOUT, $tracked_events[1]['event_name'] );
		$this->assertInstanceOf( Checkout::class, $tracked_events[0]['data'] );
		$this->assertSame( $expected_event_id, $tracked_events[0]['data']->get_event_id() );
		$this->assertSame( $expected_event_id, $tracked_events[1]['data']->get_event_id() );

		// Per-product line item event ids stay non-deterministic (uniqid) by design.
		$first_call_items  = $tracked_events[0]['data']->get_items();
		$second_call_items = $tracked_events[1]['data']->get_items();
		$this->assertCount( 1, $first_call_items );
		$this->assertCount( 1, $second_call_items );
		$this->assertNotSame(
			$first_call_items[0]->get_event_id(),
			$second_call_items[0]->get_event_id()
		);

		$tag_data         = ( new Tag() )->prepare_request_data(
			Tracking::EVENT_CHECKOUT,
			$tracked_events[0]['data']
		);
		$conversions_data = ( new Conversions( new User( '127.0.0.1', 'test-agent' ) ) )->prepare_request_data(
			Tracking::EVENT_CHECKOUT,
			$tracked_events[0]['data']
		);

		$this->assertSame( $expected_event_id, $tag_data['event_id'] );
		$this->assertSame( $expected_event_id, $conversions_data['event_id'] );
	}

	/**
	 * Repeated hook fires that leave the cart in the same state describe one
	 * customer action, so only the first is reported. A fresh Tracking instance
	 * per fire stands in for the separate requests a retried add-to-cart makes.
	 */
	public function test_repeated_add_to_cart_for_unchanged_cart_is_reported_once() {
		$product = \WC_Helper_Product::create_simple_product();
		$tracker = $this->get_recording_tracker();

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );

		for ( $fire = 0; $fire < 4; $fire++ ) {
			$tracking = new Tracking( array( $tracker ) );
			$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
			$tracking->remove_tracker( get_class( $tracker ) );
		}

		$tracked_events = $tracker->get_tracked_events();
		$this->assertCount( 1, $tracked_events );
		$this->assertSame( Tracking::EVENT_ADD_TO_CART, $tracked_events[0]['event_name'] );
	}

	/**
	 * A second add that actually changes the cart is a separate customer action
	 * and is reported, with its own event id.
	 */
	public function test_add_to_cart_is_reported_again_when_cart_quantity_changes() {
		$product = \WC_Helper_Product::create_simple_product();
		$tracker = $this->get_recording_tracker();

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking      = new Tracking( array( $tracker ) );
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );

		WC()->cart->set_quantity( $cart_item_key, 2, false );
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$tracked_events = $tracker->get_tracked_events();
		$this->assertCount( 2, $tracked_events );
		$this->assertNotSame(
			$tracked_events[0]['data']->get_event_id(),
			$tracked_events[1]['data']->get_event_id()
		);
		// AddToCart reports what was added, not what the cart holds afterwards.
		$this->assertSame( 1, $tracked_events[0]['data']->get_quantity() );
		$this->assertSame( 1, $tracked_events[1]['data']->get_quantity() );
	}

	/**
	 * Two different products added in the same request are both reported.
	 */
	public function test_add_to_cart_guard_is_scoped_to_the_cart_item() {
		$first   = \WC_Helper_Product::create_simple_product();
		$second  = \WC_Helper_Product::create_simple_product();
		$tracker = $this->get_recording_tracker();

		$first_key  = WC()->cart->add_to_cart( $first->get_id(), 1 );
		$second_key = WC()->cart->add_to_cart( $second->get_id(), 1 );

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_add_to_cart( $first_key, $first->get_id(), 1, 0 );
		$tracking->handle_add_to_cart( $second_key, $second->get_id(), 1, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 2, $tracker->get_tracked_events() );
	}

	/**
	 * Express checkout buttons price a product by adding it to a throwaway cart.
	 * That runs add_to_cart() for real, firing the global hook, while the
	 * customer's cart is untouched. No customer action happened, so nothing is
	 * reported. Mirrors WooCommerce PayPal Payments' IsolatedCartSimulator.
	 */
	public function test_add_to_cart_on_an_isolated_cart_is_not_reported() {
		$product = \WC_Helper_Product::create_simple_product();
		$tracker = $this->get_recording_tracker();

		$isolated_cart = $this->get_isolated_cart();

		$tracking      = new Tracking( array( $tracker ) );
		$cart_item_key = $isolated_cart->add_to_cart( $product->get_id(), 1 );
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertNotEmpty( $cart_item_key );
		$this->assertEmpty( WC()->cart->get_cart_contents() );
		$this->assertCount( 0, $tracker->get_tracked_events() );
	}

	/**
	 * A simulation of a product the customer already holds produces the cart item
	 * key that is in their cart, so the cart lookup cannot tell it apart. The
	 * simulation flag the pricing extension raises closes that case.
	 */
	public function test_add_to_cart_during_a_declared_cart_simulation_is_not_reported() {
		$product = \WC_Helper_Product::create_simple_product();
		$tracker = $this->get_recording_tracker();

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking      = new Tracking( array( $tracker ) );

		add_filter( 'woocommerce_paypal_payments_is_simulating_cart', '__return_true' );
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		remove_filter( 'woocommerce_paypal_payments_is_simulating_cart', '__return_true' );

		$this->assertCount( 0, $tracker->get_tracked_events() );

		// The customer's own add is still reported once the simulation ends.
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 1, $tracker->get_tracked_events() );
	}

	/**
	 * Removing the item and adding it again lands on the same signature, but it
	 * is a new customer action, so the removal releases the guard. Driven through
	 * the live hooks rather than direct handler calls.
	 */
	public function test_add_to_cart_is_reported_again_after_the_item_is_removed() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->remove_cart_item( $cart_item_key );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 2, $tracker->get_tracked_events() );
	}

	/**
	 * Emptying the cart releases the guard for every item.
	 */
	public function test_add_to_cart_is_reported_again_after_the_cart_is_emptied() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 2, $tracker->get_tracked_events() );
	}

	/**
	 * Lowering the quantity and adding again lands on a quantity already reported,
	 * but the decrease releases the guard. The increase add_to_cart() itself makes
	 * through set_quantity() must not.
	 */
	public function test_add_to_cart_is_reported_again_after_a_quantity_decrease() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->set_quantity( $cart_item_key, 1, false );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 3, $tracker->get_tracked_events() );
		$this->assertSame( 2, WC()->cart->get_cart_item( $cart_item_key )['quantity'] );
	}

	/**
	 * A claim older than the repeat window no longer suppresses. The session
	 * timestamp is aged by hand to stand in for elapsed time.
	 */
	public function test_add_to_cart_repeat_guard_expires() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking->remove_tracker( get_class( $tracker ) );
		$this->assertCount( 1, $tracker->get_tracked_events() );

		$signature = $cart_item_key . ':1';
		WC()->session->set( 'pinterest_for_woocommerce_add_to_cart_signatures', array( $signature => time() - 31 ) );

		$later = new Tracking( array( $tracker ) );
		$later->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$later->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 2, $tracker->get_tracked_events() );
	}

	/**
	 * A suppressed repeat refreshes the claim, so a chain of retries spaced under
	 * the window keeps collapsing instead of leaking one event per window.
	 */
	public function test_add_to_cart_repeat_guard_window_slides() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$signature = $cart_item_key . ':1';
		WC()->session->set( 'pinterest_for_woocommerce_add_to_cart_signatures', array( $signature => time() - 20 ) );

		$later = new Tracking( array( $tracker ) );
		$later->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$later->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 1, $tracker->get_tracked_events() );
		$claims = WC()->session->get( 'pinterest_for_woocommerce_add_to_cart_signatures' );
		$this->assertGreaterThanOrEqual( time() - 1, $claims[ $signature ] );
	}

	/**
	 * A simulator disposing of its throwaway cart removes items from that cart,
	 * firing the same global hooks. That must not release the guard for the same
	 * product in the customer's cart.
	 */
	public function test_throwaway_cart_cleanup_does_not_release_the_guard() {
		$product  = \WC_Helper_Product::create_simple_product();
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->assertCount( 1, $tracker->get_tracked_events() );

		$isolated_cart = $this->get_isolated_cart();
		$isolated_cart->add_to_cart( $product->get_id(), 1 );
		$isolated_cart->remove_cart_item( $cart_item_key );
		$isolated_cart->add_to_cart( $product->get_id(), 1 );
		$isolated_cart->empty_cart();
		$tracking->remove_tracker( get_class( $tracker ) );

		$later = new Tracking( array( $tracker ) );
		$later->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$later->remove_tracker( get_class( $tracker ) );

		$this->assertSame( 1, WC()->cart->get_cart_item( $cart_item_key )['quantity'] );
		$this->assertCount( 1, $tracker->get_tracked_events() );
	}

	/**
	 * The order received page stays up when a purchased product has been deleted
	 * since: the page is reachable for as long as the customer keeps its link. The
	 * deleted product cannot be reported, but what was paid for it still is.
	 */
	public function test_checkout_for_an_order_with_a_deleted_product_reports_the_full_paid_value() {
		$kept    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 8,
				'price'         => 8,
			)
		);
		$deleted = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 12.5,
				'price'         => 12.5,
			)
		);

		$order = wc_create_order();
		$order->add_product( $kept, 1 );
		$order->add_product( $deleted, 2 );
		$order->calculate_totals();
		$order->save();

		$deleted->delete( true );

		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );

		$events = $tracker->get_tracked_events();
		$this->assertCount( 1, $events );
		$this->assertSame( Tracking::EVENT_CHECKOUT, $events[0]['event_name'] );

		$checkout = $events[0]['data'];
		$this->assertSame( '33.00', $checkout->get_price() );
		$this->assertSame( 3, $checkout->get_quantity() );

		$lines = array();
		foreach ( $checkout->get_items() as $item ) {
			$lines[] = array( $item->get_id(), (float) $item->get_price(), $item->get_quantity() );
		}
		$this->assertSame(
			array(
				array( $kept->get_id(), 8.0, 1 ),
			),
			$lines
		);
	}

	/**
	 * A hook fire for a product that no longer exists (deleted between the add
	 * and the hook, or a stale variation) must bail rather than call methods on
	 * false.
	 */
	public function test_add_to_cart_for_a_missing_product_is_not_reported() {
		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );

		$tracking->handle_add_to_cart( 'stale-cart-item-key', PHP_INT_MAX, 1, 0 );
		$tracking->handle_add_to_cart( 'stale-cart-item-key', 0, 1, PHP_INT_MAX );
		$tracking->remove_tracker( get_class( $tracker ) );

		$this->assertCount( 0, $tracker->get_tracked_events() );
	}

	/**
	 * PageVisit for a composite reports its minimum composite price, and 0 for a
	 * composite without a composite price, because the events multiply the price
	 * by the quantity.
	 *
	 * @dataProvider page_visit_composite_cases
	 *
	 * @param string    $min_price Minimum active composite price, '' for none.
	 * @param int|float $expected  Expected PageVisit price.
	 */
	public function test_page_visit_for_composite_uses_composite_price( $min_price, $expected ) {
		$product = \CompositeProductStub::create(
			$min_price,
			$min_price,
			array(
				'regular_price' => '10',
				'price'         => '10',
			)
		);

		$this->assertEquals( $expected, PageVisit::get_product_event_data( 'event-id', $product )->get_price() );
	}

	/**
	 * Composite prices and the expected PageVisit price.
	 *
	 * @return array
	 */
	public function page_visit_composite_cases() {
		return array(
			'composite price'    => array( '20', 20 ),
			'no composite price' => array( '', 0 ),
		);
	}

	/**
	 * AddToCart for a composite reports the configured price of the container
	 * and its components, and the Tag and the Conversions API send the same value.
	 */
	public function test_add_to_cart_for_composite_reports_configured_price() {
		$tracker = $this->get_recording_tracker();

		$container_key = \CompositeProductStub::add_to_cart( '5', 2, array( array( '10', 2 ), array( '3', 4 ) ) );
		$container_id  = WC()->cart->get_cart_item( $container_key )['product_id'];

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_add_to_cart( $container_key, $container_id, 2, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$tracked_events = $tracker->get_tracked_events();
		$this->assertCount( 1, $tracked_events );

		$data = $tracked_events[0]['data'];
		// 5 + 10 * 2 / 2 + 3 * 4 / 2.
		$this->assertEquals( 21, $data->get_price() );

		$tag_data         = ( new Tag() )->prepare_request_data( Tracking::EVENT_ADD_TO_CART, $data );
		$conversions_data = ( new Conversions( new User( '127.0.0.1', 'test-agent' ) ) )->prepare_request_data( Tracking::EVENT_ADD_TO_CART, $data );

		$this->assertEquals( 42, $tag_data['value'] );
		$this->assertEquals( 42, $conversions_data['custom_data']['value'] );
	}

	/**
	 * PageVisit, Checkout and AddToCart of a variation report the parent's category names
	 * as plain text and its brand, instead of linked HTML and a placeholder.
	 */
	public function test_variation_events_report_parent_category_and_brand() {
		$parent    = \WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$shirts    = wp_insert_term( 'Shirts & Tops', 'product_cat' );
		$sale      = wp_insert_term( 'Sale', 'product_cat' );
		$brand     = wp_insert_term( 'Acme', 'product_brand' );
		wp_set_object_terms( $parent->get_id(), array( $shirts['term_id'], $sale['term_id'] ), 'product_cat' );
		wp_set_object_terms( $parent->get_id(), $brand['term_id'], 'product_brand' );

		$page_visit = PageVisit::get_product_event_data( 'page_event', $variation );
		$this->assertSame( 'Sale, Shirts & Tops', $page_visit->get_category() );
		$this->assertSame( 'Acme', $page_visit->get_brand() );

		$tracker       = $this->get_recording_tracker();
		$cart_item_key = WC()->cart->add_to_cart(
			$parent->get_id(),
			1,
			$variation->get_id(),
			array(
				'attribute_pa_size'   => 'small',
				'attribute_pa_colour' => 'red',
				'attribute_pa_number' => '0',
			)
		);
		$tracking      = new Tracking( array( $tracker ) );
		$tracking->handle_add_to_cart( $cart_item_key, $parent->get_id(), 1, $variation->get_id() );
		$tracking->remove_tracker( get_class( $tracker ) );

		$add_to_cart = $tracker->get_tracked_events()[0]['data'];
		$this->assertSame( $variation->get_id(), $add_to_cart->get_id() );
		$this->assertSame( 'Sale, Shirts & Tops', $add_to_cart->get_category() );
		$this->assertSame( 'Acme', $add_to_cart->get_brand() );
		WC()->cart->empty_cart();

		$order = wc_create_order();
		$order->add_product( $variation, 1 );
		$order->calculate_totals();

		$tracker  = $this->get_recording_tracker();
		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_checkout( $order->get_id() );
		$tracking->remove_tracker( get_class( $tracker ) );

		$checkout      = $tracker->get_tracked_events()[0]['data'];
		$checkout_item = $checkout->get_items()[0];
		$this->assertSame( 'Sale, Shirts & Tops', $checkout_item->get_category() );
		$this->assertSame( 'Acme', $checkout_item->get_brand() );

		$conversions_data = ( new Conversions( new User( '127.0.0.1', 'test-agent' ) ) )->prepare_request_data( Tracking::EVENT_PAGE_VISIT, $page_visit );
		$this->assertSame( 'Sale, Shirts & Tops', $conversions_data['custom_data']['content_category'] );
		$this->assertSame( 'Acme', $conversions_data['custom_data']['contents'][0]['item_brand'] );

		$tag_data = ( new Tag() )->prepare_request_data( Tracking::EVENT_CHECKOUT, $checkout );
		$this->assertSame( 'Sale, Shirts & Tops', $tag_data['line_items'][0]['product_category'] );
		$this->assertSame( 'Acme', $tag_data['line_items'][0]['product_brand'] );
	}

	/**
	 * AddToCart reports the product's plain text categories, and a product with
	 * no brand sends no brand rather than a placeholder.
	 */
	public function test_add_to_cart_reports_plain_categories_and_no_placeholder_brand() {
		$product  = \WC_Helper_Product::create_simple_product();
		$category = wp_insert_term( 'Home & Garden', 'product_cat' );
		wp_set_object_terms( $product->get_id(), $category['term_id'], 'product_cat' );

		$tracker       = $this->get_recording_tracker();
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );

		$tracking = new Tracking( array( $tracker ) );
		$tracking->handle_add_to_cart( $cart_item_key, $product->get_id(), 1, 0 );
		$tracking->remove_tracker( get_class( $tracker ) );

		$data = $tracker->get_tracked_events()[0]['data'];
		$this->assertSame( 'Home & Garden', $data->get_category() );
		$this->assertSame( '', $data->get_brand() );
		$this->assertArrayNotHasKey( 'product_brand', ( new Tag() )->prepare_request_data( Tracking::EVENT_ADD_TO_CART, $data )['line_items'][0] );
	}
}
