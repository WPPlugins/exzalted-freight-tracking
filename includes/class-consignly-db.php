<?php
/**
 * Database layer (custom tables).
 *
 * Table names are built from $wpdb->prefix and are never user input; all values are passed through $wpdb->prepare() or $wpdb->insert()/update().
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

class Consignly_DB {

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'consignly_' . $name;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$ship    = self::table( 'shipments' );
		$events  = self::table( 'events' );
		$quotes  = self::table( 'quotes' );

		dbDelta(
			"CREATE TABLE {$ship} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  tracking_number varchar(64) NOT NULL,
  status varchar(64) NOT NULL DEFAULT '',
  service varchar(100) NOT NULL DEFAULT '',
  origin varchar(255) NOT NULL DEFAULT '',
  destination varchar(255) NOT NULL DEFAULT '',
  customer_name varchar(190) NOT NULL DEFAULT '',
  customer_email varchar(190) NOT NULL DEFAULT '',
  eta date DEFAULT NULL,
  public_note text,
  internal_note text,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY tracking_number (tracking_number),
  KEY status (status),
  KEY customer_email (customer_email)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  shipment_id bigint(20) unsigned NOT NULL,
  status varchar(64) NOT NULL DEFAULT '',
  location varchar(190) NOT NULL DEFAULT '',
  note text,
  event_time datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY shipment_id (shipment_id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$quotes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  reference varchar(32) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'new',
  service varchar(100) NOT NULL DEFAULT '',
  cargo_type varchar(50) NOT NULL DEFAULT '',
  origin varchar(255) NOT NULL DEFAULT '',
  destination varchar(255) NOT NULL DEFAULT '',
  ready_date date DEFAULT NULL,
  pieces int(10) unsigned NOT NULL DEFAULT 1,
  weight decimal(12,2) NOT NULL DEFAULT 0,
  length decimal(10,2) NOT NULL DEFAULT 0,
  width decimal(10,2) NOT NULL DEFAULT 0,
  height decimal(10,2) NOT NULL DEFAULT 0,
  special text,
  message text,
  extra longtext,
  name varchar(190) NOT NULL DEFAULT '',
  company varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(50) NOT NULL DEFAULT '',
  estimate decimal(12,2) DEFAULT NULL,
  quoted_amount decimal(12,2) DEFAULT NULL,
  internal_note text,
  response_key_hash char(64) NOT NULL DEFAULT '',
  key_expires datetime DEFAULT NULL,
  quoted_at datetime DEFAULT NULL,
  responded_at datetime DEFAULT NULL,
  decline_reason text,
  shipment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY reference (reference),
  KEY status (status),
  KEY email (email),
  KEY shipment_id (shipment_id)
) {$charset};"
		);

		update_option( 'consignly_db_version', CONSIGNLY_DB_VERSION );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'consignly_db_version' ) !== CONSIGNLY_DB_VERSION ) {
			self::install();
		}
	}

	public static function quote_statuses() {
		return array(
			'new'    => __( 'New', 'exzalted-freight-tracking' ),
			'quoted' => __( 'Quoted', 'exzalted-freight-tracking' ),
			'won'    => __( 'Won', 'exzalted-freight-tracking' ),
			'lost'   => __( 'Lost', 'exzalted-freight-tracking' ),
		);
	}

	/**
	 * Format a UTC MySQL datetime for display in the site's timezone/format.
	 */
	public static function format_dt( $utc, $with_time = true ) {
		if ( empty( $utc ) || '0000-00-00 00:00:00' === $utc ) {
			return '';
		}
		$ts = strtotime( $utc . ' UTC' );
		if ( ! $ts ) {
			return '';
		}
		$format = get_option( 'date_format' ) . ( $with_time ? ' ' . get_option( 'time_format' ) : '' );
		return wp_date( $format, $ts );
	}

	/**
	 * Format a date-only value (ETA, ready date).
	 */
	public static function format_date( $date ) {
		if ( empty( $date ) || '0000-00-00' === $date ) {
			return '';
		}
		$ts = strtotime( $date . ' 12:00:00 UTC' );
		return $ts ? wp_date( get_option( 'date_format' ), $ts, new DateTimeZone( 'UTC' ) ) : '';
	}

	/* ------------------------------------------------------------------ Shipments */

	public static function get_shipment( $id ) {
		global $wpdb;
		$t = self::table( 'shipments' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $t, $id ) );
	}

	public static function get_shipment_by_tracking( $tracking ) {
		global $wpdb;
		$t = self::table( 'shipments' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE tracking_number = %s", $t, $tracking ) );
	}

	public static function generate_tracking_number() {
		for ( $i = 0; $i < 5; $i++ ) {
			$tn = Consignly_Security::clean_tracking(
				apply_filters( 'consignly_generate_tracking_number', 'CG' . strtoupper( wp_generate_password( 10, false, false ) ) )
			);
			if ( '' !== $tn && ! self::get_shipment_by_tracking( $tn ) ) {
				return $tn;
			}
		}
		return 'CG' . strtoupper( wp_generate_password( 14, false, false ) );
	}

	/**
	 * Insert or update a shipment. Returns the shipment ID, or 0 on failure.
	 *
	 * @param array $data Whitelisted column values.
	 * @param int   $id   Existing ID, or 0 to insert.
	 * @return int
	 */
	public static function save_shipment( $data, $id = 0 ) {
		global $wpdb;
		$t       = self::table( 'shipments' );
		$now     = current_time( 'mysql', true );
		$allowed = array( 'tracking_number', 'status', 'service', 'origin', 'destination', 'customer_name', 'customer_email', 'eta', 'public_note', 'internal_note' );
		$row     = array_intersect_key( $data, array_flip( $allowed ) );
		if ( array_key_exists( 'eta', $row ) && empty( $row['eta'] ) ) {
			$row['eta'] = null; // Only clear the ETA when it was actually provided.
		}
		$row['updated_at'] = $now;

		if ( $id ) {
			$result = $wpdb->update( $t, $row, array( 'id' => (int) $id ) );
			return false === $result ? 0 : (int) $id;
		}
		$row['created_at'] = $now;
		$result            = $wpdb->insert( $t, $row );
		return $result ? (int) $wpdb->insert_id : 0;
	}

	public static function delete_shipment( $id ) {
		global $wpdb;
		$wpdb->delete( self::table( 'events' ), array( 'shipment_id' => (int) $id ), array( '%d' ) );
		return (bool) $wpdb->delete( self::table( 'shipments' ), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/* --------------------------------------------------------------------- Events */

	public static function add_event( $shipment_id, $status, $location = '', $note = '', $utc_time = '' ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::table( 'events' ),
			array(
				'shipment_id' => (int) $shipment_id,
				'status'      => $status,
				'location'    => $location,
				'note'        => $note,
				'event_time'  => $utc_time ? $utc_time : $now,
				'created_at'  => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function get_events( $shipment_id ) {
		global $wpdb;
		$t = self::table( 'events' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE shipment_id = %d ORDER BY event_time DESC, id DESC", $t, $shipment_id ) );
	}

	public static function delete_event( $event_id, $shipment_id ) {
		global $wpdb;
		return (bool) $wpdb->delete(
			self::table( 'events' ),
			array(
				'id'          => (int) $event_id,
				'shipment_id' => (int) $shipment_id,
			),
			array( '%d', '%d' )
		);
	}

	/* --------------------------------------------------------------------- Quotes */

	public static function create_quote( $data ) {
		global $wpdb;
		$now               = current_time( 'mysql', true );
		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		foreach ( array( 'ready_date', 'estimate', 'quoted_amount' ) as $nullable ) {
			if ( isset( $data[ $nullable ] ) && ( '' === $data[ $nullable ] ) ) {
				$data[ $nullable ] = null;
			}
		}
		$result = $wpdb->insert( self::table( 'quotes' ), $data );
		return $result ? (int) $wpdb->insert_id : 0;
	}

	public static function get_quote( $id ) {
		global $wpdb;
		$t = self::table( 'quotes' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $t, $id ) );
	}

	public static function update_quote( $id, $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( self::table( 'quotes' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Atomically move a quote out of "quoted". Returns false when someone else already did (double click, two tabs).
	 *
	 * @param int    $id         Quote ID.
	 * @param string $new_status New status (won or lost).
	 * @param array  $extra      Extra columns to set.
	 * @return bool
	 */
	public static function claim_quote( $id, $new_status, $extra = array() ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array_merge(
			$extra,
			array(
				'status'       => $new_status,
				'responded_at' => $now,
				'updated_at'   => $now,
			)
		);
		$rows = $wpdb->update( self::table( 'quotes' ), $data, array( 'id' => (int) $id, 'status' => 'quoted' ) );
		return (bool) $rows;
	}

	public static function delete_quote( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table( 'quotes' ), array( 'id' => (int) $id ), array( '%d' ) );
	}

	public static function get_quote_by_shipment( $shipment_id ) {
		global $wpdb;
		$t = self::table( 'quotes' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE shipment_id = %d", $t, $shipment_id ) );
	}

	public static function reference_exists( $ref ) {
		global $wpdb;
		$t = self::table( 'quotes' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE reference = %s", $t, $ref ) );
	}

	/* ----------------------------------------------------------- Portal queries */

	public static function get_shipments_by_email( $email, $limit = 10, $offset = 0 ) {
		global $wpdb;
		$t = self::table( 'shipments' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE customer_email = %s ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", $t, $email, $limit, $offset ) );
	}

	public static function count_shipments_by_email( $email ) {
		global $wpdb;
		$t = self::table( 'shipments' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE customer_email = %s", $t, $email ) );
	}

	public static function get_quotes_by_email( $email, $limit = 10, $offset = 0 ) {
		global $wpdb;
		$t = self::table( 'quotes' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $t, $email, $limit, $offset ) );
	}

	public static function count_quotes_by_email( $email ) {
		global $wpdb;
		$t = self::table( 'quotes' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE email = %s", $t, $email ) );
	}
}
