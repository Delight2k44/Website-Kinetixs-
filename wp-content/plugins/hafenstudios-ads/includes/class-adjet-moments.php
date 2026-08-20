<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Momente: genau EINE kleine Karte oberhalb des Inhalts der Plugin-Seiten.
 *
 * Drei Sorten, in dieser Rangfolge: Erfolg (Meilenstein aus der lokalen
 * Statistik) > Bewertungs-Bitte > Schon-gewusst. Nie gestapelt, nie global,
 * jede einzeln wegklickbar. Der Zustand steht in einer Option (id => Zeitstempel).
 */
class Adjet_Moments {

	/**
	 * Option mit dem Zustand aller Momente (id => Unix-Zeitstempel).
	 */
	const OPTION = 'adjet_moments';

	/**
	 * Option mit dem Installationszeitpunkt (Unix-Zeitstempel).
	 */
	const INSTALLED_OPTION = 'adjet_installed_at';

	/**
	 * Transient mit den Gesamtzählern (einmal täglich, nicht je Seitenaufruf).
	 */
	const TOTALS_TRANSIENT = 'adjet_moment_totals';

	/**
	 * Impressions-Meilensteine, absteigend geprüft.
	 *
	 * @var array<string,int>
	 */
	const MILESTONES = array(
		'impr_100k'        => 100000,
		'impr_10k'         => 10000,
		'impr_1k'          => 1000,
		'first_impression' => 1,
	);

	/**
	 * Reihenfolge der Schon-gewusst-Karten. 'ai' steht bewusst vorn und
	 * erscheint nur, solange kein Claude-Key hinterlegt ist (ai_ready).
	 *
	 * @var string[]
	 */
	const TIPS = array( 'ai', 'consent', 'lazy', 'rotation', 'schedule', 'duplicate', 'rest' );

	/**
	 * Abstand zwischen zwei Schon-gewusst-Karten.
	 */
	const TIP_INTERVAL = 604800; // 7 Tage.

	/**
	 * Welcher Moment ist dran? Reine Funktion, damit sie testbar bleibt.
	 *
	 * @param array $state Zustand (id => Zeitstempel).
	 * @param array $ctx   Kontext: impressions, clicks, days_installed, active_blocks, has_blocks, now.
	 * @return string Moment-ID oder '' (kein Moment).
	 */
	public static function pick( $state, $ctx ) {
		$impressions = isset( $ctx['impressions'] ) ? (int) $ctx['impressions'] : 0;
		$clicks      = isset( $ctx['clicks'] ) ? (int) $ctx['clicks'] : 0;

		// 1. Erfolgs-Momente. Höchster erreichter, noch nicht gezeigter Meilenstein gewinnt.
		foreach ( self::MILESTONES as $id => $min ) {
			if ( $impressions >= $min && ! isset( $state[ $id ] ) ) {
				return $id;
			}
		}
		if ( $clicks >= 1 && ! isset( $state['first_click'] ) ) {
			return 'first_click';
		}

		// 2. Bewertungs-Moment. Nach einem reinen X darf er genau einmal wiederkommen.
		if ( ! isset( $state['rate_done'] ) ) {
			$active = isset( $ctx['active_blocks'] ) ? (int) $ctx['active_blocks'] : 0;
			$days   = isset( $ctx['days_installed'] ) ? (int) $ctx['days_installed'] : 0;
			if ( ! isset( $state['rate'] ) && ( $impressions >= 1000 || ( $days >= 14 && $active >= 1 ) ) ) {
				return 'rate';
			}
			if ( isset( $state['rate'] ) && ! isset( $state['rate_2'] ) && $impressions >= 10000 ) {
				return 'rate_2';
			}
		}

		// 2b. Split-Test-Momente (S3). A test that is ready to be judged is
		// bigger news than the invitation to start one; both appear once.
		if ( ! isset( $state['split_ready'] ) && ! empty( $ctx['split_ready'] ) ) {
			return 'split_ready';
		}
		if ( ! isset( $state['split_go'] ) && ! empty( $ctx['split_candidate'] ) ) {
			return 'split_go';
		}

		// 3. Schon-gewusst. Erst wenn es überhaupt Blöcke gibt (sonst führt das Onboarding),
		// und höchstens eine Karte pro Woche.
		if ( empty( $ctx['has_blocks'] ) ) {
			return '';
		}
		$now  = isset( $ctx['now'] ) ? (int) $ctx['now'] : time();
		$last = isset( $state['tip_last'] ) ? (int) $state['tip_last'] : 0;
		if ( $now - $last < self::TIP_INTERVAL ) {
			return '';
		}
		foreach ( self::TIPS as $tip ) {
			// Die KI-Karte wirbt fürs Einrichten - mit hinterlegtem Key wäre
			// sie nur Rauschen, also überspringen statt verbrauchen.
			if ( 'ai' === $tip && ! empty( $ctx['ai_ready'] ) ) {
				continue;
			}
			if ( ! isset( $state[ 'tip_' . $tip ] ) ) {
				return 'tip_' . $tip;
			}
		}

		return '';
	}

	/**
	 * Zustand aller Momente lesen.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Einen Moment als erledigt verbuchen.
	 *
	 * @param string|string[] $ids Moment-ID(s).
	 */
	public static function mark( $ids ) {
		$state = self::state();
		foreach ( (array) $ids as $id ) {
			$state[ $id ] = time();
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Installationszeitpunkt (setzt ihn rückwirkend auf jetzt, falls er fehlt).
	 *
	 * @return int Unix-Zeitstempel.
	 */
	public static function installed_at() {
		$ts = (int) get_option( self::INSTALLED_OPTION, 0 );
		if ( ! $ts ) {
			$ts = time();
			update_option( self::INSTALLED_OPTION, $ts, false );
		}
		return $ts;
	}

	/**
	 * Kontext für pick(): Gesamtzähler, Alter der Installation, Blockzahlen.
	 *
	 * Die Gesamtzähler kommen aus einem Tages-Transient – Meilensteine müssen
	 * nicht auf die Minute genau feuern, aber jeder Seitenaufruf soll billig sein.
	 *
	 * @return array
	 */
	public static function context() {
		$totals = get_transient( self::TOTALS_TRANSIENT );
		if ( ! is_array( $totals ) ) {
			$totals = array(
				'impressions' => 0,
				'clicks'      => 0,
			);
			foreach ( Adjet_Stats::totals( 0 ) as $row ) {
				$totals['impressions'] += isset( $row['impression'] ) ? (int) $row['impression'] : 0;
				$totals['clicks']      += isset( $row['click'] ) ? (int) $row['click'] : 0;
			}
			set_transient( self::TOTALS_TRANSIENT, $totals, DAY_IN_SECONDS );
		}

		$blocks = Adjet_Data::get_blocks();

		return array(
			'impressions'     => (int) $totals['impressions'],
			'clicks'          => (int) $totals['clicks'],
			'days_installed'  => (int) floor( ( time() - self::installed_at() ) / DAY_IN_SECONDS ),
			'active_blocks'   => count( array_filter( $blocks, static function ( $block ) {
				return ! empty( $block['enabled'] );
			} ) ),
			'has_blocks'      => ! empty( $blocks ),
			'ai_ready'        => Adjet_AI::is_configured(),
			'now'             => time(),
			'split_candidate' => self::split_candidate( $blocks ),
			'split_ready'     => self::split_ready(),
		);
	}

	/**
	 * First placement carrying two or more active, ungrouped ad blocks: the
	 * invitation to let them compete. Pure over the block list.
	 *
	 * Manual blocks only rotate through [adjet_ad_group], and a consent
	 * banner competes with nobody, so both stay out.
	 *
	 * @param array $blocks Blocks.
	 * @return string Placement or ''.
	 */
	public static function split_candidate( $blocks ) {
		$per = array();
		foreach ( (array) $blocks as $block ) {
			if ( empty( $block['enabled'] ) || adjet_is_system_block( $block ) ) {
				continue;
			}
			if ( 'manual' === $block['placement'] || '' !== $block['group'] ) {
				continue;
			}
			$p         = $block['placement'];
			$per[ $p ] = isset( $per[ $p ] ) ? $per[ $p ] + 1 : 1;
			if ( $per[ $p ] >= 2 ) {
				return $p;
			}
		}
		return '';
	}

	/**
	 * Is the evaluated test data-satisfied with a variant ahead?
	 *
	 * @return array Empty, or group, leading variant name and gap.
	 */
	private static function split_ready() {
		$groups = Adjet_SplitTest::groups();
		$sel    = Adjet_SplitTest::selected_group( $groups );
		if ( '' === $sel ) {
			return array();
		}
		$analysis = Adjet_SplitTest::analyze( $groups[ $sel ], 30, $sel );
		if ( ! empty( $analysis['consent'] ) || ! $analysis['leader'] || Adjet_SplitTest::data_progress( $analysis['variants'] ) < 1.0 ) {
			return array();
		}
		foreach ( $analysis['variants'] as $variant ) {
			if ( (int) $variant['id'] === (int) $analysis['leader'] ) {
				return array(
					'group' => $sel,
					'name'  => $variant['name'],
					'gap'   => (float) $analysis['gap'],
				);
			}
		}
		return array();
	}

	/**
	 * Karten-Inhalt zu einer Moment-ID.
	 *
	 * @param string $id      Moment-ID.
	 * @param array  $ctx     Kontext (für Zahlen im Text).
	 * @return array{title:string,text:string,actions:array}|null
	 */
	public static function card( $id, $ctx ) {
		$impressions = isset( $ctx['impressions'] ) ? (int) $ctx['impressions'] : 0;
		// ?rate=5 waehlt die fuenf Sterne im Formular vor, getippt werden muss nur
		// noch der Text. Es ist eine Vorauswahl, kein Zwang - wer anders bewerten
		// will, klickt einfach einen anderen Stern. Bewusst KEINE Weiche, die
		// schlechte Bewertungen auf ein Support-Formular umleitet: das waere
		// Review-Gating und verstoesst gegen die Verzeichnis-Richtlinien.
		$review_url  = 'https://wordpress.org/support/plugin/hafenstudios-ads/reviews/?rate=5#new-post';

		switch ( $id ) {
			case 'first_impression':
				return array(
					'title'   => __( 'Your first ad is live.', 'hafenstudios-ads' ),
					'text'    => __( 'An ad block was delivered to a visitor for the first time. From here on, impressions and clicks show up in your statistics.', 'hafenstudios-ads' ),
					'actions' => array(
						array(
							'label' => __( 'Open statistics', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-stats' ),
						),
					),
				);

			case 'impr_1k':
			case 'impr_10k':
			case 'impr_100k':
				return array(
					'title'   => sprintf(
						/* translators: %s: number of impressions, formatted */
						__( '%s impressions delivered.', 'hafenstudios-ads' ),
						number_format_i18n( self::MILESTONES[ $id ] )
					),
					'text'    => __( 'Counted locally in your own database, nothing left your site.', 'hafenstudios-ads' ),
					'actions' => array(
						array(
							'label' => __( 'Open statistics', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-stats' ),
						),
					),
				);

			case 'first_click':
				return array(
					'title'   => __( 'Someone clicked your ad.', 'hafenstudios-ads' ),
					'text'    => __( 'The first click is recorded. The statistics page shows the click-through rate per ad block.', 'hafenstudios-ads' ),
					'actions' => array(
						array(
							'label' => __( 'Open statistics', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-stats' ),
						),
					),
				);

			case 'split_go':
				$placement = isset( $ctx['split_candidate'] ) ? (string) $ctx['split_candidate'] : '';
				return array(
					'title'   => __( 'Two ads share one placement. Let them compete.', 'hafenstudios-ads' ),
					'text'    => __( 'Active blocks sit on the same placement without a rotation group. One click groups them: they take turns with your visitors, the statistics count per variant, and the split test page shows who is ahead.', 'hafenstudios-ads' ),
					'actions' => array(
						array(
							'label' => __( 'Start the split test', 'hafenstudios-ads' ),
							'url'   => wp_nonce_url(
								add_query_arg(
									array(
										'page'      => 'adjet-splittests',
										'action'    => 'form_group',
										'placement' => $placement,
									),
									admin_url( 'admin.php' )
								),
								'adjet_form_group_' . $placement
							),
						),
						array(
							'label' => __( 'Open the split tests', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-splittests' ),
						),
					),
				);

			case 'split_ready':
				$ready = isset( $ctx['split_ready'] ) ? (array) $ctx['split_ready'] : array();
				if ( empty( $ready['group'] ) ) {
					return null;
				}
				return array(
					'title'   => __( 'Your split test has collected enough data.', 'hafenstudios-ads' ),
					'text'    => sprintf(
						/* translators: 1: test group name, 2: name of the leading variant, 3: lead in percentage points */
						__( 'In the test "%1$s", "%2$s" is ahead by %3$s percentage points. The Pro autopilot would now check whether that lead is solid, promote the winner and start the next test with a fresh AI variant.', 'hafenstudios-ads' ),
						$ready['group'],
						isset( $ready['name'] ) ? $ready['name'] : '',
						number_format_i18n( isset( $ready['gap'] ) ? $ready['gap'] : 0, 2 )
					),
					'actions' => array(
						array(
							'label' => __( 'Open the test', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-splittests' ),
						),
						array(
							'label' => __( 'What Pro would do', 'hafenstudios-ads' ),
							'url'   => admin_url( 'admin.php?page=adjet-upgrade' ),
						),
					),
				);

			case 'rate':
			case 'rate_2':
				return array(
					'title'   => __( 'Enjoying Hafenstudios Ads?', 'hafenstudios-ads' ),
					'text'    => $impressions >= 1000
						? sprintf(
							/* translators: %s: number of impressions, formatted */
							__( 'Your ads have been shown %s times. A short review helps other site owners find the plugin.', 'hafenstudios-ads' ),
							number_format_i18n( $impressions )
						)
						: __( 'A short review helps other site owners find the plugin.', 'hafenstudios-ads' ),
					'actions' => array(
						array(
							'label'    => __( 'Rate the plugin ★', 'hafenstudios-ads' ),
							'url'      => $review_url,
							'external' => true,
						),
						array(
							'label'   => __( 'I already did', 'hafenstudios-ads' ),
							'dismiss' => 'rate_done',
						),
					),
				);
		}

		$tips = self::tips();
		if ( isset( $tips[ $id ] ) ) {
			return $tips[ $id ];
		}
		return null;
	}

	/**
	 * Katalog der Schon-gewusst-Karten (fest im Code, je ein Satz und ein Ziel).
	 *
	 * @return array
	 */
	private static function tips() {
		$blocks_url   = admin_url( 'admin.php?page=adjet-ads' );
		$settings_url = admin_url( 'admin.php?page=adjet-settings' );
		$open         = __( 'Show me', 'hafenstudios-ads' );

		return array(
			'tip_ai'        => array(
				'title'   => __( 'Did you know? The AI can draft your ad copy.', 'hafenstudios-ads' ),
				'text'    => __( 'Add your own Claude API key and the assistant fills titles, copy and buttons as editable suggestions. One click, one request, never automatic.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label' => __( 'Set it up', 'hafenstudios-ads' ),
						'url'   => $settings_url . '#adjet-ai',
					),
					array(
						'label'    => __( 'Manual', 'hafenstudios-ads' ),
						'url'      => adjet_manual_url(),
						'external' => true,
					),
				),
			),
			'tip_consent'   => array(
				'title'   => __( 'Did you know? Ads can wait for consent.', 'hafenstudios-ads' ),
				'text'    => __( 'Name your consent cookie in the settings, then tick "Serve only after cookie consent" on any ad block.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label' => $open,
						'url'   => $settings_url . '#adjet-consent',
					),
					array(
						'label'    => __( 'Manual', 'hafenstudios-ads' ),
						'url'      => adjet_manual_url(),
						'external' => true,
					),
				),
			),
			'tip_lazy'      => array(
				'title'   => __( 'Did you know? Ads can load late.', 'hafenstudios-ads' ),
				'text'    => __( 'Lazy loading under "Advanced" keeps an ad out of the initial page load until it scrolls into view.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label'    => __( 'Manual', 'hafenstudios-ads' ),
						'url'      => adjet_manual_url(),
						'external' => true,
					),
				),
			),
			'tip_rotation'  => array(
				'title'   => __( 'Did you know? Ads can rotate by weight.', 'hafenstudios-ads' ),
				'text'    => __( 'Give several blocks the same group name and a weight, then place them with [adjet_ad_group name="header"].', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label'    => __( 'Manual', 'hafenstudios-ads' ),
						'url'      => adjet_manual_url(),
						'external' => true,
					),
				),
			),
			'tip_schedule'  => array(
				'title'   => __( 'Did you know? Ads can run on a schedule.', 'hafenstudios-ads' ),
				'text'    => __( 'Set a start and end time on an ad block and the campaign switches itself on and off.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label' => $open,
						'url'   => $blocks_url,
					),
				),
			),
			'tip_duplicate' => array(
				'title'   => __( 'Did you know? Ads can be duplicated and paused.', 'hafenstudios-ads' ),
				'text'    => __( 'The icons in the ad block list copy a block as a draft or pause it without deleting anything.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label' => $open,
						'url'   => $blocks_url,
					),
				),
			),
			'tip_rest'      => array(
				'title'   => __( 'Did you know? There is a REST API.', 'hafenstudios-ads' ),
				'text'    => __( 'The adjet/v1 namespace serves ad blocks, statistics and settings; authenticate with an application password.', 'hafenstudios-ads' ),
				'actions' => array(
					array(
						'label'    => __( 'Manual', 'hafenstudios-ads' ),
						'url'      => adjet_manual_url(),
						'external' => true,
					),
				),
			),
		);
	}

	/**
	 * Den fälligen Moment ausgeben (oder nichts). Genau eine Karte je Seite.
	 */
	public static function render() {
		if ( ! adjet_current_user_can() ) {
			return;
		}

		$ctx  = self::context();
		$id   = self::pick( self::state(), $ctx );
		$card = $id ? self::card( $id, $ctx ) : null;
		if ( ! $card ) {
			return;
		}

		// Erfolgs-Momente gelten mit dem Zeigen als erledigt. Beim Zeigen eines
		// Meilensteins gelten auch alle kleineren als abgehakt, sonst käme beim
		// nächsten Aufruf die schwächere Karte hinterher.
		if ( isset( self::MILESTONES[ $id ] ) ) {
			$reached = array();
			foreach ( self::MILESTONES as $mid => $min ) {
				if ( $ctx['impressions'] >= $min ) {
					$reached[] = $mid;
				}
			}
			self::mark( $reached );
		} elseif ( 'first_click' === $id ) {
			self::mark( 'first_click' );
		}

		$dismiss_url = static function ( $target ) use ( $id ) {
			return wp_nonce_url(
				add_query_arg(
					array(
						'adjet_dismiss' => $id,
						'adjet_as'      => $target,
					)
				),
				'adjet_dismiss_moment_' . $id
			);
		};
		?>
		<div class="adjet-moment" role="status">
			<span class="adjet-moment-mascot" aria-hidden="true"><img src="<?php echo esc_url( ADJET_PLUGIN_URL . 'admin/assets/hans.webp' ); ?>" alt="" width="44" height="44" decoding="async"></span>
			<div class="adjet-moment-body">
				<strong><?php echo esc_html( $card['title'] ); ?></strong>
				<span><?php echo esc_html( $card['text'] ); ?></span>
				<?php if ( ! empty( $card['actions'] ) ) : ?>
					<p class="adjet-moment-actions">
						<?php foreach ( array_slice( $card['actions'], 0, 2 ) as $action ) : ?>
							<?php if ( isset( $action['dismiss'] ) ) : ?>
								<a class="adjet-moment-link" href="<?php echo esc_url( $dismiss_url( $action['dismiss'] ) ); ?>"><?php echo esc_html( $action['label'] ); ?></a>
							<?php elseif ( ! empty( $action['external'] ) ) : ?>
								<a class="adjet-moment-link" href="<?php echo esc_url( $action['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $action['label'] ); ?> <span aria-hidden="true">↗</span></a>
							<?php else : ?>
								<a class="adjet-moment-link" href="<?php echo esc_url( $action['url'] ); ?>"><?php echo esc_html( $action['label'] ); ?></a>
							<?php endif; ?>
						<?php endforeach; ?>
					</p>
				<?php endif; ?>
			</div>
			<a class="adjet-moment-close" href="<?php echo esc_url( $dismiss_url( $id ) ); ?>" aria-label="<?php esc_attr_e( 'Dismiss', 'hafenstudios-ads' ); ?>" title="<?php esc_attr_e( 'Dismiss', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-no-alt"></span></a>
		</div>
		<?php
	}

	/**
	 * Einen Moment wegklicken. Wird aus der Admin-Aktionsroute aufgerufen
	 * (Nonce und Capability sind dort geprüft).
	 *
	 * @param string $id     Moment-ID, die angezeigt wurde.
	 * @param string $target Zu verbuchende ID (X = die Karte selbst, sonst z. B. rate_done).
	 */
	public static function dismiss( $id, $target ) {
		$now          = time();
		$state        = self::state();
		$state[ $id ] = $now;

		// „Ich habe schon" beendet die Bitte endgültig – ebenso das X in der Wiederholung.
		if ( 'rate_done' === $target || 'rate_2' === $id ) {
			$state['rate_done'] = $now;
		}
		// Nach einer Schon-gewusst-Karte ist eine Woche Ruhe.
		if ( 0 === strpos( $id, 'tip_' ) ) {
			$state['tip_last'] = $now;
		}

		update_option( self::OPTION, $state, false );
	}
}
