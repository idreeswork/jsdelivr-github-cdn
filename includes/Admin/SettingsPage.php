<?php
declare(strict_types=1);

namespace JCDN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SettingsPage {

	private const OPTION_KEY  = 'jcdn_settings';
	private const MENU_SLUG   = 'jcdn-settings';
	private const PAGE_TITLE  = 'jsDelivr CDN Settings';

	public function register(): void {
		add_action( 'admin_menu',    [ $this, 'add_menu' ] );
		add_action( 'admin_init',    [ $this, 'register_settings' ] );
		add_filter( 'plugin_action_links_' . JCDN_BASENAME, [ $this, 'plugin_action_links' ] );
	}

	public function add_menu(): void {
		add_options_page(
			self::PAGE_TITLE,
			'jsDelivr CDN',
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);
	}

	public function register_settings(): void {
		register_setting( self::OPTION_KEY, self::OPTION_KEY, [
			'type'              => 'array',
			'sanitize_callback' => [ $this, 'sanitize_settings' ],
		] );

		// Section: GitHub credentials
		add_settings_section( 'jcdn_github', 'GitHub Repository', null, self::MENU_SLUG );

		$github_fields = [
			[ 'github_token',  'GitHub Personal Access Token', 'password', 'ghp_xxxxxxxxxxxx — needs Contents: Read & Write permission' ],
			[ 'github_owner',  'GitHub Username / Org',        'text',     'e.g. sh20raj' ],
			[ 'github_repo',   'Repository Name',              'text',     'e.g. my-image-cdn' ],
			[ 'github_branch', 'Branch',                       'text',     'default: main' ],
			[ 'github_folder', 'Upload Folder',                'text',     'default: uploads — folder inside the repo' ],
		];

		foreach ( $github_fields as [ $id, $label, $type, $desc ] ) {
			add_settings_field(
				"jcdn_{$id}",
				$label,
				[ $this, 'render_input' ],
				self::MENU_SLUG,
				'jcdn_github',
				compact( 'id', 'type', 'desc' )
			);
		}

		// Section: URL preferences
		add_settings_section( 'jcdn_url', 'URL & Behaviour', null, self::MENU_SLUG );

		add_settings_field(
			'jcdn_use_commit_url',
			'URL Type',
			[ $this, 'render_url_type' ],
			self::MENU_SLUG,
			'jcdn_url'
		);

		add_settings_field(
			'jcdn_intercept_uploads',
			'Auto-Upload on Media Add',
			[ $this, 'render_intercept' ],
			self::MENU_SLUG,
			'jcdn_url'
		);

		add_settings_field(
			'jcdn_cdn_post_types',
			'Serve CDN URLs on Post Types',
			[ $this, 'render_post_types' ],
			self::MENU_SLUG,
			'jcdn_url'
		);
	}

	/** @param array<string,string> $args */
	public function render_input( array $args ): void {
		$settings = (array) get_option( self::OPTION_KEY, [] );
		$id       = $args['id'];
		$type     = $args['type'];
		$desc     = $args['desc'];
		$value    = esc_attr( $settings[ $id ] ?? '' );
		$name     = esc_attr( self::OPTION_KEY . '[' . $id . ']' );

		if ( $type === 'password' ) {
			printf(
				'<input type="password" id="jcdn_%s" name="%s" value="%s" class="regular-text" autocomplete="new-password">',
				esc_attr( $id ),
				$name,
				$value
			);
		} else {
			printf(
				'<input type="text" id="jcdn_%s" name="%s" value="%s" class="regular-text">',
				esc_attr( $id ),
				$name,
				$value
			);
		}

		printf( '<p class="description">%s</p>', esc_html( $desc ) );
	}

	public function render_url_type(): void {
		$settings   = (array) get_option( self::OPTION_KEY, [] );
		$use_commit = ( $settings['use_commit_url'] ?? '1' ) === '1';
		$name       = esc_attr( self::OPTION_KEY . '[use_commit_url]' );
		?>
		<fieldset>
			<label>
				<input type="radio" name="<?php echo $name; ?>" value="1" <?php checked( $use_commit ); ?>>
				<strong>Commit-based</strong> — <code>@sha</code> — Permanent forever. Cached in jsDelivr S3. <span style="color:#2ea44f">✓ Recommended</span>
			</label><br>
			<label>
				<input type="radio" name="<?php echo $name; ?>" value="0" <?php checked( ! $use_commit ); ?>>
				<strong>Branch-based</strong> — <code>@main</code> — 7-day CDN cache. Easier to update manually.
			</label>
		</fieldset>
		<p class="description">Commit-based URLs are stored permanently by jsDelivr even if the repo is deleted.</p>
		<?php
	}

	public function render_intercept(): void {
		$settings  = (array) get_option( self::OPTION_KEY, [] );
		$checked   = ( $settings['intercept_uploads'] ?? '0' ) === '1';
		$name      = esc_attr( self::OPTION_KEY . '[intercept_uploads]' );
		?>
		<label>
			<input type="checkbox" name="<?php echo $name; ?>" value="1" <?php checked( $checked ); ?>>
			Automatically push to GitHub every time an image is uploaded to WP Media Library
		</label>
		<p class="description">The original file still saves to WP Media. This just also uploads a copy to GitHub and stores the CDN URL on the attachment.</p>
		<?php
	}

	public function render_post_types(): void {
		$settings       = (array) get_option( self::OPTION_KEY, [] );
		$active_types   = (array) ( $settings['cdn_post_types'] ?? [] );
		$post_types     = get_post_types( [ 'public' => true ], 'objects' );
		$name           = esc_attr( self::OPTION_KEY . '[cdn_post_types][]' );
		?>
		<fieldset>
			<label>
				<input type="checkbox" name="<?php echo $name; ?>" value="*"
				       <?php checked( in_array( '*', $active_types, true ) ); ?>>
				<strong>All post types</strong> — everywhere on the site
			</label><br><br>
			<?php foreach ( $post_types as $pt ) : ?>
				<label>
					<input type="checkbox" name="<?php echo $name; ?>"
					       value="<?php echo esc_attr( $pt->name ); ?>"
					       <?php checked( in_array( $pt->name, $active_types, true ) ); ?>>
					<?php echo esc_html( $pt->label ); ?> (<code><?php echo esc_html( $pt->name ); ?></code>)
				</label><br>
			<?php endforeach; ?>
		</fieldset>
		<p class="description">Only attachments that have been migrated/uploaded to GitHub will be served via CDN. Others are unaffected.</p>
		<?php
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( self::PAGE_TITLE ); ?></h1>

			<?php if ( isset( $_GET['settings-updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>Settings saved. <a href="<?php echo esc_url( admin_url( 'tools.php?page=jcdn-uploader' ) ); ?>">Go to Upload Tool →</a></p>
				</div>
			<?php endif; ?>

			<div style="display:flex;gap:24px;margin-top:16px;">
				<div style="flex:1;">
					<form method="post" action="options.php">
						<?php
						settings_fields( self::OPTION_KEY );
						do_settings_sections( self::MENU_SLUG );
						submit_button( 'Save Settings' );
						?>
					</form>
				</div>

				<div style="width:280px;flex-shrink:0;">
					<div class="postbox" style="padding:12px 16px;">
						<h3 style="margin-top:4px;">🔗 Test Connection</h3>
						<p style="font-size:13px;color:#555;">Verify your GitHub token and repo access before uploading.</p>
						<button type="button" id="jcdn-test-btn" class="button button-secondary">Test Connection</button>
						<div id="jcdn-test-result" style="margin-top:8px;font-size:13px;"></div>
					</div>

					<div class="postbox" style="padding:12px 16px;margin-top:12px;">
						<h3 style="margin-top:4px;">📋 Quick Links</h3>
						<ul style="font-size:13px;line-height:1.8;">
							<li><a href="<?php echo esc_url( admin_url( 'tools.php?page=jcdn-uploader' ) ); ?>">🖼 Drag & Drop Uploader</a></li>
							<li><a href="<?php echo esc_url( admin_url( 'tools.php?page=jcdn-migrate' ) ); ?>">📦 Bulk Migrate Attachments</a></li>
							<li><a href="https://github.com/settings/tokens" target="_blank" rel="noopener">🔑 Create GitHub Token ↗</a></li>
							<li><a href="https://www.jsdelivr.com/github" target="_blank" rel="noopener">🌐 jsDelivr Docs ↗</a></li>
						</ul>
					</div>

					<div class="postbox" style="padding:12px 16px;margin-top:12px;background:#f0fff4;border-color:#2ea44f;">
						<h3 style="margin-top:4px;color:#2ea44f;">✅ Why commit URLs?</h3>
						<p style="font-size:12px;color:#333;line-height:1.6;">
							jsDelivr permanently caches commit-based files in Amazon S3. Even if you delete the repo, the CDN URL keeps working — forever. Branch-based URLs expire from CDN after 7 days of no traffic.
						</p>
					</div>
				</div>
			</div>
		</div>

		<script>
		document.getElementById('jcdn-test-btn').addEventListener('click', function() {
			var btn = this;
			var result = document.getElementById('jcdn-test-result');
			btn.disabled = true;
			btn.textContent = 'Testing…';
			result.innerHTML = '';

			fetch('<?php echo esc_url( rest_url( 'jcdn/v1/test-connection' ) ); ?>', {
				headers: {
					'X-WP-Nonce': '<?php echo esc_js( wp_create_nonce( 'wp_rest' ) ); ?>'
				}
			})
			.then(r => r.json())
			.then(data => {
				if (data.success) {
					result.innerHTML = '<span style="color:#2ea44f">✅ Connected: <strong>' + data.data.repo + '</strong> (' + data.data.visibility + ')</span>';
				} else {
					result.innerHTML = '<span style="color:#d63638">❌ ' + (data.message || 'Failed') + '</span>';
				}
			})
			.catch(() => {
				result.innerHTML = '<span style="color:#d63638">❌ Request failed</span>';
			})
			.finally(() => {
				btn.disabled = false;
				btn.textContent = 'Test Connection';
			});
		});
		</script>
		<?php
	}

	/** @param array<string,mixed> $raw */
	public function sanitize_settings( array $raw ): array {
		return [
			'github_token'      => sanitize_text_field( $raw['github_token']  ?? '' ),
			'github_owner'      => sanitize_text_field( $raw['github_owner']  ?? '' ),
			'github_repo'       => sanitize_text_field( $raw['github_repo']   ?? '' ),
			'github_branch'     => sanitize_text_field( $raw['github_branch'] ?? 'main' ) ?: 'main',
			'github_folder'     => sanitize_text_field( $raw['github_folder'] ?? 'uploads' ) ?: 'uploads',
			'use_commit_url'    => isset( $raw['use_commit_url'] ) && $raw['use_commit_url'] === '1' ? '1' : '0',
			'intercept_uploads' => isset( $raw['intercept_uploads'] ) && $raw['intercept_uploads'] === '1' ? '1' : '0',
			'cdn_post_types'    => array_map( 'sanitize_key', (array) ( $raw['cdn_post_types'] ?? [] ) ),
		];
	}

	/** @param string[] $links */
	public function plugin_action_links( array $links ): array {
		array_unshift(
			$links,
			'<a href="' . admin_url( 'options-general.php?page=' . self::MENU_SLUG ) . '">Settings</a>',
			'<a href="' . admin_url( 'tools.php?page=jcdn-uploader' ) . '">Uploader</a>'
		);
		return $links;
	}
}
