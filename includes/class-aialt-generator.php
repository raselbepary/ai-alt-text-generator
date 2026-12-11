<?php
/**
 * Alt text generation: providers, image preparation, AI calls, clean-up and saving.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIALT_Generator {

	const OPTION    = 'aialt_settings';
	const SUPPORTED = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * Provider registry. "type" is the API dialect: anthropic, openai (OpenAI-compatible
	 * Chat Completions) or filename. "no_thinking" holds the request fields that switch a
	 * model's reasoning off; they are dropped automatically if the API rejects them.
	 * Add or change providers with the `aialt_providers` filter.
	 */
	public static function providers() {
		$providers = array(
			'anthropic'  => array(
				'label'       => 'Anthropic Claude',
				'type'        => 'anthropic',
				'base'        => 'https://api.anthropic.com',
				'model'       => 'claude-haiku-5-5',
				'suggest'     => array(
					'claude-haiku-5-5'  => 'Recommended: fast, very cheap, very good',
					'claude-sonnet-5-5' => 'Higher quality, about 20× the cost',
				),
				'key_url'     => 'https://console.anthropic.com/settings/keys',
				'no_thinking' => array( 'thinking' => array( 'type' => 'disabled' ) ),
			),
			'openai'     => array(
				'label'   => 'OpenAI',
				'type'    => 'openai',
				'base'    => 'https://api.openai.com/v1',
				'model'   => 'gpt-4o-mini',
				'suggest' => array( 'gpt-4o-mini' => 'Cheap vision model' ),
				'key_url' => 'https://platform.openai.com/api-keys',
			),
			'openrouter' => array(
				'label'   => 'OpenRouter',
				'type'    => 'openai',
				'base'    => 'https://openrouter.ai/api/v1',
				'model'   => 'z-ai/glm-5.3-flash',
				'suggest' => array( 'z-ai/glm-5.3-flash' => 'Cheap GLM vision model' ),
				'key_url' => 'https://openrouter.ai/keys',
				'note'    => 'One key for hundreds of models. Use any model ID from openrouter.ai/models that accepts image input.',
			),
			'gemini'     => array(
				'label'       => 'Google Gemini',
				'type'        => 'openai',
				'base'        => 'https://generativelanguage.googleapis.com/v1beta/openai',
				'model'       => 'gemini-3.8-flash',
				'suggest'     => array( 'gemini-3.8-flash' => 'Fast vision model' ),
				'key_url'     => 'https://aistudio.google.com/apikey',
				'no_thinking' => array( 'reasoning_effort' => 'minimal' ),
				'note'        => 'Gemini 3 models always think a little; "Thinking: off" sets it to the minimum.',
			),
			'deepseek'   => array(
				'label'       => 'DeepSeek',
				'type'        => 'openai',
				'base'        => 'https://api.deepseek.com',
				'model'       => 'deepseek-flash',
				'suggest'     => array( 'deepseek-flash' => 'Reads images; cheapest off-peak' ),
				'key_url'     => 'https://platform.deepseek.com/api_keys',
				'no_thinking' => array( 'thinking' => array( 'type' => 'disabled' ) ),
				'note'        => 'Only DeepSeek models with vision accept images; others return "This model does not support image".',
			),
			'zai'        => array(
				'label'       => 'Z.ai (GLM, international)',
				'type'        => 'openai',
				'base'        => 'https://api.z.ai/api/paas/v4',
				'model'       => 'glm-5.3-flash',
				'suggest'     => array(
					'glm-5.3-flash' => 'Cheap, reads images',
					'glm-5v-turbo'  => 'Vision model, higher cost',
				),
				'key_url'     => 'https://z.ai/manage-apikey/apikey-list',
				'no_thinking' => array( 'thinking' => array( 'type' => 'disabled' ) ),
			),
			'zhipu'      => array(
				'label'       => 'Zhipu BigModel (GLM, mainland China)',
				'type'        => 'openai',
				'base'        => 'https://open.bigmodel.cn/api/paas/v4',
				'model'       => 'glm-5.3-flash',
				'suggest'     => array(
					'glm-5.3-flash' => 'Cheap, reads images',
					'glm-5v-turbo'  => 'Vision model, higher cost',
				),
				'key_url'     => 'https://bigmodel.cn/usercenter/proj-mgmt/apikeys',
				'no_thinking' => array( 'thinking' => array( 'type' => 'disabled' ) ),
			),
			'custom'     => array(
				'label' => 'Custom (OpenAI-compatible)',
				'type'  => 'openai',
				'base'  => '',
				'model' => '',
				'note'  => 'Any service with an OpenAI-style /chat/completions endpoint: Groq, Together, Mistral, xAI, Ollama, LM Studio and others. The key is optional for local servers.',
			),
			'filename'   => array(
				'label' => 'File name only (free, no AI)',
				'type'  => 'filename',
			),
		);
		return (array) apply_filters( 'aialt_providers', $providers );
	}

	public static function defaults() {
		return array(
			'provider'          => 'anthropic',
			'keys'              => array(),
			'models'            => array(),
			'endpoints'         => array(),
			'auto_mode'         => 'background', // off | background | immediate
			'language'          => 'English',
			'max_chars'         => 125,
			'context'           => '',
			'use_parent'        => 1,
			// Advanced.
			'max_tokens'        => 1024,
			'thinking'          => 'off', // off | auto
			'image_size'        => 1024,
			'timeout'           => 60,
			'retries'           => 1,
			'fallback_filename' => 0,
			'concurrency'       => 2,
		);
	}

	public static function settings() {
		$raw = (array) get_option( self::OPTION, array() );
		$s   = wp_parse_args( $raw, self::defaults() );
		foreach ( array( 'keys', 'models', 'endpoints' ) as $k ) {
			$s[ $k ] = (array) $s[ $k ];
		}

		// Carry over settings saved by earlier versions.
		foreach ( array( 'anthropic', 'openai' ) as $p ) {
			if ( empty( $s['keys'][ $p ] ) && ! empty( $raw[ $p . '_key' ] ) ) {
				$s['keys'][ $p ] = $raw[ $p . '_key' ];
			}
			if ( empty( $s['models'][ $p ] ) && ! empty( $raw[ $p . '_model' ] ) ) {
				$s['models'][ $p ] = $raw[ $p . '_model' ];
			}
		}
		if ( empty( $s['endpoints']['custom'] ) && ! empty( $raw['custom_base'] ) ) {
			$s['endpoints']['custom'] = $raw['custom_base'];
		}

		// Keys defined in wp-config.php win, e.g. AIALT_OPENROUTER_KEY.
		foreach ( array_keys( self::providers() ) as $id ) {
			$const = self::key_constant( $id );
			if ( defined( $const ) && constant( $const ) ) {
				$s['keys'][ $id ] = constant( $const );
			}
		}
		return $s;
	}

	public static function key_constant( $provider_id ) {
		return 'AIALT_' . strtoupper( preg_replace( '/[^a-z0-9]/i', '_', $provider_id ) ) . '_KEY';
	}

	public static function provider( $s ) {
		$all = self::providers();
		$id  = isset( $all[ $s['provider'] ] ) ? $s['provider'] : 'anthropic';
		return array( $id, $all[ $id ] );
	}

	public static function key( $s, $id ) {
		return trim( (string) ( $s['keys'][ $id ] ?? '' ) );
	}

	public static function model( $s, $id ) {
		$m = trim( (string) ( $s['models'][ $id ] ?? '' ) );
		if ( '' === $m ) {
			$all = self::providers();
			$m   = (string) ( $all[ $id ]['model'] ?? '' );
		}
		return $m;
	}

	/** API base URL: the saved override, or the provider's default. */
	public static function endpoint( $s, $id ) {
		$e = trim( (string) ( $s['endpoints'][ $id ] ?? '' ) );
		if ( '' === $e ) {
			$all = self::providers();
			$e   = (string) ( $all[ $id ]['base'] ?? '' );
		}
		return untrailingslashit( $e );
	}

	/** True when the active provider needs a key and none is set. */
	public static function missing_key( $s ) {
		list( $id, $p ) = self::provider( $s );
		return 'filename' !== $p['type'] && 'custom' !== $id && '' === self::key( $s, $id );
	}

	public static function is_supported( $id ) {
		return in_array( get_post_mime_type( $id ), self::SUPPORTED, true );
	}

	public static function get_alt( $id ) {
		return trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * IDs of supported images, optionally only those without alt text.
	 */
	public static function image_ids( $missing_only = true ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => self::SUPPORTED,
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		);
		if ( $missing_only ) {
			$args['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'     => '_wp_attachment_image_alt',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_wp_attachment_image_alt',
					'value'   => '',
					'compare' => '=',
				),
			);
		}
		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Generate (and by default save) alt text for one attachment.
	 *
	 * @param int  $id        Attachment ID.
	 * @param bool $overwrite Replace existing alt text.
	 * @param bool $save      Save to the attachment (false = preview only).
	 * @return string|WP_Error Alt text, or error ('aialt_skipped' when it already has alt text).
	 */
	public static function generate( $id, $overwrite = false, $save = true ) {
		$id = absint( $id );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'aialt_invalid', __( 'Not a media item.', 'ai-alt-text-generator' ) );
		}
		if ( ! self::is_supported( $id ) ) {
			/* translators: %s: mime type */
			return new WP_Error( 'aialt_unsupported', sprintf( __( 'Unsupported file type (%s).', 'ai-alt-text-generator' ), get_post_mime_type( $id ) ) );
		}
		if ( ! $overwrite && '' !== self::get_alt( $id ) ) {
			return new WP_Error( 'aialt_skipped', __( 'Already has alt text.', 'ai-alt-text-generator' ) );
		}

		$s = self::settings();
		list( $pid, $p ) = self::provider( $s );

		$attempts = 1 + max( 0, (int) $s['retries'] );
		for ( $i = 0; $i < $attempts; $i++ ) {
			switch ( $p['type'] ) {
				case 'filename':
					$alt = self::from_filename( $id );
					break;
				case 'anthropic':
					$alt = self::call_anthropic( $id, $s, $pid, $p );
					break;
				default:
					$alt = self::call_openai_compatible( $id, $s, $pid, $p );
			}
			if ( ! is_wp_error( $alt ) ) {
				$alt = self::clean( $alt, (int) $s['max_chars'] );
				if ( '' === $alt ) {
					$alt = new WP_Error( 'aialt_empty', __( 'The AI returned an empty response.', 'ai-alt-text-generator' ) );
				}
			}
			// Retry only failures that may succeed on a second try.
			if ( ! is_wp_error( $alt ) || ! in_array( $alt->get_error_code(), array( 'aialt_empty', 'aialt_http' ), true ) ) {
				break;
			}
		}

		// Optional fallback: use the file name rather than leaving the image without alt text.
		$source = 'ai';
		if ( is_wp_error( $alt ) && ! empty( $s['fallback_filename'] ) && 'filename' !== $p['type']
			&& ! in_array( $alt->get_error_code(), array( 'aialt_nokey', 'aialt_unsupported', 'aialt_auth' ), true ) ) {
			$fallback = self::from_filename( $id );
			if ( ! is_wp_error( $fallback ) ) {
				$alt    = self::clean( $fallback, (int) $s['max_chars'] );
				$source = 'filename';
			}
		}

		if ( is_wp_error( $alt ) ) {
			if ( $save ) {
				update_post_meta( $id, '_aialt_error', $alt->get_error_message() );
			}
			return $alt;
		}

		$alt = (string) apply_filters( 'aialt_generated_alt', $alt, $id );

		if ( $save ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			update_post_meta( $id, '_aialt_generated', time() );
			update_post_meta( $id, '_aialt_source', $source );
			delete_post_meta( $id, '_aialt_error' );
			do_action( 'aialt_alt_saved', $id, $alt );
		}
		return $alt;
	}

	/* ------------------------------------------------------------------ */
	/* Image + prompt                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Base64 payload of the image, resized so its long edge is about $target pixels.
	 * Uses an existing thumbnail size when one fits, and keeps PNG/GIF/WebP in their own
	 * format so transparent backgrounds don't turn black.
	 */
	private static function image_payload( $id, $target = 1024 ) {
		$file = get_attached_file( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return new WP_Error( 'aialt_nofile', __( 'Image file not found on the server.', 'ai-alt-text-generator' ) );
		}
		$target = max( 256, (int) $target );

		// Candidate files: the main file plus every generated size, with their long edge.
		$cands = array();
		$dims  = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$cands[] = array( $file, $dims ? max( $dims[0], $dims[1] ) : PHP_INT_MAX );
		$meta = wp_get_attachment_metadata( $id );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( empty( $size['file'] ) || empty( $size['width'] ) ) {
				continue;
			}
			$p = path_join( dirname( $file ), $size['file'] );
			if ( file_exists( $p ) ) {
				$cands[] = array( $p, max( (int) $size['width'], (int) $size['height'] ) );
			}
		}
		usort(
			$cands,
			function ( $a, $b ) {
				return $a[1] <=> $b[1];
			}
		);
		// Smallest file that is still big enough; otherwise the biggest there is.
		$pick = end( $cands );
		foreach ( $cands as $c ) {
			if ( $c[1] >= $target * 0.9 ) {
				$pick = $c;
				break;
			}
		}

		$path = $pick[0];
		$mime = wp_check_filetype( $path )['type'];
		$tmp  = '';
		$need = $pick[1] > $target * 1.25 || filesize( $path ) > 4 * MB_IN_BYTES || ! in_array( $mime, self::SUPPORTED, true );

		if ( $need ) {
			$editor = wp_get_image_editor( $path );
			if ( ! is_wp_error( $editor ) ) {
				$editor->resize( $target, $target, false );
				$editor->set_quality( 82 );
				$formats = in_array( $mime, self::SUPPORTED, true ) && 'image/gif' !== $mime ? array( $mime, 'image/jpeg' ) : array( 'image/png', 'image/jpeg' );
				foreach ( $formats as $fmt ) {
					$ext   = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' )[ $fmt ] ?? 'jpg';
					$saved = $editor->save( trailingslashit( get_temp_dir() ) . 'aialt-' . wp_generate_password( 10, false ) . '.' . $ext, $fmt );
					if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) ) {
						$path = $tmp = $saved['path'];
						$mime = $fmt;
						break;
					}
				}
			}
		}

		if ( ! in_array( $mime, self::SUPPORTED, true ) ) {
			return new WP_Error( 'aialt_unsupported', __( 'Could not convert the image to a supported format.', 'ai-alt-text-generator' ) );
		}

		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $tmp ) {
			wp_delete_file( $tmp );
		}
		if ( false === $data ) {
			return new WP_Error( 'aialt_read', __( 'Could not read the image file.', 'ai-alt-text-generator' ) );
		}

		return array(
			'media_type' => $mime,
			'data'       => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		);
	}

	private static function prompt( $id, $s ) {
		$max   = (int) $s['max_chars'];
		$lines = array(
			'Write the alt text for this image. It will be used on a website for screen-reader users and image SEO.',
			'Rules:',
			"- Describe the content and purpose of the image concisely: one sentence, at most {$max} characters.",
			'- Do not begin with "Image of", "Picture of", "Photo of" or similar.',
			'- If the image contains important readable text (a sign, headline, product label), include that text.',
			'- For a logo, write the brand name followed by "logo".',
			'- Do not name real people unless the context below gives their name; otherwise describe them generically.',
			'- Write in ' . $s['language'] . '.',
			'- Reply with the alt text only: no quotes, labels or explanations.',
		);

		$ctx  = array();
		$site = get_bloginfo( 'name' );
		$tag  = get_bloginfo( 'description' );
		if ( $site ) {
			$ctx[] = 'Website: ' . $site . ( $tag ? ' (' . $tag . ')' : '' );
		}
		if ( '' !== trim( $s['context'] ) ) {
			$ctx[] = 'About the business: ' . trim( $s['context'] );
		}
		if ( ! empty( $s['use_parent'] ) ) {
			$parent = wp_get_post_parent_id( $id );
			if ( $parent ) {
				$ctx[] = 'Uploaded to the page/post: "' . get_the_title( $parent ) . '"';
			}
		}
		$title = get_the_title( $id );
		if ( $title ) {
			$ctx[] = 'Media title / file name: ' . $title;
		}

		if ( $ctx ) {
			$lines[] = '';
			$lines[] = 'Context (use only where it matches what you see):';
			foreach ( $ctx as $c ) {
				$lines[] = '- ' . $c;
			}
		}

		return (string) apply_filters( 'aialt_prompt', implode( "\n", $lines ), $id, $s );
	}

	/* ------------------------------------------------------------------ */
	/* Providers                                                           */
	/* ------------------------------------------------------------------ */

	private static function no_key_error( $label ) {
		/* translators: %s: provider name */
		return new WP_Error( 'aialt_nokey', sprintf( __( 'Add your %s API key in Settings → AI Alt Text.', 'ai-alt-text-generator' ), $label ) );
	}

	private static function limit_error( $s ) {
		/* translators: %d: token limit */
		return new WP_Error( 'aialt_limit', sprintf( __( 'The model reached the "Max answer tokens" limit (%d) before writing the alt text, usually because it spent the tokens thinking. Set Thinking to "Off" or raise Max answer tokens in Settings → AI Alt Text → Advanced.', 'ai-alt-text-generator' ), (int) $s['max_tokens'] ) );
	}

	/**
	 * POST JSON. When $extras (reasoning switches) are rejected with HTTP 400, retry once
	 * without them, so a model that doesn't support the switch still works.
	 */
	private static function post_json( $url, $headers, $body, $extras, $s, $label ) {
		$send = function ( $payload ) use ( $url, $headers, $s ) {
			return wp_remote_post(
				$url,
				array(
					'timeout' => max( 10, (int) $s['timeout'] ),
					'headers' => $headers,
					'body'    => wp_json_encode( $payload ),
				)
			);
		};
		$res  = $send( $extras ? array_merge( $body, $extras ) : $body );
		$data = self::decode( $res, $label );
		if ( $extras && is_wp_error( $data ) && 400 === (int) ( $data->get_error_data()['status'] ?? 0 ) ) {
			$data = self::decode( $send( $body ), $label );
		}
		return $data;
	}

	private static function call_anthropic( $id, $s, $pid, $p ) {
		$key = self::key( $s, $pid );
		if ( '' === $key ) {
			return self::no_key_error( $p['label'] );
		}
		$img = self::image_payload( $id, $s['image_size'] );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		$body = array(
			'model'      => self::model( $s, $pid ),
			'max_tokens' => max( 100, (int) $s['max_tokens'] ),
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'   => 'image',
							'source' => array(
								'type'       => 'base64',
								'media_type' => $img['media_type'],
								'data'       => $img['data'],
							),
						),
						array(
							'type' => 'text',
							'text' => self::prompt( $id, $s ),
						),
					),
				),
			),
		);
		$body   = apply_filters( 'aialt_request_body', $body, $pid, $id );
		$extras = 'off' === $s['thinking'] ? (array) ( $p['no_thinking'] ?? array() ) : array();

		$base = self::endpoint( $s, $pid );
		$url  = preg_match( '#/messages$#', $base ) ? $base : $base . '/v1/messages';
		$data = self::post_json(
			$url,
			array(
				'x-api-key'         => $key,
				'anthropic-version' => '2023-06-01',
				'content-type'      => 'application/json',
			),
			$body,
			$extras,
			$s,
			$p['label']
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$text = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= $block['text'];
			}
		}
		if ( '' === trim( $text ) ) {
			$stop = (string) ( $data['stop_reason'] ?? '' );
			if ( 'max_tokens' === $stop ) {
				return self::limit_error( $s );
			}
			if ( 'refusal' === $stop ) {
				return new WP_Error( 'aialt_refused', __( 'Claude declined to describe this image.', 'ai-alt-text-generator' ) );
			}
			/* translators: %s: stop reason */
			return new WP_Error( 'aialt_empty', sprintf( __( 'The AI returned an empty response (stop reason: %s).', 'ai-alt-text-generator' ), $stop ? $stop : 'none' ) );
		}
		return $text;
	}

	/**
	 * OpenAI and every OpenAI-compatible Chat Completions API
	 * (OpenRouter, Gemini, DeepSeek, Z.ai, Zhipu, custom).
	 */
	private static function call_openai_compatible( $id, $s, $pid, $p ) {
		$key = self::key( $s, $pid );
		if ( '' === $key && 'custom' !== $pid ) {
			return self::no_key_error( $p['label'] );
		}
		$base = self::endpoint( $s, $pid );
		if ( '' === $base ) {
			return new WP_Error( 'aialt_nokey', __( 'Set the API endpoint for this provider in Settings → AI Alt Text.', 'ai-alt-text-generator' ) );
		}
		$model = self::model( $s, $pid );
		if ( '' === $model ) {
			return new WP_Error( 'aialt_nokey', __( 'Set a model name in Settings → AI Alt Text.', 'ai-alt-text-generator' ) );
		}

		$img = self::image_payload( $id, $s['image_size'] );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		$image_part = array( 'url' => 'data:' . $img['media_type'] . ';base64,' . $img['data'] );
		if ( 'openai' === $pid ) {
			$image_part['detail'] = 'low';
		}

		$body = array(
			'model'    => $model,
			'messages' => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'text',
							'text' => self::prompt( $id, $s ),
						),
						array(
							'type'      => 'image_url',
							'image_url' => $image_part,
						),
					),
				),
			),
		);
		// OpenAI's newer models only accept max_completion_tokens; most compatible APIs expect max_tokens.
		$body[ 'openai' === $pid ? 'max_completion_tokens' : 'max_tokens' ] = max( 100, (int) $s['max_tokens'] );
		$body   = apply_filters( 'aialt_request_body', $body, $pid, $id );
		$extras = 'off' === $s['thinking'] ? (array) ( $p['no_thinking'] ?? array() ) : array();

		$headers = array( 'Content-Type' => 'application/json' );
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		if ( 'openrouter' === $pid ) {
			$headers['HTTP-Referer'] = home_url( '/' );
			$headers['X-Title']      = get_bloginfo( 'name' ) . ' (AI Alt Text Generator)';
		}

		$url  = preg_match( '#/chat/completions$#', $base ) ? $base : $base . '/chat/completions';
		$data = self::post_json( $url, $headers, $body, $extras, $s, $p['label'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$choice  = $data['choices'][0] ?? array();
		$message = $choice['message'] ?? array();
		$content = $message['content'] ?? '';
		if ( is_array( $content ) ) { // Some APIs return content parts.
			$text = '';
			foreach ( $content as $part ) {
				$text .= is_array( $part ) ? (string) ( $part['text'] ?? '' ) : (string) $part;
			}
			$content = $text;
		}
		if ( '' === trim( (string) $content ) ) {
			$finish = (string) ( $choice['finish_reason'] ?? '' );
			if ( ! empty( $message['refusal'] ) ) {
				/* translators: %s: refusal text from the model */
				return new WP_Error( 'aialt_refused', sprintf( __( 'The model declined: %s', 'ai-alt-text-generator' ), $message['refusal'] ) );
			}
			if ( 'length' === $finish ) {
				return self::limit_error( $s );
			}
			if ( in_array( $finish, array( 'content_filter', 'safety', 'sensitive' ), true ) ) {
				return new WP_Error( 'aialt_refused', __( "The provider's safety filter blocked this image.", 'ai-alt-text-generator' ) );
			}
			/* translators: %s: finish reason */
			return new WP_Error( 'aialt_empty', sprintf( __( 'The AI returned an empty response (finish reason: %s).', 'ai-alt-text-generator' ), $finish ? $finish : 'none' ) );
		}
		return (string) $content;
	}

	private static function decode( $res, $label ) {
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'aialt_http', sprintf( '%s: %s', $label, $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? ( $data[0]['error']['message'] ?? ( is_string( $data['error'] ?? null ) ? $data['error'] : ( $data['message'] ?? wp_remote_retrieve_response_message( $res ) ) ) );
			$err = in_array( $code, array( 401, 403 ), true ) ? 'aialt_auth' : ( $code >= 500 ? 'aialt_http' : 'aialt_api' );
			return new WP_Error( $err, sprintf( '%s API error (%d): %s', $label, $code, $msg ), array( 'status' => $code ) );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'aialt_http', sprintf( '%s returned an unreadable response.', $label ) );
		}
		if ( isset( $data['error'] ) ) { // Some gateways return errors with HTTP 200.
			$msg = is_array( $data['error'] ) ? ( $data['error']['message'] ?? wp_json_encode( $data['error'] ) ) : (string) $data['error'];
			return new WP_Error( 'aialt_api', sprintf( '%s API error: %s', $label, $msg ) );
		}
		return $data;
	}

	/**
	 * Free fallback: turn "red-bike_on-beach-1024x768.jpg" into "Red bike on beach".
	 */
	public static function from_filename( $id ) {
		$file = get_attached_file( $id );
		$name = $file ? pathinfo( $file, PATHINFO_FILENAME ) : get_the_title( $id );
		$name = preg_replace( array( '/-scaled$/i', '/-\d+x\d+$/', '/-e\d{10,}$/', '/-\d{1,2}$/' ), '', $name );
		$name = preg_replace( '/^(img|dsc|dscn|dcim|pxl|mvimg|photo|image|screenshot)[_\- ]?\d*/i', '', $name );
		$name = preg_replace( '/[_\-\.\+]+/', ' ', $name );
		$name = preg_replace( '/\b\d{5,}\b/', '', $name );
		$name = trim( preg_replace( '/\s+/', ' ', $name ) );
		if ( '' === $name ) {
			return new WP_Error( 'aialt_filename', __( 'The file name has no usable words.', 'ai-alt-text-generator' ) );
		}
		$name = mb_strtolower( $name );
		return mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 );
	}

	/**
	 * Tidy the model's reply into a single clean alt string.
	 */
	public static function clean( $text, $max = 125 ) {
		$t = preg_replace( '/<think>.*?<\/think>/is', '', (string) $text ); // Reasoning models.
		$t = wp_strip_all_tags( $t );
		$t = trim( preg_replace( '/\s+/u', ' ', $t ) );
		$t = preg_replace( '/^alt[\s\-]?text\s*:\s*/i', '', $t );
		$t = preg_replace( '/^["\'“”‘’`]+|["\'“”‘’`]+$/u', '', $t );
		$t = preg_replace( '/^(an?\s+)?(image|picture|photo|photograph)\s+(of|showing)\s+/i', '', $t );
		$t = trim( $t );
		if ( '' === $t ) {
			return '';
		}
		$t = mb_strtoupper( mb_substr( $t, 0, 1 ) ) . mb_substr( $t, 1 );

		// Allow a little slack, then cut at a word boundary.
		if ( $max > 0 && mb_strlen( $t ) > $max + 25 ) {
			$cut = mb_substr( $t, 0, $max );
			$sp  = mb_strrpos( $cut, ' ' );
			if ( false !== $sp && $sp > $max * 0.6 ) {
				$cut = mb_substr( $cut, 0, $sp );
			}
			$t = rtrim( $cut, " ,;:-–—" );
		}
		return $t;
	}
}
