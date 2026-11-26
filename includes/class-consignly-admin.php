<?php
/**
 * Admin screens and handlers.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only query args; state changes go through admin-post handlers with nonces.

class Consignly_Admin {

	public static function cap() {
		return apply_filters( 'consignly_manage_capability', 'edit_others_posts' );
	}

	public static function init() {
		// Settings is registered late (priority 99) so add-ons can insert their own submenus
		// (priority 11-98) between the core screens and Settings.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 10 );
		add_action( 'admin_menu', array( __CLASS__, 'menu_settings' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		$actions = array( 'save_shipment', 'delete_shipment', 'delete_event', 'save_quote', 'delete_quote', 'export_quotes', 'export_shipments', 'import_csv', 'download_template', 'resend_quote', 'quote_to_shipment', 'confirm_payment' );
		foreach ( $actions as $action ) {
			add_action( 'admin_post_consignly_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	public static function menu() {
		$cap = self::cap();
		add_menu_page( __( 'Freight Tracking', 'exzalted-freight-tracking' ), __( 'Freight Tracking', 'exzalted-freight-tracking' ), $cap, 'consignly', array( __CLASS__, 'page_shipments' ), 'dashicons-location-alt', 58 );
		add_submenu_page( 'consignly', __( 'Shipments', 'exzalted-freight-tracking' ), __( 'Shipments', 'exzalted-freight-tracking' ), $cap, 'consignly', array( __CLASS__, 'page_shipments' ) );
		add_submenu_page( 'consignly', __( 'Quote requests', 'exzalted-freight-tracking' ), __( 'Quote requests', 'exzalted-freight-tracking' ), $cap, 'consignly-quotes', array( __CLASS__, 'page_quotes' ) );
		add_submenu_page( 'consignly', __( 'Import', 'exzalted-freight-tracking' ), __( 'Import', 'exzalted-freight-tracking' ), $cap, 'consignly-import', array( __CLASS__, 'page_import' ) );
	}

	public static function menu_settings() {
		add_submenu_page( 'consignly', __( 'Settings', 'exzalted-freight-tracking' ), __( 'Settings', 'exzalted-freight-tracking' ), 'manage_options', 'consignly-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'consignly' ) ) {
			return;
		}
		wp_enqueue_style( 'consignly-admin', CONSIGNLY_URL . 'assets/css/admin.css', array(), Consignly_Settings::asset_version( 'assets/css/admin.css' ) );
		wp_enqueue_style( 'consignly-frontend' ); // Reuse badge styles.

		if ( false !== strpos( (string) $hook, 'consignly-settings' ) ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'consignly-admin', CONSIGNLY_URL . 'assets/js/admin.js', array( 'jquery', 'wp-color-picker' ), Consignly_Settings::asset_version( 'assets/js/admin.js' ), true );
		}
	}

	/* ------------------------------------------------------------------ Helpers */

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'exzalted-freight-tracking' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action );
	}

	private static function go( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	private static function post( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function post_area( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function valid_date( $value ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	private static function notices() {
		$code = isset( $_GET['consignly_msg'] ) ? sanitize_key( wp_unslash( $_GET['consignly_msg'] ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$map = array(
			'saved'        => array( 'success', __( 'Saved.', 'exzalted-freight-tracking' ) ),
			'deleted'      => array( 'success', __( 'Deleted.', 'exzalted-freight-tracking' ) ),
			'duplicate'    => array( 'error', __( 'That tracking number already exists.', 'exzalted-freight-tracking' ) ),
			'invalid'      => array( 'error', __( 'That record could not be found.', 'exzalted-freight-tracking' ) ),
			'need_amount'  => array( 'error', __( 'Add a quoted amount before setting the status to Quoted. The status was not changed.', 'exzalted-freight-tracking' ) ),
			'offer_sent'   => array( 'success', __( 'Saved. The price and the accept/decline link were emailed to the customer.', 'exzalted-freight-tracking' ) ),
			'offer_failed' => array( 'warning', __( 'Saved, but the email could not be sent. Check your email settings, then use "Resend price email".', 'exzalted-freight-tracking' ) ),
			'resent'       => array( 'success', __( 'The price email was sent again with a fresh link.', 'exzalted-freight-tracking' ) ),
			'resend_failed' => array( 'error', __( 'The email could not be sent. Check your email settings. The quote must be in the Quoted status with a quoted amount.', 'exzalted-freight-tracking' ) ),
			'shipment_created' => array( 'success', __( 'Shipment created from the quote. Review it and notify the customer when ready.', 'exzalted-freight-tracking' ) ),
			'shipment_failed'  => array( 'error', __( 'The shipment could not be created, or this quote already has one.', 'exzalted-freight-tracking' ) ),
			'payment_confirmed' => array( 'success', __( 'Payment confirmed. The shipment started and the customer was emailed the tracking number.', 'exzalted-freight-tracking' ) ),
			'payment_failed'    => array( 'error', __( 'This shipment is not waiting for payment.', 'exzalted-freight-tracking' ) ),
			'import_error' => array( 'error', __( 'Import failed. Please upload a valid .csv file with a "tracking_number" column.', 'exzalted-freight-tracking' ) ),
		);
		if ( 'import_done' === $code ) {
			$created = isset( $_GET['created'] ) ? absint( $_GET['created'] ) : 0;
			$updated = isset( $_GET['updated'] ) ? absint( $_GET['updated'] ) : 0;
			$skipped = isset( $_GET['skipped'] ) ? absint( $_GET['skipped'] ) : 0;
			$warned  = isset( $_GET['warned'] ) ? absint( $_GET['warned'] ) : 0;
			$ignored = isset( $_GET['ignored'] ) ? sanitize_text_field( rawurldecode( sanitize_text_field( wp_unslash( $_GET['ignored'] ) ) ) ) : '';
			/* translators: 1: created count, 2: updated count, 3: skipped count */
			$text = sprintf( __( 'Import finished. Created: %1$d, updated: %2$d, skipped: %3$d.', 'exzalted-freight-tracking' ), $created, $updated, $skipped );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p>';
			if ( $warned ) {
				/* translators: %d: number of rows */
				echo '<p>' . esc_html( sprintf( _n( '%d row had a value that could not be used (unknown status or service, invalid email or date). The rest of that row was imported.', '%d rows had a value that could not be used (unknown status or service, invalid email or date). The rest of those rows were imported.', $warned, 'exzalted-freight-tracking' ), $warned ) ) . '</p>';
			}
			if ( '' !== $ignored ) {
				/* translators: %s: comma separated column names */
				echo '<p>' . esc_html( sprintf( __( 'Columns that were not recognised and ignored: %s', 'exzalted-freight-tracking' ), $ignored ) ) . '</p>';
			}
			echo '</div>';
			return;
		}
		if ( isset( $map[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $map[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $map[ $code ][1] ) . '</p></div>';
		}
	}

	/* ---------------------------------------------------------------- Shipments */

	public static function page_shipments() {
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		echo '<div class="wrap">';
		if ( 'new' === $action || ( 'edit' === $action && $id ) ) {
			self::render_shipment_form( 'edit' === $action ? $id : 0 );
			echo '</div>';
			return;
		}

		require_once CONSIGNLY_DIR . 'includes/class-consignly-list-tables.php';
		$table = new Consignly_Shipments_Table();
		$table->prepare_items();

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Shipments', 'exzalted-freight-tracking' ) . '</h1>';
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=consignly&action=new' ) ) . '" class="page-title-action">' . esc_html__( 'Add shipment', 'exzalted-freight-tracking' ) . '</a>';
		$export = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_export_shipments' ), 'consignly_export_shipments' );
		echo ' <a href="' . esc_url( $export ) . '" class="page-title-action">' . esc_html__( 'Export CSV', 'exzalted-freight-tracking' ) . '</a>';
		echo '<hr class="wp-header-end" />';
		self::notices();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="consignly" />';
		$table->views();
		$table->search_box( __( 'Search shipments', 'exzalted-freight-tracking' ), 'consignly-shipment' );
		$table->display();
		echo '</form></div>';
	}

	private static function render_shipment_form( $id ) {
		$s = $id ? Consignly_DB::get_shipment( $id ) : null;
		if ( $id && ! $s ) {
			echo '<h1>' . esc_html__( 'Shipment', 'exzalted-freight-tracking' ) . '</h1>';
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That record could not be found.', 'exzalted-freight-tracking' ) . '</p></div>';
			return;
		}

		$defaults = (object) array(
			'tracking_number' => '',
			'status'          => '',
			'service'         => '',
			'origin'          => '',
			'destination'     => '',
			'customer_name'   => '',
			'customer_email'  => '',
			'eta'             => '',
			'public_note'     => '',
			'internal_note'   => '',
		);
		$s        = $s ? $s : $defaults;
		$statuses = Consignly_Settings::statuses();
		$services = Consignly_Settings::services();
		if ( $s->status && ! isset( $statuses[ $s->status ] ) ) {
			// The status was renamed or removed in Settings: keep it selectable so saving does not silently change it.
			/* translators: %s: status slug that is no longer in the workflow */
			$statuses = array( $s->status => sprintf( __( '%s (no longer in your workflow)', 'exzalted-freight-tracking' ), Consignly_Settings::status_label( $s->status ) ) ) + $statuses;
		}
		$current = $s->status ? $s->status : Consignly_Settings::default_status();

		echo '<h1>' . esc_html( $id ? __( 'Edit shipment', 'exzalted-freight-tracking' ) : __( 'Add shipment', 'exzalted-freight-tracking' ) ) . '</h1>';
		self::notices();

		if ( $id ) {
			$from_quote = Consignly_DB::get_quote_by_shipment( $id );
			if ( $from_quote ) {
				echo '<p>' . esc_html__( 'Created from quote', 'exzalted-freight-tracking' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=consignly-quotes&action=view&id=' . (int) $from_quote->id ) ) . '">' . esc_html( $from_quote->reference ) . '</a></p>';
			}
			if ( Consignly_Settings::AWAITING === $s->status ) {
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Waiting for payment.', 'exzalted-freight-tracking' ) . '</strong> ' . esc_html__( 'The customer accepted the quote. When you have checked their payment, confirm it: the shipment starts and the customer is emailed the tracking number.', 'exzalted-freight-tracking' ) . '</p>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="consignly_confirm_payment" /><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" />';
				wp_nonce_field( 'consignly_confirm_payment' );
				submit_button( __( 'Confirm payment received', 'exzalted-freight-tracking' ), 'primary', 'submit', false );
				echo '</form></div>';
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consignly-admin-form">
			<input type="hidden" name="action" value="consignly_save_shipment" />
			<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'consignly_save_shipment' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="tracking_number"><?php esc_html_e( 'Tracking number', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="tracking_number" name="tracking_number" value="<?php echo esc_attr( $s->tracking_number ); ?>" maxlength="64" />
					<p class="description"><?php esc_html_e( 'Leave empty to generate one automatically. Letters, numbers, dash and underscore only.', 'exzalted-freight-tracking' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="status"><?php esc_html_e( 'Status', 'exzalted-freight-tracking' ); ?></label></th>
					<td><select id="status" name="status">
						<?php foreach ( $statuses as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current, $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></td>
				</tr>
				<tr>
					<th scope="row"><label for="service"><?php esc_html_e( 'Service', 'exzalted-freight-tracking' ); ?></label></th>
					<td><select id="service" name="service">
						<option value=""><?php esc_html_e( '— None —', 'exzalted-freight-tracking' ); ?></option>
						<?php foreach ( $services as $slug => $svc ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s->service, $slug ); ?>><?php echo esc_html( $svc['label'] ); ?></option>
						<?php endforeach; ?>
					</select></td>
				</tr>
				<tr>
					<th scope="row"><label for="origin"><?php esc_html_e( 'Origin', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="origin" name="origin" value="<?php echo esc_attr( $s->origin ); ?>" maxlength="255" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="destination"><?php esc_html_e( 'Destination', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="destination" name="destination" value="<?php echo esc_attr( $s->destination ); ?>" maxlength="255" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eta"><?php esc_html_e( 'Estimated delivery', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="date" id="eta" name="eta" value="<?php echo esc_attr( (string) $s->eta ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="customer_name"><?php esc_html_e( 'Customer name', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="customer_name" name="customer_name" value="<?php echo esc_attr( $s->customer_name ); ?>" maxlength="190" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="customer_email"><?php esc_html_e( 'Customer email', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="email" class="regular-text" id="customer_email" name="customer_email" value="<?php echo esc_attr( $s->customer_email ); ?>" maxlength="190" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="public_note"><?php esc_html_e( 'Public note', 'exzalted-freight-tracking' ); ?></label></th>
					<td><textarea id="public_note" name="public_note" rows="2" class="large-text"><?php echo esc_textarea( (string) $s->public_note ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Shown on the public tracking page.', 'exzalted-freight-tracking' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="internal_note"><?php esc_html_e( 'Internal note', 'exzalted-freight-tracking' ); ?></label></th>
					<td><textarea id="internal_note" name="internal_note" rows="3" class="large-text"><?php echo esc_textarea( (string) $s->internal_note ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Never shown publicly.', 'exzalted-freight-tracking' ); ?></p></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Add a tracking event', 'exzalted-freight-tracking' ); ?></h2>
			<p class="description"><?php esc_html_e( 'An event is added automatically when the status changes. Fill these in to record a location or note.', 'exzalted-freight-tracking' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="event_location"><?php esc_html_e( 'Location', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="event_location" name="event_location" maxlength="190" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="event_note"><?php esc_html_e( 'Event note (public)', 'exzalted-freight-tracking' ); ?></label></th>
					<td><textarea id="event_note" name="event_note" rows="2" class="large-text"></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="event_time"><?php esc_html_e( 'Event time', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="datetime-local" id="event_time" name="event_time" value="<?php echo esc_attr( wp_date( 'Y-m-d\TH:i' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Notify customer', 'exzalted-freight-tracking' ); ?></th>
					<td><label><input type="checkbox" name="notify_customer" value="1" <?php checked( (bool) Consignly_Settings::get( 'notify_on_status' ) ); ?> /> <?php esc_html_e( 'Email the customer about this update', 'exzalted-freight-tracking' ); ?></label>
					<p class="description"><?php esc_html_e( 'Only sent when the status changes or you add a location or note above, so saving other edits never emails the customer.', 'exzalted-freight-tracking' ); ?></p></td>
				</tr>
			</table>

			<?php submit_button( $id ? __( 'Update shipment', 'exzalted-freight-tracking' ) : __( 'Create shipment', 'exzalted-freight-tracking' ) ); ?>
		</form>
		<?php

		if ( $id ) {
			$events = Consignly_DB::get_events( $id );
			echo '<h2>' . esc_html__( 'History', 'exzalted-freight-tracking' ) . '</h2>';
			if ( ! $events ) {
				echo '<p>' . esc_html__( 'No events yet.', 'exzalted-freight-tracking' ) . '</p>';
			} else {
				echo '<table class="widefat striped consignly-events"><thead><tr><th>' . esc_html__( 'Time', 'exzalted-freight-tracking' ) . '</th><th>' . esc_html__( 'Status', 'exzalted-freight-tracking' ) . '</th><th>' . esc_html__( 'Location', 'exzalted-freight-tracking' ) . '</th><th>' . esc_html__( 'Note', 'exzalted-freight-tracking' ) . '</th><th></th></tr></thead><tbody>';
				foreach ( $events as $e ) {
					$del = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_delete_event&id=' . (int) $e->id . '&shipment_id=' . (int) $id ), 'consignly_delete_event_' . (int) $e->id );
					echo '<tr><td>' . esc_html( Consignly_DB::format_dt( $e->event_time ) ) . '</td>';
					echo '<td>' . esc_html( Consignly_Settings::status_label( $e->status ) ) . '</td>';
					echo '<td>' . esc_html( $e->location ) . '</td><td>' . esc_html( $e->note ) . '</td>';
					echo '<td><a href="' . esc_url( $del ) . '">' . esc_html__( 'Delete', 'exzalted-freight-tracking' ) . '</a></td></tr>';
				}
				echo '</tbody></table>';
			}
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=consignly' ) ) . '">&larr; ' . esc_html__( 'Back to shipments', 'exzalted-freight-tracking' ) . '</a></p>';
		}
	}

	public static function handle_save_shipment() {
		self::guard( 'consignly_save_shipment' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$old = $id ? Consignly_DB::get_shipment( $id ) : null;
		if ( $id && ! $old ) {
			self::go( 'consignly', array( 'consignly_msg' => 'invalid' ) );
		}

		$statuses = Consignly_Settings::statuses();
		$services = Consignly_Settings::services();

		$tn = Consignly_Security::clean_tracking( self::post( 'tracking_number' ) );
		if ( '' === $tn ) {
			$tn = Consignly_DB::generate_tracking_number();
		}
		$existing = Consignly_DB::get_shipment_by_tracking( $tn );
		if ( $existing && (int) $existing->id !== $id ) {
			self::go(
				'consignly',
				array(
					'consignly_msg' => 'duplicate',
					'action'        => $id ? 'edit' : 'new',
					'id'            => $id,
				)
			);
		}

		$status = sanitize_title( self::post( 'status' ) );
		if ( ! isset( $statuses[ $status ] ) && ! ( $old && $old->status === $status ) ) {
			$status = Consignly_Settings::default_status();
		}
		$service = sanitize_title( self::post( 'service' ) );
		$service = isset( $services[ $service ] ) ? $service : '';
		$email   = sanitize_email( self::post( 'customer_email' ) );

		$data = array(
			'tracking_number' => $tn,
			'status'          => $status,
			'service'         => $service,
			'origin'          => mb_substr( self::post( 'origin' ), 0, 255 ),
			'destination'     => mb_substr( self::post( 'destination' ), 0, 255 ),
			'customer_name'   => mb_substr( self::post( 'customer_name' ), 0, 190 ),
			'customer_email'  => is_email( $email ) ? $email : '',
			'eta'             => self::valid_date( self::post( 'eta' ) ),
			'public_note'     => self::post_area( 'public_note' ),
			'internal_note'   => self::post_area( 'internal_note' ),
		);

		$new_id = Consignly_DB::save_shipment( $data, $id );
		if ( ! $new_id ) {
			self::go( 'consignly', array( 'consignly_msg' => 'invalid' ) );
		}

		$status_changed = ! $old || $old->status !== $status;
		$location       = mb_substr( self::post( 'event_location' ), 0, 190 );
		$note           = self::post_area( 'event_note' );

		if ( $status_changed || '' !== $location || '' !== $note ) {
			$time  = self::post( 'event_time' );
			$event = '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $time ) ) {
				$event = get_gmt_from_date( str_replace( 'T', ' ', $time ) . ':00' );
			}
			Consignly_DB::add_event( $new_id, $status, $location, $note, $event );
		}

		$shipment = Consignly_DB::get_shipment( $new_id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		if ( ! empty( $_POST['notify_customer'] ) && $shipment && $shipment->customer_email && ( $status_changed || '' !== $location || '' !== $note ) ) {
			Consignly_Mailer::status_update( $shipment, $note );
		}

		/**
		 * Fires after a shipment is saved.
		 *
		 * @param int         $new_id Shipment ID.
		 * @param object|null $old    Previous row, or null for new shipments.
		 */
		do_action( 'consignly_shipment_saved', $new_id, $old );
		if ( $status_changed ) {
			do_action( 'consignly_shipment_status_changed', $new_id, $status, $old ? $old->status : '' );
		}

		self::go(
			'consignly',
			array(
				'action'        => 'edit',
				'id'            => $new_id,
				'consignly_msg' => 'saved',
			)
		);
	}

	public static function handle_delete_shipment() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		self::guard( 'consignly_delete_shipment_' . $id );
		Consignly_DB::delete_shipment( $id );
		self::go( 'consignly', array( 'consignly_msg' => 'deleted' ) );
	}

	public static function handle_delete_event() {
		$id       = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$shipment = isset( $_GET['shipment_id'] ) ? absint( $_GET['shipment_id'] ) : 0;
		self::guard( 'consignly_delete_event_' . $id );
		Consignly_DB::delete_event( $id, $shipment );
		self::go(
			'consignly',
			array(
				'action'        => 'edit',
				'id'            => $shipment,
				'consignly_msg' => 'deleted',
			)
		);
	}

	/* ------------------------------------------------------------------- Quotes */

	public static function page_quotes() {
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		echo '<div class="wrap">';
		if ( 'view' === $action && $id ) {
			self::render_quote( $id );
			echo '</div>';
			return;
		}

		require_once CONSIGNLY_DIR . 'includes/class-consignly-list-tables.php';
		$table = new Consignly_Quotes_Table();
		$table->prepare_items();

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Quote requests', 'exzalted-freight-tracking' ) . '</h1>';
		$export = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_export_quotes' ), 'consignly_export_quotes' );
		echo ' <a href="' . esc_url( $export ) . '" class="page-title-action">' . esc_html__( 'Export CSV', 'exzalted-freight-tracking' ) . '</a>';
		echo '<hr class="wp-header-end" />';
		self::notices();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="consignly-quotes" />';
		$table->views();
		$table->search_box( __( 'Search quotes', 'exzalted-freight-tracking' ), 'consignly-quote' );
		$table->display();
		echo '</form></div>';
	}

	private static function render_quote( $id ) {
		$q = Consignly_DB::get_quote( $id );
		echo '<h1>' . esc_html__( 'Quote request', 'exzalted-freight-tracking' ) . '</h1>';
		self::notices();
		if ( ! $q ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That record could not be found.', 'exzalted-freight-tracking' ) . '</p></div>';
			return;
		}

		$services = Consignly_Settings::services();
		$cargo    = Consignly_Quotes::cargo_types();
		$currency = Consignly_Settings::get( 'currency' );
		$rows     = array(
			__( 'Reference', 'exzalted-freight-tracking' )   => $q->reference,
			__( 'Received', 'exzalted-freight-tracking' )    => Consignly_DB::format_dt( $q->created_at ),
			__( 'Name', 'exzalted-freight-tracking' )        => $q->name,
			__( 'Company', 'exzalted-freight-tracking' )     => $q->company,
			__( 'Email', 'exzalted-freight-tracking' )       => $q->email,
			__( 'Phone', 'exzalted-freight-tracking' )       => $q->phone,
			__( 'Service', 'exzalted-freight-tracking' )     => isset( $services[ $q->service ] ) ? $services[ $q->service ]['label'] : $q->service,
			__( 'Cargo type', 'exzalted-freight-tracking' )  => isset( $cargo[ $q->cargo_type ] ) ? $cargo[ $q->cargo_type ] : $q->cargo_type,
			__( 'Pickup', 'exzalted-freight-tracking' )      => $q->origin,
			__( 'Delivery', 'exzalted-freight-tracking' )    => $q->destination,
			__( 'Ready date', 'exzalted-freight-tracking' )  => Consignly_DB::format_date( $q->ready_date ),
			__( 'Pieces', 'exzalted-freight-tracking' )      => $q->pieces,
			__( 'Weight (kg)', 'exzalted-freight-tracking' ) => $q->weight,
			__( 'Dimensions (cm)', 'exzalted-freight-tracking' ) => $q->length . ' × ' . $q->width . ' × ' . $q->height,
			__( 'Special handling', 'exzalted-freight-tracking' ) => $q->special,
			__( 'Message', 'exzalted-freight-tracking' )     => $q->message,
			__( 'Auto estimate', 'exzalted-freight-tracking' ) => null === $q->estimate ? '' : $currency . number_format_i18n( (float) $q->estimate, 2 ),
		);

		// Custom fields (stored with the label they had when submitted).
		$extra = ! empty( $q->extra ) ? json_decode( $q->extra, true ) : array();
		if ( is_array( $extra ) ) {
			foreach ( $extra as $item ) {
				if ( isset( $item['label'], $item['value'] ) ) {
					$rows[ (string) $item['label'] ] = (string) $item['value'];
				}
			}
		}

		echo '<table class="widefat striped consignly-quote-details"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( (string) $value ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<p><a class="button" href="' . esc_url( 'mailto:' . $q->email . '?subject=' . rawurlencode( 'Re: ' . $q->reference ) ) . '">' . esc_html__( 'Reply by email', 'exzalted-freight-tracking' ) . '</a></p>';
		?>
		<h2><?php esc_html_e( 'Pipeline', 'exzalted-freight-tracking' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="consignly_save_quote" />
			<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'consignly_save_quote' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="quote_status"><?php esc_html_e( 'Status', 'exzalted-freight-tracking' ); ?></label></th>
					<td><select id="quote_status" name="status">
						<?php foreach ( Consignly_DB::quote_statuses() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $q->status, $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></td>
				</tr>
				<tr>
					<th scope="row"><label for="quoted_amount"><?php esc_html_e( 'Quoted amount', 'exzalted-freight-tracking' ); ?></label></th>
					<td><input type="number" step="0.01" min="0" id="quoted_amount" name="quoted_amount" value="<?php echo esc_attr( null === $q->quoted_amount ? '' : (string) $q->quoted_amount ); ?>" />
					<label style="display:block;margin-top:6px"><input type="checkbox" name="email_customer" value="1" <?php checked( (int) Consignly_Settings::get( 'quote_auto_email' ), 1 ); ?> /> <?php esc_html_e( 'When I set the status to Quoted, email the price and an accept/decline link to the customer', 'exzalted-freight-tracking' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="quote_note"><?php esc_html_e( 'Internal notes', 'exzalted-freight-tracking' ); ?></label></th>
					<td><textarea id="quote_note" name="internal_note" rows="4" class="large-text"><?php echo esc_textarea( (string) $q->internal_note ); ?></textarea></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'exzalted-freight-tracking' ) ); ?>
		</form>
		<?php self::render_quote_workflow( $q ); ?>
		<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=consignly-quotes' ) ); ?>">&larr; <?php esc_html_e( 'Back to quote requests', 'exzalted-freight-tracking' ); ?></a></p>
		<?php
	}

	/**
	 * What happened after the price was sent, plus the resend / create shipment buttons.
	 *
	 * @param object $q Quote row.
	 */
	private static function render_quote_workflow( $q ) {
		echo '<h2>' . esc_html__( 'Customer response', 'exzalted-freight-tracking' ) . '</h2>';
		if ( '' === Consignly_Mailer::portal_url() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Select a Customer portal page in Freight Tracking → Settings. Without it, the price email cannot include the accept/decline link.', 'exzalted-freight-tracking' ) . '</p></div>';
		}
		echo '<ul class="consignly-workflow">';
		if ( $q->quoted_at ) {
			/* translators: %s: date and time */
			echo '<li>' . esc_html( sprintf( __( 'Price emailed on %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $q->quoted_at ) ) ) . '</li>';
		}
		if ( 'quoted' === $q->status && $q->key_expires ) {
			if ( Consignly_Flow::is_expired( $q ) ) {
				echo '<li>' . esc_html__( 'The quote has expired. Resend the price email to give the customer a fresh link.', 'exzalted-freight-tracking' ) . '</li>';
			} else {
				/* translators: %s: date and time */
				echo '<li>' . esc_html( sprintf( __( 'The customer can respond until %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $q->key_expires ) ) ) . '</li>';
			}
		}
		if ( $q->responded_at ) {
			if ( 'won' === $q->status ) {
				/* translators: %s: date and time */
				echo '<li>' . esc_html( sprintf( __( 'The customer accepted on %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $q->responded_at ) ) ) . '</li>';
			} elseif ( 'lost' === $q->status ) {
				/* translators: %s: date and time */
				echo '<li>' . esc_html( sprintf( __( 'The customer declined on %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $q->responded_at ) ) );
				if ( '' !== (string) $q->decline_reason ) {
					echo ' ' . esc_html__( 'Reason:', 'exzalted-freight-tracking' ) . ' ' . esc_html( $q->decline_reason );
				}
				echo '</li>';
			}
		}
		if ( $q->shipment_id ) {
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=consignly&action=edit&id=' . (int) $q->shipment_id ) ) . '">' . esc_html__( 'View the linked shipment', 'exzalted-freight-tracking' ) . '</a></li>';
		}
		echo '</ul>';

		if ( 'quoted' === $q->status && null !== $q->quoted_amount ) {
			self::mini_form( 'consignly_resend_quote', (int) $q->id, __( 'Resend price email', 'exzalted-freight-tracking' ), 'secondary' );
		}
		if ( ! $q->shipment_id ) {
			self::mini_form( 'consignly_quote_to_shipment', (int) $q->id, __( 'Create shipment from this quote', 'exzalted-freight-tracking' ), 'secondary' );
			echo '<p class="description">' . esc_html__( 'Use this when the customer accepted outside the portal, for example by phone. It copies the route, service and customer details and sets the quote to Won.', 'exzalted-freight-tracking' ) . '</p>';
		}
	}

	private static function mini_form( $action, $id, $label, $type ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" /><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" />';
		wp_nonce_field( $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	public static function handle_save_quote() {
		self::guard( 'consignly_save_quote' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! $id || ! Consignly_DB::get_quote( $id ) ) {
			self::go( 'consignly-quotes', array( 'consignly_msg' => 'invalid' ) );
		}

		$status = sanitize_key( self::post( 'status' ) );
		if ( ! isset( Consignly_DB::quote_statuses()[ $status ] ) ) {
			$status = 'new';
		}
		$amount = self::post( 'quoted_amount' );
		$amount = '' === $amount ? null : max( 0, (float) str_replace( ',', '.', $amount ) );

		$old = Consignly_DB::get_quote( $id );
		$msg = 'saved';
		if ( 'quoted' === $status && null === $amount ) {
			// A price is required before a quote can be "Quoted".
			$status = $old->status;
			$msg    = 'need_amount';
		}

		$data = array(
			'status'        => $status,
			'quoted_amount' => $amount,
			'internal_note' => self::post_area( 'internal_note' ),
		);
		if ( 'quoted' === $status && 'quoted' !== $old->status ) {
			// Re-opening a quote: forget the earlier answer.
			$data['responded_at']   = null;
			$data['decline_reason'] = '';
		}
		Consignly_DB::update_quote( $id, $data );

		// Email the price once, when the status changes to Quoted.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		if ( 'saved' === $msg && 'quoted' === $status && 'quoted' !== $old->status && ! empty( $_POST['email_customer'] ) ) {
			$msg = Consignly_Flow::send_offer( $id ) ? 'offer_sent' : 'offer_failed';
		}

		do_action( 'consignly_quote_updated', $id, $status );

		self::go(
			'consignly-quotes',
			array(
				'action'        => 'view',
				'id'            => $id,
				'consignly_msg' => $msg,
			)
		);
	}

	public static function handle_resend_quote() {
		self::guard( 'consignly_resend_quote' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		self::go( 'consignly-quotes', array( 'action' => 'view', 'id' => $id, 'consignly_msg' => Consignly_Flow::send_offer( $id ) ? 'resent' : 'resend_failed' ) );
	}

	public static function handle_quote_to_shipment() {
		self::guard( 'consignly_quote_to_shipment' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$quote = $id ? Consignly_DB::get_quote( $id ) : null;
		if ( ! $quote || $quote->shipment_id ) {
			self::go( 'consignly-quotes', array( 'action' => 'view', 'id' => $id, 'consignly_msg' => 'shipment_failed' ) );
		}
		$sid = Consignly_Flow::create_shipment( $quote, false );
		if ( ! $sid ) {
			self::go( 'consignly-quotes', array( 'action' => 'view', 'id' => $id, 'consignly_msg' => 'shipment_failed' ) );
		}
		if ( 'won' !== $quote->status ) {
			Consignly_DB::update_quote( $id, array( 'status' => 'won' ) );
			do_action( 'consignly_quote_updated', $id, 'won' );
		}
		self::go( 'consignly', array( 'action' => 'edit', 'id' => $sid, 'consignly_msg' => 'shipment_created' ) );
	}

	public static function handle_confirm_payment() {
		self::guard( 'consignly_confirm_payment' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		self::go( 'consignly', array( 'action' => 'edit', 'id' => $id, 'consignly_msg' => Consignly_Flow::confirm_payment( $id ) ? 'payment_confirmed' : 'payment_failed' ) );
	}

	public static function handle_delete_quote() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		self::guard( 'consignly_delete_quote_' . $id );
		Consignly_DB::delete_quote( $id );
		self::go( 'consignly-quotes', array( 'consignly_msg' => 'deleted' ) );
	}

	/* ------------------------------------------------------------ CSV columns */

	/**
	 * Column definitions for shipment CSV files.
	 *
	 * One definition drives the export, the import, the downloadable template and the help shown on the
	 * import page, so they can never drift apart. Add-ons can add columns with the
	 * `consignly_shipment_csv_columns` filter, receive imported values through the
	 * `consignly_import_shipment_row` action and fill export cells with `consignly_export_shipment_row`.
	 *
	 * @return array key => array( help, required, export_only, example )
	 */
	public static function shipment_columns() {
		$columns = array(
			'tracking_number' => array(
				'help'     => __( 'Unique ID. A row whose number already exists updates that shipment; a new number creates one.', 'exzalted-freight-tracking' ),
				'required' => true,
			),
			'status'          => array( 'help' => __( 'A status name or slug from your workflow. Unknown values are ignored.', 'exzalted-freight-tracking' ) ),
			'service'         => array( 'help' => __( 'A service name or slug from your settings. Unknown values are ignored.', 'exzalted-freight-tracking' ) ),
			'origin'          => array( 'help' => __( 'Pickup location.', 'exzalted-freight-tracking' ) ),
			'destination'     => array( 'help' => __( 'Delivery location.', 'exzalted-freight-tracking' ) ),
			'customer_name'   => array( 'help' => __( 'Customer name.', 'exzalted-freight-tracking' ) ),
			'customer_email'  => array( 'help' => __( 'Customer email. Customers use it to see this shipment in the portal.', 'exzalted-freight-tracking' ) ),
			'eta'             => array( 'help' => __( 'Estimated delivery date, formatted YYYY-MM-DD.', 'exzalted-freight-tracking' ) ),
			'public_note'     => array( 'help' => __( 'Shown to the customer on the tracking page.', 'exzalted-freight-tracking' ) ),
			'internal_note'   => array( 'help' => __( 'Only visible to your team.', 'exzalted-freight-tracking' ) ),
			'created_at'      => array(
				'help'        => __( 'Export only.', 'exzalted-freight-tracking' ),
				'export_only' => true,
			),
			'updated_at'      => array(
				'help'        => __( 'Export only.', 'exzalted-freight-tracking' ),
				'export_only' => true,
			),
		);

		$clean = array();
		$raw   = apply_filters( 'consignly_shipment_csv_columns', $columns );
		foreach ( is_array( $raw ) ? $raw : $columns as $key => $def ) {
			$key = sanitize_key( $key );
			if ( '' === $key ) {
				continue;
			}
			$clean[ $key ] = wp_parse_args(
				is_array( $def ) ? $def : array(),
				array(
					'help'        => '',
					'required'    => false,
					'export_only' => false,
					'example'     => '',
				)
			);
		}
		if ( ! isset( $clean['tracking_number'] ) ) {
			$clean = array( 'tracking_number' => $columns['tracking_number'] + array( 'export_only' => false, 'example' => '' ) ) + $clean;
		}
		return $clean;
	}

	/**
	 * Columns that can be imported (and appear in the template).
	 *
	 * @return array
	 */
	public static function import_columns() {
		return array_filter(
			self::shipment_columns(),
			static function ( $def ) {
				return empty( $def['export_only'] );
			}
		);
	}

	private static function normalize_header( $h ) {
		$h = strtolower( trim( str_replace( "\xEF\xBB\xBF", '', (string) $h ) ) );
		return preg_replace( '/[\s\-]+/', '_', $h );
	}

	/**
	 * Example rows for the template, built from the statuses and services configured right now.
	 *
	 * @param array $columns Import columns.
	 * @return array[] Rows keyed by column.
	 */
	public static function template_rows( $columns ) {
		$statuses = array_values( Consignly_Settings::workflow_statuses() );
		$services = array();
		foreach ( Consignly_Settings::services() as $s ) {
			$services[] = $s['label'];
		}
		$eta  = gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS );
		$base = array(
			array(
				'tracking_number' => 'EXAMPLE-001',
				'status'          => $statuses[0],
				'service'         => isset( $services[0] ) ? $services[0] : '',
				'origin'          => 'Shanghai, CN',
				'destination'     => 'Rotterdam, NL',
				'customer_name'   => 'Alex Example',
				'customer_email'  => 'alex@example.com',
				'eta'             => $eta,
				'public_note'     => 'Shipment received at origin warehouse',
				'internal_note'   => 'Delete the EXAMPLE rows before importing',
			),
			array(
				'tracking_number' => 'EXAMPLE-002',
				'status'          => isset( $statuses[1] ) ? $statuses[1] : $statuses[0],
				'service'         => isset( $services[1] ) ? $services[1] : ( isset( $services[0] ) ? $services[0] : '' ),
				'origin'          => 'Singapore, SG',
				'destination'     => 'Hamburg, DE',
				'customer_name'   => 'Sam Sample',
				'customer_email'  => 'sam@example.com',
				'eta'             => $eta,
				'public_note'     => '',
				'internal_note'   => '',
			),
		);

		$rows = array();
		foreach ( $base as $example ) {
			$row = array();
			foreach ( $columns as $key => $def ) {
				$row[ $key ] = isset( $example[ $key ] ) ? $example[ $key ] : (string) $def['example'];
			}
			$rows[] = $row;
		}
		return $rows;
	}

	public static function handle_download_template() {
		self::guard( 'consignly_download_template' );
		$cols = self::import_columns();
		self::stream_csv( 'consignly-shipments-template.csv', array_keys( $cols ), self::template_rows( $cols ) );
	}

	/* -------------------------------------------------------------- CSV export */

	/**
	 * A dropdown of published pages for the settings screen.
	 *
	 * @param string $field    Setting key.
	 * @param string $id       HTML id.
	 * @param int    $selected Selected page ID.
	 */
	private static function page_select( $field, $id, $selected ) {
		$pages = get_pages( array( 'post_status' => 'publish' ) );
		echo '<select name="' . esc_attr( Consignly_Settings::OPTION . '[' . $field . ']' ) . '" id="' . esc_attr( $id ) . '">';
		echo '<option value="0">' . esc_html__( '— Select a page —', 'exzalted-freight-tracking' ) . '</option>';
		foreach ( (array) $pages as $page ) {
			echo '<option value="' . esc_attr( (string) $page->ID ) . '"' . selected( $selected, (int) $page->ID, false ) . '>' . esc_html( $page->post_title ? $page->post_title : __( '(no title)', 'exzalted-freight-tracking' ) ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute.
		}
		echo '</select>';
	}

	private static function stream_csv( $filename, $headers, $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- UTF-8 byte order mark so Excel reads accents correctly.
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, $headers, ',', '"', '\\' );
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $headers as $h ) {
				$line[] = Consignly_Security::csv_cell( isset( $row[ $h ] ) ? $row[ $h ] : '' );
			}
			fputcsv( $out, $line, ',', '"', '\\' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	private static function column_has_data( $rows, $col ) {
		foreach ( $rows as $row ) {
			if ( isset( $row[ $col ] ) && ! in_array( (string) $row[ $col ], array( '', '0', '0.00' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build the quote export so it adapts to the form as it is right now.
	 *
	 * Columns: system columns, the built-in form fields that the current form still has (or that still hold
	 * data), one column per custom field in the current form, and one per removed field that still has stored
	 * answers. Custom columns are named after the field label.
	 *
	 * @param array $rows   Quote rows (ARRAY_A).
	 * @param array $schema Normalized form schema.
	 * @return array { headers: string[], rows: array[] }
	 */
	public static function quote_export_table( $rows, $schema ) {
		$core        = Consignly_Form::core_columns();
		$in_form     = array();
		$custom      = array(); // key => label.
		foreach ( $schema['fields'] as $f ) {
			if ( 'content' === $f['type'] ) {
				continue;
			}
			$in_form[ $f['key'] ] = true;
			if ( ! in_array( $f['key'], $core, true ) ) {
				$custom[ $f['key'] ] = $f['label'];
			}
		}

		$decoded = array();
		foreach ( $rows as $i => $row ) {
			$extra = ! empty( $row['extra'] ) ? json_decode( $row['extra'], true ) : array();
			$extra = is_array( $extra ) ? $extra : array();
			foreach ( $extra as $key => $item ) {
				if ( is_array( $item ) && ! isset( $custom[ $key ] ) && isset( $item['label'] ) ) {
					$custom[ $key ] = (string) $item['label']; // Removed from the form, but answers are still stored.
				}
			}
			$decoded[ $i ] = $extra;
		}

		$form_core = array( 'name', 'company', 'email', 'phone', 'service', 'cargo_type', 'origin', 'destination', 'ready_date', 'pieces', 'weight', 'length', 'width', 'height', 'special', 'message' );
		$cols      = array( 'reference', 'status', 'created_at' );
		foreach ( $form_core as $c ) {
			if ( isset( $in_form[ $c ] ) || self::column_has_data( $rows, $c ) ) {
				$cols[] = $c;
			}
		}
		$cols = array_merge( $cols, array( 'estimate', 'quoted_amount', 'internal_note' ) );

		$used    = array_flip( $cols );
		$headers = $cols;
		$map     = array(); // key => header.
		foreach ( $custom as $key => $label ) {
			$h = '' !== trim( (string) $label ) ? (string) $label : (string) $key;
			if ( isset( $used[ $h ] ) ) {
				$h .= ' (' . $key . ')';
			}
			$used[ $h ]  = true;
			$map[ $key ] = $h;
			$headers[]   = $h;
		}

		$out = array();
		foreach ( $rows as $i => $row ) {
			$line = array();
			foreach ( $cols as $c ) {
				$line[ $c ] = isset( $row[ $c ] ) ? $row[ $c ] : '';
			}
			foreach ( $map as $key => $h ) {
				$line[ $h ] = ( isset( $decoded[ $i ][ $key ]['value'] ) ) ? (string) $decoded[ $i ][ $key ]['value'] : '';
			}
			$out[] = $line;
		}

		return array(
			'headers' => $headers,
			'rows'    => $out,
		);
	}

	public static function handle_export_quotes() {
		self::guard( 'consignly_export_quotes' );
		global $wpdb;
		$t     = Consignly_DB::table( 'quotes' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $t ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$table = self::quote_export_table( $rows, Consignly_Form::get_schema() );
		self::stream_csv( 'consignly-quotes-' . gmdate( 'Y-m-d' ) . '.csv', $table['headers'], $table['rows'] );
	}

	public static function handle_export_shipments() {
		self::guard( 'consignly_export_shipments' );
		global $wpdb;
		$t    = Consignly_DB::table( 'shipments' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $t ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cols = array_keys( self::shipment_columns() );
		foreach ( $rows as &$row ) {
			$row = apply_filters( 'consignly_export_shipment_row', $row );
		}
		unset( $row );
		self::stream_csv( 'consignly-shipments-' . gmdate( 'Y-m-d' ) . '.csv', $cols, $rows );
	}

	/* -------------------------------------------------------------- CSV import */

	public static function page_import() {
		$cols     = self::import_columns();
		$statuses = Consignly_Settings::statuses();
		$services = array();
		foreach ( Consignly_Settings::services() as $s ) {
			$services[] = $s['label'];
		}
		$template = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_download_template' ), 'consignly_download_template' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Import shipments', 'exzalted-freight-tracking' ) . '</h1>';
		self::notices();
		?>
		<h2><?php esc_html_e( '1. Get the template', 'exzalted-freight-tracking' ); ?></h2>
		<p><?php esc_html_e( 'The template is built from your current settings, so its example rows use your own statuses and services. Fill it in with Excel, Google Sheets or any spreadsheet app, and save it as CSV.', 'exzalted-freight-tracking' ); ?></p>
		<p><a href="<?php echo esc_url( $template ); ?>" class="button button-secondary"><span class="dashicons dashicons-download" style="margin-top:4px"></span> <?php esc_html_e( 'Download Template', 'exzalted-freight-tracking' ); ?></a></p>

		<h2><?php esc_html_e( '2. Upload your file', 'exzalted-freight-tracking' ); ?></h2>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="consignly_import_csv" />
			<?php wp_nonce_field( 'consignly_import' ); ?>
			<p><input type="file" name="csv" accept=".csv,text/csv" required /></p>
			<?php submit_button( __( 'Import', 'exzalted-freight-tracking' ), 'primary', 'submit', false ); ?>
		</form>

		<h2><?php esc_html_e( 'How importing works', 'exzalted-freight-tracking' ); ?></h2>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'Up to 2,000 rows per file. Commas, semicolons and tabs are detected automatically.', 'exzalted-freight-tracking' ); ?></li>
			<li><?php esc_html_e( 'A tracking number that already exists updates that shipment; a new one creates a shipment.', 'exzalted-freight-tracking' ); ?></li>
			<li><?php esc_html_e( 'Columns you leave out of your file are left untouched on existing shipments. A blank cell in a column you include clears that value (except Status, which is left unchanged).', 'exzalted-freight-tracking' ); ?></li>
			<li><?php esc_html_e( 'Rows whose tracking number starts with EXAMPLE- are skipped, so the template rows are safe if you forget to delete them.', 'exzalted-freight-tracking' ); ?></li>
			<li><?php esc_html_e( 'Rows with a value that cannot be used (unknown status or service, invalid email or date) are still imported, but that value is ignored and the row is counted in the result.', 'exzalted-freight-tracking' ); ?></li>
			<li><?php esc_html_e( 'A file exported from this plugin can be edited and imported again.', 'exzalted-freight-tracking' ); ?></li>
		</ul>

		<h2><?php esc_html_e( 'Columns', 'exzalted-freight-tracking' ); ?></h2>
		<table class="widefat striped consignly-columns">
			<thead><tr>
				<th><?php esc_html_e( 'Column', 'exzalted-freight-tracking' ); ?></th>
				<th><?php esc_html_e( 'Required', 'exzalted-freight-tracking' ); ?></th>
				<th><?php esc_html_e( 'Details', 'exzalted-freight-tracking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $cols as $key => $def ) : ?>
				<tr>
					<td><code><?php echo esc_html( $key ); ?></code></td>
					<td><?php echo $def['required'] ? esc_html__( 'Yes', 'exzalted-freight-tracking' ) : esc_html__( 'No', 'exzalted-freight-tracking' ); ?></td>
					<td>
						<?php echo esc_html( $def['help'] ); ?>
						<?php if ( 'status' === $key ) : ?>
							<br /><strong><?php esc_html_e( 'Current statuses:', 'exzalted-freight-tracking' ); ?></strong> <?php echo esc_html( implode( ', ', $statuses ) ); ?>
						<?php elseif ( 'service' === $key ) : ?>
							<br /><strong><?php esc_html_e( 'Current services:', 'exzalted-freight-tracking' ); ?></strong> <?php echo esc_html( implode( ', ', $services ) ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Resolve a CSV value to an option slug by slug or (case-insensitive) label. '' when there is no match.
	 */
	private static function match_option( $value, $options ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$slug = sanitize_title( $value );
		if ( isset( $options[ $slug ] ) ) {
			return (string) $slug;
		}
		foreach ( $options as $s => $label ) {
			if ( 0 === strcasecmp( (string) $label, $value ) ) {
				return (string) $s;
			}
		}
		return '';
	}

	/**
	 * Turn one CSV row into shipment column values.
	 *
	 * Only columns present in $row are returned, so a partial file never blanks other fields. Values that
	 * cannot be used are dropped and flagged.
	 *
	 * @param array $row    Raw cell values keyed by normalized column name (only columns present in the file).
	 * @param bool  $is_new Whether the shipment is being created.
	 * @return array { data: array, warned: bool }
	 */
	public static function shipment_data_from_row( $row, $is_new ) {
		$statuses = Consignly_Settings::statuses();
		$labels   = array();
		foreach ( Consignly_Settings::services() as $slug => $s ) {
			$labels[ $slug ] = $s['label'];
		}
		$data   = array();
		$warned = false;

		if ( isset( $row['status'] ) && '' !== trim( $row['status'] ) ) {
			$slug = self::match_option( $row['status'], $statuses );
			if ( '' === $slug ) {
				$warned = true;
			} else {
				$data['status'] = $slug;
			}
		}
		if ( $is_new && ! isset( $data['status'] ) ) {
			$data['status'] = Consignly_Settings::default_status();
		}

		if ( isset( $row['service'] ) ) {
			if ( '' === trim( $row['service'] ) ) {
				$data['service'] = '';
			} else {
				$slug = self::match_option( $row['service'], $labels );
				if ( '' === $slug ) {
					$warned = true;
				} else {
					$data['service'] = $slug;
				}
			}
		}

		foreach ( array( 'origin' => 255, 'destination' => 255, 'customer_name' => 190 ) as $key => $max ) {
			if ( isset( $row[ $key ] ) ) {
				$data[ $key ] = mb_substr( sanitize_text_field( $row[ $key ] ), 0, $max );
			}
		}
		foreach ( array( 'public_note', 'internal_note' ) as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$data[ $key ] = sanitize_textarea_field( $row[ $key ] );
			}
		}

		if ( isset( $row['customer_email'] ) ) {
			$raw = trim( $row['customer_email'] );
			if ( '' === $raw ) {
				$data['customer_email'] = '';
			} else {
				$email = sanitize_email( $raw );
				if ( is_email( $email ) ) {
					$data['customer_email'] = mb_substr( $email, 0, 190 );
				} else {
					$warned = true;
				}
			}
		}

		if ( isset( $row['eta'] ) ) {
			$raw = trim( $row['eta'] );
			if ( '' === $raw ) {
				$data['eta'] = '';
			} else {
				$date = self::valid_date( $raw );
				if ( '' !== $date ) {
					$data['eta'] = $date;
				} else {
					$warned = true;
				}
			}
		}

		return array(
			'data'   => $data,
			'warned' => $warned,
		);
	}

	public static function handle_import_csv() {
		self::guard( 'consignly_import' );

		$name = isset( $_FILES['csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['csv']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ext  = wp_check_filetype( $name, array( 'csv' => 'text/csv' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- tmp_name is a server-generated path, validated with is_uploaded_file().
		$tmp = isset( $_FILES['csv']['tmp_name'] ) ? (string) $_FILES['csv']['tmp_name'] : '';

		if ( 'csv' !== $ext['ext'] || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::go( 'consignly-import', array( 'consignly_msg' => 'import_error' ) );
		}

		$result = self::import_file( $tmp );
		if ( ! $result ) {
			self::go( 'consignly-import', array( 'consignly_msg' => 'import_error' ) );
		}

		self::go(
			'consignly-import',
			array(
				'consignly_msg' => 'import_done',
				'created'       => $result['created'],
				'updated'       => $result['updated'],
				'skipped'       => $result['skipped'],
				'warned'        => $result['warned'],
				'ignored'       => rawurlencode( implode( ',', array_slice( $result['ignored'], 0, 8 ) ) ),
			)
		);
	}

	/**
	 * Import shipments from a CSV file on disk.
	 *
	 * @param string $path Path to the CSV file.
	 * @return array|false { created, updated, skipped, warned, ignored[] } or false when the file is unusable.
	 */
	public static function import_file( $path ) {
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return false;
		}

		// Spreadsheet apps in some locales save CSV with semicolons or tabs.
		$first_line = (string) fgets( $handle );
		rewind( $handle );
		$delimiter = ',';
		if ( substr_count( $first_line, ';' ) > substr_count( $first_line, ',' ) ) {
			$delimiter = ';';
		} elseif ( substr_count( $first_line, "\t" ) > substr_count( $first_line, ',' ) ) {
			$delimiter = "\t";
		}

		$header = fgetcsv( $handle, 0, $delimiter, '"', '\\' );
		if ( ! is_array( $header ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$header = array_map( array( __CLASS__, 'normalize_header' ), $header );
		if ( ! in_array( 'tracking_number', $header, true ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		$import_cols = self::import_columns();
		$all_cols    = self::shipment_columns();
		$ignored     = array();
		foreach ( $header as $h ) {
			if ( '' !== $h && ! isset( $import_cols[ $h ] ) && ! isset( $all_cols[ $h ] ) ) {
				$ignored[] = mb_substr( sanitize_text_field( $h ), 0, 40 );
			}
		}

		$created = 0;
		$updated = 0;
		$skipped = 0;
		$warned  = 0;
		$count   = 0;

		while ( ( $cells = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			if ( ++$count > 2000 ) {
				break;
			}
			if ( ! is_array( $cells ) || array( null ) === $cells ) {
				continue;
			}
			$row = array();
			foreach ( $header as $i => $col ) {
				if ( '' !== $col ) {
					$row[ $col ] = isset( $cells[ $i ] ) ? (string) $cells[ $i ] : '';
				}
			}

			$tn = Consignly_Security::clean_tracking( isset( $row['tracking_number'] ) ? $row['tracking_number'] : '' );
			if ( '' === $tn || 0 === strpos( $tn, 'EXAMPLE-' ) ) {
				++$skipped;
				continue;
			}

			$existing = Consignly_DB::get_shipment_by_tracking( $tn );
			$result   = self::shipment_data_from_row( $row, ! $existing );
			$data     = $result['data'];
			if ( $result['warned'] ) {
				++$warned;
			}
			$data['tracking_number'] = $tn;

			if ( $existing ) {
				$new_id = Consignly_DB::save_shipment( $data, (int) $existing->id );
				if ( $new_id && isset( $data['status'] ) && $existing->status !== $data['status'] ) {
					Consignly_DB::add_event( $new_id, $data['status'] );
					do_action( 'consignly_shipment_status_changed', $new_id, $data['status'], $existing->status );
				}
				if ( $new_id ) {
					++$updated;
				} else {
					++$skipped;
				}
			} else {
				$new_id = Consignly_DB::save_shipment( $data, 0 );
				if ( $new_id ) {
					Consignly_DB::add_event( $new_id, $data['status'] );
					++$created;
				} else {
					++$skipped;
				}
			}

			if ( $new_id ) {
				$addon_row = array();
				foreach ( $row as $k => $v ) {
					$addon_row[ $k ] = sanitize_textarea_field( $v );
				}
				/**
				 * Fires for every imported row, with all of its columns (including ones the free plugin
				 * does not know about). Add-ons use this to store their own columns.
				 *
				 * @param int   $new_id    Shipment ID.
				 * @param array $addon_row Sanitized cell values keyed by normalized column name.
				 * @param bool  $is_new    Whether the shipment was just created.
				 */
				do_action( 'consignly_import_shipment_row', $new_id, $addon_row, ! $existing );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'created' => $created,
			'updated' => $updated,
			'skipped' => $skipped,
			'warned'  => $warned,
			'ignored' => $ignored,
		);
	}

	/* ----------------------------------------------------------------- Settings */

	/**
	 * Small helper: name attribute for a settings field.
	 */
	private static function fname( $key ) {
		return esc_attr( Consignly_Settings::OPTION . '[' . $key . ']' );
	}

	private static function render_setup_guide() {
		$rows = array(
			array(
				'tag'   => '[consignly_tracking]',
				'block' => __( 'Shipment Tracking', 'exzalted-freight-tracking' ),
				'what'  => __( 'Public tracking form. Visitors enter a tracking number (and their email, if you require it) and see the status timeline.', 'exzalted-freight-tracking' ),
			),
			array(
				'tag'   => '[consignly_quote_form]',
				'block' => __( 'Freight Quote Form', 'exzalted-freight-tracking' ),
				'what'  => __( 'Multi-step quote request form. Requests appear under Freight Tracking → Quote requests.', 'exzalted-freight-tracking' ),
			),
			array(
				'tag'   => '[consignly_portal]',
				'block' => __( 'Customer Portal', 'exzalted-freight-tracking' ),
				'what'  => __( 'Login-protected account area. Logged-in customers see only the shipments and quote requests that carry their account email address.', 'exzalted-freight-tracking' ),
			),
		);
		?>
		<div class="consignly-help card">
			<h2><?php esc_html_e( 'Setup guide', 'exzalted-freight-tracking' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'Create a page for each form below, add the block (or paste the shortcode), and publish.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'Select your tracking page and portal page under "Pages & access" so emails can link to them.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'Review your statuses, services and email settings below, then add your first shipment under Freight Tracking → Shipments.', 'exzalted-freight-tracking' ); ?></li>
			</ol>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Shortcode', 'exzalted-freight-tracking' ); ?></th>
					<th><?php esc_html_e( 'Block name', 'exzalted-freight-tracking' ); ?></th>
					<th><?php esc_html_e( 'What it does', 'exzalted-freight-tracking' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><code><?php echo esc_html( $row['tag'] ); ?></code></td>
						<td><?php echo esc_html( $row['block'] ); ?></td>
						<td><?php echo esc_html( $row['what'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<strong><?php esc_html_e( 'Optional attribute:', 'exzalted-freight-tracking' ); ?></strong>
				<code>color</code> &mdash;
				<?php esc_html_e( 'overrides the theme color for one shortcode, for example:', 'exzalted-freight-tracking' ); ?>
				<code>[consignly_quote_form color="#e8590c"]</code><br />
				<?php esc_html_e( 'In the block editor, use the Color panel in the block sidebar instead.', 'exzalted-freight-tracking' ); ?>
			</p>
			<p class="description"><?php esc_html_e( 'Customer portal: customers sign in with a normal WordPress account. Records are matched by email address, so make sure the email on a shipment is the same one the customer registered with. If you allow public registration, keep the default email verification step enabled.', 'exzalted-freight-tracking' ); ?></p>

			<h3><?php esc_html_e( 'From quote to shipment', 'exzalted-freight-tracking' ); ?></h3>
			<ol>
				<li><?php esc_html_e( 'A customer submits the quote form. The request appears under Freight Tracking → Quote requests with the status New.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'Open it, enter the Quoted amount, set the status to Quoted and save. The customer is emailed the price with a secure link (no login needed).', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'The link opens your Customer portal page, where the customer accepts or declines. Declining sets the quote to Lost.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'Accepting sets the quote to Won and creates a linked shipment. The customer is emailed the tracking number, or, if "Wait for payment" is on, your payment instructions.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'With "Wait for payment" on, the shipment starts as Awaiting payment. When you have checked the payment, open the shipment and click Confirm payment received: it moves to your first status and the customer is emailed the tracking number.', 'exzalted-freight-tracking' ); ?></li>
				<li><?php esc_html_e( 'From then on, update the shipment status as it moves. Each change is added to the timeline and can be emailed to the customer.', 'exzalted-freight-tracking' ); ?></li>
			</ol>
			<p class="description"><?php esc_html_e( 'The accept/decline link needs a Customer portal page to be selected under "Pages & access". If a customer accepted by phone, use "Create shipment from this quote" on the quote screen.', 'exzalted-freight-tracking' ); ?></p>
		</div>
		<?php
	}

	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'exzalted-freight-tracking' ), '', array( 'response' => 403 ) );
		}
		$get     = array( 'Consignly_Settings', 'get' );
		$engine  = Consignly_Estimator::engine();
		$manager = Consignly_Form::manager();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Freight Tracking settings', 'exzalted-freight-tracking' ); ?></h1>

			<?php self::render_setup_guide(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'consignly_settings_group' ); ?>

				<h2><?php esc_html_e( 'Appearance', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="theme_color"><?php esc_html_e( 'Theme color', 'exzalted-freight-tracking' ); ?></label></th>
						<td>
							<input type="text" id="theme_color" class="consignly-color-field" name="<?php echo self::fname( 'theme_color' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'theme_color' ) ); ?>" data-default-color="#1d4ed8" />
							<p class="description"><?php esc_html_e( 'Used for buttons, highlights, the status timeline and focus outlines on the quote form, tracking form and customer portal. Text on buttons switches between light and dark automatically for readability.', 'exzalted-freight-tracking' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Pages & access', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="tracking_page_id"><?php esc_html_e( 'Tracking page', 'exzalted-freight-tracking' ); ?></label></th>
						<td>
							<?php
							self::page_select( 'tracking_page_id', 'tracking_page_id', (int) call_user_func( $get, 'tracking_page_id' ) );
							?>
							<p class="description"><?php esc_html_e( 'The page with the Shipment Tracking block or [consignly_tracking]. Used for the tracking link in emails.', 'exzalted-freight-tracking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="portal_page_id"><?php esc_html_e( 'Customer portal page', 'exzalted-freight-tracking' ); ?></label></th>
						<td>
							<?php
							self::page_select( 'portal_page_id', 'portal_page_id', (int) call_user_func( $get, 'portal_page_id' ) );
							?>
							<p class="description"><?php esc_html_e( 'The page with the Customer Portal block or [consignly_portal]. Available in emails as {portal_url}.', 'exzalted-freight-tracking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Public tracking privacy', 'exzalted-freight-tracking' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo self::fname( 'require_email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="1" <?php checked( (int) call_user_func( $get, 'require_email' ), 1 ); ?> /> <?php esc_html_e( 'Require the customer email to view a shipment on the public tracking form', 'exzalted-freight-tracking' ); ?></label>
						<p class="description"><?php esc_html_e( 'Recommended. The email must match the one stored on the shipment. This only affects the public tracking form: customers who sign in to the customer portal already prove who they are, so they are never asked for it.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Quote form', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Form mode', 'exzalted-freight-tracking' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo self::fname( 'estimate_mode' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="request" <?php checked( call_user_func( $get, 'estimate_mode' ), 'request' ); ?> /> <?php esc_html_e( 'Request only (no price shown)', 'exzalted-freight-tracking' ); ?></label><br />
							<label><input type="radio" name="<?php echo self::fname( 'estimate_mode' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="estimate" <?php checked( call_user_func( $get, 'estimate_mode' ), 'estimate' ); ?> /> <?php esc_html_e( 'Show an instant estimate, then request a final quote', 'exzalted-freight-tracking' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="estimate_disclaimer"><?php esc_html_e( 'Estimate disclaimer', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="estimate_disclaimer" name="<?php echo self::fname( 'estimate_disclaimer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'estimate_disclaimer' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="consent_text"><?php esc_html_e( 'Consent checkbox text', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="consent_text" name="<?php echo self::fname( 'consent_text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'consent_text' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Form fields', 'exzalted-freight-tracking' ); ?></th>
						<td>
							<p>
								<?php
								/* translators: %s: name of whatever currently manages the form fields */
								echo esc_html( sprintf( __( 'The form fields are currently provided by %s.', 'exzalted-freight-tracking' ), $manager['label'] ) );
								?>
								<?php if ( ! empty( $manager['manage_url'] ) ) : ?>
									<a href="<?php echo esc_url( $manager['manage_url'] ); ?>"><?php esc_html_e( 'Manage form', 'exzalted-freight-tracking' ); ?></a>
								<?php endif; ?>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Services & estimates', 'exzalted-freight-tracking' ); ?></h2>
				<?php if ( 'simple' !== $engine['id'] ) : ?>
					<div class="notice notice-info inline"><p>
						<?php
						/* translators: %s: name of the active estimate engine */
						echo esc_html( sprintf( __( 'Estimates are currently calculated by %s. The simple formula below is only a fallback.', 'exzalted-freight-tracking' ), $engine['label'] ) );
						?>
						<?php if ( ! empty( $engine['manage_url'] ) ) : ?>
							<a href="<?php echo esc_url( $engine['manage_url'] ); ?>"><?php esc_html_e( 'Manage formulas', 'exzalted-freight-tracking' ); ?></a>
						<?php endif; ?>
					</p></div>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="services"><?php esc_html_e( 'Services', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="services" name="<?php echo self::fname( 'services' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="6" class="large-text code"><?php echo esc_textarea( (string) call_user_func( $get, 'services' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One service per line: Name | base price | price per kg. Estimate = base + (per kg × weight). Use 0 for either value if it does not apply.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="currency"><?php esc_html_e( 'Currency symbol', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="small-text" id="currency" name="<?php echo self::fname( 'currency' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'currency' ) ); ?>" maxlength="8" /></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Status workflow', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="statuses"><?php esc_html_e( 'Statuses', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="statuses" name="<?php echo self::fname( 'statuses' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="8" class="large-text code"><?php echo esc_textarea( (string) call_user_func( $get, 'statuses' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One status per line, in the order they normally occur. Minimum two. Renaming a status gives it a new internal ID: shipments that already use the old name keep it (shown as "no longer in your workflow") until you change them.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Emails', 'exzalted-freight-tracking' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo self::fname( 'notify_on_status' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="1" <?php checked( (int) call_user_func( $get, 'notify_on_status' ), 1 ); ?> /> <?php esc_html_e( 'Tick "notify customer" by default when updating a shipment', 'exzalted-freight-tracking' ); ?></label></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Emails', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="from_name"><?php esc_html_e( 'Sender name', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="regular-text" id="from_name" name="<?php echo self::fname( 'from_name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'from_name' ) ); ?>" maxlength="80" />
						<p class="description"><?php esc_html_e( 'Shown as the sender of emails sent by this plugin. Defaults to the site title.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="from_email"><?php esc_html_e( 'Sender email', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="email" class="regular-text" id="from_email" name="<?php echo self::fname( 'from_email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'from_email' ) ); ?>" placeholder="shipping@yourcompany.com" />
						<p class="description"><?php esc_html_e( 'Use an address on your own domain so customers see your company as the sender. Leave empty to use the WordPress default. For reliable delivery, make sure your mail server or SMTP plugin is authorised to send for that domain (SPF/DKIM); otherwise messages may be marked as spam, or the sender may be overridden by your SMTP plugin.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="admin_email"><?php esc_html_e( 'Notification email', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="email" class="regular-text" id="admin_email" name="<?php echo self::fname( 'admin_email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'admin_email' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Where new quote requests are sent. Defaults to the site admin email. The customer’s address is set as Reply-To, so you can reply directly.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
				</table>
				<p class="description"><?php esc_html_e( 'Shipment placeholders: {customer_name} {tracking_number} {status} {origin} {destination} {eta} {note} {tracking_url} {portal_url} {site_name}. Quote placeholders: {name} {reference} {origin} {destination} {service} {estimate_line} {portal_url} {site_name}.', 'exzalted-freight-tracking' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="status_subject"><?php esc_html_e( 'Status update: subject', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="status_subject" name="<?php echo self::fname( 'status_subject' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'status_subject' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="status_body"><?php esc_html_e( 'Status update: body', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="status_body" name="<?php echo self::fname( 'status_body' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="7" class="large-text"><?php echo esc_textarea( (string) call_user_func( $get, 'status_body' ) ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="quote_subject"><?php esc_html_e( 'Quote confirmation: subject', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="quote_subject" name="<?php echo self::fname( 'quote_subject' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'quote_subject' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="quote_body"><?php esc_html_e( 'Quote confirmation: body', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="quote_body" name="<?php echo self::fname( 'quote_body' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="7" class="large-text"><?php echo esc_textarea( (string) call_user_func( $get, 'quote_body' ) ); ?></textarea></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Quote offers and payment', 'exzalted-freight-tracking' ); ?></h2>
				<p class="description"><?php esc_html_e( 'When you set a quote to Quoted, the customer is emailed the price with a secure link to accept or decline it, no login needed. Accepting sets the quote to Won and creates a linked shipment. Declining sets it to Lost. The link opens on your Customer portal page.', 'exzalted-freight-tracking' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Price email', 'exzalted-freight-tracking' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo self::fname( 'quote_auto_email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="1" <?php checked( (int) call_user_func( $get, 'quote_auto_email' ), 1 ); ?> /> <?php esc_html_e( 'Tick "email the price to the customer" by default when setting a quote to Quoted', 'exzalted-freight-tracking' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="quote_valid_days"><?php esc_html_e( 'Quote valid for (days)', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="number" min="0" max="365" class="small-text" id="quote_valid_days" name="<?php echo self::fname( 'quote_valid_days' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'quote_valid_days' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'After this many days the link stops working and the customer is asked to request a new quote. Use 0 for no expiry.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Payment', 'exzalted-freight-tracking' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo self::fname( 'require_payment' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="1" <?php checked( (int) call_user_func( $get, 'require_payment' ), 1 ); ?> /> <?php esc_html_e( 'Wait for payment: accepted quotes create a shipment as "Awaiting payment" until I click "Confirm payment received"', 'exzalted-freight-tracking' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: the shipment starts immediately and the customer receives the tracking number.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="payment_instructions"><?php esc_html_e( 'Payment instructions', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="payment_instructions" name="<?php echo self::fname( 'payment_instructions' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="4" class="large-text"><?php echo esc_textarea( (string) call_user_func( $get, 'payment_instructions' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Bank details or a payment link. Shown to the customer after they accept, and included in the acceptance email.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="quoted_subject"><?php esc_html_e( 'Price email: subject', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="quoted_subject" name="<?php echo self::fname( 'quoted_subject' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'quoted_subject' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="quoted_body"><?php esc_html_e( 'Price email: body', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="quoted_body" name="<?php echo self::fname( 'quoted_body' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="9" class="large-text"><?php echo esc_textarea( (string) call_user_func( $get, 'quoted_body' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Placeholders: {name} {reference} {origin} {destination} {service} {amount} {valid_until_line} {quote_link} {portal_url} {site_name}. Keep {quote_link}: it is the customer’s secure accept/decline link.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="accepted_subject"><?php esc_html_e( 'Acceptance email: subject', 'exzalted-freight-tracking' ); ?></label></th>
						<td><input type="text" class="large-text" id="accepted_subject" name="<?php echo self::fname( 'accepted_subject' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="<?php echo esc_attr( (string) call_user_func( $get, 'accepted_subject' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="accepted_body"><?php esc_html_e( 'Acceptance email: body', 'exzalted-freight-tracking' ); ?></label></th>
						<td><textarea id="accepted_body" name="<?php echo self::fname( 'accepted_body' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" rows="7" class="large-text"><?php echo esc_textarea( (string) call_user_func( $get, 'accepted_body' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Same placeholders as above, plus {next_steps}: the tracking number and link, or your payment instructions when payment is required.', 'exzalted-freight-tracking' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Data', 'exzalted-freight-tracking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall', 'exzalted-freight-tracking' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo self::fname( 'delete_on_uninstall' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fname(). ?>" value="1" <?php checked( (int) call_user_func( $get, 'delete_on_uninstall' ), 1 ); ?> /> <?php esc_html_e( 'Delete all shipments, quotes and settings when the plugin is deleted', 'exzalted-freight-tracking' ); ?></label></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
