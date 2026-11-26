<?php
/**
 * Quote offer flow: price email, secure accept/decline link, automatic shipment, payment confirmation.
 *
 * 1. The admin sets a quote to "Quoted" with an amount: the customer is emailed the price and a secure link.
 * 2. The customer opens the link (no login needed) and accepts or declines.
 * 3. Accepting sets the quote to "Won" and creates a linked shipment. With "require payment" turned on the
 *    shipment waits as "Awaiting payment" until the admin confirms payment.
 * 4. Declining sets the quote to "Lost".
 *
 * The link carries a long random key. Only a SHA-256 hash of it is stored, it can expire, and wrong guesses are rate limited.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Flow {

	public static function init() {
		add_action( 'admin_post_nopriv_consignly_quote_respond', array( __CLASS__, 'handle_respond' ) );
		add_action( 'admin_post_consignly_quote_respond', array( __CLASS__, 'handle_respond' ) );
	}

	/* ------------------------------------------------------------------ links and keys */

	/**
	 * Link to the quote response page (the customer portal page). Empty when no portal page is selected.
	 *
	 * @param int    $quote_id Quote ID.
	 * @param string $key      Response key (empty for logged-in customers).
	 * @return string
	 */
	public static function link( $quote_id, $key = '' ) {
		$base = Consignly_Mailer::portal_url();
		if ( '' === $base ) {
			return '';
		}
		$args = array( 'consignly_quote' => (int) $quote_id );
		if ( '' !== $key ) {
			$args['consignly_key'] = $key;
		}
		return add_query_arg( $args, $base );
	}

	/**
	 * Create a new response key (replacing any older one) and set the quote expiry.
	 *
	 * @param object $quote Quote row.
	 * @return string The raw key. It is only ever stored as a hash.
	 */
	private static function issue_key( $quote ) {
		$key  = wp_generate_password( 40, false, false );
		$days = (int) Consignly_Settings::get( 'quote_valid_days' );
		Consignly_DB::update_quote(
			(int) $quote->id,
			array(
				'response_key_hash' => hash( 'sha256', $key ),
				'key_expires'       => $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null,
			)
		);
		return $key;
	}

	public static function is_expired( $quote ) {
		return ! empty( $quote->key_expires ) && strtotime( $quote->key_expires . ' UTC' ) < time();
	}

	/**
	 * Email the customer the price and the secure link.
	 *
	 * @param int $quote_id Quote ID.
	 * @return bool True when the email was handed to wp_mail().
	 */
	public static function send_offer( $quote_id ) {
		$quote = Consignly_DB::get_quote( $quote_id );
		if ( ! $quote || 'quoted' !== $quote->status || null === $quote->quoted_amount || ! is_email( $quote->email ) ) {
			return false;
		}
		$key   = self::issue_key( $quote );
		$quote = Consignly_DB::get_quote( $quote_id );
		$sent  = Consignly_Mailer::quote_offer( $quote, self::link( $quote_id, $key ) );
		if ( $sent ) {
			Consignly_DB::update_quote( (int) $quote_id, array( 'quoted_at' => current_time( 'mysql', true ) ) );
		}
		/**
		 * Fires after the quote price email was attempted.
		 *
		 * @param int  $quote_id Quote ID.
		 * @param bool $sent     Whether wp_mail() accepted the message.
		 */
		do_action( 'consignly_quote_offer_sent', $quote_id, (bool) $sent );
		return (bool) $sent;
	}

	/**
	 * Decide whether the current visitor may act on a quote: either they hold the secret key from the email,
	 * or they are logged in with the same email address as the quote.
	 *
	 * @param int    $quote_id Quote ID.
	 * @param string $key      Key from the link (may be empty).
	 * @return object|null Quote row, or null when not allowed. The caller must not reveal why.
	 */
	public static function authorize( $quote_id, $key ) {
		$quote = $quote_id ? Consignly_DB::get_quote( $quote_id ) : null;
		if ( '' !== $key ) {
			if ( Consignly_Security::hit( 'quote_key', 30, 10 * MINUTE_IN_SECONDS ) ) {
				return null;
			}
			if ( $quote && '' !== $quote->response_key_hash && hash_equals( $quote->response_key_hash, hash( 'sha256', $key ) ) ) {
				return $quote;
			}
			return null;
		}
		if ( $quote && is_user_logged_in() ) {
			$email = Consignly_Portal::current_email();
			if ( '' !== $email && 0 === strcasecmp( $email, (string) $quote->email ) ) {
				return $quote;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ shipment creation */

	/**
	 * Create a shipment from a quote and link them.
	 *
	 * @param object $quote    Quote row.
	 * @param bool   $awaiting Start as "Awaiting payment" instead of the first workflow status.
	 * @return int Shipment ID, or 0 on failure.
	 */
	public static function create_shipment( $quote, $awaiting = false ) {
		$status = $awaiting ? Consignly_Settings::AWAITING : Consignly_Settings::default_status();
		$id     = Consignly_DB::save_shipment(
			array(
				'tracking_number' => Consignly_DB::generate_tracking_number(),
				'status'          => $status,
				'service'         => $quote->service,
				'origin'          => $quote->origin,
				'destination'     => $quote->destination,
				'customer_name'   => $quote->name,
				'customer_email'  => $quote->email,
				/* translators: %s: quote reference */
				'internal_note'   => sprintf( __( 'Created from quote %s.', 'exzalted-freight-tracking' ), $quote->reference ),
			)
		);
		if ( ! $id ) {
			return 0;
		}
		Consignly_DB::add_event( $id, $status, '', $awaiting ? __( 'Waiting for payment confirmation.', 'exzalted-freight-tracking' ) : __( 'Shipment created.', 'exzalted-freight-tracking' ) );
		Consignly_DB::update_quote( (int) $quote->id, array( 'shipment_id' => $id ) );
		do_action( 'consignly_shipment_saved', $id, null );
		return $id;
	}

	/**
	 * The admin confirms that the customer paid: the shipment starts and the customer gets the tracking number.
	 *
	 * @param int $shipment_id Shipment ID.
	 * @return bool
	 */
	public static function confirm_payment( $shipment_id ) {
		$shipment = Consignly_DB::get_shipment( $shipment_id );
		if ( ! $shipment || Consignly_Settings::AWAITING !== $shipment->status ) {
			return false;
		}
		$new = Consignly_Settings::default_status();
		Consignly_DB::save_shipment( array( 'status' => $new ), (int) $shipment_id );
		$note = __( 'Payment confirmed. Your shipment is now being processed.', 'exzalted-freight-tracking' );
		Consignly_DB::add_event( (int) $shipment_id, $new, '', $note );
		Consignly_Mailer::status_update( Consignly_DB::get_shipment( $shipment_id ), $note );
		/**
		 * Fires after payment is confirmed for a shipment that was awaiting it.
		 *
		 * @param int $shipment_id Shipment ID.
		 */
		do_action( 'consignly_payment_confirmed', (int) $shipment_id );
		do_action( 'consignly_shipment_status_changed', (int) $shipment_id, $new, Consignly_Settings::AWAITING );
		return true;
	}

	/* ------------------------------------------------------------------ customer response */

	public static function handle_respond() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified below with wp_verify_nonce().
		$id       = isset( $_POST['quote_id'] ) ? absint( $_POST['quote_id'] ) : 0;
		$key      = isset( $_POST['consignly_key'] ) ? sanitize_text_field( wp_unslash( $_POST['consignly_key'] ) ) : '';
		$response = isset( $_POST['response'] ) ? sanitize_key( wp_unslash( $_POST['response'] ) ) : '';
		$reason   = isset( $_POST['reason'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ), 0, 500 ) : '';
		$nonce    = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable

		$back = self::link( $id, $key );
		if ( '' === $back ) {
			$back = home_url( '/' );
		}

		if ( ! wp_verify_nonce( $nonce, 'consignly_quote_respond_' . $id ) ) {
			wp_safe_redirect( add_query_arg( 'consignly_resp', 'retry', $back ) );
			exit;
		}

		$quote = self::authorize( $id, $key );
		if ( $quote && 'quoted' === $quote->status && ! self::is_expired( $quote ) && in_array( $response, array( 'accept', 'decline' ), true ) ) {
			if ( 'accept' === $response ) {
				self::accept( $quote );
			} else {
				self::decline( $quote, $reason );
			}
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Customer accepts: quote becomes Won and a linked shipment is created.
	 *
	 * @param object $quote Quote row (status quoted).
	 * @return int Shipment ID, or 0 when nothing happened.
	 */
	public static function accept( $quote ) {
		// Atomic: only the first click can move the quote out of "quoted".
		if ( ! Consignly_DB::claim_quote( (int) $quote->id, 'won' ) ) {
			return 0;
		}
		$awaiting = (bool) apply_filters( 'consignly_require_payment', (bool) Consignly_Settings::get( 'require_payment' ), $quote );
		$sid      = self::create_shipment( $quote, $awaiting );
		if ( ! $sid ) {
			Consignly_DB::update_quote( (int) $quote->id, array( 'status' => 'quoted', 'responded_at' => null ) );
			return 0;
		}
		$fresh    = Consignly_DB::get_quote( (int) $quote->id );
		$shipment = Consignly_DB::get_shipment( $sid );
		Consignly_Mailer::quote_accepted( $fresh, $shipment, $awaiting );
		Consignly_Mailer::team_response_alert( $fresh, true, '', $sid );
		/**
		 * Fires after a customer accepts a quote.
		 *
		 * @param int  $quote_id Quote ID.
		 * @param int  $sid      Shipment ID.
		 * @param bool $awaiting Whether the shipment is waiting for payment confirmation.
		 */
		do_action( 'consignly_quote_accepted', (int) $quote->id, $sid, $awaiting );
		do_action( 'consignly_quote_updated', (int) $quote->id, 'won' );
		return $sid;
	}

	/**
	 * Customer declines: quote becomes Lost.
	 *
	 * @param object $quote  Quote row (status quoted).
	 * @param string $reason Optional reason.
	 * @return bool
	 */
	public static function decline( $quote, $reason = '' ) {
		if ( ! Consignly_DB::claim_quote( (int) $quote->id, 'lost', array( 'decline_reason' => $reason ) ) ) {
			return false;
		}
		Consignly_Mailer::team_response_alert( Consignly_DB::get_quote( (int) $quote->id ), false, $reason );
		do_action( 'consignly_quote_declined', (int) $quote->id, $reason );
		do_action( 'consignly_quote_updated', (int) $quote->id, 'lost' );
		return true;
	}

	/* ------------------------------------------------------------------ the customer page */

	/**
	 * HTML for the quote response page. Never reveals whether a quote exists when the link is wrong.
	 *
	 * @param int    $quote_id Quote ID from the URL.
	 * @param string $key      Key from the URL.
	 * @return string
	 */
	public static function render( $quote_id, $key ) {
		$quote = self::authorize( $quote_id, $key );

		ob_start();
		if ( ! $quote ) {
			echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'This link is not valid. Please use the link from your email, or sign in to your account to see your quotes.', 'exzalted-freight-tracking' ) . '</p>';
			return ob_get_clean();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message code.
		if ( isset( $_GET['consignly_resp'] ) && 'retry' === sanitize_key( wp_unslash( $_GET['consignly_resp'] ) ) ) {
			echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'Your session expired. Please try again.', 'exzalted-freight-tracking' ) . '</p>';
		}

		$services = Consignly_Settings::services();
		$service  = isset( $services[ $quote->service ] ) ? $services[ $quote->service ]['label'] : $quote->service;
		echo '<h2>' . esc_html( sprintf( /* translators: %s: quote reference */ __( 'Quote %s', 'exzalted-freight-tracking' ), $quote->reference ) ) . '</h2>';
		echo '<dl class="consignly-details">';
		self::dl( __( 'Route', 'exzalted-freight-tracking' ), implode( ' → ', array_filter( array( $quote->origin, $quote->destination ) ) ) );
		self::dl( __( 'Service', 'exzalted-freight-tracking' ), $service );
		if ( null !== $quote->quoted_amount && 'new' !== $quote->status ) {
			self::dl( __( 'Quoted price', 'exzalted-freight-tracking' ), Consignly_Estimator::format( $quote->quoted_amount ) );
		}
		echo '</dl>';

		if ( 'quoted' === $quote->status ) {
			self::render_offer( $quote, $key );
		} elseif ( 'won' === $quote->status ) {
			self::render_accepted( $quote );
		} elseif ( 'lost' === $quote->status ) {
			echo '<p class="consignly-notice">' . esc_html( $quote->responded_at ? __( 'You declined this quote. If you change your mind, please send us a new request.', 'exzalted-freight-tracking' ) : __( 'This quote is closed.', 'exzalted-freight-tracking' ) ) . '</p>';
		} else {
			echo '<p class="consignly-notice">' . esc_html__( 'We are still preparing your quote. We will email you the price shortly.', 'exzalted-freight-tracking' ) . '</p>';
		}
		return ob_get_clean();
	}

	private static function dl( $label, $value ) {
		if ( '' === (string) $value ) {
			return;
		}
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( (string) $value ) . '</dd></div>';
	}

	private static function render_offer( $quote, $key ) {
		if ( self::is_expired( $quote ) ) {
			echo '<p class="consignly-notice consignly-notice--error" role="alert">' . esc_html__( 'This quote has expired. Please send us a new request.', 'exzalted-freight-tracking' ) . '</p>';
			return;
		}
		if ( ! empty( $quote->key_expires ) ) {
			/* translators: %s: date */
			echo '<p class="consignly-small">' . esc_html( sprintf( __( 'This quote is valid until %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $quote->key_expires, false ) ) ) . '</p>';
		}
		if ( Consignly_Settings::get( 'require_payment' ) ) {
			echo '<p class="consignly-small">' . esc_html__( 'After you accept, you will receive payment instructions. Your shipment starts once we confirm your payment.', 'exzalted-freight-tracking' ) . '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="consignly-form">
			<input type="hidden" name="action" value="consignly_quote_respond" />
			<input type="hidden" name="quote_id" value="<?php echo esc_attr( (string) (int) $quote->id ); ?>" />
			<input type="hidden" name="consignly_key" value="<?php echo esc_attr( $key ); ?>" />
			<?php wp_nonce_field( 'consignly_quote_respond_' . (int) $quote->id ); ?>
			<div class="consignly-field">
				<label for="consignly_reason"><?php esc_html_e( 'Reason for declining (optional)', 'exzalted-freight-tracking' ); ?></label>
				<textarea id="consignly_reason" name="reason" rows="3" maxlength="500"></textarea>
			</div>
			<div class="consignly-actions">
				<button type="submit" name="response" value="accept" class="consignly-button"><?php esc_html_e( 'Accept quote', 'exzalted-freight-tracking' ); ?></button>
				<button type="submit" name="response" value="decline" class="consignly-button consignly-button--secondary"><?php esc_html_e( 'Decline quote', 'exzalted-freight-tracking' ); ?></button>
			</div>
		</form>
		<?php
	}

	private static function render_accepted( $quote ) {
		$shipment = $quote->shipment_id ? Consignly_DB::get_shipment( (int) $quote->shipment_id ) : null;
		echo '<p class="consignly-notice consignly-notice--success">' . esc_html__( 'Thank you, you accepted this quote.', 'exzalted-freight-tracking' ) . '</p>';
		if ( $shipment && Consignly_Settings::AWAITING === $shipment->status ) {
			$instructions = trim( (string) Consignly_Settings::get( 'payment_instructions' ) );
			echo '<h3>' . esc_html__( 'Payment', 'exzalted-freight-tracking' ) . '</h3>';
			echo '<p>' . ( '' !== $instructions ? nl2br( esc_html( $instructions ) ) : esc_html__( 'We will contact you with payment details. Your shipment starts once your payment is confirmed.', 'exzalted-freight-tracking' ) ) . '</p>';
		} elseif ( $shipment ) {
			echo '<p>' . esc_html__( 'Your shipment has been created.', 'exzalted-freight-tracking' ) . '</p>';
			echo '<dl class="consignly-details">';
			self::dl( __( 'Tracking number', 'exzalted-freight-tracking' ), $shipment->tracking_number );
			echo '</dl>';
			echo '<p><a class="consignly-button" href="' . esc_url( Consignly_Mailer::tracking_url( $shipment->tracking_number ) ) . '">' . esc_html__( 'Track shipment', 'exzalted-freight-tracking' ) . '</a></p>';
		}
		/**
		 * Lets an add-on print extra content on the accepted-quote page, for example a proof-of-payment upload form.
		 * The add-on is responsible for escaping everything it prints.
		 *
		 * @param object      $quote    Quote row.
		 * @param object|null $shipment Shipment row.
		 */
		do_action( 'consignly_quote_response_extra', $quote, $shipment );
	}
}
