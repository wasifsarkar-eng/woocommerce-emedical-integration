<?php
/**
 * Cross-process advisory lock.
 *
 * Uses a single INSERT into wp_options, whose option_name column carries a
 * UNIQUE index. Exactly one concurrent process can win the insert, which makes
 * this genuinely atomic — unlike get_transient()/set_transient(), which has a
 * check-then-act race, and unlike wp_cache_add(), which is a no-op without a
 * persistent object cache.
 *
 * This is the only custom SQL in the plugin and it never touches a WooCommerce
 * order table.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Lock.
 */
class Lock {

	private const PREFIX = 'wc_emed_lock_';

	/**
	 * Default lock lifetime in seconds. A crashed process cannot wedge an order
	 * for longer than this.
	 */
	private const TTL = 300;

	/**
	 * Try to acquire a named lock.
	 *
	 * @param string $name Lock name (e.g. "order_123").
	 * @param int    $ttl  Lifetime in seconds.
	 * @return bool True when this process now holds the lock.
	 */
	public static function acquire( string $name, int $ttl = self::TTL ): bool {
		global $wpdb;

		$key     = self::key( $name );
		$expires = time() + max( 30, $ttl );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$key,
				(string) $expires
			)
		);

		if ( 1 === (int) $inserted ) {
			return true;
		}

		// A row exists. Reclaim it only if it has expired, and only if the
		// expiry we saw is still the one stored (compare-and-swap).
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( null === $current || (int) $current > time() ) {
			return false;
		}

		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(string) $expires,
				$key,
				(string) $current
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		return 1 === (int) $claimed;
	}

	/**
	 * Release a lock.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( string $name ): void {
		global $wpdb;

		$key = self::key( $name );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, array( 'option_name' => $key ), array( '%s' ) );

		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Whether a lock is currently held (and unexpired).
	 *
	 * @param string $name Lock name.
	 */
	public static function is_locked( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::key( $name ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return null !== $value && (int) $value > time();
	}

	/**
	 * Remove every expired plugin lock. Called from the daily cleanup job.
	 */
	public static function purge_expired(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->esc_like( self::PREFIX ) . '%',
				time()
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		wp_cache_delete( 'alloptions', 'options' );

		return (int) $deleted;
	}

	/**
	 * Full option name for a lock.
	 *
	 * @param string $name Lock name.
	 */
	private static function key( string $name ): string {
		// option_name is limited to 191 characters on utf8mb4 installs.
		return substr( self::PREFIX . preg_replace( '/[^A-Za-z0-9_\-]/', '', $name ), 0, 180 );
	}
}
