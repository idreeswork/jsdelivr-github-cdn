<?php
declare(strict_types=1);

/**
 * Plugin Name:  jsDelivr GitHub CDN
 * Description:  Upload images to GitHub and serve them via jsDelivr CDN. Permanent URLs, free forever.
 * Version:      2.3.0
 * Requires PHP: 8.1
 * Requires at least: 6.0
 * Text Domain:  jcdn
 * License:      GPL-2.0-or-later
 */

namespace JCDN;

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'JCDN_VERSION',  '2.3.0' );
define( 'JCDN_PATH',     plugin_dir_path( __FILE__ ) );
define( 'JCDN_URL',      plugin_dir_url( __FILE__ ) );
define( 'JCDN_FILE',     __FILE__ );
define( 'JCDN_BASENAME', plugin_basename( __FILE__ ) );

require_once JCDN_PATH . 'includes/GitHub/Uploader.php';
require_once JCDN_PATH . 'includes/Media/CDNFilter.php';
require_once JCDN_PATH . 'includes/Admin/Dashboard.php';
require_once JCDN_PATH . 'includes/Admin/MediaLibraryIntegration.php';
require_once JCDN_PATH . 'includes/Plugin.php';

register_activation_hook( __FILE__, static function (): void {
	if ( ! get_option( 'jcdn_settings' ) ) {
		update_option( 'jcdn_settings', [
			'github_token'      => '',
			'github_owner'      => '',
			'github_repo'       => '',
			'github_branch'     => 'main',
			'github_folder'     => 'uploads',
			'intercept_uploads' => '0',
			'cdn_post_types'    => [],
			'use_commit_url'    => '1',
		] );
	}
	flush_rewrite_rules( false );
} );

add_action( 'plugins_loaded', static fn() => ( new Plugin() )->run() );
