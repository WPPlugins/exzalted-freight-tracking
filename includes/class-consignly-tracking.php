<?php
/**
 * Public tracking lookup.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Tracking {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_nocache' ) );
	}

	/**
	 * Keep tracking results out of page caches.
	 */
	public static function maybe_nocache() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only lookup, no state change.
		if ( isset( $_GET['consignly_tn'] ) || isset( $_GET['consignly_view'] ) || isset( $_GET['consignly_quote'] ) ) {
			nocache_headers();
		}
		// The quote link carries a secret key: keep it out of Referer headers and search engines.
		if ( isset( $_GET['consignly_key'] ) && ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		// phpcs:enable
	}

	public static function enqueue() {
		wp_enqueue_style( 'consignly-frontend' );
	}

	/**
	 * Render the tracking form and, when a number is submitted, the result.
	 *
	 * @param array|string $atts Shortcode attributes (color).
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array( 'color' => '' ), is_array( $atts ) ? $atts : array(), 'consignly_tracking' );
		self::enqueue();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only public lookup (GET), no state change.
		$tn    = isset( $_GET['consignly_tn'] ) ? Consignly_Security::clean_tracking( sanitize_text_field( wp_unslash( $_GET['consignly_tn'] ) ) ) : '';
		$email = isset( $_GET['consignly_email'] ) ? sanitize_email( wp_unslash( $_GET['consignly_email'] ) ) : '';
		// phpcs:enable

		$require_email = (bool) Consignly_Settings::get( 'require_email' );

		ob_start();
		echo '<div class="consignly consignly-tracking" style="' . esc_attr( Consignly_Settings::accent_style( $atts['color'] ) ) . '">';
		echo '<form class="consignly-track-form" method="get">';

		if ( ! get_option( 'permalink_structure' ) ) {
			echo '<input type="hidden" name="p" value="' . esc_attr( (string) get_queried_object_id() ) . '" />';
		}

		echo '<div class="consignly-field"><label for="consignly_tn">' . esc_html__( 'Tracking number', 'exzalted-freight-tracking' ) . '</label>';
		echo '<input type="text" id="consignly_tn" name="consignly_tn" value="' . esc_attr( $tn ) . '" maxlength="64" required autocomplete="off" /></div>';

		if ( $require_email ) {
			echo '<div class="consignly-field"><label for="consignly_email">' . esc_html__( 'Email address used for this shipment', 'exzalted-freight-tracking' ) . '</label>';
			echo '<input type="email" id="consignly_email" name="consignly_email" value="' . esc_attr( $email ) . '" maxlength="190" required /></div>';
		}

		echo '<button type="submit" class="consignly-button">' . esc_html__( 'Track shipment', 'exzalted-freight-tracking' ) . '</button>';
		echo '</form>';

		if ( '' !== $tn ) {
			echo '<div class="consignly-result" aria-live="polite">';
			echo self::render_result( $tn, $email, $require_email ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside render_result().
			echo '</div>';
		}

		echo '</div>';
		return ob_get_clean();
	}

	private static function render_result( $tn, $email, $require_email ) {
		if ( Consignly_Security::hit( 'track', 20, 10 * MINUTE_IN_SECONDS ) ) {
			return '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'Too many lookups. Please wait a few minutes and try again.', 'exzalted-freight-tracking' ) . '</p>';
		}

		$shipment = Consignly_DB::get_shipment_by_tracking( $tn );

		// Same message for "not found" and "email mismatch" so numbers cannot be enumerated.
		if ( ! $shipment || ( $require_email && ( '' === $email || 0 !== strcasecmp( $email, $shipment->customer_email ) ) ) ) {
			return '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'No shipment found for those details. Please check and try again.', 'exzalted-freight-tracking' ) . '</p>';
		}

		return self::shipment_card( $shipment );
	}

	/**
	 * The shipment status card with timeline. Shared with the customer portal.
	 * Only public fields are shown: never the customer details or internal notes.
	 *
	 * @param object $shipment Shipment row.
	 * @return string Escaped HTML.
	 */
	public static function shipment_card( $shipment ) {
		$statuses = Consignly_Settings::statuses();
		$label    = Consignly_Settings::status_label( $shipment->status );
		$events   = Consignly_DB::get_events( $shipment->id );
		$services = Consignly_Settings::services();

		ob_start();
		?>
		<div class="consignly-card">
			<p class="consignly-card__number">
				<?php esc_html_e( 'Tracking number', 'exzalted-freight-tracking' ); ?>:
				<strong><?php echo esc_html( $shipment->tracking_number ); ?></strong>
			</p>
			<p><span class="consignly-badge consignly-badge--<?php echo esc_attr( sanitize_html_class( $shipment->status ) ); ?>"><?php echo esc_html( $label ); ?></span></p>
			<dl class="consignly-details">
				<?php if ( $shipment->origin ) : ?>
					<div><dt><?php esc_html_e( 'From', 'exzalted-freight-tracking' ); ?></dt><dd><?php echo esc_html( $shipment->origin ); ?></dd></div>
				<?php endif; ?>
				<?php if ( $shipment->destination ) : ?>
					<div><dt><?php esc_html_e( 'To', 'exzalted-freight-tracking' ); ?></dt><dd><?php echo esc_html( $shipment->destination ); ?></dd></div>
				<?php endif; ?>
				<?php if ( $shipment->service && isset( $services[ $shipment->service ] ) ) : ?>
					<div><dt><?php esc_html_e( 'Service', 'exzalted-freight-tracking' ); ?></dt><dd><?php echo esc_html( $services[ $shipment->service ]['label'] ); ?></dd></div>
				<?php endif; ?>
				<?php if ( $shipment->eta ) : ?>
					<div><dt><?php esc_html_e( 'Estimated delivery', 'exzalted-freight-tracking' ); ?></dt><dd><?php echo esc_html( Consignly_DB::format_date( $shipment->eta ) ); ?></dd></div>
				<?php endif; ?>
			</dl>
			<?php if ( $shipment->public_note ) : ?>
				<p class="consignly-note"><?php echo esc_html( $shipment->public_note ); ?></p>
			<?php endif; ?>

			<?php if ( $events ) : ?>
				<h3 class="consignly-timeline-title"><?php esc_html_e( 'Shipment history', 'exzalted-freight-tracking' ); ?></h3>
				<ol class="consignly-timeline">
					<?php foreach ( $events as $event ) : ?>
						<li>
							<span class="consignly-timeline__status"><?php echo esc_html( Consignly_Settings::status_label( $event->status ) ); ?></span>
							<span class="consignly-timeline__meta">
								<?php echo esc_html( Consignly_DB::format_dt( $event->event_time ) ); ?>
								<?php echo $event->location ? ' &middot; ' . esc_html( $event->location ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static entity plus escaped value. ?>
							</span>
							<?php if ( $event->note ) : ?>
								<span class="consignly-timeline__note"><?php echo esc_html( $event->note ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
