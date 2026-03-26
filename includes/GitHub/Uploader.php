<?php
declare(strict_types=1);

namespace JCDN\GitHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uploads a file to a GitHub repository and returns permanent jsDelivr CDN URLs.
 *
 * Uses commit-based jsDelivr URLs by default — these are permanently cached
 * and survive repo/file deletions because jsDelivr stores files in S3 forever
 * after the first request.
 *
 * URL format: https://cdn.jsdelivr.net/gh/{owner}/{repo}@{commitSha}/{path}
 */
final class Uploader {

	private const GITHUB_API = 'https://api.github.com';
	private const JSDELIVR   = 'https://cdn.jsdelivr.net/gh';

	/** @return array{jsdelivr_url:string,jsdelivr_branch:string,commit_sha:string,remote_path:string,repo:string}|\WP_Error */
	public function upload( string $local_path, string $original_name, string $mime_type, string $custom_name = '' ): array|\WP_Error {
		$settings = $this->get_settings();
		$error    = $this->validate_settings( $settings );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		[ $token, $owner, $repo, $branch, $folder ] = [
			$settings['github_token'],
			$settings['github_owner'],
			$settings['github_repo'],
			$settings['github_branch'] ?: 'main',
			trim( $settings['github_folder'] ?: 'uploads', '/' ),
		];

		// Build remote path — use custom slug if provided, else timestamp+random
		$ext = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) ) ?: $this->ext_from_mime( $mime_type );

		if ( $custom_name !== '' ) {
			// Sanitize: spaces→hyphens, lowercase, strip unsafe chars, no double hyphens
			$slug = sanitize_title( $custom_name );           // 'Best LLM Course' → 'best-llm-course'
			$slug = preg_replace( '/[^a-z0-9\-]/', '', $slug ); // strip anything left
			$slug = trim( preg_replace( '/-+/', '-', $slug ), '-' );
			if ( $slug === '' ) { $slug = 'image'; }

			// Resolve slug conflict: check if path exists, append -2, -3 … until free
			$candidate   = "{$folder}/{$slug}.{$ext}";
			$suffix      = 2;
			while ( $this->get_file_sha( $token, $owner, $repo, $candidate, $branch ) !== '' ) {
				// Slot taken — but is it the SAME file? (MD5 already checked upstream via hash_lookup)
				// Different file — try next suffix
				$candidate = "{$folder}/{$slug}-{$suffix}.{$ext}";
				$suffix++;
				if ( $suffix > 99 ) break; // safety ceiling
			}
			$remote_path = $candidate;
		} else {
			$timestamp   = gmdate( 'Y-m-d\TH-i-s' );
			$random      = substr( base_convert( (string) wp_rand(), 10, 36 ), 0, 9 );
			$remote_path = "{$folder}/{$timestamp}-{$random}.{$ext}";
		}

		// Read + base64-encode file content
		$raw = file_get_contents( $local_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $raw === false ) {
			return new \WP_Error( 'file_read_error', 'Could not read local file.' );
		}
		$content = base64_encode( $raw );

		// Check if file already exists (to get its SHA for updating)
		$file_sha = $this->get_file_sha( $token, $owner, $repo, $remote_path, $branch );

		// PUT https://api.github.com/repos/{owner}/{repo}/contents/{path}
		$body = [
			'message' => sprintf( 'Upload via WordPress: %s', $original_name ),
			'content' => $content,
			'branch'  => $branch,
		];

		if ( $file_sha ) {
			$body['sha'] = $file_sha; // Required for updating existing file
		}

		$response = wp_remote_request(
			sprintf( '%s/repos/%s/%s/contents/%s', self::GITHUB_API, $owner, $repo, $remote_path ),
			[
				'method'  => 'PUT',
				'timeout' => 60,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/vnd.github+json',
					'Content-Type'  => 'application/json',
					'User-Agent'    => 'WordPress-JCDN/' . JCDN_VERSION,
				],
				'body' => wp_json_encode( $body ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'github_request_failed',
				sprintf( 'GitHub request failed: %s', $response->get_error_message() )
			);
		}

		$http_code   = (int) wp_remote_retrieve_response_code( $response );
		$body_parsed = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $http_code < 200 || $http_code >= 300 ) {
			return $this->map_github_error( $http_code, $body_parsed );
		}

		$commit_sha = $body_parsed['commit']['sha'] ?? '';
		if ( ! $commit_sha ) {
			return new \WP_Error( 'no_commit_sha', 'GitHub API did not return a commit SHA.' );
		}

		// If a stable media base URL is configured, use it as the public URL.
		// This decouples WordPress content from GitHub/jsDelivr identity.
		// Example: https://media.courselegend.com/uploads/file.webp
		$media_base_url = rtrim( get_option( 'jcdn_settings' )['media_base_url'] ?? '', '/' );
		$use_commit     = ( get_option( 'jcdn_settings' )['use_commit_url'] ?? '1' ) === '1';

		if ( $media_base_url ) {
			$public_url = $media_base_url . '/' . $remote_path;
		} elseif ( $use_commit ) {
			$public_url = sprintf( '%s/%s/%s@%s/%s', self::JSDELIVR, $owner, $repo, $commit_sha, $remote_path );
		} else {
			$public_url = sprintf( '%s/%s/%s@%s/%s', self::JSDELIVR, $owner, $repo, $branch, $remote_path );
		}

		return [
			'jsdelivr_url'    => $public_url,
			'jsdelivr_branch' => sprintf( '%s/%s/%s@%s/%s', self::JSDELIVR, $owner, $repo, $branch, $remote_path ),
			'commit_sha'      => $commit_sha,
			'remote_path'     => $remote_path,
			'repo'            => "{$owner}/{$repo}",
			'branch'          => $branch,
			'github_url'      => $body_parsed['content']['html_url'] ?? '',
		];
	}

	/**
	 * Returns the blob SHA of an existing file (needed to overwrite it).
	 * Returns empty string if the file doesn't exist.
	 */
	private function get_file_sha( string $token, string $owner, string $repo, string $path, string $branch ): string {
		$response = wp_remote_get(
			sprintf( '%s/repos/%s/%s/contents/%s?ref=%s', self::GITHUB_API, $owner, $repo, $path, $branch ),
			[
				'timeout' => 10,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/vnd.github+json',
					'User-Agent'    => 'WordPress-JCDN/' . JCDN_VERSION,
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return '';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			return '';
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return (string) ( $body['sha'] ?? '' );
	}

	/** @param array<string,mixed>|null $body */
	private function map_github_error( int $code, ?array $body ): \WP_Error {
		$message = $body['message'] ?? 'GitHub API error';

		return match ( true ) {
			$code === 401         => new \WP_Error( 'invalid_token',         'Invalid GitHub token. Check your personal access token.' ),
			$code === 403         => new \WP_Error( 'forbidden',             'GitHub access forbidden. Token may lack "Contents" permission.' ),
			$code === 404         => new \WP_Error( 'repo_not_found',        'Repository not found. Make sure it exists and is accessible.' ),
			$code === 409         => new \WP_Error( 'conflict',              'File conflict on GitHub. ' . $message ),
			$code === 422         => new \WP_Error( 'validation_failed',     'GitHub validation failed: ' . $message ),
			$code >= 500          => new \WP_Error( 'github_server_error',   'GitHub server error. Try again later.' ),
			default               => new \WP_Error( 'github_error',          "GitHub API returned {$code}: {$message}" ),
		};
	}

	private function ext_from_mime( string $mime ): string {
		return match ( $mime ) {
			'image/jpeg'   => 'jpg',
			'image/png'    => 'png',
			'image/gif'    => 'gif',
			'image/webp'   => 'webp',
			'image/svg+xml'=> 'svg',
			default        => 'jpg',
		};
	}

	/** @return array<string,string> */
	private function get_settings(): array {
		return (array) get_option( 'jcdn_settings', [] );
	}

	/** @param array<string,string> $settings */
	private function validate_settings( array $settings ): ?\WP_Error {
		if ( empty( $settings['github_token'] ) ) {
			return new \WP_Error( 'missing_token', 'GitHub token is not configured. Go to Settings → jsDelivr CDN.' );
		}
		if ( empty( $settings['github_owner'] ) ) {
			return new \WP_Error( 'missing_owner', 'GitHub owner/username is not configured.' );
		}
		if ( empty( $settings['github_repo'] ) ) {
			return new \WP_Error( 'missing_repo', 'GitHub repository name is not configured.' );
		}
		return null;
	}
}
