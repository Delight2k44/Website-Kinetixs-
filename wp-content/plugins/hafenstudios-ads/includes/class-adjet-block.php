<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dynamischer Gutenberg-Block für manuelle Adjet-Platzierungen.
 */
class Adjet_Block {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_Block|null
	 */
	private static $instance = null;

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_Block
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks registrieren.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Block registrieren.
	 */
	public function register_block() {
		wp_register_script(
			'adjet-block-editor',
			ADJET_PLUGIN_URL . 'admin/js/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor' ),
			ADJET_VERSION,
			true
		);

		// The placeholder needs its own stylesheet: as editor_style it reaches
		// the editor iframe, admin.css does not (see the file itself).
		wp_register_style(
			'adjet-block-editor',
			ADJET_PLUGIN_URL . 'admin/css/block-editor.css',
			array(),
			ADJET_VERSION
		);

		// api_version 3 is required now that the post editor always runs inside
		// an iframe. With 2 WordPress warns in the console and may fall back to
		// the old non-iframe mode. The block script was already written for it:
		// it uses useBlockProps and never touches document.
		register_block_type(
			'adjet/ad',
			array(
				'api_version'     => 3,
				'editor_script'   => 'adjet-block-editor',
				'editor_style'    => 'adjet-block-editor',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => array(
					'id' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Frontend-Ausgabe des Blocks.
	 *
	 * @see Adjet_Inserter::render_block() Output escaping contract for the returned markup
	 *      (generated values escaped; raw ad code gated on `unfiltered_html` at save time).
	 *
	 * @param array $attributes Block-Attribute.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$id = isset( $attributes['id'] ) ? absint( $attributes['id'] ) : 0;
		if ( ! $id ) {
			return '';
		}
		$block = Adjet_Data::get_block( $id );
		// Gemeinsamer Guard aller manuellen Ausspielwege: vorher prüfte der
		// Block nur enabled, eine beendete Kampagne lief über ihn weiter.
		if ( ! Adjet_Data::can_render_manual( $block ) ) {
			return '';
		}
		return Adjet_Inserter::instance()->render_block( $block );
	}
}
