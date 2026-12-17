<?php
/**
 * X-eMed-Signature verification.
 *
 * Implements the documented algorithm exactly:
 *   header  : t=<unix seconds>, v1=<hex sha256>
 *   window  : reject when |now - t| > 300
 *   digest  : HMAC_SHA256( secret, t . "." . RAW_BODY )
 *   compare : constant time
 *
 * The raw request body must be passed in untouched — never a re-encode of
 * parsed JSON, which would change whitespace and key order and break the hash.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook_Signature.
 */
class Webhook_Signature {

	public const HEADER    = 'X-eMed-Signature';
	public const TOLERANCE = 300;

	public const ERR_NO_SECRET   = 'EMED_WEBHOOK_NO_SECRET';
	public const ERR_MALFORMED   = 'EMED_WEBHOOK_SIGNATURE_MALFORMED';
	public const ERR_STALE       = 'EMED_WEBHOOK_STALE_TIMESTAMP';
	public const ERR_SIGNATURE   = 'EMED_WEBHOOK_SIGNATURE_FAILED';

	/**
	 * Parse the signature header into its timestamp and digest.
	 *
	 * @param string $header Header value.
	 * @return array{t:int,v1:string}|null
	 */
	public static function parse( string $header ): ?array {
		if ( 1 !== preg_match( '/t=(\d+)\s*,\s*v1=([0-9a-fA-F]+)/', $header, $matches ) ) {
			return null;
		}

		return array(
			't'  => (int) $matches[1],
			'v1' => strtolower( $matches[2] ),
		);
	}

	/**
	 * Verify a delivery.
	 *
	 * @param string   $raw_body  The untouched request body.
	 * @param string   $header    X-eMed-Signature header value.
	 * @param string   $secret    Webhook signing secret.
	 * @param int|null $now       Current unix time (injectable for tests).
	 * @param int      $tolerance Allowed clock skew in seconds.
	 * @return true|WP_Error
	 */
	public static function verify( string $raw_body, string $header, string $secret, ?int $now = null, int $tolerance = self::TOLERANCE ) {
		if ( '' === trim( $secret ) ) {
			return new WP_Error(
				self::ERR_NO_SECRET,
				__( 'No eMedical webhook signing secret is configured.', 'woocommerce-emedical-integration' )
			);
		}

		$parsed = self::parse( $header );

		if ( null === $parsed ) {
			return new WP_Error(
				self::ERR_MALFORMED,
				__( 'The webhook signature header is missing or malformed.', 'woocommerce-emedical-integration' )
			);
		}

		$now = null === $now ? time() : $now;

		if ( abs( $now - $parsed['t'] ) > $tolerance ) {
			return new WP_Error(
				self::ERR_STALE,
				__( 'The webhook timestamp is outside the accepted five-minute window.', 'woocommerce-emedical-integration' )
			);
		}

		$expected = hash_hmac( 'sha256', $parsed['t'] . '.' . $raw_body, $secret );

		if ( ! hash_equals( $expected, $parsed['v1'] ) ) {
			return new WP_Error(
				self::ERR_SIGNATURE,
				__( 'The webhook signature did not match.', 'woocommerce-emedical-integration' )
			);
		}

		return true;
	}

	/**
	 * Produce a signature header for a body — used by the plugin's own test
	 * tooling and unit tests only. Never used to sign outbound traffic.
	 *
	 * @param string   $raw_body Body.
	 * @param string   $secret   Secret.
	 * @param int|null $now      Timestamp.
	 */
	public static function sign( string $raw_body, string $secret, ?int $now = null ): string {
		$now = null === $now ? time() : $now;

		return sprintf( 't=%d, v1=%s', $now, hash_hmac( 'sha256', $now . '.' . $raw_body, $secret ) );
	}
}
