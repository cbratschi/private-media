<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; //exit if accessed directly
}

/**
 * Report registered attachment files that do not match their expected storage.
 */
class Private_Media_Storage_Audit {
	private const BATCH_SIZE = 250;

	/**
	 * Scan public and private storage without changing attachment records or files.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format: table or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp private-media scan-storage --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 * @return void
	 */
	public function __invoke( $args, $assoc_args ) {
		try {
			$report = $this->scan();
		} catch ( RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( wp_json_encode( $report, JSON_INVALID_UTF8_SUBSTITUTE ) );
			return;
		}

		$rows = $report['findings'];

		foreach ( $rows as &$row ) {
			$row['other_attachments'] = implode( ', ', $row['other_attachments'] );
		}

		unset( $row );

		if ( $rows ) {
			WP_CLI\Utils\format_items( 'table', $rows, [ 'attachment', 'file', 'expected', 'public', 'private', 'status', 'other_attachments' ] );
		}

		WP_CLI::log( sprintf( 'Read-only scan: %d attachments, %d file references, %d findings.', $report['attachments'], $report['file_references'], count( $rows ) ) );
	}

	/**
	 * Compare registered file families with the attachment's saved privacy flag.
	 *
	 * @return array Counts and findings, without reading any unregistered files.
	 */
	public function scan() {
		if ( is_multisite() ) {
			throw new RuntimeException( 'The storage scan requires a single site to verify attachment ownership.' );
		}

		$upload = wp_get_upload_dir();

		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			throw new RuntimeException( 'The WordPress uploads directory could not be verified.' );
		}

		$roots = [
			'public'  => trailingslashit( wp_normalize_path( $upload['basedir'] ) ),
			'private' => trailingslashit( wp_normalize_path( trailingslashit( WP_CONTENT_DIR ) . Private_Media_Attachment_Manager::get_root_dir_name() ) ),
		];

		$resolved = [];

		foreach ( $roots as $visibility => $root ) {
			$path = realpath( $root );

			if ( false === $path || ! is_dir( $path ) || ! is_readable( $path ) ) {
				throw new RuntimeException( 'Both storage roots must be accessible on the local filesystem.' );
			}

			$resolved[ $visibility ] = trailingslashit( wp_normalize_path( $path ) );
		}

		if ( str_starts_with( $resolved['public'], $resolved['private'] ) || str_starts_with( $resolved['private'], $resolved['public'] ) ) {
			throw new RuntimeException( 'Public and private storage roots must not overlap.' );
		}

		$report   = [ 'attachments' => 0, 'file_references' => 0, 'findings' => [] ];
		$findings = [];

		foreach ( $this->get_attachments() as $id => $metadata ) {
			++$report['attachments'];
			$expected = '1' === ( $metadata[ Private_Media_Attachment_Manager::POST_META_PRIVATE ] ?? '' ) ? 'private' : 'public';
			$family   = $this->get_family( $metadata, $roots, $resolved );

			if ( null === $family ) {
				$report['findings'][] = $this->get_finding( $id, '', $expected, 'unverified', 'unverified', 'invalid_metadata' );
				continue;
			}

			foreach ( $family as $file ) {
				++$report['file_references'];
				$public  = $this->get_file_state( $resolved['public'], $file );
				$private = $this->get_file_state( $resolved['private'], $file );
				$status  = $this->get_status( $public, $private, $expected, $resolved, $file );

				if ( null === $status ) {
					continue;
				}

				$findings[ $file ]    = [];
				$report['findings'][] = $this->get_finding( $id, $file, $expected, $public, $private, $status );
			}
		}

		if ( $findings ) {
			//collect every owner of each flagged path, including attachments whose storage looks correct
			foreach ( $this->get_attachments() as $id => $metadata ) {
				foreach ( $this->get_family( $metadata, $roots, $resolved ) ?? [] as $file ) {
					if ( isset( $findings[ $file ] ) ) {
						$findings[ $file ][] = $id;
					}
				}
			}

			foreach ( $report['findings'] as &$finding ) {
				$owners                      = $findings[ $finding['file'] ] ?? [];
				$finding['other_attachments'] = array_values( array_diff( $owners, [ $finding['attachment'] ] ) );
			}

			unset( $finding );
		}

		return $report;
	}

	/**
	 * Read only the storage metadata in bounded attachment batches.
	 *
	 * @return Generator<int, array> Metadata keyed by attachment ID.
	 */
	private function get_attachments() {
		global $wpdb;

		$cursor = 0;

		while ( true ) {
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID LIMIT %d",
				$cursor,
				self::BATCH_SIZE
			) );

			if ( ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'Unable to read the attachment list.' );
			}

			if ( ! $ids ) {
				return;
			}

			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$rows         = $wpdb->get_results( $wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				WHERE post_id IN ($placeholders) AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', %s)
				ORDER BY meta_id",
				array_merge( $ids, [ Private_Media_Attachment_Manager::POST_META_PRIVATE ] )
			), ARRAY_A );

			if ( ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'Unable to read attachment storage metadata.' );
			}

			$metadata = [];

			foreach ( $rows as $row ) {
				$id    = (int) $row['post_id'];
				$key   = $row['meta_key'];
				$value = $row['meta_value'];

				//avoid instantiating objects while inspecting unexpected serialized metadata
				$metadata[ $id ][ $key ] ??= is_serialized( $value ) ? @unserialize( trim( $value ), [ 'allowed_classes' => false ] ) : $value;
			}

			foreach ( $ids as $id ) {
				$cursor = (int) $id;
				yield $cursor => $metadata[ $cursor ] ?? [];
			}
		}
	}

	/**
	 * Normalize legacy absolute paths and use the same file family as the move operation.
	 *
	 * @param array $metadata Stored attachment metadata.
	 * @param array $roots    Configured storage roots.
	 * @param array $resolved Resolved storage roots.
	 * @return string[]|null Registered file paths, or null when the metadata is invalid.
	 */
	private function get_family( array $metadata, array $roots, array $resolved ) {
		$file   = $metadata['_wp_attached_file'] ?? '';
		$image  = $metadata['_wp_attachment_metadata'] ?? false;
		$backup = $metadata['_wp_attachment_backup_sizes'] ?? [];

		if ( ! is_string( $file ) || '' === $file || ( false !== $image && ! is_array( $image ) ) || ! is_array( $backup ) ) {
			return null;
		}

		$relative   = $file;
		$normalized = wp_normalize_path( $file );

		if ( str_starts_with( $normalized, '/' ) || preg_match( '#^[a-z]:/#i', $normalized ) ) {
			$relative = '';

			foreach ( array_merge( array_values( $roots ), array_values( $resolved ) ) as $root ) {
				if ( str_starts_with( $normalized, $root ) ) {
					$relative = substr( $normalized, strlen( $root ) );
					break;
				}
			}
		}

		return Private_Media_Attachment_Manager::get_registered_file_family( $relative, $image, $backup );
	}

	/**
	 * Check a registered path without following links below the configured storage root.
	 *
	 * @param string $root Resolved storage root.
	 * @param string $file Upload-relative file path.
	 * @return string Observed file state.
	 */
	private function get_file_state( $root, $file ) {
		$path = untrailingslashit( $root );

		foreach ( explode( '/', $file ) as $part ) {
			if ( ! is_dir( $path ) || ! is_readable( $path ) || ( '/' === DIRECTORY_SEPARATOR && ! is_executable( $path ) ) ) {
				return 'unverified';
			}

			$path .= '/' . $part;

			clearstatcache( true, $path );

			if ( is_link( $path ) ) {
				return 'unverified';
			}

			if ( ! file_exists( $path ) ) {
				return 'missing';
			}
		}

		return is_file( $path ) && is_readable( $path ) ? 'present' : 'unverified';
	}

	/**
	 * Classify the observed pair of storage locations without selecting a repair.
	 *
	 * @param string $public   Observed public file state.
	 * @param string $private  Observed private file state.
	 * @param string $expected Expected storage location.
	 * @param array  $roots    Resolved storage roots.
	 * @param string $file     Upload-relative file path.
	 * @return string|null Finding status, or null if the file is in its expected location only.
	 */
	private function get_status( $public, $private, $expected, array $roots, $file ) {
		if ( 'unverified' === $public || 'unverified' === $private ) {
			return 'unverified_path';
		}

		if ( 'present' === $public && 'present' === $private ) {
			$public_hash  = @hash_file( 'sha256', $roots['public'] . $file );
			$private_hash = @hash_file( 'sha256', $roots['private'] . $file );

			if ( false === $public_hash || false === $private_hash ) {
				return 'unverified_path';
			}

			return $public_hash === $private_hash ? 'duplicate_identical' : 'duplicate_conflict';
		}

		if ( 'missing' === $public && 'missing' === $private ) {
			return 'missing_both';
		}

		if ( 'private' === $expected && 'present' === $public ) {
			return 'stranded_public';
		}

		if ( 'public' === $expected && 'present' === $private ) {
			return 'stranded_private';
		}

		return null;
	}

	/**
	 * Build one report row.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $file     Upload-relative file path.
	 * @param string $expected Expected storage location.
	 * @param string $public   Observed public file state.
	 * @param string $private  Observed private file state.
	 * @param string $status   Finding status.
	 * @return array Report row.
	 */
	private function get_finding( $id, $file, $expected, $public, $private, $status ) {
		return [
			'attachment'        => $id,
			'file'              => $file,
			'expected'          => $expected,
			'public'            => $public,
			'private'           => $private,
			'status'            => $status,
			'other_attachments' => [],
		];
	}
}