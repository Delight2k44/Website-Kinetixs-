<?php
/**
 * Deinstallation. Löscht NUR, wenn es in den Einstellungen ausdrücklich
 * erlaubt wurde ("Delete all data on uninstall", Standard: aus).
 *
 * Das ist kein Zieren, sondern Koexistenz-Schutz: die von hafenstudios.com
 * verteilte Fassung teilt sich Optionen und Statistik-Tabelle mit dieser hier.
 * Ohne den Schalter würde das Entfernen der einen Fassung der anderen die
 * Anzeigen unter den Füßen wegziehen.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'includes/functions.php';

/**
 * Aufräumen, sofern zugestimmt.
 *
 * @return bool true = gelöscht, false = alles bleibt stehen.
 */
function adjet_uninstall_cleanup() {
	$settings = get_option( 'adjet_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data'] ) ) {
		return false;
	}

	// Capability aus allen Rollen entfernen.
	adjet_remove_caps();

	// Optionen löschen.
	delete_option( 'adjet_ad_blocks' );
	delete_option( 'adjet_last_id' );
	delete_option( 'adjet_settings' );
	delete_option( 'adjet_db_version' );
	delete_option( 'adjet_migrated' );
	delete_option( 'adjet_onboarding_done' );
	delete_option( 'adjet_moments' );
	delete_option( 'adjet_installed_at' );
	delete_option( 'adjet_sec_anthropic_api_key' );
	delete_option( 'adjet_ai_usage' );
	delete_option( 'adjet_enc_key' );
	delete_option( 'adjet_splittest_group' );
	delete_option( 'adjet_splittest_started' );
	delete_transient( 'adjet_moment_totals' );
	delete_transient( 'adjet_week_stats' );
	delete_transient( 'adjet_optin_log' );

	// Newsletter-Tokens und Listen-Caches aller Anbieter. Bewusst als feste
	// Liste: uninstall.php läuft ohne geladene Plugin-Klassen.
	foreach ( array( 'sendfox', 'mailerlite', 'brevo', 'mailchimp', 'kit' ) as $adjet_provider ) {
		delete_option( 'adjet_sec_' . $adjet_provider . '_token' );
		delete_transient( 'adjet_' . $adjet_provider . '_lists' );
	}

	// Statistik-Tabelle entfernen.
	global $wpdb;
	$adjet_table = $wpdb->prefix . 'adjet_stats';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $adjet_table ) );

	return true;
}

adjet_uninstall_cleanup();
