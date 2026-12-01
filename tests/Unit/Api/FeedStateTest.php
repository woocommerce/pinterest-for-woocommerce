<?php

namespace Automattic\WooCommerce\Pinterest\Tests\Unit\Api;

use Automattic\WooCommerce\Pinterest\API\FeedState;
use ReflectionMethod;
use ReflectionClass;
use Pinterest_For_Woocommerce;
use WP_UnitTestCase;

/**
 * Feed diagnostics preserve text without interpreting status markup.
 *
 * @version x.x.x
 */
class FeedStateTest extends WP_UnitTestCase {

	/**
	 * @dataProvider processing_statuses
	 * @param string $status Remote status.
	 * @param string $expected Expected diagnostic fragment.
	 */
	public function test_processing_status_diagnostics( $status, $expected ) {
		$method = new ReflectionMethod( FeedState::class, 'map_status_into_extra_info' );
		$method->setAccessible( true );
		$info = $method->invoke(
			null,
			array(
				'status'             => $status,
				'created_at'         => gmdate( 'Y-m-d\TH:i:s', time() - HOUR_IN_SECONDS ),
				'product_counts'     => array( 'original' => 3 ),
				'validation_details' => array( 'errors' => array() ),
				'ingestion_details'  => array( 'errors' => array() ),
			)
		);
		if ( '' === $expected ) {
			$this->assertSame( '', $info );
		} else {
			$this->assertStringContainsString( $expected, $info );
		}
		$this->assertStringNotContainsString( '<', $info );
	}

	/**
	 * A completed result without product counts reports zero products.
	 */
	public function test_processing_status_diagnostics_without_product_counts_reports_zero_products() {
		$method = new ReflectionMethod( FeedState::class, 'map_status_into_extra_info' );
		$method->setAccessible( true );
		$info = $method->invoke(
			null,
			array(
				'status'     => 'COMPLETED',
				'created_at' => gmdate( 'Y-m-d\TH:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$this->assertStringContainsString( 'containing 0 products', $info );
	}

	/**
	 * A processing date with a timezone suffix, as Pinterest documents it, is shown as a time difference.
	 */
	public function test_processing_status_diagnostics_accepts_created_at_with_timezone_suffix() {
		$method = new ReflectionMethod( FeedState::class, 'map_status_into_extra_info' );
		$method->setAccessible( true );
		$info = $method->invoke(
			null,
			array(
				'status'         => 'COMPLETED',
				'created_at'     => gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS ),
				'product_counts' => array( 'original' => 3 ),
			)
		);
		$this->assertSame( '1 hour ago, containing 3 products', $info );
	}

	/**
	 * An unparsable processing date falls back to the current time instead of a fatal error.
	 */
	public function test_processing_status_diagnostics_with_unparsable_created_at_uses_current_time() {
		$method = new ReflectionMethod( FeedState::class, 'map_status_into_extra_info' );
		$method->setAccessible( true );
		$info = $method->invoke(
			null,
			array(
				'status'     => 'COMPLETED',
				'created_at' => 'not a date',
			)
		);
		$this->assertMatchesRegularExpression( '/^\d+ seconds? ago, containing 0 products$/', $info );
	}

	/**
	 * Sanitize every workflow producer while retaining safe formatting and links.
	 */
	public function test_workflow_html_uses_wordpress_allowlist() {
		$settings = Pinterest_For_Woocommerce::get_settings();
		Pinterest_For_Woocommerce::save_setting( 'account_data', array( 'verified_user_websites' => array( wp_parse_url( home_url(), PHP_URL_HOST ) ) ) );
		Pinterest_For_Woocommerce::save_setting( 'product_sync_enabled', true );
		$controller = ( new ReflectionClass( FeedState::class ) )->newInstanceWithoutConstructor();
		$hook       = 'pinterest_for_woocommerce_feed_state';
		$original   = isset( $GLOBALS['wp_filter'][ $hook ] ) ? clone $GLOBALS['wp_filter'][ $hook ] : null;
		if ( has_filter( $hook ) ) {
			remove_all_filters( $hook );
		}
		$rows    = array(
			array( 'extra_info' => '<strong>Summary</strong><br><em>Details</em> <code>NEW_STATE</code>' ),
			array( 'extra_info' => '<a href="https://example.test/feed.xml" target="_blank" rel="noopener">feed file</a>' ),
			array( 'extra_info' => '<neo-diagnostic>Plain diagnostic</neo-diagnostic>' ),
			array( 'label' => 'No extra information' ),
			array( 'extra_info' => array( '<em>Aggregate diagnostic</em>' ) ),
			array( 'extra_info' => 3 ),
		);
		$fixture = static function () use ( $rows ) {
			return array(
				'workflow' => $rows,
				'overview' => array( 'total' => 3 ),
			);
		};
		add_filter( $hook, $fixture );
		try {
			$result = $controller->get_feed_state();
			$this->assertSame( $rows[0], $result['workflow'][0] );
			$this->assertSame( $rows[1], $result['workflow'][1] );
			$this->assertSame( 'Plain diagnostic', $result['workflow'][2]['extra_info'] );
			$this->assertSame( $rows[3], $result['workflow'][3] );
			$this->assertSame( '', $result['workflow'][4]['extra_info'] );
			$this->assertSame( '3', $result['workflow'][5]['extra_info'] );
			$this->assertSame( array( 'total' => 3 ), $result['overview'] );
		} finally {
			remove_filter( $hook, $fixture );
			if ( null !== $original ) {
				$GLOBALS['wp_filter'][ $hook ] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore every caller-owned hook and its priority after the fixture.
			}
			Pinterest_For_Woocommerce::save_settings( $settings );
		}
	}

	/**
	 * Known states and inert unknown status text.
	 *
	 * @return array
	 */
	public function processing_statuses() {
		return array(
			'complete'      => array( 'COMPLETED', 'containing 3 products' ),
			'early'         => array( 'COMPLETED_EARLY', 'containing 3 products' ),
			'processing'    => array( 'PROCESSING', 'Overview numbers may be inaccurate' ),
			'failed'        => array( 'FAILED', 'ago' ),
			'queued'        => array( 'QUEUED_FOR_PROCESSING', '' ),
			'unknown text'  => array( 'NEW_STATE', 'NEW_STATE' ),
			'unknown label' => array( '<em>unrecognized</em> & pending', '&lt;em&gt;unrecognized&lt;/em&gt; &amp; pending' ),
		);
	}

	/**
	 * When Pinterest skipped its newest update because the feed had not changed, the overview counts
	 * come from the last completed update, not a failed one in between, and a notice explains why.
	 */
	public function test_recent_feed_processing_status_uses_last_processed_result_after_early_completion() {
		update_option( 'date_format', 'Y-m-d' );
		$this->mock_processing_results(
			array(
				$this->processing_result( 'COMPLETED_EARLY', '2026-11-24T02:00:00', 240, 231, array(), array( 'FETCH_SAME_SIGNATURE' => 1 ) ),
				$this->processing_result( 'COMPLETED_EARLY', '2026-11-23T02:00:00', 240, 231, array(), array( 'FETCH_SAME_SIGNATURE' => 1 ) ),
				$this->processing_result( 'FAILED', '2026-11-22T14:00:00', 0, 0, array( 'FETCH_ERROR' => 1 ), array() ),
				$this->processing_result( 'COMPLETED', '2026-11-22T02:00:00', 236, 231, array( 'IMAGE_LINK_MISSING' => 5 ), array( 'OPTIONAL_CONDITION_MISSING' => 7 ) ),
			)
		);

		$result = $this->get_feed_state_controller()->add_recent_feed_processing_status( array() );

		$this->assertSame(
			array(
				'total'      => 236,
				'not_synced' => 5,
				'warnings'   => 7,
				'errors'     => 5,
			),
			$result['overview']
		);
		$this->assertStringContainsString( 'skipped its catalog update on 2026-11-24', $result['overview_notice'] );
		$this->assertStringContainsString( 'from the last full update, on 2026-11-22.', $result['overview_notice'] );
		// The workflow row still reports the newest update.
		$this->assertSame( 'success', $result['workflow'][0]['status'] );
		$this->assertStringContainsString( 'containing 240 products', $result['workflow'][0]['extra_info'] );
	}

	/**
	 * Without a full update among the recent results, the overview counts come from the newest result
	 * and the notice says that product details are not available.
	 */
	public function test_recent_feed_processing_status_without_full_update_explains_missing_details() {
		update_option( 'date_format', 'Y-m-d' );
		$this->mock_processing_results(
			array(
				$this->processing_result( 'COMPLETED_EARLY', '2026-11-24T02:00:00Z', 236, 231, array(), array( 'FETCH_SAME_SIGNATURE' => 1 ) ),
			)
		);

		$result = $this->get_feed_state_controller()->add_recent_feed_processing_status( array() );

		$this->assertSame(
			array(
				'total'      => 236,
				'not_synced' => 5,
				'warnings'   => 1,
				'errors'     => 0,
			),
			$result['overview']
		);
		$this->assertStringContainsString( 'skipped its catalog update on 2026-11-24', $result['overview_notice'] );
		$this->assertStringContainsString( 'Product details from the last full update are not available here.', $result['overview_notice'] );
		$this->assertStringNotContainsString( 'overview and issues below', $result['overview_notice'] );
	}

	/**
	 * A missing or unparsable processing date is left out of the notice rather than shown as today.
	 */
	public function test_recent_feed_processing_status_notice_without_processing_dates() {
		$skipped   = $this->processing_result( 'COMPLETED_EARLY', '', 236, 231, array(), array( 'FETCH_SAME_SIGNATURE' => 1 ) );
		$processed = $this->processing_result( 'COMPLETED', 'not a date', 236, 231, array(), array() );
		unset( $skipped['created_at'] );
		$this->mock_processing_results( array( $skipped, $processed ) );

		$result = $this->get_feed_state_controller()->add_recent_feed_processing_status( array() );

		$this->assertSame(
			'Pinterest skipped its latest catalog update because your product feed had not changed. The overview and issues below are from the last full update. Pinterest checks your products again when your feed changes.',
			$result['overview_notice']
		);
	}

	/**
	 * A newest result that processed the feed items needs no notice.
	 */
	public function test_recent_feed_processing_status_without_early_completion_has_no_notice() {
		$this->mock_processing_results(
			array(
				$this->processing_result( 'COMPLETED', '2026-11-24T02:00:00', 10, 9, array( 'IMAGE_LINK_MISSING' => 1 ), array() ),
				$this->processing_result( 'COMPLETED', '2026-11-23T02:00:00', 8, 8, array(), array() ),
			)
		);

		$result = $this->get_feed_state_controller()->add_recent_feed_processing_status( array() );

		$this->assertSame(
			array(
				'total'      => 10,
				'not_synced' => 1,
				'warnings'   => 0,
				'errors'     => 1,
			),
			$result['overview']
		);
		$this->assertArrayNotHasKey( 'overview_notice', $result );
	}

	/**
	 * Without any processing result, the overview is empty, the workflow reports an error and there is no notice.
	 */
	public function test_recent_feed_processing_status_without_processing_results() {
		$this->mock_processing_results( array() );

		$result = $this->get_feed_state_controller()->add_recent_feed_processing_status( array() );

		$this->assertSame(
			array(
				'total'      => 0,
				'not_synced' => 0,
				'warnings'   => 0,
				'errors'     => 0,
			),
			$result['overview']
		);
		$this->assertSame( 'error', $result['workflow'][0]['status'] );
		$this->assertArrayNotHasKey( 'overview_notice', $result );
	}

	/**
	 * Creates the feed state controller without registering its routes and hooks.
	 *
	 * @return FeedState
	 */
	private function get_feed_state_controller(): FeedState {
		return ( new ReflectionClass( FeedState::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Registers a feed and mocks its processing results.
	 *
	 * @param array $processing_results Processing results, newest first.
	 * @return void
	 */
	private function mock_processing_results( array $processing_results ): void {
		$feed_id = uniqid();
		Pinterest_For_Woocommerce::save_setting( 'tracking_advertiser', 'ai-123456789' );
		Pinterest_For_Woocommerce::save_data( 'feed_registered', $feed_id );

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $feed_id, $processing_results ) {
				if ( ! str_contains( $url, "catalogs/feeds/{$feed_id}/processing_results" ) ) {
					return $response;
				}
				// Return no more results than the request asks for.
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$page_size = (int) ( $query['page_size'] ?? 25 );
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode( array( 'items' => array_slice( $processing_results, 0, $page_size ) ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);
	}

	/**
	 * Builds a processing result.
	 *
	 * @param string $status     Processing status.
	 * @param string $created_at Creation time.
	 * @param int    $original   Number of products in the feed.
	 * @param int    $ingested   Number of products ingested.
	 * @param array  $errors     Validation error counts by code.
	 * @param array  $warnings   Validation warning counts by code.
	 * @return array
	 */
	private function processing_result( string $status, string $created_at, int $original, int $ingested, array $errors, array $warnings ): array {
		return array(
			'id'                 => uniqid(),
			'status'             => $status,
			'created_at'         => $created_at,
			'product_counts'     => array(
				'original' => $original,
				'ingested' => $ingested,
			),
			'ingestion_details'  => array(
				'errors'   => array(),
				'warnings' => array(),
			),
			'validation_details' => array(
				'errors'   => $errors,
				'warnings' => $warnings,
			),
		);
	}
}
