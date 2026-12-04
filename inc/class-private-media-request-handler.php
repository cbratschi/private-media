<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Provides access to private files.
 */
class Private_Media_Request_Handler {
	/**
	 * Create instance.
	 */
	public function __construct( $init_hooks = false ) {}

	/**
	 * Handle a request.
	 */
	public function handle_request() {
		global $wp_filesystem;

		//get attachment
		$file = $this->get_file(); //get the file path
		$attachment_id = $this->file_url_to_attachment_id( $file );

		if ( ! $attachment_id ) {
			//attachment not found

			//log
			error_log('-> attachment not found: ' . $file);

			//block (private but permissions unknown)
			header( 'PvtMed-Error: Unknown Attachment' );
			$this->send_forbidden();
		}

		//check if authorized
		$authorized = $this->is_authorized( $attachment_id );

		if ( $authorized ) {
			//authorized

			// 1) check file exists
			$file = Private_Media_Attachment_Manager::get_data_dir() . $file;

			if ( ! $wp_filesystem->is_file( $file ) ) {
				//file not found

				//log
				error_log('-> attachment file not found: ' . $file);

				$this->send_response( '404' );
			}

			// 2) get content type
			$mime = wp_check_filetype( $file );

			if ( false === $mime['type'] && function_exists( 'mime_content_type' ) ) {
				$mime['type'] = mime_content_type( $file );
			}

			if ( $mime['type'] ) {
				$mimetype = $mime['type'];
			} else {
				$mimetype = 'image/' . substr( $file, strrpos( $file, '.' ) + 1 );
			}

			// 3) get last modified (for etag)
			$last_modified = gmdate( 'D, d M Y H:i:s', $wp_filesystem->mtime( $file ) );
			$etag = '"' . md5( $last_modified ) . '"';

			//send headers
			$this->send_headers( $file, $mimetype, $last_modified, $etag );

			//check etag
			$client_etag = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? stripslashes( $_SERVER['HTTP_IF_NONE_MATCH'] ) : false;

			if ( ! isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
				$_SERVER['HTTP_IF_MODIFIED_SINCE'] = false;
			}

			$client_last_modified      = trim( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			$client_modified_timestamp = $client_last_modified ? strtotime( $client_last_modified ) : 0;
			$modified_timestamp        = strtotime( $last_modified );

			if ( ( $client_last_modified && $client_etag )
				? ( ( $client_modified_timestamp >= $modified_timestamp ) && ( $client_etag === $etag ) )
				: ( ( $client_modified_timestamp >= $modified_timestamp ) || ( $client_etag === $etag ) )
				) {
				//not modified (304)
				$this->send_response( '304' );
			}

			//send file
			$this->send_response( '200 OK', $file );
		} else {
			//forbidden (403)
			$this->send_forbidden();
		}
	}

	/**
	 * Send forbidden image.
	 */
	protected function send_forbidden() {
		//return forbidden image
		$mimetype = apply_filters( 'pvtmed_forbidden_mimetype', 'image/svg+xml' );

		header( 'Content-Type: ' . $mimetype );

		$this->send_response( '403' );
	}

	/**
	 * Check if access is granted.
	 *
	 * @param WP_User|null $user User to verify, or null for the current user.
	 * @return boolean|int boolean value or 404 if unknown file
	 */
	public function is_authorized(int $attachment_id, ?WP_User $user = null) {
		if ( ! $attachment_id ) {
			return false;
		}

		//check permissions
		$authorized    = true;
		$permissions = Private_Media_Attachment_Manager::get_attachment_permissions( $attachment_id );

		if ( ! empty( $permissions ) ) {
			//has one or more permissions (i.e. is private file)
			$attachment         = get_post( $attachment_id );
			$post_parent_id     = $attachment->post_parent;

			//call filter first (overwrite default behavior)
		 	if (apply_filters( 'pvtmed_has_permissions', false, $attachment, $permissions, $user )) {
				return true;
			}

			//Note: always private mode has no effect on other permissions (could mean no access at all i.e. fully protected)

			//check hotlinking
			$hotlink_authorized = true;

			if ( isset( $permissions['disable_hotlinks'] ) && 1 === $permissions['disable_hotlinks'] ) {
				//check if linked from this website (cookie was set)
				$hotlink_authorized = filter_input( INPUT_COOKIE, 'pvtmed' );
			}

			unset( $permissions['disable_hotlinks'] );

			//check if user role rules are active
			if ( in_array( 1, $permissions, true ) ) {
				//check if user is logged in
				if ( ! $user ) {
					$user = wp_get_current_user();
				}

				if ( $user->exists() ) {
					$roles = $user->roles;

					//collect active permissions
					$authorized_roles = [];

					foreach ( $permissions as $role => $value ) {
						if ( 1 === $value ) {
							$authorized_roles[] = $role;
						}
					}

					//check password protection
					$post_password_required = ( isset( $post_parent_id ) ) ? ( post_password_required( $post_parent_id ) ) : false;

					if ( $post_password_required ) {
						//no hot linking allowed on password protected pages
						$hotlink_authorized = false;
					}

					//check at least one role matches
					$authorized = ! empty( array_intersect( $authorized_roles, $roles ) );
				} else {
					//no logged in
					$authorized = false;
				}
			}

			$authorized = $authorized && $hotlink_authorized;
		}

		//call filter
		return apply_filters( 'pvtmed_is_authorized', $authorized, $attachment_id, $permissions, $user );
	}

	/**
	 * Get file URL parameter.
	 */
	protected function get_file() {
		global $wp;

		//debug
		//error_log('Get file:');
		//error_log(json_encode($_SERVER));
		//error_log(json_encode($_GET)); //Note: empty
		//error_log(json_encode($wp->query_vars));
		//error_log(urldecode($wp->query_vars['file']));

		//Note: urldecode() needed to convert %xy values appearing sometimes in Apache redirect URL (e.g. %c2%ad which is as a single character in the database's string)
		$file = $wp->query_vars['file'] ?? '';

		return is_string( $file ) ? urldecode( $file ) : '';
	}

	/**
	 * Resolve the exact private attachment that owns a file.
	 *
	 * @param string $file Upload-relative file path.
	 * @return int Attachment ID, or zero if ownership is unknown or ambiguous.
	 */
	protected function file_url_to_attachment_id( $file ) {
		global $wpdb;

		//see https://developer.wordpress.org/reference/functions/attachment_url_to_postid/
		if ( str_contains( $file, '\\' ) || str_contains( $file, "\0" ) || array_intersect( explode( '/', $file ), [ '', '.', '..' ] ) ) {
			return 0;
		}

		//find attachment
		$paths          = $this->get_candidate_attachment_paths( $file );
		$placeholders   = implode( ', ', array_fill( 0, count( $paths ), '%s' ) );
		$attachment_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'attachment' AND m.meta_key = '_wp_attached_file'
			AND m.meta_value IN ($placeholders)",
			$paths
		) );

		if ( ! empty( $wpdb->last_error ) ) {
			error_log( 'Private Media could not verify attachment ownership.' );
			return 0;
		}

		if ( ! $attachment_ids ) {
			return 0;
		}

		update_meta_cache( 'post', $attachment_ids );

		$attachment_id = 0;

		foreach ( $attachment_ids as $candidate_id ) {
			if ( ! Private_Media_Attachment_Manager::is_private_attachment( $candidate_id ) ) {
				continue;
			}

			$attached = get_post_meta( $candidate_id, '_wp_attached_file', true );

			if ( ! in_array( $attached, $paths, true ) || ! $this->attachment_owns_file( $candidate_id, $attached, $file ) ) {
				continue;
			}

			//check ownership across all candidates rather than trusting the first result
			if ( $attachment_id ) {
				error_log( 'Private Media found multiple owners for the requested private file.' );
				return 0;
			}

			$attachment_id = (int) $candidate_id;
		}

		return $attachment_id;
	}

	/**
	 * Build exact attachment path candidates for native WordPress image variants.
	 *
	 * @param string $file Upload-relative file path.
	 * @return string[] Candidate values of _wp_attached_file.
	 */
	protected function get_candidate_attachment_paths( $file ) {
		$paths            = [ $file ];
		$extension        = pathinfo( $file, PATHINFO_EXTENSION );
		$image_extensions = wp_get_ext_types()['image'] ?? [];

		if ( ! in_array( strtolower( $extension ), $image_extensions, true ) ) {
			return $paths;
		}

		//remove resized image suffix (e.g. -212x300)
		$stem = preg_replace( '/-[0-9]+x[0-9]+$/D', '', substr( $file, 0, -strlen( $extension ) - 1 ) );

		//WordPress names intermediate sizes after the original even when it registers a scaled or rotated file
		foreach ( array_unique( array_merge( [ $extension ], $image_extensions ) ) as $image_extension ) {
			$paths[] = $stem . '.' . $image_extension;
			$paths[] = $stem . '-scaled.' . $image_extension;
			$paths[] = $stem . '-rotated.' . $image_extension;
		}

		//PDF preview images can have a numeric suffix when WordPress resolves a filename collision
		if ( preg_match( '/^(.+)-pdf(?:-[0-9]+)?$/D', $stem, $matches ) ) {
			$paths[] = $matches[1] . '.pdf';
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Confirm that an attachment registers this exact file in the same directory.
	 *
	 * @param int    $attachment_id Candidate attachment ID.
	 * @param string $attached      Upload-relative path of the main attachment.
	 * @param string $file          Requested upload-relative path.
	 * @return bool Whether the requested file belongs to the attachment.
	 */
	protected function attachment_owns_file( $attachment_id, $attached, $file ) {
		if ( $attached === $file ) {
			return true;
		}

		if ( dirname( $attached ) !== dirname( $file ) ) {
			return false;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		$filename = basename( $file );

		if ( $filename === ( $metadata['original_image'] ?? '' ) || $filename === ( $metadata['thumb'] ?? '' ) ) {
			return true;
		}

		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) {
			if ( $filename === ( $size['file'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Send response headers.
	 */
	protected function send_headers( $file, $mimetype, $last_modified, $etag ) {
		global $wp_filesystem;

		//set content type
		$mimetype = apply_filters( 'pvtmed_mimetype', $mimetype, $file );

		header( 'Content-Type: ' . $mimetype );

		if ( false === strpos( $_SERVER['SERVER_SOFTWARE'], 'Microsoft-IIS' ) ) {
			header( 'Content-Length: ' . $wp_filesystem->size( $file ) );
		}

		//set caching headers
		header( 'Last-Modified: ' . $last_modified . ' GMT' );
		header( 'ETag: ' . $etag );
		header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', current_time( 'timestamp' ) + 100000000 ) . ' GMT' );
	}

	/**
	 * Send file as response.
	 */
	protected function send_response( $status, $file = '' ) {
		global $wp_filesystem;

		//apply filters
		$file   = apply_filters( 'pvtmed_file', $file );
		$status = apply_filters( 'pvtmed_status', $status, $file );

		status_header( intval( $status ) );

		// 1) handle forbidden
		if ( '403' === $status ) {
			//support custom redirect
			$redirect = apply_filters( 'pvtmed_forbidden_redirect', false, $file );
			$status   = apply_filters( 'pvtmed_forbidden_status', $status, $file );

			if ( $redirect ) {
				wp_redirect( $redirect, $status );

				exit();
			}

			//deliver forbidden image
			$forbidden_response_content = $wp_filesystem->get_contents( PVTMED_PLUGIN_URL . 'assets/images/forbidden.svg' );

			echo apply_filters( 'pvtmed_forbidden_response_content', $forbidden_response_content, $file ); // @codingStandardsIgnoreLine

			exit();
		}

		// 2) any other values
		if ( '200 OK' !== $status ) {
			//empty response
			exit();
		}

		// 3) handle OK

		//stream the file content
		$file_handle   = fopen( $file, 'r' ); // @codingStandardsIgnoreLine
		$output_handle = fopen( 'php://output', 'w' );  // @codingStandardsIgnoreLine

		stream_copy_to_stream( $file_handle, $output_handle );
		fclose( $file_handle ); // @codingStandardsIgnoreLine
		fclose( $output_handle ); // @codingStandardsIgnoreLine

		exit();
	}
}