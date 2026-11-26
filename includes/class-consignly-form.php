<?php
/**
 * Quote form engine.
 *
 * The form is data-driven. A "schema" describes steps and fields; the free plugin ships a default
 * schema and extensions (for example a form builder add-on) can replace it with the
 * `consignly_quote_form_schema` filter. Rendering, validation, conditional logic and storage all
 * work from the schema, so any schema that passes through normalize() is safe to use.
 *
 * Schema shape:
 *
 *   array(
 *     'steps'  => array( array( 'id' => 'route', 'title' => 'Route & service' ), ... ),
 *     'fields' => array(
 *       array(
 *         'key'          => 'origin',          // a-z 0-9 _ - ; unique
 *         'type'         => 'text',            // see field_types()
 *         'label'        => 'Pickup location',
 *         'step'         => 'route',           // a step id
 *         'required'     => true,
 *         'width'        => 'full',            // full | half | third
 *         'placeholder'  => '',
 *         'help'         => '',
 *         'default'      => '',
 *         'options'      => array( 'value' => 'Label' ), // select / radio / checkboxes
 *         'min' => null, 'max' => null, 'step_size' => null, 'maxlength' => 0, // number / text
 *         'autocomplete' => '',
 *         'content'      => '',                // for type "content"
 *         'conditions'   => array(
 *           'action'   => 'show',              // show | hide
 *           'relation' => 'all',               // all | any
 *           'rules'    => array( array( 'field' => 'cargo_type', 'op' => 'is', 'value' => 'hazardous' ) ),
 *         ),
 *       ),
 *     ),
 *   )
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value in this file is escaped where the markup is built (esc_* / attrs()).

class Consignly_Form {

	/** @var array|null Per-request schema cache. */
	private static $schema = null;

	/* --------------------------------------------------------------- Definitions */

	/**
	 * Keys that map to real columns in the quotes table. Any other field is stored in the
	 * `extra` column together with its label, so custom fields survive form changes.
	 *
	 * @return string[]
	 */
	public static function core_columns() {
		return array( 'service', 'cargo_type', 'origin', 'destination', 'ready_date', 'pieces', 'weight', 'length', 'width', 'height', 'special', 'message', 'name', 'company', 'email', 'phone' );
	}

	public static function field_types() {
		return array(
			'text'       => __( 'Text', 'exzalted-freight-tracking' ),
			'email'      => __( 'Email', 'exzalted-freight-tracking' ),
			'tel'        => __( 'Phone', 'exzalted-freight-tracking' ),
			'url'        => __( 'URL', 'exzalted-freight-tracking' ),
			'number'     => __( 'Number', 'exzalted-freight-tracking' ),
			'date'       => __( 'Date', 'exzalted-freight-tracking' ),
			'textarea'   => __( 'Paragraph text', 'exzalted-freight-tracking' ),
			'select'     => __( 'Dropdown', 'exzalted-freight-tracking' ),
			'radio'      => __( 'Radio buttons', 'exzalted-freight-tracking' ),
			'checkbox'   => __( 'Single checkbox', 'exzalted-freight-tracking' ),
			'checkboxes' => __( 'Checkbox group', 'exzalted-freight-tracking' ),
			'content'    => __( 'Static text (no input)', 'exzalted-freight-tracking' ),
		);
	}

	public static function condition_operators() {
		return array(
			'is'           => __( 'is', 'exzalted-freight-tracking' ),
			'is_not'       => __( 'is not', 'exzalted-freight-tracking' ),
			'contains'     => __( 'contains', 'exzalted-freight-tracking' ),
			'not_contains' => __( 'does not contain', 'exzalted-freight-tracking' ),
			'gt'           => __( 'is greater than', 'exzalted-freight-tracking' ),
			'lt'           => __( 'is less than', 'exzalted-freight-tracking' ),
			'empty'        => __( 'is empty', 'exzalted-freight-tracking' ),
			'not_empty'    => __( 'is not empty', 'exzalted-freight-tracking' ),
		);
	}

	/**
	 * Add-ons that manage the form can describe themselves here so the free settings page can link to them.
	 *
	 * @return array { id, label, manage_url }
	 */
	public static function manager() {
		return apply_filters(
			'consignly_form_manager',
			array(
				'id'         => 'default',
				'label'      => __( 'the built-in default form', 'exzalted-freight-tracking' ),
				'manage_url' => '',
			)
		);
	}

	/**
	 * The default schema (what the free plugin ships).
	 *
	 * @return array
	 */
	public static function default_schema() {
		$services = array();
		foreach ( Consignly_Settings::services() as $slug => $s ) {
			$services[ $slug ] = $s['label'];
		}

		return array(
			'steps'  => array(
				array(
					'id'    => 'route',
					'title' => __( 'Route & service', 'exzalted-freight-tracking' ),
				),
				array(
					'id'    => 'cargo',
					'title' => __( 'Cargo details', 'exzalted-freight-tracking' ),
				),
				array(
					'id'    => 'contact',
					'title' => __( 'Your details', 'exzalted-freight-tracking' ),
				),
			),
			'fields' => array(
				array(
					'key'         => 'service',
					'type'        => 'select',
					'label'       => __( 'Service', 'exzalted-freight-tracking' ),
					'step'        => 'route',
					'required'    => true,
					'options'     => $services,
					'placeholder' => __( 'Select a service', 'exzalted-freight-tracking' ),
				),
				array(
					'key'          => 'origin',
					'type'         => 'text',
					'label'        => __( 'Pickup location', 'exzalted-freight-tracking' ),
					'step'         => 'route',
					'required'     => true,
					'width'        => 'half',
					'maxlength'    => 255,
				),
				array(
					'key'       => 'destination',
					'type'      => 'text',
					'label'     => __( 'Delivery location', 'exzalted-freight-tracking' ),
					'step'      => 'route',
					'required'  => true,
					'width'     => 'half',
					'maxlength' => 255,
				),
				array(
					'key'   => 'ready_date',
					'type'  => 'date',
					'label' => __( 'Cargo ready date', 'exzalted-freight-tracking' ),
					'step'  => 'route',
				),
				array(
					'key'      => 'cargo_type',
					'type'     => 'select',
					'label'    => __( 'Cargo type', 'exzalted-freight-tracking' ),
					'step'     => 'cargo',
					'required' => true,
					'options'  => Consignly_Quotes::cargo_types(),
					'default'  => 'general',
				),
				array(
					'key'     => 'pieces',
					'type'    => 'number',
					'label'   => __( 'Pieces', 'exzalted-freight-tracking' ),
					'step'    => 'cargo',
					'width'   => 'half',
					'min'     => 1,
					'max'     => 100000,
					'default' => '1',
				),
				array(
					'key'       => 'weight',
					'type'      => 'number',
					'label'     => __( 'Total weight (kg)', 'exzalted-freight-tracking' ),
					'step'      => 'cargo',
					'width'     => 'half',
					'min'       => 0,
					'max'       => 1000000,
					'step_size' => '0.01',
				),
				array(
					'key'       => 'length',
					'type'      => 'number',
					'label'     => __( 'Length (cm)', 'exzalted-freight-tracking' ),
					'step'      => 'cargo',
					'width'     => 'third',
					'min'       => 0,
					'max'       => 100000,
					'step_size' => '0.01',
				),
				array(
					'key'       => 'width',
					'type'      => 'number',
					'label'     => __( 'Width (cm)', 'exzalted-freight-tracking' ),
					'step'      => 'cargo',
					'width'     => 'third',
					'min'       => 0,
					'max'       => 100000,
					'step_size' => '0.01',
				),
				array(
					'key'       => 'height',
					'type'      => 'number',
					'label'     => __( 'Height (cm)', 'exzalted-freight-tracking' ),
					'step'      => 'cargo',
					'width'     => 'third',
					'min'       => 0,
					'max'       => 100000,
					'step_size' => '0.01',
				),
				array(
					'key'        => 'special',
					'type'       => 'textarea',
					'label'      => __( 'Special handling (UN number / class, or temperature range)', 'exzalted-freight-tracking' ),
					'step'       => 'cargo',
					'maxlength'  => 1000,
					'conditions' => array(
						'action'   => 'show',
						'relation' => 'any',
						'rules'    => array(
							array(
								'field' => 'cargo_type',
								'op'    => 'is',
								'value' => 'hazardous',
							),
							array(
								'field' => 'cargo_type',
								'op'    => 'is',
								'value' => 'perishable',
							),
						),
					),
				),
				array(
					'key'       => 'message',
					'type'      => 'textarea',
					'label'     => __( 'Anything else we should know?', 'exzalted-freight-tracking' ),
					'step'      => 'cargo',
					'maxlength' => 3000,
				),
				array(
					'key'          => 'name',
					'type'         => 'text',
					'label'        => __( 'Name', 'exzalted-freight-tracking' ),
					'step'         => 'contact',
					'required'     => true,
					'maxlength'    => 190,
					'autocomplete' => 'name',
				),
				array(
					'key'          => 'company',
					'type'         => 'text',
					'label'        => __( 'Company', 'exzalted-freight-tracking' ),
					'step'         => 'contact',
					'maxlength'    => 190,
					'autocomplete' => 'organization',
				),
				array(
					'key'          => 'email',
					'type'         => 'email',
					'label'        => __( 'Email', 'exzalted-freight-tracking' ),
					'step'         => 'contact',
					'required'     => true,
					'width'        => 'half',
					'maxlength'    => 190,
					'autocomplete' => 'email',
				),
				array(
					'key'          => 'phone',
					'type'         => 'tel',
					'label'        => __( 'Phone', 'exzalted-freight-tracking' ),
					'step'         => 'contact',
					'width'        => 'half',
					'maxlength'    => 50,
					'autocomplete' => 'tel',
				),
				array(
					'key'      => 'consent',
					'type'     => 'checkbox',
					'label'    => (string) Consignly_Settings::get( 'consent_text' ),
					'step'     => 'contact',
					'required' => true,
				),
			),
		);
	}

	/**
	 * The active, normalized schema.
	 *
	 * @return array
	 */
	public static function get_schema() {
		if ( null === self::$schema ) {
			/**
			 * Filter the quote form schema. Return a schema array (see class docblock).
			 *
			 * @param array $schema Default schema.
			 */
			$schema       = apply_filters( 'consignly_quote_form_schema', self::default_schema() );
			self::$schema = self::normalize( is_array( $schema ) ? $schema : array() );
		}
		return self::$schema;
	}

	/* ------------------------------------------------------------- Normalization */

	/**
	 * Make any schema safe: sanitize keys, drop invalid items, fill defaults.
	 * Public so add-ons can validate a schema before saving it.
	 *
	 * @param array $schema Raw schema.
	 * @return array
	 */
	public static function normalize( $schema ) {
		$steps = array();
		if ( ! empty( $schema['steps'] ) && is_array( $schema['steps'] ) ) {
			foreach ( $schema['steps'] as $step ) {
				if ( ! is_array( $step ) ) {
					continue;
				}
				$id = sanitize_key( isset( $step['id'] ) ? $step['id'] : '' );
				if ( '' === $id || isset( $steps[ $id ] ) ) {
					continue;
				}
				$title        = isset( $step['title'] ) ? sanitize_text_field( $step['title'] ) : '';
				$steps[ $id ] = array(
					'id'    => $id,
					'title' => '' !== $title ? $title : $id,
				);
			}
		}
		if ( ! $steps ) {
			$steps['main'] = array(
				'id'    => 'main',
				'title' => __( 'Request a quote', 'exzalted-freight-tracking' ),
			);
		}
		$first_step = (string) key( $steps );

		$types  = array_keys( self::field_types() );
		$fields = array();
		if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $f ) {
				if ( ! is_array( $f ) ) {
					continue;
				}
				$key = sanitize_key( isset( $f['key'] ) ? $f['key'] : '' );
				if ( '' === $key || isset( $fields[ $key ] ) ) {
					continue;
				}
				$type = isset( $f['type'] ) && in_array( $f['type'], $types, true ) ? $f['type'] : 'text';
				$step = isset( $f['step'] ) ? sanitize_key( $f['step'] ) : '';
				$wid  = isset( $f['width'] ) ? sanitize_key( $f['width'] ) : 'full';

				$fields[ $key ] = array(
					'key'          => $key,
					'type'         => $type,
					'label'        => isset( $f['label'] ) ? sanitize_text_field( $f['label'] ) : $key,
					'step'         => isset( $steps[ $step ] ) ? $step : $first_step,
					'required'     => ! empty( $f['required'] ) && 'content' !== $type,
					'width'        => in_array( $wid, array( 'full', 'half', 'third' ), true ) ? $wid : 'full',
					'placeholder'  => isset( $f['placeholder'] ) ? sanitize_text_field( $f['placeholder'] ) : '',
					'help'         => isset( $f['help'] ) ? sanitize_text_field( $f['help'] ) : '',
					'default'      => isset( $f['default'] ) ? ( is_array( $f['default'] ) ? array_map( 'sanitize_text_field', $f['default'] ) : sanitize_text_field( (string) $f['default'] ) ) : '',
					'options'      => self::normalize_options( isset( $f['options'] ) ? $f['options'] : array() ),
					'min'          => ( isset( $f['min'] ) && is_numeric( $f['min'] ) ) ? (float) $f['min'] : null,
					'max'          => ( isset( $f['max'] ) && is_numeric( $f['max'] ) ) ? (float) $f['max'] : null,
					'step_size'    => ( isset( $f['step_size'] ) && is_numeric( $f['step_size'] ) ) ? (string) $f['step_size'] : '',
					'maxlength'    => isset( $f['maxlength'] ) ? max( 0, min( 5000, absint( $f['maxlength'] ) ) ) : 0,
					'autocomplete' => isset( $f['autocomplete'] ) ? sanitize_key( $f['autocomplete'] ) : '',
					'content'      => isset( $f['content'] ) ? wp_kses_post( $f['content'] ) : '',
					'conditions'   => array(),
				);

				if ( ! empty( $f['conditions'] ) && is_array( $f['conditions'] ) ) {
					$fields[ $key ]['conditions'] = self::normalize_conditions( $f['conditions'], $key );
				}
			}
		}

		return array(
			'steps'  => array_values( $steps ),
			'fields' => array_values( $fields ),
		);
	}

	private static function normalize_options( $options ) {
		$out = array();
		if ( ! is_array( $options ) ) {
			return $out;
		}
		foreach ( $options as $value => $label ) {
			if ( is_array( $label ) ) { // List form: array( array( 'value' => 'a', 'label' => 'A' ) ).
				$value = isset( $label['value'] ) ? $label['value'] : '';
				$label = isset( $label['label'] ) ? $label['label'] : $value;
			}
			$value = sanitize_text_field( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			$out[ $value ] = sanitize_text_field( (string) $label );
		}
		return $out;
	}

	private static function normalize_conditions( $c, $own_key ) {
		$ops   = array_keys( self::condition_operators() );
		$rules = array();
		if ( ! empty( $c['rules'] ) && is_array( $c['rules'] ) ) {
			foreach ( $c['rules'] as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$field = sanitize_key( isset( $rule['field'] ) ? $rule['field'] : '' );
				$op    = isset( $rule['op'] ) ? sanitize_key( $rule['op'] ) : '';
				if ( '' === $field || $field === $own_key || ! in_array( $op, $ops, true ) ) {
					continue;
				}
				$rules[] = array(
					'field' => $field,
					'op'    => $op,
					'value' => isset( $rule['value'] ) ? sanitize_text_field( (string) $rule['value'] ) : '',
				);
			}
		}
		if ( ! $rules ) {
			return array();
		}
		return array(
			'action'   => ( isset( $c['action'] ) && 'hide' === $c['action'] ) ? 'hide' : 'show',
			'relation' => ( isset( $c['relation'] ) && 'any' === $c['relation'] ) ? 'any' : 'all',
			'rules'    => $rules,
		);
	}

	/* ----------------------------------------------------------- Conditional logic */

	private static function lower( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s ) : strtolower( (string) $s );
	}

	/**
	 * Evaluate one rule. Must stay in sync with test() in assets/js/quote.js.
	 *
	 * @param array        $rule  Rule.
	 * @param string|array $value Current value of the referenced field.
	 * @return bool
	 */
	public static function test_rule( $rule, $value ) {
		$target = (string) $rule['value'];
		$is_arr = is_array( $value );

		switch ( $rule['op'] ) {
			case 'is':
				if ( $is_arr ) {
					return in_array( $target, array_map( 'strval', $value ), true );
				}
				if ( '' !== (string) $value && '' !== $target && is_numeric( $value ) && is_numeric( $target ) ) {
					return (float) $value === (float) $target;
				}
				return (string) $value === $target;
			case 'is_not':
				return ! self::test_rule(
					array(
						'op'    => 'is',
						'value' => $target,
					),
					$value
				);
			case 'contains':
				if ( $is_arr ) {
					return in_array( $target, array_map( 'strval', $value ), true );
				}
				return false !== strpos( self::lower( $value ), self::lower( $target ) );
			case 'not_contains':
				return ! self::test_rule(
					array(
						'op'    => 'contains',
						'value' => $target,
					),
					$value
				);
			case 'gt':
				return ! $is_arr && is_numeric( $value ) && is_numeric( $target ) && (float) $value > (float) $target;
			case 'lt':
				return ! $is_arr && is_numeric( $value ) && is_numeric( $target ) && (float) $value < (float) $target;
			case 'empty':
				return $is_arr ? ! $value : '' === trim( (string) $value );
			case 'not_empty':
				return $is_arr ? (bool) $value : '' !== trim( (string) $value );
		}
		return false;
	}

	/**
	 * Is a field visible, given the current (effective) values of the other fields?
	 */
	public static function is_visible( $field, $effective ) {
		$c = $field['conditions'];
		if ( empty( $c ) || empty( $c['rules'] ) ) {
			return true;
		}
		$results = array();
		foreach ( $c['rules'] as $rule ) {
			$value     = isset( $effective[ $rule['field'] ] ) ? $effective[ $rule['field'] ] : '';
			$results[] = self::test_rule( $rule, $value );
		}
		$met = ( 'any' === $c['relation'] ) ? in_array( true, $results, true ) : ! in_array( false, $results, true );
		return ( 'hide' === $c['action'] ) ? ! $met : $met;
	}

	/* ------------------------------------------------------------------ Sanitizing */

	private static function empty_value( $field ) {
		return 'checkboxes' === $field['type'] ? array() : '';
	}

	/**
	 * Sanitize one raw value by field type.
	 *
	 * @return mixed Sanitized value, '' / array() when empty, or false when non-empty but invalid.
	 */
	private static function sanitize_value( $f, $raw ) {
		if ( null === $raw ) {
			return self::empty_value( $f );
		}

		switch ( $f['type'] ) {
			case 'checkbox':
				return ( ! empty( $raw ) && '0' !== $raw ) ? '1' : '';

			case 'checkboxes':
				$list = is_array( $raw ) ? $raw : array( $raw );
				$out  = array();
				foreach ( $list as $item ) {
					$item = sanitize_text_field( (string) $item );
					if ( isset( $f['options'][ $item ] ) && ! in_array( $item, $out, true ) ) {
						$out[] = $item;
					}
				}
				return $out;
		}

		if ( is_array( $raw ) ) {
			return false;
		}
		$raw = (string) $raw;

		switch ( $f['type'] ) {
			case 'email':
				$v = sanitize_email( $raw );
				if ( '' === trim( $raw ) ) {
					return '';
				}
				return is_email( $v ) ? mb_substr( $v, 0, 190 ) : false;

			case 'url':
				if ( '' === trim( $raw ) ) {
					return '';
				}
				$v = esc_url_raw( trim( $raw ), array( 'http', 'https' ) );
				return '' !== $v ? mb_substr( $v, 0, 500 ) : false;

			case 'tel':
				return mb_substr( trim( preg_replace( '/[^0-9+\-\s().]/', '', $raw ) ), 0, 50 );

			case 'number':
				$raw = trim( str_replace( ',', '.', $raw ) );
				if ( '' === $raw ) {
					return '';
				}
				if ( ! is_numeric( $raw ) ) {
					return false;
				}
				$v = (float) $raw;
				if ( null !== $f['min'] ) {
					$v = max( $f['min'], $v );
				}
				if ( null !== $f['max'] ) {
					$v = min( $f['max'], $v );
				}
				return $v;

			case 'date':
				$raw = trim( $raw );
				if ( '' === $raw ) {
					return '';
				}
				$d = DateTime::createFromFormat( 'Y-m-d', $raw );
				return ( $d && $d->format( 'Y-m-d' ) === $raw ) ? $raw : false;

			case 'select':
			case 'radio':
				$v = sanitize_text_field( $raw );
				if ( '' === $v ) {
					return '';
				}
				return isset( $f['options'][ $v ] ) ? $v : false;

			case 'textarea':
				$v = sanitize_textarea_field( $raw );
				return mb_substr( $v, 0, $f['maxlength'] ? $f['maxlength'] : 3000 );

			case 'text':
			default:
				$v = sanitize_text_field( $raw );
				return mb_substr( $v, 0, $f['maxlength'] ? $f['maxlength'] : 255 );
		}
	}

	private static function is_empty_value( $v ) {
		return '' === $v || array() === $v || null === $v;
	}

	/**
	 * Sanitize and validate submitted values against the schema, honouring conditional logic.
	 * Hidden fields are dropped (they are neither validated nor stored).
	 *
	 * @param array      $raw    Unslashed raw values keyed by field key.
	 * @param array|null $schema Normalized schema (defaults to the active one).
	 * @return array { values: array, errors: array, schema: array }
	 */
	public static function collect( $raw, $schema = null ) {
		$schema = $schema ? $schema : self::get_schema();
		$raw    = is_array( $raw ) ? $raw : array();

		$clean = array();
		foreach ( $schema['fields'] as $f ) {
			if ( 'content' === $f['type'] ) {
				continue;
			}
			$clean[ $f['key'] ] = self::sanitize_value( $f, isset( $raw[ $f['key'] ] ) ? $raw[ $f['key'] ] : null );
		}

		$effective = array();
		foreach ( $clean as $k => $v ) {
			$effective[ $k ] = false === $v ? '' : $v;
		}

		$values = array();
		$errors = array();

		foreach ( $schema['fields'] as $f ) {
			if ( 'content' === $f['type'] ) {
				continue;
			}
			$key = $f['key'];

			if ( ! self::is_visible( $f, $effective ) ) {
				$effective[ $key ] = self::empty_value( $f );
				continue;
			}

			$value = $clean[ $key ];
			if ( false === $value ) {
				if ( in_array( $f['type'], array( 'email', 'url' ), true ) ) {
					$errors[ $key ] = 'email';
				}
				$value = '';
			}

			if ( self::is_empty_value( $value ) && $f['required'] && ! isset( $errors[ $key ] ) ) {
				$errors[ $key ] = 'missing';
			}

			$effective[ $key ] = $value;
			$values[ $key ]    = $value;
		}

		return array(
			'values' => $values,
			'errors' => $errors,
			'schema' => $schema,
		);
	}

	/**
	 * Human-readable value for storing/showing (select labels, "Yes" for checkboxes).
	 */
	public static function display_value( $field, $value ) {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $v ) {
				$parts[] = isset( $field['options'][ $v ] ) ? $field['options'][ $v ] : $v;
			}
			return implode( ', ', $parts );
		}
		if ( 'checkbox' === $field['type'] ) {
			return '1' === $value ? __( 'Yes', 'exzalted-freight-tracking' ) : __( 'No', 'exzalted-freight-tracking' );
		}
		if ( in_array( $field['type'], array( 'select', 'radio' ), true ) && isset( $field['options'][ $value ] ) ) {
			return $field['options'][ $value ];
		}
		return (string) $value;
	}

	/**
	 * Convert a collected value to what its table column expects.
	 */
	public static function column_value( $col, $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		}
		switch ( $col ) {
			case 'pieces':
				return max( 1, min( 100000, absint( $value ) ) );
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				return min( 1000000, max( 0, (float) $value ) );
			case 'ready_date':
				return (string) $value;
			case 'name':
			case 'company':
			case 'email':
				return mb_substr( (string) $value, 0, 190 );
			case 'phone':
				return mb_substr( (string) $value, 0, 50 );
			case 'origin':
			case 'destination':
				return mb_substr( (string) $value, 0, 255 );
			case 'service':
				return mb_substr( (string) $value, 0, 100 );
			case 'cargo_type':
				return mb_substr( (string) $value, 0, 50 );
			case 'special':
				return mb_substr( (string) $value, 0, 1000 );
			default:
				return mb_substr( (string) $value, 0, 3000 );
		}
	}

	/* ------------------------------------------------------------------- Rendering */

	private static function attrs( $attrs ) {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			if ( null === $value || false === $value || '' === $value ) {
				continue;
			}
			$out .= ( true === $value ) ? ' ' . esc_attr( $name ) : ' ' . esc_attr( $name ) . '="' . esc_attr( (string) $value ) . '"';
		}
		return $out;
	}

	/**
	 * Render one field.
	 *
	 * @param array        $f     Normalized field.
	 * @param string|array $value Current/default value.
	 * @return string
	 */
	public static function render_field( $f, $value ) {
		$key  = $f['key'];
		$id   = 'consignly_f_' . $key;
		$name = 'cf[' . $key . ']';
		$req  = $f['required'];
		$star = $req ? ' *' : '';
		$desc = $f['help'] ? $id . '-help' : '';

		$classes = array( 'consignly-field', 'consignly-w-' . $f['width'], 'consignly-field--' . $f['type'] );
		$extra   = '';
		if ( ! empty( $f['conditions']['rules'] ) ) {
			$extra .= ' data-consignly-cond="' . esc_attr( wp_json_encode( $f['conditions'] ) ) . '"';
		}
		if ( 'checkboxes' === $f['type'] && $req ) {
			$extra .= ' data-required-group="1"';
		}

		ob_start();
		echo '<div class="' . esc_attr( implode( ' ', $classes ) ) . '" data-field="' . esc_attr( $key ) . '"' . $extra . '>';

		switch ( $f['type'] ) {
			case 'content':
				echo '<div class="consignly-content">' . wp_kses_post( '' !== $f['content'] ? $f['content'] : $f['label'] ) . '</div>';
				break;

			case 'textarea':
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] . $star ) . '</label>';
				echo '<textarea' . self::attrs(
					array(
						'id'               => $id,
						'name'             => $name,
						'rows'             => 3,
						'maxlength'        => $f['maxlength'] ? $f['maxlength'] : 3000,
						'placeholder'      => $f['placeholder'],
						'required'         => $req,
						'aria-describedby' => $desc,
					)
				) . '>' . esc_textarea( (string) $value ) . '</textarea>';
				break;

			case 'select':
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] . $star ) . '</label>';
				echo '<select' . self::attrs(
					array(
						'id'               => $id,
						'name'             => $name,
						'required'         => $req,
						'aria-describedby' => $desc,
					)
				) . '>';
				if ( '' !== $f['placeholder'] || ! $req || '' === (string) $value ) {
					echo '<option value="">' . esc_html( '' !== $f['placeholder'] ? $f['placeholder'] : __( 'Select…', 'exzalted-freight-tracking' ) ) . '</option>';
				}
				foreach ( $f['options'] as $ov => $ol ) {
					echo '<option value="' . esc_attr( (string) $ov ) . '"' . selected( (string) $value, (string) $ov, false ) . '>' . esc_html( $ol ) . '</option>';
				}
				echo '</select>';
				break;

			case 'radio':
			case 'checkboxes':
				$is_radio = 'radio' === $f['type'];
				$selected = is_array( $value ) ? array_map( 'strval', $value ) : array( (string) $value );
				echo '<fieldset class="consignly-choice"' . ( $desc ? ' aria-describedby="' . esc_attr( $desc ) . '"' : '' ) . '>';
				echo '<legend>' . esc_html( $f['label'] . $star ) . '</legend>';
				$i = 0;
				foreach ( $f['options'] as $ov => $ol ) {
					++$i;
					echo '<label class="consignly-check"><input' . self::attrs(
						array(
							'type'     => $is_radio ? 'radio' : 'checkbox',
							'id'       => $id . '_' . $i,
							'name'     => $is_radio ? $name : $name . '[]',
							'value'    => (string) $ov,
							'required' => ( $is_radio && $req ),
							'checked'  => in_array( (string) $ov, $selected, true ),
						)
					) . ' /> <span>' . esc_html( $ol ) . '</span></label>';
				}
				echo '</fieldset>';
				break;

			case 'checkbox':
				echo '<label class="consignly-check"><input' . self::attrs(
					array(
						'type'             => 'checkbox',
						'id'               => $id,
						'name'             => $name,
						'value'            => '1',
						'required'         => $req,
						'checked'          => ( '1' === (string) $value ),
						'aria-describedby' => $desc,
					)
				) . ' /> <span>' . esc_html( $f['label'] . $star ) . '</span></label>';
				break;

			default: // text, email, tel, url, number, date.
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] . $star ) . '</label>';
				echo '<input' . self::attrs(
					array(
						'type'             => $f['type'],
						'id'               => $id,
						'name'             => $name,
						'value'            => is_array( $value ) ? '' : (string) $value,
						'placeholder'      => $f['placeholder'],
						'maxlength'        => in_array( $f['type'], array( 'text', 'email', 'tel', 'url' ), true ) ? ( $f['maxlength'] ? $f['maxlength'] : 255 ) : '',
						'min'              => 'number' === $f['type'] && null !== $f['min'] ? $f['min'] : '',
						'max'              => 'number' === $f['type'] && null !== $f['max'] ? $f['max'] : '',
						'step'             => 'number' === $f['type'] ? ( '' !== $f['step_size'] ? $f['step_size'] : 'any' ) : '',
						'autocomplete'     => $f['autocomplete'],
						'required'         => $req,
						'aria-describedby' => $desc,
					)
				) . ' />';
		}

		if ( $f['help'] && 'content' !== $f['type'] ) {
			echo '<p class="consignly-help" id="' . esc_attr( $id ) . '-help">' . esc_html( $f['help'] ) . '</p>';
		}
		echo '</div>';

		$html = ob_get_clean();

		/**
		 * Filter the HTML of a single quote form field.
		 *
		 * @param string       $html  Field markup.
		 * @param array        $f     Normalized field.
		 * @param string|array $value Value rendered.
		 */
		return apply_filters( 'consignly_field_html', $html, $f, $value );
	}
}
