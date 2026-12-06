<?php

namespace Templately\Modules\AiEditor\REST;

/**
 * A small copy of one image for the app to look at (spec 041, T073).
 *
 * Before it suggests photos, the app looks once at the picture they will
 * replace. It cannot fetch that picture itself (a local or private site), so
 * the plugin hands over a copy: at most 256 px on its longer side, a JPEG, or a
 * PNG when the image has transparency, with the original's width and height and
 * whether anything in it is see-through.
 *
 * A Media Library item is read from disk. Any other address is fetched under
 * the sideloader's limits (`wp_safe_remote_get`, 8 MB, JPEG/PNG/WebP/GIF read
 * from the file, no SVG). Nothing is saved: a downloaded file is deleted before
 * this returns. Every failure is a null, never an error: the app then suggests
 * photos as it did before it could look.
 */
class ImagePreview {

	/** The copy's longer side, in pixels. */
	const MAX_SIDE = 256;

	/**
	 * Seconds to wait for a picture at an address. The turn waits on this, and a
	 * picture that cannot be read still gets suggestions: a dead host held a turn
	 * for 19 s under the sideloader's 30 s (browser check, 2026-11-23).
	 */
	const TIMEOUT = 5;

	/**
	 * The most the copy may weigh on the wire: 60 KB of base64 text. The chat
	 * proxy drops a copy above it.
	 */
	const MAX_ENCODED_BYTES = 60 * 1024;

	/** The same limit as raw bytes (base64 adds a third). */
	const MAX_COPY_BYTES = 45000;

	/**
	 * A cut-out photo kept as a PNG can pass the limit at 256 px, so the copy
	 * steps down until it fits. The size reported is always the original's.
	 */
	const SIDES = [ 256, 208, 160, 128, 96 ];

	/** Above this many pixels an image is not opened: decoding needs 4+ bytes each. */
	const MAX_PIXELS = 40000000;

	const JPEG_QUALITY = 82;

	/**
	 * The slot's own address decides which picture is shown. An imported block
	 * can keep an id that belongs to a different file (QA of build 5929, issue
	 * 1), so the id is read only when it is the same picture as the address, or
	 * when there is no address.
	 *
	 * @param int    $media_id A Media Library item, or 0.
	 * @param string $url      The slot's address, or ''.
	 *
	 * @return array{mime:string,data:string,width:int,height:int,has_alpha:bool}|null
	 */
	public function preview( int $media_id, string $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host ) {
			return $media_id > 0 ? $this->from_library( $media_id ) : null;
		}

		if ( $media_id > 0 && $this->is_same_picture( $media_id, $url ) ) {
			$copy = $this->from_library( $media_id );
			if ( $copy ) {
				return $copy;
			}
		}

		// This site's own upload is on disk: a local site cannot fetch itself.
		$sideloader = new ImageSideloader();
		$own        = $sideloader->own_upload_id( $url );
		if ( $own ) {
			$copy = $this->from_library( $own );
			if ( $copy ) {
				return $copy;
			}
		}

		$file = $sideloader->download( $url, self::TIMEOUT );
		if ( is_wp_error( $file ) ) {
			return null;
		}
		$copy = $this->from_file( $file['tmp'] );
		if ( file_exists( $file['tmp'] ) ) {
			wp_delete_file( $file['tmp'] );
		}

		return $copy;
	}

	/**
	 * Whether `$url` names the library item's own file: its address, a `-WxH`
	 * sized copy, or the original of a `-scaled` big image. Query and scheme
	 * do not count.
	 */
	private function is_same_picture( int $media_id, string $url ): bool {
		$want = self::file_key( $url );
		if ( '' === $want ) {
			return false;
		}
		$own = [ (string) wp_get_attachment_url( $media_id ) ];
		if ( function_exists( 'wp_get_original_image_url' ) ) {
			$own[] = (string) wp_get_original_image_url( $media_id );
		}
		foreach ( $own as $candidate ) {
			if ( '' !== $candidate && self::file_key( $candidate ) === $want ) {
				return true;
			}
		}

		return false;
	}

	/** Host and path of an address, without a `-WxH` or `-scaled` suffix. */
	private static function file_key( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $host || '' === $path ) {
			return '';
		}
		$path = (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $path );
		$path = (string) preg_replace( '/-scaled(?=\.[a-z0-9]+$)/i', '', $path );

		return $host . $path;
	}

	/**
	 * @return array{mime:string,data:string,width:int,height:int,has_alpha:bool}|null
	 */
	private function from_library( int $media_id ) {
		if ( ! wp_attachment_is_image( $media_id ) ) {
			return null;
		}
		$file = get_attached_file( $media_id );

		return $file && is_readable( $file ) ? $this->from_file( $file ) : null;
	}

	/**
	 * @return array{mime:string,data:string,width:int,height:int,has_alpha:bool}|null
	 */
	private function from_file( string $file ) {
		$mime = wp_get_image_mime( $file );
		if ( ! $mime || ! isset( ImageSideloader::TYPES[ $mime ] ) || ! $this->can_read( $mime ) ) {
			return null;
		}
		clearstatcache( true, $file );
		if ( filesize( $file ) > ImageSideloader::MAX_BYTES ) {
			return null;
		}

		$size   = getimagesize( $file );
		$width  = (int) ( $size[0] ?? 0 );
		$height = (int) ( $size[1] ?? 0 );
		if ( $width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS ) {
			return null;
		}

		wp_raise_memory_limit( 'image' );
		// A damaged file is a null, not a PHP warning in a REST answer.
		$source = @imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $source ) {
			return null;
		}

		$has_alpha = null;
		$result    = null;
		foreach ( self::SIDES as $side ) {
			$copy = $this->scaled( $source, $width, $height, $side );
			if ( null === $has_alpha ) {
				// A JPEG has no transparency to look for.
				$has_alpha = 'image/jpeg' !== $mime && $this->is_see_through( $copy );
			}
			$bytes = $this->encode( $copy, $has_alpha );
			imagedestroy( $copy );
			if ( '' !== $bytes && strlen( $bytes ) <= self::MAX_COPY_BYTES ) {
				$result = [
					'mime'      => $has_alpha ? 'image/png' : 'image/jpeg',
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- image bytes inside JSON.
					'data'      => base64_encode( $bytes ),
					'width'     => $width,
					'height'    => $height,
					'has_alpha' => $has_alpha,
				];
				break;
			}
		}
		imagedestroy( $source );

		return $result;
	}

	/**
	 * WordPress's own answer to "can this server's GD open this type" (GD loaded,
	 * and built with WebP when the image is one), rather than a check of our own.
	 */
	private function can_read( string $mime ): bool {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

		return \WP_Image_Editor_GD::test() && \WP_Image_Editor_GD::supports_mime_type( $mime );
	}

	/**
	 * The image no larger than `$side` on its longer side (never enlarged), with
	 * its transparency kept.
	 *
	 * @param resource|\GdImage $source
	 * @return resource|\GdImage
	 */
	private function scaled( $source, int $width, int $height, int $side ) {
		$ratio  = min( 1, $side / max( $width, $height ) );
		$copy_w = max( 1, (int) round( $width * $ratio ) );
		$copy_h = max( 1, (int) round( $height * $ratio ) );

		$copy = imagecreatetruecolor( $copy_w, $copy_h );
		imagealphablending( $copy, false );
		imagesavealpha( $copy, true );
		imagefill( $copy, 0, 0, imagecolorallocatealpha( $copy, 255, 255, 255, 127 ) );
		imagecopyresampled( $copy, $source, 0, 0, 0, 0, $copy_w, $copy_h, $width, $height );

		return $copy;
	}

	/**
	 * Whether any pixel of the copy is see-through. An alpha channel alone says
	 * nothing: most PNG photos have one and are fully opaque.
	 *
	 * @param resource|\GdImage $image
	 */
	private function is_see_through( $image ): bool {
		$width  = imagesx( $image );
		$height = imagesy( $image );
		for ( $y = 0; $y < $height; $y++ ) {
			for ( $x = 0; $x < $width; $x++ ) {
				if ( ( imagecolorat( $image, $x, $y ) >> 24 ) & 0x7F ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param resource|\GdImage $image
	 */
	private function encode( $image, bool $as_png ): string {
		if ( ! $as_png ) {
			// Nothing is see-through, so the copy can be drawn as it is.
			imagealphablending( $image, true );
		}
		ob_start();
		$written = $as_png ? imagepng( $image, null, 9 ) : imagejpeg( $image, null, self::JPEG_QUALITY );
		$bytes   = (string) ob_get_clean();

		return $written ? $bytes : '';
	}
}
