<?php
declare(strict_types=1);

namespace JCDN;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Plugin {

	public function run(): void {
		$settings = (array) get_option( 'jcdn_settings', [] );

		if ( is_admin() ) {
			( new Admin\Dashboard() )->register();
			( new Admin\MediaLibraryIntegration() )->register();
		}

		if ( ! empty( $settings['cdn_post_types'] ) ) {
			( new Media\CDNFilter( $settings ) )->register();
		}

		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
	}

	// ── REST routes ───────────────────────────────────────────────────

	public function register_rest_routes(): void {

		// Upload tab: convert → deduplicate → push → return URL
		register_rest_route( 'jcdn/v1', '/upload', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_upload' ],
			'permission_callback' => static fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'custom_name' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			],
		] );

		// Bulk migrate: push existing attachment (optional WebP conversion)
		register_rest_route( 'jcdn/v1', '/migrate/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_migrate' ],
			'permission_callback' => static fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'id'           => [ 'required' => true,  'type' => 'integer', 'sanitize_callback' => 'absint' ],
				'convert_webp' => [ 'required' => false, 'type' => 'boolean', 'default' => false ],
			],
		] );

		// Free server space: delete local files after confirmed CDN push
		register_rest_route( 'jcdn/v1', '/delete-local/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_delete_local' ],
			'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			'args'                => [
				'id' => [ 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ],
			],
		] );

		// Revert: remove CDN meta from attachment so it reverts to WP server URL
		register_rest_route( 'jcdn/v1', '/revert/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_revert' ],
			'permission_callback' => static fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'id' => [ 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ],
			],
		] );

		// Bulk rewrite stored URLs to use media_base_url (migration tool)
		register_rest_route( 'jcdn/v1', '/migrate-urls', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_migrate_urls' ],
			'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			'args'                => [
				'per_page' => [ 'required' => false, 'type' => 'integer', 'default' => 100, 'sanitize_callback' => 'absint' ],
			],
		] );

		// Pending: IDs of images not yet pushed to CDN (for efficient bulk migrate)
		register_rest_route( 'jcdn/v1', '/pending', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_pending' ],
			'permission_callback' => static fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'per_page' => [ 'required' => false, 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 100, 'sanitize_callback' => 'absint' ],
			],
		] );

		// Test GitHub connection (Settings tab)
		register_rest_route( 'jcdn/v1', '/test-connection', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_test' ],
			'permission_callback' => static fn() => current_user_can( 'manage_options' ),
		] );

		// Status: token health + rate limit + repo size (cached 1 hr)
		register_rest_route( 'jcdn/v1', '/status', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_status' ],
			'permission_callback' => static fn() => current_user_can( 'upload_files' ),
		] );

		// Posts list for Apply-to-Post modal
		register_rest_route( 'jcdn/v1', '/posts', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_posts' ],
			'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			'args'                => [
				's' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			],
		] );

		// Set FIFU featured image on a post
		register_rest_route( 'jcdn/v1', '/set-featured/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_set_featured' ],
			'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			'args'                => [
				'id'  => [ 'required' => true,  'type' => 'integer', 'sanitize_callback' => 'absint' ],
				'url' => [ 'required' => true,  'type' => 'string',  'sanitize_callback' => 'esc_url_raw' ],
				'alt' => [ 'required' => false, 'type' => 'string',  'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			],
		] );

		// Post meta for modal: suggested alt text + current featured
		register_rest_route( 'jcdn/v1', '/post-meta/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_post_meta' ],
			'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			'args'                => [
				'id' => [ 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ],
			],
		] );

		// Set Rank Math OG image on a post
		register_rest_route( 'jcdn/v1', '/set-og/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'rest_set_og' ],
			'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			'args'                => [
				'id'  => [ 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ],
				'url' => [ 'required' => true, 'type' => 'string',  'sanitize_callback' => 'esc_url_raw' ],
			],
		] );
	}

	// ── REST: Upload ──────────────────────────────────────────────────

	public function rest_upload( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new \WP_Error( 'missing_file', 'No file provided.', [ 'status' => 400 ] );
		}

		$f    = $files['file'];
		$mime = $f['type'];
		$path = $f['tmp_name'];
		$name = sanitize_file_name( $f['name'] );

		$allowed = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml' ];
		if ( ! in_array( $mime, $allowed, true ) ) {
			return new \WP_Error( 'invalid_type', 'Images only (JPEG, PNG, GIF, WebP, SVG).', [ 'status' => 400 ] );
		}

		$settings = (array) get_option( 'jcdn_settings', [] );
		$do_webp  = ( $settings['convert_to_webp'] ?? '1' ) === '1';

		if ( $do_webp && in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif' ], true ) ) {
			$converted = $this->convert_to_webp( $path, $name );
			if ( $converted !== null ) {
				[ $path, $name, $mime ] = $converted;
			}
		}

		// Duplicate detection: same file bytes → reuse existing CDN URL
		$hash     = (string) md5_file( $path );
		$existing = $this->hash_lookup( $hash );
		if ( $existing ) {
			return new \WP_REST_Response( [ 'success' => true, 'duplicate' => true, 'data' => $existing ], 200 );
		}

		$custom_name = sanitize_text_field( (string) ( $request->get_param( 'custom_name' ) ?? '' ) );

		$result = ( new GitHub\Uploader() )->upload( $path, $name, $mime, $custom_name );

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 500 ] );
		}

		$this->hash_store( $hash, $result );
		return new \WP_REST_Response( [ 'success' => true, 'data' => $result ], 201 );
	}

	// ── REST: Migrate existing WP attachment ──────────────────────────

	public function rest_migrate( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id           = absint( $request->get_param( 'id' ) );
		$convert_webp = (bool) $request->get_param( 'convert_webp' );
		$att          = get_post( $id );

		if ( ! $att || $att->post_type !== 'attachment' ) {
			return new \WP_Error( 'not_found', 'Attachment not found.', [ 'status' => 404 ] );
		}

		$existing = get_post_meta( $id, '_jcdn_jsdelivr_url', true );
		if ( $existing ) {
			return new \WP_REST_Response( [
				'success'      => true,
				'already_done' => true,
				'data'         => [ 'jsdelivr_url' => $existing ],
			] );
		}

		$path        = get_attached_file( $id );
		$cleanup_tmp = false;

		if ( ! $path || ! file_exists( $path ) ) {
			$remote_url = wp_get_attachment_url( $id );
			if ( ! $remote_url ) {
				return new \WP_Error( 'file_missing', sprintf( 'File for attachment #%d is missing.', $id ), [ 'status' => 404 ] );
			}
			$tmp = download_url( $remote_url, 30 );
			if ( is_wp_error( $tmp ) ) {
				return new \WP_Error( 'file_missing', 'File missing + remote fetch failed: ' . $tmp->get_error_message(), [ 'status' => 404 ] );
			}
			$path        = $tmp;
			$cleanup_tmp = true;
		}

		$mime  = get_post_mime_type( $id ) ?: ( mime_content_type( $path ) ?: 'image/jpeg' );
		$fname = basename( get_attached_file( $id ) ?: $path );

		// Ensure temp file has correct extension so wp_get_image_editor() can identify it
		if ( $cleanup_tmp && ! pathinfo( $path, PATHINFO_EXTENSION ) ) {
			$ext      = $this->ext_from_mime( $mime );
			$new_path = $path . '.' . $ext;
			rename( $path, $new_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$path = $new_path;
		}

		// Optional WebP conversion during migrate
		if ( $convert_webp && in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif' ], true ) ) {
			$converted = $this->convert_to_webp( $path, $fname );
			if ( $converted !== null ) {
				if ( $cleanup_tmp && file_exists( $path ) ) {
					wp_delete_file( $path );
					$cleanup_tmp = false;
				}
				[ $path, $fname, $mime ] = $converted;
				$cleanup_tmp = true;
			}
		}

		// Duplicate detection
		$hash = (string) md5_file( $path );
		$dup  = $this->hash_lookup( $hash );

		if ( $dup ) {
			if ( $cleanup_tmp && file_exists( $path ) ) wp_delete_file( $path );
			update_post_meta( $id, '_jcdn_jsdelivr_url',    $dup['jsdelivr_url'] );
			update_post_meta( $id, '_jcdn_jsdelivr_branch', $dup['jsdelivr_branch'] ?? '' );
			update_post_meta( $id, '_jcdn_commit_sha',      $dup['commit_sha'] ?? '' );
			update_post_meta( $id, '_jcdn_remote_path',     $dup['remote_path'] ?? '' );
			update_post_meta( $id, '_jcdn_migrated_at',     gmdate( 'Y-m-d H:i:s' ) );
			return new \WP_REST_Response( [ 'success' => true, 'duplicate' => true, 'data' => $dup ] );
		}

		$result = ( new GitHub\Uploader() )->upload( $path, $fname, $mime );

		if ( $cleanup_tmp && file_exists( $path ) ) wp_delete_file( $path );

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 500 ] );
		}

		$this->hash_store( $hash, $result );

		update_post_meta( $id, '_jcdn_jsdelivr_url',    $result['jsdelivr_url'] );
		update_post_meta( $id, '_jcdn_jsdelivr_branch', $result['jsdelivr_branch'] );
		update_post_meta( $id, '_jcdn_commit_sha',      $result['commit_sha'] );
		update_post_meta( $id, '_jcdn_remote_path',     $result['remote_path'] );
		update_post_meta( $id, '_jcdn_migrated_at',     gmdate( 'Y-m-d H:i:s' ) );

		return new \WP_REST_Response( [ 'success' => true, 'data' => $result ], 201 );
	}

	// ── REST: Delete local files ──────────────────────────────────────

	public function rest_delete_local( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = absint( $request->get_param( 'id' ) );

		if ( ! get_post_meta( $id, '_jcdn_jsdelivr_url', true ) ) {
			return new \WP_Error( 'not_migrated', 'Push to CDN first.', [ 'status' => 400 ] );
		}

		$path    = get_attached_file( $id );
		$deleted = 0;

		if ( $path && file_exists( $path ) ) { wp_delete_file( $path ); $deleted++; }

		$metadata    = wp_get_attachment_metadata( $id );
		$upload_dir  = wp_upload_dir();
		$upload_base = trailingslashit( $upload_dir['basedir'] );

		if ( ! empty( $metadata['file'] ) && ! empty( $metadata['sizes'] ) ) {
			$dir = trailingslashit( dirname( $metadata['file'] ) );
			foreach ( $metadata['sizes'] as $size_data ) {
				if ( empty( $size_data['file'] ) ) continue;
				$sp = $upload_base . $dir . $size_data['file'];
				if ( file_exists( $sp ) ) { wp_delete_file( $sp ); $deleted++; }
			}
		}
		if ( ! empty( $metadata ) ) {
			$metadata['sizes'] = [];
			wp_update_attachment_metadata( $id, $metadata );
		}

		return new \WP_REST_Response( [
			'success' => true,
			'message' => $deleted > 0 ? "Deleted {$deleted} local file(s)." : 'Already clean.',
		] );
	}

	// ── REST: Revert attachment back to WP server URL ─────────────────

	public function rest_revert( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id  = absint( $request->get_param( 'id' ) );
		$att = get_post( $id );

		if ( ! $att || $att->post_type !== 'attachment' ) {
			return new \WP_Error( 'not_found', 'Attachment not found.', [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'forbidden', 'You cannot edit this attachment.', [ 'status' => 403 ] );
		}

		delete_post_meta( $id, '_jcdn_jsdelivr_url' );
		delete_post_meta( $id, '_jcdn_jsdelivr_branch' );
		delete_post_meta( $id, '_jcdn_commit_sha' );
		delete_post_meta( $id, '_jcdn_remote_path' );
		delete_post_meta( $id, '_jcdn_migrated_at' );

		return new \WP_REST_Response( [
			'success' => true,
			'message' => 'CDN URL removed. Attachment will now serve from your WP server.',
		] );
	}

	// ── REST: Bulk rewrite stored URLs to media_base_url ───────────────

	public function rest_migrate_urls( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$s            = (array) get_option( 'jcdn_settings', [] );
		$media_base   = rtrim( $s['media_base_url'] ?? '', '/' );

		if ( ! $media_base ) {
			return new \WP_Error( 'no_base_url', 'Media Base URL is not configured in Settings.', [ 'status' => 400 ] );
		}

		$per_page = max( 1, min( 500, absint( $request->get_param( 'per_page' ) ) ) );

		// Get attachments that have _jcdn_remote_path but whose _jcdn_jsdelivr_url
		// does NOT yet start with the configured media_base_url (i.e. still raw jsDelivr).
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
			"SELECT p.ID,
			        pm_path.meta_value AS remote_path,
			        pm_url.meta_value  AS current_url
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm_path
			        ON pm_path.post_id = p.ID AND pm_path.meta_key = '_jcdn_remote_path'
			 INNER JOIN {$wpdb->postmeta} pm_url
			        ON pm_url.post_id  = p.ID AND pm_url.meta_key  = '_jcdn_jsdelivr_url'
			 WHERE p.post_type = 'attachment'
			   AND pm_url.meta_value NOT LIKE %s
			 LIMIT %d",
			$wpdb->esc_like( $media_base ) . '%',
			$per_page
		) );

		$updated = 0;
		$skipped = 0;

		foreach ( $rows as $row ) {
			if ( empty( $row->remote_path ) ) { $skipped++; continue; }
			$new_url = $media_base . '/' . ltrim( $row->remote_path, '/' );
			update_post_meta( (int) $row->ID, '_jcdn_jsdelivr_url', $new_url );
			$updated++;
		}

		// Count how many still need migration
		$remaining = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm_path
			        ON pm_path.post_id = p.ID AND pm_path.meta_key = '_jcdn_remote_path'
			 INNER JOIN {$wpdb->postmeta} pm_url
			        ON pm_url.post_id  = p.ID AND pm_url.meta_key  = '_jcdn_jsdelivr_url'
			 WHERE p.post_type = 'attachment'
			   AND pm_url.meta_value NOT LIKE %s",
			$wpdb->esc_like( $media_base ) . '%'
		) );

		return new \WP_REST_Response( [
			'updated'   => $updated,
			'skipped'   => $skipped,
			'remaining' => $remaining,
			'done'      => $remaining === 0,
		] );
	}

	// ── REST: Pending IDs (images not yet on CDN) ─────────────────────

	public function rest_pending( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$per_page = absint( $request->get_param( 'per_page' ) ) ?: 50;

		// Return the next batch of unmigrated image attachment IDs.
		// Always orders by ID ASC — as images get migrated, lower IDs disappear
		// from the list so the caller can always request "page 1" of the remainder.
		$ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore
			"SELECT p.ID FROM {$wpdb->posts} p
			 WHERE p.post_type    = 'attachment'
			   AND p.post_status IN ('inherit','private','publish')
			   AND p.post_mime_type LIKE 'image/%%'
			   AND NOT EXISTS (
			     SELECT 1 FROM {$wpdb->postmeta} pm
			     WHERE pm.post_id = p.ID AND pm.meta_key = '_jcdn_jsdelivr_url'
			   )
			 ORDER BY p.ID ASC
			 LIMIT %d",
			$per_page
		) );

		// Total remaining (for progress display)
		$total_pending = (int) $wpdb->get_var( // phpcs:ignore
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 WHERE p.post_type = 'attachment'
			   AND p.post_mime_type LIKE 'image/%%'
			   AND NOT EXISTS (
			     SELECT 1 FROM {$wpdb->postmeta} pm
			     WHERE pm.post_id = p.ID AND pm.meta_key = '_jcdn_jsdelivr_url'
			   )"
		);

		return new \WP_REST_Response( [
			'ids'           => array_map( 'intval', $ids ),
			'count'         => count( $ids ),
			'total_pending' => $total_pending,
		] );
	}

	// ── REST: Test connection ─────────────────────────────────────────

	public function rest_test(): \WP_REST_Response|\WP_Error {
		$s = (array) get_option( 'jcdn_settings', [] );
		if ( empty( $s['github_token'] ) || empty( $s['github_owner'] ) || empty( $s['github_repo'] ) ) {
			return new \WP_Error( 'missing_config', 'GitHub settings incomplete.', [ 'status' => 400 ] );
		}
		$res = $this->github_get( "repos/{$s['github_owner']}/{$s['github_repo']}", $s['github_token'] );
		if ( is_wp_error( $res ) ) return $res;

		return new \WP_REST_Response( [
			'success' => true,
			'data'    => [ 'repo' => $res['body']['full_name'], 'visibility' => $res['body']['visibility'] ],
		] );
	}

	// ── REST: Dashboard status (token + rate limit + repo size) ───────

	public function rest_status(): \WP_REST_Response|\WP_Error {
		$s = (array) get_option( 'jcdn_settings', [] );
		if ( empty( $s['github_token'] ) || empty( $s['github_owner'] ) || empty( $s['github_repo'] ) ) {
			return new \WP_REST_Response( [ 'configured' => false ] );
		}

		$cache_key = 'jcdn_status_' . md5( $s['github_token'] . $s['github_owner'] . $s['github_repo'] );
		$cached    = get_transient( $cache_key );
		if ( $cached ) {
			return new \WP_REST_Response( $cached );
		}

		$res = $this->github_get( "repos/{$s['github_owner']}/{$s['github_repo']}", $s['github_token'] );

		if ( is_wp_error( $res ) ) {
			$status = [
				'configured'     => true,
				'token_valid'    => false,
				'token_error'    => $res->get_error_message(),
				'rate_remaining' => null,
				'rate_limit'     => null,
				'repo_size_kb'   => null,
				'token_expires'  => null,
			];
			set_transient( $cache_key, $status, 5 * MINUTE_IN_SECONDS );
			return new \WP_REST_Response( $status );
		}

		$rate_remaining = (int) ( $res['headers']['x-ratelimit-remaining'] ?? 5000 );
		$rate_limit     = (int) ( $res['headers']['x-ratelimit-limit']     ?? 5000 );
		$token_expires  = $res['headers']['github-authentication-token-expiration'] ?? null;

		$status = [
			'configured'     => true,
			'token_valid'    => true,
			'token_expires'  => $token_expires,
			'rate_remaining' => $rate_remaining,
			'rate_limit'     => $rate_limit,
			'repo_size_kb'   => (int) ( $res['body']['size'] ?? 0 ),
			'repo_full_name' => $res['body']['full_name'] ?? '',
		];

		set_transient( $cache_key, $status, HOUR_IN_SECONDS );
		return new \WP_REST_Response( $status );
	}

	// ── REST: Post list for Apply-to-Post modal ───────────────────────

	public function rest_posts( \WP_REST_Request $request ): \WP_REST_Response {
		$settings   = (array) get_option( 'jcdn_settings', [] );
		$post_types = (array) ( $settings['cdn_post_types'] ?? [] );
		$post_types = array_filter( $post_types, fn( $t ) => $t !== '*' && ! empty( $t ) );
		if ( empty( $post_types ) ) {
			$post_types = [ 'post', 'course' ];
		}

		$search = sanitize_text_field( (string) ( $request->get_param( 's' ) ?? '' ) );
		$args   = [
			'post_type'      => array_values( $post_types ),
			'post_status'    => 'any',
			'posts_per_page' => 50,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		];
		if ( $search ) {
			$args['s'] = $search;
		}

		$posts = get_posts( $args );
		$items = [];
		foreach ( $posts as $post_id ) {
			$items[] = [
				'id'       => $post_id,
				'title'    => html_entity_decode( get_the_title( $post_id ) ),
				'type'     => get_post_type( $post_id ),
				'edit_url' => get_edit_post_link( $post_id, 'raw' ),
			];
		}

		return new \WP_REST_Response( [ 'success' => true, 'posts' => $items ] );
	}

	// ── REST: Set FIFU featured image ─────────────────────────────────

	public function rest_set_featured( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = absint( $request->get_param( 'id' ) );
		$url     = esc_url_raw( (string) $request->get_param( 'url' ) );

		if ( ! $post_id || ! get_post( $post_id ) ) {
			return new \WP_Error( 'not_found', 'Post not found.', [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'forbidden', 'Cannot edit this post.', [ 'status' => 403 ] );
		}
		if ( empty( $url ) ) {
			return new \WP_Error( 'missing_url', 'URL is required.', [ 'status' => 400 ] );
		}

		$alt = sanitize_text_field( (string) ( $request->get_param( 'alt' ) ?? '' ) );

		// Use FIFU's official developer API when available.
		// fifu_dev_set_image() handles metadata, dimensions, alt text correctly.
		// Raw meta fallback for sites without FIFU installed.
		if ( function_exists( 'fifu_dev_set_image' ) ) {
			fifu_dev_set_image( $post_id, $url );
		} else {
			update_post_meta( $post_id, '_thumbnail_ext_url', $url );
			delete_post_meta( $post_id, '_thumbnail_id' );
		}

		// Store alt text using FIFU's actual meta key for external image alt text
		if ( $alt ) {
			update_post_meta( $post_id, 'fifu_image_alt', $alt );
		}

		return new \WP_REST_Response( [
			'success'  => true,
			'message'  => sprintf( 'Featured image set on "%s".', get_the_title( $post_id ) ),
			'post_id'  => $post_id,
			'edit_url' => get_edit_post_link( $post_id, 'raw' ),
		] );
	}

	// ── REST: Post meta for modal (alt text + current featured) ────────

	public function rest_post_meta( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = absint( $request->get_param( 'id' ) );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		// Alt text priority: focus keyword > Rank Math SEO title > post title
		$focus_kw  = (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		$rm_title  = (string) get_post_meta( $post_id, 'rank_math_title', true );

		// Resolve Rank Math title variables (%title%, %sep%, etc.)
		if ( $rm_title ) {
			$rm_title = str_replace( [ '%title%', '%sep%' ], [ get_the_title( $post_id ), '|' ], $rm_title );
			$rm_title = (string) preg_replace( '/%[^%]+%/', '', $rm_title );
			$rm_title = trim( $rm_title );
		}

		$post_title = get_the_title( $post_id );

		if ( $focus_kw ) {
			$suggested_alt = $focus_kw;
			$alt_source    = 'Focus keyword';
		} elseif ( $rm_title ) {
			$suggested_alt = $rm_title;
			$alt_source    = 'SEO title';
		} else {
			$suggested_alt = $post_title;
			$alt_source    = 'Post title';
		}

		// Current featured image URL (FIFU external takes priority over WP native)
		$current_featured = null;
		$ext_url = get_post_meta( $post_id, '_thumbnail_ext_url', true );
		if ( $ext_url ) {
			$current_featured = $ext_url;
		} elseif ( has_post_thumbnail( $post_id ) ) {
			$current_featured = get_the_post_thumbnail_url( $post_id, 'thumbnail' ) ?: null;
		}

		return new \WP_REST_Response( [
			'success'          => true,
			'suggested_alt'    => $suggested_alt,
			'alt_source'       => $alt_source,
			'current_featured' => $current_featured,
		] );
	}

	// ── REST: Set Rank Math OG image ──────────────────────────────────

	public function rest_set_og( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = absint( $request->get_param( 'id' ) );
		$url     = esc_url_raw( (string) $request->get_param( 'url' ) );

		if ( ! $post_id || ! get_post( $post_id ) ) {
			return new \WP_Error( 'not_found', 'Post not found.', [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'forbidden', 'Cannot edit this post.', [ 'status' => 403 ] );
		}
		if ( empty( $url ) ) {
			return new \WP_Error( 'missing_url', 'URL is required.', [ 'status' => 400 ] );
		}

		update_post_meta( $post_id, 'rank_math_facebook_image',    $url );
		update_post_meta( $post_id, 'rank_math_twitter_image',     $url );
		delete_post_meta( $post_id, 'rank_math_facebook_image_id' );
		delete_post_meta( $post_id, 'rank_math_twitter_image_id' );

		return new \WP_REST_Response( [
			'success'  => true,
			'message'  => sprintf( 'OG image set on "%s".', get_the_title( $post_id ) ),
			'post_id'  => $post_id,
			'edit_url' => get_edit_post_link( $post_id, 'raw' ),
		] );
	}

	// ── WebP conversion ───────────────────────────────────────────────

	/** @return array{string,string,string}|null */
	private function convert_to_webp( string $path, string $name ): ?array {
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) return null;
		$editor->set_quality( 90 );
		$info     = pathinfo( $path );
		$webp_tmp = $info['dirname'] . '/' . $info['filename'] . '-webp-' . time() . '.webp';
		$saved    = $editor->save( $webp_tmp, 'image/webp' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) return null;
		$new_name = preg_replace( '/\.[^.]+$/', '.webp', $name ) ?: $name;
		return [ $saved['path'], $new_name, 'image/webp' ];
	}

	// ── Hash deduplication ────────────────────────────────────────────

	/** @return array<string,string>|null */
	private function hash_lookup( string $hash ): ?array {
		$index = (array) get_option( 'jcdn_hash_index', [] );
		return isset( $index[ $hash ] ) ? $index[ $hash ] : null;
	}

	/** @param array<string,string> $result */
	private function hash_store( string $hash, array $result ): void {
		$index = (array) get_option( 'jcdn_hash_index', [] );
		$index[ $hash ] = [
			'jsdelivr_url'    => $result['jsdelivr_url'],
			'jsdelivr_branch' => $result['jsdelivr_branch'] ?? '',
			'commit_sha'      => $result['commit_sha']      ?? '',
			'remote_path'     => $result['remote_path']     ?? '',
		];
		if ( count( $index ) > 10000 ) {
			$index = array_slice( $index, -9000, null, true );
		}
		update_option( 'jcdn_hash_index', $index, false );
	}

	private function ext_from_mime( string $mime ): string {
		return match ( $mime ) {
			'image/jpeg'    => 'jpg',
			'image/png'     => 'png',
			'image/gif'     => 'gif',
			'image/webp'    => 'webp',
			'image/svg+xml' => 'svg',
			default         => 'jpg',
		};
	}

	// ── Shared GitHub GET helper ──────────────────────────────────────

	/**
	 * @return array{body:array<string,mixed>,headers:array<string,string>}|\WP_Error
	 */
	private function github_get( string $endpoint, string $token ): array|\WP_Error {
		$response = wp_remote_get(
			'https://api.github.com/' . $endpoint,
			[
				'timeout' => 10,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/vnd.github+json',
					'User-Agent'    => 'WordPress-JCDN/' . JCDN_VERSION,
				],
			]
		);
		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true ) ?? [];

		if ( $code !== 200 ) {
			$msg = match ( $code ) {
				401 => 'Token is invalid or expired. Generate a new GitHub token.',
				403 => 'Token lacks Contents: Read & Write permission.',
				404 => 'Repository not found. Check owner and repo name.',
				default => "GitHub API returned HTTP {$code}: " . ( $body['message'] ?? 'Unknown error' ),
			};
			return new \WP_Error( "github_{$code}", $msg );
		}

		$raw_headers = wp_remote_retrieve_headers( $response );
		$headers     = [];
		foreach ( (array) $raw_headers as $k => $v ) {
			$headers[ strtolower( $k ) ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
		}

		return [ 'body' => $body, 'headers' => $headers ];
	}
}
