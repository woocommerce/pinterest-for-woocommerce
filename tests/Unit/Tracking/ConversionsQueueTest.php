<?php

namespace Automattic\WooCommerce\Pinterest\Tracking;

use Automattic\WooCommerce\Pinterest\API\Base;
use Automattic\WooCommerce\Pinterest\Crypto;
use Automattic\WooCommerce\Pinterest\Tracking;
use Automattic\WooCommerce\Pinterest\Tracking\Data\Category;
use Automattic\WooCommerce\Pinterest\Tracking\Data\User;
use Pinterest_For_Woocommerce;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * Exercises durable browsing conversions with WordPress storage and the API client.
 *
 * @version x.x.x
 */
class ConversionsQueueTest extends WP_UnitTestCase {

	/** @var ReflectionProperty Request-local token cache. */
	private $token_cache;
	/** @var mixed Original token cache. */
	private $original_token;
	/** @var callable Test-owned opt-in callback. */
	private $opt_in;
	/** @var callable Test-owned HTTP callback. */
	private $http;
	/** @var array Captured HTTP requests. */
	private $requests = array();
	/** @var array|null Next mocked API response. */
	private $response;

	/** @return void */
	public function setUp(): void {
		parent::setUp();
		ConversionsQueue::clear();
		$this->token_cache = new ReflectionProperty( Base::class, 'token' );
		if ( PHP_VERSION_ID < 80100 ) {
			$this->token_cache->setAccessible( true );
		}
		$this->original_token = $this->token_cache->getValue();
		$this->token_cache->setValue( null, null );
		Pinterest_For_Woocommerce::save_settings(
			array(
				'tracking_advertiser'    => '123456789',
				'track_conversions'      => true,
				'track_conversions_capi' => true,
			)
		);
		Pinterest_For_Woocommerce::save_token_data( array( 'access_token' => 'test-queue-token' ) );
		$this->opt_in = static function () {
			return true;
		};
		$this->http   = function ( $pre, $args, $url ) {
			$this->requests[] = array(
				'url'  => $url,
				'args' => $args,
			);
			$data             = json_decode( $args['body'], true );
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => wp_json_encode( $this->response ?? array( 'events' => array_fill( 0, count( $data['data'] ), array( 'status' => 'processed' ) ) ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => '',
			);
		};
		add_filter( 'pre_http_request', $this->http, 10, 3 );
	}

	/** @return void */
	public function tearDown(): void {
		ConversionsQueue::clear();
		remove_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		remove_filter( 'pre_http_request', $this->http );
		remove_filter( 'woocommerce_pinterest_disable_conversions_api_user_consent', $this->opt_in );
		remove_filter( 'pinterest_for_woocommerce_is_crawler_request', $this->opt_in );
		$this->token_cache->setValue( null, $this->original_token );
		parent::tearDown();
	}

	/** @return array<string, array> */
	private function entries() {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $wpdb->esc_like( ConversionsQueue::PREFIX ) . '%' ) );
		return $names ? array_combine( $names, array_map( 'get_option', $names ) ) : array();
	}

	/** @return Conversions */
	private function tracker() {
		return new Conversions( new User( '192.0.2.10', 'Queue regression test' ) );
	}

	/** Existing stores retain their original synchronous behaviour. */
	public function test_background_delivery_is_opt_in() {
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'category-default', 1, 'Plants' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( array(), $this->entries() );
	}

	/** This fails against the original synchronous tracker. */
	public function test_opted_in_category_does_not_wait_for_http() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->assertTrue( $this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'category-queued', 1, 'Plants' ) ) );
		$this->assertSame( array(), $this->requests );
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$entry = reset( $entries );
		$this->assertIsString( $entry['event'] );
		$this->assertStringNotContainsString( '192.0.2.10', $entry['event'] );
		$event = json_decode( Crypto::decrypt( $entry['event'] ), true );
		$this->assertSame( 'category-queued', $event['event_id'] );
		$this->assertSame( '192.0.2.10', $event['user_data']['client_ip_address'] );
		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", key( $entries ) ) ) );
		$ids = as_get_scheduled_actions(
			array(
				'hook'  => ConversionsQueue::HOOK,
				'group' => ConversionsQueue::GROUP,
			),
			'ids'
		);
		$this->assertCount( 1, $ids );
		$this->assertSame( array(), \ActionScheduler::store()->fetch_action( reset( $ids ) )->get_args() );
	}

	/** Worker preserves data, uses current credentials, and removes confirmed events. */
	public function test_worker_sends_original_payload_with_current_token() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'category-send', 1, 'Plants' ) );
		$entries  = $this->entries();
		$entry    = reset( $entries );
		$expected = json_decode( Crypto::decrypt( $entry['event'] ), true );
		Pinterest_For_Woocommerce::save_token_data( array( 'access_token' => 'test-rotated-token' ) );
		$this->token_cache->setValue( null, null );
		ConversionsQueue::deliver();
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'Bearer test-rotated-token', $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( $expected, json_decode( $this->requests[0]['args']['body'], true )['data'][0] );
		$this->assertSame( array(), $this->entries() );
	}

	/** An unconfirmed event remains stored and retries later. */
	public function test_failed_response_retries_without_changing_event_id() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'category-retry', 1, 'Plants' ) );
		$this->response = array( 'events' => array( array( 'status' => 'failed' ) ) );
		ConversionsQueue::deliver();
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$entry = reset( $entries );
		$this->assertSame( 1, $entry['attempts'] );
		$this->assertGreaterThan( time(), $entry['next'] );
		$this->assertSame( 'category-retry', json_decode( Crypto::decrypt( $entry['event'] ), true )['event_id'] );
	}

	/** Each event is acknowledged individually within the batch. */
	public function test_partial_batch_response_only_removes_confirmed_events() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		foreach ( array( 'first', 'second' ) as $id ) {
			$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( $id, 1, 'Plants' ) );
		}
		$this->response = array( 'events' => array( array( 'status' => 'processed' ), array( 'status' => 'failed' ) ) );
		ConversionsQueue::deliver();
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'second', json_decode( Crypto::decrypt( reset( $entries )['event'] ), true )['event_id'] );
	}

	/** The API destination cannot change with a newly connected account. */
	public function test_changed_account_does_not_receive_old_events() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'account-bound', 1, 'Plants' ) );
		Pinterest_For_Woocommerce::save_setting( 'tracking_advertiser', '987654321' );
		ConversionsQueue::deliver();
		$this->assertSame( array(), $this->requests );
		$this->assertCount( 1, $this->entries() );
	}

	/** Retention is bounded even during a provider outage. */
	public function test_expired_event_is_removed_without_sending() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'expired', 1, 'Plants' ) );
		$entries          = $this->entries();
		$key              = key( $entries );
		$entry            = reset( $entries );
		$entry['created'] = time() - ConversionsQueue::TTL;
		update_option( $key, $entry, false );
		ConversionsQueue::deliver();
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->entries() );
	}

	/** Missing credentials still report an event as skipped. */
	public function test_no_token_does_not_accept_a_queued_event() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		Pinterest_For_Woocommerce::save_token_data( array() );
		$this->token_cache->setValue( null, null );
		$this->assertFalse( $this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'no-token', 1, 'Plants' ) ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->entries() );
	}

	/** Queueing cannot bypass the dispatcher's existing consent check. */
	public function test_dispatcher_retains_consent_check() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		add_filter( 'woocommerce_pinterest_disable_conversions_api_user_consent', $this->opt_in );
		$tracking = new Tracking( array( $this->tracker() ) );
		$tracking->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'no-consent', 1, 'Plants' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->entries() );
	}

	/** Queueing cannot bypass the dispatcher's crawler check. */
	public function test_dispatcher_retains_crawler_check() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		add_filter( 'pinterest_for_woocommerce_is_crawler_request', $this->opt_in );
		$tracking = new Tracking( array( $this->tracker() ) );
		$tracking->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'crawler', 1, 'Plants' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->entries() );
	}

	/** Queue capacity failures use the original synchronous request. */
	public function test_full_queue_falls_back_to_original_delivery() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		for ( $i = 0; $i < ConversionsQueue::LIMIT; ++$i ) {
			add_option( ConversionsQueue::PREFIX . $i, array(), '', false );
		}
		$this->assertTrue( $this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'overflow', 1, 'Plants' ) ) );
		$this->assertCount( 1, $this->requests );
		$this->assertCount( ConversionsQueue::LIMIT, $this->entries() );
	}

	/** No more than one bounded API batch is sent by a worker invocation. */
	public function test_worker_batch_size_is_bounded() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		for ( $i = 0; $i < ConversionsQueue::BATCH + 1; ++$i ) {
			$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'batch-' . $i, 1, 'Plants' ) );
		}
		ConversionsQueue::deliver();
		$this->assertCount( 1, $this->requests );
		$this->assertCount( ConversionsQueue::BATCH, json_decode( $this->requests[0]['args']['body'], true )['data'] );
		$this->assertCount( 1, $this->entries() );
	}

	/** A corrupt entry cannot prevent other valid events from being delivered. */
	public function test_corrupt_entry_does_not_block_the_batch() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		foreach ( array( 'corrupt', 'valid' ) as $id ) {
			$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( $id, 1, 'Plants' ) );
		}
		$entries        = $this->entries();
		$entry          = reset( $entries );
		$entry['event'] = 'not-valid-ciphertext';
		update_option( key( $entries ), $entry, false );
		ConversionsQueue::deliver();
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'valid', json_decode( $this->requests[0]['args']['body'], true )['data'][0]['event_id'] );
		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 1, reset( $entries )['attempts'] );
	}

	/** A single event ID cannot create an ever-growing queue. */
	public function test_duplicate_event_id_is_queued_once() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		for ( $i = 0; $i < 2; ++$i ) {
			$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'duplicate', 1, 'Plants' ) );
		}
		$this->assertCount( 1, $this->entries() );
		$this->assertSame( array(), $this->requests );
	}

	/** A scheduler error cannot silently swallow a foreground event. */
	public function test_scheduler_failure_uses_original_delivery() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$fail = static function ( $pre, $timestamp, $interval, $hook ) {
			return ConversionsQueue::HOOK === $hook ? 0 : $pre;
		};
		add_filter( 'pre_as_schedule_recurring_action', $fail, 10, 4 );
		try {
			$this->assertTrue( $this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'scheduler-failure', 1, 'Plants' ) ) );
			$this->assertCount( 1, $this->requests );
			$this->assertSame( array(), $this->entries() );
		} finally {
			remove_filter( 'pre_as_schedule_recurring_action', $fail );
		}
	}

	/** MySQL's connection lock prevents two workers from sending the same batch. */
	public function test_worker_lock_is_shared_between_database_connections() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'locked-worker', 1, 'Plants' ) );
		global $wpdb;
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = 'pinterest_capi_worker_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 24 );
		try {
			$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
			ConversionsQueue::deliver();
			$this->assertSame( array(), $this->requests );
			$this->assertCount( 1, $this->entries() );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$other->close();
		}
	}

	/** Disconnect cleanup cannot be undone by a failed in-flight request. */
	public function test_failed_worker_does_not_restore_cleared_data() {
		add_filter( 'woocommerce_pinterest_queue_browsing_conversions', $this->opt_in );
		$this->tracker()->track_event( Tracking::EVENT_VIEW_CATEGORY, new Category( 'disconnect', 1, 'Plants' ) );
		$this->response = array( 'events' => array( array( 'status' => 'failed' ) ) );
		$clear          = static function ( $pre ) {
			ConversionsQueue::clear();
			return $pre;
		};
		add_filter( 'pre_http_request', $clear, 9 );
		try {
			ConversionsQueue::deliver();
			$this->assertCount( 1, $this->requests );
			$this->assertSame( array(), $this->entries() );
		} finally {
			remove_filter( 'pre_http_request', $clear, 9 );
		}
	}
}
