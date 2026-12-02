<?php
/**
 * Persistent, bounded background delivery for optional browsing conversions.
 *
 * @package Pinterest_For_WooCommerce
 */

namespace Automattic\WooCommerce\Pinterest\Tracking;

use Automattic\WooCommerce\Pinterest\Crypto;
use Automattic\WooCommerce\Pinterest\Logger;
use Throwable;

/**
 * Keeps visitor payloads encrypted and out of Action Scheduler arguments.
 *
 * @phpstan-type QueueEntry array{version:int,advertiser:string,event:string,created:int,attempts:int,next:int}
 * @version x.x.x
 */
class ConversionsQueue {

	const HOOK   = 'pinterest_for_woocommerce_deliver_browsing_conversions';
	const GROUP  = 'pinterest-for-woocommerce-conversions-queue';
	const PREFIX = 'pinterest_for_woocommerce_conversion_event_';
	const LIMIT  = 500;
	const BATCH  = 50;
	const TTL    = 86400;

	/**
	 * Register background delivery independently of frontend tracking.
	 *
	 * @return void
	 */
	public static function init_hooks() {
		add_action( self::HOOK, array( __CLASS__, 'deliver' ) );
	}

	/**
	 * Ensure one recurring worker exists after Action Scheduler has initialised.
	 *
	 * @return bool
	 */
	private static function ensure_schedule() {
		if ( ! did_action( 'init' ) || ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return false;
		}
		if ( as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return true;
		}
		return (bool) as_schedule_recurring_action( time() + 60, 60, self::HOOK, array(), self::GROUP, true );
	}

	/**
	 * Scope connection locks to the current site's tables.
	 *
	 * @param string $purpose Lock purpose.
	 * @return string
	 */
	private static function lock_name( $purpose ) {
		global $wpdb;
		return 'pinterest_capi_' . $purpose . '_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 24 );
	}

	/**
	 * Acquire a non-blocking connection lock.
	 *
	 * @param string $purpose Lock purpose.
	 * @return bool
	 */
	private static function lock( $purpose ) {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $purpose ) ) );
	}

	/**
	 * Release this connection's lock.
	 *
	 * @param string $purpose Lock purpose.
	 * @return void
	 */
	private static function unlock( $purpose ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $purpose ) ) );
	}

	/**
	 * Store a browsing payload without access tokens or personal scheduled-action arguments.
	 *
	 * @param mixed               $advertiser Destination account.
	 * @param array<string,mixed> $event Prepared event data.
	 * @return bool Whether the queue accepted the event.
	 */
	public static function enqueue( $advertiser, array $event ) {
		if ( ! is_string( $advertiser ) || '' === $advertiser || ! in_array( $event['event_name'] ?? '', array( 'view_category', 'search' ), true ) ) {
			return false;
		}
		$json = wp_json_encode( $event );
		if ( empty( $event['event_id'] ) || ! is_string( $event['event_id'] ) || ! is_string( $json ) || strlen( $json ) > 32768 || ! self::ensure_schedule() || ! self::lock( 'enqueue' ) ) {
			return false;
		}
		try {
			global $wpdb;
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) );
			if ( null === $count || (int) $count >= self::LIMIT ) {
				self::log( 'Queue unavailable or full; using original synchronous delivery.', 'warning' );
				return false;
			}
			$key = self::PREFIX . hash( 'sha256', (string) $advertiser . '|' . $event['event_id'] );
			if ( false !== get_option( $key, false ) ) {
				return true;
			}
			try {
				$encrypted = Crypto::encrypt( $json );
			} catch ( Throwable $error ) {
				self::log( 'Could not encrypt a queued browsing event; using synchronous delivery.', 'error' );
				return false;
			}
			$entry = array(
				'version'    => 1,
				'advertiser' => $advertiser,
				'event'      => $encrypted,
				'created'    => time(),
				'attempts'   => 0,
				'next'       => time(),
			);
			if ( ! add_option( $key, $entry, '', false ) ) {
				return false;
			}
			return true;
		} finally {
			self::unlock( 'enqueue' );
		}
	}

	/**
	 * Send at most 50 events per invocation, one worker at a time across PHP processes.
	 *
	 * @return void
	 */
	public static function deliver() {
		if ( ! self::lock( 'worker' ) ) {
			return;
		}
		try {
			global $wpdb;
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( self::PREFIX ) . '%', self::LIMIT ) );
			$batch = array();
			$ad    = null;
			foreach ( $names as $key ) {
				$entry = get_option( $key );
				if ( ! self::valid_entry( $entry ) || time() - $entry['created'] >= self::TTL ) {
					delete_option( $key );
					self::log( 'Expired queued event removed without confirmed delivery.', 'error' );
					continue;
				}
				if ( $entry['next'] > time() || count( $batch ) >= self::BATCH ) {
					continue;
				}
				if ( null === $ad ) {
					$ad = $entry['advertiser'];
				}
				if ( $entry['advertiser'] === $ad ) {
					$batch[ $key ] = $entry;
				}
			}
			if ( ! $batch ) {
				return;
			}
			try {
				$api        = '\Automattic\WooCommerce\Pinterest\API\APIV5';
				$enabled    = class_exists( '\Pinterest_For_Woocommerce' ) && \Pinterest_For_Woocommerce::get_setting( 'track_conversions' ) && \Pinterest_For_Woocommerce::get_setting( 'track_conversions_capi' );
				$current_ad = $enabled ? (string) \Pinterest_For_Woocommerce::get_setting( 'tracking_advertiser' ) : '';
				if ( ! $enabled || ! class_exists( $api ) || $current_ad !== $ad ) {
					foreach ( $batch as $key => $entry ) {
						self::retry( $key, $entry );
					}
					return;
				}
				// Reuse the official client, fresh credentials and original event IDs/times.
				$events = array();
				foreach ( $batch as $key => $entry ) {
					try {
						$decrypted = Crypto::decrypt( $entry['event'] );
						$event     = is_string( $decrypted ) ? json_decode( $decrypted, true ) : null;
					} catch ( Throwable $error ) {
						$event = null;
					}
					if ( ! is_array( $event ) || empty( $event['event_id'] ) ) {
						self::retry( $key, $entry );
						unset( $batch[ $key ] );
						continue;
					}
					$events[] = $event;
				}
				if ( ! $events ) {
					return;
				}
				$result    = $api::make_request( 'ad_accounts/' . $ad . '/events', 'POST', array( 'data' => $events ) );
				$statuses  = $result['events'] ?? array();
				$confirmed = 0;
				foreach ( array_keys( $batch ) as $i => $key ) {
					$status = $statuses[ $i ]['status'] ?? 'failed';
					if ( 'processed' === $status ) {
						delete_option( $key );
						++$confirmed;
					} else {
						self::retry( $key, $batch[ $key ] );
					}
				}
				self::log( 'Pinterest confirmed ' . $confirmed . ' queued browsing events.', 'info' );
			} catch ( \Throwable $error ) {
				// Do not log upstream exception text: it may contain user data or tokens.
				self::log( 'Pinterest background request failed; queued events retained for retry.', 'warning' );
				foreach ( $batch as $key => $entry ) {
					self::retry( $key, $entry );
				}
			}
		} finally {
			self::unlock( 'worker' );
		}
	}

	/**
	 * Validate versioned queue metadata before using persisted values.
	 *
	 * @param mixed $entry Persisted entry.
	 * @return bool
	 * @phpstan-assert-if-true QueueEntry $entry
	 */
	private static function valid_entry( $entry ) {
		return is_array( $entry ) && 1 === ( $entry['version'] ?? null )
			&& isset( $entry['advertiser'], $entry['event'], $entry['created'], $entry['attempts'], $entry['next'] )
			&& is_string( $entry['advertiser'] ) && is_string( $entry['event'] )
			&& is_int( $entry['created'] ) && is_int( $entry['attempts'] ) && is_int( $entry['next'] );
	}

	/**
	 * Retain unconfirmed data with bounded exponential backoff.
	 *
	 * @param string $key Option key.
	 * @param array  $entry Persisted entry.
	 * @phpstan-param QueueEntry $entry
	 * @return void
	 */
	private static function retry( $key, array $entry ) {
		// Disconnect can erase data while an in-flight API request fails.
		if ( false === get_option( $key, false ) ) {
			return;
		}
		++$entry['attempts'];
		$entry['next'] = time() + min( 3600, 60 * ( 2 ** min( 6, $entry['attempts'] - 1 ) ) );
		update_option( $key, $entry, false );
		self::log( 'Queued browsing event not confirmed; retry scheduled.', 'warning' );
	}

	/**
	 * Log outcomes without visitor data or upstream exception text.
	 *
	 * @param string $message Generic diagnostic.
	 * @param string $level Log level.
	 * @return void
	 */
	private static function log( $message, $level = 'debug' ) {
		Logger::log( $message, $level, 'conversions-queue' );
	}

	/**
	 * Cancel the worker and erase retained visitor data on disconnect.
	 *
	 * @return void
	 */
	public static function clear() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( self::PREFIX ) . '%', self::LIMIT ) );
		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}
}
