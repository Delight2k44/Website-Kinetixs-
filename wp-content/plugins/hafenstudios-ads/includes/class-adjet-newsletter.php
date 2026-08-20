<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Newsletter-Anbindung (Provider-Framework).
 *
 * Native Anbieter: SendFox, MailerLite, Brevo, Mailchimp und Kit (ConvertKit),
 * jeweils BYOK-Token. Alle Aufrufe laufen serverseitig über wp_remote_* – der
 * Token verlässt nie den Server, verschlüsselt gespeichert (Adjet_Encryption).
 * Weitere Provider docken über dieselbe Signatur an, ohne die Aufrufer zu ändern.
 */
class Adjet_Newsletter {

	const SENDFOX_BASE    = 'https://api.sendfox.com';
	const MAILERLITE_BASE = 'https://connect.mailerlite.com/api';
	const BREVO_BASE      = 'https://api.brevo.com/v3';
	const KIT_BASE        = 'https://api.kit.com/v4';
	const LISTS_CACHE     = 'adjet_sendfox_lists'; // Back-Compat: SendFox-Cache-Key.

	/**
	 * Last failed signup, for the operator to look at (7 days).
	 *
	 * A transient, not an option: this is a diagnosis note, not data worth
	 * keeping forever. It is the counterpart to the neutral message the visitor
	 * gets - without it nobody would ever learn that a provider is refusing
	 * addresses.
	 */
	const LOG_TRANSIENT = 'adjet_optin_log';

	/**
	 * Verfügbare Provider (id => Anzeigename).
	 *
	 * @return array
	 */
	public static function providers() {
		return array(
			'sendfox'    => 'SendFox',
			'mailerlite' => 'MailerLite',
			'brevo'      => 'Brevo',
			'mailchimp'  => 'Mailchimp',
			'kit'        => 'Kit (ConvertKit)',
		);
	}

	/**
	 * Anzeigename eines Providers (Fallback: die ID).
	 *
	 * @param string $provider Provider-ID.
	 * @return string
	 */
	private static function label( $provider ) {
		$providers = self::providers();
		return isset( $providers[ $provider ] ) ? $providers[ $provider ] : (string) $provider;
	}

	/**
	 * Transient-Schlüssel für die Listen eines Providers.
	 *
	 * SendFox behält den historischen Schlüssel, damit bestehende Caches nach
	 * dem Update nicht ins Leere laufen.
	 *
	 * @param string $provider Provider-ID.
	 * @return string
	 */
	private static function lists_cache_key( $provider ) {
		return 'adjet_' . $provider . '_lists';
	}

	/**
	 * Ist ein Provider verbunden? (Token hinterlegt.)
	 *
	 * @param string $provider Provider-ID.
	 * @return bool
	 */
	public static function is_configured( $provider = 'sendfox' ) {
		if ( ! array_key_exists( $provider, self::providers() ) ) {
			return false;
		}
		return Adjet_Data::has_provider_token( $provider );
	}

	/**
	 * Listen des Providers abrufen (gecacht, 5 Minuten, je Provider).
	 *
	 * @param string $provider Provider-ID.
	 * @param bool   $force    Cache umgehen.
	 * @return array|WP_Error Liste [ id => name, ... ] oder Fehler.
	 */
	public static function lists( $provider = 'sendfox', $force = false ) {
		if ( ! array_key_exists( $provider, self::providers() ) ) {
			return new WP_Error( 'adjet_provider', __( 'Unknown newsletter provider.', 'hafenstudios-ads' ) );
		}
		if ( ! self::is_configured( $provider ) ) {
			return new WP_Error( 'adjet_no_token', self::no_token_error( $provider ) );
		}

		$cache_key = self::lists_cache_key( $provider );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		switch ( $provider ) {
			case 'sendfox':
				$out = self::sendfox_lists();
				break;
			case 'mailerlite':
				$out = self::mailerlite_lists();
				break;
			case 'brevo':
				$out = self::brevo_lists();
				break;
			case 'mailchimp':
				$out = self::mailchimp_lists();
				break;
			case 'kit':
				$out = self::kit_lists();
				break;
			default:
				$out = new WP_Error( 'adjet_provider', __( 'Unknown newsletter provider.', 'hafenstudios-ads' ) );
		}

		if ( is_wp_error( $out ) ) {
			return $out;
		}

		set_transient( $cache_key, $out, 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Cache der Listen leeren (z. B. nach Token-Wechsel) – für ALLE Provider.
	 */
	public static function flush_lists() {
		foreach ( array_keys( self::providers() ) as $provider ) {
			delete_transient( self::lists_cache_key( $provider ) );
		}
	}

	/**
	 * E-Mail-Adresse eintragen (Double-Opt-in regelt der Anbieter).
	 *
	 * Whatever the provider answers stays in here. Two outcomes leave this
	 * method: subscribed, or not possible right now. An ADDRESS the provider
	 * refuses (already on the list, deleted before, unsubscribed) counts as
	 * subscribed - anything else would tell every visitor who is on the list.
	 *
	 * @param string $email    E-Mail.
	 * @param string $list_id  Listen-ID (optional, je nach Anbieter).
	 * @param string $name     Vorname (optional).
	 * @param string $provider Provider-ID.
	 * @return true|WP_Error
	 */
	public static function subscribe( $email, $list_id = '', $name = '', $provider = 'sendfox' ) {
		if ( ! array_key_exists( $provider, self::providers() ) ) {
			return new WP_Error( 'adjet_provider', __( 'Unknown newsletter provider.', 'hafenstudios-ads' ) );
		}
		if ( ! self::is_configured( $provider ) ) {
			return new WP_Error( 'adjet_no_token', __( 'Newsletter integration is not set up.', 'hafenstudios-ads' ) );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'adjet_email', __( 'Please enter a valid e-mail address.', 'hafenstudios-ads' ) );
		}

		switch ( $provider ) {
			case 'sendfox':
				$result = self::sendfox_subscribe( $email, $list_id, $name );
				break;
			case 'mailerlite':
				$result = self::mailerlite_subscribe( $email, $list_id, $name );
				break;
			case 'brevo':
				$result = self::brevo_subscribe( $email, $list_id, $name );
				break;
			case 'mailchimp':
				$result = self::mailchimp_subscribe( $email, $list_id, $name );
				break;
			case 'kit':
				$result = self::kit_subscribe( $email, $list_id, $name );
				break;
			default:
				return new WP_Error( 'adjet_provider', __( 'Unknown newsletter provider.', 'hafenstudios-ads' ) );
		}

		if ( ! is_wp_error( $result ) ) {
			return true;
		}

		// The operator sees the raw finding in the backend, the visitor never.
		self::log_failure( $provider, $result );

		if ( self::treat_as_subscribed( $result ) ) {
			return true;
		}

		// Everything else keeps its own error code. None of it reaches the
		// visitor (class-adjet-rest.php answers with one neutral sentence), and
		// the backend needs the codes to tell a missing token from a provider
		// that is down.
		return $result;
	}

	/**
	 * Does this answer count as subscribed towards the visitor?
	 *
	 * Yes for every 4xx the provider sent back about our signup. Not because
	 * every 4xx is a subscription, but because the visitor must not be able to
	 * tell one from another: the address cases (already on the list, deleted
	 * before, blocked after a complaint) arrive as 400 or 422 today, and
	 * whoever spots them by a different answer can walk through a whole list. A
	 * rule that only neutralises certain status codes re-opens that oracle the
	 * day a provider answers the same case with 409.
	 *
	 * Left out is everything that does not depend on the address and therefore
	 * says nothing about it: 401/403 (own code adjet_auth), 429 (the provider
	 * is throttling, which passes by itself), 5xx and every transport error.
	 *
	 * ponytail: the price is known. A real payload error (a required merge
	 * field, a list deleted at the provider) looks like a success to the
	 * visitor as well, although nobody was subscribed. The counterweight is the
	 * log below, which keeps exactly those cases and shows them in the backend.
	 * This gets finer only once a provider ships error codes that separate the
	 * cases properly.
	 *
	 * @param WP_Error $error Fehler aus dem Anbieter-Aufruf.
	 * @return bool
	 */
	private static function treat_as_subscribed( $error ) {
		if ( ! is_wp_error( $error ) || 'adjet_http' !== $error->get_error_code() ) {
			return false;
		}
		$data   = $error->get_error_data();
		$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;
		if ( 429 === $status ) {
			return false;
		}

		return $status >= 400 && $status < 500;
	}

	/**
	 * Does the provider's sentence read like "we know that address already"?
	 *
	 * Only used to keep the log clean, never to decide what goes to the front.
	 * A wrong guess costs one superfluous line in the backend, so the rule may
	 * be rough: either the provider names the submitted address (Mailchimp does
	 * that in all three of its address cases), or it says
	 * already/exists/duplicate/subscribed.
	 *
	 * @param string $message Provider message.
	 * @return bool
	 */
	private static function is_duplicate_note( $message ) {
		$message = (string) $message;
		if ( self::mask_emails( $message ) !== $message ) {
			return true;
		}

		return (bool) preg_match( '/already|exist|duplicate|subscribed/i', $message );
	}

	/**
	 * Record a failed signup for the backend.
	 *
	 * Addresses are masked first, otherwise this entry rebuilds the member list
	 * that the neutral answer just protected.
	 *
	 * The duplicate case is deliberately NOT written. It is not a failure, it
	 * is the most frequent thing that happens to a public form, and it would
	 * push the rare configuration error out of the single slot. It also leaves
	 * no trace that could be read as the yes-or-no answer the front no longer
	 * gives. No error_log either: wp-content/debug.log is reachable over the web
	 * on plenty of servers, and a line appearing right after a signup attempt
	 * would answer that same question.
	 *
	 * @param string   $provider Provider-ID.
	 * @param WP_Error $error    Error from the provider call.
	 * @return void
	 */
	private static function log_failure( $provider, $error ) {
		if ( self::is_duplicate_note( $error->get_error_message() ) ) {
			return;
		}
		// ponytail: keeps the LAST failure only, one transient, no history. The
		// blind spot this leaves is volume: treating a provider's 4xx as success
		// also swallows a genuine payload error (a wrong merge field, a required
		// field at the provider), and a single entry does not show that it
		// happens on every signup. Count per status code here if that turns up.
		$data = $error->get_error_data();
		set_transient(
			self::LOG_TRANSIENT,
			array(
				'time'     => time(),
				'provider' => self::label( $provider ),
				'status'   => ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0,
				'message'  => self::mask_emails( $error->get_error_message() ),
			),
			7 * DAY_IN_SECONDS
		);
	}

	/**
	 * Make e-mail addresses in a text unreadable.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_emails( $text ) {
		return preg_replace( '/[^\s<>"\',;]+@[^\s<>"\',;]+/', '***@***', (string) $text );
	}

	/**
	 * Read the last failed signup (empty when there was none).
	 *
	 * @return array
	 */
	public static function last_failure() {
		$entry = get_transient( self::LOG_TRANSIENT );

		return is_array( $entry ) ? $entry : array();
	}

	/**
	 * Verbindung testen (Listen abrufen, Cache umgehen).
	 *
	 * @param string $provider Provider-ID.
	 * @return array|WP_Error
	 */
	public static function test( $provider = 'sendfox' ) {
		return self::lists( $provider, true );
	}

	/* ---------------------------------------------------------------------
	 * SendFox
	 * ------------------------------------------------------------------- */

	/**
	 * SendFox-Listen abrufen (folgt der Paginierung bis max. 10 Seiten).
	 *
	 * @return array|WP_Error
	 */
	private static function sendfox_lists() {
		$out = array();
		$url = self::SENDFOX_BASE . '/lists';
		// SendFox paginiert; wir folgen next_page_url bis maximal 10 Seiten.
		for ( $page = 0; $page < 10 && $url; $page++ ) {
			$res = self::request( 'sendfox', 'GET', $url );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$rows = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$out[ (string) $row['id'] ] = isset( $row['name'] ) ? (string) $row['name'] : ( '#' . $row['id'] );
				}
			}
			$url = isset( $res['next_page_url'] ) ? $res['next_page_url'] : '';
		}
		return $out;
	}

	/**
	 * Kontakt bei SendFox eintragen.
	 *
	 * @param string $email   E-Mail.
	 * @param string $list_id Listen-ID (optional).
	 * @param string $name    Vorname (optional).
	 * @return true|WP_Error
	 */
	private static function sendfox_subscribe( $email, $list_id, $name ) {
		$body = array( 'email' => $email );
		if ( '' !== $name ) {
			$body['first_name'] = $name;
		}
		if ( '' !== (string) $list_id ) {
			$body['lists'] = array( (int) $list_id );
		}
		$res = self::request( 'sendfox', 'POST', self::SENDFOX_BASE . '/contacts', $body );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------------------------------------------------------------------
	 * MailerLite (neue API, connect.mailerlite.com)
	 * ------------------------------------------------------------------- */

	/**
	 * MailerLite-Gruppen abrufen (GET /groups, paginiert bis max. 10 Seiten).
	 *
	 * @return array|WP_Error
	 */
	private static function mailerlite_lists() {
		$out = array();
		for ( $page = 1; $page <= 10; $page++ ) {
			$url = self::MAILERLITE_BASE . '/groups?limit=100&page=' . $page;
			$res = self::request( 'mailerlite', 'GET', $url );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$rows = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$out[ (string) $row['id'] ] = isset( $row['name'] ) ? (string) $row['name'] : ( '#' . $row['id'] );
				}
			}
			if ( count( $rows ) < 100 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Kontakt bei MailerLite eintragen (POST /subscribers).
	 *
	 * @param string $email   E-Mail.
	 * @param string $list_id Gruppen-ID (optional).
	 * @param string $name    Vorname (optional).
	 * @return true|WP_Error
	 */
	private static function mailerlite_subscribe( $email, $list_id, $name ) {
		$body = array( 'email' => $email );
		if ( '' !== (string) $list_id ) {
			$body['groups'] = array( (string) $list_id );
		}
		if ( '' !== $name ) {
			$body['fields'] = array( 'name' => $name );
		}
		$res = self::request( 'mailerlite', 'POST', self::MAILERLITE_BASE . '/subscribers', $body );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------------------------------------------------------------------
	 * Brevo (ehemals Sendinblue)
	 * ------------------------------------------------------------------- */

	/**
	 * Brevo-Listen abrufen (GET /contacts/lists, paginiert bis max. 10 Seiten).
	 *
	 * @return array|WP_Error
	 */
	private static function brevo_lists() {
		$out = array();
		for ( $page = 0; $page < 10; $page++ ) {
			$url = self::BREVO_BASE . '/contacts/lists?limit=50&offset=' . ( $page * 50 );
			$res = self::request( 'brevo', 'GET', $url );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$rows = isset( $res['lists'] ) && is_array( $res['lists'] ) ? $res['lists'] : array();
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$out[ (string) $row['id'] ] = isset( $row['name'] ) ? (string) $row['name'] : ( '#' . $row['id'] );
				}
			}
			if ( count( $rows ) < 50 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Is Brevo's double opt-in flow configured?
	 *
	 * Brevo only sends a confirmation mail through its dedicated DOI flow,
	 * which needs the id of a double opt-in template AND a redirection URL.
	 * Both set = DOI, anything less = direct entry (and the success message
	 * then stops promising a mail, see the REST optin endpoint).
	 *
	 * @return bool
	 */
	public static function brevo_doi_configured() {
		$settings = Adjet_Data::get_settings();
		return ! empty( $settings['brevo_doi_template'] ) && ! empty( $settings['brevo_doi_redirect'] );
	}

	/**
	 * Kontakt bei Brevo eintragen.
	 *
	 * Mit konfiguriertem DOI-Flow läuft die Anmeldung über
	 * POST /contacts/doubleOptinConfirmation: Brevo verschickt die
	 * Bestätigungsmail aus der Vorlage und legt den Kontakt erst nach der
	 * Bestätigung in der Liste ab. Ohne DOI-Konfiguration wie bisher der
	 * Direkteintrag (POST /contacts).
	 *
	 * @param string $email   E-Mail.
	 * @param string $list_id Listen-ID (optional; für DOI verlangt Brevo eine).
	 * @param string $name    Vorname (optional).
	 * @return true|WP_Error
	 */
	private static function brevo_subscribe( $email, $list_id, $name ) {
		if ( self::brevo_doi_configured() ) {
			$settings = Adjet_Data::get_settings();
			$body     = array(
				'email'          => $email,
				'templateId'     => (int) $settings['brevo_doi_template'],
				'redirectionUrl' => (string) $settings['brevo_doi_redirect'],
				// Required by the endpoint. Without a picked list Brevo
				// answers 400; that is a configuration error and lands in
				// the operator's log like every other payload problem.
				'includeListIds' => '' !== (string) $list_id ? array( (int) $list_id ) : array(),
			);
			if ( '' !== $name ) {
				$body['attributes'] = array( 'FIRSTNAME' => $name );
			}
			$res = self::request( 'brevo', 'POST', self::BREVO_BASE . '/contacts/doubleOptinConfirmation', $body );
			return is_wp_error( $res ) ? $res : true;
		}
		// updateEnabled stays OFF. With the flag Brevo would quietly write an
		// existing contact into the configured list, including someone who
		// unsubscribed from that very list, and Brevo sends no confirmation
		// mail at this endpoint. Without it Brevo answers a known address with
		// 400 "Contact already exist", and that already counts as a success
		// towards the visitor (see treat_as_subscribed): same answer, without
		// touching anybody else's contact record.
		$body = array( 'email' => $email );
		if ( '' !== (string) $list_id ) {
			$body['listIds'] = array( (int) $list_id );
		}
		if ( '' !== $name ) {
			$body['attributes'] = array( 'FIRSTNAME' => $name );
		}
		$res = self::request( 'brevo', 'POST', self::BREVO_BASE . '/contacts', $body );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------------------------------------------------------------------
	 * Mailchimp
	 * ------------------------------------------------------------------- */

	/**
	 * Mailchimp-Basis-URL aus dem Rechenzentrum im API-Key ableiten.
	 *
	 * Der Key hat das Format "<key>-<dc>", z. B. "abc123-us21" → dc "us21".
	 *
	 * @return string|WP_Error
	 */
	private static function mailchimp_base() {
		$token = Adjet_Data::get_provider_token( 'mailchimp' );
		$dc    = '';
		$pos   = strrpos( $token, '-' );
		if ( false !== $pos ) {
			$dc = substr( $token, $pos + 1 );
		}
		$dc = preg_replace( '/[^a-z0-9]/', '', strtolower( $dc ) );
		if ( '' === $dc ) {
			return new WP_Error( 'adjet_mailchimp', __( 'Mailchimp API key without a data center (format: key-usXX).', 'hafenstudios-ads' ) );
		}
		return 'https://' . $dc . '.api.mailchimp.com/3.0';
	}

	/**
	 * Mailchimp-Listen (Audiences) abrufen (GET /lists).
	 *
	 * @return array|WP_Error
	 */
	private static function mailchimp_lists() {
		$base = self::mailchimp_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$res = self::request( 'mailchimp', 'GET', $base . '/lists?count=1000&fields=lists.id,lists.name' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out  = array();
		$rows = isset( $res['lists'] ) && is_array( $res['lists'] ) ? $res['lists'] : array();
		foreach ( $rows as $row ) {
			if ( isset( $row['id'] ) ) {
				$out[ (string) $row['id'] ] = isset( $row['name'] ) ? (string) $row['name'] : ( '#' . $row['id'] );
			}
		}
		return $out;
	}

	/**
	 * Kontakt bei Mailchimp eintragen (POST /lists/<id>/members).
	 *
	 * status "pending" erzwingt das Double-Opt-in auf Mailchimp-Seite.
	 *
	 * @param string $email   E-Mail.
	 * @param string $list_id Listen-ID (Audience, Pflicht).
	 * @param string $name    Vorname (optional).
	 * @return true|WP_Error
	 */
	private static function mailchimp_subscribe( $email, $list_id, $name ) {
		if ( '' === (string) $list_id ) {
			return new WP_Error( 'adjet_list', __( 'Please pick a list (audience) for Mailchimp.', 'hafenstudios-ads' ) );
		}
		$base = self::mailchimp_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$body = array(
			'email_address' => $email,
			'status'        => 'pending',
		);
		if ( '' !== $name ) {
			$body['merge_fields'] = array( 'FNAME' => $name );
		}
		$url = $base . '/lists/' . rawurlencode( (string) $list_id ) . '/members';
		$res = self::request( 'mailchimp', 'POST', $url, $body );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------------------------------------------------------------------
	 * Kit (ConvertKit), v4-API
	 * ------------------------------------------------------------------- */

	/**
	 * Kit-Formulare als Listen-Auswahl abrufen (GET /v4/forms).
	 *
	 * Cursor-Paginierung (pagination.end_cursor -> ?after=), maximal 10 Seiten;
	 * der API-Default status=active blendet archivierte Formulare bereits aus.
	 *
	 * @return array|WP_Error
	 */
	private static function kit_lists() {
		$out   = array();
		$after = '';
		for ( $page = 0; $page < 10; $page++ ) {
			$url = self::KIT_BASE . '/forms?per_page=500' . ( '' !== $after ? '&after=' . rawurlencode( $after ) : '' );
			$res = self::request( 'kit', 'GET', $url );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$rows = isset( $res['forms'] ) && is_array( $res['forms'] ) ? $res['forms'] : array();
			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$out[ (string) $row['id'] ] = isset( $row['name'] ) ? (string) $row['name'] : ( '#' . $row['id'] );
				}
			}
			if ( empty( $res['pagination']['has_next_page'] ) || empty( $res['pagination']['end_cursor'] ) ) {
				break;
			}
			$after = (string) $res['pagination']['end_cursor'];
		}
		return $out;
	}

	/**
	 * Kontakt bei Kit eintragen: erst den Subscriber anlegen bzw. aktualisieren
	 * (POST /v4/subscribers wirkt als Upsert), dann dem gewählten Formular
	 * zuordnen (POST /v4/forms/{id}/subscribers) – die Zuordnung darf laut
	 * v4-Doku nur bestehende Subscriber erhalten, daher die Reihenfolge. Hat
	 * das Formular Double-Opt-in aktiv, verschickt Kit daraufhin selbst die
	 * Bestätigungs-Mail (Incentive Email).
	 *
	 * @param string $email   E-Mail.
	 * @param string $list_id Formular-ID (Pflicht).
	 * @param string $name    Vorname (optional).
	 * @return true|WP_Error
	 */
	private static function kit_subscribe( $email, $list_id, $name ) {
		if ( '' === (string) $list_id ) {
			return new WP_Error( 'adjet_list', __( 'Please pick a form for Kit.', 'hafenstudios-ads' ) );
		}
		$body = array( 'email_address' => $email );
		if ( '' !== $name ) {
			$body['first_name'] = $name;
		}
		$res = self::request( 'kit', 'POST', self::KIT_BASE . '/subscribers', $body );
		// An address Kit refuses here must NOT end the method: only the second
		// call assigns the form, and only that assignment triggers the
		// confirmation mail. Returning early would leave the visitor with a
		// confirmation message and no mail.
		if ( is_wp_error( $res ) ) {
			// This is the one call whose error subscribe() never sees. Without
			// the line below a Kit account that refuses every subscriber stays
			// invisible in the log.
			self::log_failure( 'kit', $res );
			if ( ! self::treat_as_subscribed( $res ) ) {
				return $res;
			}
		}
		$res = self::request( 'kit', 'POST', self::KIT_BASE . '/forms/' . rawurlencode( (string) $list_id ) . '/subscribers', array( 'email_address' => $email ) );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------------------------------------------------------------------
	 * Transport
	 * ------------------------------------------------------------------- */

	/**
	 * Fehlermeldung "kein Token hinterlegt" je Anbieter.
	 *
	 * @param string $provider Provider-ID.
	 * @return string
	 */
	private static function no_token_error( $provider ) {
		/* translators: %s: newsletter provider, e.g. SendFox */
		return sprintf( __( 'No %s token stored.', 'hafenstudios-ads' ), self::label( $provider ) );
	}

	/**
	 * Anbieterspezifische Auth-Header (oder Fehler, wenn kein Token da ist).
	 *
	 * @param string $provider Provider-ID.
	 * @return array|WP_Error
	 */
	private static function auth_headers( $provider ) {
		$token = Adjet_Data::get_provider_token( $provider );
		if ( '' === $token ) {
			return new WP_Error( 'adjet_no_token', self::no_token_error( $provider ) );
		}
		switch ( $provider ) {
			case 'sendfox':
			case 'mailerlite':
				return array( 'Authorization' => 'Bearer ' . $token );
			case 'brevo':
				return array( 'api-key' => $token );
			case 'mailchimp':
				// HTTP-Basic: beliebiger Benutzername, Passwort = API-Key.
				return array( 'Authorization' => 'Basic ' . base64_encode( 'adjet:' . $token ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			case 'kit':
				// v4-API-Key-Auth (verifiziert gegen developers.kit.com, 12.08.2026).
				return array( 'X-Kit-Api-Key' => $token );
		}
		return new WP_Error( 'adjet_provider', __( 'Unknown newsletter provider.', 'hafenstudios-ads' ) );
	}

	/**
	 * Authentifizierter Request gegen die API des jeweiligen Anbieters.
	 *
	 * @param string $provider Provider-ID.
	 * @param string $method   GET|POST|PUT.
	 * @param string $url      Vollständige URL.
	 * @param array  $body     Body (bei POST/PUT).
	 * @return array|WP_Error Dekodierte Antwort oder Fehler.
	 */
	private static function request( $provider, $method, $url, $body = array() ) {
		$headers = self::auth_headers( $provider );
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
		);
		if ( 'POST' === $method || 'PUT' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			// Own code, so the caller can tell "we never reached the provider"
			// from "the provider answered and said no". The wording stays raw:
			// lists() shows it in the backend, where cURL and DNS details are
			// the only way to find a broken connection.
			return new WP_Error( 'adjet_transport', $response->get_error_message(), array( 'provider' => $provider ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code || 403 === $code ) {
			/* translators: %s: newsletter provider, e.g. SendFox */
			return new WP_Error( 'adjet_auth', sprintf( __( '%s rejected the token. Please check it.', 'hafenstudios-ads' ), self::label( $provider ) ), array( 'status' => $code, 'provider' => $provider ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$api_msg = '';
			if ( is_array( $json ) ) {
				foreach ( array( 'message', 'detail', 'error', 'title', 'errors' ) as $key ) {
					if ( ! isset( $json[ $key ] ) ) {
						continue;
					}
					// Kit v4 answers with {"errors":["..."]}. Without this
					// branch every Kit problem is logged as a bare status code
					// and the actual reason is lost.
					$value = is_array( $json[ $key ] ) ? implode( ' ', array_filter( $json[ $key ], 'is_string' ) ) : $json[ $key ];
					if ( is_string( $value ) && '' !== $value ) {
						$api_msg = $value;
						break;
					}
				}
			}
			$msg = ( '' !== $api_msg )
				? $api_msg
				/* translators: 1: provider name, 2: HTTP status code */
				: sprintf( __( '%1$s error (HTTP %2$d).', 'hafenstudios-ads' ), self::label( $provider ), $code );
			// Status and body travel with the error. Without them subscribe()
			// cannot tell a refused address from a broken setup, and the raw
			// provider sentence would have to be shown to decide anything.
			return new WP_Error( 'adjet_http', $msg, array( 'status' => $code, 'provider' => $provider ) );
		}

		return is_array( $json ) ? $json : array();
	}
}
