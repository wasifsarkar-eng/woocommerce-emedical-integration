<?php
/**
 * Recursive redaction of secrets and protected health information.
 *
 * Everything that reaches a log file, an order note, an admin "last API result"
 * viewer or an admin notice passes through this class first.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Redactor.
 */
class Redactor {

	/**
	 * Keys whose values are replaced wholesale. Matched case-insensitively.
	 *
	 * @var string[]
	 */
	private const SECRET_KEYS = array(
		'password',
		'api_password',
		'pass',
		'secret',
		'webhook_secret',
		'authorization',
		'customer',
		'token',
		'intake_token',
		'apikey',
		'api_key',
		'signature',
		'signaturejpg',
	);

	/**
	 * Keys holding PHI or large binary blobs. Replaced with a size summary.
	 *
	 * @var string[]
	 */
	private const PHI_KEYS = array(
		'idjpg',
		'fullbodyjpg',
		'pdf',
		'questionnairepdf',
		'questionnaire',
		'base64_data',
		'signedpdfbase64',
		'attachments',
		'allergies',
		'medicalconditions',
		'currentmedications',
		'dateofbirth',
		'sigs',
		'sig',
		'height',
		'weight',
		'patient',
	);

	/**
	 * Keys reduced to a presence flag (identifying, but useful to know exist).
	 *
	 * @var string[]
	 */
	private const IDENTITY_KEYS = array(
		'firstname',
		'middlename',
		'lastname',
		'email',
		'phone',
		'address',
		'shippingname',
		'shippingphone',
		'shippingaddress',
		'shippedphone',
		'name',
	);

	public const MASK = '***redacted***';

	/**
	 * Redact an arbitrary structure.
	 *
	 * @param mixed $data  Value to redact.
	 * @param int   $depth Current recursion depth.
	 * @return mixed
	 */
	public static function redact( $data, int $depth = 0 ) {
		if ( $depth > 8 ) {
			return '***depth-limit***';
		}

		if ( is_object( $data ) ) {
			$data = get_object_vars( $data );
		}

		if ( ! is_array( $data ) ) {
			return self::scalar( $data );
		}

		$out = array();

		foreach ( $data as $key => $value ) {
			$normalised = is_string( $key ) ? strtolower( (string) $key ) : (string) $key;

			if ( self::matches( $normalised, self::secret_keys() ) ) {
				$out[ $key ] = self::MASK;
				continue;
			}

			if ( self::matches( $normalised, self::PHI_KEYS ) ) {
				$out[ $key ] = self::summarise( $value );
				continue;
			}

			if ( self::matches( $normalised, self::IDENTITY_KEYS ) && ! is_array( $value ) ) {
				$out[ $key ] = ( '' === (string) $value ) ? '' : '***present***';
				continue;
			}

			$out[ $key ] = is_array( $value ) || is_object( $value )
				? self::redact( $value, $depth + 1 )
				: self::scalar( $value );
		}

		return $out;
	}

	/**
	 * Redact and JSON-encode for logging.
	 *
	 * @param mixed $data Value.
	 */
	public static function to_json( $data ): string {
		$json = wp_json_encode( self::redact( $data ) );
		return is_string( $json ) ? $json : '';
	}

	/**
	 * Strip credentials out of an HTTP request args array before logging.
	 *
	 * @param array<string,mixed> $args Request args.
	 * @return array<string,mixed>
	 */
	public static function request_args( array $args ): array {
		unset( $args['body'] );

		if ( isset( $args['headers'] ) && is_array( $args['headers'] ) ) {
			foreach ( $args['headers'] as $header => $value ) {
				if ( self::matches( strtolower( (string) $header ), array( 'authorization', 'customer', 'cookie' ) ) ) {
					$args['headers'][ $header ] = self::MASK;
				}
			}
		}

		return $args;
	}

	/**
	 * Reduce a free-text error message to something safe for admin display.
	 *
	 * @param string $message Raw message.
	 */
	public static function message( string $message, int $limit = 300 ): string {
		$message = wp_strip_all_tags( $message );
		// Remove anything that looks like a base64 blob or a bearer/basic credential.
		$message = (string) preg_replace( '/\b[A-Za-z0-9+\/]{60,}={0,2}\b/', '[blob]', $message );
		$message = (string) preg_replace( '/(?i)\b(basic|bearer)\s+\S+/', '$1 ' . self::MASK, $message );
		$message = trim( (string) preg_replace( '/\s+/', ' ', $message ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $message, 0, $limit );
		}

		return substr( $message, 0, $limit );
	}

	/**
	 * Allow sites to extend the secret key list.
	 *
	 * @return string[]
	 */
	private static function secret_keys(): array {
		$keys = apply_filters( 'wc_emed_log_redact_keys', self::SECRET_KEYS );
		return is_array( $keys ) ? array_map( 'strval', $keys ) : self::SECRET_KEYS;
	}

	/**
	 * Case-insensitive membership test.
	 *
	 * @param string   $needle   Normalised key.
	 * @param string[] $haystack Key list.
	 */
	private static function matches( string $needle, array $haystack ): bool {
		return in_array( $needle, array_map( 'strtolower', $haystack ), true );
	}

	/**
	 * Replace a PHI value with a non-identifying summary.
	 *
	 * @param mixed $value Value.
	 */
	private static function summarise( $value ): string {
		if ( is_array( $value ) ) {
			return sprintf( '***%d item(s) redacted***', count( $value ) );
		}

		if ( is_bool( $value ) || null === $value ) {
			return self::MASK;
		}

		$length = strlen( (string) $value );

		return 0 === $length ? '' : sprintf( '***%d bytes redacted***', $length );
	}

	/**
	 * Truncate long scalars so a stray blob cannot land in a log.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function scalar( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		if ( strlen( $value ) > 512 ) {
			return sprintf( '***%d bytes truncated***', strlen( $value ) );
		}

		return $value;
	}
}
