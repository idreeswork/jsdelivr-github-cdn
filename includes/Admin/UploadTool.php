<?php
declare(strict_types=1);

namespace JCDN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Standalone drag-and-drop image uploader in WP Admin.
 * Drag an image → uploads to GitHub → gives you a permanent jsDelivr URL.
 */
final class UploadTool {

	public function register(): void {
		add_action( 'admin_menu',            [ $this, 'add_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	public function add_menu(): void {
		add_management_page(
			'jsDelivr CDN Uploader',
			'jsDelivr Uploader',
			'upload_files',
			'jcdn-uploader',
			[ $this, 'render_page' ]
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( $hook !== 'tools_page_jcdn-uploader' ) {
			return;
		}

		wp_enqueue_script(
			'jcdn-uploader',
			JCDN_URL . 'admin/js/cdn-uploader.js',
			[],
			JCDN_VERSION,
			true
		);

		wp_localize_script( 'jcdn-uploader', 'JCDNData', [
			'restUrl'  => rest_url( 'jcdn/v1/upload' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'settings' => [
				'configured' => $this->is_configured(),
			],
		] );

		wp_enqueue_style(
			'jcdn-admin',
			JCDN_URL . 'admin/css/cdn-admin.css',
			[],
			JCDN_VERSION
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$configured = $this->is_configured();
		?>
		<div class="wrap">
			<h1 style="display:flex;align-items:center;gap:8px;">
				<span>🖼</span> jsDelivr CDN Image Uploader
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=jcdn-settings' ) ); ?>"
				   class="page-title-action">Settings</a>
			</h1>
			<p class="description" style="font-size:14px;margin-bottom:20px;">
				Drag images here → they upload to your GitHub repo → you get a <strong>permanent jsDelivr CDN URL</strong> ready to use anywhere.
			</p>

			<?php if ( ! $configured ) : ?>
				<div class="notice notice-warning">
					<p>⚠️ GitHub credentials are not configured. <a href="<?php echo esc_url( admin_url( 'options-general.php?page=jcdn-settings' ) ); ?>">Go to Settings →</a></p>
				</div>
			<?php endif; ?>

			<div id="jcdn-app" class="jcdn-app <?php echo $configured ? '' : 'jcdn-disabled'; ?>">

				<!-- Drop zone -->
				<div id="jcdn-dropzone" class="jcdn-dropzone">
					<div class="jcdn-dropzone-inner">
						<div class="jcdn-dropzone-icon">☁️</div>
						<div class="jcdn-dropzone-text">
							<strong>Drag & drop images here</strong><br>
							<span>or <label for="jcdn-file-input" class="jcdn-browse-link">browse files</label></span>
						</div>
						<div class="jcdn-dropzone-sub">JPG, PNG, GIF, WebP, SVG · Max 100 MB</div>
					</div>
					<input type="file" id="jcdn-file-input" accept="image/*" multiple style="display:none;">
				</div>

				<!-- Upload queue -->
				<div id="jcdn-queue" class="jcdn-queue" style="display:none;">
					<div class="jcdn-queue-header">
						<h3>Upload Queue</h3>
						<button type="button" id="jcdn-upload-all" class="button button-primary">Upload All</button>
						<button type="button" id="jcdn-clear-queue" class="button button-secondary">Clear</button>
					</div>
					<div id="jcdn-queue-items"></div>
				</div>

				<!-- Results -->
				<div id="jcdn-results" class="jcdn-results" style="display:none;">
					<div class="jcdn-results-header">
						<h3>✅ Uploaded Images</h3>
						<button type="button" id="jcdn-copy-all" class="button button-secondary">Copy All URLs</button>
						<button type="button" id="jcdn-clear-results" class="button button-link">Clear</button>
					</div>
					<div id="jcdn-results-list"></div>
				</div>

			</div><!-- /#jcdn-app -->

			<div class="jcdn-info-box">
				<h3>ℹ How it works</h3>
				<ol>
					<li>Your image is uploaded to your GitHub repository via the GitHub API</li>
					<li>GitHub returns a commit SHA — a permanent fingerprint of that upload</li>
					<li>jsDelivr CDN caches the file using that commit SHA — <strong>permanently</strong>, even if you delete the repo</li>
					<li>You get a URL like <code>https://cdn.jsdelivr.net/gh/user/repo@abc123/uploads/image.jpg</code></li>
				</ol>
				<p style="margin:0;font-size:12px;color:#666;">
					Your GitHub token is stored in your WordPress database. It is used only to upload files and is never shared.
				</p>
			</div>
		</div>
		<?php
	}

	private function is_configured(): bool {
		$settings = (array) get_option( 'jcdn_settings', [] );
		return ! empty( $settings['github_token'] )
			&& ! empty( $settings['github_owner'] )
			&& ! empty( $settings['github_repo'] );
	}
}
