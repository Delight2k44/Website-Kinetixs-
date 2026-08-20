<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vorlagen-Bibliothek für Adjet.
 *
 * Free-Vorlagen bringen ein Feld-Schema (fields) + einen HTML-Blueprint mit
 * {{platzhaltern}} mit. Der Assistent rendert aus den Feldern ein schlankes
 * Formular; gespeichert werden die Feldwerte, der Anzeigencode wird aus
 * Blueprint + Feldern erzeugt. Pro-Vorlagen sind „sichtbar, aber gesperrt"
 * (nur Teaser). Alles über den Filter `adjet_templates` erweiterbar.
 */
class Adjet_Templates {

	/**
	 * Alle Vorlagen (Free-Standard + per Filter erweiterbar).
	 *
	 * @return array
	 */
	public static function all() {
		return apply_filters( 'adjet_templates', self::defaults() );
	}

	/**
	 * Eine Vorlage nach ID.
	 *
	 * @param string $id Vorlagen-ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		foreach ( self::all() as $tpl ) {
			if ( isset( $tpl['id'] ) && $tpl['id'] === $id ) {
				return $tpl;
			}
		}
		return null;
	}

	/**
	 * Mapper-Typ einer Vorlage: wie werden Feldwerte zum Ergebnis?
	 *
	 * - `blueprint` : Werte füllen einen HTML-Blueprint mit {{platzhaltern}}.
	 * - `settings`  : Werte werden auf Ad-Block-Einstellungen gemappt (z. B. AdSense).
	 * - `provider`  : reserviert (Newsletter/Provider-Anbindung, folgt später).
	 * Ohne expliziten `mapper` gilt `blueprint`, sofern ein Blueprint vorhanden ist.
	 *
	 * @param array|null $tpl Vorlage.
	 * @return string Mapper-Typ oder '' (kein Assistent).
	 */
	public static function mapper( $tpl ) {
		if ( ! empty( $tpl['mapper'] ) && in_array( $tpl['mapper'], array( 'blueprint', 'settings', 'provider' ), true ) ) {
			return $tpl['mapper'];
		}
		return ! empty( $tpl['blueprint'] ) ? 'blueprint' : '';
	}

	/**
	 * Hat die Vorlage einen Assistenten (Felder + gültiger Mapper)?
	 *
	 * @param array|null $tpl Vorlage.
	 * @return bool
	 */
	public static function has_assistant( $tpl ) {
		return ! empty( $tpl['fields'] ) && '' !== self::mapper( $tpl );
	}

	/**
	 * Feldwerte auf Ad-Block-Einstellungen abbilden (settings-Mapper).
	 *
	 * Erlaubt sind nur kuratierte Zielschlüssel; die eigentliche Bereinigung
	 * übernimmt anschließend Adjet_Data::sanitize_block über die Standard-Sanitizer.
	 *
	 * @param array|null $tpl    Vorlage.
	 * @param array      $values key => Wert der Assistent-Felder.
	 * @return array Ziel-Einstellung => Rohwert.
	 */
	public static function map_settings( $tpl, $values ) {
		$allowed = array( 'ad_type', 'adsense_client', 'adsense_slot', 'adsense_format', 'adsense_full_width_responsive', 'group', 'weight', 'alignment', 'margin', 'label', 'logged_out_only', 'lazy' );
		$out     = array();

		$fixed = isset( $tpl['settings'] ) ? (array) $tpl['settings'] : array();
		foreach ( $fixed as $k => $v ) {
			if ( in_array( $k, $allowed, true ) ) {
				$out[ $k ] = $v;
			}
		}

		foreach ( (array) ( isset( $tpl['fields'] ) ? $tpl['fields'] : array() ) as $f ) {
			if ( empty( $f['maps_to'] ) || ! in_array( $f['maps_to'], $allowed, true ) ) {
				continue;
			}
			$key = isset( $f['key'] ) ? $f['key'] : '';
			$val = ( '' !== $key && isset( $values[ $key ] ) && '' !== $values[ $key ] )
				? $values[ $key ]
				: ( isset( $f['default'] ) ? $f['default'] : '' );
			$out[ $f['maps_to'] ] = $val;
		}
		return $out;
	}

	/**
	 * Blueprint mit Feldwerten zu HTML rendern (Escaping je Feldtyp im Mapper).
	 *
	 * @param array $tpl    Vorlage (mit blueprint + fields).
	 * @param array $values key => Wert.
	 * @return string
	 */
	public static function render_blueprint( $tpl, $values ) {
		if ( empty( $tpl['blueprint'] ) ) {
			return '';
		}
		$html   = $tpl['blueprint'];
		$fields = isset( $tpl['fields'] ) ? (array) $tpl['fields'] : array();

		// K1: {{cookie_image}} ist berechnet (kein eigenes Feld) und wird VOR den
		// Feldwerten aufgelöst, damit Feldinhalte den Platzhalter nicht nachschieben
		// können. Bewusst ohne Feld-Default: fehlt cookie_style, gibt es kein Bild,
		// so bleiben Bestandsblöcke beim erneuten Speichern unverändert bildlos.
		if ( false !== strpos( $html, '{{cookie_image}}' ) ) {
			$html = str_replace( '{{cookie_image}}', self::cookie_image( isset( $values['cookie_style'] ) ? $values['cookie_style'] : '' ), $html );
		}

		foreach ( $fields as $f ) {
			$key = $f['key'];
			$raw = ( isset( $values[ $key ] ) && '' !== $values[ $key ] )
				? $values[ $key ]
				: ( isset( $f['default'] ) ? $f['default'] : '' );

			switch ( isset( $f['type'] ) ? $f['type'] : 'text' ) {
				case 'url':
					$safe = esc_url( $raw );
					break;
				case 'farbe':
					$safe = preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) $raw ) ? $raw : ( isset( $f['default'] ) ? $f['default'] : '#14a08c' );
					break;
				case 'zahl':
					$safe = (string) intval( $raw );
					break;
				case 'textarea':
					$safe = nl2br( esc_html( $raw ) );
					break;
				default:
					$safe = esc_html( $raw );
			}
			$html = str_replace( '{{' . $key . '}}', $safe, $html );
		}
		return $html;
	}

	/**
	 * K1: die freien Cookie-Stile (Slug-Whitelist). Pro liefert fünf weitere
	 * plus "custom"; in Free fallen die auf none zurück (sanitize_block).
	 *
	 * @return array
	 */
	public static function cookie_styles() {
		return array( 'flat', 'mascot', 'monoline', 'realistic' );
	}

	/**
	 * K1: {{cookie_image}} auflösen: dekoratives img-Tag auf das mitgelieferte
	 * WebP oder leerer String bei none/unbekannt/fehlend.
	 *
	 * @param string $style Stil-Slug aus cookie_style.
	 * @return string
	 */
	public static function cookie_image( $style ) {
		if ( ! in_array( (string) $style, self::cookie_styles(), true ) ) {
			return '';
		}
		$url = ADJET_PLUGIN_URL . 'public/cookies/cookie-' . $style . '.webp';
		return '<img src="' . esc_url( $url ) . '" alt="" aria-hidden="true" width="120" height="80" decoding="async" style="flex:none;width:clamp(56px,12vw,120px);height:auto">';
	}

	/**
	 * The trigger attribute a template overlay's root element must carry so
	 * the free frontend reveals it ('' for templates without one).
	 *
	 * @param string $tpl_id Template id.
	 * @return string
	 */
	public static function overlay_trigger_attr( $tpl_id ) {
		$map = array(
			'popup-newsletter' => 'data-adjet-popup',
			'exit-newsletter'  => 'data-adjet-exit',
		);
		return isset( $map[ $tpl_id ] ) ? $map[ $tpl_id ] : '';
	}

	/**
	 * KI-befüllbare Felder einer Vorlage (Textfelder für Copy-Vorschläge).
	 *
	 * Standard: text/textarea sind KI-fähig. Ein Feld kann per `'ai' => false`
	 * ausgeschlossen werden (z. B. IDs). Nicht-Text-Typen (url/farbe/zahl/auswahl)
	 * sind nie KI-Felder.
	 *
	 * @param array|null $tpl Vorlage.
	 * @return array Liste der Feld-Definitionen.
	 */
	public static function ai_fields( $tpl ) {
		$out = array();
		foreach ( (array) ( isset( $tpl['fields'] ) ? $tpl['fields'] : array() ) as $f ) {
			$type = isset( $f['type'] ) ? $f['type'] : 'text';
			if ( in_array( $type, array( 'text', 'textarea' ), true ) && ( ! isset( $f['ai'] ) || $f['ai'] ) ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	/**
	 * Standardwerte aller Felder einer Vorlage.
	 *
	 * @param array $tpl Vorlage.
	 * @return array
	 */
	public static function default_values( $tpl ) {
		$out = array();
		foreach ( (array) ( isset( $tpl['fields'] ) ? $tpl['fields'] : array() ) as $f ) {
			$out[ $f['key'] ] = isset( $f['default'] ) ? $f['default'] : '';
		}
		return $out;
	}

	/**
	 * Mitgelieferte Vorlagen.
	 *
	 * @return array
	 */
	private static function defaults() {
		return array(
			array(
				'id'        => 'adsense',
				'name'      => __( 'Google AdSense', 'hafenstudios-ads' ),
				'category'  => __( 'AdSense', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#4285f4',
				'icon'      => '📐',
				'desc'      => __( 'Set up an AdSense ad unit: enter Publisher ID and slot, the plugin builds the responsive code.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				'mapper'    => 'settings',
				'settings'  => array(
					'ad_type'                       => 'adsense',
					'adsense_full_width_responsive' => true,
				),
				'fields'    => array(
					array(
						'key'         => 'client',
						'label'       => __( 'Publisher ID', 'hafenstudios-ads' ),
						'type'        => 'text',
						'maps_to'     => 'adsense_client',
						'default'     => '',
						'required'    => true,
						'ai'          => false,
						'placeholder' => 'ca-pub-1234567890123456',
						'pattern'     => '(ca-pub-)?[0-9]{10,20}',
						'help'        => __( 'Your AdSense Publisher ID in the ca-pub-… format (in AdSense under Account → Account information). Can be stored globally under Settings.', 'hafenstudios-ads' ),
					),
					array(
						'key'         => 'slot',
						'label'       => __( 'Ad unit ID (slot)', 'hafenstudios-ads' ),
						'type'        => 'text',
						'maps_to'     => 'adsense_slot',
						'default'     => '',
						'required'    => true,
						'ai'          => false,
						'placeholder' => '1234567890',
						'pattern'     => '[0-9]{6,16}',
						'help'        => __( 'The slot ID of the AdSense ad unit (digits only).', 'hafenstudios-ads' ),
					),
					array(
						'key'     => 'format',
						'label'   => __( 'Format', 'hafenstudios-ads' ),
						'type'    => 'auswahl',
						'maps_to' => 'adsense_format',
						'default' => 'auto',
						'options' => array(
							'auto'       => __( 'Auto / responsive', 'hafenstudios-ads' ),
							'rectangle'  => __( 'Rectangle', 'hafenstudios-ads' ),
							'horizontal' => __( 'Horizontal', 'hafenstudios-ads' ),
							'vertical'   => __( 'Vertical', 'hafenstudios-ads' ),
							'in_article' => __( 'In-article (fluid)', 'hafenstudios-ads' ),
							'multiplex'  => __( 'Multiplex (related content grid)', 'hafenstudios-ads' ),
						),
					),
				),
			),
			array(
				'id'        => 'banner',
				'name'      => __( 'CTA banner', 'hafenstudios-ads' ),
				'category'  => __( 'Banner', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '🏷️',
				'desc'      => __( 'Eye-catching banner with a button, ideal for promotions and recommendations.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Your headline here', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'A short benefit line on why to click.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'See it now →', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_banner(),
			),
			array(
				'id'        => 'image-banner',
				'name'      => __( 'Image banner', 'hafenstudios-ads' ),
				'category'  => __( 'Banner', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '🖼️',
				'desc'      => __( 'The simplest ad of all: a linked banner image. Enter the image URL and target, done.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				'fields'    => array(
					array( 'key' => 'image', 'label' => __( 'Image URL', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '', 'required' => true, 'ai' => false, 'help' => __( 'URL of the banner image, e.g. from the media library.', 'hafenstudios-ads' ) ),
					array( 'key' => 'alt', 'label' => __( 'Alt text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => '', 'ai' => false, 'ai_alt' => 'image', 'help' => __( 'Describes the image for screen readers and when it fails to load.', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'radius', 'label' => __( 'Corner radius (px)', 'hafenstudios-ads' ), 'type' => 'zahl', 'default' => '0', 'erweitert' => true ),
				),
				'blueprint' => self::bp_image_banner(),
			),
			array(
				'id'        => 'html-code',
				'name'      => __( 'HTML / custom code', 'hafenstudios-ads' ),
				'category'  => __( 'Code', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#64748b',
				'icon'      => '🧩',
				'desc'      => __( 'Empty code tile for ad network snippets or your own HTML. Opens the code editor directly.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				// Bewusst KEIN Assistent: der Platzhalter-Kommentar landet als
				// Rohcode im Editor, das unfiltered_html-Gate greift dort wie bei
				// jedem selbst eingefügten Code.
				'code'      => '<!-- Paste your ad code here: HTML or your ad network\'s snippet. -->',
			),
			// K5 (2.1.0): consent steht direkt hinter den Kern-Anzeigenformaten,
			// damit die Vorlage im Assistenten im ersten Sichtbereich liegt.
			// Reine Katalog-Reihenfolge, Bestandsblöcke bleiben unberührt.
			array(
				'id'        => 'consent',
				'name'      => __( 'Cookie consent banner', 'hafenstudios-ads' ),
				'category'  => __( 'Consent', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#0e9384',
				'icon'      => '🍪',
				'desc'      => __( 'GDPR consent bar: visitors accept or decline. Sets the signal your consent-gated ads are waiting for (Google Consent Mode v2).', 'hafenstudios-ads' ),
				'placement' => 'overlay',
				'fields'    => array(
					array( 'key' => 'text', 'label' => __( 'Notice text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'We use cookies and similar technologies, including to serve personalized ads. By choosing "Accept all" you agree to this. Learn more in our', 'hafenstudios-ads' ), 'required' => true, 'ai' => false ),
					array( 'key' => 'privacy_url', 'label' => __( 'Privacy policy link', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '/datenschutz/', 'required' => true, 'ai' => false ),
					array( 'key' => 'privacy_label', 'label' => __( 'Link text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'privacy policy', 'hafenstudios-ads' ), 'ai' => false ),
					array( 'key' => 'accept', 'label' => __( '"Accept" button', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Accept all', 'hafenstudios-ads' ), 'ai' => false ),
					array( 'key' => 'decline', 'label' => __( '"Decline" button', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Essential only', 'hafenstudios-ads' ), 'ai' => false ),
					// K1: Keks-Bild neben dem Text. Default flat gilt nur für NEU
					// angelegte Blöcke; Bestandsblöcke ohne gespeicherten Wert
					// bleiben bildlos (cookie_image() kennt keinen Feld-Default).
					array( 'key' => 'cookie_style', 'label' => __( 'Choose your Cookie', 'hafenstudios-ads' ), 'type' => 'cookie', 'default' => 'flat', 'ai' => false ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#0e9384', 'erweitert' => true ),
				),
				'blueprint' => self::bp_consent(),
			),
			array(
				'id'        => 'sponsored-note',
				'name'      => __( 'Sponsored content note', 'hafenstudios-ads' ),
				'category'  => __( 'Disclosure', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#f2994a',
				'icon'      => 'ℹ️',
				'desc'      => __( 'Subtle notice box at the top of the post: "Ad" or "Contains advertising", optionally with a link to more info.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				'fields'    => array(
					array( 'key' => 'badge', 'label' => __( 'Labelling', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Ad', 'hafenstudios-ads' ), 'required' => true, 'ai' => false ),
					array( 'key' => 'text', 'label' => __( 'Notice text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'This post contains advertising or affiliate links.', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'url', 'label' => __( 'Link (optional)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '', 'help' => __( 'Optional: e.g. your transparency or privacy page. Leave empty if you do not want a link.', 'hafenstudios-ads' ) ),
					array( 'key' => 'link_label', 'label' => __( 'Link text (optional)', 'hafenstudios-ads' ), 'type' => 'text', 'default' => '', 'ai' => false, 'help' => __( 'Without a link text, no link is shown.', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#f2994a', 'erweitert' => true ),
				),
				'blueprint' => self::bp_sponsored_note(),
			),
			array(
				'id'        => 'textlink', // ID wie in der Pro-Linie: Bloecke speichern die Vorlagen-ID, beim Linienwechsel muss sie aufloesen.
				'name'      => __( 'Text link / paragraph ad', 'hafenstudios-ads' ),
				'category'  => __( 'Native', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#475569',
				'icon'      => '🔗',
				'desc'      => __( 'Sponsored short paragraph in your content\'s look with labelling and a text link - the classic for directly sold text links.', 'hafenstudios-ads' ),
				'placement' => 'after_paragraph',
				'fields'    => array(
					array( 'key' => 'badge', 'label' => __( 'Labelling', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sponsored', 'hafenstudios-ads' ), 'required' => true, 'ai' => false ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'A short paragraph that reads like your content and makes the case for the link.', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'link_label', 'label' => __( 'Link text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Find out more', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_textlink(),
			),
			array(
				'id'        => 'coupon-box',
				'name'      => __( 'Coupon box', 'hafenstudios-ads' ),
				'category'  => __( 'Promotion', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#dc2626',
				'icon'      => '🎟️',
				'desc'      => __( 'Inline deal box with a coupon code visitors copy with one click, plus a button to the offer.', 'hafenstudios-ads' ),
				'placement' => 'after_paragraph',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Save 20% today', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'Use the code at checkout before it expires.', 'hafenstudios-ads' ) ),
					array( 'key' => 'code', 'label' => __( 'Coupon code', 'hafenstudios-ads' ), 'type' => 'text', 'default' => 'SAVE20', 'required' => true, 'ai' => false, 'help' => __( 'Visitors copy this code with one click.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'To the deal', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#dc2626', 'erweitert' => true ),
				),
				'blueprint' => self::bp_coupon(),
			),
			array(
				'id'        => 'newsletter',
				'name'      => __( 'Newsletter opt-in', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '✉️',
				'desc'      => __( 'Inline signup box. Connect the form to your newsletter provider later.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter(),
			),
			array(
				'id'        => 'ebook',
				'name'      => __( 'E-book / lead magnet', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#2563eb',
				'icon'      => '📘',
				'desc'      => __( 'Offer a free e-book in exchange for an e-mail address. Can be placed inline in posts.', 'hafenstudios-ads' ),
				'placement' => 'after_paragraph',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Free e-book: your title', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'Explained on 24 pages. Enter your e-mail and download right away.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Download', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#2563eb', 'erweitert' => true ),
				),
				'blueprint' => self::bp_ebook(),
			),
			array(
				'id'        => 'bar',
				'name'      => __( 'Notification bar', 'hafenstudios-ads' ),
				'category'  => __( 'Bar', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#0e9384',
				'icon'      => '📢',
				'desc'      => __( 'Fixed notice bar at the top with button and close action. Just enter text, link and button.', 'hafenstudios-ads' ),
				'placement' => 'overlay',
				'fields'    => array(
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( '🚀 New: our guide is here, 30 pages free.', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Read now', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#0e9384', 'erweitert' => true ),
				),
				'blueprint' => self::bp_bar(),
			),
			array(
				'id'        => 'sticky-bar',
				'name'      => __( 'Sticky bottom bar', 'hafenstudios-ads' ),
				'category'  => __( 'Bar', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#0e9384',
				'icon'      => '📌',
				'desc'      => __( 'Fixed bar at the bottom edge (anchor ad) with a button and a close action.', 'hafenstudios-ads' ),
				'placement' => 'overlay',
				'fields'    => array(
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( '🎁 This week only: our offer for you.', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'View', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#0e9384', 'erweitert' => true ),
				),
				'blueprint' => self::bp_sticky_bar(),
			),
			array(
				'id'        => 'countdown',
				'name'      => __( 'Countdown banner', 'hafenstudios-ads' ),
				'category'  => __( 'Banner', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#dc2626',
				'icon'      => '⏳',
				'desc'      => __( 'Urgency banner with a running countdown. Once it expires, the banner hides itself.', 'hafenstudios-ads' ),
				'placement' => 'before_content',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Only for a short time!', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'Grab the offer before the countdown runs out.', 'hafenstudios-ads' ) ),
					array( 'key' => 'deadline', 'label' => __( 'Target date', 'hafenstudios-ads' ), 'type' => 'text', 'default' => '', 'ai' => false, 'placeholder' => '2026-12-31 18:00', 'help' => __( 'Format YYYY-MM-DD HH:MM. Empty = use the campaign end from scheduling. After expiry the banner disappears.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'To the offer →', 'hafenstudios-ads' ) ),
					array( 'key' => 'url', 'label' => __( 'Link (target URL)', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '#', 'required' => true ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#dc2626', 'erweitert' => true ),
				),
				'blueprint' => self::bp_countdown(),
			),
			array(
				'id'        => 'social-follow',
				'name'      => __( 'Social follow bar', 'hafenstudios-ads' ),
				'category'  => __( 'Social', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '🤝',
				'desc'      => __( 'Up to four network buttons as pills in your accent color. Empty fields are hidden.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'fields'    => array(
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Follow us:', 'hafenstudios-ads' ) ),
					array( 'key' => 'label1', 'label' => __( 'Network 1', 'hafenstudios-ads' ), 'type' => 'text', 'default' => 'Instagram', 'ai' => false ),
					array( 'key' => 'url1', 'label' => __( 'URL 1', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '', 'required' => true ),
					array( 'key' => 'label2', 'label' => __( 'Network 2', 'hafenstudios-ads' ), 'type' => 'text', 'default' => 'YouTube', 'ai' => false ),
					array( 'key' => 'url2', 'label' => __( 'URL 2', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '' ),
					array( 'key' => 'label3', 'label' => __( 'Network 3', 'hafenstudios-ads' ), 'type' => 'text', 'default' => 'Facebook', 'ai' => false ),
					array( 'key' => 'url3', 'label' => __( 'URL 3', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '' ),
					array( 'key' => 'label4', 'label' => __( 'Network 4', 'hafenstudios-ads' ), 'type' => 'text', 'default' => 'X', 'ai' => false ),
					array( 'key' => 'url4', 'label' => __( 'URL 4', 'hafenstudios-ads' ), 'type' => 'url', 'default' => '' ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_social_follow(),
			),
			array(
				'id'        => 'popup-newsletter',
				'name'      => __( 'Popup: newsletter', 'hafenstudios-ads' ),
				'category'  => __( 'Popup', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '🪟',
				'desc'      => __( 'Modal newsletter popup with a time delay. The one free popup.', 'hafenstudios-ads' ),
				'placement' => 'overlay',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'Get the best tips straight to your inbox.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'delay', 'label' => __( 'Delay (seconds)', 'hafenstudios-ads' ), 'type' => 'zahl', 'default' => '8', 'erweitert' => true, 'help' => __( 'Seconds until the popup appears.', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_popup_newsletter(),
			),
			array(
				'id'        => 'exit-newsletter',
				'name'      => __( 'Exit intent: newsletter', 'hafenstudios-ads' ),
				'category'  => __( 'Exit intent', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#0e9384',
				'icon'      => '👋',
				'desc'      => __( 'Appears when the visitor is about to leave the page. The one free exit intent.', 'hafenstudios-ads' ),
				'placement' => 'overlay',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Wait, before you go!', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'Grab the free tips before you leave.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Yes, I want the tips', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#0e9384', 'erweitert' => true ),
				),
				'blueprint' => self::bp_exit_newsletter(),
			),
			array(
				'id'        => 'newsletter-sendfox',
				'name'      => __( 'Newsletter (SendFox)', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#14a08c',
				'icon'      => '📮',
				'desc'      => __( 'Newsletter signup with a real SendFox integration. SendFox handles the double opt-in.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'mapper'    => 'provider',
				'provider'  => 'sendfox',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'list', 'label' => __( 'SendFox list', 'hafenstudios-ads' ), 'type' => 'auswahl', 'options' => array(), 'ai' => false, 'help' => __( 'The list new signups are added to.', 'hafenstudios-ads' ) ),
					array( 'key' => 'success', 'label' => __( 'Success message', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Almost done! Please confirm the signup in your inbox.', 'hafenstudios-ads' ), 'erweitert' => true, 'ai' => false ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#14a08c', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter_provider(),
			),
			array(
				'id'        => 'newsletter-mailerlite',
				'name'      => __( 'Newsletter (MailerLite)', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#09c269',
				'icon'      => '📮',
				'desc'      => __( 'Newsletter signup with a real MailerLite integration. MailerLite handles the double opt-in.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'mapper'    => 'provider',
				'provider'  => 'mailerlite',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'list', 'label' => __( 'MailerLite list', 'hafenstudios-ads' ), 'type' => 'auswahl', 'options' => array(), 'ai' => false, 'help' => __( 'The list new signups are added to.', 'hafenstudios-ads' ) ),
					array( 'key' => 'success', 'label' => __( 'Success message', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Almost done! Please confirm the signup in your inbox.', 'hafenstudios-ads' ), 'erweitert' => true, 'ai' => false ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#09c269', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter_provider(),
			),
			array(
				'id'        => 'newsletter-brevo',
				'name'      => __( 'Newsletter (Brevo)', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#0b996e',
				'icon'      => '📮',
				'desc'      => __( 'Newsletter signup with a real Brevo integration. With a double opt-in template configured in the settings, Brevo sends the confirmation mail.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'mapper'    => 'provider',
				'provider'  => 'brevo',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'list', 'label' => __( 'Brevo list', 'hafenstudios-ads' ), 'type' => 'auswahl', 'options' => array(), 'ai' => false, 'help' => __( 'The list new signups are added to.', 'hafenstudios-ads' ) ),
					// No baked-in success default here: empty means the server
					// answers, and the server knows whether Brevo will send a
					// confirmation mail (DOI flow) or not (direct entry).
					array( 'key' => 'success', 'label' => __( 'Success message', 'hafenstudios-ads' ), 'type' => 'text', 'default' => '', 'erweitert' => true, 'ai' => false, 'help' => __( 'Leave empty and Adjet answers honestly based on your Brevo double opt-in settings.', 'hafenstudios-ads' ) ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#0b996e', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter_provider(),
			),
			array(
				'id'        => 'newsletter-mailchimp',
				'name'      => __( 'Newsletter (Mailchimp)', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#007c89',
				'icon'      => '📮',
				'desc'      => __( 'Newsletter signup with a real Mailchimp integration. Mailchimp handles the double opt-in.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'mapper'    => 'provider',
				'provider'  => 'mailchimp',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'list', 'label' => __( 'Mailchimp list', 'hafenstudios-ads' ), 'type' => 'auswahl', 'options' => array(), 'ai' => false, 'help' => __( 'The list new signups are added to.', 'hafenstudios-ads' ) ),
					array( 'key' => 'success', 'label' => __( 'Success message', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Almost done! Please confirm the signup in your inbox.', 'hafenstudios-ads' ), 'erweitert' => true, 'ai' => false ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#007c89', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter_provider(),
			),
			array(
				'id'        => 'newsletter-kit',
				'name'      => __( 'Newsletter (Kit)', 'hafenstudios-ads' ),
				'category'  => __( 'Lead', 'hafenstudios-ads' ),
				'tier'      => 'free',
				'accent'    => '#fb6970',
				'icon'      => '📮',
				'desc'      => __( 'Newsletter signup with a real Kit (ConvertKit) integration. Kit handles the double opt-in.', 'hafenstudios-ads' ),
				'placement' => 'after_content',
				'mapper'    => 'provider',
				'provider'  => 'kit',
				'fields'    => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Never miss a thing', 'hafenstudios-ads' ), 'required' => true ),
					array( 'key' => 'text', 'label' => __( 'Text', 'hafenstudios-ads' ), 'type' => 'textarea', 'default' => __( 'The best tips straight to your inbox. No spam, unsubscribe anytime.', 'hafenstudios-ads' ) ),
					array( 'key' => 'button', 'label' => __( 'Button text', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Sign up', 'hafenstudios-ads' ) ),
					array( 'key' => 'list', 'label' => __( 'Kit form', 'hafenstudios-ads' ), 'type' => 'auswahl', 'options' => array(), 'ai' => false, 'help' => __( 'The form new signups are added to.', 'hafenstudios-ads' ) ),
					array( 'key' => 'success', 'label' => __( 'Success message', 'hafenstudios-ads' ), 'type' => 'text', 'default' => __( 'Almost done! Please confirm the signup in your inbox.', 'hafenstudios-ads' ), 'erweitert' => true, 'ai' => false ),
					array( 'key' => 'accent', 'label' => __( 'Color', 'hafenstudios-ads' ), 'type' => 'farbe', 'default' => '#fb6970', 'erweitert' => true ),
				),
				'blueprint' => self::bp_newsletter_provider(),
			),
			// --- Pro (sichtbar, aber gesperrt: nur Teaser, Code liefert das Add-on) ---
			array(
				'id'       => 'welcome-mat',
				'name'     => __( 'Welcome mat', 'hafenstudios-ads' ),
				'category' => __( 'Fullscreen', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#2563eb',
				'icon'     => '🎯',
				'desc'     => __( 'Full-page welcome with a large opt-in. Maximum attention.', 'hafenstudios-ads' ),
			),
			array(
				// B2 (2.0.0): Die ID heißt jetzt wie in der Pro-Implementierung
				// discount-popup, vorher popup-discount – sonst greift der Teaser
				// nach dem Upgrade nicht in der Pro-Vorlage.
				'id'       => 'discount-popup',
				'name'     => __( 'Popup: discount', 'hafenstudios-ads' ),
				'category' => __( 'Popup', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#dc2626',
				'icon'     => '🎁',
				'desc'     => __( 'Discount popup with a coupon code, triggered by scroll depth or time.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'slide-in',
				'name'     => __( 'Slide-in box', 'hafenstudios-ads' ),
				'category' => __( 'Overlay', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#7c3aed',
				'icon'     => '📥',
				'desc'     => __( 'Subtle box in the bottom right corner, appearing at 50% scroll depth by default. Trigger freely adjustable via the trigger engine.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'native-recommend',
				'name'     => __( 'Recommendation card', 'hafenstudios-ads' ),
				'category' => __( 'Native', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#2563eb',
				'icon'     => '🗞️',
				'desc'     => __( '"You might also like" card in post style: kicker, title and image link to your target.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'product-box',
				'name'     => __( 'Product / affiliate box', 'hafenstudios-ads' ),
				'category' => __( 'Native', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#ea580c',
				'icon'     => '🛒',
				'desc'     => __( 'Product box with image, price note, CTA and mandatory ad labelling – built for affiliate links.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'gam-tag',
				'name'     => __( 'Google Ad Manager', 'hafenstudios-ads' ),
				'category' => __( 'Ad server', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#4285f4',
				'icon'     => '🗂️',
				'desc'     => __( 'GAM ad slot: enter network code, ad unit path and size, the plugin loads gpt.js once per page and defines the slot.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'video',
				'name'     => __( 'Video ad', 'hafenstudios-ads' ),
				'category' => __( 'Video', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#dc2626',
				'icon'     => '🎬',
				'desc'     => __( 'Video as an ad: YouTube and Vimeo links embed lazily, any other URL plays as a video file – optionally with a click-through link.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'comparison-box',
				'name'     => __( 'Comparison box', 'hafenstudios-ads' ),
				'category' => __( 'Affiliate', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#0e9384',
				'icon'     => '⚖️',
				'desc'     => __( 'Two or three products side by side with image, short note and button – the classic for affiliate comparisons.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'ad-slider',
				'name'     => __( 'Ad slider', 'hafenstudios-ads' ),
				'category' => __( 'Promotion', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#7c3aed',
				'icon'     => '🎠',
				'desc'     => __( 'Several banners rotate in one slot and switch automatically – more campaigns in the same space.', 'hafenstudios-ads' ),
			),
			array(
				'id'       => 'locker',
				'name'     => __( 'Content locker (light)', 'hafenstudios-ads' ),
				'category' => __( 'Leads', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#2563eb',
				'icon'     => '🔒',
				'desc'     => __( 'Blurs the rest of the post until the visitor signs up. Soft lock: the content stays in the source – a comfort hurdle, not a vault.', 'hafenstudios-ads' ),
			),
			array(
				// T4 (2.1.0): reiner Pro-Teaser wie die übrigen – kein Blueprint,
				// kein Code, keine Felder; die Implementierung liefert das Pro-Add-on.
				'id'       => 'review-box',
				'name'     => __( 'Review box', 'hafenstudios-ads' ),
				'category' => __( 'Affiliate', 'hafenstudios-ads' ),
				'tier'     => 'pro',
				'accent'   => '#f59e0b',
				'icon'     => '⭐',
				'desc'     => __( 'Review box with star rating, pros and cons list and CTA - the staple format for affiliate reviews.', 'hafenstudios-ads' ),
			),
			// spin-to-win und paywall wurden 2.0.0 entfernt: reine Teaser ohne
			// Implementierung, die auch Pro-Kunden nie bekommen haben (B1,
			// Ehrlichkeits-Offensive). Kommen erst zurück, wenn es sie gibt.
		);
	}

	/* ---------------------------------------------------------------------
	 * Blueprints (self-contained, Inline-Styles, mit {{platzhaltern}})
	 * ------------------------------------------------------------------- */

	private static function bp_banner() {
		return <<<'HTML'
<a class="ajt-banner" href="{{url}}" style="display:block;max-width:600px;margin:18px auto;padding:18px 22px;background:#fff;border:1px solid #e6e8eb;border-left:5px solid {{accent}};border-radius:14px;text-decoration:none;color:#15171c;box-shadow:0 10px 30px -20px rgba(20,23,28,.4);font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <strong style="display:block;font-size:1.1rem;margin-bottom:4px">{{headline}}</strong>
  <span style="color:#4a4f59;font-size:.95rem">{{text}}</span>
  <span style="display:inline-block;margin-top:12px;background:{{accent}};color:#fff;font-weight:700;padding:9px 18px;border-radius:999px;font-size:.9rem">{{button}}</span>
</a>
HTML;
	}

	private static function bp_image_banner() {
		return <<<'HTML'
<a class="ajt-imgban" href="{{url}}" style="display:block;max-width:100%;margin:18px auto;text-align:center">
  <img src="{{image}}" alt="{{alt}}" style="max-width:100%;height:auto;border-radius:{{radius}}px;display:inline-block">
</a>
HTML;
	}

	private static function bp_sticky_bar() {
		return <<<'HTML'
<div class="ajt-sbar" style="position:fixed;left:0;right:0;bottom:0;z-index:9998;background:{{accent}};color:#fff;padding:11px 44px 11px 16px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif;font-size:14px;box-shadow:0 -2px 10px rgba(0,0,0,.15)">
  {{text}}
  <a href="{{url}}" style="display:inline-block;margin-left:10px;background:#fff;color:{{accent}};font-weight:800;text-decoration:none;padding:5px 14px;border-radius:999px;font-size:13px">{{button}}</a>
  <button type="button" data-adjet-close aria-label="Close" style="position:absolute;right:12px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#fff;font-size:20px;cursor:pointer">×</button>
</div>
HTML;
	}

	private static function bp_sponsored_note() {
		// Leerer Link (kein url/link_label): ein <a> ohne Text rendert unsichtbar,
		// deshalb braucht der Blueprint keine Bedingungslogik.
		return <<<'HTML'
<div class="ajt-sponsored" style="max-width:600px;margin:14px auto;padding:10px 14px;background:#fff;border:1px solid #e6e8eb;border-left:4px solid {{accent}};border-radius:10px;font-family:system-ui,'Segoe UI',Arial,sans-serif;font-size:.85rem;color:#4a4f59">
  <strong style="text-transform:uppercase;letter-spacing:.05em;font-size:.72rem;color:{{accent}};margin-right:8px">{{badge}}</strong>
  {{text}} <a href="{{url}}" style="color:{{accent}}">{{link_label}}</a>
</div>
HTML;
	}

	private static function bp_textlink() {
		// Bewusst font-family/color:inherit statt eigener Karte: die Anzeige soll
		// wie ein Absatz des umgebenden Contents aussehen. rel="sponsored" ist
		// die von Google verlangte Kennzeichnung verkaufter Links.
		return <<<'HTML'
<div class="ajt-textlink" style="max-width:600px;margin:18px auto;font-family:inherit">
  <span style="display:block;text-transform:uppercase;letter-spacing:.05em;font-size:.72rem;color:#8a919c;margin-bottom:2px">{{badge}}</span>
  <p style="margin:0;font-size:inherit;line-height:inherit;color:inherit">{{text}} <a href="{{url}}" rel="sponsored" style="color:{{accent}};font-weight:600">{{link_label}}</a></p>
</div>
HTML;
	}

	private static function bp_coupon() {
		// data-adjet-copy: frontend.js kopiert den Code beim Klick in die
		// Zwischenablage und zeigt kurz ein Häkchen (T3).
		return <<<'HTML'
<div class="ajt-coupon" style="max-width:600px;margin:18px auto;padding:18px 20px;background:#fff;border:2px dashed {{accent}};border-radius:14px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="font-size:1.15rem;font-weight:800;color:#15171c">{{headline}}</div>
  <p style="color:#4a4f59;margin:6px 0 12px">{{text}}</p>
  <button type="button" data-adjet-copy="{{code}}" style="border:1px dashed {{accent}};background:#fff;color:{{accent}};font-weight:800;letter-spacing:2px;font-family:ui-monospace,Consolas,monospace;font-size:1rem;padding:10px 18px;border-radius:10px;cursor:pointer;vertical-align:middle">{{code}}</button>
  <a href="{{url}}" style="display:inline-block;margin:4px 0 0 8px;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:11px 20px;border-radius:999px;font-size:.9rem;vertical-align:middle">{{button}}</a>
</div>
HTML;
	}

	private static function bp_countdown() {
		return <<<'HTML'
<div class="ajt-count" data-adjet-countdown="{{deadline}}" style="max-width:600px;margin:18px auto;padding:16px 20px;background:#fff;border:1px solid #e6e8eb;border-left:5px solid {{accent}};border-radius:14px;display:flex;gap:14px;align-items:center;flex-wrap:wrap;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="flex:1;min-width:200px">
    <strong style="display:block;font-size:1.05rem;color:#15171c">{{headline}}</strong>
    <span style="color:#4a4f59;font-size:.92rem">{{text}}</span>
  </div>
  <span class="ajt-cd-timer" style="flex:none;font-size:1.35rem;font-weight:800;letter-spacing:1px;color:{{accent}};font-variant-numeric:tabular-nums">–:–:–</span>
  <a href="{{url}}" style="flex:none;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:10px 20px;border-radius:999px;font-size:.9rem">{{button}}</a>
</div>
HTML;
	}

	private static function bp_social_follow() {
		return <<<'HTML'
<div class="ajt-social" style="max-width:600px;margin:18px auto;padding:16px 20px;background:#fff;border:1px solid #e6e8eb;border-radius:14px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <span style="display:block;color:#4a4f59;font-size:.95rem;margin-bottom:10px">{{text}}</span>
  <a href="{{url1}}" style="display:inline-block;margin:3px;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:8px 18px;border-radius:999px;font-size:.9rem">{{label1}}</a>
  <a href="{{url2}}" style="display:inline-block;margin:3px;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:8px 18px;border-radius:999px;font-size:.9rem">{{label2}}</a>
  <a href="{{url3}}" style="display:inline-block;margin:3px;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:8px 18px;border-radius:999px;font-size:.9rem">{{label3}}</a>
  <a href="{{url4}}" style="display:inline-block;margin:3px;background:{{accent}};color:#fff;font-weight:700;text-decoration:none;padding:8px 18px;border-radius:999px;font-size:.9rem">{{label4}}</a>
</div>
HTML;
	}

	private static function bp_newsletter() {
		return <<<'HTML'
<div class="ajt-news" style="max-width:600px;margin:18px auto;padding:22px;background:#fff;border:1px solid #e6e8eb;border-radius:14px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="font-size:1.3rem;font-weight:800;color:#15171c;margin-bottom:6px">{{headline}}</div>
  <p style="color:#4a4f59;margin:0 0 14px">{{text}}</p>
  <form data-adjet-noop style="display:flex;gap:8px;max-width:420px;margin:0 auto;flex-wrap:wrap">
    <input type="email" placeholder="deine@email.de" required style="flex:1;min-width:180px;padding:12px 14px;border:1px solid #d7dbe0;border-radius:10px;font-size:1rem">
    <button style="border:0;background:{{accent}};color:#fff;font-weight:700;padding:12px 20px;border-radius:10px;cursor:pointer">{{button}}</button>
  </form>
</div>
HTML;
	}

	private static function bp_ebook() {
		return <<<'HTML'
<div class="ajt-ebook" style="max-width:600px;margin:18px auto;padding:20px 22px;background:#fff;border:1px solid #e6e8eb;border-radius:14px;display:flex;gap:18px;align-items:center;flex-wrap:wrap;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="flex:none;width:56px;height:56px;border-radius:12px;background:{{accent}};color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.7rem">📘</div>
  <div style="flex:1;min-width:220px">
    <div style="font-size:1.15rem;font-weight:800;color:#15171c">{{headline}}</div>
    <p style="color:#4a4f59;margin:4px 0 10px">{{text}}</p>
    <form data-adjet-noop style="display:flex;gap:8px;flex-wrap:wrap">
      <input type="email" placeholder="deine@email.de" required style="flex:1;min-width:170px;padding:11px 13px;border:1px solid #d7dbe0;border-radius:10px">
      <button style="border:0;background:{{accent}};color:#fff;font-weight:700;padding:11px 18px;border-radius:10px;cursor:pointer">{{button}}</button>
    </form>
  </div>
</div>
HTML;
	}

	private static function bp_bar() {
		return <<<'HTML'
<div class="ajt-bar" style="position:fixed;left:0;right:0;top:0;z-index:9998;background:{{accent}};color:#fff;padding:11px 44px 11px 16px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif;font-size:14px;box-shadow:0 2px 10px rgba(0,0,0,.15)">
  {{text}}
  <a href="{{url}}" style="display:inline-block;margin-left:10px;background:#fff;color:{{accent}};font-weight:800;text-decoration:none;padding:5px 14px;border-radius:999px;font-size:13px">{{button}}</a>
  <button type="button" data-adjet-close aria-label="Schließen" style="position:absolute;right:12px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#fff;font-size:20px;cursor:pointer">×</button>
</div>
HTML;
	}

	private static function bp_popup_newsletter() {
		return <<<'HTML'
<div id="ajt-pop1" data-adjet-popup data-adjet-delay="{{delay}}" style="position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;justify-content:center;z-index:9999;padding:20px;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="position:relative;width:100%;max-width:420px;background:#fff;border-radius:16px;padding:30px 26px 26px;box-shadow:0 30px 60px -20px rgba(0,0,0,.5)">
    <button type="button" data-adjet-close aria-label="Schließen" style="position:absolute;top:10px;right:12px;border:0;background:rgba(0,0,0,.06);width:32px;height:32px;border-radius:50%;font-size:20px;cursor:pointer">×</button>
    <div style="font-size:1.4rem;font-weight:800;margin-bottom:6px">{{headline}}</div>
    <p style="color:#4a4f59;margin:0 0 16px">{{text}}</p>
    <form data-adjet-noop>
      <input type="email" placeholder="deine@email.de" required style="width:100%;padding:12px 14px;border:1px solid #d7dbe0;border-radius:10px;margin-bottom:10px;font-size:1rem">
      <button style="width:100%;border:0;background:{{accent}};color:#fff;font-weight:700;padding:13px;border-radius:10px;cursor:pointer">{{button}}</button>
    </form>
  </div>
</div>
HTML;
	}

	private static function bp_exit_newsletter() {
		return <<<'HTML'
<div id="ajt-exit1" data-adjet-exit style="position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;justify-content:center;z-index:9999;padding:20px;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="position:relative;width:100%;max-width:420px;background:#fff;border-radius:16px;padding:30px 26px 26px;box-shadow:0 30px 60px -20px rgba(0,0,0,.5)">
    <button type="button" data-adjet-close aria-label="Schließen" style="position:absolute;top:10px;right:12px;border:0;background:rgba(0,0,0,.06);width:32px;height:32px;border-radius:50%;font-size:20px;cursor:pointer">×</button>
    <div style="font-size:1.4rem;font-weight:800;margin-bottom:6px">{{headline}}</div>
    <p style="color:#4a4f59;margin:0 0 16px">{{text}}</p>
    <form data-adjet-noop>
      <input type="email" placeholder="deine@email.de" required style="width:100%;padding:12px 14px;border:1px solid #d7dbe0;border-radius:10px;margin-bottom:10px;font-size:1rem">
      <button style="width:100%;border:0;background:{{accent}};color:#fff;font-weight:700;padding:13px;border-radius:10px;cursor:pointer">{{button}}</button>
    </form>
  </div>
</div>
HTML;
	}

	private static function bp_newsletter_provider() {
		return <<<'HTML'
<div class="ajt-nlf" style="max-width:600px;margin:18px auto;padding:22px;background:#fff;border:1px solid #e6e8eb;border-radius:14px;text-align:center;font-family:system-ui,'Segoe UI',Arial,sans-serif">
  <div style="font-size:1.3rem;font-weight:800;color:#15171c;margin-bottom:6px">{{headline}}</div>
  <p style="color:#4a4f59;margin:0 0 14px">{{text}}</p>
  <form data-adjet-optin data-adjet-success="{{success}}" style="display:flex;gap:8px;max-width:420px;margin:0 auto;flex-wrap:wrap">
    <input type="email" name="email" placeholder="deine@email.de" required style="flex:1;min-width:180px;padding:12px 14px;border:1px solid #d7dbe0;border-radius:10px;font-size:1rem">
    <input type="text" name="adjet_hp" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0" value="">
    <button type="submit" style="border:0;background:{{accent}};color:#fff;font-weight:700;padding:12px 20px;border-radius:10px;cursor:pointer">{{button}}</button>
  </form>
</div>
HTML;
	}

	private static function bp_consent() {
		return <<<'HTML'
<div id="ajt-consent" role="dialog" aria-label="Cookie-Hinweis" data-adjet-consent-banner style="position:fixed;left:0;right:0;bottom:0;z-index:9997;background:#fff;border-top:3px solid {{accent}};box-shadow:0 -6px 24px rgba(0,0,0,.12);padding:14px 18px;font-family:system-ui,'Segoe UI',Arial,sans-serif;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:center">
  {{cookie_image}}<div style="flex:1;min-width:240px;max-width:760px;font-size:14px;color:#33383f;line-height:1.5">{{text}} <a href="{{privacy_url}}" style="color:{{accent}};text-decoration:underline">{{privacy_label}}</a></div>
  <div style="display:flex;gap:8px;flex:none">
    <button type="button" data-ajt-consent="deny" style="border:1px solid #d0d5db;background:#fff;color:#33383f;font-weight:600;padding:10px 16px;border-radius:8px;cursor:pointer">{{decline}}</button>
    <button type="button" data-ajt-consent="allow" style="border:0;background:{{accent}};color:#fff;font-weight:700;padding:10px 18px;border-radius:8px;cursor:pointer">{{accept}}</button>
  </div>
</div>
HTML;
	}
}
