<?php
/**
 * Challenge generation, rendering data and verification.
 *
 * @package Secure_Image_Sequence_Captcha
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SISC_Challenge_Service {
	const CONTEXT_COMMENTS = 'comments';
	const CONTEXT_LOGIN    = 'login';
	const CONTEXT_REGISTER = 'register';
	const MAX_IMAGE_BYTES  = 5242880;
	const MAX_IMAGE_PIXELS = 4194304;
	const MAX_IMAGE_SIDE   = 4096;

	/** @var array<string,mixed> */
	private $options;

	/** @var SISC_Security */
	private $security;

	/**
	 * @param array<string,mixed> $options  Plugin options.
	 * @param SISC_Security       $security Security service.
	 */
	public function __construct( array $options, SISC_Security $security ) {
		$this->options  = $options;
		$this->security = $security;
	}

	/**
	 * Creates a new challenge.
	 *
	 * @param string $context   Form context.
	 * @param int    $object_id Post/object ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create( $context, $object_id = 0 ) {
		if ( ! $this->valid_context( $context ) ) {
			return new WP_Error( 'sisc_bad_context', __( 'Invalid CAPTCHA context.', 'secure-image-sequence-captcha' ) );
		}

		if ( $this->request_rate_limited( 'generate_' . $context, 20, 100, 5 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'sisc_generation_limited', __( 'Too many CAPTCHA requests. Please wait and reload.', 'secure-image-sequence-captcha' ) );
		}

		$session_hash = $this->security->session_hash();
		if ( '' === $session_hash ) {
			return new WP_Error( 'sisc_no_session', __( 'A secure CAPTCHA session could not be created. Enable cookies and reload.', 'secure-image-sequence-captcha' ) );
		}

		$candidates = $this->load_candidates();
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}
		if ( count( $candidates ) < SISC_TOTAL_IMAGES ) {
			return new WP_Error( 'sisc_not_enough_images', __( 'There are not enough valid CAPTCHA images.', 'secure-image-sequence-captcha' ) );
		}

		$this->secure_shuffle( $candidates );
		$selected = array_slice( $candidates, 0, SISC_TOTAL_IMAGES );
		$correct  = array_slice( $selected, 0, SISC_SEQUENCE_LENGTH );

		try {
			$key = bin2hex( random_bytes( 24 ) );
		} catch ( Exception $exception ) {
			return new WP_Error( 'sisc_random_failure', __( 'Secure random generation failed.', 'secure-image-sequence-captcha' ) );
		}

		$created      = time();
		$image_map    = array();
		$correct_ids  = array();
		$public_images = array();

		foreach ( $selected as $index => $candidate ) {
			try {
				$temp_id = bin2hex( random_bytes( 16 ) );
				$seed    = bin2hex( random_bytes( 16 ) );
			} catch ( Exception $exception ) {
				return new WP_Error( 'sisc_random_failure', __( 'Secure random generation failed.', 'secure-image-sequence-captcha' ) );
			}

			$image_map[ $temp_id ] = array(
				'path'  => $candidate['path'],
				'label' => $candidate['label'],
				'mime'  => isset( $candidate['mime'] ) ? $candidate['mime'] : 'image/png',
				'seed'  => $seed,
			);
			$candidate['_temp_id'] = $temp_id;
			$selected[ $index ]    = $candidate;
		}

		// The correct items are the first sequence-length entries before display shuffling.
		$correct_ids = wp_list_pluck( array_slice( $selected, 0, SISC_SEQUENCE_LENGTH ), '_temp_id' );

		$solution = implode( ',', $correct_ids );
		$data     = array(
			'created'       => $created,
			'context'       => $context,
			'object_id'     => (int) $object_id,
			'session_hash'  => $session_hash,
			'solution_hmac' => $this->security->solution_hmac( $key, $solution ),
			'images'        => $image_map,
		);

		set_transient( SISC_CHALLENGE_PREFIX . $key, $data, SISC_CHALLENGE_TTL );
		$token = $this->security->challenge_token( $key, $session_hash, $created, $context, (int) $object_id );

		$display = $selected;
		$this->secure_shuffle( $display );
		foreach ( $display as $position => $candidate ) {
			$image_url = add_query_arg(
				array(
					'action' => 'sisc_image',
					'key'    => $key,
					'id'     => $candidate['_temp_id'],
					'token'  => $token,
				),
				admin_url( 'admin-ajax.php' )
			);
			$public_images[] = array(
				'id'       => $candidate['_temp_id'],
				'url'      => $image_url,
				'alt'      => sprintf( __( 'CAPTCHA option %d', 'secure-image-sequence-captcha' ), $position + 1 ),
				'position' => $position + 1,
			);
		}

		$labels = wp_list_pluck( $correct, 'label' );
		return array(
			'key'       => $key,
			'token'     => $token,
			'context'   => $context,
			'object_id' => (int) $object_id,
			'question'  => sprintf(
				/* translators: %s: comma-separated image labels. */
				__( 'Select these images in order: %s', 'secure-image-sequence-captcha' ),
				implode( ' → ', array_map( 'sanitize_text_field', $labels ) )
			),
			'images'    => $public_images,
		);
	}

	/**
	 * Validates and consumes a challenge. A valid token is required before the
	 * atomic consumed marker is written. Every accepted validation attempt then
	 * consumes the challenge, including an incorrect answer.
	 *
	 * @param string              $context   Expected context.
	 * @param int                 $object_id Expected object ID.
	 * @param array<string,mixed> $input     Submitted fields.
	 * @return true|WP_Error
	 */
	public function validate( $context, $object_id, array $input ) {
		if ( $this->request_rate_limited( 'validate_' . $context, 30, 100, 5 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'sisc_validation_limited', __( 'Too many CAPTCHA attempts. Please wait.', 'secure-image-sequence-captcha' ) );
		}

		$key       = isset( $input['key'] ) ? sanitize_key( $input['key'] ) : '';
		$token     = isset( $input['token'] ) ? sanitize_key( $input['token'] ) : '';
		$sequence  = isset( $input['sequence'] ) ? sanitize_text_field( wp_unslash( $input['sequence'] ) ) : '';
		$honeypot  = isset( $input['website'] ) ? trim( sanitize_text_field( wp_unslash( $input['website'] ) ) ) : '';

		if ( '' !== $honeypot ) {
			return new WP_Error( 'sisc_bot_detected', __( 'Automated submission detected.', 'secure-image-sequence-captcha' ) );
		}
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $key ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return new WP_Error( 'sisc_invalid_challenge', __( 'Invalid CAPTCHA challenge.', 'secure-image-sequence-captcha' ) );
		}

		$data = get_transient( SISC_CHALLENGE_PREFIX . $key );
		if ( ! is_array( $data ) || empty( $data['solution_hmac'] ) || empty( $data['session_hash'] ) ) {
			return new WP_Error( 'sisc_expired', __( 'The CAPTCHA expired. Reload the page and try again.', 'secure-image-sequence-captcha' ) );
		}

		$session_hash = $this->security->session_hash();
		if ( '' === $session_hash || ! hash_equals( (string) $data['session_hash'], $session_hash ) ) {
			return new WP_Error( 'sisc_session_mismatch', __( 'The CAPTCHA session does not match.', 'secure-image-sequence-captcha' ) );
		}
		if ( $context !== $data['context'] || (int) $object_id !== (int) $data['object_id'] ) {
			return new WP_Error( 'sisc_context_mismatch', __( 'The CAPTCHA was created for another form.', 'secure-image-sequence-captcha' ) );
		}
		if ( ! $this->security->verify_challenge_token( $token, $key, $session_hash, (int) $data['created'], $context, (int) $object_id ) ) {
			return new WP_Error( 'sisc_token_failure', __( 'CAPTCHA security token verification failed.', 'secure-image-sequence-captcha' ) );
		}

		if ( time() - (int) $data['created'] < SISC_MIN_SOLVE_TIME ) {
			return new WP_Error( 'sisc_too_fast', __( 'The form was submitted too quickly. Reload and try again.', 'secure-image-sequence-captcha' ) );
		}

		if ( ! $this->security->consume_once( $key ) ) {
			return new WP_Error( 'sisc_replay', __( 'This CAPTCHA has already been used.', 'secure-image-sequence-captcha' ) );
		}
		delete_transient( SISC_CHALLENGE_PREFIX . $key );

		$ids_pattern = '[a-f0-9]{32}';
		if ( ! preg_match( '/^' . $ids_pattern . '(,' . $ids_pattern . '){' . ( SISC_SEQUENCE_LENGTH - 1 ) . '}$/', $sequence ) ) {
			return new WP_Error( 'sisc_bad_sequence', __( 'Select the required number of images.', 'secure-image-sequence-captcha' ) );
		}
		$ids = explode( ',', $sequence );
		if ( count( array_unique( $ids ) ) !== SISC_SEQUENCE_LENGTH ) {
			return new WP_Error( 'sisc_duplicate_selection', __( 'Each image can only be selected once.', 'secure-image-sequence-captcha' ) );
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $data['images'][ $id ] ) ) {
				return new WP_Error( 'sisc_unknown_image', __( 'The CAPTCHA selection contains an unknown image.', 'secure-image-sequence-captcha' ) );
			}
		}

		if ( ! $this->security->verify_solution_hmac( (string) $data['solution_hmac'], $key, $sequence ) ) {
			return new WP_Error( 'sisc_incorrect', __( 'Incorrect image sequence. Reload the page for a new challenge.', 'secure-image-sequence-captcha' ) );
		}

		return true;
	}

	/**
	 * Streams an opaque, challenge-bound image. When GD is present, the source
	 * receives deterministic per-challenge rotation, background and noise so
	 * static file hashes cannot directly solve bundled image sets.
	 *
	 * @return void
	 */
	public function serve_image() {
		$key   = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : '';
		$id    = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$token = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';

		if ( ! preg_match( '/^[a-f0-9]{48}$/', $key ) || ! preg_match( '/^[a-f0-9]{32}$/', $id ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			status_header( 400 );
			exit;
		}
		if ( $this->request_rate_limited( 'image', 120, 600, MINUTE_IN_SECONDS ) ) {
			status_header( 429 );
			exit;
		}

		$data = get_transient( SISC_CHALLENGE_PREFIX . $key );
		if ( ! is_array( $data ) || empty( $data['images'][ $id ] ) ) {
			status_header( 404 );
			exit;
		}
		$session_hash = $this->security->session_hash();
		if ( '' === $session_hash || ! hash_equals( (string) $data['session_hash'], $session_hash ) ) {
			status_header( 403 );
			exit;
		}
		if ( ! $this->security->verify_challenge_token( $token, $key, $session_hash, (int) $data['created'], (string) $data['context'], (int) $data['object_id'] ) ) {
			status_header( 403 );
			exit;
		}

		$image = $data['images'][ $id ];
		$path  = isset( $image['path'] ) ? (string) $image['path'] : '';
		$info  = $this->inspect_image_file( $path );
		if ( false === $info ) {
			status_header( 404 );
			exit;
		}
		$path = $info['path'];
		$mime = $info['mime'];

		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Cross-Origin-Resource-Policy: same-origin' );
		header( 'Content-Disposition: inline; filename="captcha-image"' );

		$bytes = file_get_contents( $path );
		if ( false === $bytes ) {
			status_header( 500 );
			exit;
		}

		if ( function_exists( 'imagecreatefromstring' ) && function_exists( 'imagepng' ) ) {
			$source = @imagecreatefromstring( $bytes );
			if ( false !== $source ) {
				ob_start();
				$rendered = $this->output_transformed_png( $source, (string) $image['seed'] );
				$output   = ob_get_clean();
				imagedestroy( $source );
				if ( $rendered && is_string( $output ) && '' !== $output ) {
					header( 'Content-Type: image/png' );
					echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary response.
					exit;
				}
			}
		}

		$bytes    = $this->mutate_image_bytes( $bytes, (string) $image['seed'], $mime );
		header( 'Content-Type: ' . $mime );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary response.
		exit;
	}

	/**
	 * Alters the encoded byte stream without changing its visible content. This
	 * prevents exact static-file hash matching when GD is unavailable.
	 *
	 * @param string $bytes Encoded image.
	 * @param string $seed  Per-challenge seed.
	 * @param string $mime  MIME type.
	 * @return string
	 */
	private function mutate_image_bytes( $bytes, $seed, $mime ) {
		$tag = substr( hash( 'sha256', $seed, true ), 0, 16 );
		if ( 'image/png' === $mime && 0 === strpos( $bytes, "\x89PNG\r\n\x1a\n" ) ) {
			$type = 'tEXt';
			$data = "sisc\0" . bin2hex( $tag );
			$crc  = crc32( $type . $data );
			$chunk = pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', $crc & 0xFFFFFFFF );
			$iend = strrpos( $bytes, 'IEND' );
			if ( false !== $iend && $iend >= 4 ) {
				return substr( $bytes, 0, $iend - 4 ) . $chunk . substr( $bytes, $iend - 4 );
			}
		}
		if ( 'image/jpeg' === $mime && 0 === strpos( $bytes, "\xFF\xD8" ) ) {
			$comment = 'sisc-' . bin2hex( $tag );
			return substr( $bytes, 0, 2 ) . "\xFF\xFE" . pack( 'n', strlen( $comment ) + 2 ) . $comment . substr( $bytes, 2 );
		}
		if ( 'image/gif' === $mime && ( 0 === strpos( $bytes, 'GIF87a' ) || 0 === strpos( $bytes, 'GIF89a' ) ) ) {
			$comment = 'sisc-' . bin2hex( $tag );
			$extension = "\x21\xFE" . chr( strlen( $comment ) ) . $comment . "\x00";
			$trailer = strrpos( $bytes, ';' );
			return false !== $trailer ? substr( $bytes, 0, $trailer ) . $extension . substr( $bytes, $trailer ) : $bytes . $extension;
		}
		// Valid image decoders ignore trailing data for common WebP/AVIF containers.
		return $bytes . 'SISC' . $tag;
	}

	/**
	 * @param resource|GdImage $source Source image.
	 * @param string           $seed   Hex seed.
	 * @return bool
	 */
	private function output_transformed_png( $source, $seed ) {
		$size   = 104;
		$canvas = imagecreatetruecolor( $size, $size );
		if ( false === $canvas ) {
			return false;
		}
		$rgb    = $this->seed_bytes( $seed );
		$bg     = imagecolorallocate( $canvas, 225 + ( $rgb[0] % 25 ), 225 + ( $rgb[1] % 25 ), 225 + ( $rgb[2] % 25 ) );
		imagefilledrectangle( $canvas, 0, 0, $size, $size, $bg );

		$sw    = imagesx( $source );
		$sh    = imagesy( $source );
		$scale = min( 78 / max( 1, $sw ), 78 / max( 1, $sh ) );
		$dw    = max( 1, (int) floor( $sw * $scale ) );
		$dh    = max( 1, (int) floor( $sh * $scale ) );
		$tmp   = imagecreatetruecolor( $dw, $dh );
		if ( false === $tmp ) {
			imagedestroy( $canvas );
			return false;
		}
		$transparent = imagecolorallocatealpha( $tmp, 255, 255, 255, 127 );
		imagefill( $tmp, 0, 0, $transparent );
		imagesavealpha( $tmp, true );
		imagecopyresampled( $tmp, $source, 0, 0, 0, 0, $dw, $dh, $sw, $sh );
		$angle   = ( $rgb[3] % 17 ) - 8;
		$rotated = imagerotate( $tmp, $angle, $transparent );
		if ( false === $rotated ) {
			imagedestroy( $tmp );
			imagedestroy( $canvas );
			return false;
		}
		imagesavealpha( $rotated, true );
		$x = (int) floor( ( $size - imagesx( $rotated ) ) / 2 );
		$y = (int) floor( ( $size - imagesy( $rotated ) ) / 2 );
		imagecopy( $canvas, $rotated, $x, $y, 0, 0, imagesx( $rotated ), imagesy( $rotated ) );

		for ( $i = 0; $i < 18; $i++ ) {
			$r = $rgb[ ( 4 + $i ) % count( $rgb ) ];
			$color = imagecolorallocatealpha( $canvas, $r, $rgb[ ( 7 + $i ) % count( $rgb ) ], $rgb[ ( 11 + $i ) % count( $rgb ) ], 85 );
			imagesetpixel( $canvas, ( $r * 13 + $i * 7 ) % $size, ( $r * 17 + $i * 11 ) % $size, $color );
		}
		$line = imagecolorallocatealpha( $canvas, $rgb[4], $rgb[5], $rgb[6], 105 );
		imageline( $canvas, $rgb[7] % 30, $rgb[8] % $size, 74 + ( $rgb[9] % 30 ), $rgb[10] % $size, $line );

		$written = imagepng( $canvas, null, 7 );
		imagedestroy( $tmp );
		imagedestroy( $rotated );
		imagedestroy( $canvas );
		return $written;
	}

	/**
	 * @param string $seed Hex seed.
	 * @return array<int,int>
	 */
	private function seed_bytes( $seed ) {
		$binary = hash( 'sha256', $seed, true );
		return array_values( unpack( 'C*', $binary ) );
	}

	/**
	 * @param string $path Image path.
	 * @return bool
	 */
	private function safe_image_path( $path ) {
		$real = realpath( $path );
		if ( false === $real ) {
			return false;
		}
		$plugin_root = realpath( SISC_PLUGIN_DIR );
		$uploads     = wp_get_upload_dir();
		$upload_root = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if ( $plugin_root && 0 === strpos( $real, $plugin_root . DIRECTORY_SEPARATOR ) ) {
			return true;
		}
		return $upload_root && 0 === strpos( $real, $upload_root . DIRECTORY_SEPARATOR );
	}

	/**
	 * Verifies the real file type and bounds decoded memory use before GD sees it.
	 *
	 * @param string $path Candidate image path.
	 * @return array{path:string,mime:string}|false
	 */
	private function inspect_image_file( $path ) {
		$real = realpath( $path );
		if ( false === $real || ! $this->safe_image_path( $real ) || ! is_readable( $real ) ) {
			return false;
		}
		$bytes = filesize( $real );
		if ( false === $bytes || $bytes < 1 || $bytes > self::MAX_IMAGE_BYTES ) {
			return false;
		}

		$dimensions = function_exists( 'wp_getimagesize' ) ? @wp_getimagesize( $real ) : @getimagesize( $real );
		if ( ! is_array( $dimensions ) || empty( $dimensions[0] ) || empty( $dimensions[1] ) || empty( $dimensions['mime'] ) ) {
			return false;
		}
		$width         = (int) $dimensions[0];
		$height        = (int) $dimensions[1];
		$mime          = (string) $dimensions['mime'];
		$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' );
		if ( ! in_array( $mime, $allowed_mimes, true ) || $width > self::MAX_IMAGE_SIDE || $height > self::MAX_IMAGE_SIDE ) {
			return false;
		}
		if ( $height > 0 && $width > intdiv( self::MAX_IMAGE_PIXELS, $height ) ) {
			return false;
		}

		return array( 'path' => $real, 'mime' => $mime );
	}

	/**
	 * @return array<int,array{path:string,label:string}>|WP_Error
	 */
	private function load_candidates() {
		$source = isset( $this->options['image_source'] ) ? $this->options['image_source'] : 'predefined';
		if ( 'custom' === $source ) {
			$custom = $this->load_custom_candidates();
			if ( ! is_wp_error( $custom ) && count( $custom ) >= SISC_TOTAL_IMAGES ) {
				return $custom;
			}
		}
		return $this->load_predefined_candidates();
	}

	/**
	 * @return array<int,array{path:string,label:string}>|WP_Error
	 */
	private function load_predefined_candidates() {
		$manifest_file = SISC_PLUGIN_DIR . 'images/manifest.php';
		if ( ! is_readable( $manifest_file ) ) {
			return new WP_Error( 'sisc_manifest_missing', __( 'The predefined image manifest is missing.', 'secure-image-sequence-captcha' ) );
		}
		$sets = include $manifest_file;
		if ( ! is_array( $sets ) || empty( $sets ) ) {
			return new WP_Error( 'sisc_manifest_invalid', __( 'The predefined image manifest is invalid.', 'secure-image-sequence-captcha' ) );
		}
		$valid_sets = array();
		foreach ( $sets as $set ) {
			$valid = array();
			foreach ( (array) $set as $item ) {
				$path = isset( $item['file'] ) ? SISC_PLUGIN_DIR . 'images/' . ltrim( $item['file'], '/\\' ) : '';
				if ( is_readable( $path ) && ! empty( $item['label'] ) ) {
					$valid[] = array( 'path' => $path, 'label' => $this->translate_predefined_label( $item['label'] ), 'mime' => 'image/png' );
				}
			}
			if ( count( $valid ) >= SISC_TOTAL_IMAGES ) {
				$valid_sets[] = $valid;
			}
		}
		if ( empty( $valid_sets ) ) {
			return new WP_Error( 'sisc_no_predefined_set', __( 'No valid predefined image set is available.', 'secure-image-sequence-captcha' ) );
		}
		return $valid_sets[ random_int( 0, count( $valid_sets ) - 1 ) ];
	}

	/**
	 * Translates the fixed labels used by bundled image sets. Custom Media
	 * Library labels remain under the site owner's control.
	 *
	 * @param string $label Canonical English label from the manifest.
	 * @return string
	 */
	private function translate_predefined_label( $label ) {
		$labels = array(
			'cat'          => __( 'cat', 'secure-image-sequence-captcha' ),
			'dog'          => __( 'dog', 'secure-image-sequence-captcha' ),
			'rabbit'       => __( 'rabbit', 'secure-image-sequence-captcha' ),
			'elephant'     => __( 'elephant', 'secure-image-sequence-captcha' ),
			'lion'         => __( 'lion', 'secure-image-sequence-captcha' ),
			'bear'         => __( 'bear', 'secure-image-sequence-captcha' ),
			'fox'          => __( 'fox', 'secure-image-sequence-captcha' ),
			'owl'          => __( 'owl', 'secure-image-sequence-captcha' ),
			'turtle'       => __( 'turtle', 'secure-image-sequence-captcha' ),
			'zebra'        => __( 'zebra', 'secure-image-sequence-captcha' ),
			'apple'        => __( 'apple', 'secure-image-sequence-captcha' ),
			'banana'       => __( 'banana', 'secure-image-sequence-captcha' ),
			'cherry'       => __( 'cherry', 'secure-image-sequence-captcha' ),
			'grapes'       => __( 'grapes', 'secure-image-sequence-captcha' ),
			'kiwi'         => __( 'kiwi', 'secure-image-sequence-captcha' ),
			'orange'       => __( 'orange', 'secure-image-sequence-captcha' ),
			'pear'         => __( 'pear', 'secure-image-sequence-captcha' ),
			'pineapple'    => __( 'pineapple', 'secure-image-sequence-captcha' ),
			'strawberry'   => __( 'strawberry', 'secure-image-sequence-captcha' ),
			'watermelon'   => __( 'watermelon', 'secure-image-sequence-captcha' ),
			'backpack'     => __( 'backpack', 'secure-image-sequence-captcha' ),
			'book'         => __( 'book', 'secure-image-sequence-captcha' ),
			'camera'       => __( 'camera', 'secure-image-sequence-captcha' ),
			'cup'          => __( 'cup', 'secure-image-sequence-captcha' ),
			'headphones'   => __( 'headphones', 'secure-image-sequence-captcha' ),
			'keys'         => __( 'keys', 'secure-image-sequence-captcha' ),
			'desk lamp'    => __( 'desk lamp', 'secure-image-sequence-captcha' ),
			'scissors'     => __( 'scissors', 'secure-image-sequence-captcha' ),
			'alarm clock'  => __( 'alarm clock', 'secure-image-sequence-captcha' ),
			'umbrella'     => __( 'umbrella', 'secure-image-sequence-captcha' ),
			'bicycle'      => __( 'bicycle', 'secure-image-sequence-captcha' ),
			'bus'          => __( 'bus', 'secure-image-sequence-captcha' ),
			'car'          => __( 'car', 'secure-image-sequence-captcha' ),
			'fire truck'   => __( 'fire truck', 'secure-image-sequence-captcha' ),
			'helicopter'   => __( 'helicopter', 'secure-image-sequence-captcha' ),
			'motorcycle'   => __( 'motorcycle', 'secure-image-sequence-captcha' ),
			'police car'   => __( 'police car', 'secure-image-sequence-captcha' ),
			'sports car'   => __( 'sports car', 'secure-image-sequence-captcha' ),
			'tractor'      => __( 'tractor', 'secure-image-sequence-captcha' ),
			'van'          => __( 'van', 'secure-image-sequence-captcha' ),
		);
		$key = sanitize_text_field( (string) $label );
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * @return array<int,array{path:string,label:string}>|WP_Error
	 */
	private function load_custom_candidates() {
		$terms = get_terms(
			array(
				'taxonomy'   => SISC_TAXONOMY,
				'hide_empty' => true,
			)
		);
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return new WP_Error( 'sisc_no_custom_categories', __( 'No valid custom CAPTCHA category exists.', 'secure-image-sequence-captcha' ) );
		}
		$this->secure_shuffle( $terms );
		foreach ( $terms as $term ) {
			$ids = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'orderby'        => 'rand',
					'tax_query'      => array(
						array(
							'taxonomy' => SISC_TAXONOMY,
							'field'    => 'term_id',
							'terms'    => (int) $term->term_id,
						),
					),
				)
			);
			$candidates  = array();
			$seen_paths  = array();
			$seen_labels = array();
			foreach ( $ids as $attachment_id ) {
				$path      = get_attached_file( $attachment_id );
				$mime      = get_post_mime_type( $attachment_id );
				$file_info = $path ? $this->inspect_image_file( $path ) : false;
				if ( false === $file_info || (string) $mime !== $file_info['mime'] ) {
					continue;
				}
				$label      = sanitize_text_field( get_the_title( $attachment_id ) );
				$real_path  = $file_info['path'];
				$label_key  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
				if ( '' === trim( $label ) || false === $real_path || isset( $seen_paths[ $real_path ] ) || isset( $seen_labels[ $label_key ] ) ) {
					continue;
				}
				$seen_paths[ $real_path ]   = true;
				$seen_labels[ $label_key ] = true;
				$candidates[] = array( 'path' => $real_path, 'label' => $label, 'mime' => $file_info['mime'] );
			}
			if ( count( $candidates ) >= SISC_TOTAL_IMAGES ) {
				return $candidates;
			}
		}
		return new WP_Error( 'sisc_custom_images_insufficient', __( 'Custom CAPTCHA categories require more valid images.', 'secure-image-sequence-captcha' ) );
	}

	/**
	 * Cryptographically secure Fisher-Yates shuffle.
	 *
	 * @param array<int,mixed> $items Items, passed by reference.
	 * @return void
	 */
	private function secure_shuffle( array &$items ) {
		for ( $i = count( $items ) - 1; $i > 0; $i-- ) {
			$j = random_int( 0, $i );
			if ( $i !== $j ) {
				$tmp         = $items[ $i ];
				$items[ $i ] = $items[ $j ];
				$items[ $j ] = $tmp;
			}
		}
	}

	/**
	 * Enforces a strict per-session limit inside a broader per-IP ceiling. The
	 * non-mutating IP check runs first so blocked traffic cannot create unlimited
	 * session counters by rotating cookies.
	 *
	 * @param string $bucket        Bucket name.
	 * @param int    $session_limit Per-session request limit.
	 * @param int    $ip_limit      Per-IP request limit.
	 * @param int    $window        Window seconds.
	 * @return bool
	 */
	private function request_rate_limited( $bucket, $session_limit, $ip_limit, $window ) {
		if ( $this->security->rate_limit_reached_ip( $bucket, $ip_limit ) ) {
			return true;
		}
		if ( $this->security->rate_limited( $bucket, $session_limit, $window ) ) {
			return true;
		}
		return $this->security->rate_limited_ip( $bucket, $ip_limit, $window );
	}

	/**
	 * @param string $context Context.
	 * @return bool
	 */
	private function valid_context( $context ) {
		return in_array( $context, array( self::CONTEXT_COMMENTS, self::CONTEXT_LOGIN, self::CONTEXT_REGISTER ), true );
	}
}
