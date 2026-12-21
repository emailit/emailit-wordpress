<?php
/**
 * An email as WordPress built it.
 *
 * @package Emailit
 */

namespace Emailit\WordPress;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's properties are CamelCase.

defined( 'ABSPATH' ) || exit;

/**
 * A finished email, captured from PHPMailer after wp_mail() and every
 * filter and phpmailer_init hook had their say.
 *
 * Plugins often add filters such as wp_mail_content_type only for the moment
 * they call wp_mail() (WooCommerce does), so a queued email keeps this finished
 * result, not wp_mail()'s arguments. Attachments are kept when the email is
 * queued, because plugins often delete the files right after wp_mail() returns.
 *
 * A kept attachment is stored base64 encoded, under a random name ending in
 * .b64, in uploads/emailit/, so a stored file can never run as code.
 */
final class Message {

	const META_HEADER = 'x-emailit-meta-';

	/**
	 * Serializable data.
	 *
	 * @var array<string, mixed>
	 */
	public $data = array();

	/**
	 * Capture the email a PHPMailer instance is about to send.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
	 * @return self
	 */
	public static function capture( $mailer ) {
		$list = static function ( array $addresses ) {
			$out = array();
			foreach ( $addresses as $address ) {
				$out[] = array( (string) $address[0], isset( $address[1] ) ? (string) $address[1] : '' );
			}
			return $out;
		};

		$headers = array();
		$meta    = array();
		foreach ( $mailer->getCustomHeaders() as $header ) {
			$name  = (string) $header[0];
			$value = trim( (string) $header[1] );
			// X-Emailit-Meta-<Key>: value becomes metadata on the Emailit email.
			if ( 0 === stripos( $name, self::META_HEADER ) ) {
				$key = self::meta_key( substr( $name, strlen( self::META_HEADER ) ) );
				if ( '' !== $key ) {
					$meta[ $key ] = $value;
				}
				continue;
			}
			$headers[] = array( $name, $value );
		}

		$attachments = array();
		foreach ( $mailer->getAttachments() as $a ) {
			// PHPMailer: 0 path or content, 1 filename, 2 name, 3 encoding, 4 type, 5 is string, 6 disposition, 7 cid.
			$item = array(
				'name'        => (string) $a[2],
				'encoding'    => (string) $a[3],
				'type'        => (string) $a[4],
				'disposition' => (string) $a[6],
				'cid'         => (string) $a[7],
			);
			if ( ! empty( $a[5] ) ) {
				$item['content'] = base64_encode( (string) $a[0] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary attachment stored in JSON.
			} else {
				$item['path'] = (string) $a[0];
			}
			$attachments[] = $item;
		}

		$message       = new self();
		$message->data = array(
			'from'         => (string) $mailer->From,
			'from_name'    => (string) $mailer->FromName,
			'to'           => $list( $mailer->getToAddresses() ),
			'cc'           => $list( $mailer->getCcAddresses() ),
			'bcc'          => $list( $mailer->getBccAddresses() ),
			'reply_to'     => $list( array_values( $mailer->getReplyToAddresses() ) ),
			'subject'      => (string) $mailer->Subject,
			'body'         => (string) $mailer->Body,
			'alt_body'     => (string) $mailer->AltBody,
			'content_type' => (string) $mailer->ContentType,
			'charset'      => (string) $mailer->CharSet,
			'headers'      => $headers,
			'attachments'  => $attachments,
			'meta'         => $meta,
			'source'       => '',
		);
		return $message;
	}

	/**
	 * Normalize a metadata key: lowercase letters, digits and underscores.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function meta_key( $key ) {
		return trim( (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( $key ) ), '_' );
	}

	/**
	 * A field with a default.
	 *
	 * @param string $key     Field.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public function get( $key, $fallback = '' ) {
		return isset( $this->data[ $key ] ) ? $this->data[ $key ] : $fallback;
	}

	/**
	 * Whether the body is HTML.
	 *
	 * @return bool
	 */
	public function is_html() {
		$type = strtolower( (string) $this->get( 'content_type', 'text/plain' ) );
		if ( 'text/html' === $type ) {
			return true;
		}
		if ( 0 === strpos( $type, 'multipart/' ) ) {
			return (bool) preg_match( '/<(html|body|p|div|table|br|a)\b/i', (string) $this->get( 'body' ) );
		}
		return false;
	}

	/**
	 * Keep attachment files until the email is sent: their content is stored base64 encoded in the plugin's folder.
	 *
	 * @return void
	 */
	public function persist_files() {
		foreach ( (array) $this->get( 'attachments', array() ) as $i => $a ) {
			if ( empty( $a['path'] ) ) {
				continue;
			}
			$stored = self::store( (string) $a['path'] );
			if ( '' === $stored ) {
				unset( $this->data['attachments'][ $i ] );
				continue;
			}
			// A raw copy that 2.0 or older queued becomes an encoded one.
			if ( self::is_legacy_copy( (string) $a['path'] ) ) {
				wp_delete_file( $a['path'] );
			}
			unset( $this->data['attachments'][ $i ]['path'] );
			$this->data['attachments'][ $i ]['stored'] = $stored;
		}
		$this->data['attachments'] = array_values( (array) $this->get( 'attachments', array() ) );
	}

	/**
	 * Delete the stored attachments.
	 *
	 * @return void
	 */
	public function delete_files() {
		foreach ( (array) $this->get( 'attachments', array() ) as $a ) {
			$file = '';
			if ( ! empty( $a['stored'] ) ) {
				$file = self::stored_path( (string) $a['stored'] );
			} elseif ( ! empty( $a['path'] ) && self::is_legacy_copy( (string) $a['path'] ) ) {
				$file = (string) $a['path'];
			}
			if ( '' !== $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Whether an attachment still has content to send: its own, a stored copy or the original file.
	 *
	 * @param array<string, mixed> $a Captured attachment.
	 * @return bool
	 */
	public static function has_content( array $a ) {
		return isset( $a['content'] ) || ! empty( $a['stored'] ) || ! empty( $a['path'] );
	}

	/**
	 * An attachment's content, base64 encoded.
	 *
	 * @param array<string, mixed> $a Captured attachment.
	 * @return string|null Null when the file is gone or unreadable.
	 */
	public static function base64( array $a ) {
		if ( isset( $a['content'] ) ) {
			return (string) $a['content'];
		}
		$file = ! empty( $a['stored'] ) ? self::stored_path( (string) $a['stored'] ) : ( ! empty( $a['path'] ) ? (string) $a['path'] : '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			return null;
		}
		$raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
		if ( false === $raw ) {
			return null;
		}
		return ! empty( $a['stored'] ) ? $raw : base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Attachments are sent base64 encoded.
	}

	/**
	 * Store a file's content base64 encoded, under a random name.
	 *
	 * @param string $path Source file.
	 * @return string The stored file's name, or '' if it couldn't be stored.
	 */
	private static function store( $path ) {
		$dir = self::storage_dir();
		if ( '' === $dir || '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
		if ( false === $raw ) {
			return '';
		}
		$name = wp_generate_password( 32, false ) . '.b64';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoded, so the stored file is never executable.
		return false !== file_put_contents( $dir . '/' . $name, base64_encode( $raw ) ) ? $name : '';
	}

	/**
	 * The full path of a stored attachment.
	 *
	 * @param string $name Stored file name.
	 * @return string '' when the name isn't one the plugin gives.
	 */
	private static function stored_path( $name ) {
		$dir = self::storage_dir();
		return '' !== $dir && preg_match( '/^[A-Za-z0-9]{32}\.b64$/', $name ) ? $dir . '/' . $name : '';
	}

	/**
	 * Whether a path is a raw attachment copy that version 2.0 or older made in uploads/emailit-queue.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_legacy_copy( $path ) {
		$dir = self::legacy_dir();
		return '' !== $dir && 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $dir ) ) );
	}

	/**
	 * The folder where version 2.0 and older copied attachments.
	 *
	 * @return string
	 */
	public static function legacy_dir() {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? trailingslashit( $uploads['basedir'] ) . 'emailit-queue' : '';
	}

	/**
	 * Remove the folder version 2.0 and older used, once nothing in it is waiting to be sent.
	 *
	 * @return void
	 */
	public static function remove_legacy_dir() {
		$dir = self::legacy_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$files = array_diff( (array) scandir( $dir ), array( '.', '..', '.htaccess', 'index.php' ) );
		if ( $files ) {
			return;
		}
		wp_delete_file( $dir . '/.htaccess' );
		wp_delete_file( $dir . '/index.php' );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder the plugin created.
	}

	/**
	 * A copy without attachment contents, for the log.
	 *
	 * @return self
	 */
	public function without_attachments() {
		$copy = new self();

		$copy->data = $this->data;
		foreach ( (array) $copy->get( 'attachments', array() ) as $i => $a ) {
			$copy->data['attachments'][ $i ] = array(
				'name' => isset( $a['name'] ) ? $a['name'] : '',
				'type' => isset( $a['type'] ) ? $a['type'] : '',
			);
		}
		return $copy;
	}

	/**
	 * The plugin's folder in uploads, for stored attachments. It's created with an index file and a
	 * .htaccess that denies web access.
	 *
	 * @return string
	 */
	public static function storage_dir() {
		static $dir = null;
		if ( null !== $dir ) {
			return $dir;
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			$dir = '';
			return $dir;
		}
		$path = trailingslashit( $uploads['basedir'] ) . 'emailit';
		if ( ! is_dir( $path ) ) {
			if ( ! wp_mkdir_p( $path ) ) {
				$dir = '';
				return $dir;
			}
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static files written once.
			file_put_contents( $path . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
			file_put_contents( $path . '/index.php', "<?php\n// Silence is golden.\n" );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$dir = $path;
		return $dir;
	}

	/**
	 * Load the email into a PHPMailer instance (for SMTP).
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
	 * @return void
	 * @throws \PHPMailer\PHPMailer\Exception When an address or attachment is invalid.
	 */
	public function apply_to( $mailer ) {
		$mailer->clearAllRecipients();
		$mailer->clearAttachments();
		$mailer->clearCustomHeaders();
		$mailer->clearReplyTos();

		$mailer->setFrom( (string) $this->get( 'from' ), (string) $this->get( 'from_name' ), false );
		$mailer->Sender = '';
		foreach ( (array) $this->get( 'to', array() ) as $a ) {
			$mailer->addAddress( $a[0], $a[1] );
		}
		foreach ( (array) $this->get( 'cc', array() ) as $a ) {
			$mailer->addCC( $a[0], $a[1] );
		}
		foreach ( (array) $this->get( 'bcc', array() ) as $a ) {
			$mailer->addBCC( $a[0], $a[1] );
		}
		foreach ( (array) $this->get( 'reply_to', array() ) as $a ) {
			$mailer->addReplyTo( $a[0], $a[1] );
		}
		$mailer->Subject     = (string) $this->get( 'subject' );
		$mailer->Body        = (string) $this->get( 'body' );
		$mailer->AltBody     = (string) $this->get( 'alt_body' );
		$mailer->ContentType = (string) $this->get( 'content_type', 'text/plain' );
		$mailer->CharSet     = (string) $this->get( 'charset', 'UTF-8' );
		foreach ( (array) $this->get( 'headers', array() ) as $h ) {
			$mailer->addCustomHeader( $h[0], $h[1] );
		}
		foreach ( (array) $this->get( 'attachments', array() ) as $a ) {
			$inline = 'inline' === $a['disposition'] && '' !== $a['cid'];
			if ( isset( $a['content'] ) || ! empty( $a['stored'] ) ) {
				$encoded = self::base64( $a );
				if ( null === $encoded ) {
					continue;
				}
				$content = (string) base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Attachments are stored base64 encoded.
				if ( $inline ) {
					$mailer->addStringEmbeddedImage( $content, $a['cid'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				} else {
					$mailer->addStringAttachment( $content, $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				}
			} elseif ( ! empty( $a['path'] ) && is_readable( $a['path'] ) ) {
				if ( $inline ) {
					$mailer->addEmbeddedImage( $a['path'], $a['cid'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				} else {
					$mailer->addAttachment( $a['path'], $a['name'], $a['encoding'], $a['type'], $a['disposition'] );
				}
			}
		}
	}

	/**
	 * All recipients, lowercase.
	 *
	 * @return array<int, string>
	 */
	public function recipients() {
		$out = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			foreach ( (array) $this->get( $field, array() ) as $a ) {
				$out[] = strtolower( $a[0] );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Keep only some recipients.
	 *
	 * @param array<int, string> $keep Lowercase addresses.
	 * @return void
	 */
	public function only( array $keep ) {
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			$this->data[ $field ] = array_values(
				array_filter(
					(array) $this->get( $field, array() ),
					static function ( $a ) use ( $keep ) {
						return in_array( strtolower( $a[0] ), $keep, true );
					}
				)
			);
		}
	}

	/**
	 * Recipients for display.
	 *
	 * @return string
	 */
	public function to_display() {
		$list = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			foreach ( (array) $this->get( $field, array() ) as $a ) {
				$list[] = $a[0];
			}
		}
		return implode( ', ', $list );
	}

	/**
	 * JSON for storage. Text in a legacy charset is stored base64 encoded.
	 *
	 * @return string
	 */
	public function to_json() {
		$data = $this->data;
		foreach ( array( 'subject', 'body', 'alt_body', 'from_name' ) as $field ) {
			if ( isset( $data[ $field ] ) && '' !== $data[ $field ] && ! preg_match( '//u', $data[ $field ] ) ) {
				$data[ $field . '_b64' ] = base64_encode( $data[ $field ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Non-UTF-8 text stored in JSON.
				unset( $data[ $field ] );
			}
		}
		return (string) wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/**
	 * Restore from storage.
	 *
	 * @param string|null $json Stored JSON.
	 * @return self|null
	 */
	public static function from_json( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( array( 'subject', 'body', 'alt_body', 'from_name' ) as $field ) {
			if ( isset( $data[ $field . '_b64' ] ) ) {
				$data[ $field ] = (string) base64_decode( $data[ $field . '_b64' ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Non-UTF-8 text stored in JSON.
				unset( $data[ $field . '_b64' ] );
			}
		}
		$message       = new self();
		$message->data = $data;
		return $message;
	}
}
