<?php

namespace Templately\Modules\FullSiteImport\Utils;

use WP_Error;

/**
 * An image that cannot be downloaded never stops an import (owner, 2026-12-02).
 *
 * While an import runs (a full-site import request, a single item insert, a block pattern
 * insert), every image request made through the WordPress HTTP API, by Templately or by
 * Elementor's own image import, is bounded here:
 *
 * - a connect limit of CONNECT_TIMEOUT and a total limit of TOTAL_TIMEOUT seconds;
 * - a host whose connection failed (it does not resolve, refuses, or does not answer) is
 *   remembered, and every later image on it fails at once without a request, so a dead
 *   host costs one timeout per import, not one per image. In a full-site import the list
 *   lives in the import session and survives its chunk boundaries;
 * - every image URL that could not be downloaded is recorded, and the import result lists
 *   it as replaced with a placeholder. The callers put the placeholder in: Elementor's
 *   own for Elementor content (`placeholder_url( 'elementor' )`, which is what Elementor's
 *   media import uses on a failure), and the plugin's own `assets/images/image-placeholder.png`,
 *   added once to the media library, for everything else (`placeholder_attachment()`).
 *
 * Nothing here touches a request that is not for an image, and nothing is active outside
 * an import (start() is called by the import entry points).
 */
class ImageFallback {

	const CONNECT_TIMEOUT = 5;
	const TOTAL_TIMEOUT   = 15;

	const HOSTS_PATH     = 'image_fallback.failed_hosts';
	const REPLACED_PATH  = 'image_fallback.replaced';
	const RECOVERED_PATH = 'image_fallback.recovered';

	/**
	 * At most this many year/month folders are asked for one image (step 2 of recover()).
	 */
	const MAX_PROBES = 6;

	/**
	 * Option holding the id of the placeholder attachment the plugin added.
	 */
	const PLACEHOLDER_OPTION = 'templately_image_placeholder_id';

	const IMAGE_EXTENSIONS = [ 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'svg', 'svgz', 'avif', 'bmp', 'ico', 'tif', 'tiff' ];

	/**
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Import session, '' for an import without one (an item insert).
	 *
	 * @var string
	 */
	private static $session_id = '';

	/**
	 * Hosts that failed in this request: host => true.
	 *
	 * @var array
	 */
	private static $failed_hosts = [];

	/**
	 * Image URLs replaced in this request: url => true.
	 *
	 * @var array
	 */
	private static $replaced = [];

	/**
	 * Image URLs recovered from the asset host in this request: url => true.
	 *
	 * @var array
	 */
	private static $recovered = [];

	/**
	 * Asset host URLs the import content names: file name => URL (the first seen).
	 *
	 * @var array
	 */
	private static $known_files = [];

	/**
	 * Asset host folders the content uses: base (`https://<host>/<group>/<builder>/<site>/`)
	 * => [ 'YYYY/MM' => true ].
	 *
	 * @var array
	 */
	private static $known_folders = [];

	/**
	 * Folders already read for asset host URLs in this request: dir => true.
	 *
	 * @var array
	 */
	private static $learned_dirs = [];

	/**
	 * True while this class makes its own request, so its filter lets that one through.
	 *
	 * @var bool
	 */
	private static $inner = false;

	/**
	 * Depth of downloads that put no placeholder in when they fail (see unrecorded()).
	 *
	 * @var int
	 */
	private static $unrecorded = 0;

	/**
	 * Bound the image requests of the import that runs in this request.
	 *
	 * @param string $session_id Full-site import session, or '' for an item insert.
	 *
	 * @return void
	 */
	public static function start( $session_id = '' ) {
		if ( is_string( $session_id ) && '' !== $session_id ) {
			self::$session_id = $session_id;
		}

		if ( self::$started ) {
			return;
		}
		self::$started = true;

		add_filter( 'pre_http_request', [ __CLASS__, 'handle' ], 1, 3 );
		add_filter( 'http_request_args', [ __CLASS__, 'limit_request' ], PHP_INT_MAX, 2 );
		add_action( 'http_api_curl', [ __CLASS__, 'limit_connect' ], PHP_INT_MAX, 3 );
	}

	/**
	 * Stop bounding requests and forget what this request remembered (the session keeps
	 * its record). Used by tests.
	 *
	 * @return void
	 */
	public static function reset() {
		remove_filter( 'pre_http_request', [ __CLASS__, 'handle' ], 1 );
		remove_filter( 'http_request_args', [ __CLASS__, 'limit_request' ], PHP_INT_MAX );
		remove_action( 'http_api_curl', [ __CLASS__, 'limit_connect' ], PHP_INT_MAX );

		self::$started       = false;
		self::$session_id    = '';
		self::$failed_hosts  = [];
		self::$replaced      = [];
		self::$recovered     = [];
		self::$known_files   = [];
		self::$known_folders = [];
		self::$learned_dirs  = [];
		self::$inner         = false;
		self::$unrecorded    = 0;
	}

	/**
	 * Run a download whose failure puts no placeholder in (a WXR attachment, the logo, and
	 * WPImport's own retries of them), so a failed image there is not listed as replaced.
	 * Recovery from the asset host still applies.
	 *
	 * @param callable $download The download.
	 *
	 * @return mixed What $download returns.
	 */
	public static function unrecorded( $download ) {
		self::$unrecorded++;
		try {
			return call_user_func( $download );
		} finally {
			self::$unrecorded--;
		}
	}

	/**
	 * Whether a URL names an image file (by the extension of its path).
	 *
	 * @param string $url URL.
	 *
	 * @return bool
	 */
	public static function is_image_url( $url ) {
		$path = is_string( $url ) ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		return '' !== $ext && in_array( $ext, self::IMAGE_EXTENSIONS, true );
	}

	/**
	 * Whether the host of a URL failed earlier in this import.
	 *
	 * @param string $url URL.
	 *
	 * @return bool
	 */
	public static function host_failed( $url ) {
		$host = self::host( $url );
		if ( '' === $host ) {
			return false;
		}
		if ( isset( self::$failed_hosts[ $host ] ) ) {
			return true;
		}
		if ( '' !== self::$session_id ) {
			$hosts = SessionData::get( self::$session_id, self::HOSTS_PATH, [] );
			if ( is_array( $hosts ) && in_array( $host, $hosts, true ) ) {
				self::$failed_hosts[ $host ] = true;
				return true;
			}
		}

		return false;
	}

	/**
	 * Remember a host whose connection failed.
	 *
	 * @param string $url A URL on that host.
	 *
	 * @return void
	 */
	public static function mark_host_failed( $url ) {
		$host = self::host( $url );
		if ( '' === $host || self::host_failed( $url ) ) {
			return;
		}

		self::$failed_hosts[ $host ] = true;
		if ( '' !== self::$session_id ) {
			SessionData::append( self::$session_id, self::HOSTS_PATH, $host );
		}
	}

	/**
	 * Record an image URL that could not be downloaded and shows a placeholder.
	 *
	 * @param string $url Image URL.
	 *
	 * @return void
	 */
	public static function record_replaced( $url ) {
		self::record( self::$replaced, self::REPLACED_PATH, $url );
	}

	/**
	 * Record an image URL whose file came from the asset host instead.
	 *
	 * @param string $url Image URL.
	 *
	 * @return void
	 */
	public static function record_recovered( $url ) {
		self::record( self::$recovered, self::RECOVERED_PATH, $url );
	}

	/**
	 * The image URLs replaced with a placeholder, each once, in order.
	 *
	 * @param string|null $session_id Session to read; null for the running import.
	 *
	 * @return string[]
	 */
	public static function replaced( $session_id = null ) {
		return self::listed( self::$replaced, self::REPLACED_PATH, $session_id );
	}

	/**
	 * The image URLs recovered from the asset host, each once, in order.
	 *
	 * @param string|null $session_id Session to read; null for the running import.
	 *
	 * @return string[]
	 */
	public static function recovered( $session_id = null ) {
		return self::listed( self::$recovered, self::RECOVERED_PATH, $session_id );
	}

	/**
	 * Note the asset host URLs a text names (pack files, item content), so a failed image
	 * can be looked for there (recover()). Escaped JSON slashes are read too.
	 *
	 * @param string $text Text.
	 *
	 * @return void
	 */
	public static function learn( $text ) {
		if ( ! is_string( $text ) || false === stripos( $text, 'templately' ) ) {
			return;
		}

		$text = str_replace( '\\/', '/', $text );
		if ( ! preg_match_all( '#https?://([a-z0-9.-]+)/([a-z0-9_-]+)/([a-z0-9_-]+)/(\d+)/(\d{4})/(\d{2})/([^\s"\'<>()?\#\\\\&;,]+)#i', $text, $matches, PREG_SET_ORDER ) ) {
			return;
		}

		foreach ( $matches as $m ) {
			if ( 'wp-content' === strtolower( $m[2] ) || ! self::is_image_url( $m[0] ) ) {
				continue;
			}
			$base = 'https://' . strtolower( $m[1] ) . '/' . $m[2] . '/' . $m[3] . '/' . $m[4] . '/';
			if ( ! ElementorHelper::is_templately_asset_url( $base ) ) {
				continue;
			}
			if ( ! isset( self::$known_files[ $m[7] ] ) ) {
				self::$known_files[ $m[7] ] = $base . $m[5] . '/' . $m[6] . '/' . $m[7];
			}
			self::$known_folders[ $base ][ $m[5] . '/' . $m[6] ] = true;
		}
	}

	/**
	 * learn() from every JSON and XML file of an extracted pack, once per request.
	 *
	 * @param string $dir Pack folder.
	 *
	 * @return void
	 */
	public static function learn_from_dir( $dir ) {
		if ( ! is_string( $dir ) || '' === $dir || isset( self::$learned_dirs[ $dir ] ) || ! is_dir( $dir ) ) {
			return;
		}
		self::$learned_dirs[ $dir ] = true;

		try {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( $file->isFile() && in_array( strtolower( $file->getExtension() ), [ 'json', 'xml' ], true ) ) {
					self::learn( (string) file_get_contents( $file->getPathname() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
			}
		} catch ( \Exception $e ) {
			unset( $e ); // An unreadable folder only means nothing to learn.
		}
	}

	/**
	 * Candidate asset host URLs for a failed image, in the order to try them: (1) a URL the
	 * content already names with the same file name; (2) the same file name in each
	 * year/month folder of each asset host folder the content uses, newest first, at most
	 * MAX_PROBES of them.
	 *
	 * @param string $url Failed image URL.
	 *
	 * @return array [ 'known' => string[], 'probe' => string[] ]
	 */
	public static function candidates( $url ) {
		$file = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $file ) {
			return [ 'known' => [], 'probe' => [] ];
		}

		$known = [];
		if ( isset( self::$known_files[ $file ] ) && self::$known_files[ $file ] !== $url ) {
			$known[] = self::$known_files[ $file ];
		}

		$probe = [];
		foreach ( self::$known_folders as $base => $months ) {
			$months = array_keys( $months );
			rsort( $months );
			foreach ( $months as $month ) {
				$candidate = $base . $month . '/' . $file;
				if ( $candidate !== $url && ! in_array( $candidate, $known, true ) && ! in_array( $candidate, $probe, true ) ) {
					$probe[] = $candidate;
				}
			}
		}

		return [ 'known' => $known, 'probe' => array_slice( $probe, 0, self::MAX_PROBES ) ];
	}

	/**
	 * `pre_http_request`: while an import runs, this class makes every image request
	 * itself, so that a failure can be recovered from the asset host before anyone sees
	 * it, and a dead host is not asked twice.
	 *
	 * @param false|array|WP_Error $pre  Earlier answer.
	 * @param array                $args Request arguments.
	 * @param string               $url  URL.
	 *
	 * @return false|array|WP_Error
	 */
	public static function handle( $pre, $args, $url ) {
		// An answer another filter already gave (a cache) stands.
		if ( self::$inner || ( false !== $pre && ! is_wp_error( $pre ) ) || ! self::is_image_url( $url ) ) {
			return $pre;
		}

		if ( self::host_failed( $url ) ) {
			$response = new WP_Error(
				'templately_image_host_down',
				/* translators: %s: host name. */
				sprintf( __( 'Skipped: %s did not answer earlier in this import.', 'templately' ), self::host( $url ) )
			);
		} else {
			$response = self::request( $url, $args );
			if ( is_wp_error( $response ) && self::is_connect_failure( $response->get_error_message() ) ) {
				self::mark_host_failed( $url );
			}
		}

		if ( self::is_ok( $response ) ) {
			return $response;
		}

		// Only an image on a Templately asset host can have a copy on demo.assets; a file of
		// the same name elsewhere is a different image.
		$recovered = ElementorHelper::is_templately_asset_url( $url ) ? self::recover( $url, $args ) : null;
		if ( null !== $recovered ) {
			self::record_recovered( $url );

			return $recovered;
		}

		// Elementor's own media import puts its placeholder in for a failed download. The
		// callers that put one in themselves record it (ElementorHelper, GutenbergHelper,
		// MediaLocalizer); a download that puts none in is not listed (unrecorded()).
		if ( 0 === self::$unrecorded ) {
			self::record_replaced( $url );
		}

		return $response;
	}

	/**
	 * The response for a failed image from the asset host (see candidates()), or null.
	 *
	 * @param string $url  Failed image URL.
	 * @param array  $args The original request arguments (stream target included).
	 *
	 * @return array|null
	 */
	private static function recover( $url, array $args ) {
		$candidates = self::candidates( $url );

		foreach ( $candidates['known'] as $candidate ) {
			$response = self::request( $candidate, $args );
			if ( self::is_ok( $response ) ) {
				return $response;
			}
		}

		foreach ( $candidates['probe'] as $candidate ) {
			if ( self::host_failed( $candidate ) ) {
				break;
			}
			$head = self::request( $candidate, [ 'method' => 'HEAD', 'timeout' => self::CONNECT_TIMEOUT, 'redirection' => 0, 'reject_unsafe_urls' => true ] );
			if ( is_wp_error( $head ) && self::is_connect_failure( $head->get_error_message() ) ) {
				self::mark_host_failed( $candidate );
				break;
			}
			if ( ! self::is_ok( $head ) ) {
				continue;
			}
			$response = self::request( $candidate, $args );
			if ( self::is_ok( $response ) ) {
				return $response;
			}
		}

		return null;
	}

	/**
	 * One request this class makes itself (its own filter lets it through).
	 */
	private static function request( $url, array $args ) {
		self::$inner = true;
		try {
			$response = wp_remote_request( $url, $args );
		} finally {
			self::$inner = false;
		}

		return $response;
	}

	private static function is_ok( $response ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );

		return $code >= 200 && $code < 300;
	}

	private static function record( array &$memory, $path, $url ) {
		if ( ! is_string( $url ) || '' === $url || isset( $memory[ $url ] ) ) {
			return;
		}

		$memory[ $url ] = true;
		if ( '' !== self::$session_id ) {
			$stored = SessionData::get( self::$session_id, $path, [] );
			if ( ! is_array( $stored ) || ! in_array( $url, $stored, true ) ) {
				SessionData::append( self::$session_id, $path, $url );
			}
		}
	}

	private static function listed( array $memory, $path, $session_id ) {
		$session_id = null === $session_id ? self::$session_id : (string) $session_id;
		$urls       = array_keys( $memory );
		if ( '' !== $session_id ) {
			$stored = SessionData::get( $session_id, $path, [] );
			if ( is_array( $stored ) ) {
				$urls = array_merge( $stored, $urls );
			}
		}

		return array_values( array_unique( array_filter( $urls, 'is_string' ) ) );
	}

	/**
	 * `http_request_args`: the total limit for an image request.
	 */
	public static function limit_request( $args, $url ) {
		if ( self::is_image_url( $url ) ) {
			$timeout         = isset( $args['timeout'] ) ? (float) $args['timeout'] : self::TOTAL_TIMEOUT;
			$args['timeout'] = $timeout > 0 ? min( $timeout, self::TOTAL_TIMEOUT ) : self::TOTAL_TIMEOUT;
		}

		return $args;
	}

	/**
	 * `http_api_curl`: the connect limit for an image request.
	 */
	public static function limit_connect( $handle, $args, $url ) {
		if ( self::is_image_url( $url ) && defined( 'CURLOPT_CONNECTTIMEOUT' ) ) {
			curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		}
	}

	/**
	 * Whether a transport error says the host could not be reached at all, or accepted the
	 * connection and then sent nothing (a timeout with 0 bytes received, a stalled TLS
	 * handshake), as opposed to a slow transfer from a host that answers.
	 *
	 * @param string $message Error message.
	 *
	 * @return bool
	 */
	public static function is_connect_failure( $message ) {
		return (bool) preg_match( '/could not resolve|failed to connect|no route to host|connection refused|connection timed out|resolving timed out|network is unreachable|operation timed out after \\d+ milliseconds with 0 (bytes|out of)|ssl connection timeout|cURL error (6|7):/i', (string) $message );
	}

	/**
	 * The URL Elementor shows for an image it could not import, or the plugin's own.
	 *
	 * @param string $platform 'elementor' or anything else.
	 *
	 * @return string
	 */
	public static function placeholder_url( $platform = '' ) {
		if ( 'elementor' === $platform && class_exists( '\Elementor\Utils' ) && method_exists( '\Elementor\Utils', 'get_placeholder_image_src' ) ) {
			return \Elementor\Utils::get_placeholder_image_src();
		}

		$attachment = self::placeholder_attachment();
		if ( $attachment ) {
			return $attachment['url'];
		}

		return self::asset_url();
	}

	/**
	 * The plugin's placeholder image as a media library attachment, added once from the
	 * file the plugin ships (no request).
	 *
	 * @return array|null [ 'id' => int, 'url' => string ], or null if it cannot be added.
	 */
	public static function placeholder_attachment() {
		$id = (int) get_option( self::PLACEHOLDER_OPTION, 0 );
		if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
			$url = wp_get_attachment_url( $id );
			if ( $url ) {
				return [ 'id' => $id, 'url' => $url ];
			}
		}

		$source = self::asset_path();
		$upload = wp_upload_dir();
		if ( ! file_exists( $source ) || ! empty( $upload['error'] ) ) {
			return null;
		}

		$name = wp_unique_filename( $upload['path'], 'templately-image-placeholder.png' );
		$dest = trailingslashit( $upload['path'] ) . $name;
		if ( ! @copy( $source, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return null;
		}

		$id = wp_insert_attachment(
			[
				'post_title'     => __( 'Image placeholder', 'templately' ),
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			],
			$dest
		);
		if ( is_wp_error( $id ) || ! $id ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return null;
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $dest ) );
		update_option( self::PLACEHOLDER_OPTION, (int) $id, false );

		return [ 'id' => (int) $id, 'url' => (string) wp_get_attachment_url( $id ) ];
	}

	private static function host( $url ) {
		return is_string( $url ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
	}

	private static function asset_path() {
		return dirname( __DIR__, 3 ) . '/assets/images/image-placeholder.png';
	}

	private static function asset_url() {
		return defined( 'TEMPLATELY_URL' ) ? TEMPLATELY_URL . 'assets/images/image-placeholder.png' : '';
	}
}
