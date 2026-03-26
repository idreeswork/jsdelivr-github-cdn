<?php
declare(strict_types=1);

namespace JCDN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single unified dashboard page.
 * Replaces the three scattered pages (Settings, UploadTool, BulkMigrate).
 *
 * Tabs:
 *  1. Upload       — drag & drop, get CDN URL instantly
 *  2. Media Library — browse attachments, push/copy per image
 *  3. Bulk Migrate  — migrate all pending images with live log
 *  4. Settings      — GitHub credentials + behaviour config
 */
final class Dashboard {

	private const MENU_SLUG = 'jcdn-dashboard';

	public function register(): void {
		add_action( 'admin_menu',            [ $this, 'add_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'plugin_action_links_' . JCDN_BASENAME, [ $this, 'plugin_action_links' ] );
		add_action( 'admin_init',            [ $this, 'handle_settings_save' ] );
	}

	public function add_menu(): void {
		add_menu_page(
			'jsDelivr CDN',
			'jsDelivr CDN',
			'upload_files',
			self::MENU_SLUG,
			[ $this, 'render' ],
			'dashicons-cloud-upload',
			75
		);
	}

	public function enqueue( string $hook ): void {
		if ( strpos( $hook, self::MENU_SLUG ) === false ) {
			return;
		}
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style(  'jcdn-dash', JCDN_URL . 'admin/css/dashboard.css', [ 'dashicons' ], JCDN_VERSION );
		wp_enqueue_script( 'jcdn-dash', JCDN_URL . 'admin/js/dashboard.js',  [], JCDN_VERSION, true );
		wp_localize_script( 'jcdn-dash', 'JCDN', [
			'uploadUrl'      => rest_url( 'jcdn/v1/upload' ),
			'migrateUrl'     => rest_url( 'jcdn/v1/migrate/' ),
			'deleteLocalUrl' => rest_url( 'jcdn/v1/delete-local/' ),
			'revertUrl'      => rest_url( 'jcdn/v1/revert/' ),
			'pendingUrl'     => rest_url( 'jcdn/v1/pending' ),
			'testUrl'        => rest_url( 'jcdn/v1/test-connection' ),
			'statusUrl'      => rest_url( 'jcdn/v1/status' ),
			'postsUrl'       => rest_url( 'jcdn/v1/posts' ),
			'setFeaturedUrl'  => rest_url( 'jcdn/v1/set-featured/' ),
			'postMetaUrl'     => rest_url( 'jcdn/v1/post-meta/' ),
			'migrateUrlsUrl'  => rest_url( 'jcdn/v1/migrate-urls' ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'configured'     => $this->is_configured() ? 'yes' : 'no',
			'stats'          => $this->get_stats(),
		] );
	}

	public function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$tab        = sanitize_key( $_GET['tab'] ?? 'upload' );
		$configured = $this->is_configured();
		$stats      = $this->get_stats();
		$settings   = $this->get_settings();
		?>
		<div class="jcdn-wrap">

			<!-- Header -->
			<div class="jcdn-header">
				<div class="jcdn-header-left">
					<span class="jcdn-logo"><span class="dashicons dashicons-cloud"></span></span>
					<div>
						<h1>jsDelivr CDN</h1>
						<p>GitHub-hosted images · Permanent CDN URLs · Free forever</p>
					</div>
				</div>
				<div class="jcdn-header-stats">
					<div class="jcdn-hstat">
						<strong><?php echo esc_html( number_format( $stats['total'] ) ); ?></strong>
						<span>Total Images</span>
					</div>
					<div class="jcdn-hstat jcdn-hstat-green">
						<strong><?php echo esc_html( number_format( $stats['migrated'] ) ); ?></strong>
						<span>On CDN</span>
					</div>
					<div class="jcdn-hstat jcdn-hstat-orange">
						<strong><?php echo esc_html( number_format( $stats['pending'] ) ); ?></strong>
						<span>Pending</span>
					</div>
					<div class="jcdn-hstat">
						<strong><?php echo esc_html( $stats['total'] > 0 ? round( $stats['migrated'] / $stats['total'] * 100 ) . '%' : '0%' ); ?></strong>
						<span>Coverage</span>
					</div>
				</div>
			</div>

			<?php if ( ! $configured ) : ?>
			<div class="jcdn-notice jcdn-notice-warn">
				<span class="dashicons dashicons-warning"></span> GitHub is not configured yet. Go to the <strong>Settings</strong> tab and enter your token + repo details.
			</div>
			<?php endif; ?>
			<!-- Token expiry / rate limit banner — populated by JS on page load -->
			<div id="jcdn-status-banner" style="display:none"></div>

			<!-- Tabs -->
			<div class="jcdn-tabs">
				<?php
				$tabs = [
					'upload'  => '<span class="dashicons dashicons-cloud-upload"></span> Upload',
					'library' => '<span class="dashicons dashicons-admin-media"></span> Media Library',
					'migrate' => '<span class="dashicons dashicons-database-import"></span> Bulk Migrate',
					'settings'=> '<span class="dashicons dashicons-admin-settings"></span> Settings',
				];
				foreach ( $tabs as $slug => $label ) :
					$active = $tab === $slug ? 'jcdn-tab-active' : '';
					printf(
						'<a class="jcdn-tab %s" href="%s">%s</a>',
						esc_attr( $active ),
						esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $slug ) ),
						wp_kses( $label, [ 'span' => [ 'class' => [] ] ] )
					);
				endforeach;
				?>
			</div>

			<!-- Tab Panels — all rendered, JS shows/hides active panel (no page reload on tab switch) -->
			<div class="jcdn-content">
				<div class="jcdn-panel" data-tab="upload"<?php echo $tab !== 'upload'   ? ' style="display:none"' : ''; ?>>
					<?php $this->render_upload( $configured ); ?>
				</div>
				<div class="jcdn-panel" data-tab="library"<?php echo $tab !== 'library'  ? ' style="display:none"' : ''; ?>>
					<?php $this->render_library(); ?>
				</div>
				<div class="jcdn-panel" data-tab="migrate"<?php echo $tab !== 'migrate'  ? ' style="display:none"' : ''; ?>>
					<?php $this->render_migrate( $stats ); ?>
				</div>
				<div class="jcdn-panel" data-tab="settings"<?php echo $tab !== 'settings' ? ' style="display:none"' : ''; ?>>
					<?php $this->render_settings( $settings ); ?>
				</div>
			</div>

		</div><!-- /.jcdn-wrap -->

		<!-- Apply-to-Post Modal — always in DOM, shown on any tab -->
		<?php $this->render_apply_modal(); ?>
		<?php
	}

	// ── Tab: Upload ──────────────────────────────────────────────────

	private function render_upload( bool $configured ): void {
		?>
		<div class="jcdn-upload-page">

			<!-- Drop zone -->
			<div id="jcdn-dropzone" class="jcdn-dropzone <?php echo $configured ? '' : 'jcdn-dropzone-disabled'; ?>">
				<div class="jcdn-dz-icon"><span class="dashicons dashicons-cloud-upload"></span></div>
				<div class="jcdn-dz-title">Drag & drop images here</div>
				<div class="jcdn-dz-sub">or <label for="jcdn-file-input" class="jcdn-browse">browse files</label></div>
				<div class="jcdn-dz-meta">JPG, PNG, GIF, WebP, SVG · Max 100 MB</div>
				<input type="file" id="jcdn-file-input" accept="image/*" multiple style="display:none">
			</div>

			<!-- Queue -->
			<div id="jcdn-queue" style="display:none">
				<div class="jcdn-section-header">
					<h3>Queue</h3>
					<div>
						<button id="jcdn-upload-all" class="jcdn-btn jcdn-btn-primary"><span class="dashicons dashicons-upload"></span> Upload All</button>
						<button id="jcdn-clear-queue" class="jcdn-btn jcdn-btn-ghost">Clear</button>
					</div>
				</div>
				<div id="jcdn-queue-list"></div>
			</div>

			<!-- Results -->
			<div id="jcdn-results" style="display:none">
				<div class="jcdn-section-header">
					<h3><span class="dashicons dashicons-yes-alt"></span> Ready to use</h3>
					<div>
						<button id="jcdn-copy-all" class="jcdn-btn jcdn-btn-ghost"><span class="dashicons dashicons-clipboard"></span> Copy All URLs</button>
						<button id="jcdn-clear-results" class="jcdn-btn jcdn-btn-ghost">Clear</button>
					</div>
				</div>
				<div id="jcdn-results-list"></div>
			</div>

			<!-- History (populated from localStorage by JS) -->
			<div class="jcdn-history-section">
				<div class="jcdn-section-header">
					<h3><span class="dashicons dashicons-backup"></span> Upload History</h3>
					<div>
						<button id="jcdn-history-copy-all" class="jcdn-btn jcdn-btn-ghost" style="display:none"><span class="dashicons dashicons-clipboard"></span> Copy All URLs</button>
						<button id="jcdn-history-clear" class="jcdn-btn jcdn-btn-ghost"><span class="dashicons dashicons-trash"></span> Clear History</button>
					</div>
				</div>
				<p id="jcdn-history-empty" class="jcdn-history-empty">No uploads yet. Images you push via this tab will appear here and survive page reloads.</p>
				<div id="jcdn-history-list"></div>
			</div>

			<!-- How it works -->
			<div class="jcdn-howto">
				<h3>How it works</h3>
				<div class="jcdn-steps">
					<div class="jcdn-step"><span>1</span><p>Drop image here</p></div>
					<div class="jcdn-step-arrow">→</div>
					<div class="jcdn-step"><span>2</span><p>Auto-converted to WebP</p></div>
					<div class="jcdn-step-arrow">→</div>
					<div class="jcdn-step"><span>3</span><p>Pushed to GitHub repo</p></div>
					<div class="jcdn-step-arrow">→</div>
					<div class="jcdn-step"><span>4</span><p>Copy permanent URL → paste into FIFU</p></div>
				</div>
			</div>

		</div>
		<?php
	}

	// ── Tab: Media Library ───────────────────────────────────────────

	private function render_library(): void {
		global $wpdb;

		$filter_cdn  = sanitize_key( $_GET['filter_cdn'] ?? 'all' );
		$paged       = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page    = 30;

		/*
		 * Exclude WP-generated intermediate size files (e.g. image-300x200.jpg).
		 * These are physical files but share the same attachment post as the original,
		 * so they show up as broken/blank cards. We filter by _wp_attached_file not
		 * matching the -WxH pattern.
		 *
		 * Also join on _jcdn_jsdelivr_url for CDN status.
		 */
		$join = "LEFT JOIN {$wpdb->postmeta} pm  ON pm.post_id  = p.ID AND pm.meta_key  = '_jcdn_jsdelivr_url'
		         LEFT JOIN {$wpdb->postmeta} pmf ON pmf.post_id = p.ID AND pmf.meta_key = '_wp_attached_file'";

		$where = "WHERE p.post_type = 'attachment'
		          AND   p.post_mime_type LIKE 'image/%'
		          AND   p.post_status = 'inherit'";

		// Exclude intermediate WP resized variants like image-150x150.jpg
		$where .= " AND (pmf.meta_value IS NULL OR pmf.meta_value NOT REGEXP '-[0-9]+x[0-9]+\\\\.')";

		if ( $filter_cdn === 'done' ) {
			$where .= ' AND pm.meta_value IS NOT NULL';
		} elseif ( $filter_cdn === 'pending' ) {
			$where .= ' AND pm.meta_value IS NULL';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total_rows  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p {$join} {$where}" );
		$offset      = ( $paged - 1 ) * $per_page;
		$total_pages = (int) ceil( $total_rows / $per_page );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT DISTINCT p.ID, p.post_title, p.post_mime_type,
			        pm.meta_value AS cdn_url, pmf.meta_value AS file_path
			 FROM {$wpdb->posts} p {$join} {$where}
			 ORDER BY p.ID DESC
			 LIMIT %d OFFSET %d",
			$per_page,
			$offset
		) );

		// Collect IDs of pending items on this page for "Push All" button
		$pending_ids = array_filter(
			array_map( static fn( $r ) => $r->cdn_url ? null : (int) $r->ID, $rows )
		);

		$base_url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=library' );
		?>
		<div class="jcdn-library-page">

			<!-- Filters + bulk actions -->
			<div class="jcdn-filters">
				<div class="jcdn-filter-group">
					<label>Status</label>
					<?php foreach ( [ 'all' => 'All', 'done' => 'On CDN', 'pending' => 'Pending' ] as $val => $label ) : ?>
						<a href="<?php echo esc_url( add_query_arg( [ 'filter_cdn' => $val, 'paged' => 1 ], $base_url ) ); ?>"
						   class="jcdn-filter-btn <?php echo $filter_cdn === $val ? 'active' : ''; ?>">
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</div>
				<div style="display:flex;align-items:center;gap:10px;">
					<?php if ( ! empty( $pending_ids ) ) : ?>
						<button id="jcdn-push-page"
						        class="jcdn-btn jcdn-btn-primary jcdn-btn-sm"
						        data-ids="<?php echo esc_attr( implode( ',', $pending_ids ) ); ?>">
							<span class="dashicons dashicons-upload"></span> Push All on This Page (<?php echo count( $pending_ids ); ?>)
						</button>
					<?php endif; ?>
					<span class="jcdn-filter-right"><?php echo esc_html( number_format( $total_rows ) ); ?> images</span>
				</div>
			</div>

			<!-- Grid -->
			<div id="jcdn-media-grid" class="jcdn-media-grid">
				<?php foreach ( $rows as $att ) :
					$id      = (int) $att->ID;
					$cdn_url = $att->cdn_url;

					/*
					 * Thumbnail fallback chain:
					 * 1. WP-generated thumbnail size
					 * 2. Full-size attachment URL
					 * 3. CDN URL if already migrated
					 * 4. Placeholder icon
					 */
					$thumb = wp_get_attachment_image_url( $id, 'thumbnail' )
						  ?: wp_get_attachment_image_url( $id, 'medium' )
						  ?: wp_get_attachment_url( $id )
						  ?: ( $cdn_url ?: '' );

					// Check if the physical file actually exists
					$local_path   = get_attached_file( $id );
					$file_missing = $local_path && ! file_exists( $local_path );
				?>
					<div class="jcdn-media-card <?php echo $cdn_url ? 'jcdn-card-done' : ( $file_missing ? 'jcdn-card-missing' : '' ); ?>"
					     id="jcdn-card-<?php echo $id; ?>">

						<div class="jcdn-card-thumb">
							<?php if ( $thumb ) : ?>
								<img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy"
								     onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
								<div class="jcdn-card-nothumb" style="display:none"><span class="dashicons dashicons-format-image"></span></div>
							<?php else : ?>
								<div class="jcdn-card-nothumb"><span class="dashicons dashicons-format-image"></span></div>
							<?php endif; ?>

							<?php if ( $cdn_url ) : ?>
								<div class="jcdn-card-badge"><span class="dashicons dashicons-yes-alt"></span> CDN</div>
							<?php elseif ( $file_missing ) : ?>
								<div class="jcdn-card-badge jcdn-badge-warn" title="File not found on server — cannot push to CDN"><span class="dashicons dashicons-warning"></span> Missing</div>
							<?php endif; ?>
						</div>

						<div class="jcdn-card-body">
							<div class="jcdn-card-name" title="<?php echo esc_attr( $att->post_title ?: 'untitled' ); ?>">
								<?php echo esc_html( wp_trim_words( $att->post_title ?: 'untitled', 4, '…' ) ); ?>
							</div>

							<?php if ( $cdn_url ) : ?>
								<div style="display:flex;gap:4px;flex-wrap:wrap;">
								<button class="jcdn-btn jcdn-btn-sm jcdn-btn-copy jcdn-copy-url-btn"
								        data-url="<?php echo esc_attr( $cdn_url ); ?>">
									<span class="dashicons dashicons-clipboard"></span> Copy
								</button>
								<button class="jcdn-btn jcdn-btn-sm jcdn-btn-revert jcdn-revert-btn"
								        data-id="<?php echo $id; ?>"
								        title="Removes CDN URL from this attachment. Image reverts to your WP server URL.">
									↩ Revert
								</button>
								</div>
							<?php elseif ( $file_missing ) : ?>
								<span style="font-size:11px;color:#b45309;">File missing on server</span>
							<?php else : ?>
								<button class="jcdn-btn jcdn-btn-sm jcdn-btn-primary jcdn-push-btn"
								        data-id="<?php echo $id; ?>">
									<span class="dashicons dashicons-upload"></span> Push to CDN
								</button>
								<div class="jcdn-push-error" id="jcdn-err-<?php echo $id; ?>"
								     style="display:none;font-size:10px;color:#d63638;margin-top:3px;line-height:1.4;word-break:break-word;"></div>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>

				<?php if ( empty( $rows ) ) : ?>
					<div style="padding:40px;text-align:center;color:#888;grid-column:1/-1;">No images found.</div>
				<?php endif; ?>
			</div>

			<!-- Pagination -->
			<?php if ( $total_pages > 1 ) : ?>
			<div class="jcdn-pagination">
				<?php for ( $p = 1; $p <= min( $total_pages, 20 ); $p++ ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'paged', $p, $base_url . '&filter_cdn=' . $filter_cdn ) ); ?>"
					   class="jcdn-page-btn <?php echo $paged === $p ? 'active' : ''; ?>">
						<?php echo (int) $p; ?>
					</a>
				<?php endfor; ?>
				<?php if ( $total_pages > 20 ) : ?>
					<span style="color:#888;padding:4px 8px;">… <?php echo (int) $total_pages; ?> pages total</span>
				<?php endif; ?>
			</div>
			<?php endif; ?>

		</div>

		<script>
		(function() {
			// ── Single push ────────────────────────────────────────────
			document.addEventListener('click', function(e) {
				const push = e.target.closest('.jcdn-push-btn');
				if (!push) return;
				pushOne(push.dataset.id, push);
			});

			// ── Push all on this page ──────────────────────────────────
			const pushPageBtn = document.getElementById('jcdn-push-page');
			if (pushPageBtn) {
				pushPageBtn.addEventListener('click', async function() {
					const ids = this.dataset.ids.split(',').filter(Boolean);
					this.disabled = true;
					this.textContent = '⏳ Pushing ' + ids.length + '…';
					for (const id of ids) {
						const card = document.getElementById('jcdn-card-' + id);
						const btn  = card ? card.querySelector('.jcdn-push-btn') : null;
						await pushOne(id, btn);
						await new Promise(r => setTimeout(r, 900)); // rate limit buffer
					}
					this.innerHTML = '<span class="dashicons dashicons-yes-alt"></span> Done';
				});
			}

			// ── Copy ───────────────────────────────────────────────────
			document.addEventListener('click', function(e) {
				const copy = e.target.closest('.jcdn-copy-url-btn');
				if (!copy) return;
				navigator.clipboard.writeText(copy.dataset.url).then(() => {
					const orig = copy.textContent;
					copy.innerHTML = '<span class="dashicons dashicons-yes"></span> Copied!';
					setTimeout(() => { copy.textContent = orig; }, 2000);
				});
			});

			// ── Core push function ─────────────────────────────────────
			function pushOne(id, btn) {
				return new Promise(resolve => {
					const errEl = document.getElementById('jcdn-err-' + id);
					if (btn) { btn.disabled = true; btn.textContent = '⏳ Pushing…'; }
					if (errEl) errEl.style.display = 'none';

					fetch(JCDN.migrateUrl + id, {
						method: 'POST',
						headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' }
					})
					.then(r => r.json())
					.then(data => {
						if (data.success) {
							const url  = data.data.jsdelivr_url || data.data.jsdelivr_url;
							const card = document.getElementById('jcdn-card-' + id);
							if (card) {
								card.classList.add('jcdn-card-done');
								card.querySelector('.jcdn-card-body').innerHTML =
									'<div class="jcdn-card-name"><span class="dashicons dashicons-yes-alt"></span> On CDN</div>' +
									'<button class="jcdn-btn jcdn-btn-sm jcdn-btn-copy jcdn-copy-url-btn" data-url="' + esc(url) + '"><span class="dashicons dashicons-clipboard"></span> Copy URL</button>';
							}
						} else {
							// Show actual error message instead of silent retry
							const msg = data.message || data.data?.message || 'Push failed';
							if (btn)   { btn.disabled = false; btn.innerHTML = '<span class="dashicons dashicons-dismiss"></span> Retry'; }
							if (errEl) { errEl.textContent = msg; errEl.style.display = 'block'; }
						}
					})
					.catch(err => {
						if (btn)   { btn.disabled = false; btn.innerHTML = '<span class="dashicons dashicons-dismiss"></span> Retry'; }
						if (errEl) { errEl.textContent = 'Network error: ' + err.message; errEl.style.display = 'block'; }
					})
					.finally(resolve);
				});
			}

			function esc(s) {
				return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
			}
		})();
		</script>
		<?php
	}

	// ── Tab: Bulk Migrate ────────────────────────────────────────────

	private function render_migrate( array $stats ): void {
		global $wpdb;

		$pct = $stats['total'] > 0 ? round( $stats['migrated'] / $stats['total'] * 100 ) : 0;

		// Count how many migrated images still have files on disk
		$with_local = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_jcdn_jsdelivr_url'
			 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%'"
		);
		// Approximate: each image has ~5 variants on disk
		$est_files = $with_local * 5;
		?>
		<div class="jcdn-migrate-page">

			<!-- Step 1: Push to CDN -->
			<div class="jcdn-migrate-step-card">
				<div class="jcdn-step-num">Step 1</div>
				<div class="jcdn-step-body">
					<h3>Push images to jsDelivr CDN</h3>
					<div class="jcdn-migrate-header">
						<div class="jcdn-migrate-stats">
							<div class="jcdn-mstat"><strong><?php echo (int) $stats['total']; ?></strong><span>Total</span></div>
							<div class="jcdn-mstat jcdn-mstat-green"><strong><?php echo (int) $stats['migrated']; ?></strong><span>On CDN</span></div>
							<div class="jcdn-mstat jcdn-mstat-orange"><strong><?php echo (int) $stats['pending']; ?></strong><span>Pending</span></div>
						</div>
						<div class="jcdn-migrate-progress">
							<div class="jcdn-prog-bar-wrap"><div class="jcdn-prog-bar" id="jcdn-prog-bar" style="width:<?php echo (int) $pct; ?>%"></div></div>
							<div class="jcdn-prog-label" id="jcdn-prog-label"><?php echo (int) $pct; ?>% migrated</div>
						</div>
					</div>
					<!-- WebP convert toggle -->
					<label class="jcdn-migrate-webp-toggle">
						<input type="checkbox" id="jcdn-migrate-webp" value="1">
						<span>
							<strong>Convert to WebP during migration</strong>
							<small>Converts JPEG/PNG to WebP before pushing — smaller files in your GitHub repo. Slower migration (extra conversion step).</small>
						</span>
					</label>

					<div class="jcdn-migrate-controls">
						<?php if ( $stats['pending'] > 0 ) : ?>
							<button id="jcdn-migrate-start" class="jcdn-btn jcdn-btn-primary jcdn-btn-lg">
								<span class="dashicons dashicons-controls-play"></span> Push <?php echo number_format( $stats['pending'] ); ?> Remaining to CDN
							</button>
							<button id="jcdn-migrate-pause" class="jcdn-btn jcdn-btn-ghost jcdn-btn-lg" style="display:none"><span class="dashicons dashicons-controls-pause"></span> Pause</button>
						<?php else : ?>
							<div class="jcdn-all-done"><span class="dashicons dashicons-yes-alt"></span> All images are on jsDelivr CDN — ready for Step 2</div>
						<?php endif; ?>
					</div>
					<div class="jcdn-migrate-info">
						⏱ ~1 image/second ·
						Pause &amp; resume any time ·
						GitHub API: <span id="jcdn-rate-remaining">—</span> requests remaining
					</div>
				</div>
			</div>

			<!-- Step 2: Free server space -->
			<div class="jcdn-migrate-step-card" style="margin-top:20px;">
				<div class="jcdn-step-num" style="background:#d97706;">Step 2</div>
				<div class="jcdn-step-body">
					<h3><span class="dashicons dashicons-trash"></span> Free Server Space</h3>
					<p style="color:#555;font-size:13px;margin:0 0 16px;">
						Delete all local copies of images that are already safely on jsDelivr CDN.<br>
						<strong>Only run this after Step 1 is complete.</strong>
						WP attachment records are kept in the database — only the physical files on your server are removed.
					</p>
					<div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
						<div class="jcdn-space-stat">
							<strong><?php echo (int) $with_local; ?></strong>
							<span>migrated images still on server</span>
						</div>
						<div class="jcdn-space-stat" style="color:#d97706;">
							<strong>≈<?php echo (int) $est_files; ?></strong>
							<span>files to delete (5 sizes per image)</span>
						</div>
						<?php if ( $with_local > 0 ) : ?>
							<button id="jcdn-free-space" class="jcdn-btn jcdn-btn-lg" style="background:#dc2626;color:#fff;"
							        data-count="<?php echo (int) $with_local; ?>">
								<span class="dashicons dashicons-trash"></span> Delete Local Files (<?php echo (int) $with_local; ?> images)
							</button>
						<?php else : ?>
							<div style="color:#2ea44f;font-weight:600;"><span class="dashicons dashicons-yes-alt"></span> Server is clean — no local files to delete</div>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<!-- Live log (shared) -->
			<div id="jcdn-log" class="jcdn-log" style="display:none;margin-top:20px;">
				<div class="jcdn-log-bar">
					<span id="jcdn-log-title">Log</span>
					<span id="jcdn-log-summary" style="color:#888;font-size:11px;"></span>
				</div>
				<div id="jcdn-log-body"></div>
			</div>

		</div>
		<?php
	}

	// ── Tab: Settings ────────────────────────────────────────────────

	private function render_settings( array $settings ): void {
		$post_types  = get_post_types( [ 'public' => true ], 'objects' );
		$active_pts  = (array) ( $settings['cdn_post_types'] ?? [] );
		$nonce_field = wp_nonce_field( 'jcdn_save_settings', '_jcdn_nonce', true, false );
		?>
		<div class="jcdn-settings-page">
		<form method="post" action="">
			<?php echo $nonce_field; // phpcs:ignore ?>
			<input type="hidden" name="jcdn_action" value="save_settings">

			<!-- GitHub Config -->
			<div class="jcdn-settings-section">
				<div class="jcdn-settings-section-title">
					<h2><span class="dashicons dashicons-admin-network"></span> GitHub Repository</h2>
					<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
						<button type="button" id="jcdn-test-conn" class="jcdn-btn jcdn-btn-ghost"><span class="dashicons dashicons-admin-network"></span> Test Connection</button>
						<span id="jcdn-test-result"></span>
						<span id="jcdn-repo-size" style="font-size:12px;color:#888;">Loading repo size…</span>
					</div>
				</div>

				<div class="jcdn-field-grid">
					<div class="jcdn-field">
						<label>Personal Access Token</label>
						<input type="password" name="jcdn_settings[github_token]"
						       value="<?php echo esc_attr( $settings['github_token'] ?? '' ); ?>"
						       autocomplete="new-password" placeholder="github_pat_…">
						<p>Fine-grained token · Repository: <strong>Only select repositories</strong> (your CDN repo) · Permission: <strong>Contents → Read & Write</strong> · Expiry: <strong>No expiration</strong></p>
					</div>
					<div class="jcdn-field">
						<label>GitHub Username</label>
						<input type="text" name="jcdn_settings[github_owner]"
						       value="<?php echo esc_attr( $settings['github_owner'] ?? '' ); ?>"
						       placeholder="idreeswork">
					</div>
					<div class="jcdn-field">
						<label>Repository Name</label>
						<input type="text" name="jcdn_settings[github_repo]"
						       value="<?php echo esc_attr( $settings['github_repo'] ?? '' ); ?>"
						       placeholder="cdn">
						<p>Must be <strong>Public</strong> for jsDelivr to serve it</p>
					</div>
					<div class="jcdn-field jcdn-field-half">
						<label>Branch</label>
						<input type="text" name="jcdn_settings[github_branch]"
						       value="<?php echo esc_attr( $settings['github_branch'] ?? 'main' ); ?>"
						       placeholder="main">
					</div>
					<div class="jcdn-field jcdn-field-half">
						<label>Upload Folder</label>
						<input type="text" name="jcdn_settings[github_folder]"
						       value="<?php echo esc_attr( $settings['github_folder'] ?? 'uploads' ); ?>"
						       placeholder="uploads">
					</div>
				</div>
			</div>

			<!-- Media Base URL (abstraction layer) -->
			<div class="jcdn-settings-section">
				<div class="jcdn-settings-section-title">
					<h2><span class="dashicons dashicons-admin-site-alt3"></span> Media Base URL <span style="font-size:12px;font-weight:400;color:#888;margin-left:6px;">optional but recommended</span></h2>
				</div>
				<div class="jcdn-field">
					<label>Your stable media domain</label>
					<input type="text" name="jcdn_settings[media_base_url]"
					       value="<?php echo esc_attr( $settings['media_base_url'] ?? '' ); ?>"
					       placeholder="https://media.yourdomain.com">
					<p>
						When set, all new uploads and migrated images will use this domain instead of raw jsDelivr URLs.
						This decouples your WordPress content from GitHub account/repo identity — if you ever rename
						the repo or change providers, you only update one config here, not thousands of post records.
						<br><br>
						Set up a <strong>Cloudflare Worker</strong> on this subdomain that proxies requests to your GitHub repo.
						A ready-to-deploy Worker script is shown below after you save this field.
					</p>
				</div>

				<?php if ( ! empty( $settings['media_base_url'] ) ) : ?>
				<div class="jcdn-settings-section" style="background:#f8f9fa;border-radius:8px;padding:16px 20px;margin-top:0;">
					<h3 style="margin:0 0 10px;font-size:13px;font-weight:600;color:#1d2327;">
						<span class="dashicons dashicons-editor-code" style="vertical-align:middle;"></span>
						Cloudflare Worker — deploy this at <code><?php echo esc_html( $settings['media_base_url'] ); ?></code>
					</h3>
					<p style="font-size:12px;color:#555;margin:0 0 10px;">
						In Cloudflare dashboard: Workers &amp; Pages → Create → Paste this script → Add route <code><?php echo esc_html( preg_replace('#^https?://#', '', $settings['media_base_url'] ?? '') ); ?>/*</code>
					</p>
					<pre class="jcdn-code-block"><?php
$owner  = esc_html( $settings['github_owner'] ?? 'YOUR_GITHUB_USERNAME' );
$repo   = esc_html( $settings['github_repo']  ?? 'YOUR_REPO_NAME' );
$branch = esc_html( $settings['github_branch'] ?? 'main' );
echo "export default {
";
echo "  async fetch(request) {
";
echo "    // Config — update ONLY this block when repo/account changes
";
echo "    const BACKEND = 'https://cdn.jsdelivr.net/gh/{$owner}/{$repo}@{$branch}';
";
echo "
";
echo "    const url    = new URL(request.url);
";
echo "    const target = BACKEND + url.pathname;
";
echo "
";
echo "    const response = await fetch(target, {
";
echo "      cf: { cacheEverything: true, cacheTtl: 604800 }
"; // 7 days
echo "    });
";
echo "
";
echo "    // Pass through the response with permissive CORS
";
echo "    const headers = new Headers(response.headers);
";
echo "    headers.set('Access-Control-Allow-Origin', '*');
";
echo "    headers.set('Cache-Control', 'public, max-age=604800, immutable');
";
echo "
";
echo "    return new Response(response.body, {
";
echo "      status:  response.status,
";
echo "      headers: headers,
";
echo "    });
";
echo "  }
";
echo "}";
					?></pre>
					<p style="font-size:12px;color:#555;margin:10px 0 0;">
						<strong>To change backend later:</strong> update only the <code>BACKEND</code> const in the Worker. Zero WordPress content changes needed.
					</p>
				</div>

				<!-- URL migration tool — appears when base URL is set and old URLs exist -->
				<div id="jcdn-url-migration" class="jcdn-settings-section" style="background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:16px 20px;margin-top:0;">
					<h3 style="margin:0 0 8px;font-size:13px;font-weight:600;color:#92400e;">
						<span class="dashicons dashicons-migrate" style="vertical-align:middle;color:#d97706;"></span>
						Migrate existing URLs to <code><?php echo esc_html( $settings['media_base_url'] ); ?></code>
					</h3>
					<p style="font-size:12px;color:#555;margin:0 0 12px;">
						Rewrites stored jsDelivr URLs in WordPress meta to use your media domain.
						Processes 100 at a time — safe to run multiple times until done.
						<strong>Existing jsDelivr URLs keep working during migration</strong> — this is non-destructive.
					</p>
					<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
						<button type="button" id="jcdn-run-migration" class="jcdn-btn jcdn-btn-primary">
							<span class="dashicons dashicons-migrate"></span>
							<span id="jcdn-mig-label">Migrate 100 URLs</span>
						</button>
						<span id="jcdn-mig-result" style="font-size:12px;color:#555;"></span>
					</div>
					<div id="jcdn-mig-log" style="display:none;margin-top:10px;font-size:11px;font-family:monospace;background:#fff;border:1px solid #e5e7eb;border-radius:4px;padding:8px;max-height:120px;overflow-y:auto;color:#374151;"></div>
				</div>
				<?php endif; ?>
			</div>

			<!-- URL Type -->
			<div class="jcdn-settings-section">
				<h2><span class="dashicons dashicons-admin-links"></span> URL Type</h2>
				<div class="jcdn-radio-group">
					<label class="jcdn-radio-card <?php echo ( $settings['use_commit_url'] ?? '1' ) === '1' ? 'active' : ''; ?>">
						<input type="radio" name="jcdn_settings[use_commit_url]" value="1"
						       <?php checked( ( $settings['use_commit_url'] ?? '1' ), '1' ); ?>>
						<div>
							<strong>Commit-based <code>@sha</code></strong>
							<span class="jcdn-badge-green">Recommended</span>
						</div>
						<p>Permanent forever. Cached in jsDelivr S3. Works even if you delete the repo.</p>
					</label>
					<label class="jcdn-radio-card <?php echo ( $settings['use_commit_url'] ?? '1' ) === '0' ? 'active' : ''; ?>">
						<input type="radio" name="jcdn_settings[use_commit_url]" value="0"
						       <?php checked( ( $settings['use_commit_url'] ?? '1' ), '0' ); ?>>
						<div>
							<strong>Branch-based <code>@main</code></strong>
						</div>
						<p>7-day CDN cache. Easier to update an image by re-uploading same filename.</p>
					</label>
				</div>
			</div>

			<!-- WebP conversion -->
			<div class="jcdn-settings-section">
				<h2><span class="dashicons dashicons-format-image"></span> WebP Conversion</h2>
				<label class="jcdn-toggle-row">
					<div class="jcdn-toggle-info">
						<strong>Convert images to WebP before pushing to GitHub</strong>
						<p>
							JPEG, PNG and GIF uploads are automatically converted to <code>.webp</code> before being sent to GitHub.
							WebP is typically 25–50% smaller than JPEG/PNG for the same quality — saves space in your repo and loads faster on your site.
							SVG and already-WebP images are passed through unchanged.
							Requires GD or Imagick (both are available on almost every host including yours).
						</p>
					</div>
					<label class="jcdn-toggle">
						<input type="checkbox" name="jcdn_settings[convert_to_webp]" value="1"
							<?php checked( ( $settings['convert_to_webp'] ?? '1' ), '1' ); ?>>
						<span></span>
					</label>
				</label>
			</div>


			<!-- Post type CDN serving -->
			<div class="jcdn-settings-section">
				<h2><span class="dashicons dashicons-admin-site"></span> Serve CDN URLs On</h2>
				<p style="margin:0 0 16px;color:#555;font-size:13px;">
					Choose which post types should display images from jsDelivr CDN instead of your server.
					Only images that have been pushed to GitHub will be affected — everything else falls back to normal WP URLs.
				</p>
				<div class="jcdn-pt-grid">
					<label class="jcdn-pt-card <?php echo in_array( '*', $active_pts, true ) ? 'active' : ''; ?>">
						<input type="checkbox" name="jcdn_settings[cdn_post_types][]" value="*"
						       <?php checked( in_array( '*', $active_pts, true ) ); ?>>
						<strong>All post types</strong>
						<span>Everywhere on the site</span>
					</label>
					<?php foreach ( $post_types as $pt ) : ?>
						<label class="jcdn-pt-card <?php echo in_array( $pt->name, $active_pts, true ) ? 'active' : ''; ?>">
							<input type="checkbox" name="jcdn_settings[cdn_post_types][]"
							       value="<?php echo esc_attr( $pt->name ); ?>"
							       <?php checked( in_array( $pt->name, $active_pts, true ) ); ?>>
							<strong><?php echo esc_html( $pt->label ); ?></strong>
							<span><code><?php echo esc_html( $pt->name ); ?></code></span>
						</label>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="jcdn-settings-footer">
				<button type="submit" class="jcdn-btn jcdn-btn-primary jcdn-btn-lg"><span class="dashicons dashicons-saved"></span> Save Settings</button>
			</div>
		</form>
		</div>
		<script>
		document.getElementById('jcdn-test-conn').addEventListener('click', function() {
			const btn = this, res = document.getElementById('jcdn-test-result');
			btn.disabled = true; btn.textContent = 'Testing…'; res.textContent = '';
			fetch(JCDN.testUrl, { headers:{'X-WP-Nonce':JCDN.nonce} })
			.then(r=>r.json()).then(d=>{
				res.innerHTML = d.success
					? '<span style="color:#2ea44f"><span class="dashicons dashicons-yes-alt"></span> Connected: <strong>'+d.data.repo+'</strong></span>'
					: '<span style="color:#d63638"><span class="dashicons dashicons-dismiss"></span> '+(d.message||'Failed')+'</span>';
			}).catch(()=>{ res.innerHTML='<span style="color:#d63638"><span class="dashicons dashicons-dismiss"></span> Request failed</span>'; })
			.finally(()=>{ btn.disabled=false; btn.textContent='Test Connection'; });
		});
		// Highlight radio cards on change
		document.querySelectorAll('.jcdn-radio-card input').forEach(function(inp) {
			inp.addEventListener('change', function() {
				document.querySelectorAll('.jcdn-radio-card').forEach(c=>c.classList.remove('active'));
				if(this.checked) this.closest('.jcdn-radio-card').classList.add('active');
			});
		});
		// Highlight pt cards on change
		document.querySelectorAll('.jcdn-pt-card input').forEach(function(inp) {
			inp.addEventListener('change', function() {
				this.closest('.jcdn-pt-card').classList.toggle('active', this.checked);
			});
		});

		// URL Migration tool
		var migBtn = document.getElementById('jcdn-run-migration');
		if (migBtn) {
			migBtn.addEventListener('click', async function () {
				var lbl = document.getElementById('jcdn-mig-label');
				var res = document.getElementById('jcdn-mig-result');
				var log = document.getElementById('jcdn-mig-log');
				if (log) log.style.display = '';
				migBtn.disabled = true;
				var totalUpdated = 0;

				function logLine(msg) {
					if (!log) return;
					log.textContent += '[' + new Date().toTimeString().slice(0,8) + '] ' + msg + '\n';
					log.scrollTop = log.scrollHeight;
				}

				logLine('Starting URL migration…');

				while (true) {
					try {
						if (lbl) lbl.textContent = 'Migrating…';
						var r = await fetch(JCDN.migrateUrlsUrl, {
							method: 'POST',
							headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' },
							body: JSON.stringify({ per_page: 100 }),
						});
						var d = await r.json();
						if (!r.ok || d.code) {
							logLine('Error: ' + (d.message || 'Request failed'));
							break;
						}
						totalUpdated += d.updated || 0;
						logLine('Updated ' + d.updated + ' URLs — ' + d.remaining + ' remaining');
						if (res) res.textContent = totalUpdated + ' rewritten so far';
						if (d.done || d.remaining === 0) {
							logLine('Done. ' + totalUpdated + ' URLs migrated to media base URL.');
							if (res) res.textContent = '\u2714 Complete — ' + totalUpdated + ' URLs migrated';
							break;
						}
						await new Promise(function (r) { setTimeout(r, 300); });
					} catch (err) {
						logLine('Network error: ' + err.message);
						break;
					}
				}
				migBtn.disabled = false;
				if (lbl) lbl.textContent = 'Run Again';
			});
		}
		</script>
		<?php
	}

	// ── Settings save handler ────────────────────────────────────────

	public function handle_settings_save(): void {
		if (
			! isset( $_POST['jcdn_action'] ) ||
			$_POST['jcdn_action'] !== 'save_settings' ||
			! current_user_can( 'manage_options' )
		) {
			return;
		}

		check_admin_referer( 'jcdn_save_settings', '_jcdn_nonce' );

		$raw = (array) ( $_POST['jcdn_settings'] ?? [] );

		update_option( 'jcdn_settings', [
			'github_token'      => sanitize_text_field( $raw['github_token']  ?? '' ),
			'github_owner'      => sanitize_text_field( $raw['github_owner']  ?? '' ),
			'github_repo'       => sanitize_text_field( $raw['github_repo']   ?? '' ),
			'github_branch'     => sanitize_text_field( $raw['github_branch'] ?? 'main' ) ?: 'main',
			'github_folder'     => sanitize_text_field( $raw['github_folder'] ?? 'uploads' ) ?: 'uploads',
			'use_commit_url'    => isset( $raw['use_commit_url'] ) && $raw['use_commit_url'] === '1' ? '1' : '0',
			'convert_to_webp'   => isset( $raw['convert_to_webp'] ) && $raw['convert_to_webp'] === '1' ? '1' : '0',
			'cdn_post_types'    => array_map( 'sanitize_key', (array) ( $raw['cdn_post_types'] ?? [] ) ),
			'media_base_url'    => esc_url_raw( rtrim( $raw['media_base_url'] ?? '', '/' ) ),
		] );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=settings&saved=1' ) );
		exit;
	}

	// ── Helpers ──────────────────────────────────────────────────────

	/** @return array{total:int,migrated:int,pending:int} */
	private function get_stats(): array {
		global $wpdb;

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_type='attachment' AND post_mime_type LIKE 'image/%'"
		);

		$migrated = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_jcdn_jsdelivr_url'
			 WHERE p.post_type='attachment' AND p.post_mime_type LIKE 'image/%'"
		);

		return [ 'total' => $total, 'migrated' => $migrated, 'pending' => $total - $migrated ];
	}

	private function is_configured(): bool {
		$s = (array) get_option( 'jcdn_settings', [] );
		return ! empty( $s['github_token'] ) && ! empty( $s['github_owner'] ) && ! empty( $s['github_repo'] );
	}

	/** @return array<string,mixed> */
	private function get_settings(): array {
		return (array) get_option( 'jcdn_settings', [] );
	}

	/** @param string[] $links */
	public function plugin_action_links( array $links ): array {
		array_unshift( $links,
			'<a href="' . admin_url( 'admin.php?page=' . self::MENU_SLUG ) . '">Open CDN Dashboard</a>'
		);
		return $links;
	}
	// ── Modal: Apply Image to Post ───────────────────────────────────

	private function render_apply_modal(): void {
		?>
		<div id="jcdn-modal-overlay" class="jcdn-modal-overlay" style="display:none"
		     role="dialog" aria-modal="true" aria-label="Set featured image">
			<div class="jcdn-modal" role="document">

				<button class="jcdn-modal-close" id="jcdn-modal-close" aria-label="Close">
					<span class="dashicons dashicons-no-alt"></span>
				</button>

				<!-- Compact top: new image thumbnail + CDN URL -->
				<div class="jcdn-modal-preview">
					<img id="jcdn-modal-thumb" src="" alt="" class="jcdn-modal-thumb">
					<div class="jcdn-modal-url-wrap">
						<div class="jcdn-modal-url-label">CDN URL</div>
						<div id="jcdn-modal-url" class="jcdn-modal-url-text"></div>
					</div>
				</div>

				<div class="jcdn-modal-body">

					<!-- Post search -->
					<label class="jcdn-modal-label">Post / Course</label>
					<div class="jcdn-pa-row">
						<input type="text" id="jcdn-pa-search"
						       placeholder="Type title to search…"
						       class="jcdn-pa-input" autocomplete="off">
						<div id="jcdn-pa-results" class="jcdn-pa-results" style="display:none"></div>
					</div>

					<!-- Selected post confirmation -->
					<div id="jcdn-pa-selected-wrap" class="jcdn-modal-selected" style="display:none">
						<span class="dashicons dashicons-yes-alt"></span>
						<span id="jcdn-pa-selected"></span>
					</div>

					<!-- Current featured image (shown after post selected, if one exists) -->
					<div id="jcdn-current-featured" class="jcdn-current-featured" style="display:none">
						<span class="jcdn-cf-label">
							<span class="dashicons dashicons-update"></span>
							Replacing current:
						</span>
						<img id="jcdn-cf-thumb" src="" alt="" class="jcdn-cf-thumb"
						     onerror="this.closest('#jcdn-current-featured').style.display='none'">
					</div>

					<!-- Alt text — appears after post selected, auto-populated -->
					<div id="jcdn-alt-wrap" class="jcdn-alt-wrap" style="display:none">
						<label class="jcdn-modal-label">
							Alt text
							<span id="jcdn-alt-source" class="jcdn-alt-source"></span>
						</label>
						<input type="text" id="jcdn-alt-input" class="jcdn-pa-input"
						       placeholder="Describe the image for accessibility and SEO…">
					</div>

					<!-- Single action -->
					<div class="jcdn-modal-actions">
						<button id="jcdn-set-featured" class="jcdn-btn jcdn-btn-primary jcdn-btn-lg" disabled>
							<span class="dashicons dashicons-format-image"></span>
							<span class="btn-label">Set as Featured Image</span>
						</button>
					</div>

					<div id="jcdn-pa-feedback" class="jcdn-pa-feedback"></div>
				</div>

			</div><!-- /.jcdn-modal -->
		</div><!-- /.jcdn-modal-overlay -->
		<?php
	}


}
