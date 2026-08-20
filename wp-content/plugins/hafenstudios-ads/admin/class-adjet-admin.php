<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin-Oberfläche zur Verwaltung der Ad-Blöcke.
 */
class Adjet_Admin {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_Admin|null
	 */
	private static $instance = null;

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Konstruktor.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_adjet_ai_suggest', array( $this, 'ajax_ai_suggest' ) );
		add_action( 'wp_ajax_adjet_ai_test', array( $this, 'ajax_ai_test' ) );
		add_action( 'wp_ajax_adjet_ai_alt', array( $this, 'ajax_ai_alt' ) );
		add_action( 'wp_ajax_adjet_ai_stats', array( $this, 'ajax_ai_stats' ) );
	}

	/**
	 * Menüpunkt registrieren.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Hafenstudios Ads', 'hafenstudios-ads' ),
			__( 'Hafenstudios Ads', 'hafenstudios-ads' ),
			'manage_adjet',
			'adjet-ads',
			array( $this, 'render_page' ),
			'dashicons-megaphone',
			81
		);
		add_submenu_page( 'adjet-ads', __( 'Ad Blocks', 'hafenstudios-ads' ), __( 'Ad Blocks', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-ads', array( $this, 'render_page' ) );
		add_submenu_page( 'adjet-ads', __( 'Templates', 'hafenstudios-ads' ), __( 'Templates', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-templates', array( $this, 'render_templates_page' ) );
		add_submenu_page( 'adjet-ads', __( 'Statistics', 'hafenstudios-ads' ), __( 'Statistics', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-stats', array( $this, 'render_stats_page' ) );
		// Always registered, also without a single rotation group: the empty
		// page is where you learn how to start a test. Hiding the entry until
		// a group exists would hide the feature from everyone who has not
		// found the group field yet.
		add_submenu_page( 'adjet-ads', __( 'Split-Tests', 'hafenstudios-ads' ), __( 'Split-Tests', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-splittests', array( $this, 'render_splittest_page' ) );
		add_submenu_page( 'adjet-ads', __( 'Settings', 'hafenstudios-ads' ), __( 'Settings', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-settings', array( $this, 'render_settings_page' ) );
		add_submenu_page( 'adjet-ads', __( 'Import / Export', 'hafenstudios-ads' ), __( 'Import / Export', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-tools', array( $this, 'render_tools_page' ) );

		if ( ! Adjet_Features::is_pro() ) {
			add_submenu_page( 'adjet-ads', __( 'Upgrade to Pro', 'hafenstudios-ads' ), __( 'Upgrade to Pro', 'hafenstudios-ads' ), 'manage_adjet', 'adjet-upgrade', array( $this, 'render_upgrade_page' ) );
		}
	}

	/**
	 * Assets nur auf der Plugin-Seite laden.
	 *
	 * @param string $hook Aktueller Admin-Hook.
	 */
	public function enqueue_assets( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $page, array( 'adjet-ads', 'adjet-templates', 'adjet-stats', 'adjet-splittests', 'adjet-settings', 'adjet-tools', 'adjet-upgrade' ), true ) ) {
			return;
		}

		wp_enqueue_style( 'adjet-admin', ADJET_PLUGIN_URL . 'admin/css/admin.css', array(), ADJET_VERSION );

		$code_editor = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		if ( false !== $code_editor ) {
			wp_enqueue_script( 'wp-theme-plugin-editor' );
			wp_enqueue_style( 'wp-codemirror' );
		}

		wp_enqueue_script( 'adjet-admin', ADJET_PLUGIN_URL . 'admin/js/admin.js', array( 'jquery' ), ADJET_VERSION, true );
		wp_localize_script(
			'adjet-admin',
			'ADJET_ADMIN',
			array(
				'confirmDelete' => __( 'Really delete this ad block?', 'hafenstudios-ads' ),
				'copied'        => __( 'Copied ✓', 'hafenstudios-ads' ),
				'codeEditor'    => $code_editor,
				'defaultAdsenseClient' => Adjet_Data::get_settings()['adsense_client'],
				'adsensePreview' => __( 'The AdSense ad is generated from your Publisher ID and ad unit ID.', 'hafenstudios-ads' ),
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'aiNonce'       => wp_create_nonce( 'adjet_ai_suggest' ),
				'aiTestNonce'   => wp_create_nonce( 'adjet_ai_test' ),
				'aiAltNonce'    => wp_create_nonce( 'adjet_ai_alt' ),
				'aiStatsNonce'  => wp_create_nonce( 'adjet_ai_stats' ),
				'aiThinking'    => __( 'The AI is thinking …', 'hafenstudios-ads' ),
				'aiError'       => __( 'AI suggestion failed.', 'hafenstudios-ads' ),
			)
		);
	}

	/**
	 * POST/GET-Aktionen (Speichern, Löschen) verarbeiten.
	 */
	public function handle_actions() {
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		// adjet-stats und adjet-upgrade stehen mit in der Liste, weil die
		// Momente-Karte auf jeder Plugin-Seite wegklickbar sein muss.
		if ( ! in_array( $page, array( 'adjet-ads', 'adjet-templates', 'adjet-stats', 'adjet-splittests', 'adjet-settings', 'adjet-tools', 'adjet-upgrade' ), true ) ) {
			return;
		}
		if ( ! adjet_current_user_can() ) {
			return;
		}

		// Einen Moment wegklicken und auf derselben Seite bleiben.
		if ( isset( $_GET['adjet_dismiss'] ) ) {
			$moment = sanitize_key( wp_unslash( $_GET['adjet_dismiss'] ) );
			check_admin_referer( 'adjet_dismiss_moment_' . $moment );

			Adjet_Moments::dismiss( $moment, isset( $_GET['adjet_as'] ) ? sanitize_key( wp_unslash( $_GET['adjet_as'] ) ) : $moment );
			wp_safe_redirect( esc_url_raw( remove_query_arg( array( 'adjet_dismiss', 'adjet_as', '_wpnonce' ) ) ) );
			exit;
		}

		// One click from the moments card: group the active, ungrouped blocks
		// of one placement into a rotation group, which starts the split test.
		if ( 'adjet-splittests' === $page && isset( $_GET['action'], $_GET['placement'] ) && 'form_group' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$placement = sanitize_key( wp_unslash( $_GET['placement'] ) );
			check_admin_referer( 'adjet_form_group_' . $placement );

			$group = Adjet_Data::form_group( $placement );
			if ( '' !== $group ) {
				// The freshly formed test is the one the page evaluates.
				update_option( Adjet_SplitTest::GROUP_OPTION, $group );
			}
			Adjet_Moments::mark( 'split_go' );
			wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-splittests' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Pick the rotation group that gets evaluated on the split test page.
		if ( 'adjet-splittests' === $page && isset( $_GET['action'], $_GET['group'] ) && 'select_test' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$group = sanitize_key( wp_unslash( $_GET['group'] ) );
			check_admin_referer( 'adjet_select_test_' . $group );

			update_option( Adjet_SplitTest::GROUP_OPTION, $group );
			wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-splittests' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Vorlage übernehmen: neuen Ad-Block aus einer Free-Vorlage anlegen.
		if ( 'adjet-templates' === $page && isset( $_GET['action'], $_GET['template'] ) && 'use' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$tpl_id = sanitize_key( wp_unslash( $_GET['template'] ) );
			check_admin_referer( 'adjet_use_template_' . $tpl_id );

			$tpl        = Adjet_Templates::get( $tpl_id );
			$is_pro_tpl = $tpl && isset( $tpl['tier'] ) && 'pro' === $tpl['tier'];

			if ( $tpl && ( ! $is_pro_tpl || Adjet_Features::is_pro() ) ) {
				// Assistent-Vorlage → geführten Assistenten öffnen (Block entsteht erst beim Speichern).
				if ( Adjet_Templates::has_assistant( $tpl ) ) {
					wp_safe_redirect( add_query_arg(
						array(
							'page'     => 'adjet-ads',
							'action'   => 'assistant',
							'template' => $tpl_id,
						),
						admin_url( 'admin.php' )
					) );
					exit;
				}
				// Rohcode-Vorlage → Block direkt anlegen.
				if ( ! empty( $tpl['code'] ) ) {
					$new_id = Adjet_Data::save_block(
						array(
							'name'      => $tpl['name'],
							'code'      => $tpl['code'],
							'ad_type'   => 'html',
							'enabled'   => false,
							'placement' => isset( $tpl['placement'] ) ? $tpl['placement'] : 'manual',
						)
					);
					if ( ! $new_id ) {
						wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-ads', 'save_error' => 1 ), admin_url( 'admin.php' ) ) );
						exit;
					}
					wp_safe_redirect( add_query_arg(
						array(
							'page'          => 'adjet-ads',
							'action'        => 'edit',
							'id'            => $new_id,
							'from_template' => 1,
							'raw'           => 1,
						),
						admin_url( 'admin.php' )
					) );
					exit;
				}
			}

			wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-templates', 'tpl_error' => 1 ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Assistent speichern (Block aus Vorlage + Feldern) oder entkoppeln (HTML selbst bearbeiten).
		if ( isset( $_POST['adjet_save_assistant'] ) || isset( $_POST['adjet_decouple'] ) ) {
			check_admin_referer( 'adjet_save_assistant', 'adjet_nonce' );

			$raw = isset( $_POST['block'] ) ? (array) wp_unslash( $_POST['block'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

			if ( isset( $_POST['adjet_decouple'] ) ) {
				// Vorlagenbindung lösen → freier Editor. Je nach Mapper wird
				// Rohcode eingefroren (blueprint) oder die Einstellungen übernommen (settings).
				$dtpl   = Adjet_Templates::get( isset( $raw['template'] ) ? sanitize_key( $raw['template'] ) : '' );
				$dmap   = Adjet_Templates::mapper( $dtpl );
				$dvals  = array();
				if ( ! empty( $raw['fields'] ) && is_array( $raw['fields'] ) ) {
					foreach ( $raw['fields'] as $k => $v ) {
						$dvals[ sanitize_key( $k ) ] = is_scalar( $v ) ? sanitize_textarea_field( (string) $v ) : '';
					}
				}

				$raw_editor = true;
				if ( 'settings' === $dmap ) {
					// Gemappte Einstellungen (AdSense) als konkrete Werte einfrieren → voller Editor.
					foreach ( Adjet_Templates::map_settings( $dtpl, $dvals ) as $mk => $mv ) {
						$raw[ $mk ] = $mv;
					}
					$raw_editor = false;
				} else {
					// Blueprint → Rohcode einfrieren → Rohcode-Editor.
					$raw['code'] = Adjet_Templates::has_assistant( $dtpl ) ? Adjet_Templates::render_blueprint( $dtpl, $dvals ) : '';
					// The "edit the HTML yourself" path must not lose the
					// trigger attribute either, or the overlay never shows.
					$raw['code'] = Adjet_Data::ensure_root_attr(
						(string) $raw['code'],
						Adjet_Templates::overlay_trigger_attr( isset( $dtpl['id'] ) ? $dtpl['id'] : '' )
					);
				}
				$raw['template'] = '';
				$raw['fields']   = array();
				$saved_id        = Adjet_Data::save_block( $raw );

				// Fehlschlag durchreichen: sonst stünde der Nutzer im Editor
				// eines Blocks, den es gar nicht gibt.
				if ( ! $saved_id ) {
					wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-ads', 'save_error' => 1 ), admin_url( 'admin.php' ) ) );
					exit;
				}

				$redirect = array(
					'page'   => 'adjet-ads',
					'action' => 'edit',
					'id'     => $saved_id,
				);
				if ( $raw_editor ) {
					$redirect['raw'] = 1;
				}
				wp_safe_redirect( add_query_arg( $redirect, admin_url( 'admin.php' ) ) );
				exit;
			}

			$saved_id = Adjet_Data::save_block( $raw );
			wp_safe_redirect( add_query_arg( $this->save_redirect_args( $saved_id, $raw ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Block speichern.
		if ( isset( $_POST['adjet_save'] ) ) {
			check_admin_referer( 'adjet_save_block', 'adjet_nonce' );

			$raw      = isset( $_POST['block'] ) ? (array) wp_unslash( $_POST['block'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$saved_id = Adjet_Data::save_block( $raw );

			// Zurück in den Editor; ein Fehlschlag wird als Fehler-Notice
			// durchgereicht statt fälschlich „gespeichert" zu melden.
			wp_safe_redirect( add_query_arg( $this->save_redirect_args( $saved_id, $raw ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Block löschen.
		if ( isset( $_GET['action'], $_GET['id'] ) && 'delete' === $_GET['action'] ) {
			check_admin_referer( 'adjet_delete_block_' . absint( $_GET['id'] ) );
			Adjet_Data::delete_block( absint( $_GET['id'] ) );

			wp_safe_redirect( add_query_arg(
				array(
					'page'    => 'adjet-ads',
					'deleted' => 1,
				),
				admin_url( 'admin.php' )
			) );
			exit;
		}


		// Block duplizieren.
		if ( isset( $_GET['action'], $_GET['id'] ) && 'duplicate' === $_GET['action'] ) {
			$block_id = absint( $_GET['id'] );
			check_admin_referer( 'adjet_duplicate_block_' . $block_id );
			Adjet_Data::duplicate_block( $block_id );

			wp_safe_redirect( add_query_arg(
				array(
					'page'       => 'adjet-ads',
					'duplicated' => 1,
				),
				admin_url( 'admin.php' )
			) );
			exit;
		}

		// Block aktiv/inaktiv schalten.
		if ( isset( $_GET['action'], $_GET['id'] ) && 'toggle' === $_GET['action'] ) {
			$block_id = absint( $_GET['id'] );
			check_admin_referer( 'adjet_toggle_block_' . $block_id );
			Adjet_Data::toggle_block( $block_id );

			wp_safe_redirect( add_query_arg(
				array(
					'page'    => 'adjet-ads',
					'toggled' => 1,
				),
				admin_url( 'admin.php' )
			) );
			exit;
		}

		// Onboarding-Willkommen ausblenden.
		if ( isset( $_GET['action'] ) && 'dismiss_onboarding' === $_GET['action'] ) {
			check_admin_referer( 'adjet_dismiss_onboarding' );
			update_option( 'adjet_onboarding_done', 1 );
			wp_safe_redirect( add_query_arg( array( 'page' => 'adjet-ads' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Globale Einstellungen speichern.
		if ( isset( $_POST['adjet_save_settings'] ) ) {
			check_admin_referer( 'adjet_save_settings', 'adjet_settings_nonce' );

			$raw = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$raw = (array) $raw;
			Adjet_Data::save_settings( $raw );

			// BYOK-API-Key separat, verschlüsselt behandeln (nie im Klartext im Settings-Array).
			if ( ! empty( $raw['anthropic_api_key_clear'] ) ) {
				Adjet_Data::set_ai_key( '' );
			} elseif ( isset( $raw['anthropic_api_key'] ) && '' !== trim( (string) $raw['anthropic_api_key'] ) ) {
				Adjet_Data::set_ai_key( sanitize_text_field( (string) $raw['anthropic_api_key'] ) );
			}

			// Newsletter-Tokens (alle Anbieter) verschlüsselt behandeln; Listen-Cache leeren.
			foreach ( array_keys( Adjet_Newsletter::providers() ) as $adjet_provider ) {
				$clear_key = $adjet_provider . '_token_clear';
				$token_key = $adjet_provider . '_token';
				if ( ! empty( $raw[ $clear_key ] ) ) {
					Adjet_Data::set_provider_token( $adjet_provider, '' );
					Adjet_Newsletter::flush_lists();
				} elseif ( isset( $raw[ $token_key ] ) && '' !== trim( (string) $raw[ $token_key ] ) ) {
					Adjet_Data::set_provider_token( $adjet_provider, sanitize_text_field( (string) $raw[ $token_key ] ) );
					Adjet_Newsletter::flush_lists();
				}
			}

			// Editor-Rolle den Zugriff entsprechend der Einstellung geben/entziehen.
			$settings = Adjet_Data::get_settings();
			adjet_sync_editor_cap( ! empty( $settings['editor_access'] ) );

			wp_safe_redirect( add_query_arg(
				array(
					'page'    => 'adjet-settings',
					'updated' => 1,
				),
				admin_url( 'admin.php' )
			) );
			exit;
		}

		// Export (Download).
		if ( isset( $_POST['adjet_export'] ) ) {
			check_admin_referer( 'adjet_tools', 'adjet_tools_nonce' );

			$json = Adjet_Data::export_json();
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=adjet-ad-blocks-' . gmdate( 'Ymd-His' ) . '.json' );
			header( 'Content-Length: ' . strlen( $json ) );
			echo $json; // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}

		// Import.
		if ( isset( $_POST['adjet_import'] ) ) {
			check_admin_referer( 'adjet_tools', 'adjet_tools_nonce' );

			$replace = ! empty( $_POST['import_replace'] );
			$json    = '';

			// Nonce oben via check_admin_referer geprüft; tmp_name ist ein serverseitiger Pfad, via is_uploaded_file() validiert.
			if ( ! empty( $_FILES['import_file']['tmp_name'] ) && is_uploaded_file( $_FILES['import_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$file = $_FILES['import_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Einzelfelder werden unten sanitisiert.
				$size = isset( $file['size'] ) ? absint( $file['size'] ) : 0;
				$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
				if ( $size > 1048576 || 'json' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
					$result = new WP_Error( 'adjet_invalid_import_file', __( 'Please upload a JSON file no larger than 1 MB.', 'hafenstudios-ads' ) );
				} else {
					$json = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput
				}
			} elseif ( ! empty( $_POST['import_text'] ) ) {
				$json = wp_unslash( $_POST['import_text'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			}

			if ( ! isset( $result ) ) {
				$result = Adjet_Data::import_json( (string) $json, $replace );
			}

			$args = array( 'page' => 'adjet-tools' );
			if ( is_wp_error( $result ) ) {
				$args['import_error'] = rawurlencode( $result->get_error_message() );
			} else {
				$args['imported'] = (int) $result['imported'];
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/**
	 * Redirect-Parameter nach einem Speicherversuch: Erfolg führt zurück in
	 * den Editor mit Bestätigung, ein Fehlschlag (save_block lieferte 0, die
	 * Option wurde nicht geschrieben) zu einer Fehler-Notice – vorher stand in
	 * beiden Fällen „gespeichert" da.
	 *
	 * @param int   $saved_id Ergebnis von Adjet_Data::save_block().
	 * @param array $raw      Roh-Formulardaten (für die Block-ID im Fehlerfall).
	 * @return array Query-Args für admin.php.
	 */
	private function save_redirect_args( $saved_id, $raw ) {
		$args = array( 'page' => 'adjet-ads' );
		if ( $saved_id ) {
			$args['action']  = 'edit';
			$args['id']      = $saved_id;
			$args['updated'] = 1;
		} else {
			$args['save_error'] = 1;
			if ( ! empty( $raw['id'] ) ) {
				// Beim Bearbeiten zurück in den Editor des Blocks, damit der Kontext bleibt.
				$args['action'] = 'edit';
				$args['id']     = absint( $raw['id'] );
			}
		}
		return $args;
	}

	/**
	 * Show the last signup that did not go through (addresses masked).
	 *
	 * Every visitor hears the same neutral sentence, so the form gives nothing
	 * away about who is on the list. That has a price: a connection that
	 * refuses EVERY signup (a required merge field, a list deleted at the
	 * provider) looks exactly like one that works. This notice is the only
	 * counterweight, which is why it sits on the ad block overview and not only
	 * inside the assistant of a newsletter template.
	 */
	private function render_optin_notice() {
		$entry = Adjet_Newsletter::last_failure();
		if ( empty( $entry ) ) {
			return;
		}
		?>
		<div class="notice notice-warning"><p><?php
		printf(
			/* translators: 1: date and time, 2: provider name, 3: HTTP status code, 4: message from the provider */
			esc_html__( 'Last signup that did not go through: %1$s, %2$s answered HTTP %3$d: %4$s', 'hafenstudios-ads' ),
			esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ) ),
			esc_html( $entry['provider'] ),
			(int) $entry['status'],
			esc_html( $entry['message'] )
		); ?></p></div>
		<?php
	}

	/**
	 * Fehler-Notice nach fehlgeschlagenem Speichern (?save_error=1).
	 */
	private function render_save_error_notice() {
		if ( ! isset( $_GET['save_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		?>
		<div class="notice notice-error"><p><?php esc_html_e( 'Saving failed: the changes could not be written to the database. Please try again.', 'hafenstudios-ads' ); ?></p></div>
		<?php
	}

	/**
	 * Seite rendern (Liste oder Editor).
	 */
	public function render_page() {
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'assistant' === $action ) {
			$this->render_assistant();
			return;
		}

		if ( 'edit' === $action || 'new' === $action ) {
			// Aus einer Assistent-Vorlage erstellte Blöcke werden im Assistenten bearbeitet
			// (außer der Rohcode-Editor wird per ?raw=1 erzwungen).
			$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			$raw   = isset( $_GET['raw'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$block = $id ? Adjet_Data::get_block( $id ) : null;
			if ( 'edit' === $action && $block && ! empty( $block['template'] ) && ! $raw
				&& Adjet_Templates::has_assistant( Adjet_Templates::get( $block['template'] ) ) ) {
				$this->render_assistant();
				return;
			}
			$this->render_editor();
			return;
		}

		$this->render_list();
	}

	/**
	 * Marken-Topbar für alle Adjet-Admin-Seiten (hafenstudios-Look).
	 *
	 * @param string $title    Seitentitel (nur als Untertitel-Kontext genutzt).
	 * @param string $subtitle Untertitel.
	 */
	private function render_brand_header( $title, $subtitle = '' ) {
		$new_url = add_query_arg(
			array( 'page' => 'adjet-templates' ),
			admin_url( 'admin.php' )
		);
		?>
		<div class="adjet-topbar">
			<div class="adjet-brand">
				<span class="adjet-logo" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="24" height="24" fill="none" xmlns="http://www.w3.org/2000/svg" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M4 9v6h3l7 4V5L7 9H4Z"/>
						<path d="M17 9a4 4 0 0 1 0 6"/>
					</svg>
				</span>
				<span class="adjet-brand-name">Hafenstudios Ads</span>
				<span class="adjet-badge">v<?php echo esc_html( ADJET_VERSION ); ?></span>
				<span class="adjet-badge adjet-badge-free"><?php esc_html_e( 'Open Source', 'hafenstudios-ads' ); ?></span>
			</div>
			<div class="adjet-topbar-actions">
				<span class="adjet-mascot" role="img" aria-label="<?php esc_attr_e( 'Hans, our captain', 'hafenstudios-ads' ); ?>" title="<?php esc_attr_e( 'Ahoy! I\'m Hans.', 'hafenstudios-ads' ); ?>">
					<img src="<?php echo esc_url( ADJET_PLUGIN_URL . 'admin/assets/hans.webp' ); ?>" alt="" width="48" height="48" decoding="async" />
				</span>
				<a class="adjet-btn adjet-btn-primary" href="<?php echo esc_url( $new_url ); ?>">
					<span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'New Ad Block', 'hafenstudios-ads' ); ?>
				</a>
			</div>
		</div>
		<?php if ( $subtitle ) : ?>
			<p class="adjet-subtitle"><?php echo esc_html( $subtitle ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Admin-Tab-Navigation samt Handbuch-Link – und direkt darunter der Moment
	 * des Tages. Der Aufruf steht bewusst hier: die Navigation läuft über jede
	 * Plugin-Seite, also erscheint die Karte überall gleich weit oben und kann
	 * auf einer neuen Seite nicht vergessen werden. Genau eine Karte je Aufruf.
	 */
	private function render_nav() {
		$current = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'adjet-ads'; // phpcs:ignore WordPress.Security.NonceVerification
		$items   = array(
			'adjet-ads'       => __( 'Ad Blocks', 'hafenstudios-ads' ),
			'adjet-templates' => __( 'Templates', 'hafenstudios-ads' ),
			'adjet-stats'     => __( 'Statistics', 'hafenstudios-ads' ),
			'adjet-splittests' => __( 'Split-Tests', 'hafenstudios-ads' ),
			'adjet-settings'  => __( 'Settings', 'hafenstudios-ads' ),
			'adjet-tools'     => __( 'Import / Export', 'hafenstudios-ads' ),
		);
		?>
		<nav class="adjet-tabs" aria-label="<?php esc_attr_e( 'Navigation', 'hafenstudios-ads' ); ?>">
			<?php foreach ( $items as $slug => $label ) : ?>
				<a class="adjet-tab <?php echo $current === $slug ? 'is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>">
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
			<a class="adjet-tab adjet-tab-manual" href="<?php echo esc_url( adjet_manual_url() ); ?>" target="_blank" rel="noopener">
				<?php esc_html_e( 'Manual', 'hafenstudios-ads' ); ?> <span aria-hidden="true">↗</span>
			</a>
		</nav>
		<?php
		Adjet_Moments::render();
	}

	/**
	 * Statistik-Kopf über der Blockliste: die laufende Woche auf einen Blick.
	 *
	 * Verglichen wird gegen die gleiche Wochentagsspanne der Vorwoche, damit am
	 * Montagvormittag kein Scheineinbruch entsteht (Begründung in
	 * Adjet_Stats::week_summary()). Alles serverseitig aus der lokalen Tabelle.
	 *
	 * @param array $blocks Vorhandene Blöcke.
	 */
	private function render_week_head( $blocks ) {
		// Ohne Blöcke übernimmt das Onboarding, ein leerer Kennzahlenkopf hilft niemandem.
		if ( empty( $blocks ) ) {
			return;
		}

		$settings = Adjet_Data::get_settings();
		if ( empty( $settings['stats_enabled'] ) ) {
			?>
			<div class="adjet-week adjet-week--empty">
				<p>
					<?php esc_html_e( 'Local statistics are switched off, so there are no numbers for this week.', 'hafenstudios-ads' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-settings#adjet-stats-setting' ) ); ?>"><?php esc_html_e( 'Switch them on', 'hafenstudios-ads' ); ?></a>
				</p>
			</div>
			<?php
			return;
		}

		// Leer ist der Kopf nur, wenn auch die Vorwoche nichts hergibt. Wer letzte
		// Woche Zahlen hatte und diese Woche nicht, soll genau das sehen.
		$week = Adjet_Stats::week_summary();
		if ( 0 === $week['impressions'] && 0 === $week['clicks'] && 0 === $week['prev_impressions'] && 0 === $week['prev_clicks'] ) {
			?>
			<div class="adjet-week adjet-week--empty">
				<p><?php esc_html_e( 'Once your blocks are being delivered, your week shows up here.', 'hafenstudios-ads' ); ?></p>
			</div>
			<?php
			return;
		}

		$ctr    = Adjet_Stats::ctr( $week['clicks'], $week['impressions'] );
		$active = count( array_filter( $blocks, static function ( $block ) {
			return ! empty( $block['enabled'] );
		} ) );

		// Stärkster Block nur bei echter Auswahl und tragfähigen Zahlen.
		$top_name = '';
		$top_ctr  = 0;
		if ( $active >= 2 && $week['top_block'] ) {
			foreach ( $blocks as $block ) {
				if ( (int) $block['id'] === (int) $week['top_block'] ) {
					$row      = $week['blocks'][ $week['top_block'] ];
					$top_name = $block['name'] ? $block['name'] : '#' . $block['id'];
					$top_ctr  = Adjet_Stats::ctr( $row['click'], $row['impression'] );
					break;
				}
			}
		}
		?>
		<div class="adjet-week">
			<div class="adjet-week-main">
				<span class="adjet-week-label"><?php esc_html_e( 'This week, since Monday', 'hafenstudios-ads' ); ?></span>
				<div class="adjet-week-figures">
					<span class="adjet-week-figure">
						<strong><?php echo esc_html( number_format_i18n( $week['impressions'] ) ); ?></strong>
						<em><?php esc_html_e( 'Impressions', 'hafenstudios-ads' ); ?></em>
						<?php $this->render_week_change( $week['impressions'], $week['prev_impressions'] ); ?>
					</span>
					<span class="adjet-week-figure">
						<strong><?php echo esc_html( number_format_i18n( $week['clicks'] ) ); ?></strong>
						<em><?php esc_html_e( 'Clicks', 'hafenstudios-ads' ); ?></em>
						<?php $this->render_week_change( $week['clicks'], $week['prev_clicks'] ); ?>
					</span>
					<span class="adjet-week-figure">
						<strong><?php echo esc_html( adjet_ctr_label( $ctr ) ); ?></strong>
						<em><?php esc_html_e( 'CTR', 'hafenstudios-ads' ); ?></em>
					</span>
				</div>
				<p class="adjet-week-note">
					<?php esc_html_e( 'Compared with the same days of last week.', 'hafenstudios-ads' ); ?>
					<?php if ( $top_name ) : ?>
						<span class="adjet-week-top"><?php
						printf(
							/* translators: 1: ad block name, 2: click-through rate in percent */
							esc_html__( 'Top block: “%1$s” — %2$s%% CTR', 'hafenstudios-ads' ),
							esc_html( $top_name ),
							esc_html( number_format_i18n( $top_ctr, 2 ) )
						);
						?></span>
					<?php endif; ?>
				</p>
			</div>
			<div class="adjet-week-spark">
				<?php $this->render_stats_chart( Adjet_Stats::daily_series( 7 ), 7, true ); ?>
				<span class="adjet-week-sparklabel"><?php esc_html_e( 'last 7 days', 'hafenstudios-ads' ); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Change against the previous week, as an arrow with a percentage.
	 *
	 * The percentage is always there as text, the colour only sits on top of it:
	 * nobody should have to guess the direction. Unchanged is its own state, an
	 * arrow to the side in the muted tone of the card, so a flat week does not
	 * get a green pat on the back.
	 *
	 * @param int $current  This week's value.
	 * @param int $previous Value of the comparison span.
	 */
	private function render_week_change( $current, $previous ) {
		$change = Adjet_Stats::change_percent( $current, $previous );
		if ( null === $change ) {
			return;
		}
		$dir    = Adjet_Stats::change_direction( $change );
		$signs  = array( 'up' => '+', 'down' => '−', 'flat' => '' );
		$arrows = array( 'up' => '↑', 'down' => '↓', 'flat' => '→' );
		$fmt    = $signs[ $dir ] . number_format_i18n( abs( $change ), 1 ) . '%';
		?>
		<span class="adjet-week-change is-<?php echo esc_attr( $dir ); ?>">
			<span aria-hidden="true"><?php echo esc_html( $arrows[ $dir ] ); ?></span> <?php echo esc_html( $fmt ); ?>
		</span>
		<?php
	}

	/**
	 * Soll das Onboarding-Willkommen gezeigt werden? (Erststart, noch keine Blöcke.)
	 *
	 * @param array $blocks Vorhandene Blöcke.
	 * @return bool
	 */
	private function should_show_onboarding( $blocks ) {
		return empty( $blocks ) && ! get_option( 'adjet_onboarding_done' );
	}

	/**
	 * Onboarding-Willkommen: geführter Einstieg in den ersten Ad-Block.
	 */
	private function render_onboarding() {
		$adsense_url = add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'assistant', 'template' => 'adsense' ), admin_url( 'admin.php' ) );
		$gallery_url = add_query_arg( array( 'page' => 'adjet-templates' ), admin_url( 'admin.php' ) );
		$raw_url     = add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'new', 'raw' => 1 ), admin_url( 'admin.php' ) );
		$ai_ready    = Adjet_AI::is_configured();
		$dismiss_url = wp_nonce_url(
			add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'dismiss_onboarding' ), admin_url( 'admin.php' ) ),
			'adjet_dismiss_onboarding'
		);
		?>
		<div class="adjet-panel adjet-onboarding">
			<a class="adjet-onboarding-close" href="<?php echo esc_url( $dismiss_url ); ?>" aria-label="<?php esc_attr_e( 'Dismiss', 'hafenstudios-ads' ); ?>" title="<?php esc_attr_e( 'Dismiss', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-no-alt"></span></a>
			<div class="adjet-onboarding-head">
				<span class="adjet-onboarding-mascot" aria-hidden="true"><img src="<?php echo esc_url( ADJET_PLUGIN_URL . 'admin/assets/hans.webp' ); ?>" alt="" decoding="async"></span>
				<div>
					<h2><?php esc_html_e( 'Ahoy! Let\'s set up your first ad.', 'hafenstudios-ads' ); ?></h2>
					<p>
						<?php esc_html_e( 'Pick a starting point. You only fill in fields, the plugin builds the code.', 'hafenstudios-ads' ); ?>
						<a href="<?php echo esc_url( adjet_manual_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the manual', 'hafenstudios-ads' ); ?> <span aria-hidden="true">↗</span></a>
					</p>
				</div>
			</div>
			<div class="adjet-onboarding-grid">
				<a class="adjet-onboarding-card" href="<?php echo esc_url( $adsense_url ); ?>">
					<span class="adjet-onboarding-ic">📐</span>
					<strong><?php esc_html_e( 'Google AdSense', 'hafenstudios-ads' ); ?></strong>
					<span><?php esc_html_e( 'Enter Publisher ID and slot, and the responsive ad is ready.', 'hafenstudios-ads' ); ?></span>
				</a>
				<a class="adjet-onboarding-card" href="<?php echo esc_url( $gallery_url ); ?>">
					<span class="adjet-onboarding-ic">✨</span>
					<strong><?php esc_html_e( 'From a template', 'hafenstudios-ads' ); ?></strong>
					<span><?php esc_html_e( 'Banner, newsletter box, notification bar or popup, filled in step by step.', 'hafenstudios-ads' ); ?></span>
				</a>
				<a class="adjet-onboarding-card" href="<?php echo esc_url( $raw_url ); ?>">
					<span class="adjet-onboarding-ic">&lt;/&gt;</span>
					<strong><?php esc_html_e( 'Custom HTML', 'hafenstudios-ads' ); ?></strong>
					<span><?php esc_html_e( 'Paste your own banner, affiliate or HTML code directly.', 'hafenstudios-ads' ); ?></span>
				</a>
			</div>
			<p class="adjet-onboarding-ai">
				<span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span>
				<?php if ( $ai_ready ) : ?>
					<?php esc_html_e( 'AI suggestions are active: in the assistant, the AI fills in titles and copy on request.', 'hafenstudios-ads' ); ?>
				<?php else : ?>
					<?php
					printf(
						/* translators: %s: link to settings */
						esc_html__( 'Tip: store your Claude API key under %s and the AI will suggest fitting copy.', 'hafenstudios-ads' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=adjet-settings#adjet-ai' ) ) . '">' . esc_html__( 'Settings', 'hafenstudios-ads' ) . '</a>'
					); // phpcs:ignore WordPress.Security.EscapeOutput
					?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Listenansicht aller Ad-Blöcke.
	 */
	private function render_list() {
		$blocks    = Adjet_Data::get_blocks();
		$new_url   = add_query_arg(
			array( 'page' => 'adjet-templates' ),
			admin_url( 'admin.php' )
		);
		$stats = Adjet_Stats::totals( 30 );
		// Issue 2: a consent banner in the ad table reads like the most
		// successful "ad" on the site (27 percent "CTR" that is really a
		// consent rate). System blocks get their own section below the list,
		// with columns that say what the numbers mean.
		$system_blocks = array_values( array_filter( $blocks, 'adjet_is_system_block' ) );
		$ad_blocks     = array_values( array_filter( $blocks, static function ( $b ) {
			return ! adjet_is_system_block( $b );
		} ) );
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( __( 'Hafenstudios Ads', 'hafenstudios-ads' ), __( 'Your ad cockpit: place ads faster, control them cleanly and measure them clearly.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<?php if ( $this->should_show_onboarding( $blocks ) ) { $this->render_onboarding(); } ?>
			<div class="adjet-toolbar">
				<a href="<?php echo esc_url( $new_url ); ?>" class="button button-primary"><?php esc_html_e( '+ New Ad Block', 'hafenstudios-ads' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'assistant', 'template' => 'adsense' ), admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Set up AdSense', 'hafenstudios-ads' ); ?></a>
				<span><?php esc_html_e( 'Shortcodes, auto placements and consent rules in one place.', 'hafenstudios-ads' ); ?></span>
			</div>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ad block saved.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<?php $this->render_save_error_notice(); ?>
			<?php $this->render_optin_notice(); ?>
			<?php if ( isset( $_GET['deleted'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ad block deleted.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['duplicated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ad block duplicated and saved as a draft.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['toggled'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Status updated.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>

			<?php
			// Der Wochenkopf ersetzt seit 1.8.7 die vier 30-Tage-Kacheln: dieselbe
			// Datenquelle, aber mit Vergleich und Verlauf statt vier nackten Summen.
			// Die 30-Tage-Zahlen stehen weiter je Block in der Tabelle und auf der
			// Statistik-Seite.
			$this->render_week_head( $blocks );
			?>
			<div class="adjet-panel">
			<table class="wp-list-table widefat fixed striped adjet-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Status', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Placement', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Impr. (30d)', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Clicks (30d)', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'CTR', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Shortcode', 'hafenstudios-ads' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'hafenstudios-ads' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $ad_blocks ) ) : ?>
						<tr><td colspan="8"><div class="adjet-empty"><strong><?php esc_html_e( 'Your first ad block is waiting.', 'hafenstudios-ads' ); ?></strong><span><?php esc_html_e( 'Start with a header, in-content or footer placement and check the impact in the statistics.', 'hafenstudios-ads' ); ?></span><a href="<?php echo esc_url( $new_url ); ?>" class="button button-primary"><?php esc_html_e( 'Create your first ad block', 'hafenstudios-ads' ); ?></a></div></td></tr>
					<?php else : ?>
						<?php foreach ( $ad_blocks as $block ) : ?>
							<?php
							$edit_url   = add_query_arg(
								array(
									'page'   => 'adjet-ads',
									'action' => 'edit',
									'id'     => $block['id'],
								),
								admin_url( 'admin.php' )
							);
							$delete_url = wp_nonce_url(
								add_query_arg(
									array(
										'page'   => 'adjet-ads',
										'action' => 'delete',
										'id'     => $block['id'],
									),
									admin_url( 'admin.php' )
								),
								'adjet_delete_block_' . $block['id']
							);
							$duplicate_url = wp_nonce_url(
								add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'duplicate', 'id' => $block['id'] ), admin_url( 'admin.php' ) ),
								'adjet_duplicate_block_' . $block['id']
							);
							$toggle_url = wp_nonce_url(
								add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'toggle', 'id' => $block['id'] ), admin_url( 'admin.php' ) ),
								'adjet_toggle_block_' . $block['id']
							);
							?>
							<tr>
								<td>
									<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $block['name'] ? $block['name'] : '#' . $block['id'] ); ?></a></strong>
								</td>
								<td>
									<span class="adjet-badge <?php echo $block['enabled'] ? 'adjet-badge--on' : 'adjet-badge--off'; ?>">
										<?php echo $block['enabled'] ? esc_html__( 'Active', 'hafenstudios-ads' ) : esc_html__( 'Inactive', 'hafenstudios-ads' ); ?>
									</span>
									<?php if ( adjet_overlay_never_fires( $block ) ) : ?>
										<span class="adjet-block-warning" style="display:block;margin-top:6px;font-size:12px;line-height:1.4;color:#b91c1c;">
											<?php esc_html_e( 'This block is currently never shown.', 'hafenstudios-ads' ); ?>
											<?php esc_html_e( 'Its code starts hidden and nothing on this license reveals it.', 'hafenstudios-ads' ); ?>
										</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $this->placement_label( $block ) ); ?></td>
								<?php
								$bid  = (int) $block['id'];
								$impr = isset( $stats[ $bid ]['impression'] ) ? (int) $stats[ $bid ]['impression'] : 0;
								$clk  = isset( $stats[ $bid ]['click'] ) ? (int) $stats[ $bid ]['click'] : 0;
								$ctr  = Adjet_Stats::ctr( $clk, $impr );
								?>
								<td><?php echo esc_html( number_format_i18n( $impr ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $clk ) ); ?></td>
								<td><?php echo esc_html( adjet_ctr_label( $ctr ) ); ?></td>
								<td><button type="button" class="adjet-shortcode-pill" data-shortcode="[adjet_ad id=&quot;<?php echo esc_attr( $block['id'] ); ?>&quot;]">[adjet_ad id="<?php echo esc_html( $block['id'] ); ?>"]</button></td>
								<td class="adjet-actions">
									<a href="<?php echo esc_url( $edit_url ); ?>" class="adjet-icon-btn" title="<?php esc_attr_e( 'Edit', 'hafenstudios-ads' ); ?>" aria-label="<?php esc_attr_e( 'Edit', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-edit"></span></a>
									<a href="<?php echo esc_url( $toggle_url ); ?>" class="adjet-icon-btn" title="<?php echo $block['enabled'] ? esc_attr__( 'Pause', 'hafenstudios-ads' ) : esc_attr__( 'Activate', 'hafenstudios-ads' ); ?>" aria-label="<?php echo $block['enabled'] ? esc_attr__( 'Pause', 'hafenstudios-ads' ) : esc_attr__( 'Activate', 'hafenstudios-ads' ); ?>"><span class="dashicons <?php echo $block['enabled'] ? 'dashicons-controls-pause' : 'dashicons-controls-play'; ?>"></span></a>
									<a href="<?php echo esc_url( $duplicate_url ); ?>" class="adjet-icon-btn" title="<?php esc_attr_e( 'Duplicate', 'hafenstudios-ads' ); ?>" aria-label="<?php esc_attr_e( 'Duplicate', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-admin-page"></span></a>
									<a href="<?php echo esc_url( $delete_url ); ?>" class="adjet-icon-btn adjet-icon-danger adjet-delete" title="<?php esc_attr_e( 'Delete', 'hafenstudios-ads' ); ?>" aria-label="<?php esc_attr_e( 'Delete', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-trash"></span></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
			<?php $this->render_system_table( $system_blocks, $stats ); ?>
		</div>
		<?php
	}

	/**
	 * System blocks (consent banner) in their own section below the ad list.
	 *
	 * Issue 2: the banner sat in the ad table with a 27 percent "CTR" that is
	 * really the share of visitors answering it, and its site-wide numbers
	 * dominated every total. Same raw numbers, honest labels: a banner is
	 * answered, not clicked. Free counts every button press as one decision
	 * and cannot tell accepting from declining, so this is a DECISION rate;
	 * the actual consent rate is what Pro's consent statistics measure.
	 *
	 * @param array $blocks       System blocks.
	 * @param array $stats        Totals per block id.
	 * @param bool  $show_actions Render the action buttons (block list only).
	 */
	private function render_system_table( $blocks, $stats, $show_actions = true ) {
		if ( empty( $blocks ) ) {
			return;
		}
		?>
		<div class="adjet-panel">
			<h2><?php esc_html_e( 'System', 'hafenstudios-ads' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Consent banners are not ads: they appear on every page and their numbers are consent decisions, not ad clicks. They live down here so they stay out of every ad total above. The rate counts every answer, accepting and declining alike; the actual consent rate is what Pro measures.', 'hafenstudios-ads' ); ?></p>
			<table class="wp-list-table widefat fixed striped adjet-table">
				<thead><tr>
					<th><?php esc_html_e( 'Name', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Impressions', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Decisions', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Decision rate', 'hafenstudios-ads' ); ?></th>
					<?php if ( $show_actions ) : ?>
						<th><?php esc_html_e( 'Actions', 'hafenstudios-ads' ); ?></th>
					<?php endif; ?>
				</tr></thead>
				<tbody>
				<?php foreach ( $blocks as $block ) : ?>
					<?php
					$bid        = (int) $block['id'];
					$impr       = isset( $stats[ $bid ]['impression'] ) ? (int) $stats[ $bid ]['impression'] : 0;
					$clk        = isset( $stats[ $bid ]['click'] ) ? (int) $stats[ $bid ]['click'] : 0;
					$edit_url   = add_query_arg(
						array(
							'page'   => 'adjet-ads',
							'action' => 'edit',
							'id'     => $bid,
						),
						admin_url( 'admin.php' )
					);
					$toggle_url = wp_nonce_url(
						add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'toggle', 'id' => $bid ), admin_url( 'admin.php' ) ),
						'adjet_toggle_block_' . $bid
					);
					$delete_url = wp_nonce_url(
						add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'delete', 'id' => $bid ), admin_url( 'admin.php' ) ),
						'adjet_delete_block_' . $bid
					);
					?>
					<tr>
						<td><strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $block['name'] ? $block['name'] : '#' . $bid ); ?></a></strong></td>
						<td><span class="adjet-badge <?php echo $block['enabled'] ? 'adjet-badge--on' : 'adjet-badge--off'; ?>"><?php echo $block['enabled'] ? esc_html__( 'Active', 'hafenstudios-ads' ) : esc_html__( 'Inactive', 'hafenstudios-ads' ); ?></span></td>
						<td><?php echo esc_html( number_format_i18n( $impr ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $clk ) ); ?></td>
						<td><?php echo esc_html( adjet_ctr_label( Adjet_Stats::ctr( $clk, $impr ) ) ); ?></td>
						<?php if ( $show_actions ) : ?>
						<td class="adjet-actions">
							<a href="<?php echo esc_url( $edit_url ); ?>" class="adjet-icon-btn" title="<?php esc_attr_e( 'Edit', 'hafenstudios-ads' ); ?>" aria-label="<?php esc_attr_e( 'Edit', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-edit"></span></a>
							<a href="<?php echo esc_url( $toggle_url ); ?>" class="adjet-icon-btn" title="<?php echo $block['enabled'] ? esc_attr__( 'Pause', 'hafenstudios-ads' ) : esc_attr__( 'Activate', 'hafenstudios-ads' ); ?>" aria-label="<?php echo $block['enabled'] ? esc_attr__( 'Pause', 'hafenstudios-ads' ) : esc_attr__( 'Activate', 'hafenstudios-ads' ); ?>"><span class="dashicons <?php echo $block['enabled'] ? 'dashicons-controls-pause' : 'dashicons-controls-play'; ?>"></span></a>
							<a href="<?php echo esc_url( $delete_url ); ?>" class="adjet-icon-btn adjet-icon-danger adjet-delete" title="<?php esc_attr_e( 'Delete', 'hafenstudios-ads' ); ?>" aria-label="<?php esc_attr_e( 'Delete', 'hafenstudios-ads' ); ?>"><span class="dashicons dashicons-trash"></span></a>
						</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Lesbares Label für die Platzierung.
	 *
	 * @param array $block Block.
	 * @return string
	 */
	private function placement_label( $block ) {
		switch ( $block['placement'] ) {
			case 'before_content':
				return __( 'Before content', 'hafenstudios-ads' );
			case 'after_content':
				return __( 'After content', 'hafenstudios-ads' );
			case 'after_paragraph':
				/* translators: %d: paragraph number after which the ad is inserted */
				return sprintf( __( 'After paragraph %d', 'hafenstudios-ads' ), (int) $block['paragraph'] );
			case 'after_image':
				return __( 'After the first image', 'hafenstudios-ads' );
			case 'between_posts':
				/* translators: %d: every Nth post in blog/archive/search lists */
				return sprintf( __( 'Between posts (after every %d posts)', 'hafenstudios-ads' ), max( 1, (int) $block['infeed_every'] ) );
			case 'overlay':
				return __( 'Overlay / popup (site-wide)', 'hafenstudios-ads' );
			case 'manual':
				return __( 'Manual (shortcode/widget)', 'hafenstudios-ads' );
			default:
				return $block['placement'];
		}
	}

	/**
	 * Editor für einen Ad-Block.
	 */
	private function render_editor() {
		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$block = $id ? Adjet_Data::get_block( $id ) : null;
		if ( ! $block ) {
			$block = Adjet_Data::default_block();
		}
		if ( ! $id && isset( $_GET['type'] ) && 'adsense' === sanitize_key( wp_unslash( $_GET['type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$block['ad_type'] = 'adsense';
			$settings = Adjet_Data::get_settings();
			$block['adsense_client'] = $settings['adsense_client'];
		}

		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		$devices    = array(
			'desktop' => __( 'Desktop', 'hafenstudios-ads' ),
			'tablet'  => __( 'Tablet', 'hafenstudios-ads' ),
			'mobile'  => __( 'Mobile', 'hafenstudios-ads' ),
		);
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( $id ? __( 'Edit Ad Block', 'hafenstudios-ads' ) : __( 'New Ad Block', 'hafenstudios-ads' ), __( 'Build ads like small campaigns: code, placement, audience and rules, neatly combined.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt" style="color:#14a08c;vertical-align:text-bottom"></span> <?php esc_html_e( 'Ad block saved.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<?php $this->render_save_error_notice(); ?>
			<?php if ( $id && adjet_overlay_never_fires( $block ) ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'This block is currently never shown.', 'hafenstudios-ads' ); ?>
					<?php esc_html_e( 'Its code starts hidden and nothing on this license reveals it.', 'hafenstudios-ads' ); ?>
					<?php esc_html_e( 'Give the hidden element the attribute data-adjet-popup (timed) or data-adjet-exit (exit intent), or start from a popup or exit template. The full trigger engine with scroll depth, inactivity and more is part of Pro.', 'hafenstudios-ads' ); ?>
				</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=adjet-ads' ) ); ?>" class="adjet-form adjet-panel">
				<?php wp_nonce_field( 'adjet_save_block', 'adjet_nonce' ); ?>
				<input type="hidden" name="block[id]" value="<?php echo esc_attr( $block['id'] ); ?>">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="adjet-name"><?php esc_html_e( 'Name', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-name" name="block[name]" class="regular-text" value="<?php echo esc_attr( $block['name'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. AdSense header', 'hafenstudios-ads' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[enabled]" value="1" <?php checked( $block['enabled'] ); ?>> <?php esc_html_e( 'Serve this ad block', 'hafenstudios-ads' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Ad type', 'hafenstudios-ads' ); ?></th>
						<td>
							<div class="adjet-choice-grid">
								<label class="adjet-choice-card"><input type="radio" name="block[ad_type]" value="html" <?php checked( $block['ad_type'], 'html' ); ?>> <strong><?php esc_html_e( 'Custom code', 'hafenstudios-ads' ); ?></strong><span><?php esc_html_e( 'Paste HTML, banners, affiliate code or complete AdSense snippets.', 'hafenstudios-ads' ); ?></span></label>
								<label class="adjet-choice-card adjet-choice-card--hot"><input type="radio" name="block[ad_type]" value="adsense" <?php checked( $block['ad_type'], 'adsense' ); ?>> <strong><?php esc_html_e( 'AdSense Wizard', 'hafenstudios-ads' ); ?></strong><span><?php esc_html_e( 'Just enter Publisher ID and slot ID — the plugin builds the responsive code.', 'hafenstudios-ads' ); ?></span></label>
							</div>
						</td>
					</tr>
					<tr class="adjet-row-adsense">
						<th scope="row"><?php esc_html_e( 'AdSense', 'hafenstudios-ads' ); ?></th>
						<td>
							<div class="adjet-adsense-box">
								<label><?php esc_html_e( 'Publisher ID', 'hafenstudios-ads' ); ?><input type="text" name="block[adsense_client]" class="regular-text" value="<?php echo esc_attr( $block['adsense_client'] ); ?>" placeholder="ca-pub-1234567890123456"></label>
								<label><?php esc_html_e( 'Ad unit ID / slot', 'hafenstudios-ads' ); ?><input type="text" name="block[adsense_slot]" class="regular-text" value="<?php echo esc_attr( $block['adsense_slot'] ); ?>" placeholder="1234567890"></label>
								<label><?php esc_html_e( 'Format', 'hafenstudios-ads' ); ?><select name="block[adsense_format]"><option value="auto" <?php selected( $block['adsense_format'], 'auto' ); ?>><?php esc_html_e( 'Auto / responsive', 'hafenstudios-ads' ); ?></option><option value="rectangle" <?php selected( $block['adsense_format'], 'rectangle' ); ?>><?php esc_html_e( 'Rectangle', 'hafenstudios-ads' ); ?></option><option value="horizontal" <?php selected( $block['adsense_format'], 'horizontal' ); ?>><?php esc_html_e( 'Horizontal', 'hafenstudios-ads' ); ?></option><option value="vertical" <?php selected( $block['adsense_format'], 'vertical' ); ?>><?php esc_html_e( 'Vertical', 'hafenstudios-ads' ); ?></option><option value="in_article" <?php selected( $block['adsense_format'], 'in_article' ); ?>><?php esc_html_e( 'In-article (fluid)', 'hafenstudios-ads' ); ?></option><option value="multiplex" <?php selected( $block['adsense_format'], 'multiplex' ); ?>><?php esc_html_e( 'Multiplex (related content grid)', 'hafenstudios-ads' ); ?></option></select></label>
								<label class="adjet-inline-check"><input type="checkbox" name="block[adsense_full_width_responsive]" value="1" <?php checked( ! empty( $block['adsense_full_width_responsive'] ) ); ?>> <?php esc_html_e( 'Allow full-width responsive', 'hafenstudios-ads' ); ?></label>
							</div>
							<p class="description"><?php esc_html_e( 'You can store the Publisher ID globally under Settings. You find the slot ID in AdSense on the respective ad unit.', 'hafenstudios-ads' ); ?></p>
						</td>
					</tr>
					<tr class="adjet-row-code">
						<th scope="row"><label for="adjet-code"><?php esc_html_e( 'Ad code', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<textarea id="adjet-code" name="block[code]" rows="8" class="large-text code" placeholder="<?php esc_attr_e( 'Paste HTML / JavaScript / banner code here', 'hafenstudios-ads' ); ?>"><?php echo esc_textarea( $block['code'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'HTML, JavaScript or ad code. Only users with unfiltered_html may save raw code unchanged.', 'hafenstudios-ads' ); ?></p>
							<div class="adjet-preview-card">
								<div class="adjet-preview-card__head">
									<strong><?php esc_html_e( 'Live preview', 'hafenstudios-ads' ); ?></strong>
									<span><?php esc_html_e( 'Scripts are deliberately not executed in the preview.', 'hafenstudios-ads' ); ?></span>
								</div>
								<div id="adjet-live-preview" class="adjet-live-preview" aria-live="polite"></div>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-placement"><?php esc_html_e( 'Placement', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<select id="adjet-placement" name="block[placement]">
								<option value="before_content" <?php selected( $block['placement'], 'before_content' ); ?>><?php esc_html_e( 'Before content', 'hafenstudios-ads' ); ?></option>
								<option value="after_content" <?php selected( $block['placement'], 'after_content' ); ?>><?php esc_html_e( 'After content', 'hafenstudios-ads' ); ?></option>
								<option value="after_paragraph" <?php selected( $block['placement'], 'after_paragraph' ); ?>><?php esc_html_e( 'After paragraph N', 'hafenstudios-ads' ); ?></option>
								<option value="after_image" <?php selected( $block['placement'], 'after_image' ); ?>><?php esc_html_e( 'After the first image', 'hafenstudios-ads' ); ?></option>
								<option value="between_posts" <?php selected( $block['placement'], 'between_posts' ); ?>><?php esc_html_e( 'Between posts (blog/archive/search)', 'hafenstudios-ads' ); ?></option>
								<option value="overlay" <?php selected( $block['placement'], 'overlay' ); ?>><?php esc_html_e( 'Overlay / popup (site-wide)', 'hafenstudios-ads' ); ?></option>
								<option value="manual" <?php selected( $block['placement'], 'manual' ); ?>><?php esc_html_e( 'Manual (shortcode / widget)', 'hafenstudios-ads' ); ?></option>
							</select>
							<p class="description adjet-overlay-hint" style="display:none;"><?php esc_html_e( 'The overlay is served site-wide. The trigger (time, exit intent) lives in the template code; full trigger control comes with Hafenstudios Ads Pro. Category/tag targeting and excluded posts apply on single posts and pages; without a selection the overlay stays site-wide.', 'hafenstudios-ads' ); ?></p>
						</td>
					</tr>
					<tr class="adjet-row-paragraph">
						<th scope="row"><label for="adjet-paragraph"><?php esc_html_e( 'After paragraph no.', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<input type="number" id="adjet-paragraph" name="block[paragraph]" min="1" value="<?php echo esc_attr( $block['paragraph'] ); ?>" class="small-text">
							<label style="margin-left:12px;"><input type="checkbox" name="block[repeat]" value="1" <?php checked( $block['repeat'] ); ?>> <?php esc_html_e( 'Repeat after every Nth paragraph', 'hafenstudios-ads' ); ?></label>
						</td>
					</tr>
					<tr class="adjet-row-infeed">
						<th scope="row"><label for="adjet-infeed-every"><?php esc_html_e( 'After every Nth post', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<input type="number" id="adjet-infeed-every" name="block[infeed_every]" min="1" value="<?php echo esc_attr( $block['infeed_every'] ); ?>" class="small-text">
							<p class="description"><?php esc_html_e( 'The ad appears in blog, archive and search listings after every Nth post.', 'hafenstudios-ads' ); ?></p>
						</td>
					</tr>
					<tr class="adjet-inline-only">
						<th scope="row"><label for="adjet-alignment"><?php esc_html_e( 'Alignment', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<select id="adjet-alignment" name="block[alignment]">
								<option value="center" <?php selected( $block['alignment'], 'center' ); ?>><?php esc_html_e( 'Centered', 'hafenstudios-ads' ); ?></option>
								<option value="left" <?php selected( $block['alignment'], 'left' ); ?>><?php esc_html_e( 'Left', 'hafenstudios-ads' ); ?></option>
								<option value="right" <?php selected( $block['alignment'], 'right' ); ?>><?php esc_html_e( 'Right', 'hafenstudios-ads' ); ?></option>
								<option value="none" <?php selected( $block['alignment'], 'none' ); ?>><?php esc_html_e( 'None', 'hafenstudios-ads' ); ?></option>
							</select>
						</td>
					</tr>
					<tr class="adjet-inline-only">
						<th scope="row"><label for="adjet-margin"><?php esc_html_e( 'Margin (px)', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="number" id="adjet-margin" name="block[margin]" min="0" value="<?php echo esc_attr( $block['margin'] ); ?>" class="small-text"></td>
					</tr>
					<tr class="adjet-inline-only">
						<th scope="row"><?php esc_html_e( 'Post types', 'hafenstudios-ads' ); ?></th>
						<td>
							<?php foreach ( $post_types as $pt ) : ?>
								<label style="display:inline-block;margin-right:16px;">
									<input type="checkbox" name="block[post_types][]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $block['post_types'], true ) ); ?>>
									<?php echo esc_html( $pt->labels->singular_name ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Applies to automatic placements only.', 'hafenstudios-ads' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Devices', 'hafenstudios-ads' ); ?></th>
						<td>
							<?php foreach ( $devices as $key => $label ) : ?>
								<label style="display:inline-block;margin-right:16px;">
									<input type="checkbox" name="block[devices][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $block['devices'], true ) ); ?>>
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Visibility', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[logged_out_only]" value="1" <?php checked( $block['logged_out_only'] ); ?>> <?php esc_html_e( 'Show to logged-out visitors only', 'hafenstudios-ads' ); ?></label></td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Rotation / group', 'hafenstudios-ads' ); ?></th>
						<td><input type="text" name="block[group]" class="regular-text" value="<?php echo esc_attr( $block['group'] ); ?>" placeholder="header, incontent, sidebar">
						<label style="margin-left:12px;"><?php esc_html_e( 'Weight', 'hafenstudios-ads' ); ?> <input type="number" name="block[weight]" min="1" value="<?php echo esc_attr( $block['weight'] ); ?>" class="small-text"></label>
						<p class="description"><?php esc_html_e( 'Optional: blocks sharing a group name rotate against each other. In automatic placements that only applies to blocks with the same placement, while the shortcode [adjet_ad_group name="header"] rotates the whole group. The winner is picked in the browser, so rotation stays fair even with page caching.', 'hafenstudios-ads' ); ?></p></td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Scheduling', 'hafenstudios-ads' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Start', 'hafenstudios-ads' ); ?> <input type="datetime-local" name="block[starts_at]" value="<?php echo esc_attr( $this->datetime_local_value( $block['starts_at'] ) ); ?>"></label>
							<label style="margin-left:12px;"><?php esc_html_e( 'End', 'hafenstudios-ads' ); ?> <input type="datetime-local" name="block[ends_at]" value="<?php echo esc_attr( $this->datetime_local_value( $block['ends_at'] ) ); ?>"></label>
							<p class="description"><?php esc_html_e( 'Optional: start or end the campaign automatically. Leave empty to keep it always on.', 'hafenstudios-ads' ); ?></p>
						</td>
					</tr>

					<tr class="adjet-adv-heading"><th colspan="2">
						<button type="button" class="adjet-adv-toggle" aria-expanded="false">
							<span class="dashicons dashicons-admin-generic"></span>
							<span class="adjet-adv-label"><?php esc_html_e( 'Advanced', 'hafenstudios-ads' ); ?></span>
							<span class="dashicons dashicons-arrow-down-alt2 adjet-adv-caret"></span>
						</button>
						<p class="description" style="margin:6px 0 0;"><?php esc_html_e( 'Labelling, audience fine-tuning, lazy load, AMP and consent. Rarely needed.', 'hafenstudios-ads' ); ?></p>
					</th></tr>

					<tr class="adjet-advanced-row">
						<th scope="row"><?php esc_html_e( 'Labelling', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[label]" value="1" <?php checked( $block['label'] ); ?>> <?php esc_html_e( 'Show the "Advertisement" label above the ad', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'Text can be changed under Settings. Recommended/required for ads in some countries (e.g. Germany).', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><label for="adjet-minwords"><?php esc_html_e( 'Minimum word count', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="number" id="adjet-minwords" name="block[min_words]" min="0" value="<?php echo esc_attr( $block['min_words'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Auto-placement only on posts with at least this many words (0 = off).', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><label for="adjet-maxperpost"><?php esc_html_e( 'Max. per post', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="number" id="adjet-maxperpost" name="block[max_per_post]" min="0" value="<?php echo esc_attr( $block['max_per_post'] ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Limits how often this block appears per post (0 = unlimited).', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><label for="adjet-exclude-ids"><?php esc_html_e( 'Exclude posts', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-exclude-ids" name="block[exclude_ids]" class="regular-text" value="<?php echo esc_attr( implode( ', ', (array) $block['exclude_ids'] ) ); ?>" placeholder="z. B. 12, 34, 56">
						<p class="description"><?php esc_html_e( 'Post IDs, comma-separated.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><label for="adjet-exclude-terms"><?php esc_html_e( 'Exclude categories/tags', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-exclude-terms" name="block[exclude_terms]" class="regular-text" value="<?php echo esc_attr( implode( ', ', (array) $block['exclude_terms'] ) ); ?>" placeholder="e.g. 3, 8">
						<p class="description"><?php esc_html_e( 'Term IDs (categories, tags, custom taxonomies), comma-separated.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><label for="adjet-include-terms"><?php esc_html_e( 'Show only in categories/tags', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-include-terms" name="block[include_terms]" class="regular-text" value="<?php echo esc_attr( implode( ', ', (array) $block['include_terms'] ) ); ?>" placeholder="e.g. 3, 8">
						<p class="description"><?php esc_html_e( 'Term IDs, comma-separated. Empty = no restriction.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><?php esc_html_e( 'Performance', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[lazy]" value="1" <?php checked( $block['lazy'] ); ?>> <?php esc_html_e( 'Lazy load (only load once the ad enters the viewport)', 'hafenstudios-ads' ); ?></label></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><?php esc_html_e( 'AMP', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[amp_disable]" value="1" <?php checked( $block['amp_disable'] ); ?>> <?php esc_html_e( 'Do not serve on AMP pages (recommended for standard scripts)', 'hafenstudios-ads' ); ?></label></td>
					</tr>
					<tr class="adjet-advanced-row">
						<th scope="row"><?php esc_html_e( 'Consent', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="block[require_consent]" value="1" <?php checked( $block['require_consent'] ); ?>> <?php esc_html_e( 'Serve only after cookie consent', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'The consent cookie is configured under Settings.', 'hafenstudios-ads' ); ?></p></td>
					</tr>

				</table>

				<p class="submit">
					<button type="submit" name="adjet_save" value="1" class="button button-primary"><?php esc_html_e( 'Save Ad Block', 'hafenstudios-ads' ); ?></button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-ads' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'hafenstudios-ads' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}


	/**
	 * Datum für datetime-local Formularfeld formatieren.
	 *
	 * @param string $value Gespeicherter Datumswert.
	 * @return string
	 */
	private function datetime_local_value( $value ) {
		if ( empty( $value ) ) {
			return '';
		}
		$timestamp = strtotime( $value );
		return $timestamp ? gmdate( 'Y-m-d\\TH:i', $timestamp ) : '';
	}

	/**
	 * Assistent: Vorlage feldbasiert ausfüllen statt HTML schreiben.
	 */
	private function render_assistant() {
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$block  = $id ? Adjet_Data::get_block( $id ) : null;
		$tpl_id = $block ? ( isset( $block['template'] ) ? $block['template'] : '' ) : ( isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tpl    = Adjet_Templates::get( $tpl_id );

		if ( ! Adjet_Templates::has_assistant( $tpl ) ) {
			$this->render_editor();
			return;
		}

		$is_pro_tpl = isset( $tpl['tier'] ) && 'pro' === $tpl['tier'];
		$mapper     = Adjet_Templates::mapper( $tpl );
		// KI-Vorschläge für Text-Vorlagen (blueprint/provider); settings-Mapper wie AdSense haben keine Copy.
		$ai_fields  = in_array( $mapper, array( 'blueprint', 'provider' ), true ) ? Adjet_Templates::ai_fields( $tpl ) : array();
		$ai_ready   = Adjet_AI::is_configured();

		// Provider-Mapper (Newsletter): Listen dynamisch laden, Feld-Optionen füllen.
		$provider       = ( 'provider' === $mapper && isset( $tpl['provider'] ) ) ? $tpl['provider'] : '';
		$provider_ready = $provider && Adjet_Newsletter::is_configured( $provider );
		$provider_error = '';
		if ( $provider_ready ) {
			$lists = Adjet_Newsletter::lists( $provider );
			if ( is_wp_error( $lists ) ) {
				$provider_error = $lists->get_error_message();
			} else {
				foreach ( $tpl['fields'] as $i => $f ) {
					if ( isset( $f['key'] ) && 'list' === $f['key'] ) {
						$tpl['fields'][ $i ]['options'] = $lists;
					}
				}
			}
		}

		$values     = $block ? array_merge( Adjet_Templates::default_values( $tpl ), (array) $block['fields'] ) : Adjet_Templates::default_values( $tpl );
		// K1: der cookie_style-Default (flat) gilt nur für NEU angelegte Blöcke.
		// Bestandsblöcke ohne gespeicherten Wert starten auf "Kein Bild", sonst
		// bekämen sie beim nächsten Speichern ungefragt ein Bild verpasst.
		if ( $block && isset( $values['cookie_style'] ) && ! isset( $block['fields']['cookie_style'] ) ) {
			$values['cookie_style'] = 'none';
		}
		$name       = $block ? $block['name'] : $tpl['name'];
		$enabled    = $block ? ! empty( $block['enabled'] ) : false;
		$placement  = $block ? $block['placement'] : ( isset( $tpl['placement'] ) ? $tpl['placement'] : 'before_content' );
		$is_overlay = 'overlay' === ( isset( $tpl['placement'] ) ? $tpl['placement'] : '' );

		$basis     = array();
		$erweitert = array();
		foreach ( $tpl['fields'] as $f ) {
			if ( ! empty( $f['erweitert'] ) ) {
				$erweitert[] = $f;
			} else {
				$basis[] = $f;
			}
		}
		?>
		<div class="wrap adjet-wrap">
			<?php
			/* translators: %s: template name */
			$this->render_brand_header( $block ? __( 'Edit ad', 'hafenstudios-ads' ) : sprintf( __( 'New: %s', 'hafenstudios-ads' ), $tpl['name'] ), __( 'Just fill in the fields, the plugin does the rest. No HTML needed.', 'hafenstudios-ads' ) );
			?>
			<?php $this->render_nav(); ?>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt" style="color:#14a08c;vertical-align:text-bottom"></span> <?php esc_html_e( 'Saved.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<?php $this->render_save_error_notice(); ?>
			<?php if ( $is_pro_tpl && ! Adjet_Features::is_pro() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'This template belongs to Hafenstudios Ads Pro.', 'hafenstudios-ads' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-upgrade' ) ); ?>"><?php esc_html_e( 'Unlock now', 'hafenstudios-ads' ); ?></a></p></div>
			<?php endif; ?>
			<?php if ( $provider && ! $provider_ready ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					printf(
						/* translators: 1: provider name, 2: settings link */
						esc_html__( '%1$s is not connected yet. %2$s, then you can pick the target list. You can still save the ad and add the list later.', 'hafenstudios-ads' ),
						esc_html( ucfirst( $provider ) ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=adjet-settings#adjet-newsletter' ) ) . '">' . esc_html__( 'Connect now', 'hafenstudios-ads' ) . '</a>'
					); // phpcs:ignore WordPress.Security.EscapeOutput
					?>
				</p></div>
			<?php elseif ( $provider_error ) : ?>
				<div class="notice notice-error"><p><?php
				/* translators: %s: error message from the newsletter provider */
				echo esc_html( sprintf( __( 'Newsletter lists could not be loaded: %s', 'hafenstudios-ads' ), $provider_error ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $provider ) { $this->render_optin_notice(); } ?>

			<div class="adjet-assistant">
				<form method="post" id="adjet-assistant-form" action="<?php echo esc_url( admin_url( 'admin.php?page=adjet-ads' ) ); ?>" class="adjet-panel adjet-assistant-form">
					<?php wp_nonce_field( 'adjet_save_assistant', 'adjet_nonce' ); ?>
					<input type="hidden" name="block[id]" value="<?php echo esc_attr( $block ? $block['id'] : 0 ); ?>">
					<input type="hidden" name="block[template]" value="<?php echo esc_attr( $tpl_id ); ?>">
					<input type="hidden" name="block[ad_type]" value="html">

					<div class="adjet-assist-field">
						<label for="adjet-a-name"><?php esc_html_e( 'Name (internal)', 'hafenstudios-ads' ); ?></label>
						<input type="text" id="adjet-a-name" name="block[name]" value="<?php echo esc_attr( $name ); ?>" class="regular-text">
					</div>

					<?php if ( ! empty( $ai_fields ) ) : ?>
						<?php if ( $ai_ready ) : ?>
							<div class="adjet-ai-hook">
								<div class="adjet-ai-head">
									<span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span>
									<div>
										<strong><?php esc_html_e( 'Let the AI suggest', 'hafenstudios-ads' ); ?></strong>
										<span><?php esc_html_e( 'Optionally say what it\'s about. The AI fills the text fields as a suggestion you can freely edit.', 'hafenstudios-ads' ); ?></span>
									</div>
								</div>
								<textarea id="adjet-ai-brief" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'e.g. a newsletter for hobby gardeners, goal: more signups', 'hafenstudios-ads' ); ?>"></textarea>
								<div class="adjet-ai-actions">
									<button type="button" id="adjet-ai-suggest" class="button" data-template="<?php echo esc_attr( $tpl_id ); ?>">
										<span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> <?php esc_html_e( 'Suggestions from the AI', 'hafenstudios-ads' ); ?>
									</button>
									<span id="adjet-ai-status" class="adjet-ai-status" aria-live="polite"></span>
								</div>
								<p class="description adjet-ai-microcopy"><?php esc_html_e( 'Sends the field names, your site name and your hint to Anthropic (via your own account). Nothing else.', 'hafenstudios-ads' ); ?></p>
							</div>
						<?php else : ?>
							<?php
							// Ohne Schlüssel zeigt dasselbe Panel ausgegraut ein fest
							// einkompiliertes Beispiel: kein API-Aufruf, keine
							// Offenlegungspflicht, aber sichtbar, was der Key freischaltet.
							?>
							<div class="adjet-ai-hook adjet-ai-hook--teaser">
								<div class="adjet-ai-head">
									<span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span>
									<div>
										<strong><?php esc_html_e( 'Let the AI suggest', 'hafenstudios-ads' ); ?></strong>
										<span><?php esc_html_e( 'This is how the AI would fill your fields:', 'hafenstudios-ads' ); ?></span>
									</div>
								</div>
								<div class="adjet-ai-example">
									<span class="adjet-ai-example-badge"><?php esc_html_e( 'Example', 'hafenstudios-ads' ); ?></span>
									<?php foreach ( $this->ai_example_values( $ai_fields ) as $ex ) : ?>
										<p><strong><?php echo esc_html( $ex[0] ); ?>:</strong> <?php echo esc_html( $ex[1] ); ?></p>
									<?php endforeach; ?>
								</div>
								<div class="adjet-ai-actions">
									<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-settings#adjet-ai' ) ); ?>"><?php esc_html_e( 'Add your own Claude key', 'hafenstudios-ads' ); ?></a>
								</div>
							</div>
						<?php endif; ?>
					<?php endif; ?>

					<?php foreach ( $basis as $f ) { $this->render_assistant_field( $f, isset( $values[ $f['key'] ] ) ? $values[ $f['key'] ] : '' ); } ?>

					<?php if ( ! $is_overlay ) : ?>
						<div class="adjet-assist-field">
							<label for="adjet-a-placement"><?php esc_html_e( 'Where to show?', 'hafenstudios-ads' ); ?></label>
							<select id="adjet-a-placement" name="block[placement]">
								<option value="before_content" <?php selected( $placement, 'before_content' ); ?>><?php esc_html_e( 'Before content', 'hafenstudios-ads' ); ?></option>
								<option value="after_content" <?php selected( $placement, 'after_content' ); ?>><?php esc_html_e( 'After content', 'hafenstudios-ads' ); ?></option>
								<option value="after_paragraph" <?php selected( $placement, 'after_paragraph' ); ?>><?php esc_html_e( 'After the 2nd paragraph', 'hafenstudios-ads' ); ?></option>
								<option value="manual" <?php selected( $placement, 'manual' ); ?>><?php esc_html_e( 'Manual (shortcode)', 'hafenstudios-ads' ); ?></option>
							</select>
						</div>
					<?php else : ?>
						<input type="hidden" name="block[placement]" value="overlay">
						<p class="description"><?php esc_html_e( 'This ad appears site-wide as an overlay/bar and triggers automatically.', 'hafenstudios-ads' ); ?></p>
					<?php endif; ?>

					<div class="adjet-assist-field adjet-assist-enable">
						<label><input type="checkbox" name="block[enabled]" value="1" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Serve this ad immediately (active)', 'hafenstudios-ads' ); ?></label>
					</div>

					<?php if ( $erweitert ) : ?>
						<button type="button" class="adjet-adv-toggle" aria-expanded="false" style="margin-top:6px;">
							<span class="dashicons dashicons-admin-generic"></span>
							<span><?php esc_html_e( 'Advanced', 'hafenstudios-ads' ); ?></span>
							<span class="dashicons dashicons-arrow-down-alt2 adjet-adv-caret"></span>
						</button>
						<div class="adjet-assist-advanced" style="display:none;">
							<?php foreach ( $erweitert as $f ) { $this->render_assistant_field( $f, isset( $values[ $f['key'] ] ) ? $values[ $f['key'] ] : '' ); } ?>
						</div>
					<?php endif; ?>

					<div class="adjet-assist-actions">
						<button type="submit" name="adjet_save_assistant" value="1" class="button button-primary"><?php esc_html_e( 'Save', 'hafenstudios-ads' ); ?></button>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-templates' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'hafenstudios-ads' ); ?></a>
						<?php if ( 'settings' === $mapper ) : ?>
							<button type="submit" name="adjet_decouple" value="1" class="button adjet-link-btn" title="<?php esc_attr_e( 'Opens the full editor with all options. No longer guided afterwards.', 'hafenstudios-ads' ); ?>"><?php esc_html_e( 'All options (expert editor)', 'hafenstudios-ads' ); ?></button>
						<?php elseif ( 'blueprint' === $mapper ) : ?>
							<button type="submit" name="adjet_decouple" value="1" class="button adjet-link-btn" title="<?php esc_attr_e( 'Switches to the HTML editor. No longer field-based afterwards.', 'hafenstudios-ads' ); ?>"><?php esc_html_e( 'Edit the HTML yourself', 'hafenstudios-ads' ); ?></button>
						<?php endif; ?>
					</div>
				</form>

				<div class="adjet-panel adjet-assist-preview-wrap">
					<div class="adjet-preview-card__head"><strong><?php esc_html_e( 'Live preview', 'hafenstudios-ads' ); ?></strong><span><?php echo 'settings' === $mapper ? esc_html__( 'Sample ad (placeholder).', 'hafenstudios-ads' ) : esc_html__( 'Scripts do not run here.', 'hafenstudios-ads' ); ?></span></div>
					<div id="adjet-assistant-preview" class="adjet-assist-preview"></div>
				</div>
			</div>
		</div>
		<?php
		// Konfiguration für die Live-Vorschau (admin/js/admin.js) an das bereits
		// eingebundene Skript übergeben, statt sie inline auszugeben.
		wp_localize_script(
			'adjet-admin',
			'ADJET_ASSIST',
			array(
				'mapper'    => $mapper,
				'blueprint' => isset( $tpl['blueprint'] ) ? $tpl['blueprint'] : '',
				// K1: die Live-Vorschau löst {{cookie_image}} clientseitig auf.
				'cookieBase'   => ADJET_PLUGIN_URL . 'public/cookies/',
				'cookieStyles' => Adjet_Templates::cookie_styles(),
				'fields'    => array_map(
					function ( $f ) {
						return array(
							'key'  => $f['key'],
							'type' => isset( $f['type'] ) ? $f['type'] : 'text',
						);
					},
					$tpl['fields']
				),
				'i18n'      => array(
					'autoResponsive' => __( 'Auto / responsive', 'hafenstudios-ads' ),
					'anzeige'        => __( 'Ad', 'hafenstudios-ads' ),
				),
			)
		);
	}

	/**
	 * Ein Assistent-Feld nach Typ rendern.
	 *
	 * @param array  $f     Feld-Definition.
	 * @param string $value Aktueller Wert.
	 */
	private function render_assistant_field( $f, $value ) {
		$key     = $f['key'];
		$name    = 'block[fields][' . $key . ']';
		$fid     = 'adjet-f-' . $key;
		$type    = isset( $f['type'] ) ? $f['type'] : 'text';
		$label   = isset( $f['label'] ) ? $f['label'] : $key;
		$help    = isset( $f['help'] ) ? $f['help'] : '';
		$ph      = isset( $f['placeholder'] ) ? $f['placeholder'] : '';
		$pattern = isset( $f['pattern'] ) ? $f['pattern'] : '';
		?>
		<div class="adjet-assist-field">
			<label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $label ); ?><?php if ( ! empty( $f['required'] ) ) : ?> <span class="adjet-req">*</span><?php endif; ?></label>
			<?php if ( 'textarea' === $type ) : ?>
				<textarea id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3" class="large-text"<?php if ( $ph ) : ?> placeholder="<?php echo esc_attr( $ph ); ?>"<?php endif; ?>><?php echo esc_textarea( $value ); ?></textarea>
			<?php elseif ( 'farbe' === $type ) : ?>
				<input type="color" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ? $value : '#14a08c' ); ?>">
			<?php elseif ( 'zahl' === $type ) : ?>
				<input type="number" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" min="0">
			<?php elseif ( 'auswahl' === $type ) : ?>
				<select id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>">
					<?php foreach ( (array) ( isset( $f['options'] ) ? $f['options'] : array() ) as $opt_val => $opt_label ) : ?>
						<option value="<?php echo esc_attr( $opt_val ); ?>" <?php selected( (string) $value, (string) $opt_val ); ?>><?php echo esc_html( $opt_label ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php elseif ( 'cookie' === $type ) : ?>
				<?php $this->render_cookie_picker( $name, (string) $value ); ?>
			<?php elseif ( 'url' === $type ) : ?>
				<input type="url" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $ph ? $ph : 'https://...' ); ?>">
			<?php else : ?>
				<input type="text" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text"<?php if ( $ph ) : ?> placeholder="<?php echo esc_attr( $ph ); ?>"<?php endif; ?><?php if ( $pattern ) : ?> pattern="<?php echo esc_attr( $pattern ); ?>"<?php endif; ?>>
			<?php endif; ?>
			<?php if ( ! empty( $f['ai_alt'] ) && Adjet_AI::is_configured() ) : ?>
				<p class="adjet-ai-alt-row">
					<button type="button" class="button adjet-ai-alt" data-target="<?php echo esc_attr( $key ); ?>" data-source="<?php echo esc_attr( $f['ai_alt'] ); ?>">
						<span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span> <?php esc_html_e( 'Suggest alt text (AI)', 'hafenstudios-ads' ); ?>
					</button>
					<span class="adjet-ai-status" aria-live="polite"></span>
				</p>
				<p class="description"><?php esc_html_e( 'Sends the image to Anthropic (via your own account) and suggests a description you can edit.', 'hafenstudios-ads' ); ?></p>
			<?php endif; ?>
			<?php if ( $help ) : ?><p class="description"><?php echo esc_html( $help ); ?></p><?php endif; ?>
		</div>
		<?php
	}

	/**
	 * K1 "Choose your Cookie": Radio-Grid aus Vorschau-Karten statt Dropdown.
	 *
	 * Karte "Kein Bild" zuerst, dann die vier freien Stile mit ihren WebP-
	 * Thumbnails, dahinter die fünf Pro-Stile als gesperrte Teaser-Karten
	 * (Link auf die Upgrade-Seite, nicht anklickbar als Auswahl). Die Pro-
	 * WebPs liegen nicht in der Free-Linie, deshalb zeigt der Teaser ein
	 * Schloss statt eines Bildes, kein toter Bildpfad.
	 *
	 * @param string $name  Formularfeld-Name (block[fields][cookie_style]).
	 * @param string $value Aktuell gewählter Slug.
	 */
	private function render_cookie_picker( $name, $value ) {
		$labels = array(
			'flat'      => __( 'Flat', 'hafenstudios-ads' ),
			'mascot'    => __( 'Mascot', 'hafenstudios-ads' ),
			'monoline'  => __( 'Monoline', 'hafenstudios-ads' ),
			'realistic' => __( 'Realistic', 'hafenstudios-ads' ),
		);
		$pro_labels = array(
			'comic'      => __( 'Comic', 'hafenstudios-ads' ),
			'clay'       => __( 'Clay', 'hafenstudios-ads' ),
			'3d'         => __( '3D', 'hafenstudios-ads' ),
			'watercolor' => __( 'Watercolor', 'hafenstudios-ads' ),
			'soft'       => __( 'Soft', 'hafenstudios-ads' ),
		);
		$upgrade = admin_url( 'admin.php?page=adjet-upgrade' );
		?>
		<div class="adjet-cookie-grid">
			<label class="adjet-cookie-card">
				<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="none" <?php checked( 'none' === $value || '' === $value ); ?>>
				<span class="adjet-cookie-thumb adjet-cookie-thumb--none" aria-hidden="true"><span class="dashicons dashicons-hidden"></span></span>
				<span class="adjet-cookie-name"><?php esc_html_e( 'No image', 'hafenstudios-ads' ); ?></span>
			</label>
			<?php foreach ( Adjet_Templates::cookie_styles() as $slug ) : ?>
				<label class="adjet-cookie-card">
					<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $value, $slug ); ?>>
					<img class="adjet-cookie-thumb" src="<?php echo esc_url( ADJET_PLUGIN_URL . 'public/cookies/cookie-' . $slug . '.webp' ); ?>" alt="" width="120" height="80" decoding="async">
					<span class="adjet-cookie-name"><?php echo esc_html( isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug ); ?></span>
				</label>
			<?php endforeach; ?>
			<?php foreach ( $pro_labels as $slug => $label ) : ?>
				<a class="adjet-cookie-card adjet-cookie-card--locked" href="<?php echo esc_url( $upgrade ); ?>" title="<?php esc_attr_e( 'Unlock in Pro', 'hafenstudios-ads' ); ?>">
					<span class="adjet-cookie-thumb adjet-cookie-thumb--locked" aria-hidden="true"><span class="dashicons dashicons-lock"></span></span>
					<span class="adjet-cookie-name"><?php echo esc_html( $label ); ?> <span class="adjet-tpl-tier adjet-tpl-tier--pro"><?php esc_html_e( 'Pro', 'hafenstudios-ads' ); ?></span></span>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Fest einkompilierte Beispielwerte für den KI-Teaser (N1): je KI-Feld ein
	 * statischer Text, der zeigt, wie ein Vorschlag aussähe. Kein API-Aufruf.
	 *
	 * @param array $ai_fields KI-Felder der Vorlage (Adjet_Templates::ai_fields).
	 * @return array Liste aus [Label, Beispieltext].
	 */
	private function ai_example_values( $ai_fields ) {
		$examples = array(
			'headline'   => __( 'Finally: order in your ad chaos', 'hafenstudios-ads' ),
			'text'       => __( 'Manage every banner in one place and see what actually gets clicked.', 'hafenstudios-ads' ),
			'button'     => __( 'Try it now', 'hafenstudios-ads' ),
			'link_label' => __( 'See how it works', 'hafenstudios-ads' ),
		);
		$generic  = __( 'A short, concrete line written for your site.', 'hafenstudios-ads' );

		$out = array();
		foreach ( $ai_fields as $f ) {
			$label = isset( $f['label'] ) ? $f['label'] : $f['key'];
			$out[] = array( $label, isset( $examples[ $f['key'] ] ) ? $examples[ $f['key'] ] : $generic );
		}
		return $out;
	}

	/**
	 * AJAX: KI-Vorschläge für die Textfelder eines Assistenten (BYOK Claude).
	 *
	 * Ein Call: Vorlagen-Kontext + Nutzer-Briefing → JSON mit Feldwerten, die
	 * als editierbare Vorschläge in die Felder übernommen werden.
	 */
	public function ajax_ai_suggest() {
		check_ajax_referer( 'adjet_ai_suggest', 'nonce' );
		if ( ! adjet_current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'hafenstudios-ads' ) ), 403 );
		}
		if ( ! Adjet_AI::is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'No Anthropic API key stored. Add it under Settings.', 'hafenstudios-ads' ) ), 400 );
		}

		$tpl_id = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
		$brief  = isset( $_POST['brief'] ) ? sanitize_textarea_field( wp_unslash( $_POST['brief'] ) ) : '';
		$tpl    = Adjet_Templates::get( $tpl_id );
		$fields = ( $tpl && in_array( Adjet_Templates::mapper( $tpl ), array( 'blueprint', 'provider' ), true ) ) ? Adjet_Templates::ai_fields( $tpl ) : array();

		if ( ! $tpl || empty( $fields ) ) {
			wp_send_json_error( array( 'message' => __( 'This template has no AI text fields.', 'hafenstudios-ads' ) ), 400 );
		}

		// JSON-Schema aus den KI-Feldern bauen (erzwingt valide Ausgabe).
		$properties = array();
		$required   = array();
		$labels     = array();
		foreach ( $fields as $f ) {
			$key   = $f['key'];
			$label = isset( $f['label'] ) ? $f['label'] : $key;
			$hint  = ( isset( $f['type'] ) && 'textarea' === $f['type'] ) ? __( 'one or two short sentences', 'hafenstudios-ads' ) : __( 'very short, a few words', 'hafenstudios-ads' );
			$properties[ $key ] = array(
				'type'        => 'string',
				'description' => $label . ' (' . $hint . ')',
			);
			$required[] = $key;
			$labels[]   = $label;
		}
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);

		$site_name = wp_strip_all_tags( get_bloginfo( 'name' ) );
		$site_desc = wp_strip_all_tags( get_bloginfo( 'description' ) );
		$tpl_name  = isset( $tpl['name'] ) ? $tpl['name'] : '';
		$tpl_desc  = isset( $tpl['desc'] ) ? $tpl['desc'] : '';

		$system = __( 'You are an advertising copywriter for WordPress websites. You write concise, concrete, high-converting copy in a direct, friendly voice. No exaggerations, no empty superlatives, no clickbait. Reply with the requested fields only.', 'hafenstudios-ads' );
		// Copy in der Sprache der Website statt hart Englisch: eine spanische
		// Site soll spanische Anzeigentexte bekommen.
		$system .= ' ' . sprintf(
			/* translators: %s: site language code, e.g. de-DE */
			__( 'Write the copy in the site language: %s.', 'hafenstudios-ads' ),
			get_bloginfo( 'language' )
		);

		$user  = sprintf(
			/* translators: 1: site name, 2: site description, 3: template name, 4: template purpose, 5: field list */
			__( 'Website: "%1$s" – %2$s. Ad template: "%3$s" (%4$s). Fill in the fields: %5$s.', 'hafenstudios-ads' ),
			$site_name,
			$site_desc ? $site_desc : __( 'no description provided', 'hafenstudios-ads' ),
			$tpl_name,
			$tpl_desc,
			implode( ', ', $labels )
		);
		if ( '' !== $brief ) {
			$user .= "\n\n" . __( 'Additional context from the user:', 'hafenstudios-ads' ) . ' ' . $brief;
		}

		$result = Adjet_AI::structured( array(
			'system'     => $system,
			'messages'   => array( array( 'role' => 'user', 'content' => $user ) ),
			'schema'     => $schema,
			'max_tokens' => 700,
		) );

		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'AI request failed.', 'hafenstudios-ads' ) ), 502 );
		}

		// Nur bekannte KI-Feld-Keys übernehmen, sauber bereinigt.
		$allowed = wp_list_pluck( $fields, 'key' );
		$out     = array();
		foreach ( (array) $result['data'] as $k => $v ) {
			$k = sanitize_key( $k );
			if ( in_array( $k, $allowed, true ) && is_scalar( $v ) ) {
				$out[ $k ] = sanitize_textarea_field( (string) $v );
			}
		}
		if ( empty( $out ) ) {
			wp_send_json_error( array( 'message' => __( 'The AI did not return matching fields.', 'hafenstudios-ads' ) ), 502 );
		}

		wp_send_json_success( array( 'fields' => $out ) );
	}

	/**
	 * AJAX: Verbindungstest für den gespeicherten Claude-Key (N3).
	 *
	 * Ein minimaler messages()-Aufruf mit dem gewählten Modell validiert Key
	 * und Modellzugang in einem. Bewusst nur der GESPEICHERTE Key: nie einen
	 * unverschlüsselt mitgeschickten Key testen.
	 */
	public function ajax_ai_test() {
		check_ajax_referer( 'adjet_ai_test', 'nonce' );
		if ( ! adjet_current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'hafenstudios-ads' ) ), 403 );
		}
		if ( ! Adjet_AI::is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'No Anthropic API key stored. Add it under Settings.', 'hafenstudios-ads' ) ), 400 );
		}

		$result = Adjet_AI::messages( array(
			'messages'   => array( array( 'role' => 'user', 'content' => 'Reply with OK only.' ) ),
			'max_tokens' => 256,
			'timeout'    => 15,
		) );

		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'AI request failed.', 'hafenstudios-ads' ) ), 502 );
		}

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: %s: model ID, e.g. claude-opus-5 */
				__( 'Connection works: %s answered.', 'hafenstudios-ads' ),
				Adjet_AI::model()
			),
		) );
	}

	/**
	 * AJAX: Alt-Text-Vorschlag aus dem Anzeigenbild via Vision (F3).
	 *
	 * Das Bild geht bevorzugt als base64 aus der Mediathek an die API
	 * (funktioniert auf Staging und hinter Basic-Auth), sonst als URL.
	 */
	public function ajax_ai_alt() {
		check_ajax_referer( 'adjet_ai_alt', 'nonce' );
		if ( ! adjet_current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'hafenstudios-ads' ) ), 403 );
		}
		if ( ! Adjet_AI::is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'No Anthropic API key stored. Add it under Settings.', 'hafenstudios-ads' ) ), 400 );
		}

		$url    = isset( $_POST['image'] ) ? esc_url_raw( wp_unslash( $_POST['image'] ) ) : '';
		$source = Adjet_AI::image_source( $url );
		if ( is_wp_error( $source ) ) {
			wp_send_json_error( array( 'message' => $source->get_error_message() ), 400 );
		}

		$system = __( 'You write concise, descriptive alt text for advertising images. One sentence, no "image of" phrasing, mention any text visible on the image.', 'hafenstudios-ads' );
		$system .= ' ' . sprintf(
			/* translators: %s: site language code, e.g. de-DE */
			__( 'Write the copy in the site language: %s.', 'hafenstudios-ads' ),
			get_bloginfo( 'language' )
		);

		$result = Adjet_AI::structured( array(
			'system'     => $system,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'   => 'image',
							'source' => $source,
						),
						array(
							'type' => 'text',
							'text' => __( 'Write the alt text for this ad image.', 'hafenstudios-ads' ),
						),
					),
				),
			),
			'schema'     => array(
				'type'                 => 'object',
				'properties'           => array(
					'alt' => array( 'type' => 'string' ),
				),
				'required'             => array( 'alt' ),
				'additionalProperties' => false,
			),
			'max_tokens' => 300,
		) );

		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'AI request failed.', 'hafenstudios-ads' ) ), 502 );
		}
		$alt = isset( $result['data']['alt'] ) && is_scalar( $result['data']['alt'] ) ? sanitize_text_field( (string) $result['data']['alt'] ) : '';
		if ( '' === $alt ) {
			wp_send_json_error( array( 'message' => __( 'The AI did not return matching fields.', 'hafenstudios-ads' ) ), 502 );
		}

		wp_send_json_success( array( 'alt' => $alt ) );
	}

	/**
	 * AJAX: Statistik-Einordnung (F4). Aggregierte Zahlen der letzten 30 Tage
	 * an die KI, 3 bis 5 Sätze Einordnung plus genau eine Empfehlung zurück.
	 *
	 * Der Prompt trägt den B1-Messwechsel aus 2.1.0 als Kontext mit und
	 * beantwortet die Frage "warum sinken meine Impressionen", bevor sie im
	 * Support landet. Es gehen NUR Aggregatwerte raus, nie Besucherdaten.
	 */
	public function ajax_ai_stats() {
		check_ajax_referer( 'adjet_ai_stats', 'nonce' );
		if ( ! adjet_current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'hafenstudios-ads' ) ), 403 );
		}
		if ( ! Adjet_AI::is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'No Anthropic API key stored. Add it under Settings.', 'hafenstudios-ads' ) ), 400 );
		}

		$series = Adjet_Stats::daily_series( 30 );
		$week   = Adjet_Stats::week_summary();
		$totals = Adjet_Stats::totals( 30 );
		$blocks = Adjet_Data::get_blocks();

		$lines   = array();
		$lines[] = 'Daily impressions, last 30 days: ' . implode( ',', array_map( 'intval', isset( $series['impressions'] ) ? $series['impressions'] : array() ) );
		$lines[] = 'Daily clicks, last 30 days: ' . implode( ',', array_map( 'intval', isset( $series['clicks'] ) ? $series['clicks'] : array() ) );
		$lines[] = sprintf(
			'This week since Monday: %d impressions, %d clicks. Same weekday span of the previous week: %d impressions, %d clicks.',
			(int) $week['impressions'],
			(int) $week['clicks'],
			(int) $week['prev_impressions'],
			(int) $week['prev_clicks']
		);
		foreach ( $blocks as $block ) {
			$bid     = (int) $block['id'];
			$impr    = isset( $totals[ $bid ]['impression'] ) ? (int) $totals[ $bid ]['impression'] : 0;
			$clk     = isset( $totals[ $bid ]['click'] ) ? (int) $totals[ $bid ]['click'] : 0;
			// The rate goes in pre-formatted: a float placeholder always writes a
			// decimal POINT, and the model is told to answer in the site
			// language, so a German answer used to quote "3.55%" back - which
			// reads as a thousands separator over here.
			$lines[] = sprintf(
				'Ad block "%s" (%s): %d impressions, %d clicks, %s CTR, 30 days.',
				wp_strip_all_tags( $block['name'] ? $block['name'] : '#' . $bid ),
				empty( $block['enabled'] ) ? 'inactive' : 'active',
				$impr,
				$clk,
				adjet_ctr_label( Adjet_Stats::ctr( $clk, $impr ) )
			);
		}

		$system = __( 'You analyse the local ad statistics of a WordPress site. Reply with 3 to 5 plain sentences of interpretation plus exactly one actionable recommendation. No greetings, no lists, no exaggeration.', 'hafenstudios-ads' );
		$system .= ' ' . sprintf(
			/* translators: %s: site language code, e.g. de-DE */
			__( 'Write the copy in the site language: %s.', 'hafenstudios-ads' ),
			get_bloginfo( 'language' )
		);
		// B1-Kontext fest im Prompt: der Messwechsel ist die erwartbare Rückfrage.
		$system .= ' Context: since plugin version 2.1.0 impressions are only counted when an ad is actually visible (at least half of it inside the viewport). Compared with 2.0.0, impression counts therefore drop and CTR rises; that is expected and not a delivery problem.';

		$result = Adjet_AI::messages( array(
			'system'     => $system,
			'messages'   => array( array( 'role' => 'user', 'content' => implode( "\n", $lines ) ) ),
			'max_tokens' => 600,
		) );

		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'AI request failed.', 'hafenstudios-ads' ) ), 502 );
		}

		wp_send_json_success( array( 'text' => wp_strip_all_tags( (string) $result['text'] ) ) );
	}

	/**
	 * Statistik-Seite.
	 */
	public function render_stats_page() {
		$days       = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification
		$totals     = Adjet_Stats::totals( $days );
		$blocks     = Adjet_Data::get_blocks();
		$chart_days = $days > 0 ? $days : 30;
		$series     = Adjet_Stats::daily_series( $chart_days );
		// Issue 2: consent banners out of the ad table, into their own
		// section with columns that say what the numbers mean.
		$system_blocks = array_values( array_filter( $blocks, 'adjet_is_system_block' ) );
		$ad_blocks     = array_values( array_filter( $blocks, static function ( $b ) {
			return ! adjet_is_system_block( $b );
		} ) );
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( __( 'Statistics', 'hafenstudios-ads' ), __( 'See at a glance which ads are picking up steam.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<div class="adjet-panel">
			<p>
				<?php esc_html_e( 'Period:', 'hafenstudios-ads' ); ?>
				<?php
				foreach ( array( 7, 30, 90, 0 ) as $d ) {
					$url   = add_query_arg( array( 'page' => 'adjet-stats', 'days' => $d ), admin_url( 'admin.php' ) );
					/* translators: %d: number of days */
					$label = $d ? sprintf( __( '%d days', 'hafenstudios-ads' ), $d ) : __( 'Total', 'hafenstudios-ads' );
					printf(
						'<a href="%s" class="button %s" style="margin-right:6px;">%s</a>',
						esc_url( $url ),
						( (int) $days === $d ) ? 'button-primary' : '',
						esc_html( $label )
					);
				}
				?>
			</p>
			<?php $this->render_stats_chart( $series, $chart_days ); ?>
			<?php if ( Adjet_AI::is_configured() && ! empty( $blocks ) ) : ?>
				<div class="adjet-ai-stats">
					<button type="button" id="adjet-ai-stats" class="button">
						<span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span> <?php esc_html_e( 'Let the AI read the numbers', 'hafenstudios-ads' ); ?>
					</button>
					<span id="adjet-ai-stats-status" class="adjet-ai-status" aria-live="polite"></span>
					<div id="adjet-ai-stats-result" class="adjet-ai-answer" style="display:none;" aria-live="polite"></div>
					<p class="description"><?php esc_html_e( 'Sends the aggregated totals of the last 30 days to Anthropic (via your own account). Never visitor data.', 'hafenstudios-ads' ); ?></p>
				</div>
			<?php endif; ?>
			<table class="wp-list-table widefat fixed striped">
				<thead><tr>
					<th><?php esc_html_e( 'Ad Block', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Impressions', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'Clicks', 'hafenstudios-ads' ); ?></th>
					<th><?php esc_html_e( 'CTR', 'hafenstudios-ads' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $ad_blocks ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No ad blocks yet.', 'hafenstudios-ads' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $ad_blocks as $block ) : ?>
						<?php
						$bid  = (int) $block['id'];
						$impr = isset( $totals[ $bid ]['impression'] ) ? (int) $totals[ $bid ]['impression'] : 0;
						$clk  = isset( $totals[ $bid ]['click'] ) ? (int) $totals[ $bid ]['click'] : 0;
						$ctr  = Adjet_Stats::ctr( $clk, $impr );
						?>
						<tr>
							<td><strong><?php echo esc_html( $block['name'] ? $block['name'] : '#' . $bid ); ?></strong></td>
							<td><?php echo esc_html( number_format_i18n( $impr ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $clk ) ); ?></td>
							<td><?php echo esc_html( adjet_ctr_label( $ctr ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'Impressions/clicks are tracked client-side. Numbers may vary due to ad or tracking blockers.', 'hafenstudios-ads' ); ?></p>
			<?php $this->render_system_table( $system_blocks, $totals, false ); ?>
			<?php // K2 (2.1.0): gesperrte Teaser-Zeile, die Consent-Statistik selbst liefert das Pro-Add-on. ?>
			<div class="adjet-stats-teaser">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<strong><?php esc_html_e( 'Consent rate of your cookie banner', 'hafenstudios-ads' ); ?></strong>
				<span class="adjet-tpl-tier adjet-tpl-tier--pro"><?php esc_html_e( 'Pro', 'hafenstudios-ads' ); ?></span>
				<span class="adjet-stats-teaser-text"><?php esc_html_e( 'Pro counts banner views, accepts and declines as daily aggregates per block and shows the consent rate right here. No cookies, no visitor data.', 'hafenstudios-ads' ); ?></span>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-upgrade' ) ); ?>"><?php esc_html_e( 'Unlock in Pro', 'hafenstudios-ads' ); ?></a>
			</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Split test page: the variants of one rotation group next to each other.
	 *
	 * Same slug as in Pro (adjet-splittests), so bookmarks and links survive an
	 * upgrade. Read-only: nothing on this page changes a block.
	 */
	public function render_splittest_page() {
		$groups   = Adjet_SplitTest::groups();
		// Groups formed before the start-date option existed get their date
		// here, the first time anyone looks at the page.
		Adjet_SplitTest::sync_started();
		$settings = Adjet_Data::get_settings();
		$days     = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification
		$current  = Adjet_SplitTest::selected_group( $groups );
		$analysis = '' !== $current ? Adjet_SplitTest::analyze( $groups[ $current ], $days, $current ) : array();
		$leader   = isset( $analysis['leader'] ) ? (int) $analysis['leader'] : 0;
		$started  = '' !== $current ? Adjet_SplitTest::started_at( $current ) : '';
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( __( 'Split-Tests', 'hafenstudios-ads' ), __( 'Let your variants run against each other and see which one is ahead.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>

			<?php if ( empty( $settings['stats_enabled'] ) ) : ?>
				<div class="adjet-panel"><div class="adjet-empty">
					<strong><?php esc_html_e( 'Local statistics are switched off.', 'hafenstudios-ads' ); ?></strong>
					<span><?php esc_html_e( 'Without impressions and clicks there is nothing to compare here.', 'hafenstudios-ads' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-settings#adjet-stats-setting' ) ); ?>"><?php esc_html_e( 'Switch them on', 'hafenstudios-ads' ); ?></a></span>
				</div></div>
			<?php elseif ( empty( $groups ) ) : ?>
				<div class="adjet-panel"><div class="adjet-empty">
					<strong><?php esc_html_e( 'No split test yet.', 'hafenstudios-ads' ); ?></strong>
					<span><?php esc_html_e( 'Give two or more ad blocks the same group name (field "Rotation / group") and the same placement. They rotate against each other from then on and show up here as a test. Blocks of one group in different placements are shown side by side instead of alternating, so they are not a test and not listed here.', 'hafenstudios-ads' ); ?></span>
				</div></div>
			<?php else : ?>
				<div class="adjet-panel adjet-splittest-card">
					<div class="adjet-splittest-head">
						<h2><span class="dashicons dashicons-randomize" aria-hidden="true"></span> <?php echo esc_html( $current ); ?></h2>
						<span class="adjet-splittest-meta"><?php
						/* translators: %d: number of variants */
						printf( esc_html__( '%d variants', 'hafenstudios-ads' ), count( $groups[ $current ] ) ); ?></span>
					</div>
					<p>
						<?php esc_html_e( 'Period:', 'hafenstudios-ads' ); ?>
						<?php
						foreach ( array( 7, 30, 90, 0 ) as $d ) {
							$url = add_query_arg( array( 'page' => 'adjet-splittests', 'days' => $d ), admin_url( 'admin.php' ) );
							/* translators: %d: number of days */
							$label = $d ? sprintf( __( '%d days', 'hafenstudios-ads' ), $d ) : __( 'Total', 'hafenstudios-ads' );
							printf(
								'<a href="%s" class="button %s" style="margin-right:6px;">%s</a>',
								esc_url( $url ),
								( (int) $days === $d ) ? 'button-primary' : '',
								esc_html( $label )
							);
						}
						?>
					</p>
					<?php if ( '' !== $started ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: date the test group was formed */
								esc_html__( 'Counted since %s, the day this test was formed. Anything the blocks collected before that stays out of the comparison.', 'hafenstudios-ads' ),
								esc_html( date_i18n( get_option( 'date_format' ), strtotime( $started ) ) )
							);
							?>
						</p>
					<?php endif; ?>
					<?php
					if ( empty( $analysis['consent'] ) ) {
						$this->render_splittest_gauge( $analysis['variants'] );
					}
					?>
					<table class="wp-list-table widefat fixed striped">
						<thead><tr>
							<th><?php esc_html_e( 'Variant', 'hafenstudios-ads' ); ?></th>
							<th><?php esc_html_e( 'Status', 'hafenstudios-ads' ); ?></th>
							<th><?php esc_html_e( 'Weight', 'hafenstudios-ads' ); ?></th>
							<th><?php esc_html_e( 'Impressions', 'hafenstudios-ads' ); ?></th>
							<th><?php esc_html_e( 'Clicks', 'hafenstudios-ads' ); ?></th>
							<th><?php esc_html_e( 'CTR', 'hafenstudios-ads' ); ?></th>
							<th></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $analysis['variants'] as $v ) : ?>
							<?php $is_leader = ( $leader && $leader === (int) $v['id'] ); ?>
							<tr<?php echo $is_leader ? ' class="adjet-variant-winner"' : ''; ?>>
								<td><strong><?php echo esc_html( $v['name'] ); ?></strong></td>
								<td><span class="adjet-badge <?php echo $v['enabled'] ? 'adjet-badge--on' : 'adjet-badge--off'; ?>"><?php echo $v['enabled'] ? esc_html__( 'Active', 'hafenstudios-ads' ) : esc_html__( 'Paused', 'hafenstudios-ads' ); ?></span></td>
								<td><?php echo esc_html( number_format_i18n( $v['weight'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $v['impressions'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $v['clicks'] ) ); ?></td>
								<td><?php echo esc_html( adjet_ctr_label( $v['ctr'] ) ); ?></td>
								<td><?php if ( $is_leader ) : ?><span class="adjet-winner-badge"><?php esc_html_e( 'Ahead right now', 'hafenstudios-ads' ); ?></span><?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description">
						<?php if ( ! empty( $analysis['consent'] ) ) : ?>
							<?php esc_html_e( 'This group contains a cookie banner. Its buttons set a cookie instead of counting as a click, so accepting is never measured and the rate below it says nothing. Compare banners in Pro, which measures the consent rate, or move the banner into a group of its own.', 'hafenstudios-ads' ); ?>
						<?php elseif ( $leader ) : ?>
							<?php
							/* translators: %s: difference in percentage points, e.g. 0.10 */
							printf( esc_html__( 'The lead is %s percentage points.', 'hafenstudios-ads' ), esc_html( number_format_i18n( isset( $analysis['gap'] ) ? $analysis['gap'] : 0, 2 ) ) );
							?>
							<?php esc_html_e( 'That is the standing in the selected period, not a verdict. With small gaps the order can be different tomorrow.', 'hafenstudios-ads' ); ?>
						<?php else : ?>
							<?php
							/* translators: %s: minimum number of impressions per variant */
							printf( esc_html__( 'Nobody is ahead yet. Two variants need at least %s impressions each in this period, and their rates have to differ.', 'hafenstudios-ads' ), esc_html( number_format_i18n( Adjet_SplitTest::MIN_IMPRESSIONS ) ) );
							?>
						<?php endif; ?>
					</p>
					<div class="adjet-stats-teaser">
						<span class="dashicons dashicons-lock" aria-hidden="true"></span>
						<strong><?php esc_html_e( 'Is the lead real?', 'hafenstudios-ads' ); ?></strong>
						<span class="adjet-tpl-tier adjet-tpl-tier--pro"><?php esc_html_e( 'Pro', 'hafenstudios-ads' ); ?></span>
						<span class="adjet-stats-teaser-text"><?php esc_html_e( 'Pro answers that: a significance test between the leader and the runner-up, the uplift in percent, taking the winner over with one click, and an AI suggestion for the next variant.', 'hafenstudios-ads' ); ?></span>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-upgrade' ) ); ?>"><?php esc_html_e( 'Unlock in Pro', 'hafenstudios-ads' ); ?></a>
					</div>
				</div>

				<?php if ( count( $groups ) > 1 ) : ?>
					<div class="adjet-panel">
						<h2><?php esc_html_e( 'Your other rotation groups', 'hafenstudios-ads' ); ?></h2>
						<p class="description"><?php esc_html_e( 'All of them keep rotating. One at a time is evaluated here, and you decide which.', 'hafenstudios-ads' ); ?></p>
						<table class="wp-list-table widefat fixed striped">
							<tbody>
							<?php foreach ( $groups as $group => $blocks ) : ?>
								<?php if ( $group === $current ) { continue; } ?>
								<tr>
									<td><strong><?php echo esc_html( $group ); ?></strong></td>
									<td><?php
									/* translators: %d: number of variants */
									printf( esc_html__( '%d variants', 'hafenstudios-ads' ), count( $blocks ) ); ?></td>
									<td><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'adjet-splittests', 'action' => 'select_test', 'group' => $group ), admin_url( 'admin.php' ) ), 'adjet_select_test_' . $group ) ); ?>"><?php esc_html_e( 'Evaluate this test', 'hafenstudios-ads' ); ?></a></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p class="description"><?php esc_html_e( 'Pro evaluates all of your tests at the same time.', 'hafenstudios-ads' ); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The data gauge of the free split test page, as inline SVG.
	 *
	 * Same instrument as Pro's significance gauge, honestly filled: the
	 * needle shows DATA PROGRESS (the weakest running variant against the
	 * impression threshold), and the dial zones that would grade the
	 * confidence stay greyed out with a lock. Free never claims
	 * significance; it shows that the answer exists and where it lives.
	 *
	 * @param array $variants Variants from Adjet_SplitTest::analyze().
	 */
	private function render_splittest_gauge( $variants ) {
		$threshold = Adjet_SplitTest::MIN_IMPRESSIONS;
		$progress  = Adjet_SplitTest::data_progress( $variants );

		$weakest = null;
		foreach ( $variants as $v ) {
			if ( ! empty( $v['enabled'] ) ) {
				$weakest = null === $weakest ? (int) $v['impressions'] : min( $weakest, (int) $v['impressions'] );
			}
		}
		$weakest = null === $weakest ? 0 : $weakest;

		// Half circle: 180 degrees is the left end, 0 the right end. SVG
		// coordinates concatenate from round(): PHP stringifies floats with a
		// decimal point regardless of locale, which is exactly what SVG needs.
		$arc = static function ( $from, $to, $r ) {
			return 'M ' . round( 120 + $r * cos( deg2rad( $from ) ), 1 ) . ' ' . round( 120 - $r * sin( deg2rad( $from ) ), 1 )
				. ' A ' . $r . ' ' . $r . ' 0 0 1 '
				. round( 120 + $r * cos( deg2rad( $to ) ), 1 ) . ' ' . round( 120 - $r * sin( deg2rad( $to ) ), 1 );
		};
		$needle = deg2rad( 180 * ( 1 - $progress ) );
		$nx     = round( 120 + 74 * cos( $needle ), 1 );
		$ny     = round( 120 - 74 * sin( $needle ), 1 );
		?>
		<div class="adjet-gauge">
			<svg viewBox="0 0 240 132" role="img" aria-label="<?php esc_attr_e( 'Data progress of this split test', 'hafenstudios-ads' ); ?>">
				<?php // The confidence zones, greyed: judging them is Pro's job. ?>
				<path d="<?php echo esc_attr( $arc( 180, 120, 90 ) ); ?>" fill="none" stroke="#d8dce1" stroke-width="14" stroke-linecap="round" />
				<path d="<?php echo esc_attr( $arc( 118, 62, 90 ) ); ?>" fill="none" stroke="#c9ced5" stroke-width="14" />
				<path d="<?php echo esc_attr( $arc( 60, 0, 90 ) ); ?>" fill="none" stroke="#b9c0c8" stroke-width="14" stroke-linecap="round" />
				<?php // Lock on the dial: the grading is there, it is just not free. ?>
				<text x="120" y="72" text-anchor="middle" font-size="16" fill="#8a919c" aria-hidden="true">&#128274;</text>
				<line x1="120" y1="120" x2="<?php echo esc_attr( $nx ); ?>" y2="<?php echo esc_attr( $ny ); ?>" stroke="#15171c" stroke-width="3" stroke-linecap="round" />
				<circle cx="120" cy="120" r="5" fill="#15171c" />
				<text x="26" y="131" font-size="10" fill="#8a919c">0</text>
				<text x="214" y="131" text-anchor="end" font-size="10" fill="#8a919c"><?php echo esc_html( number_format_i18n( $threshold ) ); ?></text>
			</svg>
			<p class="adjet-gauge-caption">
				<?php
				printf(
					/* translators: 1: impressions of the weakest running variant, 2: impressions each variant needs */
					esc_html__( 'The needle shows data progress: the weakest running variant has %1$s of the %2$s impressions it needs.', 'hafenstudios-ads' ),
					esc_html( number_format_i18n( $weakest ) ),
					esc_html( number_format_i18n( $threshold ) )
				);
				?>
			</p>
			<p class="adjet-gauge-lock">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<?php esc_html_e( 'Whether the lead is solid is what Adjet Pro works out.', 'hafenstudios-ads' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-upgrade' ) ); ?>"><?php esc_html_e( 'Unlock in Pro', 'hafenstudios-ads' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Verlaufs-Chart (Impressionen/Klicks pro Tag) als serverseitiges SVG rendern.
	 *
	 * @param array $series  Ergebnis von Adjet_Stats::daily_series().
	 * @param int   $days    Zeitraum in Tagen (für Beschriftung).
	 * @param bool  $compact Sparkline-Modus: nur die Kurven, ohne Legende,
	 *                       Datumsleiste und Leer-Hinweis (für den Wochenkopf).
	 */
	private function render_stats_chart( $series, $days, $compact = false ) {
		$labels = isset( $series['labels'] ) ? $series['labels'] : array();
		$impr   = isset( $series['impressions'] ) ? array_map( 'intval', $series['impressions'] ) : array();
		$clk    = isset( $series['clicks'] ) ? array_map( 'intval', $series['clicks'] ) : array();
		$n      = count( $labels );

		$sum_impr = array_sum( $impr );
		$sum_clk  = array_sum( $clk );

		// Zeichenfläche.
		$w       = 720;
		$h       = $compact ? 90 : 220;
		$pad_l   = 6;
		$pad_r   = 6;
		$pad_t   = 12;
		$pad_b   = 10;
		$inner_w = $w - $pad_l - $pad_r;
		$inner_h = $h - $pad_t - $pad_b;
		$base_y  = $h - $pad_b;
		$max     = max( 1, $impr ? max( $impr ) : 0, $clk ? max( $clk ) : 0 );

		$px = static function ( $i ) use ( $n, $inner_w, $pad_l ) {
			return $n > 1 ? $pad_l + ( $i / ( $n - 1 ) ) * $inner_w : $pad_l;
		};
		$py = static function ( $v ) use ( $max, $inner_h, $pad_t ) {
			return $pad_t + ( $inner_h - ( $v / $max ) * $inner_h );
		};

		$impr_pts = array();
		$clk_pts  = array();
		foreach ( $impr as $i => $v ) {
			$impr_pts[] = round( $px( $i ), 1 ) . ',' . round( $py( $v ), 1 );
		}
		foreach ( $clk as $i => $v ) {
			$clk_pts[] = round( $px( $i ), 1 ) . ',' . round( $py( $v ), 1 );
		}
		$impr_line = implode( ' ', $impr_pts );
		$clk_line  = implode( ' ', $clk_pts );
		$area_pts  = round( $px( 0 ), 1 ) . ',' . round( $base_y, 1 ) . ' ' . $impr_line . ' ' . round( $px( max( 0, $n - 1 ) ), 1 ) . ',' . round( $base_y, 1 );

		$first = $n ? $this->short_date( $labels[0] ) : '';
		$last  = $n ? $this->short_date( $labels[ $n - 1 ] ) : '';
		?>
		<div class="adjet-chart-card<?php echo $compact ? ' adjet-chart-card--mini' : ''; ?>">
			<?php if ( ! $compact ) : ?>
			<div class="adjet-chart-legend">
				<span class="adjet-chart-key adjet-chart-key--impr"><?php
				/* translators: %s: total impressions, formatted */
				printf( esc_html__( 'Impressions: %s', 'hafenstudios-ads' ), esc_html( number_format_i18n( $sum_impr ) ) ); ?></span>
				<span class="adjet-chart-key adjet-chart-key--clk"><?php
				/* translators: %s: total clicks, formatted */
				printf( esc_html__( 'Clicks: %s', 'hafenstudios-ads' ), esc_html( number_format_i18n( $sum_clk ) ) ); ?></span>
				<span class="adjet-chart-range"><?php
				/* translators: %d: number of days in the selected range */
				printf( esc_html__( 'last %d days', 'hafenstudios-ads' ), (int) $days ); ?></span>
			</div>
			<?php endif; ?>
			<?php if ( $n < 2 || ( 0 === $sum_impr && 0 === $sum_clk ) ) : ?>
				<?php if ( ! $compact ) : ?>
					<p class="adjet-chart-empty"><?php esc_html_e( 'No data for this period yet.', 'hafenstudios-ads' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<div class="adjet-chart">
					<svg viewBox="0 0 <?php echo esc_attr( $w . ' ' . $h ); ?>" role="img" aria-label="<?php esc_attr_e( 'Impressions and clicks per day', 'hafenstudios-ads' ); ?>">
						<line x1="<?php echo esc_attr( $pad_l ); ?>" y1="<?php echo esc_attr( $base_y ); ?>" x2="<?php echo esc_attr( $w - $pad_r ); ?>" y2="<?php echo esc_attr( $base_y ); ?>" class="adjet-chart-axis" vector-effect="non-scaling-stroke" />
						<polygon points="<?php echo esc_attr( $area_pts ); ?>" class="adjet-chart-area" />
						<polyline points="<?php echo esc_attr( $impr_line ); ?>" class="adjet-chart-line adjet-chart-line--impr" vector-effect="non-scaling-stroke" />
						<polyline points="<?php echo esc_attr( $clk_line ); ?>" class="adjet-chart-line adjet-chart-line--clk" vector-effect="non-scaling-stroke" />
					</svg>
					<?php if ( ! $compact ) : ?>
						<div class="adjet-chart-xlabels"><span><?php echo esc_html( $first ); ?></span><span><?php echo esc_html( $last ); ?></span></div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Kurzes, lokalisiertes Datum (z. B. „5. Jul") aus Y-m-d.
	 *
	 * @param string $ymd Datum als Y-m-d.
	 * @return string
	 */
	private function short_date( $ymd ) {
		$ts = strtotime( $ymd );
		return $ts ? date_i18n( 'j. M', $ts ) : $ymd;
	}

	/**
	 * Einstellungen-Seite.
	 */
	public function render_settings_page() {
		$settings   = Adjet_Data::get_settings();
		$ai_key_set = Adjet_Data::has_ai_key();
		$ai_models  = Adjet_AI::models();
		$ai_cfg_key = Adjet_Encryption::has_config_key();
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( __( 'Settings', 'hafenstudios-ads' ), __( 'Fine-tuning for labelling, consent and clean delivery.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=adjet-settings' ) ); ?>" class="adjet-panel">
				<?php wp_nonce_field( 'adjet_save_settings', 'adjet_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="adjet-adsense-client"><?php esc_html_e( 'AdSense Publisher ID', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-adsense-client" name="settings[adsense_client]" class="regular-text" value="<?php echo esc_attr( $settings['adsense_client'] ); ?>" placeholder="ca-pub-1234567890123456">
						<p class="description"><?php esc_html_e( 'Optional default for the AdSense Wizard. The plugin accepts ca-pub IDs or plain numbers and normalizes them safely.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'AdSense Auto Ads', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="settings[adsense_auto_ads]" value="1" <?php checked( ! empty( $settings['adsense_auto_ads'] ) ); ?>> <?php esc_html_e( 'Load the Google AdSense Auto Ads script on the frontend', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'Only enable if you use AdSense and the privacy/consent side of the integration is sorted.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-label-text"><?php esc_html_e( 'Ad label text', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-label-text" name="settings[label_text]" class="regular-text" value="<?php echo esc_attr( $settings['label_text'] ); ?>"></td>
					</tr>
					<tr id="adjet-consent">
						<th scope="row"><label for="adjet-consent-cookie"><?php esc_html_e( 'Consent cookie name', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-consent-cookie" name="settings[consent_cookie]" class="regular-text" value="<?php echo esc_attr( $settings['consent_cookie'] ); ?>" placeholder="z. B. cookie_consent">
						<p class="description"><?php esc_html_e( 'Name of the cookie that signals consent (e.g. from Borlabs, Complianz, Cookiebot). Empty = no consent gating.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-consent-value"><?php esc_html_e( 'Expected cookie value', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="text" id="adjet-consent-value" name="settings[consent_value]" class="regular-text" value="<?php echo esc_attr( $settings['consent_value'] ); ?>" placeholder="optional, z. B. marketing">
						<p class="description"><?php esc_html_e( 'Optional substring the cookie value must contain. Empty = cookie existence is enough.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr id="adjet-stats-setting">
						<th scope="row"><?php esc_html_e( 'Local statistics', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="settings[stats_enabled]" value="1" <?php checked( ! empty( $settings['stats_enabled'] ) ); ?>> <?php esc_html_e( 'Count anonymous impressions and clicks locally in this WordPress installation', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'No data is sent to hafenstudios. With statistics disabled, lazy loading and consent features remain available.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstalling', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="settings[delete_data]" value="1" <?php checked( ! empty( $settings['delete_data'] ) ); ?>> <?php esc_html_e( 'Delete all data on uninstall', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default: deleting the plugin leaves your ad blocks, settings and statistics untouched, so reinstalling picks up where you left off. Switch it on only if you want everything removed for good.', 'hafenstudios-ads' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Editor access', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="settings[editor_access]" value="1" <?php checked( ! empty( $settings['editor_access'] ) ); ?>> <?php esc_html_e( 'Allow editors (role "Editor") to manage ads', 'hafenstudios-ads' ); ?></label>
						<p class="description"><?php esc_html_e( 'Grants the manage_adjet capability to the editor role. Administrators always have access.', 'hafenstudios-ads' ); ?></p></td>
					</tr>

					<tr id="adjet-ai" class="adjet-settings-heading">
						<th colspan="2">
							<h2><span class="dashicons dashicons-superhero-alt" aria-hidden="true"></span> <?php esc_html_e( 'AI suggestions (BYOK)', 'hafenstudios-ads' ); ?>
								<?php if ( $ai_key_set ) : ?>
									<span class="adjet-badge adjet-badge--on"><?php
									printf(
										/* translators: %s: model name */
										esc_html__( 'Active (%s)', 'hafenstudios-ads' ),
										esc_html( $ai_models[ Adjet_AI::model() ] )
									);
									?></span>
								<?php else : ?>
									<span class="adjet-badge adjet-badge--off"><?php esc_html_e( 'Not set up', 'hafenstudios-ads' ); ?></span>
								<?php endif; ?>
							</h2>
							<p class="description" style="font-weight:400;margin-top:4px;"><?php esc_html_e( 'Optional: store your own Claude API key. The AI can then fill titles, copy and buttons in the assistant as editable suggestions. The key is stored encrypted and used server-side only.', 'hafenstudios-ads' ); ?></p>
							<p class="description" style="font-weight:400;margin-top:4px;">
								<?php esc_html_e( 'The plugin never calls external services on its own. The AI is the one deliberate exception: it only runs when you store a key AND click a button. One click, one request, never automatic.', 'hafenstudios-ads' ); ?>
								<?php esc_html_e( 'What is transferred, depending on the button: field names, your site name and description, the hint you type, the ad image (alt text) or aggregated statistics totals. Never transferred: visitor data, IP addresses, e-mail addresses, raw statistics, page content or telemetry. The key never leaves your server.', 'hafenstudios-ads' ); ?>
								<a href="<?php echo esc_url( adjet_manual_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'What exactly is transferred?', 'hafenstudios-ads' ); ?> <span aria-hidden="true">↗</span></a>
							</p>
						</th>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-ai-key"><?php esc_html_e( 'Anthropic API key', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<input type="password" id="adjet-ai-key" name="settings[anthropic_api_key]" class="regular-text" autocomplete="new-password" value="" style="max-width:520px;width:100%" placeholder="<?php echo esc_attr( $ai_key_set ? '•••••••• ' . __( '(saved – leave empty to keep)', 'hafenstudios-ads' ) : 'sk-ant-…' ); ?>">
							<?php if ( $ai_key_set ) : ?>
								<label style="display:inline-block;margin-left:10px;"><input type="checkbox" name="settings[anthropic_api_key_clear]" value="1"> <?php esc_html_e( 'Remove key', 'hafenstudios-ads' ); ?></label>
								<p style="margin-top:8px;">
									<button type="button" id="adjet-ai-test" class="button"><?php esc_html_e( 'Test connection', 'hafenstudios-ads' ); ?></button>
									<span id="adjet-ai-test-result" class="adjet-ai-status" aria-live="polite"></span>
								</p>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'Your key is stored encrypted on your server. Requests go directly from your site to Anthropic using your account — nothing runs through ours.', 'hafenstudios-ads' ); ?>
							</p>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to the Anthropic console */
									esc_html__( 'Create your own key in the %s. Charges apply per Anthropic\'s pricing (only for actual usage).', 'hafenstudios-ads' ),
									'<a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener">console.anthropic.com</a>'
								); // phpcs:ignore WordPress.Security.EscapeOutput
								?>
							</p>
							<?php if ( ! $ai_cfg_key ) : ?>
								<p class="description"><?php
									printf(
										/* translators: %s: constant name */
										esc_html__( 'Recommendation: define %s in your wp-config.php so the key and the encrypted value are not stored in the same database.', 'hafenstudios-ads' ),
										'<code>ADJET_SECRET_KEY</code>'
									); // phpcs:ignore WordPress.Security.EscapeOutput
								?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-ai-model"><?php esc_html_e( 'AI model', 'hafenstudios-ads' ); ?></label></th>
						<td>
							<select id="adjet-ai-model" name="settings[ai_model]">
								<?php foreach ( $ai_models as $mid => $mlabel ) : ?>
									<option value="<?php echo esc_attr( $mid ); ?>" <?php selected( isset( $settings['ai_model'] ) ? $settings['ai_model'] : 'claude-opus-5', $mid ); ?>><?php echo esc_html( $mlabel ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'For short ad copy a fast model is plenty; Opus delivers the finest quality.', 'hafenstudios-ads' ); ?></p>
							<p class="description">
								<?php esc_html_e( 'Cost per suggestion: Opus 5 and Opus 4.8 roughly 1 to 2 cents, Sonnet 5 under 1 cent, Haiku 4.5 well under 1 cent (Anthropic list prices, as of August 2026; exact prices in the manual).', 'hafenstudios-ads' ); ?>
								<?php esc_html_e( 'Billing runs through your own Anthropic account, not through Hafenstudios Ads.', 'hafenstudios-ads' ); ?>
							</p>
							<?php if ( $ai_key_set ) : ?>
								<?php $ai_usage = Adjet_AI::usage(); ?>
								<p class="description">
									<?php
									printf(
										/* translators: 1: number of AI calls this month, 2: number of tokens this month */
										esc_html__( 'This month: %1$s AI calls, %2$s tokens.', 'hafenstudios-ads' ),
										esc_html( number_format_i18n( $ai_usage['calls'] ) ),
										esc_html( number_format_i18n( $ai_usage['input_tokens'] + $ai_usage['output_tokens'] ) )
									);
									?>
									<a href="https://console.anthropic.com/settings/usage" target="_blank" rel="noopener"><?php esc_html_e( 'Exact costs in your Anthropic console', 'hafenstudios-ads' ); ?> <span aria-hidden="true">↗</span></a>
								</p>
							<?php endif; ?>
						</td>
					</tr>

					<tr id="adjet-newsletter" class="adjet-settings-heading">
						<th colspan="2">
							<h2><span class="dashicons dashicons-email-alt" aria-hidden="true"></span> <?php esc_html_e( 'Newsletter integration', 'hafenstudios-ads' ); ?></h2>
							<p class="description" style="font-weight:400;margin-top:4px;"><?php esc_html_e( 'Optional: connect one or more providers so the newsletter templates add signups straight to your list. The provider handles the double opt-in. Every token is stored encrypted.', 'hafenstudios-ads' ); ?></p>
						</th>
					</tr>
					<?php
					$adjet_np     = array(
						'sendfox'    => array(
							'label' => __( 'SendFox access token', 'hafenstudios-ads' ),
							'ph'    => __( 'Personal access token from SendFox', 'hafenstudios-ads' ),
							'link'  => 'https://sendfox.com/account',
							'hint'  => __( 'Account → Access token', 'hafenstudios-ads' ),
						),
						'mailerlite' => array(
							'label' => __( 'MailerLite API token', 'hafenstudios-ads' ),
							'ph'    => __( 'API token from MailerLite', 'hafenstudios-ads' ),
							'link'  => 'https://dashboard.mailerlite.com/integrations/api',
							'hint'  => __( 'Integrations → API', 'hafenstudios-ads' ),
						),
						'brevo'      => array(
							'label' => __( 'Brevo API key', 'hafenstudios-ads' ),
							'ph'    => __( 'API key (v3) from Brevo', 'hafenstudios-ads' ),
							'link'  => 'https://app.brevo.com/settings/keys/api',
							'hint'  => __( 'SMTP & API → API keys', 'hafenstudios-ads' ),
						),
						'mailchimp'  => array(
							'label' => __( 'Mailchimp API key', 'hafenstudios-ads' ),
							'ph'    => __( 'API key including the -usXX suffix', 'hafenstudios-ads' ),
							'link'  => 'https://admin.mailchimp.com/account/api/',
							'hint'  => __( 'Account → Extras → API keys', 'hafenstudios-ads' ),
						),
						'kit'        => array(
							'label' => __( 'Kit (ConvertKit) API key', 'hafenstudios-ads' ),
							'ph'    => __( 'V4 API key from Kit', 'hafenstudios-ads' ),
							'link'  => 'https://app.kit.com/account_settings/developer',
							'hint'  => __( 'Settings → Developer → API Keys', 'hafenstudios-ads' ),
						),
					);
					$adjet_pnames = Adjet_Newsletter::providers();
					foreach ( $adjet_np as $adjet_pid => $adjet_pmeta ) :
						$adjet_pset = Adjet_Data::has_provider_token( $adjet_pid );
						?>
						<tr>
							<th scope="row"><label for="adjet-<?php echo esc_attr( $adjet_pid ); ?>-token"><?php echo esc_html( $adjet_pmeta['label'] ); ?></label></th>
							<td>
								<input type="password" id="adjet-<?php echo esc_attr( $adjet_pid ); ?>-token" name="settings[<?php echo esc_attr( $adjet_pid ); ?>_token]" class="regular-text" autocomplete="new-password" value="" style="max-width:520px;width:100%" placeholder="<?php echo esc_attr( $adjet_pset ? '•••••••• ' . __( '(saved – leave empty to keep)', 'hafenstudios-ads' ) : $adjet_pmeta['ph'] ); ?>">
								<?php if ( $adjet_pset ) : ?>
									<label style="display:inline-block;margin-left:10px;"><input type="checkbox" name="settings[<?php echo esc_attr( $adjet_pid ); ?>_token_clear]" value="1"> <?php esc_html_e( 'Remove token', 'hafenstudios-ads' ); ?></label>
									<span class="adjet-badge adjet-badge--on" style="margin-left:8px;"><?php esc_html_e( 'connected', 'hafenstudios-ads' ); ?></span>
								<?php endif; ?>
								<p class="description">
									<?php
									$adjet_pname = isset( $adjet_pnames[ $adjet_pid ] ) ? $adjet_pnames[ $adjet_pid ] : ucfirst( $adjet_pid );
									/* translators: %s: provider name, e.g. SendFox */
									$adjet_acct = sprintf( __( '%s account', 'hafenstudios-ads' ), $adjet_pname );
									printf(
										/* translators: 1: link to the provider account, 2: navigation hint inside the provider */
										esc_html__( 'Create the token in your %1$s (%2$s). After saving you can pick the target list in the newsletter template.', 'hafenstudios-ads' ),
										'<a href="' . esc_url( $adjet_pmeta['link'] ) . '" target="_blank" rel="noopener">' . esc_html( $adjet_acct ) . '</a>',
										esc_html( $adjet_pmeta['hint'] )
									); // phpcs:ignore WordPress.Security.EscapeOutput
									?>
								</p>
							</td>
						</tr>
						<?php if ( 'brevo' === $adjet_pid ) : ?>
							<tr>
								<th scope="row"><label for="adjet-brevo-doi-template"><?php esc_html_e( 'Brevo double opt-in template ID', 'hafenstudios-ads' ); ?></label></th>
								<td>
									<input type="number" id="adjet-brevo-doi-template" name="settings[brevo_doi_template]" class="small-text" min="0" value="<?php echo esc_attr( (int) $settings['brevo_doi_template'] ? (int) $settings['brevo_doi_template'] : '' ); ?>">
									<p class="description"><?php esc_html_e( 'The ID of a double opt-in template in your Brevo account, under Campaigns and then Templates; the template must be of the double opt-in type.', 'hafenstudios-ads' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="adjet-brevo-doi-redirect"><?php esc_html_e( 'Brevo double opt-in redirect URL', 'hafenstudios-ads' ); ?></label></th>
								<td>
									<input type="url" id="adjet-brevo-doi-redirect" name="settings[brevo_doi_redirect]" class="regular-text" value="<?php echo esc_attr( $settings['brevo_doi_redirect'] ); ?>" placeholder="https://example.com/thank-you/">
									<p class="description"><?php esc_html_e( 'Where the visitor lands after clicking the confirmation link. With both fields set, signups run through Brevo\'s double opt-in flow and the visitor gets a confirmation mail. Leave them empty for direct entry; the form then confirms the signup without promising a mail.', 'hafenstudios-ads' ); ?></p>
								</td>
							</tr>
						<?php endif; ?>
					<?php endforeach; ?>
				</table>
				<p class="submit"><button type="submit" name="adjet_save_settings" value="1" class="button button-primary"><?php esc_html_e( 'Save settings', 'hafenstudios-ads' ); ?></button></p>
			</form>
			<div class="adjet-section-gap" aria-hidden="true"></div>
			<div class="adjet-panel adjet-note-panel">
			<h2><?php esc_html_e( 'Note for consent tools', 'hafenstudios-ads' ); ?></h2>
			<p class="description"><?php esc_html_e( 'If consent is granted after the page has loaded, the tool can fire the following event so waiting ads appear immediately:', 'hafenstudios-ads' ); ?></p>
			<p><code>document.dispatchEvent(new Event('adjet:consent-updated'));</code></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Import/Export-Seite.
	 */
	public function render_tools_page() {
		?>
		<div class="wrap adjet-wrap adjet-engine">
			<?php $this->render_brand_header( __( 'Import / Export', 'hafenstudios-ads' ), __( 'Move your ad settings safely or back them up as JSON.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<div class="adjet-panel">

			<?php if ( isset( $_GET['imported'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php
				/* translators: %d: number of imported ad blocks */
				printf( esc_html__( '%d ad block(s) imported.', 'hafenstudios-ads' ), absint( $_GET['imported'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['import_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( rawurldecode( wp_unslash( $_GET['import_error'] ) ) ); // phpcs:ignore WordPress.Security ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Export', 'hafenstudios-ads' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=adjet-tools' ) ); ?>">
				<?php wp_nonce_field( 'adjet_tools', 'adjet_tools_nonce' ); ?>
				<p><?php esc_html_e( 'Download all ad blocks and settings as a JSON file.', 'hafenstudios-ads' ); ?></p>
				<p><button type="submit" name="adjet_export" value="1" class="button button-primary"><?php esc_html_e( 'Download export', 'hafenstudios-ads' ); ?></button></p>
			</form>

			<div class="adjet-section-gap" aria-hidden="true"></div>

			<h2><?php esc_html_e( 'Import', 'hafenstudios-ads' ); ?></h2>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin.php?page=adjet-tools' ) ); ?>">
				<?php wp_nonce_field( 'adjet_tools', 'adjet_tools_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="adjet-import-file"><?php esc_html_e( 'JSON file', 'hafenstudios-ads' ); ?></label></th>
						<td><input type="file" id="adjet-import-file" name="import_file" accept="application/json,.json"></td>
					</tr>
					<tr>
						<th scope="row"><label for="adjet-import-text"><?php esc_html_e( 'or paste JSON', 'hafenstudios-ads' ); ?></label></th>
						<td><textarea id="adjet-import-text" name="import_text" rows="6" class="large-text code"></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'hafenstudios-ads' ); ?></th>
						<td><label><input type="checkbox" name="import_replace" value="1"> <?php esc_html_e( 'Replace existing ad blocks (instead of appending)', 'hafenstudios-ads' ); ?></label></td>
					</tr>
				</table>
				<p class="submit"><button type="submit" name="adjet_import" value="1" class="button button-primary"><?php esc_html_e( 'Import', 'hafenstudios-ads' ); ?></button></p>
			</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Vorlagen-Galerie: Free-Vorlagen zum Übernehmen, Pro-Vorlagen als Teaser.
	 */
	public function render_templates_page() {
		$templates = Adjet_Templates::all();
		?>
		<div class="wrap adjet-wrap">
			<?php $this->render_brand_header( __( 'Templates', 'hafenstudios-ads' ), __( 'Ready-made ad templates: pick one, apply, adjust. Premium templates unlock with Pro.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<?php if ( isset( $_GET['tpl_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This template is only available with Hafenstudios Ads Pro.', 'hafenstudios-ads' ); ?></p></div>
			<?php endif; ?>
			<div class="adjet-toolbar">
				<span><?php esc_html_e( 'Pick a template and just fill in the fields, no HTML needed.', 'hafenstudios-ads' ); ?></span>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'adjet-ads', 'action' => 'new', 'raw' => 1 ), admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Start empty (custom HTML)', 'hafenstudios-ads' ); ?></a>
			</div>
			<div class="adjet-tpl-grid">
				<?php
				foreach ( $templates as $tpl ) :
					$is_pro = isset( $tpl['tier'] ) && 'pro' === $tpl['tier'];
					$locked = $is_pro && ! Adjet_Features::is_pro();
					$accent = isset( $tpl['accent'] ) ? $tpl['accent'] : '#14a08c';
					?>
					<div class="adjet-tpl-card<?php echo $locked ? ' is-locked' : ''; ?>" style="--tpl-accent:<?php echo esc_attr( $accent ); ?>">
						<div class="adjet-tpl-top">
							<span class="adjet-tpl-icon"><?php echo esc_html( isset( $tpl['icon'] ) ? $tpl['icon'] : '▦' ); ?></span>
							<?php if ( $is_pro ) : ?>
								<span class="adjet-tpl-tier adjet-tpl-tier--pro"><?php esc_html_e( 'Pro', 'hafenstudios-ads' ); ?></span>
							<?php else : ?>
								<span class="adjet-tpl-tier"><?php esc_html_e( 'Free', 'hafenstudios-ads' ); ?></span>
							<?php endif; ?>
						</div>
						<span class="adjet-tpl-cat"><?php echo esc_html( isset( $tpl['category'] ) ? $tpl['category'] : '' ); ?></span>
						<h3 class="adjet-tpl-name"><?php echo esc_html( $tpl['name'] ); ?></h3>
						<p class="adjet-tpl-desc"><?php echo esc_html( isset( $tpl['desc'] ) ? $tpl['desc'] : '' ); ?></p>
						<div class="adjet-tpl-foot">
							<?php if ( $locked ) : ?>
								<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=adjet-upgrade' ) ); ?>"><?php esc_html_e( 'Unlock in Pro', 'hafenstudios-ads' ); ?></a>
							<?php else : ?>
								<?php
								$use_url = wp_nonce_url(
									add_query_arg(
										array(
											'page'     => 'adjet-templates',
											'action'   => 'use',
											'template' => $tpl['id'],
										),
										admin_url( 'admin.php' )
									),
									'adjet_use_template_' . $tpl['id']
								);
								?>
								<a class="button button-primary" href="<?php echo esc_url( $use_url ); ?>"><?php esc_html_e( 'Use', 'hafenstudios-ads' ); ?></a>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Upgrade-Seite (nur im Free-Modus im Menü sichtbar).
	 */
	public function render_upgrade_page() {
		$url = Adjet_Features::upgrade_url();
		// Nur Features bewerben, die es wirklich gibt (B1 2.0.0: Paywall-,
		// Spin-to-Win- und „Popup-Serien"-Claims flogen raus, weil auch Pro
		// sie nie geliefert hat; die Adblock-Rate misst Free gar nicht).
		$features = array(
			array( '🪟', __( 'Overlay templates', 'hafenstudios-ads' ), __( 'Welcome mat, discount popup and slide-in box, ready to use.', 'hafenstudios-ads' ) ),
			array( '🗂️', __( 'Google Ad Manager & video ads', 'hafenstudios-ads' ), __( 'GAM slots via gpt.js and video ads from YouTube, Vimeo or your own video file.', 'hafenstudios-ads' ) ),
			array( '🎯', __( 'Full trigger engine', 'hafenstudios-ads' ), __( 'Scroll depth, after N page views, inactivity and more exit intents.', 'hafenstudios-ads' ) ),
			// K4 (2.1.0): Geo-Hinweis inkl. Consent-Banner-Varianten je Länderliste.
			array( '🧭', __( 'Referrer, geo & time targeting', 'hafenstudios-ads' ), __( 'Show ads only to search, external or direct visitors, only in chosen countries and only on chosen weekdays and hours – checked in the browser, cache-proof. Even the consent banner can vary by country: strict for the EU, slim elsewhere.', 'hafenstudios-ads' ) ),
			// K3 (2.1.0): Split-Test-Teaser nennt auch Consent-A/B mit Zustimmungsquote.
			array( '🧪', __( 'Unlimited split tests + AI', 'hafenstudios-ads' ), __( 'Unlimited tests, automatic winner promotion with significance testing and AI variant suggestions. Consent banners A/B test too, measured by consent rate instead of CTR.', 'hafenstudios-ads' ) ),
			array( '🛡️', __( 'Adblock recovery', 'hafenstudios-ads' ), __( 'Win back the money ad blockers cost you.', 'hafenstudios-ads' ) ),
			array( '📈', __( 'Revenue & geo statistics', 'hafenstudios-ads' ), __( 'Revenue per ad, broken down by country and device, export as CSV.', 'hafenstudios-ads' ) ),
			array( '⚖️', __( 'Affiliate & lead power templates', 'hafenstudios-ads' ), __( 'Comparison box, ad slider and content locker light.', 'hafenstudios-ads' ) ),
		);
		?>
		<div class="wrap adjet-wrap">
			<?php $this->render_brand_header( __( 'Upgrade to Hafenstudios Ads Pro', 'hafenstudios-ads' ), __( 'More from every ad: overlays, triggers, split tests and adblock recovery.', 'hafenstudios-ads' ) ); ?>
			<?php $this->render_nav(); ?>
			<div class="adjet-panel adjet-upsell">
				<div class="adjet-upsell-head">
					<div>
						<h2><?php esc_html_e( 'Hafenstudios Ads Pro', 'hafenstudios-ads' ); ?></h2>
						<p><?php esc_html_e( 'Fairly priced, renewal always at the same price. Your free version stays fully functional.', 'hafenstudios-ads' ); ?></p>
					</div>
					<div class="adjet-upsell-price">
						<span class="adjet-upsell-amount">59 €<small>/Jahr</small></span>
						<a class="button button-primary button-hero" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get Pro', 'hafenstudios-ads' ); ?></a>
					</div>
				</div>
				<div class="adjet-upsell-grid">
					<?php foreach ( $features as $f ) : ?>
						<div class="adjet-upsell-feat">
							<span class="adjet-upsell-ic"><?php echo esc_html( $f[0] ); ?></span>
							<div><strong><?php echo esc_html( $f[1] ); ?></strong><span><?php echo esc_html( $f[2] ); ?></span></div>
						</div>
					<?php endforeach; ?>
				</div>
				<p class="adjet-upsell-note"><?php esc_html_e( 'The purchase is handled by Freemius (reseller), including a 30-day money-back guarantee. Hafenstudios Ads Pro is a separate add-on that hooks into this plugin.', 'hafenstudios-ads' ); ?></p>
			</div>
		</div>
		<?php
	}
}
