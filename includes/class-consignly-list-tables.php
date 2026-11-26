<?php
/**
 * Admin list tables.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security.NonceVerification.Recommended

/**
 * Shipments list.
 */
class Consignly_Shipments_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'shipment',
				'plural'   => 'shipments',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'tracking_number' => __( 'Tracking number', 'exzalted-freight-tracking' ),
			'status'          => __( 'Status', 'exzalted-freight-tracking' ),
			'route'           => __( 'Route', 'exzalted-freight-tracking' ),
			'customer_name'   => __( 'Customer', 'exzalted-freight-tracking' ),
			'eta'             => __( 'ETA', 'exzalted-freight-tracking' ),
			'updated_at'      => __( 'Updated', 'exzalted-freight-tracking' ),
		);
	}

	protected function get_sortable_columns() {
		return array(
			'tracking_number' => array( 'tracking_number', false ),
			'status'          => array( 'status', false ),
			'eta'             => array( 'eta', false ),
			'updated_at'      => array( 'updated_at', true ),
		);
	}

	protected function get_views() {
		global $wpdb;
		$t        = Consignly_DB::table( 'shipments' );
		$statuses = Consignly_Settings::statuses();
		$counts   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $t ), OBJECT_K );
		$total    = 0;
		foreach ( (array) $counts as $row ) {
			$total += (int) $row->c;
		}
		$current = isset( $_GET['status'] ) ? sanitize_title( wp_unslash( $_GET['status'] ) ) : '';
		$base    = admin_url( 'admin.php?page=consignly' );
		$views   = array();

		$views['all'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( $base ),
			'' === $current ? ' class="current"' : '',
			esc_html__( 'All', 'exzalted-freight-tracking' ),
			$total
		);
		foreach ( $statuses as $slug => $label ) {
			$c = isset( $counts[ $slug ] ) ? (int) $counts[ $slug ]->c : 0;
			if ( 0 === $c && $current !== $slug ) {
				continue;
			}
			$views[ $slug ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', $slug, $base ) ),
				$current === $slug ? ' class="current"' : '',
				esc_html( $label ),
				$c
			);
		}
		return $views;
	}

	public function no_items() {
		esc_html_e( 'No shipments found.', 'exzalted-freight-tracking' );
	}

	public function prepare_items() {
		global $wpdb;
		$t       = Consignly_DB::table( 'shipments' );
		$per     = 20;
		$paged   = $this->get_pagenum();
		$where   = array( '1=1' );
		$args    = array();
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$status  = isset( $_GET['status'] ) ? sanitize_title( wp_unslash( $_GET['status'] ) ) : '';

		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(tracking_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR origin LIKE %s OR destination LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like );
		}
		if ( '' !== $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}

		$sortable = array( 'tracking_number', 'status', 'eta', 'updated_at' );
		$orderby  = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'updated_at';
		$orderby  = in_array( $orderby, $sortable, true ) ? $orderby : 'updated_at';
		$order    = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC';
		$where_sql = implode( ' AND ', $where );

		// $where_sql is assembled from fixed fragments that only contain %s/%d placeholders; all values are bound by prepare().
		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( array( $t ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// $orderby is checked against a whitelist of column names and $order is the literal ASC or DESC.
		$sql   = "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$items = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $t ), $args, array( $per, ( $paged - 1 ) * $per ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->items           = $items;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per,
			)
		);
	}

	public function column_tracking_number( $item ) {
		$edit   = admin_url( 'admin.php?page=consignly&action=edit&id=' . (int) $item->id );
		$delete = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_delete_shipment&id=' . (int) $item->id ), 'consignly_delete_shipment_' . (int) $item->id );
		$actions = array(
			'edit'   => '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'exzalted-freight-tracking' ) . '</a>',
			'view'   => '<a href="' . esc_url( Consignly_Mailer::tracking_url( $item->tracking_number ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View public page', 'exzalted-freight-tracking' ) . '</a>',
			'delete' => '<a href="' . esc_url( $delete ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this shipment and its history?', 'exzalted-freight-tracking' ) ) . '\');">' . esc_html__( 'Delete', 'exzalted-freight-tracking' ) . '</a>',
		);
		return '<strong><a href="' . esc_url( $edit ) . '">' . esc_html( $item->tracking_number ) . '</a></strong>' . $this->row_actions( $actions );
	}

	public function column_status( $item ) {
		$label = Consignly_Settings::status_label( $item->status );
		return '<span class="consignly-badge consignly-badge--' . esc_attr( sanitize_html_class( $item->status ) ) . '">' . esc_html( $label ) . '</span>';
	}

	public function column_route( $item ) {
		return esc_html( implode( ' → ', array_filter( array( $item->origin, $item->destination ) ) ) );
	}

	public function column_customer_name( $item ) {
		$out = esc_html( $item->customer_name );
		if ( $item->customer_email ) {
			$out .= '<br /><small>' . esc_html( $item->customer_email ) . '</small>';
		}
		return $out;
	}

	public function column_eta( $item ) {
		return esc_html( Consignly_DB::format_date( $item->eta ) );
	}

	public function column_updated_at( $item ) {
		return esc_html( Consignly_DB::format_dt( $item->updated_at ) );
	}

	public function column_default( $item, $column_name ) {
		return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
	}
}

/**
 * Quote requests list (lead inbox).
 */
class Consignly_Quotes_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'quote',
				'plural'   => 'quotes',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'reference'  => __( 'Reference', 'exzalted-freight-tracking' ),
			'name'       => __( 'Contact', 'exzalted-freight-tracking' ),
			'route'      => __( 'Route', 'exzalted-freight-tracking' ),
			'service'    => __( 'Service', 'exzalted-freight-tracking' ),
			'weight'     => __( 'Weight (kg)', 'exzalted-freight-tracking' ),
			'estimate'   => __( 'Estimate', 'exzalted-freight-tracking' ),
			'status'     => __( 'Status', 'exzalted-freight-tracking' ),
			'created_at' => __( 'Received', 'exzalted-freight-tracking' ),
		);
	}

	protected function get_sortable_columns() {
		return array(
			'reference'  => array( 'reference', false ),
			'weight'     => array( 'weight', false ),
			'status'     => array( 'status', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	protected function get_views() {
		global $wpdb;
		$t        = Consignly_DB::table( 'quotes' );
		$statuses = Consignly_DB::quote_statuses();
		$counts   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $t ), OBJECT_K );
		$total    = 0;
		foreach ( (array) $counts as $row ) {
			$total += (int) $row->c;
		}
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$base    = admin_url( 'admin.php?page=consignly-quotes' );
		$views   = array(
			'all' => sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $base ),
				'' === $current ? ' class="current"' : '',
				esc_html__( 'All', 'exzalted-freight-tracking' ),
				$total
			),
		);
		foreach ( $statuses as $slug => $label ) {
			$c               = isset( $counts[ $slug ] ) ? (int) $counts[ $slug ]->c : 0;
			$views[ $slug ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', $slug, $base ) ),
				$current === $slug ? ' class="current"' : '',
				esc_html( $label ),
				$c
			);
		}
		return $views;
	}

	public function no_items() {
		esc_html_e( 'No quote requests yet.', 'exzalted-freight-tracking' );
	}

	public function prepare_items() {
		global $wpdb;
		$t      = Consignly_DB::table( 'quotes' );
		$per    = 20;
		$paged  = $this->get_pagenum();
		$where  = array( '1=1' );
		$args   = array();
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(reference LIKE %s OR name LIKE %s OR company LIKE %s OR email LIKE %s OR origin LIKE %s OR destination LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like, $like );
		}
		if ( isset( Consignly_DB::quote_statuses()[ $status ] ) ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}

		$sortable  = array( 'reference', 'weight', 'status', 'created_at' );
		$orderby   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$orderby   = in_array( $orderby, $sortable, true ) ? $orderby : 'created_at';
		$order     = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC';
		$where_sql = implode( ' AND ', $where );

		// $where_sql is assembled from fixed fragments that only contain %s/%d placeholders; all values are bound by prepare().
		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( array( $t ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// $orderby is checked against a whitelist of column names and $order is the literal ASC or DESC.
		$sql   = "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$items = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $t ), $args, array( $per, ( $paged - 1 ) * $per ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->items           = $items;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per,
			)
		);
	}

	public function column_reference( $item ) {
		$view   = admin_url( 'admin.php?page=consignly-quotes&action=view&id=' . (int) $item->id );
		$delete = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_delete_quote&id=' . (int) $item->id ), 'consignly_delete_quote_' . (int) $item->id );
		$actions = array(
			'view'   => '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'exzalted-freight-tracking' ) . '</a>',
			'delete' => '<a href="' . esc_url( $delete ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this quote request?', 'exzalted-freight-tracking' ) ) . '\');">' . esc_html__( 'Delete', 'exzalted-freight-tracking' ) . '</a>',
		);
		return '<strong><a href="' . esc_url( $view ) . '">' . esc_html( $item->reference ) . '</a></strong>' . $this->row_actions( $actions );
	}

	public function column_name( $item ) {
		$out = esc_html( $item->name );
		if ( $item->company ) {
			$out .= ' <small>(' . esc_html( $item->company ) . ')</small>';
		}
		return $out . '<br /><small>' . esc_html( $item->email ) . '</small>';
	}

	public function column_route( $item ) {
		return esc_html( $item->origin . ' → ' . $item->destination );
	}

	public function column_service( $item ) {
		$services = Consignly_Settings::services();
		return esc_html( isset( $services[ $item->service ] ) ? $services[ $item->service ]['label'] : $item->service );
	}

	public function column_weight( $item ) {
		return esc_html( number_format_i18n( (float) $item->weight, 2 ) );
	}

	public function column_estimate( $item ) {
		return null === $item->estimate ? '&mdash;' : esc_html( Consignly_Settings::get( 'currency' ) . number_format_i18n( (float) $item->estimate, 2 ) );
	}

	public function column_status( $item ) {
		$statuses = Consignly_DB::quote_statuses();
		$label    = isset( $statuses[ $item->status ] ) ? $statuses[ $item->status ] : $item->status;
		return '<span class="consignly-badge consignly-badge--q-' . esc_attr( sanitize_html_class( $item->status ) ) . '">' . esc_html( $label ) . '</span>';
	}

	public function column_created_at( $item ) {
		return esc_html( Consignly_DB::format_dt( $item->created_at ) );
	}

	public function column_default( $item, $column_name ) {
		return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
	}
}
