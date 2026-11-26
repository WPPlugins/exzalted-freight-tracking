<?php
/**
 * Multi-step quote request form and submission handler (schema driven).
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Quotes {

	public static function init() {
		add_action( 'admin_post_nopriv_consignly_submit_quote', array( __CLASS__, 'handle_submit' ) );
		add_action( 'admin_post_consignly_submit_quote', array( __CLASS__, 'handle_submit' ) );
		add_action( 'wp_ajax_nopriv_consignly_nonce', array( __CLASS__, 'ajax_nonce' ) );
		add_action( 'wp_ajax_consignly_nonce', array( __CLASS__, 'ajax_nonce' ) );
	}

	/**
	 * Hand out a fresh form token. Full-page caches can serve a page whose embedded token has expired;
	 * the form script replaces it with this one when the page loads. POST requests are not cached.
	 */
	public static function ajax_nonce() {
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'consignly_quote' ) ) );
	}

	public static function cargo_types() {
		return apply_filters(
			'consignly_cargo_types',
			array(
				'general'    => __( 'General cargo', 'exzalted-freight-tracking' ),
				'pallets'    => __( 'Palletised goods', 'exzalted-freight-tracking' ),
				'parcels'    => __( 'Parcels / documents', 'exzalted-freight-tracking' ),
				'fragile'    => __( 'Fragile', 'exzalted-freight-tracking' ),
				'perishable' => __( 'Perishable / temperature controlled', 'exzalted-freight-tracking' ),
				'hazardous'  => __( 'Dangerous goods', 'exzalted-freight-tracking' ),
				'oversized'  => __( 'Oversized / project cargo', 'exzalted-freight-tracking' ),
			)
		);
	}

	/* ------------------------------------------------------------------- Render */

	/**
	 * Render the quote form. Used by the block and the [consignly_quote_form] shortcode.
	 *
	 * @param array|string $atts Shortcode attributes (color).
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array( 'color' => '' ), is_array( $atts ) ? $atts : array(), 'consignly_quote_form' );

		wp_enqueue_style( 'consignly-frontend' );
		wp_enqueue_script( 'consignly-quote' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only flags set by our own redirect.
		$sent = isset( $_GET['consignly_sent'] ) ? sanitize_text_field( wp_unslash( $_GET['consignly_sent'] ) ) : '';
		$ref  = isset( $_GET['consignly_ref'] ) ? preg_replace( '/[^A-Z0-9\-]/', '', strtoupper( sanitize_text_field( wp_unslash( $_GET['consignly_ref'] ) ) ) ) : '';
		$err  = isset( $_GET['consignly_err'] ) ? sanitize_key( wp_unslash( $_GET['consignly_err'] ) ) : '';
		// phpcs:enable

		$style = Consignly_Settings::accent_style( $atts['color'] );

		ob_start();
		echo '<div class="consignly consignly-quote" id="consignly-quote" style="' . esc_attr( $style ) . '">';

		if ( '' !== $sent ) {
			echo '<div class="consignly-notice consignly-notice--success" role="status">';
			echo '<p><strong>' . esc_html__( 'Thank you! Your request has been received.', 'exzalted-freight-tracking' ) . '</strong></p>';
			if ( '' !== $ref ) {
				/* translators: %s: quote reference number */
				echo '<p>' . esc_html( sprintf( __( 'Your reference: %s', 'exzalted-freight-tracking' ), $ref ) ) . '</p>';
				$estimate = get_transient( 'consignly_est_' . $ref );
				if ( false !== $estimate && 'estimate' === Consignly_Settings::get( 'estimate_mode' ) ) {
					/* translators: %s: formatted price */
					echo '<p>' . esc_html( sprintf( __( 'Estimated price: %s', 'exzalted-freight-tracking' ), Consignly_Estimator::format( $estimate ) ) ) . '</p>';
					echo '<p class="consignly-small">' . esc_html( Consignly_Settings::get( 'estimate_disclaimer' ) ) . '</p>';
				}
			}
			echo '</div></div>';
			return ob_get_clean();
		}

		if ( '' !== $err ) {
			$messages = array(
				'missing' => __( 'Please complete all required fields.', 'exzalted-freight-tracking' ),
				'email'   => __( 'Please enter a valid email address.', 'exzalted-freight-tracking' ),
				'field'   => __( 'Some answers look invalid. Please check the form and try again.', 'exzalted-freight-tracking' ),
				'invalid' => __( 'Your session expired. Please reload the page and try again.', 'exzalted-freight-tracking' ),
				'rate'    => __( 'Too many requests. Please try again later.', 'exzalted-freight-tracking' ),
				'failed'  => __( 'Sorry, we could not save your request. Please try again.', 'exzalted-freight-tracking' ),
			);
			$msg = isset( $messages[ $err ] ) ? $messages[ $err ] : $messages['failed'];
			echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html( $msg ) . '</p>';
		}

		$schema = Consignly_Form::get_schema();
		$mode   = Consignly_Settings::get( 'estimate_mode' );
		$config = array(
			'mode'       => $mode,
			'restUrl'    => 'estimate' === $mode ? esc_url_raw( rest_url( 'consignly/v1/estimate' ) ) : '',
			'ajaxUrl'    => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'disclaimer' => Consignly_Settings::get( 'estimate_disclaimer' ),
			'estimate'   => __( 'Estimated price:', 'exzalted-freight-tracking' ),
			'step'       => __( 'Step', 'exzalted-freight-tracking' ),
		);

		// Pre-fill name and email for logged-in users.
		$prefill = array();
		if ( is_user_logged_in() ) {
			$user    = wp_get_current_user();
			$prefill = array(
				'name'  => $user->display_name,
				'email' => $user->user_email,
			);
		}
		$prefill = apply_filters( 'consignly_quote_prefill', $prefill );

		$by_step = array();
		foreach ( $schema['fields'] as $f ) {
			$by_step[ $f['step'] ][] = $f;
		}

		?>
		<form class="consignly-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-consignly="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<input type="hidden" name="action" value="consignly_submit_quote" />
			<?php wp_nonce_field( 'consignly_quote' ); ?>
			<div class="consignly-hp" aria-hidden="true">
				<label for="consignly_website"><?php esc_html_e( 'Leave this field empty', 'exzalted-freight-tracking' ); ?></label>
				<input type="text" id="consignly_website" name="consignly_website" value="" tabindex="-1" autocomplete="off" />
			</div>

			<p class="consignly-progress" aria-live="polite"></p>

			<?php
			foreach ( $schema['steps'] as $step ) {
				if ( empty( $by_step[ $step['id'] ] ) ) {
					continue;
				}
				echo '<fieldset class="consignly-step" data-step="' . esc_attr( $step['id'] ) . '">';
				echo '<legend>' . esc_html( $step['title'] ) . '</legend>';
				echo '<div class="consignly-grid">';
				foreach ( $by_step[ $step['id'] ] as $f ) {
					$value = isset( $prefill[ $f['key'] ] ) ? $prefill[ $f['key'] ] : $f['default'];
					echo Consignly_Form::render_field( $f, $value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside render_field().
				}
				echo '</div></fieldset>';
			}
			?>

			<?php if ( 'estimate' === $mode ) : ?>
				<p class="consignly-live-estimate" aria-live="polite" hidden></p>
			<?php endif; ?>

			<div class="consignly-actions">
				<button type="button" class="consignly-button consignly-button--secondary" data-consignly-prev hidden><?php esc_html_e( 'Back', 'exzalted-freight-tracking' ); ?></button>
				<button type="button" class="consignly-button" data-consignly-next hidden><?php esc_html_e( 'Next', 'exzalted-freight-tracking' ); ?></button>
				<button type="submit" class="consignly-button" data-consignly-submit><?php esc_html_e( 'Request quote', 'exzalted-freight-tracking' ); ?></button>
			</div>
		</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------ Submit */

	private static function post( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in handle_submit().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function back( $args ) {
		$url = wp_get_referer();
		if ( ! $url ) {
			$url = home_url( '/' );
		}
		$url = remove_query_arg( array( 'consignly_err', 'consignly_sent', 'consignly_ref' ), $url );
		$url = add_query_arg( $args, $url ) . '#consignly-quote';
		wp_safe_redirect( $url );
		exit;
	}

	public static function handle_submit() {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'consignly_quote' ) ) {
			self::back( array( 'consignly_err' => 'invalid' ) );
		}

		// Honeypot: pretend success so bots learn nothing.
		if ( '' !== self::post( 'consignly_website' ) ) {
			self::back( array( 'consignly_sent' => '1' ) );
		}

		if ( Consignly_Security::hit( 'quote', 5, HOUR_IN_SECONDS ) ) {
			self::back( array( 'consignly_err' => 'rate' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Nonce verified above; every value is sanitized per field type in Consignly_Form::collect().
		$raw    = ( isset( $_POST['cf'] ) && is_array( $_POST['cf'] ) ) ? wp_unslash( $_POST['cf'] ) : array();
		$result = Consignly_Form::collect( $raw );

		if ( $result['errors'] ) {
			$codes = array_values( $result['errors'] );
			if ( in_array( 'email', $codes, true ) ) {
				self::back( array( 'consignly_err' => 'email' ) );
			}
			self::back( array( 'consignly_err' => in_array( 'missing', $codes, true ) ? 'missing' : 'field' ) );
		}

		$values = $result['values'];

		// Core fields map to columns; everything else is kept (with its label) in "extra".
		$row = array();
		foreach ( Consignly_Form::core_columns() as $col ) {
			$row[ $col ] = Consignly_Form::column_value( $col, isset( $values[ $col ] ) ? $values[ $col ] : '' );
		}

		$extra = array();
		foreach ( $result['schema']['fields'] as $f ) {
			$key = $f['key'];
			if ( 'content' === $f['type'] || in_array( $key, Consignly_Form::core_columns(), true ) || ! isset( $values[ $key ] ) ) {
				continue;
			}
			if ( '' === $values[ $key ] || array() === $values[ $key ] ) {
				continue;
			}
			$extra[ $key ] = array(
				'label' => $f['label'],
				'value' => Consignly_Form::display_value( $f, $values[ $key ] ),
			);
		}

		do {
			$reference = 'Q-' . strtoupper( wp_generate_password( 6, false, false ) );
		} while ( Consignly_DB::reference_exists( $reference ) );

		$estimate = Consignly_Estimator::calculate( $values );

		$row['reference'] = $reference;
		$row['status']    = 'new';
		$row['extra']     = $extra ? wp_json_encode( $extra ) : '';
		$row['estimate']  = null === $estimate ? '' : $estimate;

		$id = Consignly_DB::create_quote( $row );
		if ( ! $id ) {
			self::back( array( 'consignly_err' => 'failed' ) );
		}

		$quote         = Consignly_DB::get_quote( $id );
		$show_estimate = ( 'estimate' === Consignly_Settings::get( 'estimate_mode' ) && null !== $estimate );

		Consignly_Mailer::quote_received( $quote, $show_estimate );

		/**
		 * Fires after a quote request is stored.
		 *
		 * @param int    $id     Quote ID.
		 * @param object $quote  Quote row.
		 * @param array  $values Submitted (visible) values keyed by field key.
		 */
		do_action( 'consignly_quote_created', $id, $quote, $values );

		if ( $show_estimate ) {
			set_transient( 'consignly_est_' . $reference, $estimate, 10 * MINUTE_IN_SECONDS );
		}

		self::back(
			array(
				'consignly_sent' => '1',
				'consignly_ref'  => $reference,
			)
		);
	}
}
