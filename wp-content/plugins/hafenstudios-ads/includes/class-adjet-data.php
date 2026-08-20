<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verwaltet das Lesen, Schreiben und Bereinigen von Ad-Blöcken.
 */
class Adjet_Data {

	/**
	 * Standardstruktur eines Ad-Blocks.
	 *
	 * @return array
	 */
	public static function default_block() {
		return array(
			'id'              => 0,
			'name'            => '',
			'enabled'         => false,
			'code'            => '',
			'ad_type'         => 'html',             // html | adsense.
			'adsense_client'  => '',                 // ca-pub-... Publisher-ID.
			'adsense_slot'    => '',                 // AdSense Anzeigenblock-ID.
			'adsense_format'  => 'auto',             // auto | rectangle | horizontal | vertical | in_article | multiplex.
			'adsense_full_width_responsive' => true, // data-full-width-responsive.
			'group'           => '',                 // Optionaler Rotationsgruppen-Name.
			'weight'          => 10,                 // Gewichtung für Rotationsgruppen.
			'placement'       => 'before_content', // before_content | after_content | after_paragraph | after_image | between_posts | manual.
			'paragraph'       => 2,                 // Nur bei after_paragraph.
			'infeed_every'    => 3,                 // Nur bei between_posts: nach jedem N-ten Beitrag.
			'repeat'          => false,             // Bei after_paragraph: nach JEDEM N-ten Absatz wiederholen.
			'alignment'       => 'center',          // left | center | right | none.
			'margin'          => 20,                // Außenabstand in px.
			'post_types'      => array( 'post' ),
			'devices'         => array( 'desktop', 'tablet', 'mobile' ),
			'logged_out_only' => false,
			// v1.1.
			'label'           => false,             // "Werbung"-Label anzeigen.
			'min_words'       => 0,                 // Mindest-Wortzahl des Beitrags (0 = aus).
			'max_per_post'    => 0,                 // Max. Einblendungen pro Beitrag (0 = unbegrenzt).
			'exclude_ids'     => array(),           // Ausgeschlossene Beitrags-IDs.
			'exclude_terms'   => array(),           // Ausgeschlossene Term-IDs (Kategorien/Tags).
			'include_terms'   => array(),           // NUR in diesen Term-IDs zeigen (leer = überall).
			'lazy'            => false,             // Lazy-Load per IntersectionObserver.
			'amp_disable'     => true,              // Auf AMP-Seiten ausblenden.
			'require_consent' => false,             // Erst nach Consent ausspielen.
			'starts_at'        => '',                // Optionaler Kampagnenstart (Y-m-d H:i:s).
			'ends_at'          => '',                // Optionales Kampagnenende (Y-m-d H:i:s).
			// Assistent: wenn aus einer Vorlage erstellt, sind Felder die Quelle der Wahrheit.
			'template'         => '',                // Vorlagen-ID (leer = freier Rohcode).
			'fields'           => array(),           // key => Wert der Assistent-Felder.
			// Provider-Mapper (Newsletter-Opt-in): Anbieter + Ziel-Liste.
			'provider'         => '',                // '' | 'sendfox'.
			'provider_list'    => '',                // Listen-ID beim Anbieter.
		);
	}

	/**
	 * Alle Ad-Blöcke abrufen.
	 *
	 * @return array
	 */
	public static function get_blocks() {
		$blocks = get_option( ADJET_OPTION_KEY, array() );
		if ( ! is_array( $blocks ) ) {
			return array();
		}
		// Alte Blöcke (v1.0) gegen aktuelle Defaults auffüllen.
		$defaults = self::default_block();
		foreach ( $blocks as $i => $block ) {
			$blocks[ $i ] = array_merge( $defaults, (array) $block );
		}
		return $blocks;
	}

	/**
	 * Einzelnen Block nach ID abrufen.
	 *
	 * @param int $id Block-ID.
	 * @return array|null
	 */
	public static function get_block( $id ) {
		$blocks = self::get_blocks();
		foreach ( $blocks as $block ) {
			if ( (int) $block['id'] === (int) $id ) {
				return $block;
			}
		}
		return null;
	}

	/**
	 * Alle Blöcke speichern.
	 *
	 * @param array $blocks Blöcke.
	 * @return bool
	 */
	public static function save_blocks( $blocks ) {
		// The week card names the strongest block and sits in a transient for
		// 15 minutes. Once the set of blocks changes, the stored ID can point
		// at a block that is gone: the check in top_block() only kicks in when
		// the cache expires, and until then the "Top block" line drops out
		// entirely. Every change to the set runs through here, so it belongs
		// here rather than in delete_block() alone.
		delete_transient( 'adjet_week_stats' );
		// A split test starts the day its group is formed. Every write runs
		// through here (create, edit, delete, toggle, import), so this is the
		// one place that keeps the per-group start dates honest. The guard is
		// for callers with a partial load order (uninstall, tooling).
		if ( class_exists( 'Adjet_SplitTest' ) ) {
			Adjet_SplitTest::sync_started( array_values( $blocks ) );
		}
		return update_option( ADJET_OPTION_KEY, array_values( $blocks ) );
	}

	/**
	 * Block speichern (anlegen oder aktualisieren).
	 *
	 * @param array $data Rohdaten (z. B. aus $_POST).
	 * @return int Block-ID, 0 bei Fehlschlag (Option nicht geschrieben).
	 */
	public static function save_block( $data ) {
		$blocks = self::get_blocks();
		$clean  = self::sanitize_block( $data );

		if ( empty( $clean['id'] ) ) {
			$clean['id'] = self::next_id();
			$blocks[]    = $clean;
		} else {
			$found = false;
			foreach ( $blocks as $i => $block ) {
				if ( (int) $block['id'] === (int) $clean['id'] ) {
					$blocks[ $i ] = $clean;
					$found        = true;
					break;
				}
			}
			if ( ! $found ) {
				$blocks[] = $clean;
			}
		}

		if ( ! self::save_blocks( $blocks ) ) {
			// update_option meldet auch bei UNVERÄNDERTEM Wert false – erst der
			// Vergleich mit dem tatsächlich Gespeicherten unterscheidet einen
			// echten Fehlschlag von „es gab nichts zu schreiben".
			if ( self::get_block( $clean['id'] ) != $clean ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Schlüsselreihenfolge egal.
				return 0;
			}
		}
		return $clean['id'];
	}

	/**
	 * Delete a block.
	 *
	 * The recorded impressions and clicks stay in the statistics table on
	 * purpose. They are what happened, deleting a block today does not undo
	 * last week's traffic, there is no trash to restore them from, and the
	 * table is shared with the paid line of this plugin. Removing them here
	 * would also contradict the promise the uninstall switch makes: nothing is
	 * deleted unless you ask for it. The rows can no longer end up on somebody
	 * else's account either, because next_id() never hands an ID out twice.
	 *
	 * @param int $id Block-ID.
	 * @return bool
	 */
	public static function delete_block( $id ) {
		// Write the mark down first, then delete: otherwise the first delete
		// after the update takes the evidence the mark seeds itself from.
		self::set_mark( 0 );

		$blocks    = self::get_blocks();
		$remaining = array();
		foreach ( $blocks as $block ) {
			if ( (int) $block['id'] !== (int) $id ) {
				$remaining[] = $block;
			}
		}
		return self::save_blocks( $remaining );
	}

	/**
	 * Next block ID. Always counts up, never reuses an ID that has been handed
	 * out before.
	 *
	 * Deriving the ID from the highest block currently stored recycled it: after
	 * deleting the highest block, the next new one got exactly that ID back,
	 * inherited its impressions and clicks, and every [adjet_ad id="N"] left in
	 * old content silently started rendering a completely different ad.
	 *
	 * The high-water mark lives in its own option and seeds itself from the
	 * existing data, so no migration step is needed. The statistics table is
	 * part of that seed because it remembers the IDs of blocks that are already
	 * deleted - without it, a site whose highest block went before the update
	 * could still recycle exactly once. The loop over the stored blocks stays as
	 * a safety net in case the option is lost or another line of the plugin
	 * creates a block without it.
	 *
	 * Reserving several IDs at once keeps this the ONLY place that hands out a
	 * number: an import of 50 blocks books its 50 IDs in a single write instead
	 * of asking 50 times. It is also the safer order, because the mark is on
	 * record before the first of those blocks is saved.
	 *
	 * @param int $count How many consecutive IDs to reserve.
	 * @return int The FIRST reserved ID.
	 */
	private static function next_id( $count = 1 ) {
		$count = max( 1, (int) $count );
		$last  = self::set_mark( self::mark() + $count );

		return $last - $count + 1;
	}

	/**
	 * Current high-water mark, seeded from the data that is there.
	 *
	 * @return int
	 */
	private static function mark() {
		$max = (int) get_option( 'adjet_last_id', 0 );
		if ( $max < 1 ) {
			$max = self::highest_recorded_id();
		}
		foreach ( self::get_blocks() as $block ) {
			$max = max( $max, (int) $block['id'] );
		}

		return $max;
	}

	/**
	 * Store the high-water mark, never below where it stands right now.
	 *
	 * @param int $value Lowest value the mark has to cover.
	 * @return int
	 */
	private static function set_mark( $value ) {
		$value = max( (int) $value, self::mark() );
		update_option( 'adjet_last_id', $value, false );

		return $value;
	}

	/**
	 * Highest block ID the statistics table has ever seen, deleted blocks
	 * included. Only asked once, before the high-water mark exists.
	 *
	 * @return int
	 */
	private static function highest_recorded_id() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, single scalar, runs once per site.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(block_id) FROM %i', Adjet_Stats::table() ) );
	}

	/**
	 * Block-Daten bereinigen.
	 *
	 * @param array $data Rohdaten.
	 * @return array
	 */
	public static function sanitize_block( $data ) {
		$defaults = self::default_block();
		$out      = $defaults;

		// Assistent mit settings-Mapper (z. B. AdSense): Feldwerte vorab in die
		// Ziel-Einstellungen spiegeln, damit die Standard-Sanitizer unten greifen.
		if ( ! empty( $data['template'] ) && ! empty( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$map_tpl = Adjet_Templates::get( sanitize_key( $data['template'] ) );
			if ( 'settings' === Adjet_Templates::mapper( $map_tpl ) ) {
				$map_vals = array();
				foreach ( $data['fields'] as $k => $v ) {
					$map_vals[ sanitize_key( $k ) ] = is_scalar( $v ) ? (string) $v : '';
				}
				foreach ( Adjet_Templates::map_settings( $map_tpl, $map_vals ) as $mk => $mv ) {
					$data[ $mk ] = $mv;
				}
			}
		}

		$out['id']      = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$out['name']    = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';
		$out['enabled'] = ! empty( $data['enabled'] );

		$allowed_ad_types = array( 'html', 'adsense' );
		$out['ad_type'] = ( isset( $data['ad_type'] ) && in_array( $data['ad_type'], $allowed_ad_types, true ) ) ? $data['ad_type'] : 'html';

		// Werbecode: Raw-Skripte nur für Benutzer mit unfiltered_html speichern.
		$raw_code = isset( $data['code'] ) ? trim( (string) $data['code'] ) : '';
		$out['code'] = current_user_can( 'unfiltered_html' ) ? $raw_code : wp_kses_post( $raw_code );

		$out['adsense_client'] = self::sanitize_adsense_client( isset( $data['adsense_client'] ) ? $data['adsense_client'] : '' );
		$out['adsense_slot'] = isset( $data['adsense_slot'] ) ? preg_replace( '/[^0-9]/', '', (string) $data['adsense_slot'] ) : '';
		$allowed_formats = array( 'auto', 'rectangle', 'horizontal', 'vertical', 'in_article', 'multiplex' );
		$out['adsense_format'] = ( isset( $data['adsense_format'] ) && in_array( $data['adsense_format'], $allowed_formats, true ) ) ? $data['adsense_format'] : 'auto';
		$out['adsense_full_width_responsive'] = ! empty( $data['adsense_full_width_responsive'] );
		$out['group'] = isset( $data['group'] ) ? sanitize_key( $data['group'] ) : '';
		$out['weight'] = isset( $data['weight'] ) ? max( 1, absint( $data['weight'] ) ) : 10;

		$allowed_placement = array( 'before_content', 'after_content', 'after_paragraph', 'after_image', 'between_posts', 'overlay', 'manual' );
		$out['placement']  = ( isset( $data['placement'] ) && in_array( $data['placement'], $allowed_placement, true ) )
			? $data['placement'] : 'before_content';

		$out['paragraph'] = isset( $data['paragraph'] ) ? max( 1, absint( $data['paragraph'] ) ) : 2;
		// In-Feed: mindestens 1, sonst würde die Modulo-Logik nie treffen bzw. teilen durch 0.
		$out['infeed_every'] = isset( $data['infeed_every'] ) ? max( 1, absint( $data['infeed_every'] ) ) : 3;
		$out['repeat']    = ! empty( $data['repeat'] );

		$allowed_align    = array( 'left', 'center', 'right', 'none' );
		$out['alignment'] = ( isset( $data['alignment'] ) && in_array( $data['alignment'], $allowed_align, true ) )
			? $data['alignment'] : 'center';

		$out['margin'] = isset( $data['margin'] ) ? absint( $data['margin'] ) : 20;

		$valid_post_types = get_post_types( array( 'public' => true ) );
		$post_types       = isset( $data['post_types'] ) ? (array) $data['post_types'] : array();
		$out['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', $post_types ), $valid_post_types ) );
		if ( empty( $out['post_types'] ) ) {
			$out['post_types'] = array( 'post' );
		}

		$valid_devices = array( 'desktop', 'tablet', 'mobile' );
		$devices       = isset( $data['devices'] ) ? (array) $data['devices'] : array();
		$out['devices'] = array_values( array_intersect( array_map( 'sanitize_key', $devices ), $valid_devices ) );
		if ( empty( $out['devices'] ) ) {
			$out['devices'] = $valid_devices;
		}

		$out['logged_out_only'] = ! empty( $data['logged_out_only'] );

		// v1.1.
		$out['label']     = ! empty( $data['label'] );
		$out['min_words'] = isset( $data['min_words'] ) ? absint( $data['min_words'] ) : 0;
		$out['max_per_post'] = isset( $data['max_per_post'] ) ? absint( $data['max_per_post'] ) : 0;

		$out['exclude_ids'] = array();
		if ( ! empty( $data['exclude_ids'] ) ) {
			$ids = is_array( $data['exclude_ids'] ) ? $data['exclude_ids'] : preg_split( '/[\s,]+/', (string) $data['exclude_ids'] );
			foreach ( (array) $ids as $eid ) {
				$eid = absint( $eid );
				if ( $eid ) {
					$out['exclude_ids'][] = $eid;
				}
			}
			$out['exclude_ids'] = array_values( array_unique( $out['exclude_ids'] ) );
		}

		$out['exclude_terms'] = array();
		if ( ! empty( $data['exclude_terms'] ) ) {
			$terms = is_array( $data['exclude_terms'] ) ? $data['exclude_terms'] : preg_split( '/[\s,]+/', (string) $data['exclude_terms'] );
			foreach ( (array) $terms as $tid ) {
				$tid = absint( $tid );
				if ( $tid ) {
					$out['exclude_terms'][] = $tid;
				}
			}
			$out['exclude_terms'] = array_values( array_unique( $out['exclude_terms'] ) );
		}

		// include_terms: exaktes Spiegelbild zu exclude_terms („NUR in Kategorie X zeigen").
		$out['include_terms'] = array();
		if ( ! empty( $data['include_terms'] ) ) {
			$terms = is_array( $data['include_terms'] ) ? $data['include_terms'] : preg_split( '/[\s,]+/', (string) $data['include_terms'] );
			foreach ( (array) $terms as $tid ) {
				$tid = absint( $tid );
				if ( $tid ) {
					$out['include_terms'][] = $tid;
				}
			}
			$out['include_terms'] = array_values( array_unique( $out['include_terms'] ) );
		}

		$out['lazy']            = ! empty( $data['lazy'] );
		$out['amp_disable']     = ! empty( $data['amp_disable'] );
		$out['require_consent'] = ! empty( $data['require_consent'] );
		$out['starts_at']        = self::sanitize_datetime_local( isset( $data['starts_at'] ) ? $data['starts_at'] : '' );
		$out['ends_at']          = self::sanitize_datetime_local( isset( $data['ends_at'] ) ? $data['ends_at'] : '' );

		// Assistent-Vorlage: Felder übernehmen und Anzeigencode aus Blueprint erzeugen.
		$out['template'] = isset( $data['template'] ) ? sanitize_key( $data['template'] ) : '';
		$out['fields']   = array();
		if ( ! empty( $data['fields'] ) && is_array( $data['fields'] ) ) {
			foreach ( $data['fields'] as $k => $v ) {
				$out['fields'][ sanitize_key( $k ) ] = is_scalar( $v ) ? sanitize_textarea_field( (string) $v ) : '';
			}
		}
		// K1: cookie_style kennt nur none plus die freien Stil-Slugs. Alles
		// andere (Pro-Slugs, custom, Müll) fällt auf none zurück = kein Bild.
		if ( isset( $out['fields']['cookie_style'] )
			&& 'none' !== $out['fields']['cookie_style']
			&& ! in_array( $out['fields']['cookie_style'], Adjet_Templates::cookie_styles(), true ) ) {
			$out['fields']['cookie_style'] = 'none';
		}
		// Provider-Mapper-Basiswerte (können durch die Mapper-Logik überschrieben werden).
		$out['provider'] = '';
		if ( isset( $data['provider'] ) ) {
			$p = sanitize_key( $data['provider'] );
			if ( array_key_exists( $p, Adjet_Newsletter::providers() ) ) {
				$out['provider'] = $p;
			}
		}
		$out['provider_list'] = isset( $data['provider_list'] ) ? sanitize_text_field( (string) $data['provider_list'] ) : '';

		if ( '' !== $out['template'] ) {
			$tpl        = Adjet_Templates::get( $out['template'] );
			$tpl_mapper = Adjet_Templates::mapper( $tpl );
			if ( 'blueprint' === $tpl_mapper && Adjet_Templates::has_assistant( $tpl ) ) {
				// Code aus Blueprint + Feldern (Felder sind escaped im Mapper → sicher, auch ohne unfiltered_html).
				$tpl_values = $out['fields'];
				// Countdown-Vorlage: leeres Zieldatum fällt auf das Kampagnenende
				// zurück, damit „Countdown bis Aktionsende" ohne Doppelpflege geht.
				if ( 'countdown' === $out['template'] && empty( $tpl_values['deadline'] ) && '' !== $out['ends_at'] ) {
					$tpl_values['deadline'] = $out['ends_at'];
				}
				$generated = Adjet_Templates::render_blueprint( $tpl, $tpl_values );
				if ( '' !== $generated ) {
					$out['code'] = $generated;
				}
				// Platzierung der Vorlage übernehmen, wenn das Formular keine mitgibt.
				if ( isset( $tpl['placement'] ) && ! isset( $data['placement'] ) ) {
					$out['placement'] = $tpl['placement'];
				}
			} elseif ( 'provider' === $tpl_mapper && Adjet_Templates::has_assistant( $tpl ) ) {
				// provider-Mapper (Newsletter): Formular aus Blueprint + Anbieter/Liste festhalten.
				$generated = Adjet_Templates::render_blueprint( $tpl, $out['fields'] );
				if ( '' !== $generated ) {
					$out['code'] = $generated;
				}
				$out['provider'] = ( isset( $tpl['provider'] ) && array_key_exists( $tpl['provider'], Adjet_Newsletter::providers() ) ) ? $tpl['provider'] : '';
				$out['provider_list'] = isset( $out['fields']['list'] ) ? sanitize_text_field( (string) $out['fields']['list'] ) : '';
				if ( isset( $tpl['placement'] ) && ! isset( $data['placement'] ) ) {
					$out['placement'] = $tpl['placement'];
				}
			} elseif ( 'settings' === $tpl_mapper ) {
				// settings-Mapper (AdSense): kein HTML-Code, der Inserter baut aus den Einstellungen.
				$out['code'] = '';
				if ( isset( $tpl['placement'] ) && ! isset( $data['placement'] ) ) {
					$out['placement'] = $tpl['placement'];
				}
			}
		}

		// Template overlays must keep their trigger attribute on the root
		// element, or the free frontend never reveals them: the blueprints
		// carry it, but hand-edited field values or older stored code can
		// lose it, and the block would run invisibly without a word.
		if ( 'overlay' === $out['placement'] && '' !== $out['template'] ) {
			$out['code'] = self::ensure_root_attr( $out['code'], Adjet_Templates::overlay_trigger_attr( $out['template'] ) );
		}

		return $out;
	}



	/**
	 * Make sure a code's root element carries the given trigger attribute.
	 *
	 * Template overlays trigger through data-adjet-popup / data-adjet-exit on
	 * their root element. The blueprints carry the attribute, but code that
	 * was frozen or hand-edited can lose it, and then the overlay silently
	 * never shows. This puts the attribute back on the first tag; code that
	 * already carries it anywhere is left untouched.
	 *
	 * @param string $code Block code.
	 * @param string $attr Attribute name ('' = nothing to ensure).
	 * @return string
	 */
	public static function ensure_root_attr( $code, $attr ) {
		$code = (string) $code;
		if ( '' === $attr || '' === $code || false !== stripos( $code, $attr ) ) {
			return $code;
		}
		return preg_replace( '/<([a-zA-Z][a-zA-Z0-9-]*)([\s>])/', '<$1 ' . $attr . '$2', $code, 1 );
	}

	/**
	 * AdSense Publisher-ID normalisieren.
	 *
	 * @param string $value Eingabe.
	 * @return string
	 */
	public static function sanitize_adsense_client( $value ) {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		if ( '' === $value ) {
			return '';
		}
		$value = preg_replace( '/\s+/', '', $value );
		if ( preg_match( '/^ca-pub-[0-9]{10,30}$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^[0-9]{10,30}$/', $value ) ) {
			return 'ca-pub-' . $value;
		}
		return '';
	}

	/**
	 * Datetime-local Eingaben sicher normalisieren.
	 *
	 * @param string $value Rohwert aus dem Formular.
	 * @return string MySQL-kompatibles Datum oder leer.
	 */
	private static function sanitize_datetime_local( $value ) {
		$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		$value = str_replace( 'T', ' ', $value );
		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return '';
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Gemeinsamer Guard für alle manuellen Ausspielwege (Shortcode, Widget,
	 * Gutenberg-Block): Aktiv-Status, Nur-ausgeloggt-Regel und Zeitplan.
	 *
	 * Vorher prüfte jeder Weg etwas anderes – der Gutenberg-Block etwa nur
	 * enabled, sodass eine beendete Kampagne über ihn weiterlief. Ein Guard,
	 * drei Aufrufer, identisches Verhalten.
	 *
	 * @param array|null $block Ad-Block (oder null, wenn nicht gefunden).
	 * @return bool
	 */
	public static function can_render_manual( $block ) {
		if ( ! $block || empty( $block['enabled'] ) ) {
			return false;
		}
		if ( ! empty( $block['logged_out_only'] ) && is_user_logged_in() ) {
			return false;
		}
		$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		if ( ! empty( $block['starts_at'] ) && strtotime( $block['starts_at'] ) > $now ) {
			return false;
		}
		if ( ! empty( $block['ends_at'] ) && strtotime( $block['ends_at'] ) < $now ) {
			return false;
		}
		return true;
	}

	/**
	 * One click from the moments card: group all active, ungrouped ad blocks
	 * of one placement so they rotate against each other, which IS starting a
	 * split test. Consent banners stay out (their numbers are decisions, not
	 * clicks), and manual blocks too: those only rotate once the operator
	 * places [adjet_ad_group] somewhere.
	 *
	 * @param string $placement Placement whose blocks should compete.
	 * @return string The new group name, or '' when there was nothing to group.
	 */
	public static function form_group( $placement ) {
		$placement = sanitize_key( $placement );
		if ( '' === $placement || 'manual' === $placement ) {
			return '';
		}

		$blocks = self::get_blocks();
		$hits   = array();
		$taken  = array();
		foreach ( $blocks as $i => $block ) {
			if ( '' !== $block['group'] ) {
				$taken[ sanitize_key( $block['group'] ) ] = true;
			}
			if ( ! empty( $block['enabled'] ) && $placement === $block['placement'] && '' === $block['group'] && ! adjet_is_system_block( $block ) ) {
				$hits[] = $i;
			}
		}
		if ( count( $hits ) < 2 ) {
			return '';
		}

		$group  = 'test-' . $placement;
		$suffix = 2;
		while ( isset( $taken[ $group ] ) ) {
			$group = 'test-' . $placement . '-' . $suffix++;
		}
		foreach ( $hits as $i ) {
			$blocks[ $i ]['group'] = $group;
		}
		self::save_blocks( $blocks ); // Stamps the test's start date on the way.

		return $group;
	}

	/**
	 * Block duplizieren.
	 *
	 * @param int $id Ursprungs-ID.
	 * @return int|false Neue ID oder false.
	 */
	public static function duplicate_block( $id ) {
		$blocks = self::get_blocks();
		foreach ( $blocks as $block ) {
			if ( (int) $block['id'] === (int) $id ) {
				$copy            = $block;
				$copy['id']      = self::next_id();
				/* translators: %s: original ad block name */
				$copy['name']    = sprintf( __( '%s copy', 'hafenstudios-ads' ), $block['name'] ? $block['name'] : '#' . $id );
				$copy['enabled'] = false;
				$blocks[]        = $copy;
				self::save_blocks( $blocks );
				return $copy['id'];
			}
		}
		return false;
	}

	/**
	 * Aktiv/Inaktiv umschalten.
	 *
	 * @param int $id Block-ID.
	 * @return bool
	 */
	public static function toggle_block( $id ) {
		$blocks = self::get_blocks();
		foreach ( $blocks as $i => $block ) {
			if ( (int) $block['id'] === (int) $id ) {
				$blocks[ $i ]['enabled'] = empty( $block['enabled'] );
				return self::save_blocks( $blocks );
			}
		}
		return false;
	}

	/**
	 * Globale Plugin-Einstellungen mit Defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'label_text'     => __( 'Advertisement', 'hafenstudios-ads' ),
			'consent_cookie' => '',   // Name des Cookies, das Einwilligung signalisiert.
			'consent_value'  => '',   // Optional: erwarteter Teilstring im Cookie-Wert.
			'stats_enabled'  => true, // Anonyme lokale Statistik.
			'adsense_client' => '',   // Globale Publisher-ID für AdSense-Wizard und Auto Ads.
			'adsense_auto_ads' => false, // Google Auto Ads Script im Frontend laden.
			'editor_access'  => false, // Redakteur-Rolle Zugriff auf Adjet geben.
			'ai_model'       => 'claude-opus-5', // Claude-Modell für die KI-Vorschläge (BYOK).
			'delete_data'    => false, // Beim Deinstallieren alle Daten löschen (Default: behalten).
			// Brevo Double-Opt-in: Vorlagen-ID + Weiterleitungs-URL (Brevo
			// verlangt beide). Beide gesetzt = DOI-Flow, sonst Direkteintrag.
			'brevo_doi_template' => 0,
			'brevo_doi_redirect' => '',
		);
		$saved = get_option( ADJET_SETTINGS_KEY, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Options-Name des verschlüsselt gespeicherten Anthropic-API-Keys.
	 */
	const AI_KEY_OPTION = 'adjet_sec_anthropic_api_key';

	/**
	 * Anthropic-API-Key entschlüsselt lesen (leer, wenn keiner hinterlegt).
	 *
	 * @return string
	 */
	public static function get_ai_key() {
		$encoded = get_option( self::AI_KEY_OPTION, '' );
		return ( is_string( $encoded ) && '' !== $encoded ) ? Adjet_Encryption::decrypt( $encoded ) : '';
	}

	/**
	 * Ist ein Anthropic-API-Key hinterlegt?
	 *
	 * @return bool
	 */
	public static function has_ai_key() {
		$encoded = get_option( self::AI_KEY_OPTION, '' );
		return is_string( $encoded ) && '' !== $encoded;
	}

	/**
	 * Anthropic-API-Key verschlüsselt speichern (leer = löschen).
	 *
	 * @param string $key Roh-Key.
	 * @return void
	 */
	public static function set_ai_key( $key ) {
		$key = is_string( $key ) ? trim( $key ) : '';
		if ( '' === $key ) {
			delete_option( self::AI_KEY_OPTION );
			return;
		}
		$encoded = Adjet_Encryption::encrypt( $key );
		if ( '' === $encoded ) {
			return; // Verschlüsselung fehlgeschlagen – lieber nichts speichern.
		}
		// autoload=no: nicht bei jedem Request laden.
		if ( false === get_option( self::AI_KEY_OPTION, false ) ) {
			add_option( self::AI_KEY_OPTION, $encoded, '', 'no' );
		} else {
			update_option( self::AI_KEY_OPTION, $encoded );
		}
	}

	/**
	 * Options-Name des verschlüsselt gespeicherten SendFox-Tokens (Back-Compat).
	 */
	const SENDFOX_TOKEN_OPTION = 'adjet_sec_sendfox_token';

	/**
	 * Options-Name des verschlüsselt gespeicherten Newsletter-Tokens je Anbieter.
	 *
	 * Für 'sendfox' ergibt das exakt SENDFOX_TOKEN_OPTION – bestehende
	 * Installationen behalten ihren Token beim Update.
	 *
	 * @param string $provider Provider-ID (z. B. 'sendfox', 'mailerlite', 'brevo', 'mailchimp').
	 * @return string
	 */
	private static function provider_token_option( $provider ) {
		return 'adjet_sec_' . sanitize_key( $provider ) . '_token';
	}

	/**
	 * Newsletter-Token eines Anbieters entschlüsselt lesen.
	 *
	 * @param string $provider Provider-ID.
	 * @return string
	 */
	public static function get_provider_token( $provider ) {
		$encoded = get_option( self::provider_token_option( $provider ), '' );
		return ( is_string( $encoded ) && '' !== $encoded ) ? Adjet_Encryption::decrypt( $encoded ) : '';
	}

	/**
	 * Ist ein Token für den Anbieter hinterlegt?
	 *
	 * @param string $provider Provider-ID.
	 * @return bool
	 */
	public static function has_provider_token( $provider ) {
		$encoded = get_option( self::provider_token_option( $provider ), '' );
		return is_string( $encoded ) && '' !== $encoded;
	}

	/**
	 * Newsletter-Token eines Anbieters verschlüsselt speichern (leer = löschen).
	 *
	 * @param string $provider Provider-ID.
	 * @param string $token    Roh-Token.
	 * @return void
	 */
	public static function set_provider_token( $provider, $token ) {
		$option = self::provider_token_option( $provider );
		$token  = is_string( $token ) ? trim( $token ) : '';
		if ( '' === $token ) {
			delete_option( $option );
			return;
		}
		$encoded = Adjet_Encryption::encrypt( $token );
		if ( '' === $encoded ) {
			return; // Verschlüsselung fehlgeschlagen – lieber nichts speichern.
		}
		// autoload=no: nicht bei jedem Request laden.
		if ( false === get_option( $option, false ) ) {
			add_option( $option, $encoded, '', 'no' );
		} else {
			update_option( $option, $encoded );
		}
	}

	/**
	 * SendFox-Token entschlüsselt lesen (Back-Compat-Wrapper).
	 *
	 * @return string
	 */
	public static function get_sendfox_token() {
		return self::get_provider_token( 'sendfox' );
	}

	/**
	 * Ist ein SendFox-Token hinterlegt? (Back-Compat-Wrapper.)
	 *
	 * @return bool
	 */
	public static function has_sendfox_token() {
		return self::has_provider_token( 'sendfox' );
	}

	/**
	 * SendFox-Token verschlüsselt speichern (leer = löschen). (Back-Compat-Wrapper.)
	 *
	 * @param string $token Roh-Token.
	 * @return void
	 */
	public static function set_sendfox_token( $token ) {
		self::set_provider_token( 'sendfox', $token );
	}

	/**
	 * Globale Einstellungen speichern.
	 *
	 * @param array $data Rohdaten.
	 * @return bool
	 */
	public static function save_settings( $data ) {
		$out = array(
			'label_text'     => isset( $data['label_text'] ) ? sanitize_text_field( $data['label_text'] ) : __( 'Advertisement', 'hafenstudios-ads' ),
			'consent_cookie' => isset( $data['consent_cookie'] ) ? sanitize_key( $data['consent_cookie'] ) : '',
			'consent_value'  => isset( $data['consent_value'] ) ? sanitize_text_field( $data['consent_value'] ) : '',
			'stats_enabled'  => ! empty( $data['stats_enabled'] ),
			'adsense_client' => self::sanitize_adsense_client( isset( $data['adsense_client'] ) ? $data['adsense_client'] : '' ),
			'adsense_auto_ads' => ! empty( $data['adsense_auto_ads'] ),
			'editor_access'  => ! empty( $data['editor_access'] ),
			'ai_model'       => ( isset( $data['ai_model'] ) && array_key_exists( (string) $data['ai_model'], Adjet_AI::models() ) ) ? (string) $data['ai_model'] : 'claude-opus-5',
			'delete_data'    => ! empty( $data['delete_data'] ),
			'brevo_doi_template' => isset( $data['brevo_doi_template'] ) ? absint( $data['brevo_doi_template'] ) : 0,
			'brevo_doi_redirect' => isset( $data['brevo_doi_redirect'] ) ? esc_url_raw( (string) $data['brevo_doi_redirect'] ) : '',
		);
		return update_option( ADJET_SETTINGS_KEY, $out );
	}


	/**
	 * Sichtbare Blöcke einer Rotationsgruppe abrufen.
	 *
	 * @param string $group Gruppenname.
	 * @return array
	 */
	public static function get_blocks_by_group( $group ) {
		$group = sanitize_key( $group );
		if ( '' === $group ) {
			return array();
		}
		return array_values( array_filter( self::get_blocks(), static function ( $block ) use ( $group ) {
			return ! empty( $block['enabled'] ) && isset( $block['group'] ) && $group === sanitize_key( $block['group'] );
		} ) );
	}

	/**
	 * Alle Blöcke als JSON exportieren.
	 *
	 * @return string
	 */
	public static function export_json() {
		$payload = array(
			'plugin'   => 'adjet',
			'version'  => ADJET_VERSION,
			'exported' => gmdate( 'c' ),
			'settings' => self::get_settings(),
			'blocks'   => self::get_blocks(),
		);
		return wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Blöcke aus JSON importieren.
	 *
	 * @param string $json    JSON-String.
	 * @param bool    $replace Bestehende Blöcke ersetzen statt anhängen.
	 * @return array|WP_Error  array( 'imported' => int ) oder Fehler.
	 */
	public static function import_json( $json, $replace = false ) {
		$data = json_decode( $json, true );
		if ( null === $data || ! is_array( $data ) ) {
			return new WP_Error( 'adjet_invalid_json', __( 'Invalid JSON.', 'hafenstudios-ads' ) );
		}

		$incoming = isset( $data['blocks'] ) && is_array( $data['blocks'] ) ? $data['blocks'] : array();
		if ( empty( $incoming ) ) {
			return new WP_Error( 'adjet_no_blocks', __( 'No ad blocks found in the import.', 'hafenstudios-ads' ) );
		}

		$existing = $replace ? array() : self::get_blocks();
		$taken    = array();
		foreach ( $existing as $block ) {
			$taken[ (int) $block['id'] ] = true;
		}

		// Appending gives every incoming block a fresh ID, so the whole run can
		// be booked in one go. Replacing keeps the IDs from the file wherever it
		// can, there is nothing to reserve up front.
		$next     = $replace ? 0 : self::next_id( count( $incoming ) );
		$count    = 0;
		$restored = 0;
		foreach ( $incoming as $raw ) {
			$clean = self::sanitize_block( (array) $raw );
			// Replacing means restoring: the IDs from the file are kept, so
			// shortcodes, widgets and Gutenberg blocks in the content keep
			// pointing at the same ad. The high-water mark is lifted with them,
			// so a later block still cannot land on an ID that was handed out
			// before. Appending cannot keep them, those numbers are taken.
			if ( $replace && $clean['id'] > 0 && empty( $taken[ $clean['id'] ] ) ) {
				$restored = max( $restored, $clean['id'] );
			} else {
				$clean['id'] = $next ? $next++ : self::next_id();
			}
			$taken[ $clean['id'] ] = true;
			$existing[]            = $clean;
			$count++;
		}

		// Before save_blocks: until then mark() still sees the old blocks and
		// the mark cannot fall below their highest ID.
		if ( $restored ) {
			self::set_mark( $restored );
		}

		self::save_blocks( $existing );

		// Optional mitgelieferte Settings übernehmen.
		if ( $replace && isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			self::save_settings( $data['settings'] );
		}

		return array( 'imported' => $count );
	}
}
