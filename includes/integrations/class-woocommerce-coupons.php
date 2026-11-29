<?php
/**
 * Emailit coupons as WooCommerce coupons.
 *
 * @package Emailit
 */

namespace Emailit\WordPress\Integrations;

use Emailit\WordPress\Api;
use Emailit\WordPress\Jobs;
use Emailit\WordPress\Send_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Makes every code an Emailit coupon hands out work at the WooCommerce checkout.
 *
 * A coupon in Emailit ({{coupon "key"}} in emails) is linked to a WooCommerce
 * coupon that serves as the template: its discount, products, categories and
 * spending limits. The plugin then creates a single-use WooCommerce coupon for
 * every code of the Emailit coupon, and keeps the pool topped up: when fewer
 * codes are left than the minimum, it asks Emailit to generate more and creates
 * those too. A static coupon gets one shared WooCommerce coupon. Redemptions go
 * back to Emailit with the orders, as for any shop.
 */
final class WooCommerce_Coupons {

	const OPTION = 'emailit_wc_coupons';
	const CRON   = 'emailit_wc_coupons_sync';
	const META   = '_emailit_coupon';
	const BATCH  = 100;

	/**
	 * Register the job and the cron.
	 *
	 * @return void
	 */
	public static function boot() {
		Jobs::register( 'wc_coupons_sync', array( __CLASS__, 'job_sync' ) );
		add_action( self::CRON, array( __CLASS__, 'queue_sync' ) );
	}

	/**
	 * Linked coupons by Emailit coupon ID.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function links() {
		$links = get_option( self::OPTION, array() );
		return is_array( $links ) ? $links : array();
	}

	/**
	 * Save the links, and keep the hourly sync scheduled while there are any.
	 *
	 * @param array<string, array<string, mixed>> $links Links.
	 * @return void
	 */
	private static function save( array $links ) {
		update_option( self::OPTION, $links, false );
		if ( $links && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		} elseif ( ! $links ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Emailit coupons, cached for 10 minutes.
	 *
	 * @return array<string, array<string, mixed>>|null ID => coupon, null when they can't be read.
	 */
	public static function remote_coupons() {
		$cached = get_transient( 'emailit_coupons' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$items = Api::all( 'coupons', 500 );
		if ( null === $items ) {
			return null;
		}
		$coupons = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['id'] ) ) {
				$coupons[ (string) $item['id'] ] = $item;
			}
		}
		set_transient( 'emailit_coupons', $coupons, 10 * MINUTE_IN_SECONDS );
		return $coupons;
	}

	/**
	 * WooCommerce coupons that can serve as templates (not ones this plugin created).
	 *
	 * @return array<int, string> ID => code.
	 */
	public static function templates() {
		$posts = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'date',
				'order'       => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin screen only.
				'meta_query'  => array(
					array(
						'key'     => self::META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$out[ $post->ID ] = $post->post_title;
		}
		return $out;
	}

	/**
	 * Link an Emailit coupon to a WooCommerce template coupon and start syncing.
	 *
	 * @param string $coupon_id   Emailit coupon (cpn_...).
	 * @param int    $template_id WooCommerce coupon.
	 * @param int    $min_ready   Codes to keep available.
	 * @return true|\WP_Error
	 */
	public static function link( $coupon_id, $template_id, $min_ready ) {
		$response = Api::get( 'coupons/' . rawurlencode( $coupon_id ) );
		if ( ! $response->ok() ) {
			return new \WP_Error( 'emailit_coupon', $response->message() );
		}
		if ( 'shop_coupon' !== get_post_type( $template_id ) ) {
			return new \WP_Error( 'emailit_coupon', __( 'Choose a WooCommerce coupon as the template.', 'emailit' ) );
		}
		$links               = self::links();
		$links[ $coupon_id ] = array(
			'coupon_id' => $coupon_id,
			'key'       => (string) $response->body['key'],
			'name'      => (string) $response->body['name'],
			'kind'      => (string) $response->body['kind'],
			'template'  => (int) $template_id,
			'min_ready' => max( 0, min( 5000, (int) $min_ready ) ),
			'offset'    => 0,
			'created'   => 0,
			'synced_at' => 0,
			'error'     => '',
		);
		self::save( $links );
		Jobs::add( 'wc_coupons_sync', array( 'coupon_id' => $coupon_id ), 'coupons:' . $coupon_id );
		return true;
	}

	/**
	 * Stop syncing a coupon. WooCommerce coupons already created stay, so codes in sent emails keep working.
	 *
	 * @param string $coupon_id Emailit coupon.
	 * @return void
	 */
	public static function unlink( $coupon_id ) {
		$links = self::links();
		unset( $links[ $coupon_id ] );
		self::save( $links );
	}

	/**
	 * Queue a sync of every linked coupon (hourly, and from the screen).
	 *
	 * @return void
	 */
	public static function queue_sync() {
		foreach ( array_keys( self::links() ) as $coupon_id ) {
			Jobs::add( 'wc_coupons_sync', array( 'coupon_id' => $coupon_id ), 'coupons:' . $coupon_id );
		}
	}

	/**
	 * Job: top up and mirror one coupon's codes, a few hundred per run.
	 *
	 * @param array<string, mixed> $payload coupon_id.
	 * @return Send_Error|null
	 */
	public static function job_sync( array $payload ) {
		$coupon_id = isset( $payload['coupon_id'] ) ? (string) $payload['coupon_id'] : '';
		$links     = self::links();
		if ( ! isset( $links[ $coupon_id ] ) || ! class_exists( '\WC_Coupon' ) ) {
			return null;
		}
		$link  = $links[ $coupon_id ];
		$error = self::sync( $link );

		$links = self::links();
		if ( isset( $links[ $coupon_id ] ) ) {
			$link['error']       = $error ? $error->message : '';
			$link['synced_at']   = time();
			$links[ $coupon_id ] = $link;
			self::save( $links );
		}
		if ( ! $error && ! empty( $link['more'] ) ) {
			Jobs::add( 'wc_coupons_sync', array( 'coupon_id' => $coupon_id ), 'coupons:' . $coupon_id );
		}
		return $error && $error->is_retryable() ? $error : null;
	}

	/**
	 * Sync one link.
	 *
	 * @param array<string, mixed> $link Link, updated in place.
	 * @return Send_Error|null
	 */
	private static function sync( array &$link ) {
		$link['more'] = false;
		$template     = new \WC_Coupon( (int) $link['template'] );
		if ( ! $template->get_id() ) {
			return Send_Error::make( __( 'The template coupon was deleted in WooCommerce.', 'emailit' ) );
		}
		$response = Api::get( 'coupons/' . rawurlencode( (string) $link['coupon_id'] ) );
		if ( ! $response->ok() ) {
			return Send_Error::from_api( $response );
		}
		$coupon       = $response->body;
		$link['kind'] = (string) $coupon['kind'];
		$link['name'] = (string) $coupon['name'];
		$expires      = ! empty( $coupon['expires_at'] ) ? (int) strtotime( (string) $coupon['expires_at'] ) : 0;

		if ( 'static' === $coupon['kind'] ) {
			if ( ! empty( $coupon['static_code'] ) && self::ensure( (string) $coupon['static_code'], $template, $link, $expires, false ) ) {
				++$link['created'];
			}
			return null;
		}

		// Keep the pool topped up, so an email never runs out of codes.
		$available = isset( $coupon['codes_available'] ) ? (int) $coupon['codes_available'] : 0;
		if ( (int) $link['min_ready'] > 0 && $available < (int) $link['min_ready'] && ( ! $expires || $expires > time() ) ) {
			$prefix    = strtoupper( substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $coupon['key'] ), 0, 8 ) );
			$generated = Api::post(
				'coupons/' . rawurlencode( (string) $link['coupon_id'] ) . '/codes',
				array(
					'generate' => array_filter(
						array(
							'count'  => max( self::BATCH, 2 * (int) $link['min_ready'] - $available ),
							'prefix' => '' !== $prefix ? $prefix . '-' : '',
						)
					),
				)
			);
			if ( ! $generated->ok() ) {
				return Send_Error::from_api( $generated );
			}
		}

		// Mirror codes in the order Emailit created them, from where the last run stopped.
		$created  = 0;
		$deadline = microtime( true ) + 15;
		while ( microtime( true ) < $deadline && $created < 500 ) {
			$offset = (int) $link['offset'];
			$page   = Api::get(
				'coupons/' . rawurlencode( (string) $link['coupon_id'] ) . '/codes',
				array(
					'page'  => (int) floor( $offset / self::BATCH ) + 1,
					'limit' => self::BATCH,
				)
			);
			if ( ! $page->ok() ) {
				return Send_Error::from_api( $page );
			}
			$codes = isset( $page->body['data'] ) ? array_slice( (array) $page->body['data'], $offset % self::BATCH ) : array();
			foreach ( $codes as $code ) {
				if ( ! empty( $code['code'] ) && self::ensure( (string) $code['code'], $template, $link, $expires, true ) ) {
					++$created;
				}
				++$link['offset'];
			}
			$full = isset( $page->body['data'] ) && count( (array) $page->body['data'] ) >= self::BATCH;
			if ( ! $full ) {
				$link['created'] += $created;
				return null;
			}
		}
		$link['created'] += $created;
		$link['more']     = true;
		return null;
	}

	/**
	 * Create the WooCommerce coupon for a code unless it exists.
	 *
	 * @param string               $code     Code.
	 * @param \WC_Coupon           $template Template.
	 * @param array<string, mixed> $link     Link.
	 * @param int                  $expires  Expiry (Unix time), 0 for the template's.
	 * @param bool                 $single   Single use.
	 * @return bool Whether it was created.
	 */
	private static function ensure( $code, \WC_Coupon $template, array $link, $expires, $single ) {
		if ( wc_get_coupon_id_by_code( $code ) ) {
			return false;
		}
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $template->get_discount_type() );
		$coupon->set_amount( $template->get_amount() );
		$coupon->set_individual_use( $template->get_individual_use() );
		$coupon->set_product_ids( $template->get_product_ids() );
		$coupon->set_excluded_product_ids( $template->get_excluded_product_ids() );
		$coupon->set_product_categories( $template->get_product_categories() );
		$coupon->set_excluded_product_categories( $template->get_excluded_product_categories() );
		$coupon->set_exclude_sale_items( $template->get_exclude_sale_items() );
		$coupon->set_minimum_amount( $template->get_minimum_amount() );
		$coupon->set_maximum_amount( $template->get_maximum_amount() );
		$coupon->set_free_shipping( $template->get_free_shipping() );
		$coupon->set_limit_usage_to_x_items( $template->get_limit_usage_to_x_items() );
		$coupon->set_email_restrictions( $template->get_email_restrictions() );
		$template_expiry = $template->get_date_expires();
		if ( $expires ) {
			$coupon->set_date_expires( $expires );
		} elseif ( $template_expiry ) {
			$coupon->set_date_expires( $template_expiry->getTimestamp() );
		}
		if ( $single ) {
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
		} else {
			$coupon->set_usage_limit( $template->get_usage_limit() );
			$coupon->set_usage_limit_per_user( $template->get_usage_limit_per_user() );
		}
		/* translators: %s: Emailit coupon name. */
		$coupon->set_description( sprintf( __( 'Emailit coupon: %s', 'emailit' ), (string) $link['name'] ) );
		$coupon->update_meta_data( self::META, (string) $link['coupon_id'] );
		$coupon->save();
		return (bool) $coupon->get_id();
	}

	/**
	 * WooCommerce coupons created for an Emailit coupon.
	 *
	 * @param string $coupon_id Emailit coupon.
	 * @return int
	 */
	public static function count_created( $coupon_id ) {
		$query = new \WP_Query(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin screen only.
				'meta_key'       => self::META,
				'meta_value'     => $coupon_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin screen only.
			)
		);
		return (int) $query->found_posts;
	}
}
