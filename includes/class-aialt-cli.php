<?php
/**
 * WP-CLI: wp ai-alt generate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIALT_CLI {

	/**
	 * Generate alt text for Media Library images.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Process every image and overwrite existing alt text.
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs to process.
	 *
	 * [--force]
	 * : Overwrite existing alt text (implied by --all).
	 *
	 * [--limit=<number>]
	 * : Stop after this many images.
	 *
	 * [--dry-run]
	 * : Print the generated alt text without saving it.
	 *
	 * ## EXAMPLES
	 *
	 *     # Fill in every image that has no alt text
	 *     wp ai-alt generate
	 *
	 *     # Regenerate two specific images
	 *     wp ai-alt generate --ids=12,34 --force
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function generate( $args, $assoc_args ) {
		$all     = ! empty( $assoc_args['all'] );
		$force   = $all || ! empty( $assoc_args['force'] );
		$dry     = ! empty( $assoc_args['dry-run'] );
		$limit   = isset( $assoc_args['limit'] ) ? absint( $assoc_args['limit'] ) : 0;

		if ( ! empty( $assoc_args['ids'] ) ) {
			$ids = array_filter( array_map( 'absint', explode( ',', $assoc_args['ids'] ) ) );
		} else {
			$ids = AIALT_Generator::image_ids( ! $all );
		}
		if ( $limit ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		if ( ! $ids ) {
			WP_CLI::success( 'Nothing to do.' );
			return;
		}

		$ok = 0;
		$failed = 0;
		$progress = \WP_CLI\Utils\make_progress_bar( 'Generating alt text', count( $ids ) );
		foreach ( $ids as $id ) {
			$alt = AIALT_Generator::generate( $id, $force, ! $dry );
			if ( is_wp_error( $alt ) ) {
				if ( 'aialt_skipped' !== $alt->get_error_code() ) {
					$failed++;
					WP_CLI::warning( "#{$id}: " . $alt->get_error_message() );
					if ( 'aialt_nokey' === $alt->get_error_code() ) {
						break;
					}
				}
			} else {
				$ok++;
				WP_CLI::log( "#{$id}: {$alt}" );
			}
			$progress->tick();
		}
		$progress->finish();
		WP_CLI::success( sprintf( '%d generated%s, %d failed.', $ok, $dry ? ' (dry run, not saved)' : '', $failed ) );
	}
}

WP_CLI::add_command( 'ai-alt', 'AIALT_CLI' );
