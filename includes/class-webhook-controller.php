<?php
/**
 * REST endpoint that receives eMedical webhooks.
 *
 * The handler does the minimum needed to answer safely and quickly: verify the
 * signature, sanity-check the envelope, deduplicate, enqueue, respond. eMedical
 * documents a 10-second timeout; this path targets well under a second.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook_Controller.
 */
class Webhook_Controller {

	/**
	 * REST namespace. Named with a trailing underscore because NAMESPACE is a
	 * PHP keyword.
	 */
	public const NAMESPACE_ = 'wc-emed/v1';
	public const ROUTE      = 'webhook';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Webhook store.
	 *
	 * @var Webhook_Store
	 */
	private $events;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings  Settings.
	 * @param Webhook_Store $events    Event store.
	 * @param Scheduler     $scheduler Scheduler.
	 * @param Logger        $logger    Logger.
	 */
	public function __construct( Settings $settings, Webhook_Store $events, Scheduler $scheduler, Logger $logger ) {
		$this->settings  = $settings;
		$this->events    = $events;
		$this->scheduler = $scheduler;
		$this->logger    = $logger;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_,
			'/' . self::ROUTE,
			array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'handle' ),
					/*
					 * The endpoint is public by necessity — eMedical cannot
					 * authenticate as a WordPress user. Authentication is the
					 * HMAC signature, verified as the first thing the callback
					 * does. Returning true here (rather than verifying in the
					 * permission callback) lets the handler emit precise status
					 * codes and log failures.
					 */
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Handle a delivery.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		// get_body() is the untouched request body. Never re-encode parsed JSON.
		$raw    = (string) $request->get_body();
		$header = (string) $request->get_header( 'x-emed-signature' );

		$verified = Webhook_Signature::verify( $raw, $header, $this->settings->webhook_secret() );

		if ( is_wp_error( $verified ) ) {
			$code = (string) $verified->get_error_code();

			$this->logger->warning( sprintf( 'Webhook rejected: %s', $code ) );

			$status = ( Webhook_Signature::ERR_MALFORMED === $code || Webhook_Signature::ERR_STALE === $code ) ? 400 : 401;

			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => $code,
				),
				$status
			);
		}

		$envelope = json_decode( $raw, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $envelope ) ) {
			$this->logger->warning( 'Webhook rejected: body is not valid JSON.' );

			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'EMED_WEBHOOK_INVALID_JSON',
				),
				400
			);
		}

		$event_id = isset( $envelope['event_id'] ) && is_scalar( $envelope['event_id'] )
			? sanitize_text_field( (string) $envelope['event_id'] )
			: sanitize_text_field( (string) $request->get_header( 'x-emed-event-id' ) );

		$event_type = isset( $envelope['event_type'] ) && is_scalar( $envelope['event_type'] )
			? sanitize_text_field( (string) $envelope['event_type'] )
			: sanitize_text_field( (string) $request->get_header( 'x-emed-event-type' ) );

		if ( '' === $event_id || '' === $event_type ) {
			$this->logger->warning( 'Webhook rejected: envelope is missing event_id or event_type.' );

			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'EMED_WEBHOOK_INVALID_ENVELOPE',
				),
				400
			);
		}

		$visit_id = self::extract_visit_id( $envelope );

		/**
		 * Fires as soon as a webhook has been authenticated.
		 *
		 * @param string $event_type Event type.
		 * @param string $event_id   Event id.
		 * @param string $visit_id   Visit id, when derivable.
		 * @param array  $envelope   Decoded envelope (contains PHI — do not log).
		 */
		do_action( 'wc_emed_webhook_received', $event_type, $event_id, $visit_id, $envelope );

		$recorded = $this->events->record( $event_id, $event_type, $visit_id, $envelope );

		if ( $recorded['duplicate'] ) {
			// Already handled. Acknowledge without running any business logic.
			$this->logger->debug( sprintf( 'Webhook %s is a duplicate delivery; acknowledged.', $event_id ) );

			return new WP_REST_Response(
				array(
					'ok'     => true,
					'status' => 'duplicate',
				),
				200
			);
		}

		$this->scheduler->enqueue_webhook( $recorded['row_id'] );

		$this->logger->debug( sprintf( 'Webhook %s (%s) queued for processing.', $event_id, $event_type ) );

		return new WP_REST_Response(
			array(
				'ok'     => true,
				'status' => 'queued',
			),
			200
		);
	}

	/**
	 * Pull the visit id out of an envelope.
	 *
	 * MOCT events carry data.VisitId. External Prescription orders are MOCT
	 * visits under the hood and reuse the same field; pharmacy.* events carry
	 * change.visit_id instead.
	 *
	 * @param array<string,mixed> $envelope Decoded envelope.
	 */
	public static function extract_visit_id( array $envelope ): string {
		$data   = isset( $envelope['data'] ) && is_array( $envelope['data'] ) ? $envelope['data'] : array();
		$change = isset( $envelope['change'] ) && is_array( $envelope['change'] ) ? $envelope['change'] : array();

		foreach ( array( 'VisitId', 'OrderId' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== (string) $data[ $key ] ) {
				return (string) $data[ $key ];
			}
		}

		foreach ( array( 'visit_id', 'order_id' ) as $key ) {
			if ( isset( $change[ $key ] ) && is_scalar( $change[ $key ] ) && '' !== (string) $change[ $key ] ) {
				return (string) $change[ $key ];
			}
		}

		return '';
	}
}
