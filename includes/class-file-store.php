<?php
/**
 * Protected storage for medical uploads.
 *
 * Files are written outside the Media Library, into a directory guarded by
 * .htaccess / web.config / index.php, with random names and no attachment post,
 * so they are neither publicly enumerable nor reachable at a guessable URL.
 *
 * NOTE FOR SITE OWNERS: on some hosting stacks (nginx without a matching deny
 * rule, or an object-storage offload plugin) directory guards are not honoured.
 * The README documents how to verify this and what to do about it.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * File_Store.
 */
class File_Store {

	/**
	 * Extensions permitted, mapped from MIME type.
	 *
	 * @var array<string,string>
	 */
	private const MIME_EXTENSIONS = array(
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'application/pdf' => 'pdf',
	);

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

	/**
	 * Absolute path of the protected root directory.
	 */
	public function base_dir(): string {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}

		return trailingslashit( $uploads['basedir'] ) . Install::SECURE_DIR;
	}

	/**
	 * Validate and store one uploaded file.
	 *
	 * @param array<string,mixed> $file          One entry from $_FILES.
	 * @param string[]            $allowed_mimes Permitted MIME types.
	 * @return array<string,mixed>|WP_Error Stored file descriptor.
	 */
	public function store( array $file, array $allowed_mimes ) {
		if ( ! isset( $file['tmp_name'], $file['name'], $file['size'] ) ) {
			return new WP_Error( 'EMED_UPLOAD_INVALID', __( 'The upload could not be read.', 'woocommerce-emedical-integration' ) );
		}

		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_OK;

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new WP_Error( 'EMED_UPLOAD_EMPTY', __( 'No file was uploaded.', 'woocommerce-emedical-integration' ) );
		}

		if ( UPLOAD_ERR_OK !== $error ) {
			return new WP_Error( 'EMED_UPLOAD_FAILED', __( 'The file could not be uploaded. Please try again.', 'woocommerce-emedical-integration' ) );
		}

		$tmp = (string) $file['tmp_name'];

		if ( ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'EMED_UPLOAD_INVALID', __( 'The upload could not be verified.', 'woocommerce-emedical-integration' ) );
		}

		return $this->place( $tmp, (string) $file['name'], (int) $file['size'], $allowed_mimes, true );
	}

	/**
	 * Take ownership of a file that already lives on disk.
	 *
	 * Used by the Gravity Forms bridge to move an entry's upload out of the
	 * publicly served Gravity Forms upload tree and into protected storage.
	 * The same MIME, size and content checks as a direct upload are applied.
	 *
	 * @param string   $path          Absolute path of the existing file.
	 * @param string   $original_name Name to remember for display.
	 * @param string[] $allowed_mimes Permitted MIME types.
	 * @param bool     $move          Whether to remove the source afterwards.
	 * @return array<string,mixed>|WP_Error
	 */
	public function adopt( string $path, string $original_name, array $allowed_mimes, bool $move = true ) {
		if ( '' === $path || ! is_readable( $path ) || ! is_file( $path ) ) {
			return new WP_Error( 'EMED_UPLOAD_INVALID', __( 'The file could not be read.', 'woocommerce-emedical-integration' ) );
		}

		$size = (int) filesize( $path );

		return $this->place( $path, $original_name, $size, $allowed_mimes, $move );
	}

	/**
	 * Validate a source file and copy or move it into protected storage.
	 *
	 * @param string   $source        Absolute source path.
	 * @param string   $original_name Original file name.
	 * @param int      $size          Size in bytes.
	 * @param string[] $allowed_mimes Permitted MIME types.
	 * @param bool     $move          Whether the source should be removed.
	 * @return array<string,mixed>|WP_Error
	 */
	private function place( string $source, string $original_name, int $size, array $allowed_mimes, bool $move ) {
		$tmp   = $source;
		$file  = array( 'name' => $original_name );
		$limit = $this->settings->max_file_size();

		if ( $size <= 0 ) {
			return new WP_Error( 'EMED_UPLOAD_EMPTY', __( 'The uploaded file is empty.', 'woocommerce-emedical-integration' ) );
		}

		if ( $size > $limit ) {
			return new WP_Error(
				'EMED_UPLOAD_TOO_LARGE',
				sprintf(
					/* translators: %s: maximum file size in megabytes. */
					__( 'Files must be %s MB or smaller.', 'woocommerce-emedical-integration' ),
					number_format_i18n( $limit / MB_IN_BYTES, 0 )
				)
			);
		}

		$mime = $this->detect_mime( $tmp );

		if ( '' === $mime || ! in_array( $mime, $allowed_mimes, true ) || ! isset( self::MIME_EXTENSIONS[ $mime ] ) ) {
			return new WP_Error(
				'EMED_UPLOAD_TYPE',
				__( 'That file type is not accepted. Please upload a JPG, PNG or PDF.', 'woocommerce-emedical-integration' )
			);
		}

		// Cross-check the real contents against the claimed filename; never trust
		// the extension on its own.
		$checked = wp_check_filetype_and_ext( $tmp, (string) $file['name'], self::allowed_map() );

		if ( empty( $checked['type'] ) || $checked['type'] !== $mime ) {
			return new WP_Error(
				'EMED_UPLOAD_TYPE',
				__( 'The file contents do not match its file extension.', 'woocommerce-emedical-integration' )
			);
		}

		$base = $this->base_dir();

		if ( '' === $base ) {
			return new WP_Error( 'EMED_UPLOAD_STORAGE', __( 'Secure storage is unavailable on this site.', 'woocommerce-emedical-integration' ) );
		}

		Install::create_secure_upload_dir();

		$bucket    = substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
		$directory = $base . '/' . $bucket;

		if ( ! wp_mkdir_p( $directory ) ) {
			return new WP_Error( 'EMED_UPLOAD_STORAGE', __( 'Secure storage is unavailable on this site.', 'woocommerce-emedical-integration' ) );
		}

		$filename = bin2hex( random_bytes( 16 ) ) . '.' . self::MIME_EXTENSIONS[ $mime ];
		$target   = $directory . '/' . $filename;

		$placed = is_uploaded_file( $tmp )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_move_uploaded_file
			? @move_uploaded_file( $tmp, $target )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			: @copy( $tmp, $target );

		if ( ! $placed ) {
			return new WP_Error( 'EMED_UPLOAD_STORAGE', __( 'The file could not be saved.', 'woocommerce-emedical-integration' ) );
		}

		if ( $move && ! is_uploaded_file( $tmp ) && file_exists( $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
			@unlink( $tmp );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		@chmod( $target, 0600 );

		return array(
			'path' => $bucket . '/' . $filename,
			'name' => sanitize_file_name( (string) $file['name'] ),
			'mime' => $mime,
			'size' => $size,
		);
	}

	/**
	 * Absolute path for a stored relative path, or '' when it escapes the root.
	 *
	 * @param string $relative Relative path returned by store().
	 */
	public function path( string $relative ): string {
		$base = $this->base_dir();

		if ( '' === $base || '' === $relative ) {
			return '';
		}

		// Reject traversal outright rather than relying on realpath alone.
		if ( false !== strpos( $relative, '..' ) || 1 !== preg_match( '#^[a-f0-9]{8}/[a-f0-9]{32}\.(jpg|png|pdf)$#', $relative ) ) {
			return '';
		}

		$path = $base . '/' . $relative;

		return file_exists( $path ) ? $path : '';
	}

	/**
	 * Base64 contents of a stored file, or '' when unreadable.
	 *
	 * @param string $relative Relative path.
	 */
	public function to_base64( string $relative ): string {
		$path = $this->path( $relative );

		if ( '' === $path ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = @file_get_contents( $path );

		if ( false === $contents ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- eMed requires Base64-encoded attachments.
		return base64_encode( $contents );
	}

	/**
	 * Permanently delete a stored file (and its bucket when empty).
	 *
	 * @param string $relative Relative path.
	 */
	public function delete( string $relative ): bool {
		$path = $this->path( $relative );

		if ( '' === $path ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
		$deleted = @unlink( $path );

		$dir = dirname( $path );

		if ( is_dir( $dir ) ) {
			$remaining = @scandir( $dir );
			if ( is_array( $remaining ) && 2 === count( $remaining ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				@rmdir( $dir );
			}
		}

		return (bool) $deleted;
	}

	/**
	 * Delete every file referenced by an intake array.
	 *
	 * @param array<string,mixed> $intake Intake data.
	 */
	public function delete_intake_files( array $intake ): int {
		$deleted = 0;

		foreach ( self::collect_paths( $intake ) as $relative ) {
			if ( $this->delete( $relative ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Every relative file path referenced by an intake array.
	 *
	 * @param array<string,mixed> $intake Intake data.
	 * @return string[]
	 */
	public static function collect_paths( array $intake ): array {
		$paths = array();

		foreach ( $intake as $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( isset( $value['path'] ) && is_string( $value['path'] ) ) {
				$paths[] = $value['path'];
				continue;
			}

			foreach ( $value as $entry ) {
				if ( is_array( $entry ) && isset( $entry['path'] ) && is_string( $entry['path'] ) ) {
					$paths[] = $entry['path'];
				}
			}
		}

		return $paths;
	}

	/**
	 * Extension => MIME map for wp_check_filetype_and_ext().
	 *
	 * @return array<string,string>
	 */
	private static function allowed_map(): array {
		return array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'pdf'      => 'application/pdf',
		);
	}

	/**
	 * Determine a file's real MIME type from its contents.
	 *
	 * @param string $path Absolute path.
	 */
	private function detect_mime( string $path ): string {
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );

			if ( false !== $finfo ) {
				$mime = finfo_file( $finfo, $path );
				finfo_close( $finfo );

				if ( is_string( $mime ) && '' !== $mime ) {
					return strtolower( explode( ';', $mime )[0] );
				}
			}
		}

		if ( function_exists( 'mime_content_type' ) ) {
			$mime = mime_content_type( $path );

			if ( is_string( $mime ) && '' !== $mime ) {
				return strtolower( explode( ';', $mime )[0] );
			}
		}

		$this->logger->warning( 'No MIME detection function is available; upload rejected.' );

		return '';
	}
}
