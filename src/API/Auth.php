<?php
/**
 * API Auth
 *
 * @package     Pinterest_For_Woocommerce/API
 * @version     1.0.0
 */

namespace Automattic\WooCommerce\Pinterest\API;

use Automattic\WooCommerce\Pinterest\Logger;
use Pinterest_For_Woocommerce;
use RuntimeException;
use Throwable;
use WP_HTTP_Response;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the endpoint to which we are returned to, after being authorized by Pinterest.
 *
 * @class   Auth
 * @version x.x.x
 */
class Auth extends VendorAPI {

	/**
	 * Initiate class.
	 */
	public function __construct() {

		$this->base              = \PINTEREST_FOR_WOOCOMMERCE_API_AUTH_ENDPOINT;
		$this->endpoint_callback = 'connect_callback';
		$this->methods           = 'GET';

		$this->register_routes();
	}


	/**
	 * Authenticate request
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return boolean
	 */
	public function permissions_check( WP_REST_Request $request ) {
		/*
		 * The expected state is read from the transient because wp_verify_nonce() in a REST API call
		 * is generated for user 0 and therefore always returns false.
		 * Fail closed when no state has been issued, and only accept a string that matches it exactly.
		 */
		$expected = get_transient( \PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE );
		$state    = $request->get_param( 'state' );

		if ( is_string( $expected ) && '' !== $expected && is_string( $state ) && hash_equals( $expected, $state ) ) {
			return true;
		}

		// Send the merchant back to the settings page instead of serving a raw REST error.
		add_filter( 'rest_pre_serve_request', array( $this, 'redirect_to_settings_page' ), 10, 3 );

		return false;
	}



	/**
	 * When we got a permissions check failure, Hijack the rest_pre_serve_request filter
	 * to sent the user to the settings page instead of showing a white page with the printed REST response
	 *
	 * @param bool             $served  Whether the request has already been served. Default false.
	 * @param WP_HTTP_Response $result  Result to send to the client. Usually a `WP_REST_Response`.
	 * @param WP_REST_Request  $request Request used to generate the response.
	 * @return bool
	 */
	public function redirect_to_settings_page( $served, $result, $request ) {

		if ( 401 === $result->get_status() ) {
			$error_message = esc_html__( 'Something went wrong with your attempt to authorize this App. Please try again.', 'pinterest-for-woocommerce' );
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( $error_message ), $this->get_redirect_url( $request->get_param( 'view' ), true ) ) );
			exit;
		}

		return $served;
	}

	/**
	 * REST Route callback function for POST requests.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return void
	 * @throws RuntimeException When validation fails, caught before redirecting.
	 */
	public function connect_callback( WP_REST_Request $request ) {

		// The state is single use: a new one is issued each time the connect flow starts.
		delete_transient( \PINTEREST_FOR_WOOCOMMERCE_CONNECT_NONCE );

		$error      = $request->has_param( 'error' ) ? sanitize_text_field( $request->get_param( 'error' ) ) : '';
		$token_data = $request->get_param( 'token_data' );
		$info       = $request->get_param( 'info' );

		// Check if there is an error.
		if ( ! empty( $error ) ) {
			$this->log_error_and_redirect( $request, $error );
		}

		if ( ! is_string( $token_data ) || '' === $token_data ) {
			$error = esc_html__( 'Token data missing, please try again later.', 'pinterest-for-woocommerce' );
			$this->log_error_and_redirect( $request, $error );
		}

		if ( ! is_string( $info ) || '' === $info ) {
			$error = esc_html__( 'Connection information missing, please try again later.', 'pinterest-for-woocommerce' );
			$this->log_error_and_redirect( $request, $error );
		}

		$token_string = base64_decode( $token_data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$token_data   = (array) json_decode( urldecode( $token_string ) );

		$info_string = base64_decode( $info ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$info_data   = (array) json_decode( urldecode( $info_string ) );
		$features    = (array) ( $info_data['feature_flags'] ?? array() );
		unset( $info_data['feature_flags'] );

		$access_token  = $token_data['access_token'] ?? null;
		$advertiser_id = $info_data['advertiser_id'] ?? null;
		$tag_id        = $info_data['tag_id'] ?? '';
		$stage         = 'validating the OAuth response';

		try {
			if ( ! is_string( $access_token ) || '' === $access_token || ! ( is_string( $advertiser_id ) || is_int( $advertiser_id ) ) || empty( $advertiser_id ) ) {
				throw new RuntimeException( 'Missing or invalid OAuth access token or advertiser ID.' );
			}

			$stage = 'clearing the previous advertiser and tag';
			// A business switch must stop using the old advertiser and tag before replacing the token.
			$this->save_tracking_settings(
				array(
					'tracking_advertiser' => null,
					'tracking_tag'        => null,
				)
			);

			$stage = 'saving the access token';
			Pinterest_For_Woocommerce::save_token_data( $token_data );
			if ( ! $this->has_saved_access_token( $access_token ) ) {
				throw new RuntimeException( 'The saved OAuth access token could not be verified.' );
			}

			$stage = 'saving the connection information';
			Pinterest_For_Woocommerce::save_connection_info_data( $info_data );
			$saved_info = Pinterest_For_Woocommerce::get_data( 'connection_info_data', true );
			if (
				! is_array( $saved_info )
				|| ( $saved_info['advertiser_id'] ?? null ) !== $advertiser_id
				|| ( empty( $saved_info['tag_id'] ) ? false : $saved_info['tag_id'] ) !== ( empty( $tag_id ) ? false : $tag_id )
			) {
				throw new RuntimeException( 'The saved connection information could not be verified.' );
			}

			$stage = 'saving the catalog setting';
			Pinterest_For_Woocommerce::save_setting( 'product_sync_enabled', $features['catalog'] ?? false );

			$stage = 'running token_saved hooks';
			/**
			 * Actions to perform after getting the authorization token.
			 *
			 * @since 1.4.0
			 */
			do_action( 'pinterest_for_woocommerce_token_saved' );

			$stage = 'verifying the access token after setup';
			// A setup request can reset the connection on a 401 without throwing from the hook.
			if ( ! $this->has_saved_access_token( $access_token ) ) {
				throw new RuntimeException( 'The OAuth access token was lost during setup.' );
			}

			$stage = 'saving tracking settings';
			$this->save_tracking_settings(
				array(
					'track_conversions'      => $features['tags'] ?? false,
					'track_conversions_capi' => $features['CAPI'] ?? false,
					'tracking_advertiser'    => $advertiser_id,
					'tracking_tag'           => $tag_id,
				)
			);
		} catch ( Throwable $th ) {
			// Exception messages can contain credentials returned by a third party.
			Logger::log( sprintf( 'Pinterest OAuth setup failed while %1$s (%2$s at %3$s:%4$d).', $stage, get_class( $th ), wp_basename( $th->getFile() ), $th->getLine() ), 'error' );
			$error = esc_html__( 'There was an error getting the account data. Please try again later.', 'pinterest-for-woocommerce' );
			$this->log_error_and_redirect( $request, $error );
		}

		wp_safe_redirect( $this->get_redirect_url( $request->get_param( 'view' ) ) );
		exit;
	}

	/**
	 * Checks whether the stored access token matches the OAuth response.
	 *
	 * @phpstan-impure
	 * @param string $access_token The access token returned by OAuth.
	 * @return bool
	 */
	private function has_saved_access_token( string $access_token ): bool {
		$saved_token = Pinterest_For_Woocommerce::get_access_token()['access_token'] ?? '';
		return hash_equals( $access_token, (string) $saved_token );
	}

	/**
	 * Writes tracking settings together and verifies the advertiser and tag bindings.
	 *
	 * @param array<string, mixed> $tracking The settings controlled by this OAuth attempt.
	 * @return void
	 * @throws RuntimeException When the intended bindings cannot be read back.
	 */
	private function save_tracking_settings( array $tracking ): void {
		$settings = Pinterest_For_Woocommerce::get_settings( true );
		Pinterest_For_Woocommerce::save_settings( array_replace( is_array( $settings ) ? $settings : array(), $tracking ) );
		$saved = Pinterest_For_Woocommerce::get_settings( true );
		foreach ( array( 'tracking_advertiser', 'tracking_tag' ) as $key ) {
			$expected = empty( $tracking[ $key ] ) ? false : $tracking[ $key ];
			$actual   = empty( $saved[ $key ] ) ? false : $saved[ $key ];
			if ( $expected !== $actual ) {
				throw new RuntimeException( 'The intended tracking settings could not be verified.' );
			}
		}
	}

	/**
	 * Logs the error and redirects to the settings page.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $error   The error message.
	 * @return void
	 */
	public function log_error_and_redirect( WP_REST_Request $request, $error ) {
		$error_args = '&error=' . $error;
		Logger::log( wp_json_encode( $error ), 'error', null, true );
		wp_safe_redirect( $this->get_redirect_url( $request->get_param( 'view' ), ! empty( $error ) ) . $error_args );
		exit;
	}

	/**
	 * Returns the redirect URI based on the current request's parameters and plugin settings.
	 *
	 * @param string  $view      The context of the view.
	 * @param boolean $has_error Whether there was an error with the auth process.
	 *
	 * @return string
	 */
	private function get_redirect_url( $view = null, $has_error = false ) {

		$query_args = array(
			'page' => 'wc-admin',
			'path' => '/pinterest/onboarding',
			'step' => $has_error || ! Pinterest_For_Woocommerce()::is_business_connected() ? 'setup-account' : 'claim-website',
		);

		if ( ! empty( $view ) ) {
			$query_args['view'] = sanitize_key( $view );
		}

		// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar
		// nosemgrep: audit.php.wp.security.xss.query-arg
		return add_query_arg(
			$query_args,
			admin_url( 'admin.php' )
		);
	}
}
