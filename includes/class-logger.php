<?php
/**
 * WooCommerce logger wrapper with mandatory redaction.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Logger.
 */
class Logger {

	public const SOURCE = 'wc-emedical';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Debug-level message. Suppressed unless debug logging is enabled.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Extra context (redacted).
	 */
	public function debug( string $message, array $context = array() ): void {
		if ( ! $this->settings->is_debug_enabled() ) {
			return;
		}
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Info-level message.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Extra context (redacted).
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Warning-level message.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Extra context (redacted).
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Error-level message.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Extra context (redacted).
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Write a redacted line to the wc-emedical log.
	 *
	 * @param string              $level   WC log level.
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Extra context.
	 */
	private function log( string $level, string $message, array $context ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();

		if ( ! $logger ) {
			return;
		}

		$line = Redactor::message( $message, 500 );

		if ( ! empty( $context ) ) {
			$line .= ' | ' . Redactor::to_json( $context );
		}

		$logger->log( $level, $line, array( 'source' => self::SOURCE ) );
	}
}
