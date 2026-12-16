<?php
/**
 * WooCommerce emails.
 *
 * @package Emailit
 */

namespace Emailit\WordPress\Integrations;

use Emailit\WordPress\Jobs;
use Emailit\WordPress\Settings;
use Emailit\WordPress\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Tags every WooCommerce email with its type and order (metadata wc_email
 * and wc_order_id), so it can be found in Emailit and in the email log.
 *
 * Syncing the store itself (customers, consent, orders, products, carts,
 * back in stock, coupons) is the Emailit for WooCommerce extension's job.
 * Versions 1.x of this plugin did it; retire_store_sync() removes what they
 * left behind.
 */
final class WooCommerce {

	/**
	 * Job types of the 1.x store sync.
	 */
	const RETIRED_JOBS = array( 'wc_order', 'wc_product', 'wc_cart', 'wc_products_sync', 'wc_orders_import', 'wc_bis_request', 'wc_bis_notify', 'wc_coupons_sync', 'wc_consent' );

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( '\WooCommerce' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'woocommerce_init', array( __CLASS__, 'init' ) );
		add_action( 'admin_init', array( __CLASS__, 'retire_store_sync' ) );
	}

	/**
	 * Hook into WooCommerce.
	 *
	 * @return void
	 */
	public static function init() {
		if ( Settings::is_configured() ) {
			add_filter( 'woocommerce_email_headers', array( __CLASS__, 'email_headers' ), 20, 4 );
		}
	}

	/**
	 * Add metadata headers to WooCommerce emails. They become Emailit metadata and never reach recipients.
	 *
	 * @param string $headers   Headers.
	 * @param string $email_id  Email type, e.g. customer_completed_order.
	 * @param mixed  $wc_object Order, user or product.
	 * @param mixed  $email     WC_Email.
	 * @return string
	 */
	public static function email_headers( $headers, $email_id = '', $wc_object = null, $email = null ) {
		unset( $email );
		$extra = array( 'X-Emailit-Meta-Wc-Email: ' . sanitize_key( (string) $email_id ) );
		if ( $wc_object instanceof \WC_Order ) {
			$extra[] = 'X-Emailit-Meta-Wc-Order-Id: ' . (int) $wc_object->get_id();
		}
		return rtrim( (string) $headers, "\r\n" ) . "\r\n" . implode( "\r\n", $extra ) . "\r\n";
	}

	/**
	 * Remove what the 1.x store sync left: its settings, queued jobs, the
	 * hourly coupon sync and the consent events on the webhook. Runs once:
	 * afterwards nothing is left to find.
	 *
	 * Kept for Emailit for WooCommerce, which imports them when it's activated
	 * and then deletes them: customers' newsletter consent (user meta
	 * emailit_marketing and emailit_marketing_at), the coupon links (option
	 * emailit_wc_coupons) and the back in stock counters (post meta
	 * _emailit_bis_waiting). WooCommerce coupons 1.x created stay too, so codes
	 * in sent emails keep working.
	 *
	 * @return void
	 */
	public static function retire_store_sync() {
		$integrations = get_option( 'emailit_integrations' );
		$had_settings = is_array( $integrations ) && isset( $integrations['woocommerce'] );
		if ( ! $had_settings && false === get_option( 'emailit_commerce' ) && ! wp_next_scheduled( 'emailit_wc_coupons_sync' ) ) {
			return;
		}
		if ( $had_settings ) {
			unset( $integrations['woocommerce'] );
			update_option( 'emailit_integrations', $integrations, false );
		}
		foreach ( array( 'emailit_commerce', 'emailit_wc_products', 'emailit_wc_import' ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'emailit_coupons' );
		wp_clear_scheduled_hook( 'emailit_wc_coupons_sync' );
		Jobs::forget( self::RETIRED_JOBS );
		// Consent sync subscribed the webhook to subscriber events; back to this site's emails only.
		Webhooks::sync();
	}
}
