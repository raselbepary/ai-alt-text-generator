<?php
/**
 * Admin UI: settings, bulk page, Media Library column, bulk action, modal button, AJAX.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIALT_Admin {

	const NONCE = 'aialt';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menus' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue' ) );

		add_action( 'wp_ajax_aialt_generate', array( __CLASS__, 'ajax_generate' ) );
		add_action( 'wp_ajax_aialt_ids', array( __CLASS__, 'ajax_ids' ) );
		add_action( 'wp_ajax_aialt_test', array( __CLASS__, 'ajax_test' ) );

		add_filter( 'manage_media_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'attachment_field' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( AIALT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Menus & assets                                                      */
	/* ------------------------------------------------------------------ */

	public static function menus() {
		add_media_page( __( 'AI Alt Text', 'ai-alt-text-generator' ), __( 'AI Alt Text', 'ai-alt-text-generator' ), 'upload_files', 'aialt-bulk', array( __CLASS__, 'bulk_page' ) );
		add_options_page( __( 'AI Alt Text', 'ai-alt-text-generator' ), __( 'AI Alt Text', 'ai-alt-text-generator' ), 'manage_options', 'aialt-settings', array( __CLASS__, 'settings_page' ) );
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'options-general.php?page=aialt-settings' ) ) . '">' . esc_html__( 'Settings', 'ai-alt-text-generator' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'upload.php?page=aialt-bulk' ) ) . '">' . esc_html__( 'Bulk generate', 'ai-alt-text-generator' ) . '</a>'
		);
		return $links;
	}

	public static function admin_assets( $hook ) {
		if ( in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php', 'media_page_aialt-bulk', 'settings_page_aialt-settings' ), true ) ) {
			self::enqueue();
		}
	}

	public static function enqueue() {
		static $done = false;
		if ( $done || ! is_admin() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$done = true;
		wp_enqueue_style( 'aialt-admin', AIALT_URL . 'assets/admin.css', array(), AIALT_VERSION );
		wp_enqueue_script( 'aialt-admin', AIALT_URL . 'assets/admin.js', array( 'jquery' ), AIALT_VERSION, true );
		wp_localize_script(
			'aialt-admin',
			'AIALT',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'working'   => __( 'Generating…', 'ai-alt-text-generator' ),
					'done'      => __( 'Done', 'ai-alt-text-generator' ),
					'regen'     => __( 'Regenerate', 'ai-alt-text-generator' ),
					'failed'    => __( 'Failed', 'ai-alt-text-generator' ),
					'skipped'   => __( 'Skipped', 'ai-alt-text-generator' ),
					'loading'   => __( 'Finding images…', 'ai-alt-text-generator' ),
					'none'      => __( 'No images to process.', 'ai-alt-text-generator' ),
					'progress'  => __( '%1$d of %2$d processed · %3$d saved · %4$d failed', 'ai-alt-text-generator' ),
					'finished'  => __( 'Finished.', 'ai-alt-text-generator' ),
					'stopped'   => __( 'Stopped.', 'ai-alt-text-generator' ),
					'retrying'  => __( 'Rate limited, waiting before retry…', 'ai-alt-text-generator' ),
					'confirmAll'=> __( 'This will overwrite existing alt text on every image. Continue?', 'ai-alt-text-generator' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function register_settings() {
		register_setting( 'aialt', AIALT_Generator::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$in  = (array) $in;
		$old = (array) get_option( AIALT_Generator::OPTION, array() );
		$d   = AIALT_Generator::defaults();
		$out = array();

		$out['provider'] = in_array( $in['provider'] ?? '', array( 'anthropic', 'openai', 'filename' ), true ) ? $in['provider'] : $d['provider'];

		foreach ( array( 'anthropic_key', 'openai_key' ) as $k ) {
			$v = trim( (string) ( $in[ $k ] ?? '' ) );
			if ( ! empty( $in[ $k . '_clear' ] ) ) {
				$v = '';
			} elseif ( '' === $v ) {
				$v = $old[ $k ] ?? '';
			}
			$out[ $k ] = sanitize_text_field( $v );
		}

		$out['anthropic_model'] = sanitize_text_field( $in['anthropic_model'] ?? '' );
		$out['anthropic_model'] = $out['anthropic_model'] ? $out['anthropic_model'] : $d['anthropic_model'];
		$out['openai_model']    = sanitize_text_field( $in['openai_model'] ?? '' );
		$out['openai_model']    = $out['openai_model'] ? $out['openai_model'] : $d['openai_model'];
		$out['auto_mode']       = in_array( $in['auto_mode'] ?? '', array( 'off', 'background', 'immediate' ), true ) ? $in['auto_mode'] : $d['auto_mode'];
		$out['language']        = sanitize_text_field( $in['language'] ?? '' );
		$out['language']        = $out['language'] ? $out['language'] : $d['language'];
		$out['max_chars']       = max( 40, min( 300, absint( $in['max_chars'] ?? $d['max_chars'] ) ) );
		$out['context']         = sanitize_textarea_field( $in['context'] ?? '' );
		$out['use_parent']      = empty( $in['use_parent'] ) ? 0 : 1;

		return $out;
	}

	private static function key_field( $key, $const, $s ) {
		$name = AIALT_Generator::OPTION . '[' . $key . ']';
		if ( defined( $const ) && constant( $const ) ) {
			/* translators: %s: constant name */
			printf( '<p><em>%s</em></p>', esc_html( sprintf( __( 'Set in wp-config.php via %s.', 'ai-alt-text-generator' ), $const ) ) );
			return;
		}
		$saved = ! empty( $s[ $key ] );
		printf(
			'<input type="password" class="regular-text" name="%s" value="" autocomplete="new-password" placeholder="%s">',
			esc_attr( $name ),
			esc_attr( $saved ? __( '•••••••• saved (leave blank to keep)', 'ai-alt-text-generator' ) : '' )
		);
		if ( $saved ) {
			printf(
				' <label><input type="checkbox" name="%s" value="1"> %s</label>',
				esc_attr( AIALT_Generator::OPTION . '[' . $key . '_clear]' ),
				esc_html__( 'Remove saved key', 'ai-alt-text-generator' )
			);
		}
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = AIALT_Generator::settings();
		$opt = AIALT_Generator::OPTION;
		?>
		<div class="wrap aialt-wrap">
			<h1><?php esc_html_e( 'AI Alt Text', 'ai-alt-text-generator' ); ?></h1>
			<p><?php esc_html_e( 'Generate descriptive alt text for your Media Library images.', 'ai-alt-text-generator' ); ?>
				<a href="<?php echo esc_url( admin_url( 'upload.php?page=aialt-bulk' ) ); ?>"><?php esc_html_e( 'Go to bulk generator →', 'ai-alt-text-generator' ); ?></a></p>

			<form method="post" action="options.php">
				<?php settings_fields( 'aialt' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Provider', 'ai-alt-text-generator' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[provider]" value="anthropic" <?php checked( $s['provider'], 'anthropic' ); ?>> <?php esc_html_e( 'Anthropic Claude (vision)', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[provider]" value="openai" <?php checked( $s['provider'], 'openai' ); ?>> <?php esc_html_e( 'OpenAI (vision)', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[provider]" value="filename" <?php checked( $s['provider'], 'filename' ); ?>> <?php esc_html_e( 'File name only (free, no AI, lower quality)', 'ai-alt-text-generator' ); ?></label>
						</td>
					</tr>
					<tr class="aialt-p aialt-p-anthropic">
						<th scope="row"><?php esc_html_e( 'Anthropic API key', 'ai-alt-text-generator' ); ?></th>
						<td><?php self::key_field( 'anthropic_key', 'AIALT_ANTHROPIC_KEY', $s ); ?>
							<p class="description"><?php esc_html_e( 'Create one at console.anthropic.com.', 'ai-alt-text-generator' ); ?></p></td>
					</tr>
					<tr class="aialt-p aialt-p-anthropic">
						<th scope="row"><label for="aialt-am"><?php esc_html_e( 'Claude model', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-am" type="text" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[anthropic_model]" value="<?php echo esc_attr( $s['anthropic_model'] ); ?>">
							<p class="description"><?php esc_html_e( 'A Haiku model is fast and cheap and is plenty for alt text.', 'ai-alt-text-generator' ); ?></p></td>
					</tr>
					<tr class="aialt-p aialt-p-openai">
						<th scope="row"><?php esc_html_e( 'OpenAI API key', 'ai-alt-text-generator' ); ?></th>
						<td><?php self::key_field( 'openai_key', 'AIALT_OPENAI_KEY', $s ); ?></td>
					</tr>
					<tr class="aialt-p aialt-p-openai">
						<th scope="row"><label for="aialt-om"><?php esc_html_e( 'OpenAI model', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-om" type="text" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[openai_model]" value="<?php echo esc_attr( $s['openai_model'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On upload', 'ai-alt-text-generator' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[auto_mode]" value="background" <?php checked( $s['auto_mode'], 'background' ); ?>> <?php esc_html_e( 'Generate in the background a few seconds after upload (recommended)', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[auto_mode]" value="immediate" <?php checked( $s['auto_mode'], 'immediate' ); ?>> <?php esc_html_e( 'Generate during the upload (alt is ready when you insert the image, uploads take a few seconds longer)', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[auto_mode]" value="off" <?php checked( $s['auto_mode'], 'off' ); ?>> <?php esc_html_e( 'Off', 'ai-alt-text-generator' ); ?></label>
							<p class="description"><?php esc_html_e( 'Images that already have alt text are never touched automatically.', 'ai-alt-text-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-lang"><?php esc_html_e( 'Language', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-lang" type="text" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[language]" value="<?php echo esc_attr( $s['language'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-max"><?php esc_html_e( 'Target length', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-max" type="number" min="40" max="300" class="small-text" name="<?php echo esc_attr( $opt ); ?>[max_chars]" value="<?php echo esc_attr( $s['max_chars'] ); ?>"> <?php esc_html_e( 'characters', 'ai-alt-text-generator' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-ctx"><?php esc_html_e( 'Business context', 'ai-alt-text-generator' ); ?></label></th>
						<td><textarea id="aialt-ctx" class="large-text" rows="3" name="<?php echo esc_attr( $opt ); ?>[context]" placeholder="<?php esc_attr_e( 'e.g. Family-run HVAC company in Austin, TX. Our vans are blue with a white logo.', 'ai-alt-text-generator' ); ?>"><?php echo esc_textarea( $s['context'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional. Helps the AI use your brand, product and place names correctly.', 'ai-alt-text-generator' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Page context', 'ai-alt-text-generator' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[use_parent]" value="1" <?php checked( $s['use_parent'], 1 ); ?>> <?php esc_html_e( 'Tell the AI the title of the page or post the image was uploaded to', 'ai-alt-text-generator' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Test', 'ai-alt-text-generator' ); ?></h2>
			<p><?php esc_html_e( 'Generates alt text for your most recent image without saving it. Save your settings first.', 'ai-alt-text-generator' ); ?></p>
			<p><button type="button" class="button" id="aialt-test"><?php esc_html_e( 'Run test', 'ai-alt-text-generator' ); ?></button></p>
			<div id="aialt-test-result"></div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Bulk page                                                           */
	/* ------------------------------------------------------------------ */

	public static function bulk_page() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$s       = AIALT_Generator::settings();
		$total   = count( AIALT_Generator::image_ids( false ) );
		$missing = count( AIALT_Generator::image_ids( true ) );
		$queued  = get_transient( 'aialt_queue_' . get_current_user_id() );
		$queued  = is_array( $queued ) ? count( $queued ) : 0;

		$labels = array(
			'anthropic' => 'Claude (' . $s['anthropic_model'] . ')',
			'openai'    => 'OpenAI (' . $s['openai_model'] . ')',
			'filename'  => __( 'File name only', 'ai-alt-text-generator' ),
		);
		$no_key = ( 'anthropic' === $s['provider'] && empty( $s['anthropic_key'] ) ) || ( 'openai' === $s['provider'] && empty( $s['openai_key'] ) );
		?>
		<div class="wrap aialt-wrap" id="aialt-bulk">
			<h1><?php esc_html_e( 'AI Alt Text', 'ai-alt-text-generator' ); ?></h1>

			<?php if ( $no_key ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'No API key is set for the selected provider.', 'ai-alt-text-generator' ); ?>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'options-general.php?page=aialt-settings' ) ); ?>"><?php esc_html_e( 'Open settings', 'ai-alt-text-generator' ); ?></a>
					<?php endif; ?>
				</p></div>
			<?php endif; ?>

			<div class="aialt-cards">
				<div class="aialt-card"><span class="aialt-num"><?php echo esc_html( number_format_i18n( $total ) ); ?></span><?php esc_html_e( 'images', 'ai-alt-text-generator' ); ?></div>
				<div class="aialt-card <?php echo $missing ? 'is-warn' : 'is-ok'; ?>"><span class="aialt-num" id="aialt-missing-count"><?php echo esc_html( number_format_i18n( $missing ) ); ?></span><?php esc_html_e( 'missing alt text', 'ai-alt-text-generator' ); ?></div>
				<div class="aialt-card"><span class="aialt-num aialt-small"><?php echo esc_html( $labels[ $s['provider'] ] ); ?></span><?php esc_html_e( 'provider', 'ai-alt-text-generator' ); ?></div>
			</div>

			<fieldset class="aialt-modes">
				<?php if ( $queued ) : ?>
					<label><input type="radio" name="aialt_mode" value="queued" checked> <?php echo esc_html( sprintf( /* translators: %d count */ _n( 'The %d image you selected (overwrite existing alt text)', 'The %d images you selected (overwrite existing alt text)', $queued, 'ai-alt-text-generator' ), $queued ) ); ?></label><br>
				<?php endif; ?>
				<label><input type="radio" name="aialt_mode" value="missing" <?php checked( ! $queued ); ?>> <?php esc_html_e( 'Only images missing alt text', 'ai-alt-text-generator' ); ?></label><br>
				<label><input type="radio" name="aialt_mode" value="all"> <?php esc_html_e( 'All images (overwrite existing alt text)', 'ai-alt-text-generator' ); ?></label>
			</fieldset>

			<p>
				<button type="button" class="button button-primary" id="aialt-start"><?php esc_html_e( 'Generate alt text', 'ai-alt-text-generator' ); ?></button>
				<button type="button" class="button" id="aialt-stop" hidden><?php esc_html_e( 'Stop', 'ai-alt-text-generator' ); ?></button>
			</p>

			<div class="aialt-progress" hidden><div class="aialt-bar"></div></div>
			<p class="aialt-status" aria-live="polite"></p>

			<table class="widefat striped aialt-log" hidden>
				<thead><tr><th class="aialt-th-img"></th><th><?php esc_html_e( 'Image', 'ai-alt-text-generator' ); ?></th><th><?php esc_html_e( 'Result', 'ai-alt-text-generator' ); ?></th></tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Media Library integration                                           */
	/* ------------------------------------------------------------------ */

	public static function add_column( $cols ) {
		$cols['aialt'] = __( 'Alt text', 'ai-alt-text-generator' );
		return $cols;
	}

	public static function render_column( $col, $id ) {
		if ( 'aialt' !== $col ) {
			return;
		}
		if ( ! AIALT_Generator::is_supported( $id ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}
		$alt = AIALT_Generator::get_alt( $id );
		printf(
			'<span class="aialt-alt aialt-alt-%1$d%2$s">%3$s</span>',
			(int) $id,
			$alt ? '' : ' aialt-missing',
			$alt ? esc_html( $alt ) : esc_html__( 'Missing', 'ai-alt-text-generator' )
		);
		$err = get_post_meta( $id, '_aialt_error', true );
		if ( $err && ! $alt ) {
			printf( '<br><small class="aialt-err" title="%s">%s</small>', esc_attr( $err ), esc_html__( 'Last attempt failed (hover for details)', 'ai-alt-text-generator' ) );
		}
		if ( current_user_can( 'edit_post', $id ) ) {
			echo '<br>' . self::button( $id, $alt ? __( 'Regenerate', 'ai-alt-text-generator' ) : __( 'Generate', 'ai-alt-text-generator' ), 'button-link' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	private static function button( $id, $label, $class = 'button' ) {
		return sprintf(
			'<button type="button" class="%1$s aialt-generate" data-id="%2$d">%3$s</button> <span class="aialt-msg" aria-live="polite"></span>',
			esc_attr( $class ),
			(int) $id,
			esc_html( $label )
		);
	}

	public static function bulk_actions( $actions ) {
		$actions['aialt_generate'] = __( 'Generate alt text (AI)', 'ai-alt-text-generator' );
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'aialt_generate' !== $action ) {
			return $redirect;
		}
		set_transient( 'aialt_queue_' . get_current_user_id(), array_map( 'absint', (array) $ids ), HOUR_IN_SECONDS );
		return admin_url( 'upload.php?page=aialt-bulk' );
	}

	public static function attachment_field( $fields, $post ) {
		if ( ! AIALT_Generator::is_supported( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$fields['aialt'] = array(
			'label'         => __( 'AI alt text', 'ai-alt-text-generator' ),
			'input'         => 'html',
			'html'          => self::button( $post->ID, __( 'Generate alt text', 'ai-alt-text-generator' ) ),
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		return $fields;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	private static function info( $id ) {
		return array(
			'id'    => (int) $id,
			'title' => get_the_title( $id ),
			'thumb' => wp_get_attachment_image_url( $id, 'thumbnail' ),
			'edit'  => get_edit_post_link( $id, 'raw' ),
		);
	}

	public static function ajax_generate() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$id = absint( $_POST['id'] ?? 0 );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'ai-alt-text-generator' ) ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$force = ! empty( $_POST['force'] );
		$alt   = AIALT_Generator::generate( $id, $force );

		if ( is_wp_error( $alt ) ) {
			$data = $alt->get_error_data();
			wp_send_json_error(
				self::info( $id ) + array(
					'code'    => $alt->get_error_code(),
					'status'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0,
					'message' => $alt->get_error_message(),
				)
			);
		}
		wp_send_json_success( self::info( $id ) + array( 'alt' => $alt ) );
	}

	public static function ajax_ids() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'ai-alt-text-generator' ) ), 403 );
		}
		$mode = sanitize_key( $_POST['mode'] ?? 'missing' );
		if ( 'queued' === $mode ) {
			$key = 'aialt_queue_' . get_current_user_id();
			$ids = array_values( array_filter( (array) get_transient( $key ), array( 'AIALT_Generator', 'is_supported' ) ) );
			delete_transient( $key );
		} else {
			$ids = AIALT_Generator::image_ids( 'all' !== $mode );
		}
		wp_send_json_success( array( 'ids' => array_map( 'intval', $ids ) ) );
	}

	public static function ajax_test() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'ai-alt-text-generator' ) ), 403 );
		}
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => AIALT_Generator::SUPPORTED,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'Upload an image first.', 'ai-alt-text-generator' ) ) );
		}
		$alt = AIALT_Generator::generate( $ids[0], true, false );
		if ( is_wp_error( $alt ) ) {
			wp_send_json_error( self::info( $ids[0] ) + array( 'message' => $alt->get_error_message() ) );
		}
		wp_send_json_success( self::info( $ids[0] ) + array( 'alt' => $alt ) );
	}
}
