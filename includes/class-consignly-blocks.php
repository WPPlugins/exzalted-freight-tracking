<?php
/**
 * Gutenberg blocks and shortcodes.
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

class Consignly_Blocks {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		wp_register_style( 'consignly-frontend', CONSIGNLY_URL . 'assets/css/frontend.css', array(), Consignly_Settings::asset_version( 'assets/css/frontend.css' ) );

		wp_register_script(
			'consignly-quote',
			CONSIGNLY_URL . 'assets/js/quote.js',
			array(),
			Consignly_Settings::asset_version( 'assets/js/quote.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_register_script(
			'consignly-blocks-editor',
			CONSIGNLY_URL . 'assets/js/blocks-editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			Consignly_Settings::asset_version( 'assets/js/blocks-editor.js' ),
			true
		);

		wp_set_script_translations( 'consignly-blocks-editor', 'exzalted-freight-tracking' );

		register_block_type(
			CONSIGNLY_DIR . 'blocks/tracking',
			array( 'render_callback' => array( 'Consignly_Tracking', 'render' ) )
		);
		register_block_type(
			CONSIGNLY_DIR . 'blocks/quote-form',
			array( 'render_callback' => array( 'Consignly_Quotes', 'render' ) )
		);
		register_block_type(
			CONSIGNLY_DIR . 'blocks/portal',
			array( 'render_callback' => array( 'Consignly_Portal', 'render' ) )
		);

		add_shortcode( 'consignly_tracking', array( 'Consignly_Tracking', 'render' ) );
		add_shortcode( 'consignly_quote_form', array( 'Consignly_Quotes', 'render' ) );
		add_shortcode( 'consignly_portal', array( 'Consignly_Portal', 'render' ) );
	}
}
