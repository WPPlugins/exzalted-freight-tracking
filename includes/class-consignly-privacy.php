<?php
/**
 * WordPress privacy tools integration (policy text, exporter, eraser).
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

class Consignly_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );
	}

	public static function policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'Quote requests submitted through the freight quote form store the name, company, email, phone number and shipment details you enter, so that we can reply to your request. Shipment records may store a customer name and email so that status updates can be sent. This plugin does not set cookies and does not send data to external services; it only sends the emails described here through the site mail configuration. For spam protection a salted hash of your IP address is kept in a temporary record that expires within an hour.', 'exzalted-freight-tracking' ) . '</p>';
		wp_add_privacy_policy_content( 'ExZalted Freight Tracking', wp_kses_post( wpautop( $text, false ) ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['consignly'] = array(
			'exporter_friendly_name' => __( 'Freight Tracking quotes and shipments', 'exzalted-freight-tracking' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['consignly'] = array(
			'eraser_friendly_name' => __( 'Freight Tracking quotes and shipments', 'exzalted-freight-tracking' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function export( $email ) {
		global $wpdb;
		$email = sanitize_email( $email );
		$items = array();
		$q     = Consignly_DB::table( 'quotes' );
		$s     = Consignly_DB::table( 'shipments' );

		$quotes = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s", $q, $email ) );
		foreach ( (array) $quotes as $row ) {
			$data = array(
				array( 'name' => __( 'Reference', 'exzalted-freight-tracking' ), 'value' => $row->reference ),
				array( 'name' => __( 'Name', 'exzalted-freight-tracking' ), 'value' => $row->name ),
				array( 'name' => __( 'Company', 'exzalted-freight-tracking' ), 'value' => $row->company ),
				array( 'name' => __( 'Phone', 'exzalted-freight-tracking' ), 'value' => $row->phone ),
				array( 'name' => __( 'Route', 'exzalted-freight-tracking' ), 'value' => $row->origin . ' -> ' . $row->destination ),
				array( 'name' => __( 'Message', 'exzalted-freight-tracking' ), 'value' => $row->message ),
			);
			if ( ! empty( $row->decline_reason ) ) {
				$data[] = array( 'name' => __( 'Reason for declining', 'exzalted-freight-tracking' ), 'value' => $row->decline_reason );
			}
			$extra = ! empty( $row->extra ) ? json_decode( $row->extra, true ) : array();
			if ( is_array( $extra ) ) {
				foreach ( $extra as $item ) {
					if ( isset( $item['label'], $item['value'] ) ) {
						$data[] = array( 'name' => (string) $item['label'], 'value' => (string) $item['value'] );
					}
				}
			}
			$items[] = array(
				'group_id'    => 'consignly-quotes',
				'group_label' => __( 'Quote requests', 'exzalted-freight-tracking' ),
				'item_id'     => 'consignly-quote-' . $row->id,
				'data'        => $data,
			);
		}

		$ships = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE customer_email = %s", $s, $email ) );
		foreach ( (array) $ships as $row ) {
			$items[] = array(
				'group_id'    => 'consignly-shipments',
				'group_label' => __( 'Shipments', 'exzalted-freight-tracking' ),
				'item_id'     => 'consignly-shipment-' . $row->id,
				'data'        => array(
					array( 'name' => __( 'Tracking number', 'exzalted-freight-tracking' ), 'value' => $row->tracking_number ),
					array( 'name' => __( 'Name', 'exzalted-freight-tracking' ), 'value' => $row->customer_name ),
					array( 'name' => __( 'Route', 'exzalted-freight-tracking' ), 'value' => $row->origin . ' -> ' . $row->destination ),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	public static function erase( $email ) {
		global $wpdb;
		$email = sanitize_email( $email );
		$q     = Consignly_DB::table( 'quotes' );
		$s     = Consignly_DB::table( 'shipments' );

		$removed  = (int) $wpdb->delete( $q, array( 'email' => $email ), array( '%s' ) );
		$cleared  = $wpdb->update(
			$s,
			array(
				'customer_name'  => '',
				'customer_email' => '',
			),
			array( 'customer_email' => $email ),
			array( '%s', '%s' ),
			array( '%s' )
		);
		$removed += (int) $cleared;

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
