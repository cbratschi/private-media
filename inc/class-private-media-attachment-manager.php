<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Manages private and public attachments.
 */
class Private_Media_Attachment_Manager {
	//data directory
	protected static $root_data_dirname = 'pvtmed-uploads';

	//post meta
	const POST_META_PRIVATE  = 'pvtmed_private';
	const POST_META_SETTINGS = 'pvtmed_settings';

	protected static $fix_prefixes = [
		'default' => [
			'src'  => 'src="',
			'href' => 'href="'
		],

		'video'   => [
			'flv'  => 'flv="',
			'mp4'  => 'mp4="',
			'm4v'  => 'm4v="',
			'webm' => 'webm="',
			'ogv'  => 'ogv="',
			'wmv'  => 'wmv="'
		],

		'audio'   => [
			'mp3' => 'mp3="',
			'm4a' => 'm4a="',
			'ogg' => 'ogg="',
			'wav' => 'wav="',
			'wma' => 'wma="'
		],
	];

	/**
	 * Create instance.
	 */
	public function __construct( $init_hooks = false ) {

		if ( $init_hooks ) {
			add_filter( 'pre_delete_attachment', [ $this, 'prevent_shared_attachment_deletion' ], 10, 2 );
			add_action( 'delete_attachment', [ $this, 'delete_attachment' ], -10, 1 );

			add_filter( 'add_post_metadata', [ $this, 'add_post_metadata' ], 10, 5 );
			add_filter( '_wp_relative_upload_path', [ $this, 'wp_relative_upload_path' ], -10, 2 );
			add_filter( 'get_attached_file', [ $this, 'get_attached_file' ], -10, 2 );
			add_filter( 'wp_get_attachment_url', [ $this, 'wp_get_attachment_url' ], -10, 2 );
			add_filter( 'get_image_tag_class', [ $this, 'get_image_tag_class' ], -10, 4 );
			add_filter( 'wp_calculate_image_srcset', [ $this, 'wp_calculate_image_srcset' ], 10, 5 );

			//Duplicator Pro
			add_action( 'duplicator_pro_first_login_after_install', [ $this, 'reset_htaccess'] );
		}
	}

	/**
	 * Get the name of the root directory used to store all protected fles.
	 */
	public static function get_root_dir_name() {
		return self::$root_data_dirname;
	}

	/**
	 * Get the data directory (full path with trailing slash).
	 */
	public static function get_data_dir() {
		WP_Filesystem();

		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			self::trigger_plugin_error( __( 'File system not available.', 'pvtmed' ), E_USER_ERROR );
		}

		$data_dir = trailingslashit( $wp_filesystem->wp_content_dir() . self::$root_data_dirname );

		return trailingslashit( $data_dir );
	}

	/**
	 * Create the data directory if needed an add .htaccess file.
	 *
	 * .htaccess file redirect to rewrite rule URL (/pvtmed/<file>)
	 */
	public function maybe_setup_directories($reset = false) {
		// 1) create the data directory
		$root_dir = self::get_data_dir();
		$result   = true;

		global $wp_filesystem;

		if ( ! $wp_filesystem->is_dir( $root_dir ) ) {
			$result = $result && $this->create_data_dir();
		}

		// 2) create .htaccess file in data directory
		$htaccess_path = $root_dir . '.htaccess';

		if ( $reset || ! $wp_filesystem->is_file( $htaccess_path ) ) {
			$result = $result && $this->generate_restricted_htaccess( $htaccess_path );
		}

		return $result;
	}

	/**
	 * Reset the .htaccess file (e.g. after server migration).
	 */
	public function reset_htaccess() {
		$this->maybe_setup_directories(true);
	}

	/**
	 * Move all private files to be in the private or public folder.
	 *
	 * Note: runs on plugin activation only
	 */
	public function apply_plugin_private_policy( $apply ) {
		//get all private attachments
		$attachment_ids = $this->get_all_private_attachment_ids();
		$operation      = ( $apply ) ? 'private' : 'public';

		if ( ! empty( $attachment_ids ) ) {
			//move files
			foreach ( $attachment_ids as $key => $attachment_id ) {
				//keep private flag
				$this->move_media( $attachment_id, $operation, false );
			}

			//modify HTML markup (Note: does not support ACF fields)
			if ( $apply ) {
				//on activate
				$this->replace_public_markup_in_posts();
			} else {
				//on deactivate
				$this->replace_private_markup_in_posts();
			}
		}
	}

	/**
	 * Private links are now broken: mark them in post_content.
	 */
	protected function replace_private_markup_in_posts() {
		global $wpdb;

		$public_upload_url  = self::get_public_upload_url();
		$private_upload_url = self::get_private_upload_url();

		foreach ( self::$fix_prefixes as $type => $types ) {
			//skip URL updates
			if ( 'audio' === $type || 'video' === $type ) {
				if ( ! get_option( 'pvtmed_deactivate_migrate_' . $type, false ) ) {
					continue;
				} else {
					delete_option( 'pvtmed_deactivate_migrate_' . $type );
				}
			}

			//modify HTML attributes
			foreach ( $types as $key => $prefix ) {
				$affected_rows = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->posts} SET `post_content` = REPLACE ( `post_content`, %s, %s ) WHERE (`post_content` LIKE %s)",
						//previous private URL
						$prefix . $private_upload_url,
						//insert data-pvtmed="needs-fix" before
						'data-pvtmed="needs-fix" ' . $prefix . $public_upload_url,
						//URL pattern
						'%' . $prefix . $private_upload_url . '%'
					)
				);

				//store amount
				if ( $affected_rows > 0 ) {
					update_option( 'pvtmed_needs_fix_' . $key, true, false );
				}
			}
		}
	}

	/**
	 * Remove previously added markers again.
	 */
	protected function replace_public_markup_in_posts() {
		global $wpdb;

		$public_upload_url  = self::get_public_upload_url();
		$private_upload_url = self::get_private_upload_url();

		//iterate list of prefixes
		foreach ( self::$fix_prefixes as $type => $types ) {
			foreach ( $types as $key => $prefix ) {
				if ( get_option( 'pvtmed_needs_fix_' . $key ) ) {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->posts} SET `post_content` = REPLACE ( `post_content`, %s, %s ) WHERE (`post_content` LIKE %s)",
							//previous value
							'data-pvtmed="needs-fix" ' . $prefix . $public_upload_url,
							//corrected value
							$prefix . $private_upload_url,
							//search pattern
							'%data-pvtmed="needs-fix" ' . $prefix . $public_upload_url . '%'
						)
					);

					delete_option( 'pvtmed_needs_fix_' . $key );
				}
			}
		}
	}

	/**
	 * Get IDs of all private attachments.
	 */
	protected function get_all_private_attachment_ids() {
		$args = [
			'fields'      => 'ids',
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'meta_query'  => [
				[
					'key'   => self::POST_META_PRIVATE,
					'value' => true,
					'type'  => 'BOOLEAN'
				]
			]
		];
		$query = new WP_Query( $args );

		wp_reset_postdata();

		return ( $query->posts ) ? $query->posts : [];
	}

	/**
	 * Filter post meta additions. Prevents private files being using in enclosures.
	 *
	 *   - https://developer.wordpress.org/reference/hooks/add_meta_type_metadata/
	 *
	 * Enclosure:
	 *
	 *   - https://github.com/WordPress/WordPress/blob/a2c7bba031f4d6b84193103f13662c185bb0a156/wp-includes/class-wp-xmlrpc-server.php#L5672
	 *   - https://github.com/WordPress/WordPress/blob/a2c7bba031f4d6b84193103f13662c185bb0a156/wp-includes/class-wp-xmlrpc-server.php#L976
	 *   - https://odd.blog/2004/10/11/enclosures-in-wordpress/
	 */
	public function add_post_metadata( $check, $object_id, $meta_key, $meta_value, $unique ) {
		if ( 'enclosure' === $meta_key ) {
			//get all post attachments
			$args = [
				'post_parent'    => $object_id,
				'post_type'      => 'attachment',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order',
				'order'          => 'ASC'
			];
			$attachments = get_children( $args );

			foreach ( $attachments as $attachment ) {
				if ( self::is_private_attachment( $attachment->ID ) ) {
					//private file
					$private_upload_url = self::get_private_upload_url();

					//do not allow private files in enclosures
					if ( false !== strpos( $meta_value, $private_upload_url ) ) {
						$check = false;
					}
				}
			}
		}

		return $check;
	}

	/**
	 * Prevent WordPress from deleting bytes referenced by another attachment.
	 *
	 * @param WP_Post|false|null $delete Prior deletion decision.
	 * @param WP_Post            $post   Attachment being deleted.
	 * @return WP_Post|false|null Whether WordPress should continue the deletion.
	 */
	public function prevent_shared_attachment_deletion( $delete, $post ) {
		if ( null !== $delete || empty( $post->ID ) ) {
			return $delete;
		}

		if ( $this->has_shared_attachment_file( $post->ID ) ) {
			error_log( 'Private Media kept attachment ' . absint( $post->ID ) . ' because another attachment uses the same file.' );
			return false;
		}

		return null;
	}

	/**
	 * Check for another attachment using the exact file in the same storage.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether another record references the effective storage path.
	 */
	protected function has_shared_attachment_file( $attachment_id ) {
		global $wpdb;

		$public_dir  = self::get_public_upload_directory();
		$private_dir = self::get_data_dir();
		$stored_file = get_attached_file( $attachment_id, true );
		$active_file = get_attached_file( $attachment_id );

		if ( ! is_string( $stored_file ) || ! is_string( $active_file ) || '' === $active_file ) {
			return false;
		}

		if ( str_starts_with( $stored_file, $public_dir ) ) {
			$relative = substr( $stored_file, strlen( $public_dir ) );
		} elseif ( str_starts_with( $stored_file, $private_dir ) ) {
			$relative = substr( $stored_file, strlen( $private_dir ) );
		} else {
			return false;
		}

		$attachment_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'attachment' AND p.ID <> %d
			AND m.meta_key = '_wp_attached_file' AND m.meta_value IN ( %s, %s, %s )",
			$attachment_id,
			$relative,
			$public_dir . $relative,
			$private_dir . $relative
		) );

		if ( ! empty( $wpdb->last_error ) ) {
			error_log( 'Private Media could not verify shared attachment references.' );
			return true;
		}

		foreach ( $attachment_ids as $other_id ) {
			if ( get_attached_file( (int) $other_id ) === $active_file ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete an attachment.
	 */
	public function delete_attachment( $attachment_id ) {
		//check if private file
		if ( ! self::is_private_attachment( $attachment_id ) ) {
			//skip public
			return;
		}

		//delete all files (see https://developer.wordpress.org/reference/functions/wp_delete_attachment_files/)
		$meta         = wp_get_attachment_metadata( $attachment_id );
		$backup_sizes = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$file         = get_attached_file( $attachment_id );
		$private_dir  = self::get_data_dir();

		//debug
		//error_log(json_encode($meta));

		//delete thumbnail
		if ( ! empty( $meta['thumb'] ) ) {
			global $wpdb;

			//check if thumbnail is being used
			if ( ! $wpdb->get_row( $wpdb->prepare( "SELECT meta_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attachment_metadata' AND meta_value LIKE %s AND post_id <> %d", '%' . $wpdb->esc_like( $meta['thumb'] ) . '%', $attachment_id ) ) ) {
				$thumbfile = str_replace( basename( $file ), $meta['thumb'], $file );
				$thumbfile = apply_filters( 'wp_delete_file', $thumbfile );

				@ unlink( path_join( $private_dir, $thumbfile ) ); // @codingStandardsIgnoreLine
			}
		}

		//delete intermediate image sizes
		if ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size => $sizeinfo ) {
				$intermediate_file = str_replace( basename( $file ), $sizeinfo['file'], $file );
				$intermediate_file = apply_filters( 'wp_delete_file', $intermediate_file );

				@ unlink( path_join( $private_dir, $intermediate_file ) ); // @codingStandardsIgnoreLine
			}
		}

		//delete original image
		if ( ! empty( $meta['original_image'] ) ) {
			$original_image = str_replace( basename( $file ), $meta['original_image'], $file );

			if ( ! empty( $original_image ) ) {
				$original_image = path_join( $private_dir, $original_image );
				$original_image = apply_filters( 'wp_delete_file', $original_image );

				@ unlink( $original_image );
			}
		}

		//delete backup image sizes
		if ( is_array( $backup_sizes ) ) {
			foreach ( $backup_sizes as $size ) {
				$del_file = path_join( dirname( $meta['file'] ), $size['file'] );
				$del_file = apply_filters( 'wp_delete_file', $del_file );

				@ unlink( path_join( $private_dir, $del_file ) ); // @codingStandardsIgnoreLine
			}
		}

		//delete main attachment file
		@ unlink( $file );
	}

	/**
	 * Modify relative upload path of file.
	 *
	 * See https://developer.wordpress.org/reference/hooks/_wp_relative_upload_path/.
	 */
	public function wp_relative_upload_path( $new_path, $path ) {
		//check if private file
		$private_dir = self::get_data_dir();

		if ( 0 === strpos( $new_path, $private_dir ) ) {
			//create relative path from full path
			$new_path = str_replace( $private_dir, '', $new_path );
			$new_path = ltrim( $new_path, '/' );
		}

		return $new_path;
	}

	/**
	 * Convert path of private files.
	 *
	 * See https://developer.wordpress.org/reference/hooks/get_attached_file/.
	 */
	public function get_attached_file( $path, $attachment_id ) {
		//check if private file
		if ( self::is_private_attachment( $attachment_id ) ) {
			//private file
			$public_dir  = self::get_public_upload_directory();
			$private_dir = self::get_data_dir();
			$path        = str_replace( $public_dir, $private_dir, $path );
		}

		return $path;
	}

	/**
	 * Return the attachment URL.
	 */
	public function wp_get_attachment_url( $url, $attachment_id ) {
		//check if private file
		if ( self::is_private_attachment( $attachment_id ) ) {
			//private file
			$public_upload_url  = self::get_public_upload_url();
			$private_upload_url = self::get_private_upload_url();
			$url                = str_replace( $public_upload_url, $private_upload_url, $url );
		}

		return $url;
	}

	/**
	 * Add custom CSS class.
	 */
	public function get_image_tag_class( $class, $id, $align, $size ) {
		$class .= ' pvtmed-enabled';

		return $class;
	}

	/**
	 * Convert all image URLs used by srcsets.
	 */
	public function wp_calculate_image_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		//check if private URL is being used
		$private_upload_url = self::get_private_upload_url();

		if ( false !== strpos( $image_src, $private_upload_url ) ) {
			//private file
			$public_upload_url = self::get_public_upload_url();

			//convert all source files URLs
			foreach ( $sources as $key => $url ) {
				$sources[ $key ] = str_replace( $public_upload_url, $private_upload_url, $url );
			}
		}

		return $sources;
	}

	/**
	 * Move an attachment and its complete registered file family.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $operation     Destination visibility.
	 * @param bool   $update_meta   Whether to change the privacy flag and settings.
	 * @param array  $permissions   Requested private attachment settings.
	 * @return bool Whether the complete move and its state were verified.
	 */
	protected function move_media( $attachment_id, $operation, $update_meta = true, array $permissions = [] ) {
		global $wp_filesystem;

		$public_dir  = self::get_public_upload_directory();
		$private_dir = self::get_data_dir();
		$file_path   = get_attached_file( $attachment_id, true );

		if ( ! $wp_filesystem || ! is_string( $file_path ) || ! in_array( $operation, [ 'public', 'private' ], true ) ) {
			return false;
		}

		if ( $update_meta && $this->has_shared_attachment_file( $attachment_id ) ) {
			return false;
		}

		$previous_permissions = self::get_attachment_permissions( $attachment_id );

		if ( $update_meta && ! empty( $previous_permissions ) && ! is_array( $previous_permissions ) ) {
			return false;
		}

		$previous_permissions = is_array( $previous_permissions ) ? $previous_permissions : [];

		if ( str_starts_with( $file_path, $public_dir ) ) {
			$relative = substr( $file_path, strlen( $public_dir ) );
		} elseif ( str_starts_with( $file_path, $private_dir ) ) {
			$relative = substr( $file_path, strlen( $private_dir ) );
		} else {
			return false;
		}

		$destination_basedir = 'public' === $operation ? $public_dir : $private_dir;
		$source_basedir      = 'public' === $operation ? $private_dir : $public_dir;
		$subdir              = dirname( $relative );
		$subdir              = '.' === $subdir ? '' : trailingslashit( $subdir );
		$attachment_meta     = wp_get_attachment_metadata( $attachment_id, true );
		$backups             = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$files               = self::get_registered_file_family( $relative, $attachment_meta, $backups );

		if ( null === $files ) {
			return false;
		}

		$moves = [];

		foreach ( $files as $file ) {
			$source      = $source_basedir . $file;
			$destination = $destination_basedir . $file;

			//activation may find a file already in protected storage
			if ( ! $update_meta && 'private' === $operation && ! $wp_filesystem->exists( $source ) && $wp_filesystem->is_file( $destination ) ) {
				continue;
			}

			//missing sources and collisions must not alter files or attachment metadata
			if ( ! $wp_filesystem->is_file( $source ) || $wp_filesystem->exists( $destination ) ) {
				return false;
			}

			$moves[ $source ] = $destination;
		}

		//create the destination path using the configured WordPress filesystem
		//main folder
		//see maybe_setup_directories()
		/*
		if ( ! $wp_filesystem->is_dir( $private_dir ) ) {
			$wp_filesystem->mkdir( $private_dir );
		}
		*/
		$partial_path = $destination_basedir;

		foreach ( explode( '/', untrailingslashit( $subdir ) ) as $fragment ) {
			if ( '' === $fragment ) {
				continue;
			}

			$partial_path .= $fragment;

			if ( ! $wp_filesystem->is_dir( $partial_path ) && ! $wp_filesystem->mkdir( $partial_path ) ) {
				return false;
			}

			$partial_path = trailingslashit( $partial_path );
		}

		$moved = [];

		foreach ( $moves as $source => $destination ) {
			$success = $wp_filesystem->move( $source, $destination, false );

			if ( ! $wp_filesystem->exists( $source ) && $wp_filesystem->is_file( $destination ) ) {
				$moved[ $source ] = $destination;
			} else {
				//a successful copy with the original still present is not a move
				if ( $success && $wp_filesystem->is_file( $source ) && $wp_filesystem->is_file( $destination ) &&
					! $wp_filesystem->delete( $destination, false, 'f' ) ) {
					error_log( 'Private Media could not roll back an incomplete copy.' );
				}

				$success = false;
			}

			if ( ! $success ) {
				$this->restore_moved_media_files( $moved );
				return false;
			}
		}

		//WordPress stores the same upload-relative path for both storage roots
		$stored_path = $public_dir . $relative;
		$old_path    = get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( $file_path !== $stored_path ) {
			update_attached_file( $attachment_id, $stored_path );

			if ( get_attached_file( $attachment_id, true ) !== $stored_path ) {
				$this->restore_attachment_path( $attachment_id, $old_path );
				$this->restore_moved_media_files( $moved );
				return false;
			}
		}

		if ( $update_meta ) {
			$settings_saved = $this->write_attachment_permissions( $attachment_id, $permissions );
			$private        = 'private' === $operation;

			if ( $settings_saved ) {
				//set the private post meta flag (Note: boolean is stored as '1'/'' for true/false)
				update_post_meta( $attachment_id, self::POST_META_PRIVATE, $private );
			}

			if ( ! $settings_saved || self::is_private_attachment( $attachment_id ) !== $private ) {
				if ( ! $this->write_attachment_permissions( $attachment_id, $previous_permissions ) ) {
					error_log( 'Private Media could not restore attachment permissions after a failed move.' );
				}

				if ( $file_path !== $stored_path ) {
					$this->restore_attachment_path( $attachment_id, $old_path );
				}

				$this->restore_moved_media_files( $moved );

				return false;
			}
		}

		return true;
	}

	/**
	 * List the registered files that belong to one attachment.
	 *
	 * @param string      $relative        Upload-relative path of the attached file.
	 * @param array|false $attachment_meta WordPress attachment metadata.
	 * @param mixed       $backups         Stored image editor backup metadata.
	 * @return string[]|null Upload-relative file paths, or null for invalid paths or metadata.
	 */
	public static function get_registered_file_family( $relative, $attachment_meta, $backups ) {
		if ( str_contains( $relative, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $relative ) ||
			array_intersect( explode( '/', $relative ), [ '', '.', '..' ] ) ) {
			return null;
		}

		$sizes = $attachment_meta['sizes'] ?? [];

		if ( ! is_array( $sizes ) ) {
			return null;
		}

		//collect the original, intermediate sizes and editor backups as one file family
		$files = [ basename( $relative ) ];

		foreach ( [ 'thumb', 'original_image' ] as $key ) {
			if ( ! empty( $attachment_meta[ $key ] ) ) {
				$files[] = $attachment_meta[ $key ];
			}
		}

		foreach ( [ $sizes, is_array( $backups ) ? $backups : [] ] as $registered_sizes ) {
			foreach ( $registered_sizes as $size ) {
				if ( ! is_array( $size ) ) {
					return null;
				}

				$files[] = $size['file'] ?? '';
			}
		}

		$directory = dirname( $relative );
		$prefix    = '.' === $directory ? '' : trailingslashit( $directory );
		$family    = [];

		foreach ( $files as $file ) {
			if ( ! is_string( $file ) || '' === $file || in_array( $file, [ '.', '..' ], true ) ||
				basename( $file ) !== $file || str_contains( $file, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $file ) ) {
				return null;
			}

			$family[] = $prefix . $file;
		}

		return array_values( array_unique( $family ) );
	}

	/**
	 * Restore the original attached-file metadata after an incomplete move.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Previously stored attached-file metadata.
	 * @return void
	 */
	protected function restore_attachment_path( $attachment_id, $path ) {
		update_post_meta( $attachment_id, '_wp_attached_file', $path );

		if ( get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $path ) {
			error_log( 'Private Media could not restore the original attachment path after a failed move.' );
		}
	}

	/**
	 * Restore files that were moved before an attachment-family failure.
	 *
	 * @param array $moved Prior source paths mapped to their destinations.
	 * @return void
	 */
	protected function restore_moved_media_files( array $moved ) {
		global $wp_filesystem;

		foreach ( array_reverse( $moved, true ) as $source => $destination ) {
			if ( ! $wp_filesystem->move( $destination, $source, false ) || ! $wp_filesystem->is_file( $source ) ||
				$wp_filesystem->exists( $destination ) ) {
				error_log( 'Private Media could not roll back a file move. Check the attachment storage before retrying.' );
			}
		}
	}

	/**
	 * Save protection settings and verify the stored value.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $permissions   Requested permissions; empty removes settings.
	 * @return bool Whether the settings match the requested value.
	 */
	protected function write_attachment_permissions( $attachment_id, array $permissions ) {
		if ( $permissions ) {
			update_post_meta( $attachment_id, self::POST_META_SETTINGS, $permissions );
		} else {
			delete_post_meta( $attachment_id, self::POST_META_SETTINGS );
		}

		$saved = self::get_attachment_permissions( $attachment_id );

		return ( is_array( $saved ) ? $saved : [] ) === $permissions;
	}

	/**
	 * Set the attachment state.
	 *
	 * Note: $attachment is array, not a WP_Post instance!
	 */
	public function set_attachment_permissions( $attachment, $permissions = null ) {
		//accept integer parameters
		if (is_integer( $attachment )) {
			$attachment_id = $attachment;
			$attachment = get_post( $attachment_id, ARRAY_A ); //backwards compatible (using array)
		} else {
			$attachment_id = $attachment['ID'];
		}

		//check private
		$private = ! empty( $permissions ) && in_array( 1, array_values( $permissions ), true );

		//check if move required (state changed)
		$location_changed = self::is_private_attachment( $attachment_id ) !== $private;

		if ($location_changed) {
			//move needed
			if ( $private ) {
				//private file
				$mime_type = $attachment['post_mime_type'];

				//skip URL updates for video/audio HTML in activation/deactivation of plugin
				if ( 0 === strpos( $mime_type, 'video' ) ) {
					update_option( 'pvtmed_deactivate_migrate_video', true, false );
				}

				if ( 0 === strpos( $mime_type, 'audio' ) ) {
					update_option( 'pvtmed_deactivate_migrate_audio', true, false );
				}

				//move the file family before setting its private flag
				if ( ! $this->move_media( $attachment_id, 'private', true, $permissions ) ) {
					return false;
				}
			} else {
				//move the file family before clearing its private flag
				if ( ! $this->move_media( $attachment_id, 'public' ) ) {
					return false;
				}
			}
		} else {
			//update permissions without moving the attachment
			$requested_permissions = $private ? $permissions : [];
			$saved_permissions      = self::get_attachment_permissions( $attachment_id );
			$saved_permissions      = is_array( $saved_permissions ) ? $saved_permissions : [];

			if ( $requested_permissions !== $saved_permissions && $this->has_shared_attachment_file( $attachment_id ) ) {
				return false;
			}

			return $this->write_attachment_permissions( $attachment_id, $requested_permissions );
		}

		return true;
	}

	/**
	 * Create the data directory.
	 */
	protected function create_data_dir() {
		global $wp_filesystem;

		return $wp_filesystem->mkdir( self::get_data_dir() );
	}

	/**
	 * Creates the .htaccess file in the data directory if needed.
	 *
	 * Default is the template version which can be modified by the
	 * pvtmed_htaccess_rules filter.
	 */
	protected function generate_restricted_htaccess( $file_path ) {
		WP_Filesystem();

		global $wp_filesystem;

		$site_url       = get_option( 'siteurl' );
		$htaccess_rules = $wp_filesystem->get_contents( PVTMED_PLUGIN_PATH . 'assets/data/htaccess.txt' );
		$htaccess_rules = str_replace( '[SITE_URL]', $site_url, $htaccess_rules );
		$htaccess_rules = apply_filters( 'pvtmed_htaccess_rules', $htaccess_rules );

		if ( ! $wp_filesystem->is_file( $file_path ) ) {
			$result = $wp_filesystem->touch( $file_path );

			return $result && $wp_filesystem->put_contents( $file_path, $htaccess_rules, 0644 );
		}

		return true;
	}

	/**
	 * Check if an attachment is private (i.e. the file is stored at the private folder location).
	 */
	public static function is_private_attachment( $attachment_id ) {
		return get_post_meta( $attachment_id, self::POST_META_PRIVATE, true ) === '1';
	}

	/**
	 * Get the raw permission array.
	 */
	public static function get_attachment_permissions( $attachment_id ) {
		return get_post_meta( $attachment_id, self::POST_META_SETTINGS, true );
	}

	/**
	 * Get the public upload directory URL.
	 */
	public static function get_public_upload_url() {
		$upload_dir        = wp_upload_dir();
		$public_upload_url = trailingslashit( $upload_dir['baseurl'] );

		return $public_upload_url;
	}

	/**
	 * Get the public upload directory.
	 */
	public static function get_public_upload_directory() {
		$upload_dir = wp_upload_dir();
		$public_dir = trailingslashit( $upload_dir['basedir'] );

		return $public_dir;
	}

	/**
	 * Get the private upload directory URL (data directory URL).
	 */
	public static function get_private_upload_url() {
		$site_url           = get_option( 'siteurl' );
		$private_upload_url = trailingslashit( $site_url ) . str_replace( ABSPATH, '', self::get_data_dir() );

		//apply filter
		$private_upload_url = apply_filters( 'pvtmed_private_upload_url', $private_upload_url );

		return $private_upload_url;
	}
}
