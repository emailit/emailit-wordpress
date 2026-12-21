<?php
/**
 * Fluent Forms.
 *
 * @package Emailit
 */

namespace Emailit\WordPress\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Fluent Forms submissions.
 */
final class Fluent_Forms extends Form_Integration {

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'fluentforms';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name() {
		return 'Fluent Forms';
	}

	/**
	 * Whether it's active.
	 *
	 * @return bool
	 */
	public function is_available() {
		return defined( 'FLUENTFORM_VERSION' ) || defined( 'FLUENTFORM' );
	}

	/**
	 * Hook submissions.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'fluentform/submission_inserted', array( $this, 'submitted' ), 20, 3 );
	}

	/**
	 * Forms.
	 *
	 * @return array<string, string>
	 */
	public function forms() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'fluentform_forms' );
		$forms = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fluent Forms' own table; no public listing function.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", 'published', 100 ) ) as $row ) {
			$forms[ (string) $row->id ] = (string) $row->title;
		}
		return $forms;
	}

	/**
	 * A form was submitted.
	 *
	 * @param int                  $entry_id  Entry ID.
	 * @param array<string, mixed> $form_data Posted data.
	 * @param object               $form      Form.
	 * @return void
	 */
	public function submitted( $entry_id, $form_data, $form ) {
		unset( $entry_id );
		// Posted data has no field types: they come from the form's definition.
		$inputs = self::inputs( $form );
		$out    = array();
		foreach ( (array) $form_data as $key => $value ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, '_' ) ) {
				continue;
			}
			$type  = isset( $inputs[ $key ] ) ? $inputs[ $key ]['type'] : '';
			$label = isset( $inputs[ $key ] ) ? $inputs[ $key ]['label'] : '';
			if ( is_array( $value ) && ( isset( $value['first_name'] ) || isset( $value['last_name'] ) ) ) {
				$value = array(
					'first' => isset( $value['first_name'] ) ? (string) $value['first_name'] : '',
					'last'  => isset( $value['last_name'] ) ? (string) $value['last_name'] : '',
				);
				$type  = 'name';
			} elseif ( 'checkbox' === $type || ( '' === $type && preg_match( '/terms|gdpr|consent|newsletter|subscribe/i', $key ) ) ) {
				$type = 'checkbox';
				// A ticked single box posts "on": use its label, so the consent check can read it.
				if ( $value && ! is_array( $value ) && in_array( strtolower( (string) $value ), array( 'on', 'yes', '1', 'true' ), true ) ) {
					$value = '' !== $label ? $label : $key;
				}
			}
			$out[] = self::field( $key, $label, $type, $value );
		}
		$this->handle( isset( $form->id ) ? (string) $form->id : '', isset( $form->title ) ? (string) $form->title : '', $out );
	}

	/**
	 * The form's inputs by name, with their type and label, from its definition.
	 *
	 * @param object $form Form.
	 * @return array<string, array{type: string, label: string}>
	 */
	private static function inputs( $form ) {
		$fields = isset( $form->form_fields ) ? $form->form_fields : '';
		$data   = is_string( $fields ) ? json_decode( $fields, true ) : json_decode( (string) wp_json_encode( $fields ), true );
		$out    = array();
		if ( is_array( $data ) ) {
			self::collect( $data, $out );
		}
		return $out;
	}

	/**
	 * Collect inputs from a part of the form definition, including those inside containers.
	 *
	 * @param array<mixed>                                      $node Part of the definition.
	 * @param array<string, array{type: string, label: string}> $out  Inputs found so far.
	 * @return void
	 */
	private static function collect( array $node, array &$out ) {
		if ( isset( $node['element'], $node['attributes']['name'] ) && is_string( $node['element'] ) && is_scalar( $node['attributes']['name'] ) ) {
			$element = $node['element'];
			$types   = array(
				'input_password'      => 'password',
				'input_file'          => 'file',
				'input_image'         => 'file',
				'input_hidden'        => 'hidden',
				'recaptcha'           => 'captcha',
				'hcaptcha'            => 'captcha',
				'turnstile'           => 'captcha',
				'input_email'         => 'email',
				'input_name'          => 'name',
				'input_checkbox'      => 'checkbox',
				'terms_and_condition' => 'checkbox',
				'gdpr_agreement'      => 'checkbox',
			);

			$out[ (string) $node['attributes']['name'] ] = array(
				'type'  => isset( $types[ $element ] ) ? $types[ $element ] : $element,
				'label' => isset( $node['settings']['label'] ) && is_scalar( $node['settings']['label'] ) ? trim( wp_strip_all_tags( (string) $node['settings']['label'] ) ) : '',
			);
		}
		foreach ( $node as $child ) {
			if ( is_array( $child ) ) {
				self::collect( $child, $out );
			}
		}
	}
}
