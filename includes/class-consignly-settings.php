<?php
/**
 * Settings, status workflow and simple rate estimator.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Settings {

	/**
	 * Version string for a CSS/JS file: the plugin version plus the file's modified time.
	 *
	 * The link changes whenever the file changes, so browsers and caches never serve a stale copy.
	 *
	 * @param string $relative_path Path inside the plugin folder, for example 'assets/css/frontend.css'.
	 * @return string
	 */
	public static function asset_version( $relative_path ) {
		$file  = CONSIGNLY_DIR . ltrim( $relative_path, '/' );
		$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
		return $mtime ? CONSIGNLY_VERSION . '.' . $mtime : CONSIGNLY_VERSION;
	}


	const OPTION = 'consignly_settings';

	/** Reserved shipment status used while a customer's payment is being confirmed. */
	const AWAITING = 'awaiting-payment';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_setting(
			'consignly_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Default values. Called lazily so translations load at the right time.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'tracking_page_id'    => 0,
			'portal_page_id'      => 0,
			'theme_color'         => '#1d4ed8',
			'from_name'           => '',
			'from_email'          => '',
			'require_email'       => 0,
			'notify_on_status'    => 1,
			'admin_email'         => '',
			'statuses'            => "Pending\nPicked up\nIn transit\nAt customs\nOut for delivery\nDelivered\nException",
			'services'            => "Road freight | 40 | 0.80\nAir freight | 120 | 3.50\nSea freight (LCL) | 80 | 0.60\nExpress courier | 30 | 4.00",
			'currency'            => '$',
			'estimate_mode'       => 'request',
			'estimate_disclaimer' => __( 'This is a non-binding estimate. Our team will confirm a final quote.', 'exzalted-freight-tracking' ),
			'consent_text'        => __( 'I agree that my details may be used to respond to this request.', 'exzalted-freight-tracking' ),
			'status_subject'      => __( 'Update on shipment {tracking_number}: {status}', 'exzalted-freight-tracking' ),
			'status_body'         => __( "Hello {customer_name},\n\nYour shipment {tracking_number} is now: {status}.\n\n{note}\n\nTrack it here: {tracking_url}\n\n{site_name}", 'exzalted-freight-tracking' ),
			'quote_subject'       => __( 'We received your quote request {reference}', 'exzalted-freight-tracking' ),
			'quote_body'          => __( "Hello {name},\n\nThanks for your request ({reference}). Our team will get back to you shortly.\n\nRoute: {origin} to {destination}\nService: {service}\n\n{estimate_line}\n\n{site_name}", 'exzalted-freight-tracking' ),
			'quote_auto_email'    => 1,
			'quote_valid_days'    => 14,
			'require_payment'     => 0,
			'payment_instructions' => '',
			'quoted_subject'      => __( 'Your quote {reference}: {amount}', 'exzalted-freight-tracking' ),
			'quoted_body'         => __( "Hello {name},\n\nThank you for your request ({reference}).\n\nRoute: {origin} to {destination}\nService: {service}\nQuoted price: {amount}\n{valid_until_line}\n\nReview your quote and accept or decline it here:\n{quote_link}\n\n{site_name}", 'exzalted-freight-tracking' ),
			'accepted_subject'    => __( 'Quote {reference} accepted', 'exzalted-freight-tracking' ),
			'accepted_body'       => __( "Hello {name},\n\nThank you for accepting quote {reference} ({amount}).\n\n{next_steps}\n\n{site_name}", 'exzalted-freight-tracking' ),
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Get one setting (merged with defaults).
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$saved    = get_option( self::OPTION, array() );
		$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Sanitize the settings array on save.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$out   = array();

		$out['tracking_page_id'] = isset( $input['tracking_page_id'] ) ? absint( $input['tracking_page_id'] ) : 0;
		$out['portal_page_id']   = isset( $input['portal_page_id'] ) ? absint( $input['portal_page_id'] ) : 0;

		$color              = isset( $input['theme_color'] ) ? sanitize_hex_color( $input['theme_color'] ) : '';
		$out['theme_color'] = $color ? $color : $d['theme_color'];

		$from_email         = isset( $input['from_email'] ) ? sanitize_email( $input['from_email'] ) : '';
		$out['from_email']  = is_email( $from_email ) ? $from_email : '';
		$out['from_name']   = isset( $input['from_name'] ) ? self::clean_header_name( $input['from_name'] ) : '';
		$out['require_email']    = empty( $input['require_email'] ) ? 0 : 1;
		$out['notify_on_status'] = empty( $input['notify_on_status'] ) ? 0 : 1;
		$out['delete_on_uninstall'] = empty( $input['delete_on_uninstall'] ) ? 0 : 1;

		$email                = isset( $input['admin_email'] ) ? sanitize_email( $input['admin_email'] ) : '';
		$out['admin_email']   = is_email( $email ) ? $email : '';

		$statuses        = isset( $input['statuses'] ) ? sanitize_textarea_field( $input['statuses'] ) : '';
		$out['statuses'] = count( self::parse_statuses( $statuses ) ) >= 2 ? $statuses : $d['statuses'];

		$services        = isset( $input['services'] ) ? sanitize_textarea_field( $input['services'] ) : '';
		$out['services'] = count( self::parse_services( $services ) ) >= 1 ? $services : $d['services'];

		$out['quote_auto_email']  = empty( $input['quote_auto_email'] ) ? 0 : 1;
		$out['require_payment']   = empty( $input['require_payment'] ) ? 0 : 1;
		$days                     = isset( $input['quote_valid_days'] ) ? absint( $input['quote_valid_days'] ) : $d['quote_valid_days'];
		$out['quote_valid_days']  = min( 365, $days );
		$out['payment_instructions'] = isset( $input['payment_instructions'] ) ? sanitize_textarea_field( $input['payment_instructions'] ) : '';

		$out['currency'] = isset( $input['currency'] ) ? mb_substr( sanitize_text_field( $input['currency'] ), 0, 8 ) : $d['currency'];

		$mode                 = isset( $input['estimate_mode'] ) ? sanitize_key( $input['estimate_mode'] ) : 'request';
		$out['estimate_mode'] = in_array( $mode, array( 'request', 'estimate' ), true ) ? $mode : 'request';

		foreach ( array( 'estimate_disclaimer', 'consent_text', 'status_subject', 'quote_subject', 'quoted_subject', 'accepted_subject' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_text_field( $input[ $k ] ) : $d[ $k ];
		}
		foreach ( array( 'status_body', 'quote_body', 'quoted_body', 'accepted_body' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_textarea_field( $input[ $k ] ) : $d[ $k ];
		}

		return $out;
	}

	/**
	 * Parse the status textarea into slug => label.
	 *
	 * @param string $text Raw text, one status per line.
	 * @return array
	 */
	public static function parse_statuses( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$label = trim( sanitize_text_field( $line ) );
			if ( '' === $label ) {
				continue;
			}
			$slug = sanitize_title( $label );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}
			$out[ $slug ] = $label;
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Configured status workflow.
	 *
	 * @return array slug => label
	 */
	public static function statuses() {
		$out = self::parse_statuses( self::get( 'statuses' ) );
		if ( count( $out ) < 2 ) {
			$out = self::parse_statuses( self::defaults()['statuses'] );
		}
		if ( self::get( 'require_payment' ) ) {
			$out = array( self::AWAITING => __( 'Awaiting payment', 'exzalted-freight-tracking' ) ) + $out;
		}
		return apply_filters( 'consignly_statuses', $out );
	}

	/**
	 * The status a normal new shipment starts with: the first status of your workflow
	 * (never the reserved "Awaiting payment" status).
	 *
	 * @return string
	 */
	public static function default_status() {
		return (string) key( self::workflow_statuses() );
	}

	/**
	 * The statuses you configured, without the reserved "Awaiting payment" status.
	 *
	 * @return array slug => label
	 */
	public static function workflow_statuses() {
		$out = self::parse_statuses( self::get( 'statuses' ) );
		if ( count( $out ) < 2 ) {
			$out = self::parse_statuses( self::defaults()['statuses'] );
		}
		return $out;
	}

	/**
	 * Display label for a shipment status slug, including the reserved one.
	 *
	 * @param string $slug Status slug.
	 * @return string
	 */
	public static function status_label( $slug ) {
		$statuses = self::statuses();
		if ( isset( $statuses[ $slug ] ) ) {
			return $statuses[ $slug ];
		}
		return self::AWAITING === $slug ? __( 'Awaiting payment', 'exzalted-freight-tracking' ) : (string) $slug;
	}

	/**
	 * Parse the services textarea: "Label | base | per kg".
	 *
	 * @param string $text Raw text.
	 * @return array slug => array( label, base, per_kg )
	 */
	public static function parse_services( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			$label = sanitize_text_field( $parts[0] );
			if ( '' === $label ) {
				continue;
			}
			$slug = sanitize_title( $label );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}
			$out[ $slug ] = array(
				'label'  => $label,
				'base'   => isset( $parts[1] ) ? max( 0, (float) str_replace( ',', '.', $parts[1] ) ) : 0.0,
				'per_kg' => isset( $parts[2] ) ? max( 0, (float) str_replace( ',', '.', $parts[2] ) ) : 0.0,
			);
			if ( count( $out ) >= 30 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Configured services.
	 *
	 * @return array
	 */
	public static function services() {
		$out = self::parse_services( self::get( 'services' ) );
		if ( ! $out ) {
			$out = self::parse_services( self::defaults()['services'] );
		}
		return apply_filters( 'consignly_services', $out );
	}

	/**
	 * Basic estimate: base + per-kg x weight. Returns null if no rate is configured.
	 *
	 * @param string $service_slug Service slug.
	 * @param float  $weight       Total weight in kg.
	 * @return float|null
	 */
	public static function estimate( $service_slug, $weight ) {
		$services = self::services();
		if ( ! isset( $services[ $service_slug ] ) ) {
			return null;
		}
		$s = $services[ $service_slug ];
		if ( $s['base'] <= 0 && $s['per_kg'] <= 0 ) {
			return null;
		}
		$weight = max( 0, (float) $weight );
		if ( $s['per_kg'] > 0 && $weight <= 0 ) {
			return null;
		}
		$value = $s['base'] + ( $s['per_kg'] * $weight );
		return (float) apply_filters( 'consignly_estimate', round( $value, 2 ), $service_slug, $weight );
	}

	/**
	 * Strip anything from a display name that could break an email header.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function clean_header_name( $name ) {
		$name = preg_replace( '/[^\p{L}\p{N} .\'&-]/u', '', sanitize_text_field( (string) $name ) );
		return mb_substr( trim( (string) $name ), 0, 80 );
	}

	/**
	 * CSS custom properties for the theme color, for use in a style="" attribute.
	 * Derives a readable text color and a soft tint from the chosen color.
	 *
	 * @param string $override Optional #hex color (for shortcode color="" attributes).
	 * @return string
	 */
	public static function accent_style( $override = '' ) {
		$hex = sanitize_hex_color( (string) $override );
		if ( ! $hex ) {
			$hex = sanitize_hex_color( (string) self::get( 'theme_color' ) );
		}
		if ( ! $hex ) {
			$hex = '#1d4ed8';
		}
		$h = ltrim( $hex, '#' );
		if ( 3 === strlen( $h ) ) {
			$h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
		}
		$r        = hexdec( substr( $h, 0, 2 ) );
		$g        = hexdec( substr( $h, 2, 2 ) );
		$b        = hexdec( substr( $h, 4, 2 ) );
		$luma     = ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) / 255;
		$contrast = $luma > 0.62 ? '#111827' : '#ffffff';

		return sprintf(
			'--consignly-accent:%1$s;--consignly-accent-contrast:%2$s;--consignly-accent-soft:rgba(%3$d,%4$d,%5$d,0.08);',
			$hex,
			$contrast,
			$r,
			$g,
			$b
		);
	}
}
