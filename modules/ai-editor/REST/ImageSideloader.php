<?php

namespace Templately\Modules\AiEditor\REST;

use WP_Error;

/**
 * Saves one remote image into the Media Library for an AI-editor image change
 * (spec 041 amendment 2026-11-19, FR-028–FR-030, FR-033; research R15/R16).
 *
 * The app picks which image goes where; the plugin is the only side that
 * fetches, so it is the side that refuses: stock photos only from the Pexels
 * image host, only JPEG/PNG/WebP/GIF, at most 8 MB, type read from the file.
 *
 * Built on core calls rather than the importer's `WPImport::fetch_remote_file()`
 * (private to full-site-import; this module declares no dependencies) or
 * `Utils::upload_logo()` (fails on a query string, which every Pexels address
 * has). `wp_safe_remote_get` refuses private and loopback addresses.
 *
 * Reuse before download: a link into this site's own uploads is that item; an
 * address saved before is found by its source hash. The hash has its own meta
 * key because the importer deletes `_elementor_source_image_hash` rows when it
 * reverts an import.
 */
class ImageSideloader {

	/** FR-030 (owner, 2026-11-19). */
	const MAX_BYTES = 8 * 1024 * 1024;

	/** Seconds for one download; well under the importer's 300. */
	const TIMEOUT = 30;

	/** sha1 of the normalized source address, on every item this saved. */
	const SOURCE_META = '_templately_ai_editor_source_hash';

	/** The meta keys the importer already writes for stock images. */
	const PROVIDER_META     = '_templately_ai_image_provider';
	const PHOTOGRAPHER_META = '_templately_ai_image_photographer';

	const PEXELS_HOST = 'images.pexels.com';

	/** Detected type → the extension the saved file gets. SVG is not here on purpose. */
	const TYPES = [
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	];

	/**
	 * Save (or find) the image and return what the placeholders are filled with.
	 *
	 * @param string $source  `pexels` or `url`; anything else is refused.
	 * @param string $url     The remote address.
	 * @param string $alt     Alt text, stored only when the item has none.
	 * @param array  $credit  `{name?, provider?}` for a stock photo; `url` is not stored.
	 * @param int    $post_id The open document the new item is attached to.
	 *
	 * @return array{id:int,url:string,width:int,height:int,reused:bool}|WP_Error
	 */
	public function sideload( string $source, string $url, string $alt, array $credit, int $post_id ) {
		$checked = $this->check_source( $source, $url );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$existing = $this->find_existing( $source, $url );
		if ( $existing ) {
			$this->keep_alt( $existing, $alt );

			return $this->result( $existing, true );
		}

		$this->load_media_includes();

		$file = $this->download( $url );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$id = media_handle_sideload( [ 'name' => $file['name'], 'tmp_name' => $file['tmp'] ], $post_id );
		if ( is_wp_error( $id ) ) {
			if ( file_exists( $file['tmp'] ) ) {
				wp_delete_file( $file['tmp'] );
			}

			return new WP_Error( 'download_failed', self::message( 'download_failed' ), [ 'status' => 502 ] );
		}

		update_post_meta( $id, self::SOURCE_META, self::source_hash( $source, $url ) );
		$this->keep_alt( $id, $alt );
		if ( ! empty( $credit['provider'] ) ) {
			update_post_meta( $id, self::PROVIDER_META, sanitize_key( (string) $credit['provider'] ) );
		}
		if ( ! empty( $credit['name'] ) ) {
			update_post_meta( $id, self::PHOTOGRAPHER_META, sanitize_text_field( (string) $credit['name'] ) );
		}

		return $this->result( (int) $id, false );
	}

	/**
	 * The plain-language message for each refusal (plugin plan UI copy).
	 */
	public static function message( string $code ): string {
		switch ( $code ) {
			case 'not_an_image':
			case 'too_large':
				return __( "That link isn't an image I can use (JPEG, PNG, WebP or GIF, up to 8 MB). Nothing was changed.", 'templately' );
			case 'invalid_source':
				return __( "That image can't be used from where it is, so nothing was changed.", 'templately' );
			default:
				return __( "I couldn't download that image, so nothing was changed.", 'templately' );
		}
	}

	/**
	 * `pexels`: https on the Pexels image host, exactly. `url`: any http(s) address
	 * (the client has already checked it is the one the user typed; the transport
	 * refuses private addresses). Every other source never reaches this route.
	 *
	 * @return true|WP_Error
	 */
	private function check_source( string $source, string $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		$allowed = 'pexels' === $source
			? ( 'https' === $scheme && self::PEXELS_HOST === $host )
			: ( 'url' === $source && in_array( $scheme, [ 'http', 'https' ], true ) && '' !== $host );

		return $allowed ? true : new WP_Error( 'invalid_source', self::message( 'invalid_source' ), [ 'status' => 400 ] );
	}

	/**
	 * An item this site already holds for the address: its own upload (also a
	 * `-WxH` sized copy of it), or one saved earlier from the same source.
	 */
	private function find_existing( string $source, string $url ): ?int {
		if ( 'url' === $source ) {
			$own = $this->own_upload_id( $url );
			if ( $own ) {
				return $own;
			}
		}

		$found = get_posts( [
			'post_type'        => 'attachment',
			'post_status'      => 'inherit',
			'numberposts'      => 1,
			'fields'           => 'ids',
			'meta_key'         => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'       => self::source_hash( $source, $url ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'suppress_filters' => false,
		] );

		return $found ? (int) $found[0] : null;
	}

	/**
	 * The library image an address in this site's own uploads belongs to (also a
	 * `-WxH` sized copy of it), or null. Shared with the preview route.
	 */
	public function own_upload_id( string $url ): ?int {
		foreach ( [ $url, (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', strtok( $url, '?' ) ) ] as $candidate ) {
			$id = attachment_url_to_postid( $candidate );
			if ( $id && wp_attachment_is_image( $id ) ) {
				return (int) $id;
			}
		}

		return null;
	}

	/**
	 * A Pexels photo is the same photo at any size, so its query string (the size)
	 * is not part of its identity — whether it came from a suggestion card or the
	 * user pasted it (browser check, 2026-11-19). The one exception is a crop
	 * (`fit=crop` with a width and a height): the app crops a suggested photo to the
	 * shape of the picture it replaces, and that file is a different picture from the
	 * whole photo, so its shape (the ratio, not the pixel size) is part of its identity.
	 * Any other address is taken as given.
	 */
	private static function source_hash( string $source, string $url ): string {
		$pexels = self::PEXELS_HOST === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! $pexels ) {
			return sha1( $url );
		}

		$args = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$width  = isset( $args['w'] ) ? absint( $args['w'] ) : 0;
		$height = isset( $args['h'] ) ? absint( $args['h'] ) : 0;
		$crop   = isset( $args['fit'] ) && 'crop' === $args['fit'] && $width > 0 && $height > 0
			? '|crop:' . round( $width / $height, 2 )
			: '';

		return sha1( (string) strtok( $url, '?' ) . $crop );
	}

	/**
	 * Download to a temp file with the size cap enforced while streaming, then
	 * read the type from the file itself. The caller owns the temp file it gets
	 * back. Public for the preview route, which reads under the same limits.
	 *
	 * @param string $url     The address to fetch.
	 * @param int    $timeout Seconds to wait; the preview route waits less than a sideload.
	 *
	 * @return array{tmp:string,name:string}|WP_Error
	 */
	public function download( string $url, int $timeout = self::TIMEOUT ) {
		// wp_tempnam() lives in the admin includes, which a REST request has not loaded.
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$base = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$tmp  = wp_tempnam( $base ? $base : 'image' );
		if ( ! $tmp ) {
			return new WP_Error( 'download_failed', self::message( 'download_failed' ), [ 'status' => 502 ] );
		}

		$response = wp_safe_remote_get( $url, [
			'timeout'             => $timeout,
			'redirection'         => 3,
			'stream'              => true,
			'filename'            => $tmp,
			// One byte over the cap is enough to know it is too large.
			'limit_response_size' => self::MAX_BYTES + 1,
			'headers'             => [ 'Accept-Encoding' => 'identity' ],
		] );

		$fail = function ( string $code, int $status ) use ( $tmp ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}

			return new WP_Error( $code, self::message( $code ), [ 'status' => $status ] );
		};

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $fail( 'download_failed', 502 );
		}

		$length = (int) wp_remote_retrieve_header( $response, 'content-length' );
		clearstatcache( true, $tmp );
		if ( $length > self::MAX_BYTES || ! file_exists( $tmp ) || filesize( $tmp ) > self::MAX_BYTES ) {
			return $fail( 'too_large', 413 );
		}

		$mime = wp_get_image_mime( $tmp );
		if ( ! $mime || ! isset( self::TYPES[ $mime ] ) ) {
			return $fail( 'not_an_image', 415 );
		}

		$stem = $base ? (string) preg_replace( '/\.[^.]*$/', '', $base ) : '';

		return [
			'tmp'  => $tmp,
			'name' => ( '' !== $stem ? $stem : 'image' ) . '.' . self::TYPES[ $mime ],
		];
	}

	/** FR-033: the alt text the app sent, only when the item has none of its own. */
	private function keep_alt( int $id, string $alt ): void {
		if ( '' !== $alt && '' === (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
	}

	/**
	 * @return array{id:int,url:string,width:int,height:int,reused:bool}
	 */
	private function result( int $id, bool $reused ): array {
		$meta = wp_get_attachment_metadata( $id );

		return [
			'id'     => $id,
			'url'    => (string) wp_get_attachment_url( $id ),
			'width'  => (int) ( $meta['width'] ?? 0 ),
			'height' => (int) ( $meta['height'] ?? 0 ),
			'reused' => $reused,
		];
	}

	private function load_media_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}
}
