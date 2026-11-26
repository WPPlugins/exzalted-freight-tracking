<?php
/**
 * Customer portal: logged-in customers see their own shipments and quote requests.
 *
 * Records are matched to the account by email address (case-insensitive): a shipment whose
 * "customer email" equals the logged-in user's email, and quote requests submitted with it.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Portal {

	const PER_PAGE = 10;

	/**
	 * Hooks.
	 */
	public static function init() {
		// Late priority so other plugins (for example WooCommerce "My account" redirects) cannot override it.
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), PHP_INT_MAX, 3 );
		add_filter( 'login_form_middle', array( __CLASS__, 'login_marker' ) );
	}

	/**
	 * Hidden field that marks a login that started on the portal page.
	 *
	 * @param string $content Existing content.
	 * @return string
	 */
	public static function login_marker( $content ) {
		if ( ! self::$rendering_login ) {
			return $content;
		}
		return $content . '<input type="hidden" name="consignly_portal_login" value="1" />';
	}

	/**
	 * After logging in from the portal page, send the customer back to the portal.
	 *
	 * @param string           $redirect_to           Destination chosen by WordPress or another plugin.
	 * @param string           $requested_redirect_to Destination requested by the form.
	 * @param WP_User|WP_Error $user                  Logged-in user, or an error.
	 * @return string
	 */
	public static function login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core handles the login nonce-less form; this only chooses a safe redirect.
		if ( empty( $_POST['consignly_portal_login'] ) || ! ( $user instanceof WP_User ) || '' === (string) $requested_redirect_to ) {
			return $redirect_to;
		}
		$safe = wp_validate_redirect( $requested_redirect_to, '' );
		return '' !== $safe ? $safe : $redirect_to;
	}

	/** @var bool True while the portal login form is being generated. */
	private static $rendering_login = false;

	/**
	 * The email used to match records to the current user.
	 *
	 * Security note: only accounts whose email ownership is verified should reach this page.
	 * WordPress's default registration emails a password-set link, which verifies ownership.
	 *
	 * @return string
	 */
	public static function current_email() {
		$user  = wp_get_current_user();
		$email = $user && $user->exists() ? $user->user_email : '';
		$email = apply_filters( 'consignly_portal_user_email', $email, $user );
		return is_email( $email ) ? $email : '';
	}

	private static function base_url() {
		$url = is_singular() ? get_permalink() : '';
		return $url ? $url : home_url( '/' );
	}

	private static function clean_url( $extra = array() ) {
		$base = remove_query_arg( array( 'consignly_tab', 'consignly_view', 'consignly_paged' ), self::base_url() );
		return $extra ? add_query_arg( $extra, $base ) : $base;
	}

	/**
	 * @param array|string $atts Shortcode attributes (color).
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array( 'color' => '' ), is_array( $atts ) ? $atts : array(), 'consignly_portal' );
		Consignly_Tracking::enqueue();

		ob_start();
		echo '<div class="consignly consignly-portal" style="' . esc_attr( Consignly_Settings::accent_style( $atts['color'] ) ) . '">';

		// A quote link from an email (secret key) or from "My quote requests" (logged-in owner).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view; actions are POSTs with their own nonce.
		if ( isset( $_GET['consignly_quote'] ) ) {
			$quote_id = absint( $_GET['consignly_quote'] );
			$quote_key = isset( $_GET['consignly_key'] ) ? sanitize_text_field( wp_unslash( $_GET['consignly_key'] ) ) : '';
			// phpcs:enable
			echo Consignly_Flow::render( $quote_id, $quote_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside the renderer.
			if ( is_user_logged_in() ) {
				echo '<p class="consignly-small"><a href="' . esc_url( self::clean_url( array( 'consignly_tab' => 'quotes' ) ) ) . '">&larr; ' . esc_html__( 'Back to my account', 'exzalted-freight-tracking' ) . '</a></p>';
			}
			echo '</div>';
			return ob_get_clean();
		}

		if ( ! is_user_logged_in() ) {
			self::render_login();
		} else {
			$email = self::current_email();
			if ( '' === $email ) {
				echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'Your account has no valid email address, so we cannot find your shipments.', 'exzalted-freight-tracking' ) . '</p>';
			} else {
				self::render_account( $email );
			}
		}

		echo '</div>';
		return ob_get_clean();
	}

	private static function render_login() {
		$redirect = self::base_url();
		echo '<p>' . esc_html__( 'Please log in to view your shipments and quote requests.', 'exzalted-freight-tracking' ) . '</p>';
		echo '<div class="consignly-login">';
		self::$rendering_login = true;
		echo wp_login_form( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-generated, escaped markup.
			array(
				'echo'     => false,
				'redirect' => $redirect,
				'remember' => true,
			)
		);
		self::$rendering_login = false;
		echo '</div>';
		echo '<p class="consignly-small"><a href="' . esc_url( wp_lostpassword_url( $redirect ) ) . '">' . esc_html__( 'Lost your password?', 'exzalted-freight-tracking' ) . '</a>';
		if ( get_option( 'users_can_register' ) ) {
			echo ' &middot; <a href="' . esc_url( wp_registration_url() ) . '">' . esc_html__( 'Create an account', 'exzalted-freight-tracking' ) . '</a>';
		}
		echo '</p>';
	}

	private static function render_account( $email ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only views of the user's own data.
		$tab   = ( isset( $_GET['consignly_tab'] ) && 'quotes' === sanitize_key( wp_unslash( $_GET['consignly_tab'] ) ) ) ? 'quotes' : 'shipments';
		$view  = isset( $_GET['consignly_view'] ) ? Consignly_Security::clean_tracking( sanitize_text_field( wp_unslash( $_GET['consignly_view'] ) ) ) : '';
		$paged = isset( $_GET['consignly_paged'] ) ? max( 1, absint( $_GET['consignly_paged'] ) ) : 1;
		// phpcs:enable

		echo '<p class="consignly-portal__who">';
		/* translators: %s: customer email address */
		echo esc_html( sprintf( __( 'Signed in as %s', 'exzalted-freight-tracking' ), $email ) );
		echo ' &middot; <a href="' . esc_url( wp_logout_url( self::clean_url() ) ) . '">' . esc_html__( 'Log out', 'exzalted-freight-tracking' ) . '</a></p>';

		echo '<nav class="consignly-tabs" aria-label="' . esc_attr__( 'Account sections', 'exzalted-freight-tracking' ) . '">';
		printf(
			'<a href="%s"%s>%s</a>',
			esc_url( self::clean_url() ),
			'shipments' === $tab ? ' aria-current="page" class="is-active"' : '',
			esc_html__( 'My shipments', 'exzalted-freight-tracking' )
		);
		printf(
			'<a href="%s"%s>%s</a>',
			esc_url( self::clean_url( array( 'consignly_tab' => 'quotes' ) ) ),
			'quotes' === $tab ? ' aria-current="page" class="is-active"' : '',
			esc_html__( 'My quote requests', 'exzalted-freight-tracking' )
		);
		echo '</nav>';

		if ( 'quotes' === $tab ) {
			self::render_quotes( $email, $paged );
			return;
		}

		if ( '' !== $view ) {
			self::render_detail( $email, $view );
			return;
		}

		self::render_shipments( $email, $paged );
	}

	private static function render_detail( $email, $tracking ) {
		$shipment = Consignly_DB::get_shipment_by_tracking( $tracking );

		// Ownership check: the shipment must carry this account's email.
		if ( ! $shipment || 0 !== strcasecmp( $email, (string) $shipment->customer_email ) ) {
			echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'We could not find that shipment on your account.', 'exzalted-freight-tracking' ) . '</p>';
		} else {
			echo Consignly_Tracking::shipment_card( $shipment ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside shipment_card().
		}
		echo '<p><a href="' . esc_url( self::clean_url() ) . '">&larr; ' . esc_html__( 'Back to my shipments', 'exzalted-freight-tracking' ) . '</a></p>';
	}

	private static function render_shipments( $email, $paged ) {
		$total = Consignly_DB::count_shipments_by_email( $email );
		if ( ! $total ) {
			echo '<p>' . esc_html__( 'No shipments are linked to your email address yet.', 'exzalted-freight-tracking' ) . '</p>';
			return;
		}

		$rows     = Consignly_DB::get_shipments_by_email( $email, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$statuses = Consignly_Settings::statuses();

		echo '<div class="consignly-table-wrap"><table class="consignly-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Tracking number', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Route', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'ETA', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Updated', 'exzalted-freight-tracking' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $s ) {
			$label = Consignly_Settings::status_label( $s->status );
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Tracking number', 'exzalted-freight-tracking' ) . '"><a href="' . esc_url( self::clean_url( array( 'consignly_view' => $s->tracking_number ) ) ) . '"><strong>' . esc_html( $s->tracking_number ) . '</strong></a></td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'exzalted-freight-tracking' ) . '"><span class="consignly-badge consignly-badge--' . esc_attr( sanitize_html_class( $s->status ) ) . '">' . esc_html( $label ) . '</span></td>';
			echo '<td data-label="' . esc_attr__( 'Route', 'exzalted-freight-tracking' ) . '">' . esc_html( implode( ' → ', array_filter( array( $s->origin, $s->destination ) ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'ETA', 'exzalted-freight-tracking' ) . '">' . esc_html( Consignly_DB::format_date( $s->eta ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Updated', 'exzalted-freight-tracking' ) . '">' . esc_html( Consignly_DB::format_dt( $s->updated_at, false ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		self::pagination( $total, $paged, array() );
	}

	private static function render_quotes( $email, $paged ) {
		$total = Consignly_DB::count_quotes_by_email( $email );
		if ( ! $total ) {
			echo '<p>' . esc_html__( 'You have not submitted any quote requests with this email address.', 'exzalted-freight-tracking' ) . '</p>';
			return;
		}

		$rows     = Consignly_DB::get_quotes_by_email( $email, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$statuses = Consignly_DB::quote_statuses();
		$services = Consignly_Settings::services();

		echo '<div class="consignly-table-wrap"><table class="consignly-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Reference', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Date', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Service', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Route', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'exzalted-freight-tracking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Quoted amount', 'exzalted-freight-tracking' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $q ) {
			$label   = isset( $statuses[ $q->status ] ) ? $statuses[ $q->status ] : $q->status;
			$service = isset( $services[ $q->service ] ) ? $services[ $q->service ]['label'] : $q->service;
			$amount  = null === $q->quoted_amount ? '—' : Consignly_Estimator::format( $q->quoted_amount );
			echo '<tr>';
			$respond = '';
			if ( 'quoted' === $q->status && ! Consignly_Flow::is_expired( $q ) ) {
				$respond = '<br /><a href="' . esc_url( Consignly_Flow::link( $q->id ) ) . '">' . esc_html__( 'Review and respond', 'exzalted-freight-tracking' ) . '</a>';
			}
			echo '<td data-label="' . esc_attr__( 'Reference', 'exzalted-freight-tracking' ) . '"><strong>' . esc_html( $q->reference ) . '</strong>' . $respond . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			echo '<td data-label="' . esc_attr__( 'Date', 'exzalted-freight-tracking' ) . '">' . esc_html( Consignly_DB::format_dt( $q->created_at, false ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Service', 'exzalted-freight-tracking' ) . '">' . esc_html( $service ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Route', 'exzalted-freight-tracking' ) . '">' . esc_html( implode( ' → ', array_filter( array( $q->origin, $q->destination ) ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'exzalted-freight-tracking' ) . '"><span class="consignly-badge consignly-badge--q-' . esc_attr( sanitize_html_class( $q->status ) ) . '">' . esc_html( $label ) . '</span></td>';
			echo '<td data-label="' . esc_attr__( 'Quoted amount', 'exzalted-freight-tracking' ) . '">' . esc_html( $amount ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		self::pagination( $total, $paged, array( 'consignly_tab' => 'quotes' ) );
	}

	private static function pagination( $total, $paged, $args ) {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages <= 1 ) {
			return;
		}
		echo '<nav class="consignly-pager" aria-label="' . esc_attr__( 'Pagination', 'exzalted-freight-tracking' ) . '">';
		if ( $paged > 1 ) {
			echo '<a href="' . esc_url( self::clean_url( array_merge( $args, array( 'consignly_paged' => $paged - 1 ) ) ) ) . '">&larr; ' . esc_html__( 'Previous', 'exzalted-freight-tracking' ) . '</a> ';
		}
		/* translators: 1: current page, 2: total pages */
		echo '<span>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'exzalted-freight-tracking' ), $paged, $pages ) ) . '</span>';
		if ( $paged < $pages ) {
			echo ' <a href="' . esc_url( self::clean_url( array_merge( $args, array( 'consignly_paged' => $paged + 1 ) ) ) ) . '">' . esc_html__( 'Next', 'exzalted-freight-tracking' ) . ' &rarr;</a>';
		}
		echo '</nav>';
	}
}
