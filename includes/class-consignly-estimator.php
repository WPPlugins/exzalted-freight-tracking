<?php
/**
 * Quote estimate engine.
 *
 * The free plugin ships a simple formula (base + price per kg). Extensions can take over the
 * calculation with the `consignly_calculate_estimate` filter, which receives every submitted
 * (visible) field value, and can describe themselves with `consignly_estimate_engine`.
 *
 * The same engine answers the live estimate on the form (REST) and the estimate stored with the
 * quote, so what visitors see is what gets saved.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Estimator {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Describe the active estimate engine (shown on the settings page).
	 *
	 * @return array { id, label, manage_url }
	 */
	public static function engine() {
		return apply_filters(
			'consignly_estimate_engine',
			array(
				'id'         => 'simple',
				'label'      => __( 'the built-in simple formula (base price + price per kg)', 'exzalted-freight-tracking' ),
				'manage_url' => '',
			)
		);
	}

	/**
	 * Calculate an estimate.
	 *
	 * Extensions: return a float to supply the estimate, false for "no estimate for this request",
	 * or leave the incoming null untouched to fall back to the built-in formula.
	 *
	 * @param array $values Visible field values keyed by field key (e.g. service, weight, length...).
	 * @return float|null Null when no estimate can be given.
	 */
	public static function calculate( $values ) {
		$values = is_array( $values ) ? $values : array();

		/**
		 * Filter: supply a custom estimate.
		 *
		 * @param float|false|null $estimate Null to use the built-in formula.
		 * @param array            $values   Submitted values keyed by field key.
		 */
		$custom = apply_filters( 'consignly_calculate_estimate', null, $values );
		if ( null !== $custom ) {
			return ( false === $custom || ! is_numeric( $custom ) ) ? null : round( (float) $custom, 2 );
		}

		$service = isset( $values['service'] ) ? (string) $values['service'] : '';
		$weight  = isset( $values['weight'] ) ? (float) $values['weight'] : 0;
		return Consignly_Settings::estimate( $service, $weight );
	}

	public static function format( $amount ) {
		return Consignly_Settings::get( 'currency' ) . number_format_i18n( (float) $amount, 2 );
	}

	/* ------------------------------------------------------------------------ REST */

	public static function register_routes() {
		register_rest_route(
			'consignly/v1',
			'/estimate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_estimate' ),
				'permission_callback' => '__return_true', // Public by design: returns a price indication only; rate limited.
			)
		);
	}

	public static function rest_estimate( $request ) {
		if ( 'estimate' !== Consignly_Settings::get( 'estimate_mode' ) ) {
			return rest_ensure_response( array( 'estimate' => null ) );
		}
		if ( Consignly_Security::hit( 'estimate', 120, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'consignly_rate_limited', __( 'Too many requests.', 'exzalted-freight-tracking' ), array( 'status' => 429 ) );
		}

		$params = $request->get_json_params();
		$raw    = ( is_array( $params ) && isset( $params['fields'] ) && is_array( $params['fields'] ) ) ? $params['fields'] : array();

		$result   = Consignly_Form::collect( $raw );
		$estimate = self::calculate( $result['values'] );

		return rest_ensure_response(
			array(
				'estimate' => null === $estimate ? null : self::format( $estimate ),
			)
		);
	}
}
