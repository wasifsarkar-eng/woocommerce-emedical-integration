<?php
/**
 * Webhook event records — deduplication and a PHI-free audit trail.
 *
 * The table deliberately has no payload column. The decoded envelope is held in
 * a short-lived transient only while the Action Scheduler job needs it, then
 * deleted.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook_Store.
 */
class Webhook_Store {

	public const STATUS_RECEIVED  = 'received';
	public const STATUS_PROCESSED = 'processed';
	public const STATUS_ORPHAN    = 'orphan';
	public const STATUS_IGNORED   = 'ignored';
	public const STATUS_ERROR     = 'error';

	private const PAYLOAD_PREFIX = 'wc_emed_evt_';
	private const PAYLOAD_TTL    = HOUR_IN_SECONDS;

	/**
	 * Record an event, ignoring duplicates.
	 *
	 * @param string              $event_id   Event id from eMedical.
	 * @param string              $event_type Event type.
	 * @param string              $visit_id   Visit id, when derivable.
	 * @param array<string,mixed> $envelope   Decoded envelope, held transiently.
	 * @return array{row_id:int,duplicate:bool}
	 */
	public function record( string $event_id, string $event_type, string $visit_id, array $envelope ): array {
		global $wpdb;

		$table = Install::events_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (event_id, event_type, visit_id, order_id, received_at, status, message) VALUES (%s, %s, %s, 0, %s, %s, '')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				substr( $event_id, 0, 64 ),
				substr( $event_type, 0, 64 ),
				substr( $visit_id, 0, 64 ),
				current_time( 'mysql', true ),
				self::STATUS_RECEIVED
			)
		);

		if ( 1 !== (int) $inserted ) {
			$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %s LIMIT 1", substr( $event_id, 0, 64 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			return array(
				'row_id'    => $existing,
				'duplicate' => true,
			);
		}

		$row_id = (int) $wpdb->insert_id;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		set_transient( self::PAYLOAD_PREFIX . $row_id, $envelope, self::PAYLOAD_TTL );

		return array(
			'row_id'    => $row_id,
			'duplicate' => false,
		);
	}

	/**
	 * Fetch one event row.
	 *
	 * @param int $row_id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $row_id ): ?array {
		global $wpdb;

		$table = Install::events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The transiently stored envelope for a row, if it has not expired.
	 *
	 * @param int $row_id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get_payload( int $row_id ): ?array {
		$payload = get_transient( self::PAYLOAD_PREFIX . $row_id );

		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * Discard the transient envelope once processing is done.
	 *
	 * @param int $row_id Row id.
	 */
	public function forget_payload( int $row_id ): void {
		delete_transient( self::PAYLOAD_PREFIX . $row_id );
	}

	/**
	 * Mark an event's outcome.
	 *
	 * @param int    $row_id   Row id.
	 * @param string $status   One of the STATUS_* constants.
	 * @param int    $order_id Matched WooCommerce order id, or 0.
	 * @param string $message  Short, PHI-free note.
	 */
	public function mark( int $row_id, string $status, int $order_id = 0, string $message = '' ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			Install::events_table(),
			array(
				'status'       => $status,
				'order_id'     => $order_id,
				'message'      => substr( Redactor::message( $message, 250 ), 0, 250 ),
				'processed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $row_id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Recent events for the settings screen.
	 *
	 * @param int $limit Rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent( int $limit = 20 ): array {
		global $wpdb;

		$table = Install::events_table();
		$limit = max( 1, min( 100, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Total events recorded.
	 */
	public function count(): int {
		global $wpdb;

		$table = Install::events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Timestamp of the most recent delivery, or ''.
	 */
	public function last_received(): string {
		global $wpdb;

		$table = Install::events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( "SELECT received_at FROM {$table} ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Delete event records older than a number of days.
	 *
	 * @param int $days Retention in days.
	 */
	public function purge_older_than( int $days ): int {
		global $wpdb;

		$table  = Install::events_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE received_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $deleted;
	}
}
