<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST-API für Adjet (Namespace adjet/v1).
 *
 * Auth über WordPress (z. B. Application Passwords); Berechtigung via
 * adjet_current_user_can() (manage_adjet oder manage_options).
 */
class Adjet_REST {

	/**
	 * Singleton-Instanz.
	 *
	 * @var Adjet_REST|null
	 */
	private static $instance = null;

	/**
	 * REST-Namespace.
	 */
	const NS = 'adjet/v1';

	/**
	 * Instanz holen.
	 *
	 * @return Adjet_REST
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Konstruktor: Routen registrieren.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Berechtigungsprüfung für alle Endpunkte.
	 *
	 * @return bool
	 */
	public function permissions_check() {
		return adjet_current_user_can();
	}

	/**
	 * Routen registrieren.
	 */
	public function register_routes() {
		register_rest_route(
			self::NS,
			'/blocks',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_blocks' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_block' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/blocks/(?P<id>\d+)',
			array(
				'args' => array(
					'id' => array(
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param );
						},
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_block' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_block' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_block' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_stats' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'days' => array(
						'default'           => 30,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		// Öffentlicher Newsletter-Opt-in: Besucher tragen ihre E-Mail ein.
		// Abgesichert per Honeypot + Rate-Limit (kein Login nötig; bewusst
		// kein Nonce – Begründung im optin()-Callback).
		register_rest_route(
			self::NS,
			'/optin',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'optin' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Rohdaten eines Requests (JSON-Body bevorzugt, sonst Params).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function request_data( $request ) {
		$data = $request->get_json_params();
		if ( ! is_array( $data ) || empty( $data ) ) {
			$data = $request->get_params();
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * GET /blocks – alle Ad-Blöcke.
	 *
	 * @return WP_REST_Response
	 */
	public function get_blocks() {
		return rest_ensure_response( array_values( Adjet_Data::get_blocks() ) );
	}

	/**
	 * GET /blocks/<id> – einzelner Ad-Block.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_block( $request ) {
		$block = Adjet_Data::get_block( (int) $request['id'] );
		if ( ! $block ) {
			return new WP_Error( 'adjet_not_found', __( 'Ad block not found.', 'hafenstudios-ads' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $block );
	}

	/**
	 * POST /blocks – neuen Ad-Block anlegen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function create_block( $request ) {
		$data       = $this->request_data( $request );
		$data['id'] = 0; // Immer neu anlegen.
		$id         = Adjet_Data::save_block( $data );
		if ( ! $id ) {
			return new WP_Error( 'adjet_save_failed', __( 'Saving failed.', 'hafenstudios-ads' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( Adjet_Data::get_block( $id ) );
	}

	/**
	 * PUT/PATCH /blocks/<id> – Ad-Block (teilweise) aktualisieren.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_block( $request ) {
		$id       = (int) $request['id'];
		$existing = Adjet_Data::get_block( $id );
		if ( ! $existing ) {
			return new WP_Error( 'adjet_not_found', __( 'Ad block not found.', 'hafenstudios-ads' ), array( 'status' => 404 ) );
		}
		// Teil-Update: gesendete Felder über den bestehenden Block legen.
		$data       = array_merge( $existing, $this->request_data( $request ) );
		$data['id'] = $id;
		if ( ! Adjet_Data::save_block( $data ) ) {
			return new WP_Error( 'adjet_save_failed', __( 'Saving failed.', 'hafenstudios-ads' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( Adjet_Data::get_block( $id ) );
	}

	/**
	 * DELETE /blocks/<id> – Ad-Block löschen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_block( $request ) {
		$id = (int) $request['id'];
		if ( ! Adjet_Data::get_block( $id ) ) {
			return new WP_Error( 'adjet_not_found', __( 'Ad block not found.', 'hafenstudios-ads' ), array( 'status' => 404 ) );
		}
		Adjet_Data::delete_block( $id );
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * GET /stats – aggregierte Impressionen/Klicks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_stats( $request ) {
		$days = (int) $request['days'];
		return rest_ensure_response(
			array(
				'days'   => $days,
				'totals' => Adjet_Stats::totals( $days ),
			)
		);
	}

	/**
	 * GET /settings – globale Einstellungen.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings() {
		return rest_ensure_response( Adjet_Data::get_settings() );
	}

	/**
	 * PUT/PATCH /settings – Einstellungen (teilweise) aktualisieren.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_settings( $request ) {
		$current = Adjet_Data::get_settings();
		$data    = array_merge( $current, $this->request_data( $request ) );
		Adjet_Data::save_settings( $data );

		// Editor-Zugriff entsprechend der gespeicherten Einstellung angleichen.
		$settings = Adjet_Data::get_settings();
		adjet_sync_editor_cap( ! empty( $settings['editor_access'] ) );

		return rest_ensure_response( $settings );
	}

	/**
	 * POST /optin – öffentlicher Newsletter-Opt-in.
	 *
	 * The answer no longer depends on whether the provider knows the address:
	 * same status, same text, same fields.
	 *
	 * ponytail: the RUNTIME is still a side channel. The provider call is
	 * synchronous, and a new signup costs more work over there (create the
	 * contact, send the confirmation) than a rejection. The only brake is the
	 * rate limit of five attempts per IP. Closing it needs a queue that
	 * answers immediately and asks the provider afterwards, or a deliberately
	 * levelled response time.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function optin( $request ) {
		$data = $this->request_data( $request );

		// Honeypot: gefülltes Feld = Bot → stumm „ok", ohne etwas zu tun.
		// Byteweise dieselbe Antwort wie eine echte Anmeldung: ein fehlendes
		// message-Feld hätte in einer einzigen Anfrage verraten, dass der
		// Versuch verworfen wurde, und wer das erkennt, stellt seinen Client
		// darauf ein.
		if ( ! empty( $data['adjet_hp'] ) ) {
			// The block is resolved exactly like on the real path, so the
			// trap's answer stays byte for byte the answer of a real signup
			// for the same block, whatever message that block earns.
			$hp_block = isset( $data['block_id'] ) ? Adjet_Data::get_block( absint( $data['block_id'] ) ) : null;
			return $this->optin_success( $hp_block );
		}

		// Bewusst KEINE Nonce-Pflicht: WP-Nonces gelten 12-24 h, Seiten liegen aber oft
		// tagelang im Page-/Edge-Cache – ein eingebackener Nonce würde den Opt-in für
		// alle Besucher brechen. Honeypot, Rate-Limit und Double-Opt-in beim Anbieter
		// sichern den ohnehin öffentlichen Endpoint ab.

		// Rate-Limit pro IP (max. 5 Versuche in 10 Minuten). Die IP kommt aus
		// adjet_client_ip(): der CF-Connecting-IP-Header zählt nur, wenn der
		// Betreiber per ADJET_BEHIND_CF zusichert, dass Cloudflare davor steht –
		// sonst wäre der Header fälschbar und das Limit wertlos.
		$key  = 'adjet_optin_' . md5( adjet_client_ip() );
		$hits = (int) get_transient( $key );
		if ( $hits >= 5 ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Too many attempts. Please try again later.', 'hafenstudios-ads' ) ), 429 );
		}
		set_transient( $key, $hits + 1, 10 * MINUTE_IN_SECONDS );

		// E-Mail und Block prüfen.
		$email = isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '';
		if ( ! is_email( $email ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Please enter a valid e-mail address.', 'hafenstudios-ads' ) ), 400 );
		}
		$block_id = isset( $data['block_id'] ) ? absint( $data['block_id'] ) : 0;
		$block    = $block_id ? Adjet_Data::get_block( $block_id ) : null;
		if ( ! $block || empty( $block['enabled'] ) || empty( $block['provider'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'This signup is currently unavailable.', 'hafenstudios-ads' ) ), 400 );
		}

		$result = Adjet_Newsletter::subscribe(
			$email,
			isset( $block['provider_list'] ) ? $block['provider_list'] : '',
			'',
			$block['provider']
		);
		if ( is_wp_error( $result ) ) {
			// Never the provider's own sentence: it says whether an address is
			// already on the list, in the provider's language, to anyone who
			// asks. Adjet_Newsletter::subscribe() has already turned every
			// address case into a success, so what arrives here is our problem,
			// not the visitor's.
			//
			// Three states, three codes, so monitoring does not sit and wait
			// for a recovery that never comes:
			// 502: we never reached the provider (DNS, timeout, TLS).
			// 503: the provider answered but cannot deliver right now.
			// 500: our own setup is broken (no token, no list picked, token
			//      rejected). Waiting does not help with any of those.
			switch ( $result->get_error_code() ) {
				case 'adjet_transport':
					$status = 502;
					break;
				case 'adjet_http':
					$status = 503;
					break;
				default:
					$status = 500;
			}
			return new WP_REST_Response(
				array( 'ok' => false, 'message' => __( 'Signup is not possible right now. Please try again later.', 'hafenstudios-ads' ) ),
				$status
			);
		}

		return $this->optin_success( $block );
	}

	/**
	 * The answer of a successful signup.
	 *
	 * One place for two exits (honeypot and real signup): that is the only way
	 * to guarantee both deliver the same bytes.
	 *
	 * The message promises only what actually happens. Every provider here
	 * confirms by mail, with one exception: Brevo WITHOUT its double opt-in
	 * flow writes the contact directly and sends nothing. Promising a mail
	 * there was the dishonest half of the old behaviour; "You are signed up."
	 * is what really happened. The message depends only on the block's
	 * configuration, never on the address, so nothing leaks.
	 *
	 * @param array|null $block The block the signup belongs to.
	 * @return WP_REST_Response
	 */
	private function optin_success( $block = null ) {
		$direct = $block && isset( $block['provider'] ) && 'brevo' === $block['provider'] && ! Adjet_Newsletter::brevo_doi_configured();

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => $direct
					? __( 'You are signed up.', 'hafenstudios-ads' )
					: __( 'Almost done! Please confirm the signup in your inbox.', 'hafenstudios-ads' ),
			),
			200
		);
	}
}
