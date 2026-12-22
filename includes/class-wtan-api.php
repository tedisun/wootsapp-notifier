<?php
defined( 'ABSPATH' ) || exit;

/**
 * Client HTTP pour l'API Evolution API (WhatsApp).
 *
 * Endpoint : POST {api_url}/message/sendText/{instance}
 * Headers  : apikey: {api_key}, Content-Type: application/json
 * Body     : { "number": "226XXXXXXXX@s.whatsapp.net", "text": "...", "delay": 0 }
 */
class WTAN_Api {

	/**
	 * Résout le véritable JID WhatsApp actif auprès d'Evolution API lorsqu'un pays
	 * possède plusieurs formats valides (ex: Côte d'Ivoire 10 chiffres vs 8 chiffres).
	 *
	 * Aucun appel HTTP n'est émis si un seul candidat existe (BF, BJ, SN, CM, FR…).
	 *
	 * @param  string $api_url  URL de base Evolution API.
	 * @param  string $instance Nom de l'instance.
	 * @param  string $api_key  Clé API.
	 * @param  string $number   Numéro normalisé initial ("...@s.whatsapp.net").
	 * @return string           JID résolu (ou le numéro initial en repli).
	 */
	private static function resolve_number( string $api_url, string $instance, string $api_key, string $number ): string {
		$candidates = WTAN_Phone::build_candidates( $number );

		if ( count( $candidates ) <= 1 ) {
			return $number;
		}

		$endpoint = $api_url . '/chat/whatsappNumbers/' . rawurlencode( $instance );

		$response = wp_remote_post( $endpoint, [
			'timeout' => 8,
			'headers' => [
				'apikey'       => $api_key,
				'Content-Type' => 'application/json',
			],
			'body'    => wp_json_encode( [
				'numbers' => $candidates,
			] ),
		] );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $number;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) ) {
			return $number;
		}

		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || empty( $item['exists'] ) ) {
				continue;
			}
			if ( ! empty( $item['jid'] ) && is_string( $item['jid'] ) ) {
				return $item['jid'];
			}
			if ( ! empty( $item['number'] ) ) {
				$digits = preg_replace( '/\D+/', '', (string) $item['number'] );
				if ( ! empty( $digits ) ) {
					return $digits . '@s.whatsapp.net';
				}
			}
		}

		return $number;
	}

	/**
	 * Envoie un message texte via Evolution API.
	 *
	 * @param  string $number  Numéro au format "{indicatif}{numéro}@s.whatsapp.net".
	 * @param  string $message Contenu du message.
	 * @return array{success: bool, code: int, body: string, resolved_number?: string}
	 */
	public static function send( string $number, string $message ): array {
		$api_url  = rtrim( (string) get_option( 'wtan_api_url', '' ), '/' );
		$instance = sanitize_text_field( (string) get_option( 'wtan_api_instance', '' ) );
		$api_key  = (string) get_option( 'wtan_api_key', '' );

		if ( empty( $api_url ) || empty( $instance ) || empty( $api_key ) ) {
			return [
				'success' => false,
				'code'    => 0,
				'body'    => 'Configuration incomplète (URL, instance ou clé API manquante).',
			];
		}

		$target   = self::resolve_number( $api_url, $instance, $api_key, $number );
		$endpoint = $api_url . '/message/sendText/' . rawurlencode( $instance );

		$response = wp_remote_post( $endpoint, [
			'timeout' => 15,
			'headers' => [
				'apikey'       => $api_key,
				'Content-Type' => 'application/json',
			],
			'body'    => wp_json_encode( [
				'number' => $target,
				'text'   => $message,
				'delay'  => 0,
			] ),
		] );

		if ( is_wp_error( $response ) ) {
			return [
				'success'         => false,
				'code'            => 0,
				'body'            => $response->get_error_message(),
				'resolved_number' => $target,
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		return [
			'success'         => in_array( $code, [ 200, 201 ], true ),
			'code'            => $code,
			'body'            => $body,
			'resolved_number' => $target,
		];
	}
}
