<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Stellt den Shortcode [adjet_ad id="1"] zur manuellen Platzierung bereit.
 */
class Adjet_Shortcode {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_Shortcode|null
	 */
	private static $instance = null;

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_Shortcode
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Konstruktor: Shortcode registrieren.
	 */
	private function __construct() {
		add_shortcode( 'adjet_ad', array( $this, 'render' ) );
		add_shortcode( 'adjet_ad_group', array( $this, 'render_group' ) );
	}

	/**
	 * Shortcode-Ausgabe.
	 *
	 * @see Adjet_Inserter::render_block() Output escaping contract for the returned markup
	 *      (generated values escaped; raw ad code gated on `unfiltered_html` at save time).
	 *
	 * @param array $atts Attribute.
	 * @return string
	 */
	public function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'adjet_ad'
		);

		$block = Adjet_Data::get_block( absint( $atts['id'] ) );
		if ( ! Adjet_Data::can_render_manual( $block ) ) {
			return '';
		}

		return Adjet_Inserter::instance()->render_block( $block );
	}

	/**
	 * Rotationsgruppe per Shortcode ausgeben.
	 *
	 * @see Adjet_Inserter::render_block() Output escaping contract for the returned markup
	 *      (generated values escaped; raw ad code gated on `unfiltered_html` at save time).
	 *
	 * @param array $atts Attribute.
	 * @return string
	 */
	public function render_group( $atts ) {
		$atts = shortcode_atts(
			array(
				'name' => '',
			),
			$atts,
			'adjet_ad_group'
		);
		$group = sanitize_key( $atts['name'] );
		if ( '' === $group ) {
			return '';
		}
		$blocks = Adjet_Data::get_blocks_by_group( $group );
		if ( empty( $blocks ) ) {
			return '';
		}
		$renderable = array();
		foreach ( $blocks as $block ) {
			if ( Adjet_Data::can_render_manual( $block ) ) {
				$renderable[] = $block;
			}
		}
		if ( empty( $renderable ) ) {
			return '';
		}
		// Cache-fest: ALLE Varianten rendern, die gewichtete Auswahl trifft der
		// Browser (frontend.js) – die frühere serverseitige array_rand-Wahl
		// fror hinter einem Page-Cache ein.
		return Adjet_Inserter::instance()->render_group_container( $renderable );
	}

}
