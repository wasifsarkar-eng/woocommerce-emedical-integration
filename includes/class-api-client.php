<?php
/**
 * eMedical Health public API client.
 *
 * The only class in the plugin that performs HTTP. Implements exactly the
 * endpoints documented at https://emedical.health/docs (see
 * docs/emed-api-notes.md).
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Api_Client.
 */
class Api_Client {

	/* Internal error codes. */
	public const ERR_NOT_CONFIGURED   = 'EMED_NOT_CONFIGURED';
	public const ERR_AUTH_FAILED      = 'EMED_AUTH_FAILED';
	public const ERR_FORBIDDEN        = 'EMED_FORBIDDEN';
	public const ERR_RATE_LIMIT       = 'EMED_RATE_LIMIT';
	public const ERR_TIMEOUT          = 'EMED_TIMEOUT';
	public const ERR_CONNECTION       = 'EMED_CONNECTION';
	public const ERR_SERVER           = 'EMED_SERVER_ERROR';
	public const ERR_INVALID_RESPONSE = 'EMED_INVALID_RESPONSE';
	public const ERR_HTTP             = 'EMED_HTTP_ERROR';
	public const ERR_PAYLOAD_TOO_LARGE = 'EMED_PAYLOAD_TOO_LARGE';

	/**
	 * Documented limit: 60 requests per minute per IP. Stay under it.
	 */
	private const RATE_WINDOW = 60;
	private const RATE_MAX    = 55;
	private const RATE_KEY    = 'wc_emed_rate_window';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/* ---------------------------------------------------------------------
	 * Documented endpoints
	 * ------------------------------------------------------------------ */

	/**
	 * GET /ping — verify credentials.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function ping() {
		return $this->request( 'GET', '/ping' );
	}

	/**
	 * POST /moct/visit — create a consultation visit.
	 *
	 * @param array<string,mixed> $payload MOCT payload (without VisitId).
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_visit( array $payload ) {
		unset( $payload['VisitId'] );
		return $this->request( 'POST', '/moct/visit', $payload );
	}

	/**
	 * POST /moct/visit with a VisitId — update an existing visit.
	 *
	 * eMed returns 403 for visits in Approved, Pending Consultation or
	 * Externally Prescribed status.
	 *
	 * @param int|string          $visit_id Visit id.
	 * @param array<string,mixed> $payload  MOCT payload.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update_visit( $visit_id, array $payload ) {
		$payload['VisitId'] = is_numeric( $visit_id ) ? (int) $visit_id : (string) $visit_id;
		return $this->request( 'POST', '/moct/visit', $payload );
	}

	/**
	 * GET /moct/visit/:VisitId — visit status and prescriptions.
	 *
	 * @param int|string $visit_id Visit id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_visit( $visit_id ) {
		return $this->request( 'GET', '/moct/visit/' . rawurlencode( (string) $visit_id ) );
	}

	/**
	 * GET /moct/visit/:VisitId/prescriptions — signed Rx for PrescriptionOnly visits.
	 *
	 * @param int|string $visit_id Visit id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_visit_prescriptions( $visit_id ) {
		return $this->request( 'GET', '/moct/visit/' . rawurlencode( (string) $visit_id ) . '/prescriptions' );
	}

	/**
	 * DELETE /moct/visit/:VisitId — cancel an unapproved visit.
	 *
	 * @param int|string $visit_id Visit id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function cancel_visit( $visit_id ) {
		return $this->request( 'DELETE', '/moct/visit/' . rawurlencode( (string) $visit_id ) );
	}

	/**
	 * POST /emed/order — externally signed prescription order.
	 *
	 * @param array<string,mixed> $payload External order payload.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_external_order( array $payload ) {
		return $this->request( 'POST', '/emed/order', $payload );
	}

	/**
	 * GET /emed/order/:OrderId.
	 *
	 * @param int|string $order_id eMed order id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_external_order( $order_id ) {
		return $this->request( 'GET', '/emed/order/' . rawurlencode( (string) $order_id ) );
	}

	/**
	 * DELETE /emed/order/:OrderId — only while ShipStatus is "Not Shipped".
	 *
	 * @param int|string $order_id eMed order id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function cancel_external_order( $order_id ) {
		return $this->request( 'DELETE', '/emed/order/' . rawurlencode( (string) $order_id ) );
	}

	/**
	 * GET /emed/rx/:RxId.
	 *
	 * @param int|string $rx_id Rx id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_rx( $rx_id ) {
		return $this->request( 'GET', '/emed/rx/' . rawurlencode( (string) $rx_id ) );
	}

	/**
	 * POST /script-refill.
	 *
	 * Exposed for custom integrations; no automatic WooCommerce trigger is wired.
	 *
	 * @param array<string,mixed> $payload Refill payload (Option 1 or Option 2).
	 * @return array<string,mixed>|WP_Error
	 */
	public function script_refill( array $payload ) {
		return $this->request( 'POST', '/script-refill', $payload );
	}

	/* ---------------------------------------------------------------------
	 * Transport
	 * ------------------------------------------------------------------ */

	/**
	 * Perform an API request.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path relative to the base URL.
	 * @param array<string,mixed>|null $body   JSON body for write methods.
	 * @return array<string,mixed>|WP_Error Decoded response array, or WP_Error.
	 */
	public function request( string $method, string $path, ?array $body = null ) {
		if ( ! $this->settings->has_credentials() ) {
			return new WP_Error(
				self::ERR_NOT_CONFIGURED,
				__( 'eMedical API credentials are not configured.', 'woocommerce-emedical-integration' ),
				array(
					'retryable' => false,
					'status'    => 0,
				)
			);
		}

		$url  = $this->settings->base_url() . '/' . ltrim( $path, '/' );
		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => $this->settings->timeout(),
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => 'WooCommerce-eMedical-Integration/' . WC_EMED_VERSION . '; ' . home_url( '/' ),
			'headers'     => array(
				'Authorization' => 'Basic ' . base64_encode( $this->settings->username() . ':' . $this->settings->password() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by the documented Basic auth scheme.
				'Customer'      => base64_encode( $this->settings->clinic_name() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Documented Customer header format.
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$encoded = wp_json_encode( $body );

			if ( ! is_string( $encoded ) ) {
				return new WP_Error(
					self::ERR_INVALID_RESPONSE,
					__( 'The request payload could not be encoded as JSON.', 'woocommerce-emedical-integration' ),
					array( 'retryable' => false )
				);
			}

			$max = $this->settings->max_payload_size();

			if ( strlen( $encoded ) > $max ) {
				return new WP_Error(
					self::ERR_PAYLOAD_TOO_LARGE,
					sprintf(
						/* translators: 1: payload size in MB, 2: configured limit in MB. */
						__( 'The request payload is %1$s MB, which exceeds the configured %2$s MB limit. Reduce attachment sizes.', 'woocommerce-emedical-integration' ),
						number_format_i18n( strlen( $encoded ) / MB_IN_BYTES, 1 ),
						number_format_i18n( $max / MB_IN_BYTES, 1 )
					),
					array( 'retryable' => false )
				);
			}

			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $encoded;
		}

		/**
		 * Filter the WordPress HTTP API arguments before an eMed request.
		 *
		 * Also the documented seam for mocking the API in automated tests.
		 *
		 * @param array  $args   Request args.
		 * @param string $url    Full URL.
		 * @param string $method HTTP method.
		 */
		$args = (array) apply_filters( 'wc_emed_request_args', $args, $url, $args['method'] );

		$this->throttle();

		$started = microtime( true );

		$this->logger->debug(
			sprintf( 'API request %s %s', $args['method'], $path ),
			array( 'args' => Redactor::request_args( $args ) )
		);

		$response = wp_remote_request( $url, $args );

		$duration = round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return $this->transport_error( $response, $args['method'], $path, (int) $duration, null !== $body );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = $this->decode( $raw );

		$this->logger->debug(
			sprintf( 'API response %s %s -> %d in %dms', $args['method'], $path, $status, $duration ),
			array( 'body' => is_array( $decoded ) ? Redactor::redact( $decoded ) : '[non-json]' )
		);

		if ( $status >= 200 && $status < 300 ) {
			if ( null === $decoded && '' !== trim( $raw ) ) {
				return new WP_Error(
					self::ERR_INVALID_RESPONSE,
					__( 'eMedical returned a success status with a body that is not valid JSON.', 'woocommerce-emedical-integration' ),
					array(
						'retryable' => true,
						'status'    => $status,
					)
				);
			}

			return is_array( $decoded ) ? $decoded : array();
		}

		return $this->http_error( $status, $decoded, $raw, $response );
	}

	/**
	 * Convert a WP_Error from the HTTP layer into a classified plugin error.
	 *
	 * A timeout on a write request is ambiguous: the visit may have been created.
	 *
	 * @param WP_Error $error    Transport error.
	 * @param string   $method   HTTP method.
	 * @param string   $path     Path.
	 * @param int      $duration Milliseconds elapsed.
	 * @param bool     $has_body Whether a body was transmitted.
	 */
	private function transport_error( WP_Error $error, string $method, string $path, int $duration, bool $has_body ): WP_Error {
		$message   = Redactor::message( $error->get_error_message() );
		$is_timeout = false !== stripos( $message, 'timed out' )
			|| false !== stripos( $message, 'timeout' )
			|| false !== stripos( $message, 'operation aborted' );

		$this->logger->warning(
			sprintf( 'API transport failure %s %s after %dms: %s', $method, $path, $duration, $message )
		);

		if ( $is_timeout ) {
			return new WP_Error(
				self::ERR_TIMEOUT,
				sprintf(
					/* translators: %s: sanitised transport error message. */
					__( 'The request to eMedical timed out (%s).', 'woocommerce-emedical-integration' ),
					$message
				),
				array(
					'retryable' => ! $has_body,
					'ambiguous' => $has_body,
					'status'    => 0,
				)
			);
		}

		return new WP_Error(
			self::ERR_CONNECTION,
			sprintf(
				/* translators: %s: sanitised transport error message. */
				__( 'Could not reach eMedical (%s).', 'woocommerce-emedical-integration' ),
				$message
			),
			array(
				'retryable' => true,
				'status'    => 0,
			)
		);
	}

	/**
	 * Build a classified error from a non-2xx response.
	 *
	 * @param int                      $status   HTTP status.
	 * @param array<string,mixed>|null $decoded  Decoded body.
	 * @param string                   $raw      Raw body.
	 * @param array<string,mixed>      $response Full wp_remote response.
	 */
	private function http_error( int $status, ?array $decoded, string $raw, array $response ): WP_Error {
		$api_message = '';

		if ( is_array( $decoded ) && isset( $decoded['error'] ) && is_scalar( $decoded['error'] ) ) {
			$api_message = (string) $decoded['error'];
		} elseif ( '' !== trim( $raw ) ) {
			$api_message = $raw;
		}

		$api_message = Redactor::message( $api_message );

		// eMed may explicitly flag an error as retryable (documented on /script-refill).
		$explicit_retryable = null;
		if ( is_array( $decoded ) && array_key_exists( 'retryable', $decoded ) ) {
			$explicit_retryable = (bool) $decoded['retryable'];
		}

		$data = array(
			'status'      => $status,
			'api_message' => $api_message,
			'retryable'   => false,
		);

		switch ( true ) {
			case 401 === $status:
				$code    = self::ERR_AUTH_FAILED;
				$message = __( 'eMedical rejected the credentials (401). Check the API username, password and clinic name.', 'woocommerce-emedical-integration' );
				break;

			case 403 === $status:
				$code    = self::ERR_FORBIDDEN;
				$message = __( 'eMedical refused the operation (403). This can mean invalid credentials, a customer mismatch, or an action that is not permitted for the current visit status.', 'woocommerce-emedical-integration' );
				break;

			case 429 === $status:
				$code               = self::ERR_RATE_LIMIT;
				$message            = __( 'eMedical rate limit reached (429).', 'woocommerce-emedical-integration' );
				$data['retryable']  = true;
				$retry_after        = wp_remote_retrieve_header( $response, 'retry-after' );
				$data['retry_after'] = is_numeric( $retry_after ) ? (int) $retry_after : 0;
				break;

			case $status >= 500:
				$code              = self::ERR_SERVER;
				$message           = __( 'eMedical returned a server error.', 'woocommerce-emedical-integration' );
				$data['retryable'] = true;
				break;

			default:
				$code    = self::ERR_HTTP;
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'eMedical returned HTTP %d.', 'woocommerce-emedical-integration' ),
					$status
				);
				break;
		}

		if ( null !== $explicit_retryable ) {
			$data['retryable'] = $explicit_retryable;
		}

		if ( '' !== $api_message ) {
			$message .= ' ' . $api_message;
		}

		$this->logger->warning( sprintf( '%s (HTTP %d): %s', $code, $status, $api_message ) );

		return new WP_Error( $code, $message, $data );
	}

	/**
	 * Decode a JSON body, tolerating an empty body.
	 *
	 * @param string $raw Raw body.
	 * @return array<string,mixed>|null
	 */
	private function decode( string $raw ): ?array {
		if ( '' === trim( $raw ) ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Keep the plugin under the documented 60 req/min/IP limit.
	 *
	 * Counts requests in a rolling window stored in a transient. When the window
	 * is nearly full the call sleeps until the window rolls over rather than
	 * spending a request on a guaranteed 429.
	 */
	private function throttle(): void {
		$now    = time();
		$window = get_transient( self::RATE_KEY );

		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}

		$elapsed = $now - (int) $window['start'];

		if ( $elapsed >= self::RATE_WINDOW ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		} elseif ( (int) $window['count'] >= self::RATE_MAX ) {
			$sleep = max( 1, self::RATE_WINDOW - $elapsed );
			$this->logger->warning( sprintf( 'Local rate limiter engaged; pausing %d second(s).', $sleep ) );
			sleep( min( 10, $sleep ) );
			$window = array(
				'start' => time(),
				'count' => 0,
			);
		}

		++$window['count'];
		set_transient( self::RATE_KEY, $window, self::RATE_WINDOW * 2 );
	}

	/**
	 * Whether a WP_Error from this client should be retried.
	 *
	 * @param WP_Error $error Error.
	 */
	public static function is_retryable( WP_Error $error ): bool {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['retryable'] );
	}

	/**
	 * Whether the outcome of the request is unknown (possible partial success).
	 *
	 * @param WP_Error $error Error.
	 */
	public static function is_ambiguous( WP_Error $error ): bool {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['ambiguous'] );
	}

	/**
	 * Retry-After seconds supplied by the API, or 0.
	 *
	 * @param WP_Error $error Error.
	 */
	public static function retry_after( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['retry_after'] ) ? max( 0, (int) $data['retry_after'] ) : 0;
	}
}
