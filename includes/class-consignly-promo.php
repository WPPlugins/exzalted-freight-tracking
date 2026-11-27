<?php
/**
 * A small, dismissible notice about the Pro add-on.
 *
 * Shown only on this plugin's own admin screens, only to people who can manage the plugin,
 * and never again once dismissed. It makes no remote requests and loads no external assets.
 * Sites can turn it off with: add_filter( 'consignly_show_promo', '__return_false' );
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Promo {

	const META_KEY = 'consignly_promo_dismissed';
	const URL      = 'https://exzalted.com/product/exzalted-freight-tracking-pro/?utm_source=free-plugin&utm_medium=admin-notice&utm_campaign=pro-promo';
	const PRO_FILE = 'exzalted-freight-tracking-pro/exzalted-freight-tracking-pro.php';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_consignly_dismiss_promo', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Whether the notice should show for the current user on the current screen.
	 */
	private static function should_show() {
		if ( ! current_user_can( Consignly_Admin::cap() ) ) {
			return false;
		}
		// Not needed once the Pro add-on is installed and loaded.
		if ( defined( 'CONSIGNLY_ADV_VERSION' ) ) {
			return false;
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'consignly' ) ) {
			return false;
		}
		if ( get_user_meta( get_current_user_id(), self::META_KEY, true ) ) {
			return false;
		}
		return (bool) apply_filters( 'consignly_show_promo', true );
	}

	/**
	 * Whether the Pro add-on is installed but not active (its main file exists on disk).
	 */
	private static function pro_installed() {
		return defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . self::PRO_FILE );
	}

	public static function render() {
		if ( ! self::should_show() ) {
			return;
		}
		$dismiss   = wp_nonce_url( admin_url( 'admin-post.php?action=consignly_dismiss_promo' ), 'consignly_dismiss_promo' );
		$installed = self::pro_installed();
		?>
		<div class="notice consignly-promo">
			<div class="consignly-promo__body">
				<span class="consignly-promo__badge"><?php esc_html_e( 'PRO', 'exzalted-freight-tracking' ); ?></span>
				<div class="consignly-promo__text">
					<?php if ( $installed ) : ?>
						<p class="consignly-promo__title"><?php esc_html_e( 'ExZalted Freight Tracking Pro is installed but not active', 'exzalted-freight-tracking' ); ?></p>
						<p><?php esc_html_e( 'Activate it on the Plugins screen to turn on the quote form builder, pricing formulas, payment proofs, bulk updates, follow-ups and webhooks.', 'exzalted-freight-tracking' ); ?></p>
					<?php else : ?>
						<p class="consignly-promo__title"><?php esc_html_e( 'Quote faster and chase less with ExZalted Freight Tracking Pro', 'exzalted-freight-tracking' ); ?></p>
						<ul class="consignly-promo__features">
							<li><?php esc_html_e( 'Quote form builder', 'exzalted-freight-tracking' ); ?></li>
							<li><?php esc_html_e( 'Pricing formulas', 'exzalted-freight-tracking' ); ?></li>
							<li><?php esc_html_e( 'Payment proofs', 'exzalted-freight-tracking' ); ?></li>
							<li><?php esc_html_e( 'Bulk updates', 'exzalted-freight-tracking' ); ?></li>
							<li><?php esc_html_e( 'Auto follow-ups', 'exzalted-freight-tracking' ); ?></li>
							<li><?php esc_html_e( 'Zapier, Make & n8n webhooks', 'exzalted-freight-tracking' ); ?></li>
						</ul>
					<?php endif; ?>
				</div>
			</div>
			<p class="consignly-promo__actions">
				<?php if ( $installed && current_user_can( 'activate_plugins' ) ) : ?>
					<a class="consignly-promo__cta" href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Activate Pro', 'exzalted-freight-tracking' ); ?></a>
				<?php elseif ( ! $installed ) : ?>
					<a class="consignly-promo__cta" href="<?php echo esc_url( self::URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get Pro', 'exzalted-freight-tracking' ); ?> <span aria-hidden="true">&rarr;</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'exzalted-freight-tracking' ); ?></span></a>
				<?php endif; ?>
				<a class="consignly-promo__dismiss" href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Dismiss', 'exzalted-freight-tracking' ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function handle_dismiss() {
		if ( ! current_user_can( Consignly_Admin::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'exzalted-freight-tracking' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'consignly_dismiss_promo' );
		update_user_meta( get_current_user_id(), self::META_KEY, time() );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=consignly' ) );
		exit;
	}
}
