<?php
/**
 * Email consent between Emailit and WooCommerce customers.
 *
 * @package Emailit
 */

namespace Emailit\WordPress\Integrations;

use Emailit\WordPress\Api;
use Emailit\WordPress\Jobs;
use Emailit\WordPress\Send_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a customer's newsletter consent the same in Emailit and in WooCommerce.
 *
 * Emailit → shop: the delivery tracking webhook also carries the shop
 * audience's subscriber changes and global unsubscribes. They're written to
 * the customer's account (user meta `emailit_marketing`), so an unsubscribe
 * from any Emailit email shows in WordPress, the checkout stops asking
 * subscribed customers again, and other plugins can read it.
 *
 * Shop → Emailit: the newsletter box at checkout and the one under My Account
 * > Account details subscribe or unsubscribe the customer in the shop's audience.
 *
 * Only a change of state is applied, and the newer change wins, so the two
 * sides can't undo each other. Removing someone from the audience isn't an
 * unsubscribe; it clears the stored state.
 */
final class WooCommerce_Consent {

	const META         = 'emailit_marketing';
	const META_AT      = 'emailit_marketing_at';
	const SUBSCRIBED   = 'subscribed';
	const UNSUBSCRIBED = 'unsubscribed';

	/**
	 * Webhook events that can change consent.
	 *
	 * @var array<int, string>
	 */
	const EVENTS = array( 'subscriber.created', 'subscriber.updated', 'subscriber.deleted', 'subscriber.resubscribed', 'contact.updated' );

	/**
	 * Register the job and the webhook listener.
	 *
	 * @return void
	 */
	public static function boot() {
		Jobs::register( 'wc_consent', array( __CLASS__, 'job_push' ) );
		add_action( 'emailit_webhook_event', array( __CLASS__, 'on_event' ) );
	}

	/**
	 * Whether consent sync is on: WooCommerce connected, an audience chosen, and the setting on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( ! WooCommerce::is_available() ) {
			return false;
		}
		$s = WooCommerce::settings();
		return ! empty( $s['enabled'] ) && ! empty( $s['consent'] ) && '' !== (string) $s['audience'];
	}

	/**
	 * The shop's audience.
	 *
	 * @return string
	 */
	public static function audience() {
		return (string) WooCommerce::settings()['audience'];
	}

	/**
	 * Hook into the account page, the user screens and the order screen.
	 *
	 * @param array<string, mixed> $s WooCommerce settings.
	 * @return void
	 */
	public static function init( array $s ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( ! empty( $s['account_optin'] ) ) {
			add_action( 'woocommerce_edit_account_form', array( __CLASS__, 'account_field' ) );
			add_action( 'woocommerce_save_account_details', array( __CLASS__, 'save_account' ) );
		}
		add_filter( 'manage_users_columns', array( __CLASS__, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_column_value' ), 10, 3 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ), 30 );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ), 30 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'order_note' ) );
	}

	/**
	 * A user's consent: subscribed, unsubscribed, or '' when unknown.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function state_of_user( $user_id ) {
		$state = (string) get_user_meta( (int) $user_id, self::META, true );
		return in_array( $state, array( self::SUBSCRIBED, self::UNSUBSCRIBED ), true ) ? $state : '';
	}

	/**
	 * Store a consent change on the customer's account, if it's newer than the one stored.
	 *
	 * @param string      $email Customer email.
	 * @param string      $state subscribed, unsubscribed, or '' to clear.
	 * @param string|null $at    When it changed (ISO 8601); now when null.
	 * @return bool Whether anything changed.
	 */
	public static function record( $email, $state, $at = null ) {
		if ( ! self::enabled() || ! is_email( $email ) ) {
			return false;
		}
		$user = get_user_by( 'email', $email );
		return $user ? self::record_user( $user, $state, $at ) : false;
	}

	/**
	 * Store a consent change on an account, if it's newer than the one stored.
	 *
	 * @param \WP_User    $user  User.
	 * @param string      $state subscribed, unsubscribed, or '' to clear.
	 * @param string|null $at    When it changed (ISO 8601); now when null.
	 * @return bool Whether anything changed.
	 */
	public static function record_user( \WP_User $user, $state, $at = null ) {
		if ( ! self::enabled() ) {
			return false;
		}
		$email  = $user->user_email;
		$time   = $at ? (int) strtotime( (string) $at ) : time();
		$stored = (int) get_user_meta( $user->ID, self::META_AT, true );
		if ( $stored && $time && $time < $stored ) {
			return false;
		}
		if ( self::state_of_user( $user->ID ) === $state ) {
			return false;
		}
		if ( '' === $state ) {
			delete_user_meta( $user->ID, self::META );
		} else {
			update_user_meta( $user->ID, self::META, $state );
		}
		update_user_meta( $user->ID, self::META_AT, $time ? $time : time() );
		/**
		 * Fires when a customer's email consent changes in WooCommerce.
		 *
		 * @param int    $user_id User ID.
		 * @param string $state   subscribed, unsubscribed, or '' when they left the audience.
		 * @param string $email   Email address.
		 */
		do_action( 'emailit_marketing_consent_changed', $user->ID, $state, $email );
		return true;
	}

	/**
	 * Apply a webhook event from Emailit.
	 *
	 * @param array<string, mixed> $event Event.
	 * @return void
	 */
	public static function on_event( $event ) {
		if ( ! is_array( $event ) || ! self::enabled() ) {
			return;
		}
		$type   = isset( $event['type'] ) ? (string) $event['type'] : '';
		$object = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : ( isset( $event['object'] ) && is_array( $event['object'] ) ? $event['object'] : array() );
		if ( ! in_array( $type, self::EVENTS, true ) || ! $object ) {
			return;
		}
		$at = isset( $object['updated_at'] ) ? (string) $object['updated_at'] : null;

		if ( 'contact.updated' === $type ) {
			// Only a change of the global unsubscribe matters here.
			if ( ! isset( $object['previous'] ) || ! is_array( $object['previous'] ) || ! array_key_exists( 'unsubscribed', $object['previous'] ) ) {
				return;
			}
			$email = isset( $object['email'] ) ? (string) $object['email'] : '';
			if ( ! empty( $object['unsubscribed'] ) ) {
				self::record( $email, self::UNSUBSCRIBED, $at );
				return;
			}
			// Back from a global unsubscribe: subscribed again only if still in the shop's audience.
			foreach ( isset( $object['audiences'] ) ? (array) $object['audiences'] : array() as $membership ) {
				if ( isset( $membership['id'] ) && self::audience() === $membership['id'] ) {
					self::record( $email, ! empty( $membership['subscriber']['subscribed'] ) ? self::SUBSCRIBED : self::UNSUBSCRIBED, $at );
				}
			}
			return;
		}

		$audience = isset( $object['audience']['id'] ) ? (string) $object['audience']['id'] : '';
		$email    = isset( $object['contact']['email'] ) ? (string) $object['contact']['email'] : '';
		if ( self::audience() !== $audience ) {
			return;
		}
		if ( 'subscriber.deleted' === $type ) {
			self::record( $email, '', $at );
			return;
		}
		self::record( $email, ! empty( $object['subscribed'] ) ? self::SUBSCRIBED : self::UNSUBSCRIBED, $at );
	}

	/**
	 * The newsletter box under My Account > Account details.
	 *
	 * @return void
	 */
	public static function account_field() {
		$checked = self::SUBSCRIBED === self::state_of_user( get_current_user_id() );
		?>
		<fieldset class="emailit-account-consent">
			<legend><?php esc_html_e( 'Email preferences', 'emailit' ); ?></legend>
			<p class="woocommerce-form-row form-row form-row-wide">
				<label class="woocommerce-form__label woocommerce-form__label-for-checkbox">
					<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox" name="emailit_marketing" value="1" <?php checked( $checked ); ?> />
					<span><?php echo esc_html( WooCommerce::optin_label() ); ?></span>
				</label>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Save the box from My Account.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function save_account( $user_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the save_account_details nonce before this hook.
		$wanted = ! empty( $_POST['emailit_marketing'] ) ? self::SUBSCRIBED : self::UNSUBSCRIBED;
		$user   = get_userdata( $user_id );
		if ( ! $user || self::state_of_user( $user_id ) === $wanted ) {
			return;
		}
		update_user_meta( $user_id, self::META, $wanted );
		update_user_meta( $user_id, self::META_AT, time() );
		Jobs::add(
			'wc_consent',
			array(
				'email'      => $user->user_email,
				'subscribe'  => self::SUBSCRIBED === $wanted,
				'first_name' => (string) $user->first_name,
				'last_name'  => (string) $user->last_name,
			),
			'consent:' . $user_id
		);
		/** This action is documented in includes/integrations/class-woocommerce-consent.php */
		do_action( 'emailit_marketing_consent_changed', $user_id, $wanted, $user->user_email );
	}

	/**
	 * Job: subscribe or unsubscribe the customer in the shop's audience.
	 *
	 * @param array<string, mixed> $payload email, subscribe, first_name, last_name.
	 * @return Send_Error|null
	 */
	public static function job_push( array $payload ) {
		$audience = self::audience();
		$email    = isset( $payload['email'] ) ? strtolower( (string) $payload['email'] ) : '';
		if ( '' === $audience || ! is_email( $email ) ) {
			return null;
		}
		$path     = 'audiences/' . rawurlencode( $audience ) . '/subscribers/' . rawurlencode( $email );
		$response = Api::post( $path, array( 'subscribed' => ! empty( $payload['subscribe'] ) ) );
		if ( $response->ok() ) {
			return null;
		}
		if ( 404 !== $response->status ) {
			return Send_Error::from_api( $response );
		}
		if ( empty( $payload['subscribe'] ) ) {
			// Not in the audience, so not subscribed: nothing to do.
			return null;
		}
		$body = array( 'email' => $email );
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			if ( ! empty( $payload[ $field ] ) ) {
				$body[ $field ] = (string) $payload[ $field ];
			}
		}
		$added = Api::post( 'audiences/' . rawurlencode( $audience ) . '/subscribers', $body );
		return $added->ok() || 409 === $added->status ? null : Send_Error::from_api( $added );
	}

	/**
	 * Users screen column.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function users_column( $columns ) {
		$columns['emailit_marketing'] = __( 'Newsletter', 'emailit' );
		return $columns;
	}

	/**
	 * Users screen column value.
	 *
	 * @param string $output      Output.
	 * @param string $column_name Column.
	 * @param int    $user_id     User ID.
	 * @return string
	 */
	public static function users_column_value( $output, $column_name, $user_id ) {
		if ( 'emailit_marketing' !== $column_name ) {
			return $output;
		}
		return esc_html( self::label( self::state_of_user( $user_id ) ) );
	}

	/**
	 * Readable state.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function label( $state ) {
		if ( self::SUBSCRIBED === $state ) {
			return __( 'Subscribed', 'emailit' );
		}
		if ( self::UNSUBSCRIBED === $state ) {
			return __( 'Unsubscribed', 'emailit' );
		}
		return '—';
	}

	/**
	 * Consent on the user profile screen (read-only: customers change it themselves).
	 *
	 * @param \WP_User $user User.
	 * @return void
	 */
	public static function profile_section( $user ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$at = (int) get_user_meta( $user->ID, self::META_AT, true );
		?>
		<h2><?php esc_html_e( 'Emailit', 'emailit' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Newsletter', 'emailit' ); ?></th>
				<td>
					<?php echo esc_html( self::label( self::state_of_user( $user->ID ) ) ); ?>
					<?php if ( $at ) : ?>
						<span class="description">
							<?php
							/* translators: %s: date. */
							echo esc_html( sprintf( __( 'since %s', 'emailit' ), wp_date( get_option( 'date_format' ), $at ) ) );
							?>
						</span>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Kept in sync with the shop\'s audience in Emailit. Customers change it at checkout, under My Account, or with the unsubscribe link in any email.', 'emailit' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Consent on the order screen.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function order_note( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$lines = array();
		if ( WooCommerce::opted_in( $order ) ) {
			$lines[] = __( 'Ticked the newsletter box at checkout.', 'emailit' );
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id && '' !== self::state_of_user( $user_id ) ) {
			/* translators: %s: Subscribed or Unsubscribed. */
			$lines[] = sprintf( __( 'Newsletter now: %s', 'emailit' ), self::label( self::state_of_user( $user_id ) ) );
		}
		if ( $lines ) {
			echo '<p><strong>' . esc_html__( 'Emailit', 'emailit' ) . '</strong><br />' . esc_html( implode( ' ', $lines ) ) . '</p>';
		}
	}
}
