<?php
declare(strict_types=1);

namespace JCDN\Media;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Replaces WP attachment URLs with jsDelivr CDN URLs on the FRONTEND ONLY,
 * and only for configured post types.
 *
 * Deliberately does NOT run in:
 *   - WP admin (breaks media library, featured image picker, Gutenberg)
 *   - REST API requests (breaks Gutenberg "Could not retrieve featured image")
 *   - WP CLI
 *   - Cron
 */
final class CDNFilter {

	/** @param array<string,mixed> $settings */
	public function __construct( private readonly array $settings ) {}

	public function register(): void {
		// Only hook on frontend page renders — never admin, never REST, never CLI
		add_filter( 'wp_get_attachment_url',             [ $this, 'filter_attachment_url'   ], 20, 2 );
		add_filter( 'wp_get_attachment_image_src',       [ $this, 'filter_image_src'        ], 20, 4 );
		add_filter( 'wp_get_attachment_image_attributes', [ $this, 'filter_image_attributes' ], 20, 3 );
	}

	// ── Guards ────────────────────────────────────────────────────────

	/**
	 * Returns true only when we should swap URLs.
	 * False in: admin, REST API, CLI, cron, feed.
	 */
	private function should_filter(): bool {
		if ( is_admin() ) return false;
		if ( defined( 'REST_REQUEST' )  && REST_REQUEST )  return false;
		if ( defined( 'WP_CLI' )        && WP_CLI )        return false;
		if ( defined( 'DOING_CRON' )    && DOING_CRON )    return false;
		if ( defined( 'DOING_AJAX' )    && DOING_AJAX )    return false;
		if ( is_feed() ) return false;
		return true;
	}

	/**
	 * Returns true if the current page context matches one of the
	 * configured post types, OR if '*' (all) is configured.
	 */
	private function context_matches(): bool {
		$types = (array) ( $this->settings['cdn_post_types'] ?? [] );
		if ( empty( $types ) ) return false;
		if ( in_array( '*', $types, true ) ) return true;

		// Singular post — check the post type directly
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post ) {
				return in_array( $post->post_type, $types, true );
			}
		}

		// Archive for a post type
		if ( is_post_type_archive() ) {
			return in_array( get_queried_object()->name ?? '', $types, true );
		}

		return false;
	}

	// ── Filters ───────────────────────────────────────────────────────

	public function filter_attachment_url( string $url, int $attachment_id ): string {
		if ( ! $this->should_filter() )     return $url;
		if ( ! $this->context_matches() )   return $url;

		$cdn = get_post_meta( $attachment_id, '_jcdn_jsdelivr_url', true );
		return $cdn ?: $url;
	}

	/**
	 * @param array{0:string,1:int,2:int,3:bool}|false $image
	 * @return array{0:string,1:int,2:int,3:bool}|false
	 */
	public function filter_image_src( $image, int $attachment_id, mixed $size, bool $icon ) {
		if ( ! $image )                       return $image;
		if ( ! $this->should_filter() )       return $image;
		if ( ! $this->context_matches() )     return $image;

		$cdn = get_post_meta( $attachment_id, '_jcdn_jsdelivr_url', true );
		if ( ! $cdn ) return $image;

		// Replace src but keep dimensions so layout is preserved
		$image[0] = $cdn;
		return $image;
	}

	/**
	 * @param array<string,string> $attr
	 * @return array<string,string>
	 */
	public function filter_image_attributes( array $attr, \WP_Post $attachment, mixed $size ): array {
		if ( ! $this->should_filter() )     return $attr;
		if ( ! $this->context_matches() )   return $attr;

		$cdn = get_post_meta( $attachment->ID, '_jcdn_jsdelivr_url', true );
		if ( ! $cdn ) return $attr;

		$attr['src'] = $cdn;
		// Remove srcset/sizes — CDN serves one canonical URL, not multiple sizes
		unset( $attr['srcset'], $attr['sizes'] );
		return $attr;
	}
}
