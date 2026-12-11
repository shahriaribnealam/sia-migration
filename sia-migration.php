<?php
/**
 * Plugin Name:       SIA Migration
 * Description:       A powerful WordPress plugin for back up the full site, the database, media, themes or plugins with no size limit, download the backup, and move the site to a new host with a one-file installer.
 * Version:           1.0.0
 * Plugin URI:        https://github.com/shahriaribnealam/sia-migration
 * Requires at least: 5.2
 * Requires PHP:      7.2
 * Author:            Shahriar Ibne Alam (SIA)
 * Author URI:        https://www.shahriaribnealam.dev
 * License:           GPL-2.0-or-later
 * Text Domain:       sia-migration
 * Update URI:        false
 *
 * @package SIA_Migration
 */

defined( 'ABSPATH' ) || exit;

define( 'SIA_MIGRATION_VERSION', '1.0.0' );
define( 'SIA_MIGRATION_DIR', plugin_dir_path( __FILE__ ) );
define( 'SIA_MIGRATION_URL', plugin_dir_url( __FILE__ ) );

require_once SIA_MIGRATION_DIR . 'includes/sia-engine.php';
require_once SIA_MIGRATION_DIR . 'includes/class-sia-migration-backup.php';

if ( is_admin() ) {
	require_once SIA_MIGRATION_DIR . 'includes/class-sia-migration-admin.php';
	SIA_Migration_Admin::init();
}

register_activation_hook(
	__FILE__,
	function () {
		SIA_Migration_Backup::dir();
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		$url = is_multisite() ? network_admin_url( 'admin.php?page=sia-migration' ) : admin_url( 'admin.php?page=sia-migration' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Backups', 'sia-migration' ) . '</a>' );
		return $links;
	}
);
