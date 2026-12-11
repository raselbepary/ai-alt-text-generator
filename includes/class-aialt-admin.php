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
				'concurrency' => (int) AIALT_Generator::settings()['concurrency'],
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

		$providers       = AIALT_Generator::providers();
		$out['provider'] = isset( $providers[ $in['provider'] ?? '' ] ) ? $in['provider'] : $d['provider'];

		// Keys: a blank field keeps the saved key; the "remove" box clears it.
		// Old (v1.0) flat keys are carried into the new structure.
		$old_keys = (array) ( $old['keys'] ?? array() );
		foreach ( array( 'anthropic', 'openai' ) as $p ) {
			if ( empty( $old_keys[ $p ] ) && ! empty( $old[ $p . '_key' ] ) ) {
				$old_keys[ $p ] = $old[ $p . '_key' ];
			}
		}
		$in_keys   = (array) ( $in['keys'] ?? array() );
		$in_clear  = (array) ( $in['keys_clear'] ?? array() );
		$in_models = (array) ( $in['models'] ?? array() );
		$in_endp   = (array) ( $in['endpoints'] ?? array() );
		$old_endp  = (array) ( $old['endpoints'] ?? array() );
		if ( empty( $old_endp['custom'] ) && ! empty( $old['custom_base'] ) ) {
			$old_endp['custom'] = $old['custom_base'];
		}
		$out['keys']      = array();
		$out['models']    = array();
		$out['endpoints'] = array();
		foreach ( $providers as $id => $p ) {
			$v = trim( (string) ( $in_keys[ $id ] ?? '' ) );
			if ( ! empty( $in_clear[ $id ] ) ) {
				$v = '';
			} elseif ( '' === $v ) {
				$v = (string) ( $old_keys[ $id ] ?? '' );
			}
			if ( '' !== $v ) {
				$out['keys'][ $id ] = sanitize_text_field( $v );
			}
			$m = sanitize_text_field( $in_models[ $id ] ?? ( $old['models'][ $id ] ?? '' ) );
			if ( '' !== $m && $m !== ( $p['model'] ?? '' ) ) {
				$out['models'][ $id ] = $m;
			}
			// Endpoint override: stored only when it differs from the provider's default.
			$e = esc_url_raw( trim( (string) ( $in_endp[ $id ] ?? ( $old_endp[ $id ] ?? '' ) ) ) );
			if ( '' !== $e && untrailingslashit( $e ) !== untrailingslashit( (string) ( $p['base'] ?? '' ) ) ) {
				$out['endpoints'][ $id ] = untrailingslashit( $e );
			}
		}

		// Advanced.
		$num = function ( $key, $min, $max ) use ( $in, $d ) {
			return isset( $in[ $key ] ) && '' !== $in[ $key ] ? max( $min, min( $max, absint( $in[ $key ] ) ) ) : $d[ $key ];
		};
		$out['max_tokens']        = $num( 'max_tokens', 100, 16000 );
		$out['thinking']          = in_array( $in['thinking'] ?? '', array( 'off', 'auto' ), true ) ? $in['thinking'] : $d['thinking'];
		$out['image_size']        = in_array( (int) ( $in['image_size'] ?? 0 ), array( 512, 768, 1024, 1568 ), true ) ? (int) $in['image_size'] : $d['image_size'];
		$out['timeout']           = $num( 'timeout', 15, 300 );
		$out['retries']           = isset( $in['retries'] ) ? max( 0, min( 3, absint( $in['retries'] ) ) ) : $d['retries'];
		$out['fallback_filename'] = empty( $in['fallback_filename'] ) ? 0 : 1;
		$out['concurrency']       = $num( 'concurrency', 1, 5 );

		$out['auto_mode']       = in_array( $in['auto_mode'] ?? '', array( 'off', 'background', 'immediate' ), true ) ? $in['auto_mode'] : $d['auto_mode'];
		$out['language']        = sanitize_text_field( $in['language'] ?? '' );
		$out['language']        = $out['language'] ? $out['language'] : $d['language'];
		$out['max_chars']       = max( 40, min( 300, absint( $in['max_chars'] ?? $d['max_chars'] ) ) );
		$out['context']         = sanitize_textarea_field( $in['context'] ?? '' );
		$out['use_parent']      = empty( $in['use_parent'] ) ? 0 : 1;

		return $out;
	}

	private static function key_field( $pid, $s ) {
		$const = AIALT_Generator::key_constant( $pid );
		if ( defined( $const ) && constant( $const ) ) {
			/* translators: %s: constant name */
			printf( '<p><em>%s</em></p>', esc_html( sprintf( __( 'Set in wp-config.php via %s.', 'ai-alt-text-generator' ), $const ) ) );
			return;
		}
		$saved = '' !== AIALT_Generator::key( $s, $pid );
		printf(
			'<input type="password" class="regular-text" id="aialt-key-%1$s" name="%2$s[keys][%1$s]" value="" autocomplete="new-password" placeholder="%3$s">',
			esc_attr( $pid ),
			esc_attr( AIALT_Generator::OPTION ),
			esc_attr( $saved ? __( '•••••••• saved (leave blank to keep)', 'ai-alt-text-generator' ) : '' )
		);
		if ( $saved ) {
			printf(
				' <label><input type="checkbox" name="%s[keys_clear][%s]" value="1"> %s</label>',
				esc_attr( AIALT_Generator::OPTION ),
				esc_attr( $pid ),
				esc_html__( 'Remove saved key', 'ai-alt-text-generator' )
			);
		}
	}

	private static function help( $text ) {
		echo '<p class="description">' . wp_kses( $text, array( 'strong' => array(), 'code' => array(), 'em' => array(), 'br' => array() ) ) . '</p>';
	}

	private static function provider_rows( $s ) {
		$opt = AIALT_Generator::OPTION;
		foreach ( AIALT_Generator::providers() as $pid => $p ) {
			if ( 'filename' === $p['type'] ) {
				continue;
			}
			$cls  = 'aialt-p aialt-p-' . sanitize_html_class( $pid );
			$list = 'aialt-models-' . sanitize_html_class( $pid );
			?>
			<tr class="<?php echo esc_attr( $cls ); ?>">
				<th scope="row"><label for="aialt-key-<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'API key', 'ai-alt-text-generator' ); ?></label></th>
				<td><?php self::key_field( $pid, $s ); ?>
					<?php
					$help = 'custom' === $pid
						? __( 'Optional for local servers such as Ollama or LM Studio. Stored in your database; to keep it out, add <code>define( \'AIALT_CUSTOM_KEY\', \'...\' );</code> to wp-config.php.', 'ai-alt-text-generator' )
						/* translators: %s: constant */
						: sprintf( __( 'Stored in your WordPress database. To keep it out of the database, add <code>define( \'%s\', \'your-key\' );</code> to wp-config.php instead.', 'ai-alt-text-generator' ), AIALT_Generator::key_constant( $pid ) );
					self::help( $help );
					if ( ! empty( $p['key_url'] ) ) {
						printf( '<p class="description"><a href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( $p['key_url'] ), esc_html__( 'Get an API key ↗', 'ai-alt-text-generator' ) );
					}
					?>
				</td>
			</tr>
			<tr class="<?php echo esc_attr( $cls ); ?>">
				<th scope="row"><label for="aialt-model-<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'Model', 'ai-alt-text-generator' ); ?></label></th>
				<td>
					<input id="aialt-model-<?php echo esc_attr( $pid ); ?>" type="text" class="regular-text code" list="<?php echo esc_attr( $list ); ?>" name="<?php echo esc_attr( $opt ); ?>[models][<?php echo esc_attr( $pid ); ?>]" value="<?php echo esc_attr( AIALT_Generator::model( $s, $pid ) ); ?>" placeholder="<?php echo esc_attr( $p['model'] ? $p['model'] : 'model-id' ); ?>">
					<?php if ( ! empty( $p['suggest'] ) ) : ?>
						<datalist id="<?php echo esc_attr( $list ); ?>">
							<?php foreach ( $p['suggest'] as $m => $why ) : ?>
								<option value="<?php echo esc_attr( $m ); ?>"><?php echo esc_html( $why ); ?></option>
							<?php endforeach; ?>
						</datalist>
						<ul class="aialt-suggest">
							<?php foreach ( $p['suggest'] as $m => $why ) : ?>
								<li><code><?php echo esc_html( $m ); ?></code> – <?php echo esc_html( $why ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php
					self::help( __( 'Type any model ID the provider offers. It <strong>must accept image input</strong> (vision); text-only models fail. Leave blank for the default.', 'ai-alt-text-generator' ) );
					if ( ! empty( $p['note'] ) ) {
						self::help( esc_html( $p['note'] ) );
					}
					?>
				</td>
			</tr>
			<tr class="<?php echo esc_attr( $cls ); ?>">
				<th scope="row"><label for="aialt-endpoint-<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'API endpoint', 'ai-alt-text-generator' ); ?></label></th>
				<td>
					<input id="aialt-endpoint-<?php echo esc_attr( $pid ); ?>" type="url" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[endpoints][<?php echo esc_attr( $pid ); ?>]" value="<?php echo esc_attr( $s['endpoints'][ $pid ] ?? '' ); ?>" placeholder="<?php echo esc_attr( $p['base'] ? $p['base'] : 'https://api.example.com/v1' ); ?>">
					<?php
					if ( 'custom' === $pid ) {
						self::help( __( '<strong>Required.</strong> The address before <code>/chat/completions</code>, for example:<br><code>https://api.groq.com/openai/v1</code> · <code>https://api.mistral.ai/v1</code> · <code>https://api.x.ai/v1</code> · <code>http://localhost:11434/v1</code> (Ollama) · <code>http://localhost:1234/v1</code> (LM Studio)', 'ai-alt-text-generator' ) );
					} elseif ( 'anthropic' === $pid ) {
						self::help( __( 'Leave blank to use Anthropic directly. Change it only to go through a proxy or gateway that speaks the Anthropic Messages format; <code>/v1/messages</code> is added for you.', 'ai-alt-text-generator' ) );
					} else {
						self::help( __( 'Leave blank for the default shown. Change it to use a proxy, gateway, regional server or self-hosted copy of the same API; <code>/chat/completions</code> is added for you.', 'ai-alt-text-generator' ) );
					}
					?>
				</td>
			</tr>
			<?php
		}
	}

	private static function cost_guide() {
		$rows = array(
			array( __( 'Claude Haiku 5.5', 'ai-alt-text-generator' ), '≈ $0.15–0.25', __( 'Very good', 'ai-alt-text-generator' ), __( '<strong>Recommended.</strong> Best balance of quality, speed and price. Keep Thinking off.', 'ai-alt-text-generator' ) ),
			array( __( 'DeepSeek Flash', 'ai-alt-text-generator' ), '≈ $0.10–0.30', __( 'Good', 'ai-alt-text-generator' ), __( 'Among the cheapest. Prices are lower off-peak; images are shrunk to a small size on their side.', 'ai-alt-text-generator' ) ),
			array( __( 'Z.ai / Zhipu GLM-5.3 Flash', 'ai-alt-text-generator' ), '≈ $0.20', __( 'Good', 'ai-alt-text-generator' ), __( 'Cheap alternative. Use Zhipu BigModel if your server is in mainland China.', 'ai-alt-text-generator' ) ),
			array( __( 'Gemini 3.8 Flash', 'ai-alt-text-generator' ), '≈ $1–3', __( 'Very good', 'ai-alt-text-generator' ), __( 'Good if you already pay Google. Always thinks a little; Google has announced a price increase from January 2027.', 'ai-alt-text-generator' ) ),
			array( __( 'Claude Sonnet 5.5', 'ai-alt-text-generator' ), '≈ $3', __( 'Excellent', 'ai-alt-text-generator' ), __( 'When wording really matters, e.g. product photos for a shop.', 'ai-alt-text-generator' ) ),
			array( __( 'OpenRouter', 'ai-alt-text-generator' ), __( 'model price + fee', 'ai-alt-text-generator' ), '—', __( 'One key to try many models. Handy for testing before you commit.', 'ai-alt-text-generator' ) ),
			array( __( 'Custom / local (Ollama, LM Studio)', 'ai-alt-text-generator' ), __( 'free (your hardware)', 'ai-alt-text-generator' ), __( 'Varies', 'ai-alt-text-generator' ), __( 'Images never leave your servers. Needs a vision model and a machine the site can reach.', 'ai-alt-text-generator' ) ),
			array( __( 'File name only', 'ai-alt-text-generator' ), __( 'free', 'ai-alt-text-generator' ), __( 'Poor', 'ai-alt-text-generator' ), __( 'Only useful if your files are named descriptively.', 'ai-alt-text-generator' ) ),
		);
		?>
		<details class="aialt-guide" open>
			<summary><?php esc_html_e( 'Which provider should I use?', 'ai-alt-text-generator' ); ?></summary>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Provider / model', 'ai-alt-text-generator' ); ?></th>
					<th><?php esc_html_e( 'Cost per 1,000 images*', 'ai-alt-text-generator' ); ?></th>
					<th><?php esc_html_e( 'Quality', 'ai-alt-text-generator' ); ?></th>
					<th><?php esc_html_e( 'Best for', 'ai-alt-text-generator' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr><td><strong><?php echo esc_html( $r[0] ); ?></strong></td><td><?php echo esc_html( $r[1] ); ?></td><td><?php echo esc_html( $r[2] ); ?></td><td><?php echo wp_kses( $r[3], array( 'strong' => array() ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( '* Rough estimates from list prices in December 2026, for 1024px images with Thinking off. Providers change prices often; check their pricing pages. Thinking on, larger image size or higher-end models cost more.', 'ai-alt-text-generator' ); ?></p>
			<p class="description"><strong><?php esc_html_e( 'Cheapest setup:', 'ai-alt-text-generator' ); ?></strong> <?php esc_html_e( 'a "Flash" or "Haiku" model + Thinking off + Image size 768px.', 'ai-alt-text-generator' ); ?></p>
		</details>
		<?php
	}

	private static function section( $title, $intro = '' ) {
		echo '<h2 class="aialt-section">' . esc_html( $title ) . '</h2>';
		if ( $intro ) {
			echo '<p>' . esc_html( $intro ) . '</p>';
		}
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = AIALT_Generator::settings();
		$opt = AIALT_Generator::OPTION;
		$n   = function ( $key ) use ( $opt ) {
			return esc_attr( $opt . '[' . $key . ']' );
		};
		?>
		<div class="wrap aialt-wrap">
			<h1><?php esc_html_e( 'AI Alt Text', 'ai-alt-text-generator' ); ?></h1>
			<p><?php esc_html_e( 'Generate descriptive alt text for your Media Library images.', 'ai-alt-text-generator' ); ?>
				<a href="<?php echo esc_url( admin_url( 'upload.php?page=aialt-bulk' ) ); ?>"><?php esc_html_e( 'Go to bulk generator →', 'ai-alt-text-generator' ); ?></a></p>

			<?php self::cost_guide(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'aialt' ); ?>

				<?php self::section( __( '1. AI provider', 'ai-alt-text-generator' ) ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aialt-provider"><?php esc_html_e( 'Provider', 'ai-alt-text-generator' ); ?></label></th>
						<td>
							<select id="aialt-provider" name="<?php echo $n( 'provider' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>">
								<?php foreach ( AIALT_Generator::providers() as $pid => $p ) : ?>
									<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $s['provider'], $pid ); ?>><?php echo esc_html( $p['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php self::help( __( 'The service that looks at each image and writes the description. Each provider keeps its own key, model and endpoint, so you can switch back and forth.', 'ai-alt-text-generator' ) ); ?>
							<p class="description aialt-p aialt-p-filename"><?php esc_html_e( 'Turns file names like "red-bike_on-beach.jpg" into "Red bike on beach". Free, but it cannot see the image.', 'ai-alt-text-generator' ); ?></p>
						</td>
					</tr>
					<?php self::provider_rows( $s ); ?>
				</table>

				<?php self::section( __( '2. Alt text style', 'ai-alt-text-generator' ) ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aialt-lang"><?php esc_html_e( 'Language', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-lang" type="text" class="regular-text" name="<?php echo $n( 'language' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['language'] ); ?>">
							<?php self::help( __( 'Write the language name in English, e.g. <em>English</em>, <em>Bengali</em>, <em>Spanish</em>. Use your site\'s language.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-max"><?php esc_html_e( 'Target length', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-max" type="number" min="40" max="300" class="small-text" name="<?php echo $n( 'max_chars' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['max_chars'] ); ?>"> <?php esc_html_e( 'characters', 'ai-alt-text-generator' ); ?>
							<?php self::help( __( '<strong>Recommended: 125.</strong> Screen readers read alt text in one go, so short and specific is best. Longer text is trimmed at a word boundary.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-ctx"><?php esc_html_e( 'Business context', 'ai-alt-text-generator' ); ?></label></th>
						<td><textarea id="aialt-ctx" class="large-text" rows="3" name="<?php echo $n( 'context' ); // phpcs:ignore ?>" placeholder="<?php esc_attr_e( 'e.g. We design and build water park attractions: slides, launch tubes and conveyors.', 'ai-alt-text-generator' ); ?>"><?php echo esc_textarea( $s['context'] ); ?></textarea>
							<?php self::help( __( 'Optional but helps a lot. One or two sentences about what you do, plus product, brand and place names, so the AI uses the right words (e.g. "launch tube" instead of "blue tunnel").', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Page context', 'ai-alt-text-generator' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo $n( 'use_parent' ); // phpcs:ignore ?>" value="1" <?php checked( $s['use_parent'], 1 ); ?>> <?php esc_html_e( 'Tell the AI the title of the page or post the image was uploaded to', 'ai-alt-text-generator' ); ?></label>
							<?php self::help( __( '<strong>Recommended: on.</strong> Adds a few words to each request and usually makes descriptions more relevant.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
				</table>

				<?php self::section( __( '3. Automation', 'ai-alt-text-generator' ) ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'On upload', 'ai-alt-text-generator' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo $n( 'auto_mode' ); // phpcs:ignore ?>" value="background" <?php checked( $s['auto_mode'], 'background' ); ?>> <?php esc_html_e( 'In the background, a few seconds after upload', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo $n( 'auto_mode' ); // phpcs:ignore ?>" value="immediate" <?php checked( $s['auto_mode'], 'immediate' ); ?>> <?php esc_html_e( 'During the upload', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo $n( 'auto_mode' ); // phpcs:ignore ?>" value="off" <?php checked( $s['auto_mode'], 'off' ); ?>> <?php esc_html_e( 'Off', 'ai-alt-text-generator' ); ?></label>
							<?php self::help( __( '<strong>Background</strong> (recommended) keeps uploads fast; it uses WP-Cron, which runs when the site gets visits. <strong>During the upload</strong> adds a few seconds per image but the alt text is ready when you insert the image into a post. Images that already have alt text are never touched automatically.', 'ai-alt-text-generator' ) ); ?>
						</td>
					</tr>
				</table>

				<?php self::section( __( '4. Advanced', 'ai-alt-text-generator' ), __( 'The defaults suit most sites. Change these if you see errors or want to cut costs.', 'ai-alt-text-generator' ) ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Thinking', 'ai-alt-text-generator' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo $n( 'thinking' ); // phpcs:ignore ?>" value="off" <?php checked( $s['thinking'], 'off' ); ?>> <?php esc_html_e( 'Off (recommended)', 'ai-alt-text-generator' ); ?></label><br>
							<label><input type="radio" name="<?php echo $n( 'thinking' ); // phpcs:ignore ?>" value="auto" <?php checked( $s['thinking'], 'auto' ); ?>> <?php esc_html_e( 'Let the model decide', 'ai-alt-text-generator' ); ?></label>
							<?php self::help( __( 'Newer models (Claude Haiku 5.5, GLM, DeepSeek, Gemini) can "think" before answering. Alt text doesn\'t need it: thinking is billed as output, makes each image slower, and can use up the answer limit so you get an <em>empty response</em>. <strong>Off</strong> asks the model to skip it; models that can\'t switch it off are retried without the setting automatically.', 'ai-alt-text-generator' ) ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-tokens"><?php esc_html_e( 'Max answer tokens', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-tokens" type="number" min="100" max="16000" step="1" class="small-text" name="<?php echo $n( 'max_tokens' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['max_tokens'] ); ?>">
							<?php self::help( __( '<strong>Recommended: 1024.</strong> The most the model may write per image, including any thinking. Alt text itself needs about 40 tokens, and you pay only for what is used, so a higher limit costs nothing extra unless the model thinks. If you see "reached the Max answer tokens limit", raise this to 2048–4096 or set Thinking to Off.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-size"><?php esc_html_e( 'Image size sent', 'ai-alt-text-generator' ); ?></label></th>
						<td><select id="aialt-size" name="<?php echo $n( 'image_size' ); // phpcs:ignore ?>">
								<?php
								$sizes = array(
									512  => __( '512px – cheapest, fine for simple photos and logos', 'ai-alt-text-generator' ),
									768  => __( '768px – cheaper, good for most photos', 'ai-alt-text-generator' ),
									1024 => __( '1024px – recommended', 'ai-alt-text-generator' ),
									1568 => __( '1568px – most detail, highest cost', 'ai-alt-text-generator' ),
								);
								foreach ( $sizes as $px => $label ) {
									printf( '<option value="%d" %s>%s</option>', (int) $px, selected( (int) $s['image_size'], $px, false ), esc_html( $label ) );
								}
								?>
							</select>
							<?php self::help( __( 'Longest side of the copy sent to the AI; your original file is not changed. Most providers charge by image size, so 768px costs roughly half of 1024px. Use 1568px if small text in images (signs, labels) is being missed.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-timeout"><?php esc_html_e( 'Request timeout', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-timeout" type="number" min="15" max="300" class="small-text" name="<?php echo $n( 'timeout' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['timeout'] ); ?>"> <?php esc_html_e( 'seconds', 'ai-alt-text-generator' ); ?>
							<?php self::help( __( '<strong>Recommended: 60.</strong> How long to wait for the AI. Raise to 120+ for slow local servers (Ollama) or busy providers. Your host may stop requests sooner.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-retries"><?php esc_html_e( 'Retries', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-retries" type="number" min="0" max="3" class="small-text" name="<?php echo $n( 'retries' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['retries'] ); ?>">
							<?php self::help( __( '<strong>Recommended: 1.</strong> Extra tries when the AI returns nothing or the provider has a temporary server error. Each retry is billed. Rate-limit errors are retried separately by the bulk tool.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fallback', 'ai-alt-text-generator' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo $n( 'fallback_filename' ); // phpcs:ignore ?>" value="1" <?php checked( $s['fallback_filename'], 1 ); ?>> <?php esc_html_e( 'Use the file name as alt text when the AI fails', 'ai-alt-text-generator' ); ?></label>
							<?php self::help( __( '<strong>Recommended: off.</strong> Better than empty alt text only if your files have descriptive names. Not used for missing keys or unsupported files.', 'ai-alt-text-generator' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="aialt-conc"><?php esc_html_e( 'Bulk speed', 'ai-alt-text-generator' ); ?></label></th>
						<td><input id="aialt-conc" type="number" min="1" max="5" class="small-text" name="<?php echo $n( 'concurrency' ); // phpcs:ignore ?>" value="<?php echo esc_attr( $s['concurrency'] ); ?>"> <?php esc_html_e( 'images at a time', 'ai-alt-text-generator' ); ?>
							<?php self::help( __( '<strong>Recommended: 2.</strong> How many images the bulk tool processes at once. Higher is faster but can hit your provider\'s rate limit (new accounts have low limits) or overload shared hosting. Use 1 for local servers.', 'ai-alt-text-generator' ) ); ?></td>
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

		list( $pid, $p ) = AIALT_Generator::provider( $s );
		$model           = 'filename' === $p['type'] ? '' : AIALT_Generator::model( $s, $pid );
		$provider_label  = $p['label'] . ( $model ? ' · ' . $model : '' );
		$no_key          = AIALT_Generator::missing_key( $s );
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
				<div class="aialt-card"><span class="aialt-num aialt-small"><?php echo esc_html( $provider_label ); ?></span><?php esc_html_e( 'provider', 'ai-alt-text-generator' ); ?></div>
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
