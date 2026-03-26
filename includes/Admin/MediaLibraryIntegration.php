<?php
declare(strict_types=1);

namespace JCDN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a "jsDelivr CDN" column to the Media Library list view,
 * and a "Push to CDN" button on individual attachment edit screens.
 */
final class MediaLibraryIntegration {

	public function register(): void {
		add_filter( 'manage_media_columns',        [ $this, 'add_column' ] );
		add_action( 'manage_media_custom_column',  [ $this, 'render_column' ], 10, 2 );
		add_action( 'add_meta_boxes',              [ $this, 'add_meta_box' ] );
		add_action( 'admin_footer',                [ $this, 'print_js' ] );
		add_action( 'admin_enqueue_scripts',       [ $this, 'enqueue' ] );
	}

	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, [ 'upload.php', 'post.php' ], true ) ) {
			return;
		}
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'jcdn-admin', JCDN_URL . 'admin/css/cdn-admin.css', [ 'dashicons' ], JCDN_VERSION );
	}

	// ── Media Library column ─────────────────────────────────────────

	/** @param array<string,string> $cols */
	public function add_column( array $cols ): array {
		$cols['jcdn_cdn'] = 'jsDelivr CDN';
		return $cols;
	}

	public function render_column( string $column_name, int $post_id ): void {
		if ( $column_name !== 'jcdn_cdn' ) {
			return;
		}

		$mime = get_post_mime_type( $post_id );
		if ( ! $mime || ! str_starts_with( $mime, 'image/' ) ) {
			echo '<span style="color:#ccc;">—</span>';
			return;
		}

		$cdn_url    = get_post_meta( $post_id, '_jcdn_jsdelivr_url', true );
		$commit_sha = get_post_meta( $post_id, '_jcdn_commit_sha', true );

		if ( $cdn_url ) {
			$short_sha = $commit_sha ? substr( $commit_sha, 0, 7 ) : '?';
			printf(
				'<div style="font-size:11px;">
					<span style="color:#2ea44f;font-weight:600;">
						<span class="dashicons dashicons-yes-alt" style="font-size:13px;width:13px;height:13px;vertical-align:middle;"></span>
						On CDN
					</span><br>
					<span style="color:#888;">@%s</span><br>
					<button type="button"
					        class="button button-small jcdn-copy-url-btn"
					        data-url="%s"
					        style="margin-top:4px;">
						<span class="dashicons dashicons-clipboard" style="font-size:12px;width:12px;height:12px;vertical-align:middle;margin-top:3px;"></span>
						Copy URL
					</button>
				</div>',
				esc_html( $short_sha ),
				esc_attr( $cdn_url )
			);
		} else {
			printf(
				'<button type="button"
				         class="button button-small jcdn-push-btn"
				         data-id="%d"
				         style="white-space:nowrap;">
					<span class="dashicons dashicons-upload" style="font-size:12px;width:12px;height:12px;vertical-align:middle;margin-top:3px;"></span>
					Push to CDN
				</button>
				<span class="jcdn-push-status-%d" style="display:none;font-size:11px;"></span>',
				$post_id,
				$post_id
			);
		}
	}

	// ── Attachment edit meta box ─────────────────────────────────────

	public function add_meta_box(): void {
		add_meta_box(
			'jcdn_attachment_cdn',
			'jsDelivr CDN',
			[ $this, 'render_meta_box' ],
			'attachment',
			'side',
			'default'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		$mime = get_post_mime_type( $post->ID );
		if ( ! $mime || ! str_starts_with( $mime, 'image/' ) ) {
			echo '<p style="color:#888;font-size:12px;">CDN hosting is available for images only.</p>';
			return;
		}

		$cdn_url    = get_post_meta( $post->ID, '_jcdn_jsdelivr_url', true );
		$commit_sha = get_post_meta( $post->ID, '_jcdn_commit_sha', true );
		$migrated   = get_post_meta( $post->ID, '_jcdn_migrated_at', true );
		$repo       = get_post_meta( $post->ID, '_jcdn_remote_path', true );
		?>
		<div id="jcdn-metabox-<?php echo (int) $post->ID; ?>">
		<?php if ( $cdn_url ) : ?>
			<p style="margin:0 0 8px;">
				<strong style="color:#2ea44f;">
					<span class="dashicons dashicons-yes-alt" style="vertical-align:middle;"></span>
					Hosted on jsDelivr CDN
				</strong>
			</p>

			<p style="font-size:11px;word-break:break-all;background:#f6f7f7;padding:6px 8px;border-radius:4px;margin:0 0 8px;font-family:monospace;">
				<?php echo esc_html( $cdn_url ); ?>
			</p>

			<button type="button"
			        class="button button-small jcdn-copy-url-btn"
			        data-url="<?php echo esc_attr( $cdn_url ); ?>"
			        style="width:100%;margin-bottom:8px;">
				<span class="dashicons dashicons-clipboard" style="vertical-align:middle;font-size:14px;width:14px;height:14px;margin-top:2px;"></span>
				Copy CDN URL
			</button>

			<?php if ( $commit_sha ) : ?>
				<p style="font-size:11px;color:#888;margin:0 0 4px;">
					Commit: <code><?php echo esc_html( substr( $commit_sha, 0, 12 ) ); ?></code>
				</p>
			<?php endif; ?>
			<?php if ( $migrated ) : ?>
				<p style="font-size:11px;color:#888;margin:0 0 4px;">
					Pushed: <?php echo esc_html( $migrated ); ?>
				</p>
			<?php endif; ?>
			<?php if ( $repo ) : ?>
				<p style="font-size:11px;color:#888;margin:0;">
					Path: <code><?php echo esc_html( $repo ); ?></code>
				</p>
			<?php endif; ?>

		<?php else : ?>
			<p style="font-size:12px;color:#555;margin:0 0 10px;">
				This image has not been pushed to jsDelivr CDN yet.
			</p>
			<button type="button"
			        class="button button-primary jcdn-push-btn"
			        data-id="<?php echo (int) $post->ID; ?>"
			        style="width:100%;">
				<span class="dashicons dashicons-upload" style="vertical-align:middle;font-size:14px;width:14px;height:14px;margin-top:2px;"></span>
				Push to CDN Now
			</button>
			<span class="jcdn-push-status-<?php echo (int) $post->ID; ?>"
			      style="display:block;font-size:12px;margin-top:8px;"></span>
		<?php endif; ?>
		</div>
		<?php
	}

	// ── Inline JS (Media Library + Attachment edit screens only) ─────

	public function print_js(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, [ 'upload', 'attachment' ], true ) ) {
			return;
		}
		?>
		<script>
		(function () {
			var REST_URL = <?php echo wp_json_encode( rest_url( 'jcdn/v1/migrate/' ) ); ?>;
			var NONCE    = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;

			var iconUpload   = '<span class="dashicons dashicons-upload"   style="font-size:12px;width:12px;height:12px;vertical-align:middle;"></span>';
			var iconCopy     = '<span class="dashicons dashicons-clipboard" style="font-size:12px;width:12px;height:12px;vertical-align:middle;"></span>';
			var iconOk       = '<span class="dashicons dashicons-yes-alt"   style="font-size:12px;width:12px;height:12px;vertical-align:middle;color:#2ea44f;"></span>';
			var iconErr      = '<span class="dashicons dashicons-dismiss"   style="font-size:12px;width:12px;height:12px;vertical-align:middle;color:#d63638;"></span>';
			var iconSpin     = '<span class="dashicons dashicons-update jcdn-lib-spin" style="font-size:12px;width:12px;height:12px;vertical-align:middle;"></span>';

			// Push button
			document.addEventListener('click', function (e) {
				var btn = e.target.closest('.jcdn-push-btn');
				if (!btn) return;

				var id       = btn.dataset.id;
				var statusEl = document.querySelector('.jcdn-push-status-' + id);

				btn.disabled  = true;
				btn.innerHTML = iconSpin + ' Pushing&hellip;';
				if (statusEl) { statusEl.style.display = ''; statusEl.innerHTML = 'Uploading to GitHub&hellip;'; statusEl.style.color = '#2271b1'; }

				fetch(REST_URL + id, {
					method: 'POST',
					headers: { 'X-WP-Nonce': NONCE, 'Content-Type': 'application/json' },
				})
				.then(function (r) { return r.json(); })
				.then(function (data) {
					if (data.success) {
						var url = data.data.jsdelivr_url || '';
						var sha = (data.data.commit_sha || '').slice(0, 7);

						// Swap card in list view (td cell)
						var cell = btn.closest('td');
						if (cell) {
							cell.innerHTML =
								'<div style="font-size:11px;">' +
									'<span style="color:#2ea44f;font-weight:600;">' + iconOk + ' On CDN</span><br>' +
									'<span style="color:#888;">@' + escHtml(sha) + '</span><br>' +
									'<button type="button" class="button button-small jcdn-copy-url-btn" data-url="' + escHtml(url) + '" style="margin-top:4px;">' +
										iconCopy + ' Copy URL' +
									'</button>' +
								'</div>';
							return;
						}

						// Attachment edit screen
						btn.innerHTML = iconOk + ' On CDN';
						btn.disabled  = false;
						btn.classList.remove('button-primary');
						btn.style.color = '#2ea44f';
						if (statusEl) {
							statusEl.style.color = '#2271b1';
							statusEl.innerHTML   = iconCopy + ' <a href="' + escHtml(url) + '" target="_blank" rel="noopener" style="word-break:break-all;font-size:11px;">' + escHtml(url) + '</a>';
						}
					} else {
						btn.disabled  = false;
						btn.innerHTML = iconUpload + ' Retry';
						if (statusEl) { statusEl.style.color = '#d63638'; statusEl.innerHTML = iconErr + ' ' + escHtml(data.message || 'Failed'); }
					}
				})
				.catch(function () {
					btn.disabled  = false;
					btn.innerHTML = iconUpload + ' Retry';
					if (statusEl) { statusEl.style.color = '#d63638'; statusEl.innerHTML = iconErr + ' Network error'; }
				});
			});

			// Copy URL button
			document.addEventListener('click', function (e) {
				var btn = e.target.closest('.jcdn-copy-url-btn');
				if (!btn) return;
				var url = btn.dataset.url;
				if (!url) return;

				navigator.clipboard.writeText(url).catch(function () {
					var ta = document.createElement('textarea');
					ta.value = url; ta.style.cssText = 'position:fixed;opacity:0;';
					document.body.appendChild(ta); ta.select();
					document.execCommand('copy');
					document.body.removeChild(ta);
				}).finally(function () {
					var orig     = btn.innerHTML;
					btn.innerHTML = iconOk + ' Copied!';
					btn.classList.add('copied');
					setTimeout(function () { btn.innerHTML = orig; btn.classList.remove('copied'); }, 2000);
				});
			});

			function escHtml(s) {
				return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
			}
		})();
		</script>
		<style>
		@keyframes jcdn-lib-spin { to { transform:rotate(360deg); } }
		.jcdn-lib-spin { display:inline-block; animation:jcdn-lib-spin .8s linear infinite; }
		</style>
		<?php
	}
}
