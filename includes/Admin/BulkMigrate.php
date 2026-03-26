<?php
declare(strict_types=1);

namespace JCDN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page: bulk-migrate existing WP Media Library attachments to GitHub + jsDelivr.
 */
final class BulkMigrate {

	public function register(): void {
		add_action( 'admin_menu',            [ $this, 'add_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	public function add_menu(): void {
		add_management_page(
			'jsDelivr Bulk Migrate',
			'jsDelivr Migrate',
			'manage_options',
			'jcdn-migrate',
			[ $this, 'render_page' ]
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( $hook !== 'tools_page_jcdn-migrate' ) {
			return;
		}

		wp_enqueue_script(
			'jcdn-migrate',
			JCDN_URL . 'admin/js/cdn-migrate.js',
			[],
			JCDN_VERSION,
			true
		);

		wp_localize_script( 'jcdn-migrate', 'JCDNMigrate', [
			'restUrl'    => rest_url( 'jcdn/v1/migrate/' ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'totalPages' => (int) ceil( $this->count_attachments() / 20 ),
			'total'      => $this->count_attachments(),
		] );

		wp_enqueue_style( 'jcdn-admin', JCDN_URL . 'admin/css/cdn-admin.css', [], JCDN_VERSION );
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$total       = $this->count_attachments();
		$migrated    = $this->count_migrated();
		$unmigrated  = $total - $migrated;
		$pct         = $total > 0 ? round( ( $migrated / $total ) * 100 ) : 0;
		?>
		<div class="wrap">
			<h1>📦 Bulk Migrate Media to jsDelivr CDN</h1>
			<p class="description" style="font-size:14px;">
				Upload your existing WordPress media library images to GitHub and replace their URLs with permanent jsDelivr CDN links.
			</p>

			<div class="jcdn-stats-row">
				<div class="jcdn-stat-card">
					<div class="jcdn-stat-num"><?php echo esc_html( number_format( $total ) ); ?></div>
					<div class="jcdn-stat-label">Total Images</div>
				</div>
				<div class="jcdn-stat-card jcdn-stat-success">
					<div class="jcdn-stat-num"><?php echo esc_html( number_format( $migrated ) ); ?></div>
					<div class="jcdn-stat-label">On CDN</div>
				</div>
				<div class="jcdn-stat-card jcdn-stat-pending">
					<div class="jcdn-stat-num"><?php echo esc_html( number_format( $unmigrated ) ); ?></div>
					<div class="jcdn-stat-label">Pending</div>
				</div>
			</div>

			<!-- Progress bar -->
			<div class="jcdn-progress-wrap">
				<div class="jcdn-progress-bar" style="width:<?php echo esc_attr( $pct ); ?>%"></div>
			</div>
			<p style="text-align:center;font-size:13px;color:#555;margin:4px 0 20px;">
				<?php echo esc_html( $pct ); ?>% migrated
			</p>

			<div class="jcdn-migrate-controls">
				<?php if ( $unmigrated > 0 ) : ?>
					<button type="button" id="jcdn-migrate-start" class="button button-primary button-large">
						🚀 Start Migration (<?php echo esc_html( number_format( $unmigrated ) ); ?> remaining)
					</button>
					<button type="button" id="jcdn-migrate-stop" class="button button-secondary button-large" style="display:none;">
						⏸ Pause
					</button>
				<?php else : ?>
					<p style="color:#2ea44f;font-weight:600;font-size:16px;">✅ All images are already on jsDelivr CDN!</p>
				<?php endif; ?>
			</div>

			<div id="jcdn-migrate-log" class="jcdn-log" style="display:none;">
				<div class="jcdn-log-header">
					<strong>Migration Log</strong>
					<span id="jcdn-log-count" style="color:#666;font-size:12px;"></span>
				</div>
				<div id="jcdn-log-entries"></div>
			</div>

			<!-- Attachment list preview -->
			<div style="margin-top:24px;">
				<h3>Pending Attachments (first 50)</h3>
				<table class="wp-list-table widefat fixed striped" style="font-size:13px;">
					<thead>
						<tr>
							<th style="width:60px;">Preview</th>
							<th>Filename</th>
							<th>Type</th>
							<th style="width:80px;">Status</th>
							<th>CDN URL</th>
						</tr>
					</thead>
					<tbody id="jcdn-attachment-rows">
						<?php $this->render_attachment_rows(); ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	private function render_attachment_rows(): void {
		global $wpdb;

		$attachments = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_mime_type, pm.meta_value AS cdn_url
			 FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_jcdn_jsdelivr_url'
			 WHERE p.post_type = 'attachment'
			   AND p.post_mime_type LIKE %s
			 ORDER BY pm.meta_value IS NOT NULL ASC, p.ID DESC
			 LIMIT 50",
			'image/%'
		) );

		if ( ! $attachments ) {
			echo '<tr><td colspan="5" style="text-align:center;color:#888;">No image attachments found.</td></tr>';
			return;
		}

		foreach ( $attachments as $att ) {
			$thumb  = wp_get_attachment_image( (int) $att->ID, [ 40, 40 ], false, [ 'style' => 'width:40px;height:40px;object-fit:cover;border-radius:4px;' ] );
			$cdn    = $att->cdn_url;
			$status = $cdn
				? '<span style="color:#2ea44f;font-weight:600;">✅ CDN</span>'
				: '<span style="color:#888;">Pending</span>';

			printf(
				'<tr id="jcdn-row-%d"><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td style="word-break:break-all;font-size:11px;">%s</td></tr>',
				(int) $att->ID,
				$thumb,
				esc_html( $att->post_title ),
				esc_html( $att->post_mime_type ),
				$status,
				$cdn ? '<a href="' . esc_url( $cdn ) . '" target="_blank" rel="noopener">' . esc_html( $cdn ) . '</a>' : '—'
			);
		}
	}

	private function count_attachments(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'"
		);
	}

	private function count_migrated(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_jcdn_jsdelivr_url'
			 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%'"
		);
	}
}
