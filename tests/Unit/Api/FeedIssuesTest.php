<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Pinterest\Tests\Unit\Api;

use Pinterest_For_Woocommerce;
use WC_Helper_Product;
use WP_REST_Request;
use WP_Test_REST_TestCase;

/**
 * Tests the feed issues REST API endpoint.
 *
 * @version x.x.x
 */
class FeedIssuesTest extends WP_Test_REST_TestCase {

	public function tearDown(): void {
		parent::tearDown();

		remove_all_filters( 'pre_http_request' );
	}

	/**
	 * Tests if the feed issues route is registered.
	 *
	 * @return void
	 */
	public function test_feed_issues_route_registered() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/pinterest/v1/feed_issues', $routes );
	}

	/**
	 * Tests if the feed issues endpoint rejects access.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_rejects_access() {
		// 1. No authentication.
		$request  = new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );

		// 2. No authorisation.
		$user = $this->factory->user->create( array( 'role' => 'guest' ) );
		wp_set_current_user( $user );

		$request  = new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * Tests if the feed issues endpoint returns feed issues.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_returns_feed_issues() {
		$user              = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$product1          = WC_Helper_Product::create_simple_product();
		$product2          = WC_Helper_Product::create_simple_product();
		$mock_account_data = array (
			'verified_user_websites'  => array ( 'mysite.test' ),
			'is_any_website_verified' => true,
		);
		$mock_feed_id      = uniqid();

		Pinterest_For_Woocommerce::set_default_settings();
		Pinterest_For_WooCommerce::save_setting( 'tracking_advertiser', 'ai-123456789' );
		Pinterest_For_WooCommerce::save_setting( 'account_data', $mock_account_data );
		Pinterest_For_Woocommerce::save_data( 'feed_registered', $mock_feed_id  );

		add_filter(
			'home_url',
			function () {
				return 'https://mysite.test/';
			}
		);

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $mock_feed_id, $product1, $product2 ) {
				if ( str_contains( $url, "catalogs/feeds/{$mock_feed_id}/processing_results" ) ) {
					$response = array(
						'headers' => array(
							'content-type' => 'application/json',
						),
						'body' => json_encode(
							array(
								'items' => array(
									array(
										'id' => '1234567890123456789',
									)
								),
							)
						),
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies' => array(),
						'filename' => '',
					);
				}
				if ( str_contains( $url, "catalogs/processing_results/1234567890123456789/item_issues" ) ){
					$response = array(
						'headers' => array(
							'content-type' => 'application/json',
						),
						'body' => json_encode(
							array(
								'items' => array (
									0 =>
										array (
											'warnings' =>
												array (
													'OPTIONAL_CONDITION_MISSING' =>
														array (
															'attribute_name' => 'CONDITION',
															'provided_value' => '',
														),
													'OPTIONAL_PRODUCT_CATEGORY_MISSING' =>
														array (
															'attribute_name' => 'GOOGLE_PRODUCT_CATEGORY',
															'provided_value' => '',
														),
												),
											'item_number' => 0,
											'item_id' => $product1->get_id(),
											'errors' =>
												array (
													'IMAGE_LINK_MISSING' =>
														array (
															'attribute_name' => 'IMAGE_LINK',
															'provided_value' => '',
														),
												),
										),
									1 =>
										array (
											'warnings' =>
												array (
													'OPTIONAL_CONDITION_MISSING' =>
														array (
															'attribute_name' => 'CONDITION',
															'provided_value' => '',
														),
													'OPTIONAL_PRODUCT_CATEGORY_MISSING' =>
														array (
															'attribute_name' => 'GOOGLE_PRODUCT_CATEGORY',
															'provided_value' => '',
														),
												),
											'item_number' => 1,
											'item_id' => $product2->get_id(),
											'errors' =>
												array (
													'IMAGE_LINK_MISSING' =>
														array (
															'attribute_name' => 'IMAGE_LINK',
															'provided_value' => '',
														),
												),
										)
								)
							)
						),
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies' => array(),
						'filename' => '',
					);
				}
				return $response;
			},
			10,
			3
		);

		$request  = new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' );
		$request->set_query_params( array(
			'paged' => 1,
			'per_page' => 4
		) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_data = $response->get_data();
		$this->assertEquals( $response_data['total_rows'], 6 );
		$this->assertCount( 4, $response_data['lines'] );

		$request  = new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' );
		$request->set_query_params( array(
			'paged' => 2,
			'per_page' => 4
		) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_data = $response->get_data();
		$this->assertEquals( $response_data['total_rows'], 6 );
		$this->assertCount( 2, $response_data['lines'] );
	}

	/**
	 * Pinterest ends an ingestion early, without item issues, when the feed has not changed.
	 * The endpoint then returns the item issues of the last result that processed the feed items.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_skips_results_completed_early() {
		$product      = WC_Helper_Product::create_simple_product();
		$mock_feed_id = $this->set_up_connected_feed();
		$requested    = array();

		$this->mock_processing_results(
			$mock_feed_id,
			array(
				$this->processing_result( 'early-2', 'COMPLETED_EARLY' ),
				$this->processing_result( 'early-1', 'COMPLETED_EARLY' ),
				$this->processing_result( 'full', 'COMPLETED' ),
			),
			array(
				'full' => array(
					array(
						'item_number' => 0,
						'item_id'     => $product->get_id(),
						'errors'      => array(
							'IMAGE_LINK_MISSING' => array(
								'attribute_name' => 'IMAGE_LINK',
								'provided_value' => '',
							),
						),
						'warnings'    => array(),
					),
				),
			),
			$requested
		);

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' ) );

		$this->assertEquals( 200, $response->get_status() );
		$response_data = $response->get_data();
		$this->assertSame( 1, $response_data['total_rows'] );
		$this->assertSame( 'error', $response_data['lines'][0]['status'] );
		$this->assertSame( $product->get_name(), $response_data['lines'][0]['product_name'] );
		$this->assertSame( array( 'full' ), $requested );
	}

	/**
	 * Without a result that processed the feed items, the endpoint reads the newest result.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_falls_back_to_newest_result() {
		$mock_feed_id = $this->set_up_connected_feed();
		$requested    = array();

		$this->mock_processing_results(
			$mock_feed_id,
			array(
				$this->processing_result( 'early-2', 'COMPLETED_EARLY' ),
				$this->processing_result( 'early-1', 'COMPLETED_EARLY' ),
			),
			array(),
			$requested
		);

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['total_rows'] );
		$this->assertSame( array( 'early-2' ), $requested );
	}

	/**
	 * Without any processing result, the endpoint returns no lines and requests no item issues.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_without_processing_results() {
		$mock_feed_id = $this->set_up_connected_feed();
		$requested    = array();

		$this->mock_processing_results( $mock_feed_id, array(), array(), $requested );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( array( 'lines' => array() ), $response->get_data() );
		$this->assertSame( array(), $requested );
	}

	/**
	 * The setup and overview requests can both succeed without a response body.
	 *
	 * @return void
	 */
	public function test_feed_state_endpoint_with_empty_processing_responses() {
		$feed_id    = $this->set_up_connected_feed();
		$page_sizes = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $feed_id, &$page_sizes ) {
				if ( ! str_contains( $url, "catalogs/feeds/{$feed_id}/processing_results" ) ) {
					return $response;
				}

				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$page_sizes[] = (int) $query['page_size'];
				return array_merge( $this->json_response( array() ), array( 'body' => '' ) );
			},
			10,
			3
		);

		// The REST server can retain its routes after WordPress restores the test's hooks.
		$server     = rest_get_server();
		$route      = '/pinterest/v1/feed_state';
		$controller = $server->get_routes()[ $route ][0]['callback'][0];
		$hook       = 'pinterest_for_woocommerce_feed_state';
		$added      = array();
		foreach ( array( 'add_feed_status', 'add_recent_feed_processing_status' ) as $method ) {
			$callback = array( $controller, $method );
			if ( false === has_filter( $hook, $callback ) ) {
				add_filter( $hook, $callback );
				$added[] = $callback;
			}
		}

		try {
			$response = $server->dispatch( new WP_REST_Request( 'GET', $route ) );
		} finally {
			foreach ( $added as $callback ) {
				remove_filter( $hook, $callback );
			}
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 1, 25 ), $page_sizes );
		$this->assertSame( 0, $response->get_data()['overview']['total'] );
	}

	/**
	 * An empty issue response for a previous full update produces an empty table.
	 *
	 * @return void
	 */
	public function test_feed_issues_endpoint_with_empty_item_response() {
		$feed_id   = $this->set_up_connected_feed();
		$requested = array();
		$this->mock_processing_results(
			$feed_id,
			array(
				$this->processing_result( 'early', 'COMPLETED_EARLY' ),
				$this->processing_result( 'full', 'COMPLETED' ),
			),
			array(),
			$requested
		);
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( str_contains( $url, 'catalogs/processing_results/full/item_issues' ) ) {
					$response['body'] = '';
				}
				return $response;
			},
			11,
			3
		);

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/pinterest/v1/feed_issues' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'full' ), $requested );
		$this->assertSame(
			array(
				'lines'      => array(),
				'total_rows' => 0,
			),
			$response->get_data()
		);
	}

	/**
	 * Logs in an administrator and stores a connected account with a registered feed.
	 *
	 * @return string The registered feed ID.
	 */
	private function set_up_connected_feed(): string {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$mock_feed_id = uniqid();

		Pinterest_For_Woocommerce::set_default_settings();
		Pinterest_For_WooCommerce::save_setting( 'tracking_advertiser', 'ai-123456789' );
		Pinterest_For_WooCommerce::save_setting(
			'account_data',
			array(
				'verified_user_websites'  => array( 'mysite.test' ),
				'is_any_website_verified' => true,
			)
		);
		Pinterest_For_Woocommerce::save_data( 'feed_registered', $mock_feed_id );

		add_filter(
			'home_url',
			function () {
				return 'https://mysite.test/';
			}
		);

		return $mock_feed_id;
	}

	/**
	 * Mocks the processing results of a feed and the item issues of each result.
	 *
	 * @param string $feed_id            Feed ID.
	 * @param array  $processing_results Processing results, newest first.
	 * @param array  $item_issues        Item issues keyed by processing result ID.
	 * @param array  $requested          Receives the IDs of the processing results whose item issues were requested.
	 * @return void
	 */
	private function mock_processing_results( string $feed_id, array $processing_results, array $item_issues, array &$requested ): void {
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $feed_id, $processing_results, $item_issues, &$requested ) {
				if ( str_contains( $url, "catalogs/feeds/{$feed_id}/processing_results" ) ) {
					// Return no more results than the request asks for.
					parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
					$page_size = (int) ( $query['page_size'] ?? 25 );
					return $this->json_response( array( 'items' => array_slice( $processing_results, 0, $page_size ) ) );
				}
				if ( preg_match( '#catalogs/processing_results/([^/]+)/item_issues#', $url, $matches ) ) {
					$requested[] = $matches[1];
					return $this->json_response( array( 'items' => $item_issues[ $matches[1] ] ?? array() ) );
				}
				return $response;
			},
			10,
			3
		);
	}

	/**
	 * Builds a processing result.
	 *
	 * @param string $id     Processing result ID.
	 * @param string $status Processing status.
	 * @return array
	 */
	private function processing_result( string $id, string $status ): array {
		return array(
			'id'     => $id,
			'status' => $status,
		);
	}

	/**
	 * Builds a successful JSON HTTP response.
	 *
	 * @param array $body Response body.
	 * @return array
	 */
	private function json_response( array $body ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => '',
		);
	}
}
