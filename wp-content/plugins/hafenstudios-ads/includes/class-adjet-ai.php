<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * KI-Client (Anthropic Claude, BYOK).
 *
 * Alle Aufrufe laufen serverseitig über wp_remote_post – der API-Key verlässt
 * nie den Server. Kein Composer/SDK nötig (self-contained). Muster aus MemberJet.
 * Bewusst ohne `thinking`/`temperature`: WP-Requests sind synchron, wir wollen
 * schnelle, beschränkte Antworten.
 */
class Adjet_AI {

	const ENDPOINT    = 'https://api.anthropic.com/v1/messages';
	const API_VERSION = '2023-06-01';

	/**
	 * Options-Name des monatlichen Verbrauchszählers (Aufrufe/Tokens).
	 */
	const USAGE_OPTION = 'adjet_ai_usage';

	/**
	 * Größen-Guard für Bilder, die als base64 an die Vision-API gehen (5 MB).
	 */
	const MAX_IMAGE_BYTES = 5242880;

	/**
	 * Schutzzeile gegen interne XML-Tags in der sichtbaren Antwort: Opus 5 mit
	 * abgeschaltetem Thinking schreibt sie vereinzelt in den Text. Bewusst
	 * generisch formuliert, ohne Tags beim Namen zu nennen. Zentral hier statt
	 * in jedem Handler, damit kein neuer Aufrufer sie vergessen kann.
	 */
	const SYSTEM_GUARD = 'Do not include internal or system XML tags in your response.';

	/**
	 * Verfügbare Modelle (Modell-ID => Anzeigename).
	 *
	 * claude-opus-4-8 bleibt in der Liste, damit gespeicherte Einstellungen
	 * von Bestandsinstallationen gültig bleiben.
	 *
	 * @return array
	 */
	public static function models() {
		return array(
			'claude-opus-5'    => __( 'Claude Opus 5 (highest quality)', 'hafenstudios-ads' ),
			'claude-opus-4-8'  => __( 'Claude Opus 4.8 (previous default)', 'hafenstudios-ads' ),
			'claude-sonnet-5'  => __( 'Claude Sonnet 5 (balanced)', 'hafenstudios-ads' ),
			'claude-haiku-4-5' => __( 'Claude Haiku 4.5 (fast & affordable)', 'hafenstudios-ads' ),
		);
	}

	/**
	 * Konfiguriertes Modell (Allowlist-abgesichert).
	 *
	 * @return string
	 */
	public static function model() {
		$settings = Adjet_Data::get_settings();
		$model    = isset( $settings['ai_model'] ) ? (string) $settings['ai_model'] : 'claude-opus-5';
		return array_key_exists( $model, self::models() ) ? $model : 'claude-opus-5';
	}

	/**
	 * Ist ein API-Key hinterlegt?
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return Adjet_Data::has_ai_key();
	}

	/**
	 * Roh-Aufruf der Messages-API.
	 *
	 * @param array $args messages (array, Pflicht), system (string), max_tokens (int),
	 *                    schema (array – erzwingt JSON), timeout (int).
	 * @return array ok:bool, text?:string, raw?:array, error?:string
	 */
	public static function messages( $args ) {
		if ( ! self::is_configured() ) {
			return array( 'ok' => false, 'error' => __( 'No Anthropic API key stored. Please add it under Hafenstudios Ads → Settings.', 'hafenstudios-ads' ) );
		}
		if ( empty( $args['messages'] ) || ! is_array( $args['messages'] ) ) {
			return array( 'ok' => false, 'error' => __( 'No message provided.', 'hafenstudios-ads' ) );
		}

		$key   = Adjet_Data::get_ai_key();
		$model = self::model();

		$body = array(
			'model'      => $model,
			'max_tokens' => max( 256, (int) ( isset( $args['max_tokens'] ) ? $args['max_tokens'] : 1024 ) ),
			'messages'   => $args['messages'],
		);
		// Bei Opus 5 ist Thinking per Default an, und max_tokens deckelt Thinking
		// plus Antwort gemeinsam - mit unseren knappen Budgets droht Trunkierung.
		// Abschalten ist zulässig, weil die Klasse keinen Effort-Parameter setzt
		// (der Default high wäre mit disabled Thinking ok; xhigh/max lehnte die
		// API mit 400 ab, sollte je einer dazukommen).
		if ( 'claude-opus-5' === $model ) {
			$body['thinking'] = array( 'type' => 'disabled' );
		}
		$body['system'] = empty( $args['system'] ) ? self::SYSTEM_GUARD : (string) $args['system'] . ' ' . self::SYSTEM_GUARD;
		if ( ! empty( $args['schema'] ) && is_array( $args['schema'] ) ) {
			$body['output_config'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => $args['schema'],
				),
			);
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => max( 15, (int) ( isset( $args['timeout'] ) ? $args['timeout'] : 60 ) ),
				'headers' => array(
					'x-api-key'         => $key,
					'anthropic-version' => self::API_VERSION,
					'content-type'      => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'error' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = ( is_array( $json ) && isset( $json['error']['message'] ) )
				? (string) $json['error']['message']
				/* translators: %d: HTTP-Statuscode */
				: sprintf( __( 'API error (HTTP %d).', 'hafenstudios-ads' ), $code );
			return array( 'ok' => false, 'error' => $msg );
		}

		// Verbrauch mitzählen, sobald die API geantwortet hat - auch Refusals
		// und abgeschnittene Antworten werden von Anthropic berechnet.
		if ( is_array( $json ) && isset( $json['usage'] ) && is_array( $json['usage'] ) ) {
			self::record_usage( $json['usage'] );
		}

		if ( isset( $json['stop_reason'] ) && 'refusal' === $json['stop_reason'] ) {
			return array( 'ok' => false, 'error' => __( 'The AI declined the request for safety reasons.', 'hafenstudios-ads' ) );
		}

		// Abgeschnittene Antworten klar benennen: ohne diesen Zweig erschiene
		// gekapptes JSON später nur als "was not valid JSON".
		if ( isset( $json['stop_reason'] ) && 'max_tokens' === $json['stop_reason'] ) {
			return array( 'ok' => false, 'error' => __( 'The AI response was cut off. Please try again.', 'hafenstudios-ads' ) );
		}

		$text = '';
		if ( is_array( $json ) && ! empty( $json['content'] ) && is_array( $json['content'] ) ) {
			foreach ( $json['content'] as $block ) {
				if ( is_array( $block ) && isset( $block['type'] ) && 'text' === $block['type'] ) {
					$text .= isset( $block['text'] ) ? (string) $block['text'] : '';
				}
			}
		}

		return array( 'ok' => true, 'text' => $text, 'raw' => is_array( $json ) ? $json : array() );
	}

	/**
	 * Monatlichen Verbrauch verbuchen (Aufrufe und Tokens aus dem usage-Feld
	 * der API-Antwort). Nur ein Options-Zähler, kein Diagramm, keine
	 * Euro-Umrechnung - die genaue Abrechnung liegt in der Anthropic-Konsole.
	 *
	 * @param array  $usage usage-Feld der API-Antwort (input_tokens, output_tokens).
	 * @param string $month Monatsschlüssel Y-m (leer = aktueller Monat); Parameter
	 *                      nur für Tests des Monatswechsels.
	 * @return array Aktueller Zählerstand.
	 */
	public static function record_usage( $usage, $month = '' ) {
		$month = '' !== $month ? $month : gmdate( 'Y-m' );
		$data  = get_option( self::USAGE_OPTION, array() );
		if ( ! is_array( $data ) || ! isset( $data['month'] ) || $month !== $data['month'] ) {
			$data = array(
				'month'         => $month,
				'calls'         => 0,
				'input_tokens'  => 0,
				'output_tokens' => 0,
			);
		}
		++$data['calls'];
		$data['input_tokens']  += isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0;
		$data['output_tokens'] += isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0;
		update_option( self::USAGE_OPTION, $data, false );
		return $data;
	}

	/**
	 * Verbrauch des laufenden Monats (Nullstand, wenn der gespeicherte Zähler
	 * aus einem anderen Monat stammt).
	 *
	 * @param string $month Monatsschlüssel Y-m (leer = aktueller Monat).
	 * @return array month, calls, input_tokens, output_tokens
	 */
	public static function usage( $month = '' ) {
		$month = '' !== $month ? $month : gmdate( 'Y-m' );
		$data  = get_option( self::USAGE_OPTION, array() );
		if ( is_array( $data ) && isset( $data['month'] ) && $month === $data['month'] ) {
			return array(
				'month'         => $month,
				'calls'         => (int) $data['calls'],
				'input_tokens'  => (int) $data['input_tokens'],
				'output_tokens' => (int) $data['output_tokens'],
			);
		}
		return array(
			'month'         => $month,
			'calls'         => 0,
			'input_tokens'  => 0,
			'output_tokens' => 0,
		);
	}

	/**
	 * Bildquelle für einen Vision-Aufruf bauen (Alt-Text-Vorschlag).
	 *
	 * Bevorzugt base64 aus der Mediathek: das funktioniert auch auf Staging
	 * und hinter Basic-Auth, wo Anthropic die URL nicht erreichen könnte.
	 * Öffentliche Fremd-URLs gehen als url-Quelle direkt an die API.
	 *
	 * @param string $url       Bild-URL aus dem Vorlagenfeld.
	 * @param int    $max_bytes Größen-Guard (Parameter nur für Tests).
	 * @return array|WP_Error   source-Array für einen image-Content-Block.
	 */
	public static function image_source( $url, $max_bytes = self::MAX_IMAGE_BYTES ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'adjet_image', __( 'Please enter an image URL first.', 'hafenstudios-ads' ) );
		}

		$attachment_id = function_exists( 'attachment_url_to_postid' ) ? attachment_url_to_postid( $url ) : 0;
		if ( $attachment_id ) {
			$file = get_attached_file( $attachment_id );
			if ( $file && file_exists( $file ) ) {
				if ( filesize( $file ) > $max_bytes ) {
					return new WP_Error( 'adjet_image_size', __( 'The image is larger than 5 MB. Please use a smaller version.', 'hafenstudios-ads' ) );
				}
				$type = wp_check_filetype( $file );
				$mime = isset( $type['type'] ) ? (string) $type['type'] : '';
				// Die von der Anthropic-API unterstützten Bildformate.
				if ( in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
					return array(
						'type'       => 'base64',
						'media_type' => $mime,
						'data'       => base64_encode( file_get_contents( $file ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions
					);
				}
			}
		}

		if ( 0 === strpos( $url, 'https://' ) || 0 === strpos( $url, 'http://' ) ) {
			return array(
				'type' => 'url',
				'url'  => $url,
			);
		}

		return new WP_Error( 'adjet_image', __( 'The image could not be read. Please use an image from the media library or a public URL.', 'hafenstudios-ads' ) );
	}

	/**
	 * Aufruf mit erzwungenem JSON-Schema; dekodiert die Antwort.
	 *
	 * @param array $args Wie messages(), plus schema.
	 * @return array ok:bool, data?:array, error?:string
	 */
	public static function structured( $args ) {
		$result = self::messages( $args );
		if ( empty( $result['ok'] ) ) {
			return $result;
		}
		$data = json_decode( (string) $result['text'], true );
		if ( ! is_array( $data ) ) {
			return array( 'ok' => false, 'error' => __( 'The AI response was not valid JSON.', 'hafenstudios-ads' ) );
		}
		return array( 'ok' => true, 'data' => $data );
	}
}
