<?php
/**
 * Plugin Name:       AI Alt Text Generator
 * Description:       Generates alt text for Media Library images with AI vision (Claude, OpenAI, OpenRouter, Gemini, DeepSeek, Z.ai GLM or any OpenAI-compatible API), with a free file-name fallback. Runs on upload, per image, in bulk, and via WP-CLI.
 * Version:           1.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-alt-text-generator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AIALT_VERSION', '1.2.0' );
define( 'AIALT_FILE', __FILE__ );
define( 'AIALT_DIR', plugin_dir_path( __FILE__ ) );
define( 'AIALT_URL', plugin_dir_url( __FILE__ ) );

require_once AIALT_DIR . 'includes/class-aialt-generator.php';
require_once AIALT_DIR . 'includes/class-aialt-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once AIALT_DIR . 'includes/class-aialt-cli.php';
}

add_action( 'plugins_loaded', array( 'AIALT_Admin', 'init' ) );

/**
 * Auto-generate alt text for new uploads (only when the image has none).
 */
add_filter(
	'wp_generate_attachment_metadata',
	function ( $meta, $id ) {
		$s = AIALT_Generator::settings();
		if ( 'off' === $s['auto_mode'] || ! AIALT_Generator::is_supported( $id ) || '' !== AIALT_Generator::get_alt( $id ) ) {
			return $meta;
		}
		if ( 'immediate' === $s['auto_mode'] ) {
			AIALT_Generator::generate( $id, false );
		} elseif ( ! wp_next_scheduled( 'aialt_generate_event', array( (int) $id ) ) ) {
			wp_schedule_single_event( time() + 10, 'aialt_generate_event', array( (int) $id ) );
		}
		return $meta;
	},
	20,
	2
);

add_action(
	'aialt_generate_event',
	function ( $id ) {
		AIALT_Generator::generate( (int) $id, false );
	}
);
