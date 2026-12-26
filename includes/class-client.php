<?php
/**
 * Talks to the external API.
 *
 * @package OrderSync
 */

declare( strict_types=1 );

namespace OrderSync;

defined( 'ABSPATH' ) || exit;

enum Result {
	case Sent;
	case Retry;
	case Rejected;
}

class Client {

	/**
	 * Sends one order.
	 *
	 * @param array<string, mixed> $payload Order data.
	 * @return array{Result, string} What happened, and a detail for the order notes.
	 */
	public function send( string $key, array $payload ): array {
		$url    = (string) get_option( Settings::URL, '' );
		$secret = (string) get_option( Settings::SECRET, '' );
		if ( '' === $url || '' === $secret ) {
			return array( Result::Rejected, 'the plugin is not configured' );
		}

		$body = (string) wp_json_encode( $payload );
		$time = (string) time();
		// The "safe" version refuses private addresses, so a wrong URL cannot reach the
		// server's own network. Redirects are off because they would forward the order.
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'Idempotency-Key' => $key,
					'X-Timestamp'     => $time,
					'X-Signature'     => hash_hmac( 'sha256', $time . '.' . $body, $secret ),
				),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( Result::Retry, $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		return match ( true ) {
			$status >= 200 && $status < 300 => array( Result::Sent, "HTTP $status" ),
			// Timeouts, rate limits and server errors can work later. Other answers,
			// such as 400 or 401, will not change until someone fixes the cause.
			in_array( $status, array( 408, 425, 429 ), true ) || $status >= 500
				=> array( Result::Retry, "HTTP $status" ),
			default => array( Result::Rejected, "HTTP $status" ),
		};
	}
}
