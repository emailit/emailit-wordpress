<?php
/**
 * Back in stock notifications for WooCommerce.
 *
 * @package Emailit
 */

namespace Emailit\WordPress\Integrations;

use Emailit\WordPress\Api;
use Emailit\WordPress\Jobs;
use Emailit\WordPress\Send_Error;

defined( 'ABSPATH' ) || exit;

/**
 * "Notify me when it's back" on sold-out products and variations.
 *
 * 1. The form on a sold-out product page queues the request; a background job
 *    sends it to Emailit (POST /v2/back-in-stock), which creates the contact.
 * 2. When WooCommerce sets the product or variation back to in stock, a job
 *    calls POST /v2/back-in-stock/notify, and every shopper who asked starts
 *    the "Product back in stock" automation (contact.back_in_stock) once.
 *
 * The notification is something the shopper asked for, so it needs no
 * marketing consent; the form's own checkbox is the only way it subscribes
 * anyone. Uses Emailit Commerce (Pro and Business).
 */
final class WooCommerce_Back_In_Stock {

	const ACTION = 'emailit_back_in_stock';
	const META   = '_emailit_bis_waiting';

	/**
	 * Register jobs and the form handler.
	 *
	 * @return void
	 */
	public static function boot() {
		Jobs::register( 'wc_bis_request', array( __CLASS__, 'job_request' ) );
		Jobs::register( 'wc_bis_notify', array( __CLASS__, 'job_notify' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'submit' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'submit' ) );
	}

	/**
	 * Whether the feature is on (and Commerce isn't known to be missing).
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( ! WooCommerce::is_available() ) {
			return false;
		}
		$s = WooCommerce::settings();
		return ! empty( $s['enabled'] ) && ! empty( $s['back_in_stock'] ) && false !== WooCommerce::commerce_available();
	}

	/**
	 * Hook into product pages and stock changes.
	 *
	 * @param array<string, mixed> $s WooCommerce settings.
	 * @return void
	 */
	public static function init( array $s ) {
		unset( $s );
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render' ), 31 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'product_stock_changed' ), 20, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'variation_stock_changed' ), 20, 3 );
		add_action( 'woocommerce_product_options_stock_status', array( __CLASS__, 'admin_count' ) );
	}

	/**
	 * The form, on a sold-out simple product or a variable product with sold-out variations.
	 *
	 * @return void
	 */
	public static function render() {
		global $product;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$variable = $product->is_type( 'variable' );
		if ( $variable ) {
			$sold_out = false;
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && ! $child->is_in_stock() ) {
					$sold_out = true;
					break;
				}
			}
			if ( ! $sold_out ) {
				return;
			}
		} elseif ( $product->is_in_stock() || ! $product->is_type( array( 'simple', 'external' ) ) ) {
			return;
		}

		$s       = WooCommerce::settings();
		$optin   = ! empty( $s['bis_optin'] ) && '' !== (string) $s['audience'];
		$email   = is_user_logged_in() ? wp_get_current_user()->user_email : '';
		$sent    = isset( $_GET['emailit_bis'] ) ? sanitize_key( wp_unslash( $_GET['emailit_bis'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows the result of the form.
		$heading = $variable ? __( 'This option is sold out', 'emailit' ) : __( 'This product is sold out', 'emailit' );
		self::assets();
		?>
		<form class="emailit-bis" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-variable="<?php echo $variable ? '1' : '0'; ?>"<?php echo $variable ? ' hidden' : ''; ?>>
			<p class="emailit-bis__title"><strong><?php echo esc_html( $heading ); ?></strong> <?php esc_html_e( 'Leave your email and we\'ll let you know when it\'s back.', 'emailit' ); ?></p>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="product_id" value="<?php echo esc_attr( (string) $product->get_id() ); ?>" />
			<input type="hidden" name="variation_id" value="" />
			<p class="emailit-bis__hp" aria-hidden="true"><label><?php esc_html_e( 'Leave this empty', 'emailit' ); ?> <input type="text" name="emailit_website" tabindex="-1" autocomplete="off" /></label></p>
			<p class="emailit-bis__row">
				<label class="screen-reader-text" for="emailit-bis-email-<?php echo esc_attr( (string) $product->get_id() ); ?>"><?php esc_html_e( 'Email address', 'emailit' ); ?></label>
				<input type="email" id="emailit-bis-email-<?php echo esc_attr( (string) $product->get_id() ); ?>" name="email" value="<?php echo esc_attr( $email ); ?>" placeholder="<?php esc_attr_e( 'Your email address', 'emailit' ); ?>" required />
				<button type="submit" class="button alt wp-element-button"><?php esc_html_e( 'Notify me', 'emailit' ); ?></button>
			</p>
			<?php if ( $optin ) : ?>
				<p class="emailit-bis__optin"><label><input type="checkbox" name="accepts_marketing" value="1" /> <?php echo esc_html( WooCommerce::optin_label() ); ?></label></p>
			<?php endif; ?>
			<p class="emailit-bis__message" role="status" aria-live="polite">
				<?php
				if ( 'sent' === $sent ) {
					esc_html_e( 'Thanks! We\'ll email you when it\'s back in stock.', 'emailit' );
				} elseif ( 'error' === $sent ) {
					esc_html_e( 'That didn\'t work. Check your email address and try again.', 'emailit' );
				}
				?>
			</p>
		</form>
		<?php
	}

	/**
	 * The form's script and styles, inline: shows the form for sold-out variations and submits without a reload.
	 *
	 * @return void
	 */
	private static function assets() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		wp_register_style( 'emailit-back-in-stock', false, array(), EMAILIT_VERSION );
		wp_enqueue_style( 'emailit-back-in-stock' );
		wp_add_inline_style( 'emailit-back-in-stock', '.emailit-bis{margin:1em 0;padding:1.25em;border:1px solid rgba(0,0,0,.12);border-radius:6px}.emailit-bis[hidden]{display:none}.emailit-bis p{margin:0 0 .75em}.emailit-bis p:last-child{margin-bottom:0}.emailit-bis__title strong{display:block}.emailit-bis__row{display:flex;gap:.5em;flex-wrap:wrap;align-items:stretch}.emailit-bis__row input[type=email]{flex:1 1 14em;min-width:0;box-sizing:border-box;font:inherit;padding:.5em .75em;border:1px solid rgba(0,0,0,.3);border-radius:4px;background:#fff;color:#111}.emailit-bis__row .button{margin:0}.emailit-bis__optin{font-size:.9em}.emailit-bis__hp{position:absolute!important;left:-9999px}.emailit-bis__message:empty{display:none}' );

		wp_register_script( 'emailit-back-in-stock', false, array( 'jquery' ), EMAILIT_VERSION, true );
		wp_enqueue_script( 'emailit-back-in-stock' );
		$i18n = array(
			'sent'  => __( 'Thanks! We\'ll email you when it\'s back in stock.', 'emailit' ),
			'error' => __( 'That didn\'t work. Check your email address and try again.', 'emailit' ),
		);
		wp_add_inline_script(
			'emailit-back-in-stock',
			'(function($){var t=' . wp_json_encode( $i18n ) . ';'
			. '$(function(){$(".emailit-bis").each(function(){var f=$(this),m=f.find(".emailit-bis__message");'
			. 'if(f.data("variable")==1){var v=f.closest(".product").find(".variations_form");'
			. 'v.on("found_variation",function(e,d){f.find("[name=variation_id]").val(d.variation_id);f.prop("hidden",!!d.is_in_stock);m.text("");});'
			. 'v.on("reset_data hide_variation",function(){f.prop("hidden",true);});}'
			. 'f.on("submit",function(e){if(!window.fetch||!window.FormData){return;}e.preventDefault();var b=f.find("button").prop("disabled",true);'
			. 'fetch(f.attr("action"),{method:"POST",body:new FormData(this),credentials:"same-origin",headers:{"X-Requested-With":"fetch"}})'
			. '.then(function(r){return r.json();}).then(function(r){m.text(r&&r.success?t.sent:t.error);}).catch(function(){m.text(t.error);})'
			. '.then(function(){b.prop("disabled",false);});});});});})(jQuery);'
		);
	}

	/**
	 * Handle the form. Public on purpose: shoppers don't sign in. Bots are kept out by a
	 * honeypot field and a per-address rate limit; the product must really be sold out.
	 *
	 * @return void
	 */
	public static function submit() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public form for signed-out shoppers; a nonce would break on cached product pages. See the method description.
		$email        = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$product_id   = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$marketing    = ! empty( $_POST['accepts_marketing'] );
		$honeypot     = ! empty( $_POST['emailit_website'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$ok = ! $honeypot && self::enabled() && is_email( $email ) && self::allowed_rate() && self::queue_request( $email, $product_id, $variation_id, $marketing );

		$ajax = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) && 'fetch' === sanitize_key( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) );
		if ( $ajax ) {
			wp_send_json( array( 'success' => $ok ), $ok ? 200 : 400 );
		}
		$back = $product_id ? get_permalink( $product_id ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'emailit_bis', $ok ? 'sent' : 'error', $back ? $back : home_url( '/' ) ) );
		exit;
	}

	/**
	 * At most 10 requests an hour from one address.
	 *
	 * @return bool
	 */
	private static function allowed_rate() {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'emailit_bis_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 10 ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Check the product and queue the request.
	 *
	 * @param string $email        Email.
	 * @param int    $product_id   Product.
	 * @param int    $variation_id Variation, or 0.
	 * @param bool   $marketing    Ticked the newsletter box.
	 * @return bool
	 */
	public static function queue_request( $email, $product_id, $variation_id, $marketing ) {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() ) {
			return false;
		}
		$target = $product;
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() ) {
				return false;
			}
			$target = $variation;
		}
		if ( $target->is_in_stock() ) {
			return false;
		}
		$s = WooCommerce::settings();
		Jobs::add(
			'wc_bis_request',
			array(
				'email'             => $email,
				'product_id'        => (string) $product->get_id(),
				'variant_id'        => (string) $target->get_id(),
				'accepts_marketing' => $marketing && ! empty( $s['bis_optin'] ) && '' !== (string) $s['audience'],
				'audience_id'       => (string) $s['audience'],
			),
			'bis:' . md5( strtolower( $email ) . '|' . $target->get_id() )
		);
		return true;
	}

	/**
	 * Job: send a request to Emailit. A product Emailit doesn't know yet is sent first.
	 *
	 * @param array<string, mixed> $payload Request.
	 * @return Send_Error|null
	 */
	public static function job_request( array $payload ) {
		$body = array(
			'email'      => (string) $payload['email'],
			'product_id' => (string) $payload['product_id'],
			'variant_id' => (string) $payload['variant_id'],
		);
		if ( ! empty( $payload['accepts_marketing'] ) && ! empty( $payload['audience_id'] ) ) {
			$body['accepts_marketing'] = true;
			$body['audience_id']       = (string) $payload['audience_id'];
		}
		$user = get_user_by( 'email', $body['email'] );
		if ( $user ) {
			$body['first_name'] = (string) $user->first_name;
			$body['last_name']  = (string) $user->last_name;
			$body               = array_filter(
				$body,
				static function ( $value ) {
					return '' !== $value;
				}
			);
		}

		$response = Api::post( 'back-in-stock', $body );
		if ( 404 === $response->status ) {
			$product = wc_get_product( (int) $payload['product_id'] );
			if ( $product instanceof \WC_Product ) {
				Api::post( 'products', WooCommerce::product_payload( $product ) );
				$response = Api::post( 'back-in-stock', $body );
			}
		}
		if ( 201 === $response->status ) {
			$target = (int) $payload['variant_id'];
			update_post_meta( $target, self::META, (int) get_post_meta( $target, self::META, true ) + 1 );
		}
		if ( $response->ok() ) {
			return null;
		}
		if ( in_array( $response->status, array( 402, 403 ), true ) && false === stripos( $response->message(), 'Permission denied' ) ) {
			WooCommerce::set_commerce( false, $response->message() );
			return null;
		}
		return Send_Error::from_api( $response );
	}

	/**
	 * A simple product is in stock again.
	 *
	 * @param int         $product_id Product.
	 * @param string      $status     Stock status.
	 * @param \WC_Product $product    Product.
	 * @return void
	 */
	public static function product_stock_changed( $product_id, $status, $product = null ) {
		unset( $product );
		if ( 'instock' === $status && (int) get_post_meta( $product_id, self::META, true ) > 0 ) {
			Jobs::add( 'wc_bis_notify', array( 'product_id' => (string) $product_id ), 'bis-notify:' . $product_id );
		}
	}

	/**
	 * A variation is in stock again.
	 *
	 * @param int         $variation_id Variation.
	 * @param string      $status       Stock status.
	 * @param \WC_Product $variation    Variation.
	 * @return void
	 */
	public static function variation_stock_changed( $variation_id, $status, $variation = null ) {
		if ( 'instock' !== $status || (int) get_post_meta( $variation_id, self::META, true ) <= 0 ) {
			return;
		}
		$variation = $variation instanceof \WC_Product ? $variation : wc_get_product( $variation_id );
		if ( ! $variation instanceof \WC_Product ) {
			return;
		}
		Jobs::add(
			'wc_bis_notify',
			array(
				'product_id'    => (string) $variation->get_parent_id(),
				'variant_id'    => (string) $variation_id,
				'variant_title' => wp_strip_all_tags( wc_get_formatted_variation( $variation, true, false, false ) ),
			),
			'bis-notify:' . $variation_id
		);
	}

	/**
	 * Job: tell Emailit the product is back. Everyone waiting gets their automation.
	 *
	 * @param array<string, mixed> $payload product_id, variant_id, variant_title.
	 * @return Send_Error|null
	 */
	public static function job_notify( array $payload ) {
		$body = array( 'product_id' => (string) $payload['product_id'] );
		if ( ! empty( $payload['variant_id'] ) ) {
			$body['variant_id'] = (string) $payload['variant_id'];
			if ( ! empty( $payload['variant_title'] ) ) {
				$body['variant_title'] = (string) $payload['variant_title'];
			}
		}
		// Send the product first, so the email shows its current price and stock.
		$product = wc_get_product( (int) $payload['product_id'] );
		if ( $product instanceof \WC_Product ) {
			Api::post( 'products', WooCommerce::product_payload( $product ) );
		}
		$response = Api::post( 'back-in-stock/notify', $body );
		if ( ! $response->ok() ) {
			return Send_Error::from_api( $response );
		}
		delete_post_meta( (int) ( ! empty( $payload['variant_id'] ) ? $payload['variant_id'] : $payload['product_id'] ), self::META );
		return null;
	}

	/**
	 * How many shoppers wait, in the product's Inventory tab.
	 *
	 * @return void
	 */
	public static function admin_count() {
		global $product_object;
		if ( ! $product_object instanceof \WC_Product ) {
			return;
		}
		$waiting = (int) get_post_meta( $product_object->get_id(), self::META, true );
		foreach ( $product_object->get_children() as $child_id ) {
			$waiting += (int) get_post_meta( $child_id, self::META, true );
		}
		if ( $waiting ) {
			echo '<p class="form-field"><span class="description">';
			/* translators: %s: number of shoppers. */
			echo esc_html( sprintf( _n( 'Emailit: %s shopper asked to be told when this is back in stock.', 'Emailit: %s shoppers asked to be told when this is back in stock.', $waiting, 'emailit' ), number_format_i18n( $waiting ) ) );
			echo '</span></p>';
		}
	}
}
