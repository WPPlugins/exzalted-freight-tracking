<?php
/**
 * Small security helpers.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Security {

	/**
	 * Client IP, used only to build a hashed, short-lived rate-limit key.
	 * Behind a proxy/CDN, filter this to return the real visitor IP.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		// Behind a reverse proxy on a private network, REMOTE_ADDR is the proxy itself, so every visitor
		// would share one rate-limit bucket. Forwarded headers are only trusted in that case: a visitor on
		// the public internet cannot connect from a private address. The LAST entry is the one our own
		// proxy appended; earlier entries can be forged by the visitor.
		$valid      = (bool) filter_var( $ip, FILTER_VALIDATE_IP );
		$is_private = $valid && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		if ( $is_private ) {
			foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' ) as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				$parts     = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) );
				$candidate = (string) end( $parts );
				if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
					$ip = $candidate;
					break;
				}
			}
		}

		return (string) apply_filters( 'consignly_client_ip', $ip );
	}

	/**
	 * Count a hit against a bucket. Returns true when the limit is exceeded.
	 * Only a salted hash of the IP is used, stored in a transient that expires.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Max hits in window.
	 * @param int    $window Window in seconds.
	 * @return bool True if rate limited.
	 */
	public static function hit( $bucket, $limit, $window ) {
		$key  = 'consignly_rl_' . md5( $bucket . '|' . self::client_ip() . '|' . wp_salt() );
		$now  = time();
		$data = get_transient( $key );

		if ( ! is_array( $data ) || ! isset( $data['c'], $data['t'] ) || ( $now - (int) $data['t'] ) >= $window ) {
			$data = array(
				'c' => 0,
				't' => $now,
			);
		}
		if ( (int) $data['c'] >= $limit ) {
			return true;
		}
		++$data['c'];
		set_transient( $key, $data, max( 1, $window - ( $now - (int) $data['t'] ) ) );
		return false;
	}

	/**
	 * Normalise a tracking number: uppercase letters, digits, dash, underscore.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_tracking( $value ) {
		$value = strtoupper( preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $value ) );
		return substr( $value, 0, 64 );
	}

	/**
	 * Neutralise spreadsheet formula injection in exported CSV cells.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && preg_match( '/^[=+\-@\t\r]/', $value ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}
