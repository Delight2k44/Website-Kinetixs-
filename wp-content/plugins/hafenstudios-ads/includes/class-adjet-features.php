<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free/Pro-Weiche für Adjet.
 *
 * Der kostenlose Kern kennt keine Pro-Features. Ein späteres, separat
 * vertriebenes Add-on "Hafenstudios Ads Pro" hängt sich per Filter ein und schaltet
 * die Pro-Welt frei. So bleibt der WordPress.org-Kern frei von Paywall-Code.
 */
class Adjet_Features {

	/**
	 * Ist die Pro-Version aktiv? Standard: nein.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		return (bool) apply_filters( 'adjet_is_pro', false );
	}

	/**
	 * Ist ein bestimmtes Feature verfügbar?
	 *
	 * @param string $feature Feature-Schlüssel (z. B. 'templates_pro', 'triggers', 'split_tests').
	 * @return bool
	 */
	public static function has( $feature ) {
		return (bool) apply_filters( 'adjet_feature', self::is_pro(), $feature );
	}

	/**
	 * Weiches Limit für eine Free-Funktion (z. B. Anzahl Split-Tests).
	 * Free-Standard wird übergeben, Pro hebt es i. d. R. auf (0 = unbegrenzt).
	 *
	 * @param string $key       Limit-Schlüssel.
	 * @param int    $free_limit Standard-Limit im Free-Modus.
	 * @return int
	 */
	public static function limit( $key, $free_limit ) {
		if ( self::is_pro() ) {
			$free_limit = 0; // Pro: unbegrenzt.
		}
		return (int) apply_filters( 'adjet_limit', $free_limit, $key );
	}

	/**
	 * URL der Upgrade-/Preisseite.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		return apply_filters( 'adjet_upgrade_url', 'https://hafenstudios.com/preise.html' );
	}
}
