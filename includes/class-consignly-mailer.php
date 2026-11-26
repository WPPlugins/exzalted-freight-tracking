<?php
/**
 * Email notifications (plain text, via wp_mail()).
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Mailer {

	/**
	 * Public tracking URL for a tracking number.
	 */
	public static function tracking_url( $tracking_number ) {
		$page_id = (int) Consignly_Settings::get( 'tracking_page_id' );
		$base    = $page_id ? get_permalink( $page_id ) : '';
		if ( ! $base ) {
			$base = home_url( '/' );
		}
		return add_query_arg( 'consignly_tn', rawurlencode( $tracking_number ), $base );
	}

	/**
	 * URL of the customer portal page (empty when none is selected in settings).
	 */
	public static function portal_url() {
		$page_id = (int) Consignly_Settings::get( 'portal_page_id' );
		$url     = $page_id ? get_permalink( $page_id ) : '';
		return $url ? $url : '';
	}

	private static function replace( $text, $tokens ) {
		$search  = array();
		$replace = array();
		foreach ( $tokens as $key => $value ) {
			$search[]  = '{' . $key . '}';
			$replace[] = (string) $value;
		}
		return str_replace( $search, $replace, (string) $text );
	}

	private static function one_line( $text ) {
		return trim( preg_replace( '/[\r\n]+/', ' ', (string) $text ) );
	}

	/**
	 * Base headers, including the configured sender ("From") when one is set.
	 *
	 * Note: sending as a domain that your mail server is not authorised for (SPF/DKIM) may land
	 * in spam. Use an SMTP plugin that is configured for that domain.
	 *
	 * @param string $context Which email this is (status|quote_customer|quote_admin).
	 * @return array
	 */
	public static function base_headers( $context = '' ) {
		$headers    = array( 'Content-Type: text/plain; charset=UTF-8' );
		$from_email = Consignly_Settings::get( 'from_email' );

		if ( $from_email && is_email( $from_email ) ) {
			$from_name = Consignly_Settings::clean_header_name( Consignly_Settings::get( 'from_name' ) );
			if ( '' === $from_name ) {
				$from_name = Consignly_Settings::clean_header_name( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
			}
			$headers[] = 'From: ' . ( '' !== $from_name ? $from_name . ' ' : '' ) . '<' . $from_email . '>';
		}

		return apply_filters( 'consignly_email_headers', $headers, $context );
	}

	/**
	 * Address customers should reply to: the sender email, else the notification email, else the site admin email.
	 * Without this, replies to customer emails would go to WordPress's default "wordpress@yourdomain" address,
	 * which usually is not a real mailbox.
	 *
	 * @return string
	 */
	public static function support_address() {
		foreach ( array( Consignly_Settings::get( 'from_email' ), Consignly_Settings::get( 'admin_email' ), get_option( 'admin_email' ) ) as $address ) {
			if ( $address && is_email( $address ) ) {
				return $address;
			}
		}
		return '';
	}

	private static function send( $to, $subject, $body, $context = '', $reply_name = '', $reply_email = '' ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		if ( '' === $reply_email && in_array( $context, array( 'status', 'quote_customer' ), true ) ) {
			$reply_email = self::support_address();
			$reply_name  = Consignly_Settings::get( 'from_name' );
		}
		$headers = self::base_headers( $context );
		if ( $reply_email && is_email( $reply_email ) ) {
			$name      = Consignly_Settings::clean_header_name( $reply_name );
			$headers[] = 'Reply-To: ' . ( '' !== $name ? $name . ' ' : '' ) . '<' . $reply_email . '>';
		}
		return wp_mail( $to, self::one_line( $subject ), $body, $headers );
	}

	/**
	 * Tell the customer their shipment status changed.
	 */
	public static function status_update( $shipment, $note = '' ) {
		if ( empty( $shipment->customer_email ) ) {
			return false;
		}
		$statuses = Consignly_Settings::statuses();
		$tokens   = array(
			'customer_name'   => $shipment->customer_name,
			'tracking_number' => $shipment->tracking_number,
			'status'          => Consignly_Settings::status_label( $shipment->status ),
			'origin'          => $shipment->origin,
			'destination'     => $shipment->destination,
			'eta'             => Consignly_DB::format_date( $shipment->eta ),
			'note'            => $note,
			'tracking_url'    => self::tracking_url( $shipment->tracking_number ),
			'portal_url'      => self::portal_url(),
			'site_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		return self::send(
			$shipment->customer_email,
			self::replace( Consignly_Settings::get( 'status_subject' ), $tokens ),
			trim( self::replace( Consignly_Settings::get( 'status_body' ), $tokens ) ),
			'status'
		);
	}

	/**
	 * Confirmation to the customer and alert to the site admin.
	 */
	public static function quote_received( $quote, $show_estimate ) {
		$services = Consignly_Settings::services();
		$currency = Consignly_Settings::get( 'currency' );
		$estimate_line = '';
		if ( $show_estimate && null !== $quote->estimate ) {
			/* translators: %s: formatted price, e.g. "$120.00" */
			$estimate_line = sprintf( __( 'Estimated price: %s (non-binding)', 'exzalted-freight-tracking' ), $currency . number_format_i18n( (float) $quote->estimate, 2 ) );
		}
		$tokens = array(
			'name'          => $quote->name,
			'reference'     => $quote->reference,
			'origin'        => $quote->origin,
			'destination'   => $quote->destination,
			'service'       => isset( $services[ $quote->service ] ) ? $services[ $quote->service ]['label'] : $quote->service,
			'estimate_line' => $estimate_line,
			'portal_url'    => self::portal_url(),
			'site_name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);

		self::send(
			$quote->email,
			self::replace( Consignly_Settings::get( 'quote_subject' ), $tokens ),
			trim( self::replace( Consignly_Settings::get( 'quote_body' ), $tokens ) ),
			'quote_customer'
		);

		$admin_to = Consignly_Settings::get( 'admin_email' );
		if ( ! $admin_to ) {
			$admin_to = get_option( 'admin_email' );
		}
		/* translators: %s: quote reference */
		$subject = sprintf( __( 'New quote request %s', 'exzalted-freight-tracking' ), $quote->reference );
		$lines   = array(
			sprintf( '%s: %s', __( 'Name', 'exzalted-freight-tracking' ), $quote->name ),
			sprintf( '%s: %s', __( 'Company', 'exzalted-freight-tracking' ), $quote->company ),
			sprintf( '%s: %s', __( 'Email', 'exzalted-freight-tracking' ), $quote->email ),
			sprintf( '%s: %s', __( 'Phone', 'exzalted-freight-tracking' ), $quote->phone ),
			sprintf( '%s: %s', __( 'Service', 'exzalted-freight-tracking' ), $tokens['service'] ),
			sprintf( '%s: %s -> %s', __( 'Route', 'exzalted-freight-tracking' ), $quote->origin, $quote->destination ),
			sprintf( '%s: %s kg, %d', __( 'Weight / pieces', 'exzalted-freight-tracking' ), $quote->weight, $quote->pieces ),
			'',
			(string) $quote->message,
		);
		$extra = ! empty( $quote->extra ) ? json_decode( $quote->extra, true ) : array();
		if ( is_array( $extra ) ) {
			foreach ( $extra as $item ) {
				if ( isset( $item['label'], $item['value'] ) ) {
					$lines[] = sprintf( '%s: %s', $item['label'], $item['value'] );
				}
			}
		}
		$lines = array_merge(
			$lines,
			array(
				'',
				admin_url( 'admin.php?page=consignly-quotes&action=view&id=' . (int) $quote->id ),
			)
		);
		self::send( $admin_to, $subject, implode( "\n", $lines ), 'quote_admin', $quote->name, $quote->email );
	}

	/* ------------------------------------------------------------ Quote offer flow */

	/**
	 * Placeholders shared by the quote offer and quote accepted emails.
	 *
	 * @param object $quote Quote row.
	 * @return array
	 */
	private static function offer_tokens( $quote ) {
		$services = Consignly_Settings::services();
		$valid    = '';
		if ( ! empty( $quote->key_expires ) ) {
			/* translators: %s: date the quote expires */
			$valid = sprintf( __( 'This quote is valid until %s.', 'exzalted-freight-tracking' ), Consignly_DB::format_dt( $quote->key_expires, false ) );
		}
		return array(
			'name'             => $quote->name,
			'reference'        => $quote->reference,
			'origin'           => $quote->origin,
			'destination'      => $quote->destination,
			'service'          => isset( $services[ $quote->service ] ) ? $services[ $quote->service ]['label'] : $quote->service,
			'amount'           => null === $quote->quoted_amount ? '' : Consignly_Estimator::format( $quote->quoted_amount ),
			'valid_until_line' => $valid,
			'portal_url'       => self::portal_url(),
			'site_name'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);
	}

	/**
	 * Email the customer the final price, with the link to accept or decline it.
	 *
	 * @param object $quote Quote row.
	 * @param string $link  Secure response link (may be empty when no portal page is set).
	 * @return bool
	 */
	public static function quote_offer( $quote, $link ) {
		$tokens               = self::offer_tokens( $quote );
		$tokens['quote_link'] = '' !== $link ? $link : __( '(Reply to this email to accept.)', 'exzalted-freight-tracking' );
		return self::send(
			$quote->email,
			self::replace( Consignly_Settings::get( 'quoted_subject' ), $tokens ),
			trim( self::replace( Consignly_Settings::get( 'quoted_body' ), $tokens ) ),
			'quote_customer'
		);
	}

	/**
	 * Confirm to the customer that they accepted, with the tracking number or the payment instructions.
	 *
	 * @param object $quote    Quote row.
	 * @param object $shipment Shipment row.
	 * @param bool   $awaiting True when the shipment waits for payment confirmation.
	 * @return bool
	 */
	public static function quote_accepted( $quote, $shipment, $awaiting ) {
		$tokens = self::offer_tokens( $quote );
		if ( $awaiting ) {
			$instructions = trim( (string) Consignly_Settings::get( 'payment_instructions' ) );
			$next         = '' !== $instructions ? $instructions : __( 'We will contact you with payment details. Your shipment starts once your payment is confirmed.', 'exzalted-freight-tracking' );
		} else {
			/* translators: 1: tracking number, 2: tracking link */
			$next = sprintf( __( "Your shipment has been created.\n\nTracking number: %1\$s\nTrack it here: %2\$s", 'exzalted-freight-tracking' ), $shipment->tracking_number, self::tracking_url( $shipment->tracking_number ) );
		}
		$tokens['next_steps'] = $next;
		return self::send(
			$quote->email,
			self::replace( Consignly_Settings::get( 'accepted_subject' ), $tokens ),
			trim( self::replace( Consignly_Settings::get( 'accepted_body' ), $tokens ) ),
			'quote_customer'
		);
	}

	/**
	 * Tell the team that a customer accepted or declined.
	 *
	 * @param object $quote    Quote row.
	 * @param bool   $accepted True when accepted.
	 * @param string $reason   Decline reason (optional).
	 * @param int    $shipment_id Created shipment ID (0 if none).
	 */
	public static function team_response_alert( $quote, $accepted, $reason = '', $shipment_id = 0 ) {
		$to = Consignly_Settings::get( 'admin_email' );
		if ( ! $to ) {
			$to = get_option( 'admin_email' );
		}
		$tokens = self::offer_tokens( $quote );
		/* translators: 1: quote reference, 2: Accepted or Declined */
		$subject = sprintf( __( 'Quote %1$s %2$s', 'exzalted-freight-tracking' ), $quote->reference, $accepted ? __( 'accepted', 'exzalted-freight-tracking' ) : __( 'declined', 'exzalted-freight-tracking' ) );
		$lines   = array(
			sprintf( '%s: %s', __( 'Customer', 'exzalted-freight-tracking' ), $quote->name ),
			sprintf( '%s: %s', __( 'Quoted price', 'exzalted-freight-tracking' ), $tokens['amount'] ),
		);
		if ( $accepted && $shipment_id ) {
			$lines[] = admin_url( 'admin.php?page=consignly&action=edit&id=' . (int) $shipment_id );
		}
		if ( ! $accepted && '' !== $reason ) {
			$lines[] = sprintf( '%s: %s', __( 'Reason', 'exzalted-freight-tracking' ), $reason );
		}
		$lines[] = admin_url( 'admin.php?page=consignly-quotes&action=view&id=' . (int) $quote->id );
		self::send( $to, $subject, implode( "\n", $lines ), 'quote_admin', $quote->name, $quote->email );
	}
}
