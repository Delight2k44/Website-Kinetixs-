<?php
/**
 * Plugin Name:       Hafenstudios Ads – Ad Manager, AdSense & Banner Ads
 * Plugin URI:        https://hafenstudios.com/
 * Description:       A privacy-aware ad placement manager for WordPress: automatic placements, shortcodes, widgets, targeting, consent handling, lazy loading and lightweight stats.
 * Version:           2.3.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            hafenstudios
 * Author URI:        https://hafenstudios.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hafenstudios-ads
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direktzugriff verhindern.
}

/*
 * Koexistenz-Schutz. Die von hafenstudios.com verteilte Fassung liegt in einem
 * anderen Ordner, teilt aber Optionen, Shortcodes und REST-Routen mit dieser.
 * Sind beide aktiv, würde die zweite Instanz alles doppelt registrieren. Also
 * bricht sie hier ab und sagt im Backend, was zu tun ist.
 */
if ( defined( 'ADJET_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'This ad manager is installed twice. Please deactivate one of the two copies, otherwise shortcodes and interfaces are registered twice.', 'hafenstudios-ads' );
			echo '</p></div>';
		}
	);
	return;
}

define( 'ADJET_VERSION', '2.3.0' );
define( 'ADJET_PLUGIN_FILE', __FILE__ );
define( 'ADJET_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ADJET_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ADJET_OPTION_KEY', 'adjet_ad_blocks' );
define( 'ADJET_SETTINGS_KEY', 'adjet_settings' );
// Schema-Stand der Statistik-Tabelle, NICHT die Plugin-Version. Achtung:
// release-plugin.ps1 ersetzt beim Setzen der Version jede Konstante, die auf
// _VERSION endet – nach einem Lauf mit -Version hier gegenprüfen.
define( 'ADJET_DB_VERSION', '3' );

require_once ADJET_PLUGIN_DIR . 'includes/functions.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-features.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-encryption.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-ai.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-newsletter.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-templates.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-data.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-stats.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-splittest.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-moments.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-inserter.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-shortcode.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-widget.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-block.php';
require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-rest.php';

if ( is_admin() ) {
	require_once ADJET_PLUGIN_DIR . 'admin/class-adjet-admin.php';
}

/**
 * Mitgelieferte Übersetzungen laden. Ohne diesen Aufruf greifen nur
 * wp.org-Language-Packs, nicht die .mo-Dateien im Plugin-Ordner.
 */
function adjet_load_textdomain() {
	load_plugin_textdomain( 'hafenstudios-ads', false, dirname( plugin_basename( ADJET_PLUGIN_FILE ) ) . '/languages' );
}
add_action( 'init', 'adjet_load_textdomain' );

/**
 * Plugin initialisieren.
 */
function adjet_init() {
	adjet_maybe_upgrade_db();

	Adjet_Inserter::instance();
	Adjet_Shortcode::instance();
	Adjet_Stats::instance();
	Adjet_Block::instance();
	Adjet_REST::instance();

	if ( is_admin() ) {
		Adjet_Admin::instance();
	}
}
add_action( 'plugins_loaded', 'adjet_init' );

/**
 * Günstiger DB-Upgrade-Check: wp.org-Updates feuern den Activation-Hook nicht,
 * Bestandsinstallationen bekämen Schema-Änderungen (z. B. den stat_date-Index
 * aus 2.0.0) sonst nie. Läuft bei jedem Request billig (ein get_option()-
 * Vergleich), dbDelta greift nur bei tatsächlicher Versionsänderung.
 */
function adjet_maybe_upgrade_db() {
	if ( get_option( 'adjet_db_version' ) === ADJET_DB_VERSION ) {
		return;
	}

	Adjet_Stats::install_table();
}

/**
 * Capability self-healing: stellt sicher, dass Admins manage_adjet behalten
 * (z. B. nach Updates), ohne bei jedem Request in die DB zu schreiben.
 */
add_action( 'init', 'adjet_add_caps' );

/**
 * Widget registrieren.
 */
function adjet_register_widget() {
	register_widget( 'Adjet_Widget' );
}
add_action( 'widgets_init', 'adjet_register_widget' );

/**
 * Aktivierung: Standardwerte setzen und ggf. Altdaten übernehmen.
 */
function adjet_activate() {
	require_once ADJET_PLUGIN_DIR . 'includes/functions.php';
	require_once ADJET_PLUGIN_DIR . 'includes/class-adjet-stats.php';
	Adjet_Stats::install_table();

	// Administratoren die eigene Capability geben.
	adjet_add_caps();

	// Daten aus einer früheren "AdEngine"-Installation übernehmen (falls vorhanden).
	adjet_maybe_migrate();

	// Installationsdatum für die Momente (nur setzen, nie überschreiben).
	if ( false === get_option( 'adjet_installed_at', false ) ) {
		add_option( 'adjet_installed_at', time(), '', 'no' );
	}

	if ( false === get_option( ADJET_OPTION_KEY, false ) ) {
		add_option( ADJET_OPTION_KEY, array() );
	}
	if ( false === get_option( ADJET_SETTINGS_KEY, false ) ) {
		add_option( ADJET_SETTINGS_KEY, array() );
	}
}
register_activation_hook( __FILE__, 'adjet_activate' );

/**
 * Einmalige, nicht-destruktive Migration von AdEngine (sai_*) zu Adjet (adjet_*).
 *
 * Kopiert Optionen und Statistik, ohne die alten Daten zu entfernen – so bleibt
 * eine eventuell noch aktive AdEngine-Installation unberührt.
 */
function adjet_maybe_migrate() {
	if ( get_option( 'adjet_migrated', 0 ) ) {
		return;
	}

	// Optionen kopieren, sofern in Adjet noch nicht vorhanden.
	if ( false === get_option( ADJET_OPTION_KEY, false ) ) {
		$old_blocks = get_option( 'sai_ad_blocks', false );
		if ( false !== $old_blocks ) {
			update_option( ADJET_OPTION_KEY, $old_blocks );
		}
	}
	if ( false === get_option( ADJET_SETTINGS_KEY, false ) ) {
		$old_settings = get_option( 'sai_settings', false );
		if ( false !== $old_settings ) {
			update_option( ADJET_SETTINGS_KEY, $old_settings );
		}
	}

	// Statistik aus der alten Tabelle übernehmen, falls die neue leer ist.
	global $wpdb;
	$old_table = $wpdb->prefix . 'sai_stats';
	$new_table = $wpdb->prefix . 'adjet_stats';

	$old_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$new_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	if ( $old_table === $old_exists && $new_table === $new_exists ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$new_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new_table ) );
		if ( 0 === $new_count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (block_id, event, stat_date, hits) SELECT block_id, event, stat_date, hits FROM %i', $new_table, $old_table ) );
		}
	}

	update_option( 'adjet_migrated', 1 );
}

/**
 * Farbiger Einstieg in der Plugin-Uebersicht, vor "Einstellungen | Deaktivieren".
 *
 * Bewusst inline gestylt: fuer einen einzigen Knopf auf plugins.php eine
 * Stylesheet-Datei zu laden waere teurer als die Regel selbst. Farbwerte sind
 * die Adjet-Produktfarbe mit dunkler Schrift - 8,48:1 gegen Orange und damit
 * klar ueber WCAG AA; helle Schrift auf diesem Orange waere durchgefallen.
 *
 * @param array $links Bestehende Aktionslinks.
 * @return array
 */
function adjet_action_links( $links ) {
	$button = sprintf(
		'<a style="background-color:#f2994a;color:#111;font-weight:600;padding:3px 8px;border-radius:4px;position:relative;top:1px" href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=adjet-ads' ) ),
		esc_html__( 'Manage ads', 'hafenstudios-ads' )
	);
	array_unshift( $links, $button );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'adjet_action_links' );

/**
 * Dauerhafter Bewertungs-Link in der Zeile der Plugin-Uebersicht.
 *
 * Ergaenzt den einmaligen Bewertungs-Moment: wer die Karte weggeklickt hat,
 * findet hier trotzdem den Weg. Fuenf Sterne sind im Formular vorausgewaehlt,
 * aenderbar wie jede Vorauswahl.
 *
 * @param array  $links Bestehende Meta-Links.
 * @param string $file  Plugin-Datei der jeweiligen Zeile.
 * @return array
 */
function adjet_row_meta( $links, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file ) {
		return $links;
	}
	$links[] = sprintf(
		'<a href="%s" target="_blank" rel="noopener noreferrer">%s <span style="color:#f6bb07" aria-hidden="true">&#9733;&#9733;&#9733;&#9733;&#9733;</span></a>',
		esc_url( 'https://wordpress.org/support/plugin/hafenstudios-ads/reviews/?rate=5#new-post' ),
		esc_html__( 'Rate this plugin', 'hafenstudios-ads' )
	);
	return $links;
}
add_filter( 'plugin_row_meta', 'adjet_row_meta', 10, 2 );

