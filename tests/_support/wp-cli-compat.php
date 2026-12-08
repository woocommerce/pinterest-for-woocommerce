<?php
/**
 * MU-Plugin: Keep WP-CLI commands working as on WP-CLI 2.
 *
 * WP-CLI 3 no longer removes PHP's memory limit, and `wp plugin` and `wp theme`
 * run as an admin request. WooCommerce's setup wizard redirect can then end a
 * command right after WooCommerce is activated, so the next plugin never
 * activates.
 *
 * Copied from `bin/wp-cli-compatibility.php` in @woocommerce/extension-tooling 1.5.0.
 * Loaded by .wp-env.json (development site), .wp-env.test.json (tests site) and
 * the Plugin Check job in .github/workflows/plugin-check.yml.
 *
 * Only WP-CLI requests change. Browser requests are left alone.
 *
 * @package Pinterest_For_WooCommerce/Tests
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- WP-CLI 2 did the same for every command.
	ini_set( 'memory_limit', '-1' );

	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
