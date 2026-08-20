<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fügt Ad-Blöcke automatisch in den Beitragsinhalt ein.
 */
class Adjet_Inserter {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_Inserter|null
	 */
	private static $instance = null;

	/**
	 * Zähler pro Block für max_per_post (Block-ID => Anzahl).
	 *
	 * @var array
	 */
	private $counts = array();

	/**
	 * In-Feed: wie viele Listen-Beiträge diese Seite bisher durchlaufen hat.
	 *
	 * @var int
	 */
	private $infeed_count = 0;

	/**
	 * In-Feed: bereits gezählte Beitrags-IDs. Manche Themes schicken denselben
	 * Beitrag durch the_excerpt UND the_content – gezählt wird nur einmal.
	 *
	 * @var array
	 */
	private $infeed_seen = array();

	/**
	 * Ob mindestens ein Block Tracking oder Lazy-Load braucht.
	 *
	 * @var bool
	 */
	private $needs_script = false;


	/**
	 * Publisher-ID des ersten auf DIESER Seite gerenderten AdSense-Blocks
	 * (leer = kein AdSense-Bedarf, Loader wird nicht geladen).
	 *
	 * @var string
	 */
	private $adsense_client = '';

	/**
	 * Ob mindestens ein AdSense-Block OHNE Consent-Pflicht gerendert wurde –
	 * dann darf der Loader direkt enqueued werden. Sind alle AdSense-Blöcke
	 * consent-pflichtig, injiziert frontend.js den Loader erst nach Einwilligung.
	 *
	 * @var bool
	 */
	private $adsense_direct = false;

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_Inserter
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Konstruktor: Hooks registrieren.
	 */
	private function __construct() {
		add_filter( 'the_content', array( $this, 'inject' ), 20 );
		// In-Feed (between_posts): Listen-Themes geben mal the_excerpt, mal
		// the_content aus – beide Wege zählen, inject_infeed dedupliziert pro
		// Beitrag. the_content bewusst NACH inject (Prio 21), damit die Anzeige
		// hinter eventuell eingefügtem Inhalt landet.
		add_filter( 'the_excerpt', array( $this, 'inject_infeed' ), 20 );
		add_filter( 'the_content', array( $this, 'inject_infeed' ), 21 );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_script' ) );
		// Consent Mode v2: the default has to sit in the head BEFORE any
		// gtag.js, so this runs as early as wp_head allows.
		add_action( 'wp_head', array( $this, 'print_consent_default' ), 1 );
		// Overlays/Popups seitenweit vor der Footer-Script-Ausgabe rendern (prio 4 < maybe_print_script 5).
		add_action( 'wp_footer', array( $this, 'render_overlays' ), 4 );
		add_action( 'wp_footer', array( $this, 'maybe_print_script' ), 5 );
	}

	/**
	 * Inhalt verarbeiten und Anzeigen einfügen.
	 *
	 * The appended ad markup follows the escaping contract documented on
	 * self::render_block(). Note that the_content is unescaped post HTML by definition;
	 * the ad code injected here is governed by the very same `unfiltered_html` capability
	 * as the surrounding post content.
	 *
	 * @see self::render_block() Output escaping contract.
	 *
	 * @param string $content Beitragsinhalt.
	 * @return string
	 */
	public function inject( $content ) {
		if ( is_admin() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_type = get_post_type();
		$post_id   = get_the_ID();
		$word_count = $this->word_count( $content );

		$blocks = Adjet_Data::get_blocks();

		$before = '';
		$after  = '';

		// Erst filtern, dann ausspielen: Blöcke derselben Rotationsgruppe UND
		// Platzierungsart landen zusammen in EINEM Gruppen-Container (siehe
		// render_group_container) – der erste Block der Gruppe gewinnt die
		// Position, weitere Mitglieder werden übersprungen statt daneben
		// gerendert. Mitglieder mit ANDERER Platzierung bleiben unabhängig:
		// Rotation gilt je Gruppe und Platzierungsart.
		$eligible = array();
		foreach ( $blocks as $block ) {
			if ( $this->should_display( $block, $post_type, $post_id, $word_count ) ) {
				$eligible[] = $block;
			}
		}

		$done_groups = array();
		foreach ( $eligible as $block ) {
			$members = null;
			$group   = isset( $block['group'] ) ? $block['group'] : '';
			if ( '' !== $group ) {
				$gkey = $group . '|' . $block['placement'];
				if ( isset( $done_groups[ $gkey ] ) ) {
					continue;
				}
				$done_groups[ $gkey ] = true;
				$members              = self::group_siblings( $eligible, $group, $block['placement'] );
			}

			switch ( $block['placement'] ) {
				case 'before_content':
					$html = $this->render_slot( $block, $members );
					if ( '' !== $html ) {
						$before .= $html;
					}
					break;
				case 'after_content':
					$html = $this->render_slot( $block, $members );
					if ( '' !== $html ) {
						$after .= $html;
					}
					break;
				case 'after_paragraph':
					$content = $this->insert_after_paragraph( $content, $block, $members );
					break;
				case 'after_image':
					$content = $this->insert_after_image( $content, $block, $members );
					break;
			}
		}

		return $before . $content . $after;
	}

	/**
	 * In-Feed: Anzeige in Blog-, Archiv- und Suchlisten nach jedem N-ten
	 * Beitrag anhängen. Hängt an the_excerpt UND the_content, weil Themes
	 * ihre Listen mal über das eine, mal über das andere rendern.
	 *
	 * ponytail: Themes, deren Listen weder the_excerpt noch the_content
	 * durchlaufen (komplett eigene Loops), erreicht das nicht – bekannte Decke.
	 *
	 * @param string $content Beitragsauszug bzw. -inhalt in der Liste.
	 * @return string
	 */
	public function inject_infeed( $content ) {
		if ( is_admin() || is_feed() || ! in_the_loop() || ! is_main_query() || is_singular() ) {
			return $content;
		}
		// wp_trim_excerpt() jagt den Inhalt intern durch the_content, BEVOR
		// the_excerpt feuert: dort angehängtes Ad-HTML würde beim Kürzen
		// zerstört und der Zähler liefe doppelt. Diesen inneren Lauf auslassen.
		if ( function_exists( 'doing_filter' ) && doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}

		$post_id = get_the_ID();
		if ( isset( $this->infeed_seen[ $post_id ] ) ) {
			return $content; // Theme ruft Excerpt UND Content auf: nur einmal zählen.
		}
		$this->infeed_seen[ $post_id ] = true;
		$this->infeed_count++;

		$post_type = get_post_type();
		$eligible  = array();
		foreach ( Adjet_Data::get_blocks() as $block ) {
			if ( 'between_posts' !== $block['placement'] ) {
				continue;
			}
			// min_words misst den vollen Beitragstext – ein gekürzter Excerpt
			// wäre der falsche Maßstab, deshalb gilt die Regel im Feed nicht.
			if ( ! $this->should_display( $block, $post_type, $post_id, PHP_INT_MAX ) ) {
				continue;
			}
			$eligible[] = $block;
		}

		// Gruppen-Dedupe wie in inject(): der erste Block einer Gruppe gewinnt
		// die Position, sein infeed_every zählt für den ganzen Container.
		$done_groups = array();
		foreach ( $eligible as $block ) {
			$members = null;
			$group   = isset( $block['group'] ) ? $block['group'] : '';
			if ( '' !== $group ) {
				if ( isset( $done_groups[ $group ] ) ) {
					continue;
				}
				$done_groups[ $group ] = true;
				$members               = self::group_siblings( $eligible, $group, 'between_posts' );
			}
			if ( self::infeed_hit( $this->infeed_count, $block['infeed_every'] ) ) {
				$content .= $this->render_slot( $block, $members );
			}
		}
		return $content;
	}

	/**
	 * In-Feed-Zähllogik als reine Funktion: trifft der N-te Beitrag?
	 *
	 * @param int $count Laufender Beitragszähler (1-basiert).
	 * @param int $every Nach jedem wievielten Beitrag (>= 1).
	 * @return bool
	 */
	public static function infeed_hit( $count, $every ) {
		$every = max( 1, (int) $every );
		return 0 === (int) $count % $every;
	}

	/**
	 * Sichtbares Wortzahl-Maß des Inhalts.
	 *
	 * @param string $content Inhalt.
	 * @return int
	 */
	private function word_count( $content ) {
		$text = wp_strip_all_tags( $content );
		// Kein str_word_count(): das zählt byteweise und macht aus „schön"
		// zwei Wörter. Whitespace-Split mit /u zählt UTF-8-Texte korrekt.
		return count( preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/**
	 * Prüfen, ob ein Block grundsätzlich auf dieser Seite angezeigt werden darf.
	 *
	 * @param array  $block      Ad-Block.
	 * @param string $post_type  Post-Typ.
	 * @param int    $post_id    Beitrags-ID.
	 * @param int    $word_count Wortzahl.
	 * @return bool
	 */
	private function should_display( $block, $post_type, $post_id, $word_count ) {
		if ( empty( $block['enabled'] ) ) {
			return false;
		}
		// Manuelle Blöcke und Overlays werden nicht in den Inhalt eingefügt
		// (Overlays laufen seitenweit über render_overlays im Footer).
		if ( 'manual' === $block['placement'] || 'overlay' === $block['placement'] ) {
			return false;
		}
		if ( ! in_array( $post_type, (array) $block['post_types'], true ) ) {
			return false;
		}
		if ( 'between_posts' === $block['placement'] ) {
			// In-Feed umgeht das Einzelseiten-Gate: es zielt auf Blog-Start,
			// Archive und Suche – auf Einzelseiten gibt es keinen Feed.
			if ( ! ( is_home() || is_archive() || is_search() ) ) {
				return false;
			}
		} elseif ( ! is_singular( $block['post_types'] ) ) {
			return false;
		}
		if ( ! empty( $block['logged_out_only'] ) && is_user_logged_in() ) {
			return false;
		}

		// AMP-Seiten ausschließen.
		if ( ! empty( $block['amp_disable'] ) && $this->is_amp() ) {
			return false;
		}

		// Serverseitige Geräteerkennung: spart Requests, da ausgeblendete Anzeigen gar nicht geladen werden.
		if ( ! $this->device_matches( $block ) ) {
			return false;
		}

		// Mindest-Wortzahl.
		if ( ! empty( $block['min_words'] ) && $word_count < (int) $block['min_words'] ) {
			return false;
		}

		// Ausgeschlossene Beiträge.
		if ( ! empty( $block['exclude_ids'] ) && in_array( (int) $post_id, array_map( 'intval', $block['exclude_ids'] ), true ) ) {
			return false;
		}

		// Ausgeschlossene Terms (Kategorien/Tags/Custom-Taxonomien).
		if ( ! empty( $block['exclude_terms'] ) && $this->post_in_terms( $post_id, $block['exclude_terms'] ) ) {
			return false;
		}

		// NUR in bestimmten Terms zeigen – Spiegelbild zur Ausschlussliste
		// (leere Liste = keine Einschränkung).
		if ( ! empty( $block['include_terms'] ) && ! $this->post_in_terms( $post_id, $block['include_terms'] ) ) {
			return false;
		}

		// Zeitsteuerung.
		$now = current_time( 'timestamp' );
		if ( ! empty( $block['starts_at'] ) && strtotime( $block['starts_at'] ) > $now ) {
			return false;
		}
		if ( ! empty( $block['ends_at'] ) && strtotime( $block['ends_at'] ) < $now ) {
			return false;
		}

		/**
		 * Anzeige eines Blocks filtern.
		 *
		 * @param bool  $display Anzeigen?
		 * @param array $block   Ad-Block.
		 */
		return (bool) apply_filters( 'adjet_should_display', true, $block );
	}

	/**
	 * Serverseitige Geräte-Zuordnung (grobe Heuristik via wp_is_mobile).
	 *
	 * @param array $block Block.
	 * @return bool
	 */
	private function device_matches( $block ) {
		$devices = (array) $block['devices'];
		if ( count( $devices ) >= 3 ) {
			return true; // Alle Geräte erlaubt.
		}
		// Grobe Klassifizierung: WP unterscheidet serverseitig nur mobil/nicht-mobil.
		$is_mobile = wp_is_mobile();
		if ( $is_mobile ) {
			// Mobil ODER Tablet erlaubt → anzeigen (CSS verfeinert die Trennung).
			return in_array( 'mobile', $devices, true ) || in_array( 'tablet', $devices, true );
		}
		return in_array( 'desktop', $devices, true );
	}

	/**
	 * Prüft, ob der Beitrag in einem der übergebenen Terms liegt
	 * (dient Ausschlussliste UND „Nur in…"-Liste).
	 *
	 * @param int   $post_id Beitrag.
	 * @param array $term_ids Term-IDs.
	 * @return bool
	 */
	private function post_in_terms( $post_id, $term_ids ) {
		$term_ids   = array_map( 'intval', (array) $term_ids );
		$taxonomies = get_object_taxonomies( get_post_type( $post_id ) );
		if ( empty( $taxonomies ) ) {
			return false;
		}
		$assigned = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $assigned ) || empty( $assigned ) ) {
			return false;
		}
		return (bool) array_intersect( $term_ids, array_map( 'intval', $assigned ) );
	}

	/**
	 * AMP-Endpoint erkennen (Kompatibilität mit den gängigen AMP-Plugins).
	 *
	 * @return bool
	 */
	private function is_amp() {
		if ( function_exists( 'amp_is_request' ) ) {
			return amp_is_request();
		}
		if ( function_exists( 'is_amp_endpoint' ) ) {
			return is_amp_endpoint();
		}
		return false;
	}

	/**
	 * HTML eines Blocks erzeugen (inkl. Wrapper, Label, Lazy/Tracking-Daten).
	 *
	 * OUTPUT ESCAPING CONTRACT (applies to every caller: the shortcodes, the Gutenberg
	 * block render_callback and the the_content injection):
	 *
	 *  - Every value this plugin generates is escaped at the point of insertion:
	 *    esc_attr() for the wrapper classes/style/data attributes, esc_html() for the
	 *    label, esc_attr() for the AdSense client/slot/format. Template output is escaped
	 *    per field type in Adjet_Templates::render_blueprint().
	 *
	 *  - The only intentionally raw part is the publisher's own ad code. Emitting an ad
	 *    network's markup is the entire purpose of this plugin, so it cannot be escaped
	 *    without breaking every ad. It is therefore gated on INPUT instead:
	 *    Adjet_Data::sanitize_block() stores it unchanged only for users holding the
	 *    `unfiltered_html` capability and runs wp_kses_post() on it for everyone else.
	 *    This is the same model WordPress core uses for the "Custom HTML" block. Anyone
	 *    allowed to store ad code can already publish raw HTML/JS in post content, so this
	 *    grants no additional privilege and adds no new vector.
	 *
	 * @param array $block  Ad-Block.
	 * @param int   $weight Rotationsgewicht (> 0 nur innerhalb eines Gruppen-Containers,
	 *                      landet als data-adjet-weight am Wrapper).
	 * @param bool  $hidden Variante versteckt starten (alle außer der ersten im
	 *                      Gruppen-Container; frontend.js macht den Gewinner sichtbar).
	 * @return string
	 */
	public function render_block( $block, $weight = 0, $hidden = false ) {
		// max_per_post respektieren.
		$bid = (int) $block['id'];
		if ( ! empty( $block['max_per_post'] ) ) {
			$used = isset( $this->counts[ $bid ] ) ? $this->counts[ $bid ] : 0;
			if ( $used >= (int) $block['max_per_post'] ) {
				return '';
			}
		}

		$code = $this->block_code( $block );
		if ( '' === $code ) {
			return '';
		}

		$lazy    = ! empty( $block['lazy'] );
		$consent = ! empty( $block['require_consent'] );

		// Ignore lazy loading for overlays (found 2026-08-13 on a live site):
		// lazy loading puts the code inside a <template> and only injects it once
		// the WRAPPER scrolls into view. An overlay is position:fixed at the edge
		// of the window while its wrapper sits somewhere in the content flow, so
		// the overlay either never shows up or pops in mid-read. For a cookie
		// banner that is not just annoying, it means the consent prompt can be
		// missed entirely. Overlays therefore always render immediately.
		if ( $lazy && 'overlay' === $block['placement'] ) {
			$lazy = false;
		}
		$settings = Adjet_Data::get_settings();
		$track    = ! empty( $settings['stats_enabled'] );

		// Frontend-Script wird gebraucht für Lazy/Tracking/Consent/Opt-in, für Overlays
		// (Trigger + Schließen laufen jetzt in frontend.js) und für AdSense (der push-Aufruf
		// steht nicht mehr inline, sondern kommt aus der externen frontend.js).
		$is_adsense = isset( $block['ad_type'] ) && 'adsense' === $block['ad_type'];
		// Countdown braucht das Script auch ohne Statistik/Lazy/Consent – sonst
		// steht der Timer für immer auf dem Platzhalter und blendet nie aus.
		$is_countdown = isset( $block['code'] ) && false !== strpos( $block['code'], 'data-adjet-countdown' );
		// Gutschein-Box: der Klick-zum-Kopieren-Button lebt ebenfalls in frontend.js.
		$is_copy = isset( $block['code'] ) && false !== strpos( $block['code'], 'data-adjet-copy' );
		if ( $lazy || $track || $consent || ! empty( $block['provider'] ) || 'overlay' === $block['placement'] || $is_adsense || $is_countdown || $is_copy ) {
			$this->needs_script = true;
		}
		// AdSense-Loader-Bedarf je Seite festhalten: nur wenn mindestens ein
		// AdSense-Block OHNE Consent-Pflicht rendert, darf der Loader direkt
		// laden – sonst wartet er in frontend.js auf die Einwilligung.
		if ( $is_adsense && ! $consent ) {
			$this->adsense_direct = true;
		}

		$classes = array( 'adjet-ad', 'adjet-ad--align-' . sanitize_html_class( $block['alignment'] ) );
		$all_dev = array( 'desktop', 'tablet', 'mobile' );
		foreach ( $all_dev as $dev ) {
			if ( ! in_array( $dev, (array) $block['devices'], true ) ) {
				$classes[] = 'adjet-hide-' . $dev;
			}
		}
		if ( $lazy ) {
			$classes[] = 'adjet-lazy';
		}
		if ( $consent ) {
			$classes[] = 'adjet-consent';
		}

		$style = sprintf( 'margin-top:%1$dpx;margin-bottom:%1$dpx;', absint( $block['margin'] ) );
		if ( $hidden ) {
			// Fail-open der Rotation: ohne JavaScript bleibt deterministisch die
			// ERSTE Variante sichtbar, alle weiteren starten versteckt.
			$style .= 'display:none;';
		}

		$label_html = '';
		if ( ! empty( $block['label'] ) ) {
			$label_html = '<span class="adjet-ad__label">' . esc_html( $settings['label_text'] ) . '</span>';
		}

		// Bei Lazy/Consent steckt der Code in einem template-Tag und wird per JS aktiviert.
		if ( $lazy || $consent ) {
			$inner = '<template class="adjet-ad__code">' . $code . '</template><span class="adjet-ad__slot"></span>';
		} else {
			$inner = '<div class="adjet-ad__code">' . $code . '</div>';
		}

		$html = sprintf(
			'<div class="%1$s" style="%2$s" data-adjet-id="%3$d"%9$s data-adjet-lazy="%4$s" data-adjet-consent="%5$s" data-adjet-track="%6$s">%7$s%8$s</div>',
			esc_attr( implode( ' ', $classes ) ),
			esc_attr( $style ),
			$bid,
			$lazy ? '1' : '0',
			$consent ? '1' : '0',
			$track ? '1' : '0',
			$label_html,
			// Ad-Code: alle generierten Werte oben sind escaped; Roh-Code wird in
			// Adjet_Data::sanitize_block für Nutzer ohne unfiltered_html per wp_kses_post
			// gefiltert (wie der Core-Block „Custom HTML") und ist hier daher abgesichert.
			$inner,
			$weight > 0 ? sprintf( ' data-adjet-weight="%d"', $weight ) : ''
		);

		// Zähler erhöhen.
		$this->counts[ $bid ] = ( isset( $this->counts[ $bid ] ) ? $this->counts[ $bid ] : 0 ) + 1;

		return $html;
	}

	/**
	 * Rotationsgruppe cache-fest ausgeben: ALLE ausspielbaren Varianten werden
	 * gerendert, die gewichtete Auswahl trifft der Browser (chooseVariants in
	 * frontend.js) – eine serverseitige Wahl fröre hinter einem Page-Cache ein.
	 * Fail-open: die erste Variante ist sichtbar, alle weiteren display:none,
	 * ohne JavaScript bleibt also deterministisch die erste stehen.
	 *
	 * ponytail: render_block() zählt serverseitig JEDE gerenderte Variante in
	 * $this->counts mit; max_per_post rechnet damit über alle Varianten statt
	 * nur über den Gewinner. Für Gruppen konservativ genug, kein Sonderbau.
	 *
	 * @param array $blocks Gruppen-Mitglieder (gleiche Gruppe, gleiche Platzierung).
	 * @return string
	 */
	public function render_group_container( $blocks ) {
		$pieces = '';
		$count  = 0;
		$group  = '';
		foreach ( $blocks as $block ) {
			$weight = isset( $block['weight'] ) ? max( 1, (int) $block['weight'] ) : 10;
			$piece  = $this->render_block( $block, $weight, $count > 0 );
			if ( '' === $piece ) {
				continue;
			}
			if ( 0 === $count ) {
				$group = sanitize_key( isset( $block['group'] ) ? $block['group'] : '' );
			}
			$pieces .= $piece;
			$count++;
		}
		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $pieces; // Nur eine ausspielbare Variante: kein Container-Overhead.
		}
		$this->needs_script = true; // Die Rotation entscheidet frontend.js.
		return '<div class="adjet-group" data-adjet-group="' . esc_attr( $group ) . '">' . $pieces . '</div>';
	}

	/**
	 * Einen Platzierungs-Treffer rendern: Rotationsgruppe als Container,
	 * Einzelblock wie gehabt.
	 *
	 * @param array      $block   Gewinner-Block der Position.
	 * @param array|null $members Gruppen-Mitglieder inkl. $block oder null.
	 * @return string
	 */
	private function render_slot( $block, $members ) {
		if ( null !== $members && count( $members ) > 1 ) {
			return $this->render_group_container( $members );
		}
		return $this->render_block( $block );
	}

	/**
	 * Mitglieder derselben Rotationsgruppe UND Platzierungsart aus einer
	 * bereits gefilterten Blockliste ziehen.
	 *
	 * @param array  $blocks    Vorgefilterte Blöcke (should_display bestanden).
	 * @param string $group     Gruppenname.
	 * @param string $placement Platzierungsart.
	 * @return array
	 */
	private static function group_siblings( $blocks, $group, $placement ) {
		return array_values( array_filter( $blocks, static function ( $b ) use ( $group, $placement ) {
			return isset( $b['group'], $b['placement'] ) && $group === $b['group'] && $placement === $b['placement'];
		} ) );
	}


	/**
	 * Werbecode eines Blocks ermitteln oder aus Wizard-Daten bauen.
	 *
	 * @param array $block Ad-Block.
	 * @return string
	 */
	private function block_code( $block ) {
		if ( isset( $block['ad_type'] ) && 'adsense' === $block['ad_type'] ) {
			return $this->build_adsense_code( $block );
		}
		return trim( (string) $block['code'] );
	}

	/**
	 * Responsiven AdSense-Anzeigenblock aus sauberen Feldern generieren.
	 *
	 * @param array $block Ad-Block.
	 * @return string
	 */
	private function build_adsense_code( $block ) {
		$settings = Adjet_Data::get_settings();
		$client = ! empty( $block['adsense_client'] ) ? $block['adsense_client'] : $settings['adsense_client'];
		$client = Adjet_Data::sanitize_adsense_client( $client );
		$slot = isset( $block['adsense_slot'] ) ? preg_replace( '/[^0-9]/', '', (string) $block['adsense_slot'] ) : '';
		if ( '' === $client || '' === $slot ) {
			return '';
		}

		// Publisher-ID für den Seiten-Loader merken (erster Treffer gewinnt;
		// Googles Loader bedient mit einem client-Parameter alle Slots der Seite).
		if ( '' === $this->adsense_client ) {
			$this->adsense_client = $client;
		}

		$format = isset( $block['adsense_format'] ) ? sanitize_key( $block['adsense_format'] ) : 'auto';
		if ( ! in_array( $format, array( 'auto', 'rectangle', 'horizontal', 'vertical', 'in_article', 'multiplex' ), true ) ) {
			$format = 'auto';
		}

		// Native In-Content-Formate (T1): In-Article ist Googles fluid-Layout für
		// den Fließtext, Multiplex (autorelaxed) das Raster mit Content-Optik.
		// Beide kennen kein data-full-width-responsive.
		if ( 'in_article' === $format ) {
			return sprintf(
				'<ins class="adsbygoogle" style="display:block;text-align:center" data-ad-layout="in-article" data-ad-format="fluid" data-ad-client="%1$s" data-ad-slot="%2$s"></ins>',
				esc_attr( $client ),
				esc_attr( $slot )
			);
		}
		if ( 'multiplex' === $format ) {
			return sprintf(
				'<ins class="adsbygoogle" style="display:block" data-ad-format="autorelaxed" data-ad-client="%1$s" data-ad-slot="%2$s"></ins>',
				esc_attr( $client ),
				esc_attr( $slot )
			);
		}

		$responsive = ! empty( $block['adsense_full_width_responsive'] ) ? 'true' : 'false';

		// Kein Inline-Script: den (adsbygoogle).push()-Aufruf übernimmt frontend.js
		// pro <ins>-Element. Der AdSense-Loader wird via wp_enqueue_script geladen.
		return sprintf(
			'<ins class="adsbygoogle" style="display:block" data-ad-client="%1$s" data-ad-slot="%2$s" data-ad-format="%3$s" data-full-width-responsive="%4$s"></ins>',
			esc_attr( $client ),
			esc_attr( $slot ),
			esc_attr( $format ),
			esc_attr( $responsive )
		);
	}

	/**
	 * Anzeige nach dem N-ten Absatz einfügen (optional wiederholend).
	 *
	 * @param string     $content Inhalt.
	 * @param array      $block   Block.
	 * @param array|null $members Rotationsgruppen-Mitglieder oder null.
	 * @return string
	 */
	private function insert_after_paragraph( $content, $block, $members = null ) {
		$after  = max( 1, (int) $block['paragraph'] );
		$repeat = ! empty( $block['repeat'] );

		$paragraphs = explode( '</p>', $content );
		$count      = count( $paragraphs );

		if ( $count <= $after && ! $repeat ) {
			$html = $this->render_slot( $block, $members );
			return '' === $html ? $content : $content . $html;
		}

		$result      = '';
		$para_index  = 0; // Zählt echte Absätze.
		foreach ( $paragraphs as $piece ) {
			if ( '' === trim( $piece ) ) {
				$result .= $piece;
				continue;
			}
			$result .= $piece . '</p>';
			$para_index++;

			$hit = $repeat ? ( 0 === $para_index % $after ) : ( $para_index === $after );
			if ( $hit ) {
				$result .= $this->render_slot( $block, $members );
			}
		}

		return $result;
	}


	/**
	 * Anzeige nach dem ersten Bild einfügen.
	 *
	 * @param string     $content Inhalt.
	 * @param array      $block   Block.
	 * @param array|null $members Rotationsgruppen-Mitglieder oder null.
	 * @return string
	 */
	private function insert_after_image( $content, $block, $members = null ) {
		$html = $this->render_slot( $block, $members );
		if ( '' === $html ) {
			return $content;
		}

		$pattern = '/(<(?:figure[^>]*>\s*)?<img[^>]+>(?:\s*<\/figure>)?)/i';
		if ( preg_match( $pattern, $content ) ) {
			return preg_replace( $pattern, '$1' . $html, $content, 1 );
		}

		return $content . $html;
	}

	/**
	 * Frontend-Assets registrieren (Tracking + Lazy + Consent).
	 *
	 * Script UND Style werden nur registriert – geladen wird im Footer erst,
	 * wenn die Seite tatsächlich Adjet-Ausgabe hatte (maybe_print_script).
	 * Der AdSense-Loader lud früher auf JEDER Seite im <head>, sobald irgendwo
	 * ein AdSense-Block aktiv war – vor jeder Einwilligung. Jetzt hängt er an
	 * derselben Bedarfs-Mechanik.
	 */
	public function register_script() {
		wp_register_script( 'adjet-frontend', ADJET_PLUGIN_URL . 'public/frontend.js', array(), ADJET_VERSION, true );

		// Die ~0,7 KB CSS liegen inline im <head> statt bedarfsgesteuert im
		// Footer: die Geräte-Ausblendung (.adjet-hide-*) muss VOR dem ersten
		// Paint gelten, sonst blitzen Anzeigen auf ausgeschlossenen Geräten
		// beim progressiven Rendern kurz auf. Kein eigener Request, kein FOUC.
		wp_register_style( 'adjet-frontend', false, array(), ADJET_VERSION );
		wp_enqueue_style( 'adjet-frontend' );
		$css = file_get_contents( ADJET_PLUGIN_DIR . 'public/frontend.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $css ) {
			wp_add_inline_style( 'adjet-frontend', $css );
		}

		$settings = Adjet_Data::get_settings();

		// Ist der eingebaute Adjet-Consent-Banner aktiv? Dann gaten wir einwilligungspflichtige
		// Anzeigen gegen das Cookie adjet_consent=granted, auch ohne externes CMP.
		$builtin_consent = $this->builtin_consent_active();

		// Google Auto Ads: ohne Consent-Banner seitenweit im <head> (Google
		// platziert selbst, es gibt keinen Block als Bedarfs-Anker). Ist der
		// eingebaute Consent-Banner aktiv, wäre das ein Google-Request vor der
		// Einwilligung – dann bekommt frontend.js nur die Loader-URL und
		// injiziert nach (bzw. bei schon erteiltem) Consent; das Script muss
		// dafür seitenweit laden, der Banner rendert ohnehin überall.
		$auto_ads_loader = '';
		if ( ! empty( $settings['adsense_auto_ads'] ) && ! empty( $settings['adsense_client'] ) ) {
			$auto_client = Adjet_Data::sanitize_adsense_client( $settings['adsense_client'] );
			if ( $auto_client && ! $builtin_consent ) {
				wp_enqueue_script( 'adjet-adsense', self::adsense_loader_url( $auto_client ), array(), ADJET_VERSION, false );
			} elseif ( $auto_client ) {
				$auto_ads_loader    = self::adsense_loader_url( $auto_client );
				$this->needs_script = true;
			}
		}

		// Kein Track-/Optin-Nonce mehr im Config-Objekt: auf page-gecachten
		// Seiten wäre er nach 12–24 h abgelaufen (Begründung in
		// Adjet_Stats::ajax_track bzw. am /optin-Endpoint).
		wp_localize_script(
			'adjet-frontend',
			'ADJET_CFG',
			array(
				'ajax'                 => admin_url( 'admin-ajax.php' ),
				'consentCookie'        => $settings['consent_cookie'],
				'consentValue'         => $settings['consent_value'],
				'builtinConsentActive' => $builtin_consent,
				'autoAdsLoader'        => $auto_ads_loader,
				'restOptin'            => esc_url_raw( rest_url( Adjet_REST::NS . '/optin' ) ),
				// The opt-in form's own texts. They used to be hard-coded in
				// English inside frontend.js, where no language pack reached
				// them: a German site said "Something went wrong." forever.
				'optinThanks'          => __( 'Thank you!', 'hafenstudios-ads' ),
				'optinError'           => __( 'Something went wrong.', 'hafenstudios-ads' ),
				'optinFailed'          => __( 'Connection failed. Please try again later.', 'hafenstudios-ads' ),
			)
		);
	}

	/**
	 * Is the built-in Adjet consent banner active (an enabled consent block)?
	 *
	 * @return bool
	 */
	private function builtin_consent_active() {
		foreach ( Adjet_Data::get_blocks() as $b ) {
			if ( ! empty( $b['enabled'] ) && isset( $b['template'] ) && 'consent' === $b['template'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Google Consent Mode v2: print the default state early in the head.
	 *
	 * The built-in banner used to push exactly ONE gtag('consent','update')
	 * in its click handler and never a default. Google requires the default
	 * BEFORE gtag.js loads; without it GA4 fires in full from page load and
	 * Tag Assistant reports the update as arriving before a default. Worse,
	 * on later page views an existing cookie only removed the banner without
	 * pushing anything, so a visitor's decision lasted exactly one page view.
	 *
	 * Printed only while the built-in banner is active: denied defaults,
	 * then the update matching an already set adjet_consent cookie. The
	 * cookie is read CLIENT-side on purpose, a server-side branch would be
	 * baked into page caches and hand one visitor's decision to everybody.
	 */
	public function print_consent_default() {
		if ( is_admin() || is_feed() || ! $this->builtin_consent_active() ) {
			return;
		}
		$js = "window.dataLayer = window.dataLayer || [];\n"
			. "function gtag(){ dataLayer.push( arguments ); }\n"
			. "gtag( 'consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' } );\n"
			. "( function () {\n"
			. "\tvar m = document.cookie.match( /(?:^|; )adjet_consent=([^;]*)/ );\n"
			. "\tif ( ! m ) { return; }\n"
			. "\tvar v = 'granted' === m[ 1 ] ? 'granted' : 'denied';\n"
			. "\tgtag( 'consent', 'update', { ad_storage: v, ad_user_data: v, ad_personalization: v, analytics_storage: v } );\n"
			. "} )();";
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'id' => 'adjet-consent-mode' ) );
		} else {
			echo '<script id="adjet-consent-mode">' . $js . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- static script, no user input.
		}
	}

	/**
	 * URL des offiziellen AdSense-Loaders für eine Publisher-ID.
	 *
	 * @param string $client Bereinigte Publisher-ID (ca-pub-…).
	 * @return string
	 */
	private static function adsense_loader_url( $client ) {
		return 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . rawurlencode( $client );
	}

	/**
	 * Script nur laden, wenn auf der Seite tatsächlich Bedarf entstand
	 * (Tracking, Lazy, Consent, Overlay, AdSense, Countdown). Läuft mit
	 * Priorität 5 vor der Footer-Ausgabe (Standard 20), sodass enqueue noch
	 * greift. Das CSS liegt inline im <head> (siehe register_script).
	 */
	public function maybe_print_script() {
		if ( $this->needs_script ) {
			wp_enqueue_script( 'adjet-frontend' );
		}

		// AdSense-Loader nach Bedarf: nur wenn die Seite wirklich einen
		// AdSense-Block ausgespielt hat (bei aktiven Auto Ads ist er schon da).
		if ( '' !== $this->adsense_client && ! wp_script_is( 'adjet-adsense', 'enqueued' ) ) {
			if ( $this->adsense_direct ) {
				wp_enqueue_script( 'adjet-adsense', self::adsense_loader_url( $this->adsense_client ), array(), ADJET_VERSION, true );
			} else {
				// Alle AdSense-Blöcke der Seite sind consent-pflichtig: Loader-URL
				// nur an frontend.js geben, injiziert wird erst NACH Einwilligung.
				wp_add_inline_script(
					'adjet-frontend',
					'window.ADJET_CFG = window.ADJET_CFG || {}; window.ADJET_CFG.adsenseLoader = ' . wp_json_encode( self::adsense_loader_url( $this->adsense_client ) ) . ';',
					'before'
				);
			}
		}
	}

	/**
	 * Overlay-/Popup-Blöcke seitenweit im Footer ausgeben.
	 * Läuft mit Priorität 4 vor maybe_print_script (5), damit needs_script
	 * für Tracking-Blöcke noch rechtzeitig gesetzt wird.
	 */
	public function render_overlays() {
		if ( is_admin() || is_feed() ) {
			return;
		}

		$now = current_time( 'timestamp' );

		$eligible = array();
		foreach ( Adjet_Data::get_blocks() as $block ) {
			if ( empty( $block['enabled'] ) || 'overlay' !== $block['placement'] ) {
				continue;
			}
			if ( ! empty( $block['logged_out_only'] ) && is_user_logged_in() ) {
				continue;
			}
			if ( ! empty( $block['amp_disable'] ) && $this->is_amp() ) {
				continue;
			}
			if ( ! $this->device_matches( $block ) ) {
				continue;
			}
			if ( ! empty( $block['starts_at'] ) && strtotime( $block['starts_at'] ) > $now ) {
				continue;
			}
			if ( ! empty( $block['ends_at'] ) && strtotime( $block['ends_at'] ) < $now ) {
				continue;
			}
			if ( ! $this->overlay_content_match( $block ) ) {
				continue;
			}
			if ( ! (bool) apply_filters( 'adjet_should_display', true, $block ) ) {
				continue;
			}
			$eligible[] = $block;
		}

		// Gruppen-Dedupe wie in inject(): Overlays derselben Gruppe rotieren
		// im Browser statt sich zu stapeln.
		$done_groups = array();
		foreach ( $eligible as $block ) {
			$members = null;
			$group   = isset( $block['group'] ) ? $block['group'] : '';
			if ( '' !== $group ) {
				if ( isset( $done_groups[ $group ] ) ) {
					continue;
				}
				$done_groups[ $group ] = true;
				$members               = self::group_siblings( $eligible, $group, 'overlay' );
			}

			// render_slot liefert bereits abgesichertes Markup: generierte Werte sind escaped,
			// Roh-Code wird in sanitize_block per unfiltered_html/wp_kses_post gefiltert.
			echo $this->render_slot( $block, $members ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * Inhalts-Targeting für Overlays (C1). Overlays laufen weiterhin seitenweit,
	 * aber exclude_ids, exclude_terms und include_terms gelten jetzt auf
	 * Einzelseiten mit derselben Semantik wie in should_display(). Auf
	 * Nicht-Einzelseiten (Home, Archiv, Suche) beschränken gesetzte
	 * include_terms das Overlay auf passende Einzelseiten – wer „nur Kategorie
	 * X" sagt, meint Artikel. Leere Felder = seitenweit wie bisher, kein
	 * Verhaltensbruch für Bestandsblöcke ohne Targeting.
	 *
	 * Bewusste Abweichung vom Bauauftrag: post_types wird für Overlays NICHT
	 * geprüft. Das Feld war für Overlays bis 2.0.0 im Editor ausgeblendet,
	 * jeder Bestandsblock trägt deshalb den unberührten Default array('post') –
	 * eine Prüfung würde z. B. Consent-Banner und Popups auf statischen Seiten
	 * still abschalten.
	 *
	 * @param array $block Overlay-Block.
	 * @return bool
	 */
	private function overlay_content_match( $block ) {
		if ( ! is_singular() ) {
			return empty( $block['include_terms'] );
		}
		$post_id = get_queried_object_id();
		if ( ! empty( $block['exclude_ids'] ) && in_array( (int) $post_id, array_map( 'intval', $block['exclude_ids'] ), true ) ) {
			return false;
		}
		if ( ! empty( $block['exclude_terms'] ) && $this->post_in_terms( $post_id, $block['exclude_terms'] ) ) {
			return false;
		}
		if ( ! empty( $block['include_terms'] ) && ! $this->post_in_terms( $post_id, $block['include_terms'] ) ) {
			return false;
		}
		return true;
	}

}
