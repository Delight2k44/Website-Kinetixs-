<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leichtgewichtige Impressions-/Klick-Statistik.
 */
class Adjet_Stats {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_Stats|null
	 */
	private static $instance = null;

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_Stats
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Tabellenname mit Präfix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'adjet_stats';
	}

	/**
	 * Tabelle anlegen / aktualisieren.
	 */
	public static function install_table() {
		global $wpdb;
		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		// KEY stat_date: alle Auswertungen filtern über WHERE stat_date >= …,
		// ohne Index wird das mit wachsender Tabelle ein Full-Scan.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			block_id bigint(20) unsigned NOT NULL,
			event varchar(20) NOT NULL,
			stat_date date NOT NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY block_event_date (block_id, event, stat_date),
			KEY stat_date (stat_date)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'adjet_db_version', ADJET_DB_VERSION );
	}

	/**
	 * Konstruktor: AJAX-Hooks (eingeloggt + ausgeloggt).
	 */
	private function __construct() {
		add_action( 'wp_ajax_adjet_track', array( $this, 'ajax_track' ) );
		add_action( 'wp_ajax_nopriv_adjet_track', array( $this, 'ajax_track' ) );
	}

	/**
	 * AJAX: Events verbuchen (einzeln oder als gebündelter Impressions-Beacon).
	 *
	 * Bewusst KEIN Nonce mehr: WP-Nonces gelten 12–24 h, Seiten liegen aber oft
	 * tagelang im Page-/Edge-Cache – der eingebackene Nonce ließ jedes Tracking
	 * still fehlschlagen (gleiche Begründung wie beim /optin-Endpoint, dort
	 * dokumentiert gelöst). Absicherung stattdessen: Event-Whitelist,
	 * Existenz-Prüfung jeder Block-ID und ein IP-Rate-Limit per Transient.
	 */
	public function ajax_track() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- siehe Docblock: Nonce bricht auf page-gecachten Seiten.
		$event = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		if ( ! in_array( $event, array( 'impression', 'click' ), true ) ) {
			wp_send_json_error( array( 'msg' => 'invalid' ), 400 );
		}

		// Gebündelte Impressionen: EIN Beacon pro Seite mit allen Block-IDs.
		$ids = array();
		if ( isset( $_POST['block_ids'] ) ) {
			$ids = array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['block_ids'] ) ) ) );
		} elseif ( isset( $_POST['block_id'] ) ) {
			$ids = array( absint( wp_unslash( $_POST['block_id'] ) ) );
		}
		// phpcs:enable

		// Rate-Limit pro IP (Muster vom Opt-in-Endpoint): max. 120 Events/Minute.
		// Ein Batch zählt mit seiner Anzahl, sonst wäre das Limit per Bündelung umgehbar.
		// Minuten-Bucket im Key statt gleitender TTL: set_transient() erneuert die
		// TTL bei jedem Event, der Zähler verfiele bei durchgehendem Lesen nie und
		// lange Sitzungen liefen kumulativ ins Limit. Der Bucket rotiert von selbst.
		$key   = 'adjet_track_' . md5( adjet_client_ip() ) . '_' . (string) floor( time() / MINUTE_IN_SECONDS );
		$hits  = (int) get_transient( $key );
		$count = max( 1, count( $ids ) );
		if ( $hits + $count > 120 ) {
			wp_send_json_error( array( 'msg' => 'rate_limited' ), 429 );
		}
		set_transient( $key, $hits + $count, 2 * MINUTE_IN_SECONDS );

		if ( 'impression' === $event ) {
			if ( 0 === self::record_many( $ids ) ) {
				wp_send_json_error( array( 'msg' => 'invalid' ), 400 );
			}
			wp_send_json_success();
		}

		// Klicks kommen einzeln; die Block-ID muss existieren.
		$block_id = isset( $ids[0] ) ? $ids[0] : 0;
		if ( ! $block_id || ! Adjet_Data::get_block( $block_id ) ) {
			wp_send_json_error( array( 'msg' => 'invalid' ), 400 );
		}

		self::record( $block_id, $event );
		wp_send_json_success();
	}

	/**
	 * Mehrere Events in einem Rutsch verbuchen (gebündelter Impressions-Beacon).
	 *
	 * Jede ID wird einzeln validiert: nur existierende Blöcke zählen, Müll-IDs
	 * werden still übergangen, statt den ganzen Batch zu verwerfen.
	 *
	 * @param array  $block_ids Block-IDs (Duplikate erlaubt: je Eintrag ein Event).
	 * @param string $event     Ereignis (Standard impression).
	 * @return int Anzahl verbuchter Events.
	 */
	public static function record_many( $block_ids, $event = 'impression' ) {
		$recorded = 0;
		foreach ( (array) $block_ids as $bid ) {
			$bid = absint( $bid );
			if ( ! $bid || ! Adjet_Data::get_block( $bid ) ) {
				continue;
			}
			self::record( $bid, $event );
			$recorded++;
		}
		return $recorded;
	}

	/**
	 * Object-Cache-Gruppe für aggregierte Statistikwerte.
	 *
	 * Invalidierung läuft seit 2.0.0 über reine TTL (300 s) statt einer
	 * Cache-Version, die bei jedem Write hochgezählt wurde: ein wp_cache_incr
	 * je Tracking-Event kostete mehr, als die Frische wert war – die
	 * Admin-Ansicht darf 5 Minuten hinterherlaufen.
	 */
	const CACHE_GROUP = 'adjet_stats';

	/**
	 * Ein Event in der Tagesaggregation hochzählen.
	 *
	 * @param int    $block_id Block-ID.
	 * @param string $event    impression|click.
	 */
	public static function record( $block_id, $event ) {
		global $wpdb;
		$table = self::table();
		$date  = current_time( 'Y-m-d' );

		// Upsert auf (block_id, event, stat_date). Eigene Tabelle → Direct Query ist hier notwendig.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'INSERT INTO %i (block_id, event, stat_date, hits) VALUES (%d, %s, %s, 1)
				 ON DUPLICATE KEY UPDATE hits = hits + 1',
				$table,
				$block_id,
				$event,
				$date
			)
		);
	}

	/**
	 * First day of a period, as the site's local date.
	 *
	 * "Last 30 days" means today plus the 29 days before it, so a period is
	 * $days days long INCLUDING today - that is what the period switcher, the
	 * column headings and the chart legend promise. The formula lives here
	 * because totals() and daily_series() have to cover exactly the same days:
	 * they each carried their own copy, the copies drifted apart, and the sum
	 * ended up one day wider than the curve right next to it.
	 *
	 * @param int      $days Number of days, today included.
	 * @param int|null $now  Timestamp in site local time (defaults to now).
	 * @return string Y-m-d
	 */
	public static function window_start( $days, $now = null ) {
		$days = max( 1, (int) $days );
		if ( null === $now ) {
			$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		}

		return gmdate( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days', $now ) );
	}

	/**
	 * Aggregierte Summen je Block über einen Zeitraum (mit Object-Cache).
	 *
	 * @param int $days Tage rückwärts (0 = gesamt).
	 * @return array block_id => array( 'impression' => int, 'click' => int )
	 */
	public static function totals( $days = 30 ) {
		global $wpdb;
		$table = self::table();
		$days  = (int) $days;

		$cache_key = 'totals_' . $days;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		if ( $days > 0 ) {
			// Closed on both ends, exactly like the day loop in daily_series():
			// the curve simply ignores rows dated in the future, the sum used to
			// count them.
			$now   = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
			$since = self::window_start( $days, $now );
			$until = gmdate( 'Y-m-d', $now );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT block_id, event, SUM(hits) AS total FROM %i WHERE stat_date >= %s AND stat_date <= %s GROUP BY block_id, event',
					$table,
					$since,
					$until
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT block_id, event, SUM(hits) AS total FROM %i GROUP BY block_id, event',
					$table
				),
				ARRAY_A
			);
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$bid = (int) $row['block_id'];
			if ( ! isset( $out[ $bid ] ) ) {
				$out[ $bid ] = array(
					'impression' => 0,
					'click'      => 0,
				);
			}
			$out[ $bid ][ $row['event'] ] = (int) $row['total'];
		}

		wp_cache_set( $cache_key, $out, self::CACHE_GROUP, 300 );
		return $out;
	}

	/**
	 * Summen je Block in einem Datumsbereich (Grenzen inklusive).
	 *
	 * @param string $from Startdatum Y-m-d.
	 * @param string $to   Enddatum Y-m-d.
	 * @return array block_id => array( 'impression' => int, 'click' => int )
	 */
	public static function totals_between( $from, $to ) {
		global $wpdb;

		return self::shape_rows(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT block_id, event, SUM(hits) AS total FROM %i WHERE stat_date >= %s AND stat_date <= %s GROUP BY block_id, event',
					self::table(),
					$from,
					$to
				),
				ARRAY_A
			)
		);
	}

	/**
	 * Abfragezeilen in block_id => Ereigniszähler umformen.
	 *
	 * Getrennt von der Abfrage, damit die Auswertung ohne Datenbank prüfbar ist.
	 *
	 * @param array $rows Zeilen mit block_id, event, total.
	 * @return array block_id => array( 'impression' => int, 'click' => int )
	 */
	public static function shape_rows( $rows ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$bid = (int) $row['block_id'];
			if ( ! isset( $out[ $bid ] ) ) {
				$out[ $bid ] = array(
					'impression' => 0,
					'click'      => 0,
				);
			}
			$out[ $bid ][ $row['event'] ] = (int) $row['total'];
		}
		return $out;
	}

	/**
	 * Klickrate in Prozent, kaufmännisch gerundet.
	 *
	 * Clicks without a single impression have no rate. Printing 0.00 % there
	 * claims the ad was seen and ignored, when in truth the impression beacon
	 * never arrived - a blocker, a cache, a click from an older period. Nothing
	 * out of nothing stays 0, that one is honest.
	 *
	 * @param int $clicks      Klicks.
	 * @param int $impressions Impressionen.
	 * @return float|int|null Percent, or null when there is no rate to report.
	 */
	public static function ctr( $clicks, $impressions ) {
		$impressions = (int) $impressions;
		if ( $impressions > 0 ) {
			return round( (int) $clicks / $impressions * 100, 2 );
		}

		return (int) $clicks > 0 ? null : 0;
	}

	/**
	 * Die vier Datumsgrenzen des Wochenvergleichs.
	 *
	 * Diese Woche läuft von Montag bis heute. Verglichen wird gegen die GLEICHE
	 * Wochentagsspanne der Vorwoche (Mo–Mi gegen Mo–Mi), nicht gegen die volle
	 * Vorwoche – sonst stünde am Montagvormittag ein Einbruch von 90 % da, der
	 * keiner ist.
	 *
	 * @param int $now Zeitstempel (Ortszeit der Site).
	 * @return array{from:string,to:string,prev_from:string,prev_to:string,days:int}
	 */
	public static function week_span( $now ) {
		$weekday  = (int) gmdate( 'N', $now ); // 1 = Montag.
		$start_ts = strtotime( '-' . ( $weekday - 1 ) . ' days', $now );

		return array(
			'from'      => gmdate( 'Y-m-d', $start_ts ),
			'to'        => gmdate( 'Y-m-d', $now ),
			'prev_from' => gmdate( 'Y-m-d', strtotime( '-7 days', $start_ts ) ),
			'prev_to'   => gmdate( 'Y-m-d', strtotime( '-7 days', $now ) ),
			'days'      => $weekday,
		);
	}

	/**
	 * Impressionen und Klicks über eine Blockliste aufsummieren.
	 *
	 * @param array $totals  Ergebnis von totals_between().
	 * @param array $exclude Block-IDs, die nicht in die Summe gehören
	 *                       (System-Blöcke wie der Consent-Banner: seine
	 *                       seitenweiten Zahlen würden jede Summe dominieren
	 *                       und bedeuten etwas anderes als Anzeigen-Klicks).
	 * @return array{impressions:int,clicks:int}
	 */
	public static function sum( $totals, $exclude = array() ) {
		$impressions = 0;
		$clicks      = 0;
		$exclude     = array_map( 'intval', (array) $exclude );
		foreach ( (array) $totals as $bid => $row ) {
			if ( in_array( (int) $bid, $exclude, true ) ) {
				continue;
			}
			$impressions += isset( $row['impression'] ) ? (int) $row['impression'] : 0;
			$clicks      += isset( $row['click'] ) ? (int) $row['click'] : 0;
		}
		return array(
			'impressions' => $impressions,
			'clicks'      => $clicks,
		);
	}

	/**
	 * Stärkster Block eines Zeitraums: beste CTR, aber erst ab genug Impressionen.
	 *
	 * Unter der Schwelle wirkt eine Bestenliste albern (ein Klick auf drei
	 * Impressionen sind 33 % und heißt gar nichts).
	 *
	 * The statistics table keeps the rows of deleted blocks - on purpose, their
	 * IDs are never handed out again. A deleted block must not win anything
	 * though: the admin looks its ID up in the block list, does not find it, and
	 * the whole "top block" line silently disappears while the real winner sits
	 * one row below. Pass the IDs that still exist and only those compete.
	 *
	 * @param array      $totals Ergebnis von totals_between().
	 * @param int        $min    Mindest-Impressionen.
	 * @param array|null $known  Existing block IDs, null = no filter.
	 * @return int Block-ID oder 0.
	 */
	public static function top_block( $totals, $min = 100, $known = null ) {
		$best     = 0;
		$best_ctr = -1.0;
		foreach ( (array) $totals as $bid => $row ) {
			if ( is_array( $known ) && ! in_array( (int) $bid, $known, true ) ) {
				continue;
			}
			$impr = isset( $row['impression'] ) ? (int) $row['impression'] : 0;
			if ( $impr < $min ) {
				continue;
			}
			$ctr = (float) self::ctr( isset( $row['click'] ) ? (int) $row['click'] : 0, $impr );
			if ( $ctr > $best_ctr ) {
				$best_ctr = $ctr;
				$best     = (int) $bid;
			}
		}
		return $best;
	}

	/**
	 * Kennzahlen der laufenden Woche (Montag bis heute) mit ehrlichem Vergleich.
	 *
	 * Ergebnis liegt in einem kurzen Transient: die Zahlen sollen sich am
	 * selben Tag noch bewegen, aber nicht jeder Seitenaufruf soll aggregieren.
	 *
	 * @return array
	 */
	public static function week_summary() {
		$cached = get_transient( 'adjet_week_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$span   = self::week_span( current_time( 'timestamp' ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$blocks = self::totals_between( $span['from'], $span['to'] );
		// System blocks (consent banner) stay out of the sums AND out of the
		// top block race: their site-wide numbers are decisions, not clicks.
		$stored = Adjet_Data::get_blocks();
		$system = adjet_system_block_ids( $stored );
		$this_w = self::sum( $blocks, $system );
		$prev_w = self::sum( self::totals_between( $span['prev_from'], $span['prev_to'] ), $system );
		$known  = array_diff( array_map( 'intval', array_column( $stored, 'id' ) ), $system );

		$out = array(
			'days'             => $span['days'],
			'impressions'      => $this_w['impressions'],
			'clicks'           => $this_w['clicks'],
			'prev_impressions' => $prev_w['impressions'],
			'prev_clicks'      => $prev_w['clicks'],
			'blocks'           => $blocks,
			'top_block'        => self::top_block( $blocks, 100, array_values( $known ) ),
		);

		set_transient( 'adjet_week_stats', $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Veränderung in Prozent, gerundet. Ohne Vorwochenbasis gibt es keine Zahl.
	 *
	 * @param int $current  Aktueller Wert.
	 * @param int $previous Vergleichswert.
	 * @return float|null Prozent oder null (kein sinnvoller Vergleich).
	 */
	public static function change_percent( $current, $previous ) {
		$previous = (int) $previous;
		if ( $previous <= 0 ) {
			return null;
		}
		return round( ( ( (int) $current - $previous ) / $previous ) * 100, 1 );
	}

	/**
	 * Direction of a change: up, down or neither.
	 *
	 * Three states, not two. A drop of 0.04 percent rounds to -0.0, and -0.0 is
	 * greater than or equal to zero, so the week card used to show a green
	 * upwards arrow for a decline. Anything that reads as 0.0 on screen is
	 * neither up nor down.
	 *
	 * @param float|null $change Result of change_percent().
	 * @return string up|down|flat
	 */
	public static function change_direction( $change ) {
		$change = (float) $change;
		if ( 0.0 === $change ) {
			return 'flat';
		}

		return $change > 0 ? 'up' : 'down';
	}

	/**
	 * Tagesreihe (Impressionen/Klicks je Tag) über die letzten N Tage, lückenlos.
	 *
	 * @param int $days Anzahl Tage (inkl. heute).
	 * @return array{labels:string[],impressions:int[],clicks:int[]}
	 */
	public static function daily_series( $days = 30 ) {
		global $wpdb;
		$table = self::table();
		$days  = max( 1, (int) $days );

		$cache_key = 'series_' . $days;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		$since = self::window_start( $days );
		// Anchored on midnight UTC, so the day loop below counts calendar days
		// and cannot slip an hour across a daylight saving change.
		$start = strtotime( $since . ' 00:00:00 UTC' );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT stat_date, event, SUM(hits) AS total FROM %i WHERE stat_date >= %s GROUP BY stat_date, event',
				$table,
				$since
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$d = $row['stat_date'];
			if ( ! isset( $map[ $d ] ) ) {
				$map[ $d ] = array(
					'impression' => 0,
					'click'      => 0,
				);
			}
			$map[ $d ][ $row['event'] ] = (int) $row['total'];
		}

		$labels      = array();
		$impressions = array();
		$clicks      = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$d             = gmdate( 'Y-m-d', strtotime( "+{$i} days", $start ) );
			$labels[]      = $d;
			$impressions[] = isset( $map[ $d ]['impression'] ) ? (int) $map[ $d ]['impression'] : 0;
			$clicks[]      = isset( $map[ $d ]['click'] ) ? (int) $map[ $d ]['click'] : 0;
		}

		$out = array(
			'labels'      => $labels,
			'impressions' => $impressions,
			'clicks'      => $clicks,
		);
		wp_cache_set( $cache_key, $out, self::CACHE_GROUP, 300 );
		return $out;
	}
}
