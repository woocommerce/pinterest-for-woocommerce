<?php
/**
 * Pinterest for WooCommerce Feeds related helper methods
 *
 * @package     Pinterest_For_WooCommerce/Classes/
 * @version     1.0.0
 */

namespace Automattic\WooCommerce\Pinterest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Pinterest\API\APIV5;
use Automattic\WooCommerce\Pinterest\Exception\FeedNotFoundException;
use Automattic\WooCommerce\Pinterest\Exception\PinterestApiLocaleException;
use Automattic\WooCommerce\Pinterest\Notes\FeedDeletionFailure;
use Exception;
use Pinterest_For_Woocommerce;
use Throwable;

/**
 * Class handling fetch methods for feed profiles.
 *
 * @class   Feeds
 * @version x.x.x
 */
class Feeds {

	/**
	 * Feed ACTIVE status which mirrors the Pinterest API feed status.
	 */
	const FEED_STATUS_ACTIVE = 'ACTIVE';

	/**
	 * Feed INACTIVE status which mirrors the Pinterest API feed status.
	 */
	const FEED_STATUS_INACTIVE = 'INACTIVE';

	/**
	 * Feed DELETED status which mirrors the Pinterest API feed status.
	 */
	const FEED_STATUS_DELETED = 'DELETED';

	/**
	 * Feed DOES_NOT_EXIST status which is a custom status.
	 * Represents a feed that was never created.
	 * In case fetching the feed returns no results.
	 */
	const FEED_STATUS_DOES_NOT_EXIST = 'DOES_NOT_EXIST';

	/**
	 * Feed COMPLETED status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_COMPLETED = 'COMPLETED';

	/**
	 * Feed COMPLETED_EARLY status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_COMPLETED_EARLY = 'COMPLETED_EARLY';

	/**
	 * Number of recent processing results to look through for the last one Pinterest processed.
	 *
	 * Pinterest ingests a feed about once a day, so this covers a few weeks of updates
	 * skipped because the feed did not change.
	 *
	 * @since x.x.x
	 */
	const PROCESSING_RESULTS_HISTORY_SIZE = 25;

	/**
	 * Feed DISAPPROVED status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_DISAPPROVED = 'DISAPPROVED';

	/**
	 * Feed STATUS_FAILED status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_FAILED = 'FAILED';

	/**
	 * Feed PROCESSING status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_PROCESSING = 'PROCESSING';

	/**
	 * Feed QUEUED_FOR_PROCESSING status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_QUEUED_FOR_PROCESSING = 'QUEUED_FOR_PROCESSING';

	/**
	 * Feed UNDER_APPEAL status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_UNDER_APPEAL = 'UNDER_APPEAL';

	/**
	 * Feed UNDER_REVIEW status which mirrors the Pinterest API feed processing result status.
	 */
	const FEED_PROCESSING_STATUS_UNDER_REVIEW = 'UNDER_REVIEW';

	/**
	 * Create a new feed for the given ad account.
	 *
	 * @since 1.4.0
	 *
	 * @return string The Feed ID or an empty string if failed.
	 * @throws PinterestApiException Pinterest API Exception if there is an error creating the feed.
	 */
	public static function create_feed(): string {
		$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
		$configs       = LocalFeedConfigs::get_instance()->get_configurations();
		$config        = reset( $configs );

		$name             = (string) parse_url( esc_url( get_site_url() ), PHP_URL_HOST );
		$default_country  = Pinterest_For_Woocommerce()::get_base_country();
		$default_currency = get_woocommerce_currency();
		try {
			$default_locale = LocaleMapper::get_locale_for_api();
		} catch ( PinterestApiLocaleException $e ) {
			$default_locale = LocaleMapper::PINTEREST_DEFAULT_LOCALE;
		}

		/**
		 * Filters the default feed name: pinterest_for_woocommerce_unique_feed_name.
		 * This vale appears in the Catalogues - Data sources page at Pinterest.
		 *
		 * @since 1.4.0
		 *
		 * @param string $feed_name The default feed name.
		 */
		$feed_name = apply_filters(
			'pinterest_for_woocommerce_unique_feed_name',
			sprintf(
				// translators: %1$s is a country ISO 2 code, %2$s is a currency ISO 3 code.
				esc_html__( 'Created by Pinterest for WooCommerce at %1$s %2$s|%3$s|%4$s', 'pinterest-for-woocommerce' ),
				esc_html( $name ),
				esc_html( $default_country ),
				esc_html( $default_locale ),
				esc_html( $default_currency )
			)
		);

		$data = array(
			'name'                 => $feed_name,
			'format'               => 'XML',
			'location'             => $config['feed_url'],
			'catalog_type'         => 'RETAIL',
			'default_currency'     => $default_currency,
			'default_locale'       => $default_locale,
			'default_country'      => $default_country,
			'default_availability' => 'IN_STOCK',
		);

		// Ignore every legacy error key: earlier zero-delay failures could leave multiple permanent entries.
		$cache_key    = PINTEREST_FOR_WOOCOMMERCE_PREFIX . '_create_feed_error_v2_'
			. md5( wp_json_encode( $data ) . (string) $ad_account_id );
		$cached_error = get_transient( $cache_key );
		$stored_delay = Pinterest_For_Woocommerce()::get_data( 'create_feed_delay' );

		if ( false !== $cached_error ) {
			// Faking Pinterest API response to 425 Too early.
			throw new PinterestApiException(
				sprintf(
					/* translators: Pinterest API error code and message. 1: Cached error string. */
					esc_html__(
						'Previous request for the same action failed due to: %1$s. Delaying the next call to prevent repeating errors.',
						'pinterest-for-woocommerce'
					),
					esc_html( $cached_error )
				),
				425
			);
		}

		// Add preferred_processing_schedule to the data after generating cache key because time() is used.
		$data['preferred_processing_schedule'] = array(
			'time'     => gmdate( 'H:i', time() + 5 * MINUTE_IN_SECONDS ),
			'timezone' => 'Etc/UTC',
		);

		try {
			$feed = APIV5::create_feed( $data, $ad_account_id );
		} catch ( PinterestApiException $e ) {
			$delay   = is_numeric( $stored_delay ) && (int) $stored_delay > 0
				? (int) $stored_delay
				: MINUTE_IN_SECONDS;
			$message = sprintf( '%1$s - %2$s', esc_html( (string) $e->get_pinterest_code() ), esc_html( $e->getMessage() ) );
			set_transient( $cache_key, $message, $delay );
			// Double the delay.
			Pinterest_For_Woocommerce()::save_data(
				'create_feed_delay',
				min( $delay * 2, 6 * HOUR_IN_SECONDS )
			);
			throw $e;
		}

		static::invalidate_feeds_cache();
		FeedOwnership::record( (string) ( $feed['id'] ?? '' ), (string) $ad_account_id );

		$feed_id = static::match_local_feed_configuration_to_registered_feeds( array( $feed ) );

		// Clean the cached delay.
		Pinterest_For_Woocommerce()::save_data( 'create_feed_delay', false );

		return $feed_id;
	}

	/**
	 * Update a feed for the given ad account.
	 *
	 * @since 1.4.0
	 *
	 * @param string $feed_id The ID of the feed.
	 * @param array  $data    The data to update the feed with.
	 *
	 * @return array
	 * @throws Throwable PHP Exception if there is an error updating the feed.
	 */
	public static function update_feed( string $feed_id, array $data ) {
		$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
		$data          = array_merge(
			$data,
			array(
				'status'                        => 'ACTIVE',
				'preferred_processing_schedule' => array(
					'time'     => gmdate( 'H:i', time() + 5 * MINUTE_IN_SECONDS ),
					'timezone' => 'Etc/UTC',
				),
				'catalog_type'                  => 'RETAIL',
			)
		);

		try {
			return APIV5::update_feed( $feed_id, $data, $ad_account_id );
		} catch ( Throwable $th ) {
			Logger::log( $th->getMessage(), 'error' );
			throw $th;
		}
	}

	/**
	 * Reschedule Pinterest's next feed fetch to roughly five minutes from now.
	 *
	 * Issuing an "empty" feed update is the idiom Pinterest expects to reset the
	 * preferred processing schedule; this wrapper makes that intent explicit.
	 *
	 * @since 1.4.27
	 *
	 * @param string $feed_id The ID of the feed.
	 *
	 * @return array
	 * @throws Throwable PHP Exception if there is an error updating the feed.
	 */
	public static function reschedule_feed_fetch( string $feed_id ) {
		return static::update_feed( $feed_id, array() );
	}

	/**
	 * Get a specific merchant feed using the given arguments.
	 *
	 * @param string $feed_id     The ID of the feed.
	 *
	 * @return array The feed profile object.
	 *
	 * @throws PinterestApiException Pinterest API Exception.
	 */
	public static function get_feed( $feed_id ) {
		try {
			$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
			$feeds         = APIV5::get_feeds( $ad_account_id );
			foreach ( $feeds['items'] as $feed ) {
				// Get the feed with the requested id if exists.
				if ( $feed_id === $feed['id'] ) {
					return $feed;
				}
			}
			// No feed found.
			return array();
		} catch ( PinterestApiException $e ) {
			Logger::log( $e->getMessage(), 'error' );
			throw $e;
		}
	}

	/**
	 * Get merchant's feeds.
	 *
	 * @return array The feed profile objects.
	 */
	public static function get_feeds(): array {
		try {
			$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
			$feeds         = APIV5::get_feeds( $ad_account_id );
			return $feeds['items'] ?? array();
		} catch ( PinterestApiException $e ) {
			Logger::log( $e->getMessage(), 'error' );
			return array();
		}
	}

	/**
	 * Get every feed of the ad account, following the API pagination.
	 *
	 * Unlike get_feeds(), this reads all pages and lets API errors reach the caller.
	 *
	 * @since 1.6.0
	 *
	 * @return array The feed profile objects of every page.
	 *
	 * @throws PinterestApiException Pinterest API Exception, or when Pinterest repeats a page cursor
	 *                               and the list cannot be completed.
	 */
	public static function get_all_feeds(): array {
		$ad_account_id = (string) Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
		$feeds         = array();
		$bookmark      = '';
		$seen          = array();

		do {
			$seen[ $bookmark ] = true;
			$page              = APIV5::get_feeds( $ad_account_id, $bookmark );
			$feeds             = array_merge( $feeds, $page['items'] ?? array() );
			$bookmark          = (string) ( $page['bookmark'] ?? '' );

			// A cursor already served would loop forever; a partial list must not pass as complete.
			if ( '' !== $bookmark && isset( $seen[ $bookmark ] ) ) {
				throw new PinterestApiException(
					esc_html__( 'Pinterest repeated a feed page cursor, so the feed list is incomplete.', 'pinterest-for-woocommerce' ),
					0
				);
			}
		} while ( '' !== $bookmark );

		return $feeds;
	}

	/**
	 * Invalidate the merchant feeds cache.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True if the cache was invalidated, false otherwise.
	 */
	public static function invalidate_feeds_cache() {
		$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
		return APIV5::invalidate_feeds_cache( $ad_account_id );
	}

	/**
	 * Verify if the local feed is already registered to the merchant.
	 * Return its ID if it is.
	 *
	 * @since 1.6.0 Reads every feed page when no list is given, and lets API errors through
	 *              instead of treating them as "no feeds", which would create a duplicate feed.
	 *
	 * @param array $feeds The list of feeds to check against. If not set, every page is fetched from the API.
	 * @return string Returns the ID of the feed if properly registered or an empty string otherwise.
	 *
	 * @throws PinterestApiException When the feed list cannot be fetched completely.
	 */
	public static function match_local_feed_configuration_to_registered_feeds( array $feeds = array() ): string {
		if ( empty( $feeds ) ) {
			$feeds = static::get_all_feeds();
		}

		$configs = LocalFeedConfigs::get_instance()->get_configurations();
		$config  = reset( $configs );

		foreach ( $feeds as $feed ) {
			/**
			 * Match feeds created by Pinterest for WooCommerce extension in both API v3 and v5 versions.
			 *
			 * V3 API created feeds have no name, it is set to null instead.
			 * V5 API created feeds have a name that starts with 'Created by Pinterest for WooCommerce'.
			 *
			 * When trying to match remote feed to a local configuration, we need to check both cases
			 * not to create a new feed if the feed was created by the extension in the past.
			 */
			$does_match = self::does_feed_match( $feed )
				&& self::normalize_feed_location_url( $feed['location'] ?? '' ) === $config['feed_url'];
			if ( $does_match ) {
				return $feed['id'];
			}
		}

		return '';
	}

	/**
	 * Tests if the feed is a match.
	 *
	 * @param array $feed A feed information array from Pinterest API response.
	 *
	 * @since 1.4.10
	 * @return bool
	 */
	private static function does_feed_match( array $feed ): bool {
		// Pinterest keeps listing deleted feeds for a while; never register to one of those.
		if ( self::FEED_STATUS_DELETED === ( $feed['status'] ?? '' ) ) {
			return false;
		}

		$local_country = Pinterest_For_Woocommerce::get_base_country();
		try {
			$local_locale = LocaleMapper::get_locale_for_api();
		} catch ( PinterestApiLocaleException $e ) {
			$local_locale = LocaleMapper::PINTEREST_DEFAULT_LOCALE;
		}

		$does_match = ( $feed['default_country'] ?? '' ) === $local_country;
		if ( ! $does_match ) {
			return false;
		}

		$does_match = ( $feed['default_locale'] ?? '' ) === $local_locale;
		if ( ! $does_match ) {
			return false;
		}

		return self::is_plugin_generated_feed_location( $feed['location'] ?? '' );
	}

	/**
	 * Tests if a feed location points to a feed file generated by this plugin.
	 *
	 * Feed files are always written to the uploads directory, prefixed with the plugin slug,
	 * by LocalFeedConfigs. Any other location belongs to a data source the merchant configured
	 * manually and must not be touched, even when it is hosted on the store's own domain.
	 *
	 * Known limitation: this is a naming heuristic. A file a merchant uploads under the same
	 * prefix (for example `pinterest-for-woocommerce-manual.csv`) is treated as plugin generated,
	 * and a plugin feed created under a previous domain or uploads URL is not. FeedOwnership keeps
	 * the IDs of the feeds the plugin created or registered to and is the reliable record for
	 * those cases; this check remains the fallback for feeds that predate it.
	 *
	 * @since 1.4.29
	 *
	 * @param string $location The feed location URL as stored by Pinterest.
	 * @return bool
	 */
	public static function is_plugin_generated_feed_location( string $location ): bool {
		if ( '' === $location ) {
			return false;
		}

		$upload_base_url = self::normalize_feed_location_url( wp_get_upload_dir()['baseurl'] );
		$feed_location   = trailingslashit( $upload_base_url ) . PINTEREST_FOR_WOOCOMMERCE_LOG_PREFIX . '-';

		return 0 === strpos( self::normalize_feed_location_url( $location ), $feed_location );
	}

	/**
	 * Normalize a feed location URL to HTTPS before comparing local and remote values.
	 *
	 * Some sites may be misconfigured and return an HTTP scheme for the feed location URL while
	 * Pinterest stores the URL as HTTPS (or vice versa). Forcing both sides to HTTPS prevents
	 * scheme mismatches from breaking feed matching.
	 *
	 * @param string $url The feed location URL.
	 * @return string
	 */
	private static function normalize_feed_location_url( string $url ): string {
		return set_url_scheme( $url, 'https' );
	}

	/**
	 * Compare remote feeds to local configuration to find a matching feed.
	 *
	 * @since 1.4.10
	 * @return string - Remote feed ID that matches.
	 * @throws FeedNotFoundException When there is no matching feed at Pinterest.
	 */
	public static function maybe_remote_feed(): string {
		$feeds = self::get_feeds();
		foreach ( $feeds as $feed ) {
			if ( self::does_feed_match( $feed ) ) {
				$last_dash_position = strrpos( $feed['location'], '-' ) + 1;
				$last_dot_position  = strrpos( $feed['location'], '.' );
				$length_of_the_id   = $last_dot_position - $last_dash_position;
				return substr( $feed['location'], $last_dash_position, $length_of_the_id );
			}
		}
		throw new FeedNotFoundException();
	}

	/**
	 * Check if the registered feed is enabled.
	 *
	 * @param string $feed_id The ID of the feed.
	 * @return bool True if the feed is active, false otherwise.
	 *
	 * @throws PinterestApiException Pinterest API Exception.
	 * @since 1.2.13
	 * @deprecated 1.5.4 Use get_feed() and check the returned feed's status.
	 */
	public static function is_local_feed_enabled( string $feed_id ): bool {
		wc_deprecated_function( __METHOD__, '1.5.4' );

		if ( empty( $feed_id ) ) {
			return false;
		}

		$feed = static::get_feed( $feed_id );
		return 'ACTIVE' === ( $feed['status'] ?? '' );
	}

	/**
	 * Delete the feed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $feed_id The ID of the feed.
	 *
	 * @return bool
	 */
	public static function delete_feed( string $feed_id ) {
		try {
			$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
			APIV5::delete_feed( $feed_id, $ad_account_id );
			FeedOwnership::forget( $feed_id, (string) $ad_account_id );
			return true;
		} catch ( PinterestApiException $e ) {
			Logger::log( $e->getMessage(), 'error' );
			if ( in_array(
				(int) $e->get_pinterest_code(),
				array(
					PinterestApiException::MERCHANT_DISAPPROVED,
					PinterestApiException::MERCHANT_UNDER_REVIEW,
					PinterestApiException::CATALOGS_FEED_HAS_ACTIVE_PROMOTIONS,
				)
			) ) {
				// Show Admin Notice.
				FeedDeletionFailure::possibly_add_note( $e->get_pinterest_code() );
			}
			return false;
		}
	}

	/**
	 * Get the latest report of the active feed related to the last attempt to process and ingest our feed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $feed_id Pinterest feed ID.
	 *
	 * @return array The feed ingestion and processing report or empty array.
	 */
	public static function get_feed_recent_processing_results( $feed_id ): array {
		try {
			$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
			$feed_report   = APIV5::get_feed_processing_results( $feed_id, $ad_account_id );
		} catch ( PinterestApiException $e ) {
			return array();
		}

		return $feed_report['items'][0] ?? array();
	}

	/**
	 * Get the recent processing results of the feed, newest first.
	 *
	 * @since x.x.x
	 *
	 * @param string $feed_id Pinterest feed ID.
	 *
	 * @return array<int, array<string, mixed>> Up to PROCESSING_RESULTS_HISTORY_SIZE processing results,
	 *                                          or an empty array if the request fails.
	 */
	public static function get_feed_processing_results_history( $feed_id ): array {
		try {
			$ad_account_id = Pinterest_For_WooCommerce()::get_setting( 'tracking_advertiser' );
			$feed_report   = APIV5::get_feed_processing_results_history(
				$feed_id,
				$ad_account_id,
				self::PROCESSING_RESULTS_HISTORY_SIZE
			);
		} catch ( PinterestApiException $e ) {
			return array();
		}

		$items = $feed_report['items'] ?? array();
		if ( ! is_array( $items ) ) {
			return array();
		}

		return array_values( array_filter( $items, 'is_array' ) );
	}

	/**
	 * Get the processing result that describes the current feed items.
	 *
	 * When the feed file has not changed since its last successful update, Pinterest skips the update:
	 * it ends the ingestion early (COMPLETED_EARLY, or a FETCH_SAME_SIGNATURE warning) without validating
	 * any item, so that result has no item issues. The feed is then the one of the last successful update.
	 *
	 * @since x.x.x
	 *
	 * @param array<mixed> $processing_results Processing results, newest first. Entries that are not arrays are ignored.
	 *
	 * @return array<string, mixed> The newest result when Pinterest did not skip it. Otherwise the newest COMPLETED result,
	 *                              else the newest result not skipped, else the newest result. An empty array without results.
	 */
	public static function get_last_processed_result( array $processing_results ): array {
		$processing_results = array_values( array_filter( $processing_results, 'is_array' ) );
		if ( empty( $processing_results ) ) {
			return array();
		}

		if ( ! self::is_unchanged_feed_result( $processing_results[0] ) ) {
			return $processing_results[0];
		}

		foreach ( $processing_results as $processing_result ) {
			if (
				self::FEED_PROCESSING_STATUS_COMPLETED === ( $processing_result['status'] ?? '' ) &&
				! self::is_unchanged_feed_result( $processing_result )
			) {
				return $processing_result;
			}
		}

		foreach ( $processing_results as $processing_result ) {
			if ( ! self::is_unchanged_feed_result( $processing_result ) ) {
				return $processing_result;
			}
		}

		return $processing_results[0];
	}

	/**
	 * Whether Pinterest skipped the given processing result because the feed had not changed.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $processing_result A processing result.
	 *
	 * @return bool
	 */
	public static function is_unchanged_feed_result( array $processing_result ): bool {
		if ( self::FEED_PROCESSING_STATUS_COMPLETED_EARLY === ( $processing_result['status'] ?? '' ) ) {
			return true;
		}

		foreach ( array( 'validation_details', 'ingestion_details' ) as $details ) {
			$warnings = $processing_result[ $details ]['warnings'] ?? array();
			if ( is_array( $warnings ) && (int) ( $warnings['FETCH_SAME_SIGNATURE'] ?? 0 ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the feed report items issues.
	 *
	 * @since 1.4.0
	 *
	 * @param string $feed_processing_result_id The feed processing result ID.
	 * @param int    $per_page                  The number of items to return per page. Default 25.
	 *
	 * @return array
	 */
	public static function get_feed_processing_result_items_issues( $feed_processing_result_id, $per_page = 25 ): array {
		try {
			$feed_report = APIV5::get_feed_processing_result_items_issues( $feed_processing_result_id, $per_page );
		} catch ( PinterestApiException $e ) {
			return array();
		}

		return $feed_report['items'] ?? array();
	}
}
