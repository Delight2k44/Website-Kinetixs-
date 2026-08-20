<?php
/**
 * Gemeinsame Hilfsfunktionen: Capability-Verwaltung (least privilege).
 *
 * @package Adjet
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Zentrale Berechtigungsprüfung für Adjet.
 *
 * Prüft die eigene Capability manage_adjet und lässt Administratoren über
 * den manage_options-Fallback immer durch – so kann sich niemand aussperren.
 *
 * @return bool
 */
function adjet_current_user_can() {
	return current_user_can( 'manage_adjet' ) || current_user_can( 'manage_options' );
}

/**
 * Adresse des Handbuchs.
 *
 * Stand 1.8.7 gibt es keine öffentlich erreichbare Handbuch-Seite für dieses
 * Plugin: hafenstudios.com/handbuch/ ist ein 404, der Entwurf im Site-Repo ist
 * nicht veröffentlicht und beschreibt die kommerzielle Fassung. Bis dahin zeigt
 * der Link auf die einzige erreichbare Produktseite. Absichtlich ohne
 * Abschnitts-Anker – die Seite hat keine, und tote Anker sind schlimmer als gar
 * keine.
 *
 * @return string
 */
function adjet_manual_url() {
	return 'https://hafenstudios.com/adjet.html#features';
}

/**
 * Click-through rate as it goes on screen, percent sign included.
 *
 * One place for it, because Adjet_Stats::ctr() has no rate to offer when clicks
 * arrive without a single impression, and number_format_i18n( null, 2 ) would
 * throw a deprecation instead of saying so.
 *
 * @param float|int|null $ctr Rate from Adjet_Stats::ctr().
 * @return string
 */
function adjet_ctr_label( $ctr ) {
	if ( null === $ctr ) {
		return __( 'n/a', 'hafenstudios-ads' );
	}

	return number_format_i18n( $ctr, 2 ) . '%';
}

/**
 * Is this block a system block rather than an ad?
 *
 * A consent banner is not delivered to earn clicks and does not compete with
 * ads for space. Its numbers mean something else (decisions, not clicks), so
 * every list, sum and average over "ads" has to leave it out.
 *
 * @param array $block Ad block.
 * @return bool
 */
function adjet_is_system_block( $block ) {
	return isset( $block['template'] ) && 'consent' === $block['template'];
}

/**
 * IDs of all system blocks in a block list.
 *
 * @param array $blocks Blocks.
 * @return int[]
 */
function adjet_system_block_ids( $blocks ) {
	$ids = array();
	foreach ( (array) $blocks as $block ) {
		if ( adjet_is_system_block( $block ) ) {
			$ids[] = (int) $block['id'];
		}
	}
	return $ids;
}

/**
 * Does this active overlay block start hidden with nothing that would ever
 * reveal it on this license?
 *
 * The Pro trigger engine does not exist in the free line: frontend.js only
 * reveals [data-adjet-popup] and [data-adjet-exit] elements, and the consent
 * banner reveals itself. Custom overlay code that ships display:none without
 * one of those hooks and without a script of its own is simply never shown.
 * On a live site such a block ran invisibly for weeks without a word of
 * warning; honesty before upsell, so the admin now says it out loud.
 *
 * @param array $block Ad block.
 * @return bool
 */
function adjet_overlay_never_fires( $block ) {
	if ( empty( $block['enabled'] ) || ! isset( $block['placement'] ) || 'overlay' !== $block['placement'] ) {
		return false;
	}
	$code = isset( $block['code'] ) ? (string) $block['code'] : '';
	if ( '' === $code ) {
		return false;
	}
	if ( false === stripos( $code, 'display:none' ) && false === stripos( $code, 'display: none' ) ) {
		return false; // Visible from the start (bars, banners): it shows.
	}
	foreach ( array( 'data-adjet-popup', 'data-adjet-exit', 'data-adjet-consent-banner', 'data-adjet-countdown' ) as $hook ) {
		if ( false !== stripos( $code, $hook ) ) {
			return false; // frontend.js reveals these itself.
		}
	}
	// Code with a script of its own may reveal itself; "never" would be a lie.
	return false === stripos( $code, '<script' );
}

/**
 * Client-IP für Rate-Limits ermitteln.
 *
 * HTTP_CF_CONNECTING_IP ist ein normaler Request-Header und damit frei
 * fälschbar, sobald die Site NICHT hinter Cloudflare steht – ein Angreifer
 * könnte sich damit beliebig viele „IPs" ausdenken und jedes Rate-Limit
 * umgehen. Der Header wird deshalb nur verwendet, wenn der Betreiber das
 * ausdrücklich zusichert (define( 'ADJET_BEHIND_CF', true ) in wp-config.php).
 *
 * @return string IP-Adresse oder 'unknown'.
 */
function adjet_client_ip() {
	$ip = '';
	if ( defined( 'ADJET_BEHIND_CF' ) && ADJET_BEHIND_CF && isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		$ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
	} elseif ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
	}
	return '' !== $ip ? $ip : 'unknown';
}

/**
 * Der Administrator-Rolle die Capability manage_adjet geben (idempotent, self-healing).
 */
function adjet_add_caps() {
	$role = get_role( 'administrator' );
	if ( $role && ! $role->has_cap( 'manage_adjet' ) ) {
		$role->add_cap( 'manage_adjet' );
	}
}

/**
 * Der Editor-Rolle die Adjet-Capability geben oder entziehen.
 *
 * @param bool $grant true = geben, false = entziehen.
 */
function adjet_sync_editor_cap( $grant ) {
	$role = get_role( 'editor' );
	if ( ! $role ) {
		return;
	}
	$has = $role->has_cap( 'manage_adjet' );
	if ( $grant && ! $has ) {
		$role->add_cap( 'manage_adjet' );
	} elseif ( ! $grant && $has ) {
		$role->remove_cap( 'manage_adjet' );
	}
}

/**
 * Capability manage_adjet aus allen Rollen entfernen (Deinstallation).
 */
function adjet_remove_caps() {
	global $wp_roles;
	if ( ! isset( $wp_roles ) || ! is_object( $wp_roles ) ) {
		return;
	}
	foreach ( array_keys( $wp_roles->roles ) as $slug ) {
		$role = get_role( $slug );
		if ( $role && $role->has_cap( 'manage_adjet' ) ) {
			$role->remove_cap( 'manage_adjet' );
		}
	}
}
