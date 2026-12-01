<?php
/**
 * Class AuthTest
 *
 * Covers the OAuth callback state validation lifecycle.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Pinterest\Tests\Unit\Api;

use Automattic\WooCommerce\Pinterest\Logger;
use Pinterest_For_Woocommerce;
use RuntimeException;
use WP_REST_Request;
use WP_Test_REST_TestCase;

/**
 * Tests for the OAuth callback endpoint.
 *
 * @version x.x.x
 */
class AuthTest extends WP_Test_REST_TestCase {

	private const ROUTE = '/pinterest/v1/oauth/callback';

	/**
	 * Clears any issued state before each test.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		delete_transient( PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE );
	}

	/**
	 * Clears issued state and redirect hooks after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();
		delete_transient( PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE );
		remove_all_filters( 'wp_redirect' );
	}

	/**
	 * Tests the callback route is registered.
	 *
	 * @return void
	 */
	public function test_callback_route_registered() {
		$this->assertArrayHasKey( self::ROUTE, rest_get_server()->get_routes() );
	}

	/**
	 * Tests the callback rejects a request when no state has been issued.
	 *
	 * @return void
	 */
	public function test_callback_rejects_request_when_no_state_issued() {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests the callback rejects a non-string state when no state has been issued.
	 *
	 * @return void
	 */
	public function test_callback_rejects_non_string_state_when_no_state_issued() {
		$request = $this->request();
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'state' => false ) ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests the callback rejects a request without a state when one has been issued.
	 *
	 * @return void
	 */
	public function test_callback_rejects_missing_state_when_state_issued() {
		$this->issue_state();

		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests the callback rejects a state that does not match the issued one.
	 *
	 * @return void
	 */
	public function test_callback_rejects_mismatched_state() {
		$this->issue_state();

		$response = rest_get_server()->dispatch( $this->request( 'wrong-state!' ) );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests the callback rejects a state whose transient has expired.
	 *
	 * @return void
	 */
	public function test_callback_rejects_expired_state() {
		$this->issue_state( -1 );

		$response = rest_get_server()->dispatch( $this->request( 'issued-state' ) );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests the callback accepts the issued state and consumes it.
	 *
	 * @return void
	 */
	public function test_callback_accepts_matching_state_and_consumes_it() {
		$this->issue_state();

		$this->assertNotNull( $this->dispatch_until_redirect( $this->request( 'issued-state' ) ) );
		$this->assertFalse( get_transient( PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE ) );
	}

	/**
	 * Tests the callback rejects a state that has already been used.
	 *
	 * @return void
	 */
	public function test_callback_rejects_replayed_state() {
		$this->issue_state();
		$request = $this->request( 'issued-state' );

		$this->assertNotNull( $this->dispatch_until_redirect( $request ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Tests an older callback cannot consume the state of a newer attempt from the same session.
	 *
	 * @return void
	 */
	public function test_older_attempt_cannot_consume_newer_state() {
		$older = $this->start_connection();
		$newer = $this->start_connection();

		$this->assertNotSame( $older, $newer );
		$this->assertEquals( 401, rest_get_server()->dispatch( $this->request( $older ) )->get_status() );
		$this->assertNotNull( $this->dispatch_until_redirect( $this->request( $newer ) ) );
	}

	/**
	 * Tests a rejected request is sent back to the settings page rather than served as a raw error.
	 *
	 * @return void
	 */
	public function test_callback_rejection_redirects_to_settings_page() {
		rest_get_server()->dispatch( $this->request( 'not-issued' ) );

		$this->assertSame( 10, has_filter( 'rest_pre_serve_request', array( $this->auth(), 'redirect_to_settings_page' ) ) );
	}

	/**
	 * Tests an accepted request is served normally with no redirect hooked.
	 *
	 * @return void
	 */
	public function test_callback_acceptance_does_not_hook_redirect() {
		$this->issue_state();

		$this->assertNotNull( $this->dispatch_until_redirect( $this->request( 'issued-state' ) ) );
		$this->assertFalse( has_filter( 'rest_pre_serve_request', array( $this->auth(), 'redirect_to_settings_page' ) ) );
	}

	/**
	 * Tests a connection without feature flags saves the account and turns the OAuth features off.
	 *
	 * @return void
	 */
	public function test_callback_without_feature_flags_saves_the_account_and_disables_the_features() {
		// Keep the post-connection API calls out of the test; only the callback's own work is under test.
		remove_all_actions( 'pinterest_for_woocommerce_token_saved' );
		Pinterest_For_Woocommerce::save_setting( 'track_conversions', true );
		Pinterest_For_Woocommerce::save_setting( 'product_sync_enabled', true );
		$this->issue_state();

		$request = $this->request( 'issued-state' );
		$request->set_param( 'token_data', base64_encode( rawurlencode( wp_json_encode( array( 'access_token' => 'test-access-token' ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the payload the way the connect server sends it.
		$request->set_param( 'info', base64_encode( rawurlencode( wp_json_encode( array( 'advertiser_id' => 'ai-1234567890' ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the payload the way the connect server sends it.

		$empty_catalog = static function () {
			return array(
				'body'     => '{"items":[]}',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
			);
		};
		add_filter( 'pre_http_request', $empty_catalog );
		try {
			$this->assertNotNull( $this->dispatch_until_redirect( $request ) );
		} finally {
			remove_filter( 'pre_http_request', $empty_catalog );
		}
		$this->assertSame( 'ai-1234567890', Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ) );
		$this->assertFalse( Pinterest_For_Woocommerce::get_setting( 'track_conversions', true ) );
		$this->assertFalse( Pinterest_For_Woocommerce::get_setting( 'product_sync_enabled', true ) );
	}

	/**
	 * A callback must stop before setup if it reads back older connection data.
	 *
	 * @dataProvider retained_connection_data_keys
	 * @param string $key The option field whose old value is retained.
	 * @param string $old_advertiser The advertiser ID already stored.
	 * @return void
	 */
	public function test_callback_stops_when_saved_connection_data_is_stale( $key, $old_advertiser ) {
		Pinterest_For_Woocommerce::save_token_data( array( 'access_token' => 'old-token' ) );
		Pinterest_For_Woocommerce::save_connection_info_data(
			array(
				'advertiser_id' => $old_advertiser,
				'tag_id'        => 'old-tag',
			)
		);
		Pinterest_For_Woocommerce::save_setting( 'tracking_advertiser', $old_advertiser );
		Pinterest_For_Woocommerce::save_setting( 'tracking_tag', 'old-tag' );

		$option_hook  = 'pre_update_option_' . PINTEREST_FOR_WOOCOMMERCE_DATA_NAME;
		$retain_value = static function ( $data, $old_data ) use ( $key ) {
			$data[ $key ] = $old_data[ $key ];
			return $data;
		};
		$before_setup = did_action( 'pinterest_for_woocommerce_token_saved' );
		remove_all_actions( 'pinterest_for_woocommerce_token_saved' );
		add_filter( $option_hook, $retain_value, 10, 2 );
		$this->issue_state();

		try {
			$redirect_url = $this->dispatch_until_redirect( $this->connection_request() );
		} finally {
			remove_filter( $option_hook, $retain_value, 10 );
		}

		$this->assertNotNull( $redirect_url );
		parse_str( (string) wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query_args );
		$this->assertArrayHasKey( 'error', $query_args );
		$this->assertSame( $before_setup, did_action( 'pinterest_for_woocommerce_token_saved' ) );
		$this->assertFalse( Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ) );
		$this->assertFalse( Pinterest_For_Woocommerce::get_setting( 'tracking_tag', true ) );
	}

	/**
	 * @return array The token data and connection data write cases.
	 */
	public function retained_connection_data_keys(): array {
		return array(
			'token write'                   => array( 'token_data', 'old-advertiser' ),
			'advertiser write'              => array( 'connection_info_data', 'old-advertiser' ),
			'tag write for same advertiser' => array( 'connection_info_data', 'new-advertiser' ),
		);
	}

	/**
	 * An omitted tag matches the false value stored by legacy token exchange.
	 *
	 * @return void
	 */
	public function test_callback_accepts_legacy_empty_tag_after_rejected_write() {
		Pinterest_For_Woocommerce::save_connection_info_data(
			array(
				'advertiser_id' => 'new-advertiser',
				'tag_id'        => false,
			)
		);
		$option_hook = 'pre_update_option_' . PINTEREST_FOR_WOOCOMMERCE_DATA_NAME;
		$retain_info = static function ( $data, $old_data ) {
			$data['connection_info_data'] = $old_data['connection_info_data'];
			return $data;
		};

		remove_all_actions( 'pinterest_for_woocommerce_token_saved' );
		add_filter( $option_hook, $retain_info, 10, 2 );
		$this->issue_state();
		try {
			$this->assertNotEmpty( $this->dispatch_until_redirect( $this->connection_request( null ) ) );
		} finally {
			remove_filter( $option_hook, $retain_info, 10 );
		}

		$this->assertSame( 'new-advertiser', Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ) );
		$this->assertFalse( Pinterest_For_Woocommerce::get_setting( 'tracking_tag', true ) );
	}

	/**
	 * New conversion settings become available only after setup completes with the new token.
	 *
	 * @dataProvider oauth_setup_outcomes
	 * @param string $outcome How the setup hook ends.
	 * @return void
	 */
	public function test_callback_saves_tracking_settings_after_successful_setup( $outcome ) {
		Pinterest_For_Woocommerce::save_setting( 'tracking_advertiser', 'old-advertiser' );
		Pinterest_For_Woocommerce::save_setting( 'tracking_tag', 'old-tag' );
		$previous_capi_enabled = 'exception' === $outcome;
		Pinterest_For_Woocommerce::save_setting( 'track_conversions_capi', $previous_capi_enabled );
		$settings_during_setup = array();
		$setup                 = static function () use ( $outcome, &$settings_during_setup ) {
			$settings_during_setup = array(
				Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ),
				Pinterest_For_Woocommerce::get_setting( 'tracking_tag', true ),
				Pinterest_For_Woocommerce::get_setting( 'product_sync_enabled', true ),
				Pinterest_For_Woocommerce::get_setting( 'track_conversions_capi', true ),
			);
			if ( 'exception' === $outcome ) {
				throw new RuntimeException( 'Simulated setup failure.' );
			}
			if ( 'cleared' === $outcome ) {
				Pinterest_For_Woocommerce::reset_connection();
			}
		};
		remove_all_actions( 'pinterest_for_woocommerce_token_saved' );
		add_action( 'pinterest_for_woocommerce_token_saved', $setup );
		$this->issue_state();

		$errors = array();
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'log' )->willReturnCallback(
			static function ( $level, $message ) use ( &$errors ) {
				if ( 'error' === $level ) {
					$errors[] = $message;
				}
			}
		);
		$original_logger = Logger::$logger;
		Logger::$logger  = $logger;

		try {
			$redirect_url = $this->dispatch_until_redirect( $this->connection_request() );
		} finally {
			Logger::$logger = $original_logger;
			remove_action( 'pinterest_for_woocommerce_token_saved', $setup );
		}

		$this->assertNotNull( $redirect_url );
		parse_str( (string) wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query_args );
		$this->assertSame( 'success' !== $outcome, isset( $query_args['error'] ) );
		$this->assertSame( array( false, false, true, $previous_capi_enabled ), $settings_during_setup );
		$this->assertSame( 'success' === $outcome ? 'new-advertiser' : false, Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ) );
		$this->assertSame( 'success' === $outcome ? 'new-tag' : false, Pinterest_For_Woocommerce::get_setting( 'tracking_tag', true ) );
		$this->assertSame( 'success' === $outcome || $previous_capi_enabled, Pinterest_For_Woocommerce::get_setting( 'track_conversions_capi', true ) );

		if ( 'success' !== $outcome ) {
			$expected_stage = 'exception' === $outcome ? 'running token_saved hooks' : 'verifying the access token after setup';
			$logged_errors  = implode( "\n", $errors );
			$this->assertStringContainsString( 'Pinterest OAuth setup failed while ' . $expected_stage, $logged_errors );
			$this->assertStringNotContainsString( 'Simulated setup failure.', $logged_errors );
		}
	}

	/**
	 * @return array The setup outcomes.
	 */
	public function oauth_setup_outcomes(): array {
		return array(
			'completed'           => array( 'success' ),
			'hook threw'          => array( 'exception' ),
			'credentials cleared' => array( 'cleared' ),
		);
	}

	/**
	 * A rejected settings write must leave the active advertiser and token in a safe state.
	 *
	 * @dataProvider rejected_tracking_writes
	 * @param string|null $blocked_advertiser The advertiser value whose write is rejected.
	 * @param string      $expected_token The token that should remain stored.
	 * @param mixed       $expected_advertiser The advertiser exposed after the callback.
	 * @return void
	 */
	public function test_callback_handles_rejected_tracking_settings_write( $blocked_advertiser, $expected_token, $expected_advertiser ) {
		Pinterest_For_Woocommerce::save_token_data( array( 'access_token' => 'old-token' ) );
		Pinterest_For_Woocommerce::save_setting( 'tracking_advertiser', 'old-advertiser' );
		$option_hook = 'pre_update_option_' . PINTEREST_FOR_WOOCOMMERCE_OPTION_NAME;
		$reject      = static function ( $settings, $previous ) use ( $blocked_advertiser ) {
			return $blocked_advertiser === $settings['tracking_advertiser'] ? $previous : $settings;
		};

		remove_all_actions( 'pinterest_for_woocommerce_token_saved' );
		add_filter( $option_hook, $reject, 10, 2 );
		$this->issue_state();
		try {
			$redirect_url = $this->dispatch_until_redirect( $this->connection_request() );
		} finally {
			remove_filter( $option_hook, $reject, 10 );
		}

		$this->assertNotNull( $redirect_url );
		parse_str( (string) wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query_args );
		$this->assertArrayHasKey( 'error', $query_args );
		$this->assertSame( $expected_token, Pinterest_For_Woocommerce::get_access_token()['access_token'] );
		$this->assertSame( $expected_advertiser, Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser', true ) );
	}

	/** @return array The settings write failures before and after replacing the token. */
	public function rejected_tracking_writes(): array {
		return array(
			'clear old advertiser' => array( null, 'old-token', 'old-advertiser' ),
			'publish new account'  => array( 'new-advertiser', 'new-token', false ),
		);
	}

	/**
	 * Returns the Auth controller instance registered for the callback route.
	 *
	 * @return object
	 */
	private function auth() {
		return rest_get_server()->get_routes()[ self::ROUTE ][0]['permission_callback'][0];
	}

	/**
	 * Builds a callback request, optionally carrying a state parameter.
	 *
	 * @param string|null $state The state parameter, or null to omit it.
	 * @return WP_REST_Request
	 */
	private function request( ?string $state = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', self::ROUTE );

		if ( null !== $state ) {
			$request->set_param( 'state', $state );
		}

		return $request;
	}

	/**
	 * @param string|null $tag_id The tag ID, or null to omit it from the callback.
	 * @return WP_REST_Request Callback request with new OAuth credentials.
	 */
	private function connection_request( ?string $tag_id = 'new-tag' ): WP_REST_Request {
		$request = $this->request( 'issued-state' );
		$request->set_param( 'token_data', base64_encode( rawurlencode( wp_json_encode( array( 'access_token' => 'new-token' ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the payload the way the connect server sends it.
		$info = array(
			'advertiser_id' => 'new-advertiser',
			'feature_flags' => array(
				'catalog' => true,
				'tags'    => true,
				'CAPI'    => true,
			),
		);
		if ( null !== $tag_id ) {
			$info['tag_id'] = $tag_id;
		}
		$request->set_param( 'info', base64_encode( rawurlencode( wp_json_encode( $info ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the payload the way the connect server sends it.
		return $request;
	}

	/**
	 * Stores an issued state the way the connect flow does.
	 *
	 * @param int $expiration Transient lifetime in seconds.
	 * @return void
	 */
	private function issue_state( int $expiration = MINUTE_IN_SECONDS ): void {
		set_transient( PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE, 'issued-state', $expiration );
	}

	/**
	 * Starts the connect flow and returns the state sent to Woo Connect.
	 *
	 * @return string
	 */
	private function start_connection(): string {
		parse_str( (string) wp_parse_url( Pinterest_For_Woocommerce::get_middleware_url(), PHP_URL_QUERY ), $query );
		return $query['nonce'];
	}

	/**
	 * Dispatches the request and captures the handler's redirect URL.
	 *
	 * The callback always ends in a redirect followed by exit, so the redirect is turned into an
	 * exception to observe that the handler ran without terminating the process.
	 *
	 * @param WP_REST_Request $request The request to dispatch.
	 * @return string|null The redirect URL, or null when the callback did not redirect.
	 */
	private function dispatch_until_redirect( WP_REST_Request $request ): ?string {
		$redirect_url = null;
		$redirect     = static function ( $location ) use ( &$redirect_url ) {
			$redirect_url = $location;
			throw new RuntimeException( 'redirected' );
		};

		add_filter( 'wp_redirect', $redirect );

		try {
			rest_get_server()->dispatch( $request );
			return null;
		} catch ( RuntimeException $e ) {
			if ( 'redirected' !== $e->getMessage() ) {
				throw $e;
			}
			return $redirect_url;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
	}
}
