<?php
/**
 * Alt text generation: image preparation, AI calls, clean-up and saving.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIALT_Generator {

	const OPTION    = 'aialt_settings';
	const SUPPORTED = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	public static function defaults() {
		return array(
			'provider'        => 'anthropic', // anthropic | openai | filename
			'anthropic_key'   => '',
			'anthropic_model' => 'claude-haiku-5-5',
			'openai_key'      => '',
			'openai_model'    => 'gpt-4o-mini',
			'auto_mode'       => 'background', // off | background | immediate
			'language'        => 'English',
			'max_chars'       => 125,
			'context'         => '',
			'use_parent'      => 1,
		);
	}

	public static function settings() {
		$s = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		if ( defined( 'AIALT_ANTHROPIC_KEY' ) && AIALT_ANTHROPIC_KEY ) {
			$s['anthropic_key'] = AIALT_ANTHROPIC_KEY;
		}
		if ( defined( 'AIALT_OPENAI_KEY' ) && AIALT_OPENAI_KEY ) {
			$s['openai_key'] = AIALT_OPENAI_KEY;
		}
		return $s;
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
		switch ( $s['provider'] ) {
			case 'openai':
				$alt = self::call_openai( $id, $s );
				break;
			case 'filename':
				$alt = self::from_filename( $id );
				break;
			default:
				$alt = self::call_anthropic( $id, $s );
		}

		if ( ! is_wp_error( $alt ) ) {
			$alt = self::clean( $alt, (int) $s['max_chars'] );
			if ( '' === $alt ) {
				$alt = new WP_Error( 'aialt_empty', __( 'The AI returned an empty response.', 'ai-alt-text-generator' ) );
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
			delete_post_meta( $id, '_aialt_error' );
			do_action( 'aialt_alt_saved', $id, $alt );
		}
		return $alt;
	}

	/* ------------------------------------------------------------------ */
	/* Image + prompt                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Base64 payload of a reasonably small version of the image.
	 */
	private static function image_payload( $id ) {
		$file = get_attached_file( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return new WP_Error( 'aialt_nofile', __( 'Image file not found on the server.', 'ai-alt-text-generator' ) );
		}

		// Prefer an existing ~1024px size to keep requests small and cheap.
		$path = $file;
		$meta = wp_get_attachment_metadata( $id );
		foreach ( array( 'large', 'medium_large' ) as $size ) {
			if ( ! empty( $meta['sizes'][ $size ]['file'] ) ) {
				$candidate = path_join( dirname( $file ), $meta['sizes'][ $size ]['file'] );
				if ( file_exists( $candidate ) ) {
					$path = $candidate;
					break;
				}
			}
		}

		$tmp  = '';
		$mime = wp_check_filetype( $path )['type'];
		$dims = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$big  = filesize( $path ) > 3 * MB_IN_BYTES || ( $dims && max( $dims[0], $dims[1] ) > 1568 );

		if ( $big || ! in_array( $mime, self::SUPPORTED, true ) ) {
			$editor = wp_get_image_editor( $path );
			if ( ! is_wp_error( $editor ) ) {
				$editor->resize( 1024, 1024, false );
				$editor->set_quality( 82 );
				$saved = $editor->save( trailingslashit( get_temp_dir() ) . 'aialt-' . wp_generate_password( 10, false ) . '.jpg', 'image/jpeg' );
				if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) ) {
					$path = $tmp = $saved['path'];
					$mime = 'image/jpeg';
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

	private static function call_anthropic( $id, $s ) {
		if ( empty( $s['anthropic_key'] ) ) {
			return new WP_Error( 'aialt_nokey', __( 'Add your Anthropic API key in Settings → AI Alt Text.', 'ai-alt-text-generator' ) );
		}
		$img = self::image_payload( $id );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		$res = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => 60,
				'headers' => array(
					'x-api-key'         => $s['anthropic_key'],
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => $s['anthropic_model'],
						'max_tokens' => 300,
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
					)
				),
			)
		);

		$data = self::decode( $res, 'Anthropic' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$text = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= $block['text'];
			}
		}
		return $text;
	}

	private static function call_openai( $id, $s ) {
		if ( empty( $s['openai_key'] ) ) {
			return new WP_Error( 'aialt_nokey', __( 'Add your OpenAI API key in Settings → AI Alt Text.', 'ai-alt-text-generator' ) );
		}
		$img = self::image_payload( $id );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		$res = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $s['openai_key'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'                 => $s['openai_model'],
						'max_completion_tokens' => 500,
						'messages'              => array(
							array(
								'role'    => 'user',
								'content' => array(
									array(
										'type' => 'text',
										'text' => self::prompt( $id, $s ),
									),
									array(
										'type'      => 'image_url',
										'image_url' => array(
											'url'    => 'data:' . $img['media_type'] . ';base64,' . $img['data'],
											'detail' => 'low',
										),
									),
								),
							),
						),
					)
				),
			)
		);

		$data = self::decode( $res, 'OpenAI' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return (string) ( $data['choices'][0]['message']['content'] ?? '' );
	}

	private static function decode( $res, $label ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? wp_remote_retrieve_response_message( $res );
			return new WP_Error( 'aialt_api', sprintf( '%s API error (%d): %s', $label, $code, $msg ), array( 'status' => $code ) );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'aialt_api', sprintf( '%s returned an unreadable response.', $label ) );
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
		$t = wp_strip_all_tags( (string) $text );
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
