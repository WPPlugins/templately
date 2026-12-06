<?php

namespace Templately\Modules\FullSiteImport\Utils;

use Exception;
use Templately\Modules\ThemeBuilder\PageTemplates;
use Templately\Modules\ThemeBuilder\Factory\TemplateFactory;
use Templately\Modules\FullSiteImport\FullSiteImport;
use Templately\Modules\FullSiteImport\WPImport;
use Templately\Utils\Base;
use Templately\Utils\Helper;
use Templately\Utils\Log\Logger;

class Utils extends Base {

	/**
	 * Filter callback to prefer the GD image editor over Imagick during imports.
	 * Imagick can fail on certain server configurations; GD is more reliable for
	 * the resize/crop operations triggered by wp_generate_attachment_metadata().
	 */
	public static function prefer_gd_editor( $editors ) {
		if ( is_callable( [ 'WP_Image_Editor_GD', 'test' ] ) && call_user_func( [ 'WP_Image_Editor_GD', 'test' ] ) ) {
			return [ 'WP_Image_Editor_GD' ];
		}
		return $editors;
	}

	public static function add_gd_editor_filter() {
		if ( ! has_filter( 'wp_image_editors', [ self::class, 'prefer_gd_editor' ] ) ) {
			add_filter( 'wp_image_editors', [ self::class, 'prefer_gd_editor' ] );
		}
	}

	/**
	 * Quote forms a font name can be wrapped in: plain CSS, CSS saved inside serialized
	 * block attributes (WordPress writes `"` as `"`), and CSS inside HTML attributes.
	 * Longest first, so `"` is not read as a backslash.
	 */
	const FONT_LIST_QUOTES = [ '\\u0022', '\\u0027', '&quot;', '&#039;', '&#39;', '"', "'" ];

	/**
	 * Repair invalid `font-family` lists in CSS a pack carries: drop empty list entries
	 * and trailing commas, so `font-family:"Helvetica",;` becomes `font-family:"Helvetica";`
	 * and `a,,b` becomes `a,b`.
	 *
	 * Why: Essential Blocks saved block CSS (`blockMeta`) with a trailing comma in some
	 * packs (FlyShot: 44 declarations on its home page). A list with an empty entry is
	 * invalid CSS, so the browser drops the whole declaration and the theme's font shows.
	 *
	 * Works on plain CSS, on serialized block content (the CSS lives in JSON strings) and
	 * on HTML. Only a `font-family` value that holds an empty entry is rewritten; every
	 * other byte is left as it was. Commas inside quotes or parentheses (`var(--a,)`) are
	 * not list separators. A value it cannot read with certainty (an unclosed quote, a `:`
	 * outside quotes) is left alone, as is a list with no font at all.
	 *
	 * @param mixed $text CSS, block content or HTML. Anything else is returned unchanged.
	 * @return mixed
	 */
	public static function repair_font_family_lists( $text ) {
		if ( ! is_string( $text ) || false === stripos( $text, 'font-family' ) ) {
			return $text;
		}
		if ( ! preg_match_all( '/(?<![\w-])font-family\s*:/i', $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $text;
		}

		$out  = '';
		$done = 0;
		foreach ( $matches[0] as $match ) {
			$start = $match[1] + strlen( $match[0] );
			if ( $start <= $done ) {
				continue;
			}
			$end = self::font_list_value_end( $text, $start );
			if ( null === $end ) {
				continue;
			}
			$value    = substr( $text, $start, $end - $start );
			$repaired = self::repair_font_list_value( $value );
			if ( $repaired === $value ) {
				continue;
			}
			$out .= substr( $text, $done, $start - $done ) . $repaired;
			$done = $end;
		}

		return '' === $out ? $text : $out . substr( $text, $done );
	}

	/**
	 * `wp_insert_post_data` callback used while an import runs: repairs the font lists in
	 * the post content about to be written. The data is slashed at this point.
	 *
	 * @param array $data Post data.
	 * @return array
	 */
	public static function repair_post_data_font_lists( $data ) {
		if ( ! is_array( $data ) || empty( $data['post_content'] ) || ! is_string( $data['post_content'] ) ) {
			return $data;
		}
		$content  = wp_unslash( $data['post_content'] );
		$repaired = self::repair_font_family_lists( $content );
		if ( $repaired !== $content ) {
			$data['post_content'] = wp_slash( $repaired );
		}

		return $data;
	}

	/**
	 * The quote token that starts at $pos, or null.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Offset.
	 * @return string|null
	 */
	private static function font_list_quote_at( $text, $pos ) {
		foreach ( self::FONT_LIST_QUOTES as $quote ) {
			if ( 0 === substr_compare( $text, $quote, $pos, strlen( $quote ) ) ) {
				return $quote;
			}
		}
		return null;
	}

	/**
	 * Where the `font-family` value that starts at $start ends (exclusive), or null when
	 * the value cannot be read with certainty.
	 *
	 * @param string $text  Text.
	 * @param int    $start Offset just after `font-family:`.
	 * @return int|null
	 */
	private static function font_list_value_end( $text, $start ) {
		$length = strlen( $text );
		$depth  = 0;
		$i      = $start;
		while ( $i < $length ) {
			$char = $text[ $i ];
			if ( 0 === $depth && false !== strpos( ';{}<>', $char ) ) {
				return $i;
			}
			if ( ':' === $char ) {
				return null;
			}
			$quote = ( '\\' === $char || '&' === $char || '"' === $char || "'" === $char ) ? self::font_list_quote_at( $text, $i ) : null;
			if ( null !== $quote ) {
				$close = strpos( $text, $quote, $i + strlen( $quote ) );
				$inner = false === $close ? '' : substr( $text, $i + strlen( $quote ), $close - $i - strlen( $quote ) );
				if ( false === $close || preg_match( '/[;{}<>:"]/', $inner ) ) {
					// A raw `"` that opens no font name closes the JSON string or HTML
					// attribute the CSS sits in: the value ends here.
					return '"' === $quote && 0 === $depth ? $i : null;
				}
				$i = $close + strlen( $quote );
				continue;
			}
			if ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				if ( 0 === $depth ) {
					return null;
				}
				--$depth;
			}
			++$i;
		}

		return 0 === $depth ? $i : null;
	}

	/**
	 * A font list value with its empty entries dropped, or the value itself when it has
	 * none (or holds no font at all).
	 *
	 * @param string $value The value between `font-family:` and its end.
	 * @return string
	 */
	private static function repair_font_list_value( $value ) {
		$important = '';
		if ( preg_match( '/^(.*?)(\s*!\s*important\s*)$/is', $value, $parts ) ) {
			$value     = $parts[1];
			$important = $parts[2];
		}

		$entries = [];
		$from    = 0;
		$depth   = 0;
		$length  = strlen( $value );
		$i       = 0;
		while ( $i < $length ) {
			$char  = $value[ $i ];
			$quote = ( '\\' === $char || '&' === $char || '"' === $char || "'" === $char ) ? self::font_list_quote_at( $value, $i ) : null;
			if ( null !== $quote ) {
				$close = strpos( $value, $quote, $i + strlen( $quote ) );
				$i     = false === $close ? $length : $close + strlen( $quote );
				continue;
			}
			if ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				--$depth;
			} elseif ( ',' === $char && 0 === $depth ) {
				$entries[] = substr( $value, $from, $i - $from );
				$from      = $i + 1;
			}
			++$i;
		}
		$entries[] = substr( $value, $from );

		$fonts = array_values( array_filter( $entries, function ( $entry ) {
			return '' !== trim( $entry );
		} ) );
		if ( empty( $fonts ) || count( $fonts ) === count( $entries ) ) {
			return $value . $important;
		}

		return implode( ',', $fonts ) . $important;
	}

	/**
	 * @throws Exception
	 */
	public static function read_json_file( $path ) {
		if ( ! file_exists( $path ) ) {
			throw new Exception( __( 'JSON file not exists. ' . basename( $path ), 'templately' ) );
		}

		$file_content = self::file_get_contents( $path );

		return $file_content ? json_decode( $file_content, true ) : [];
	}

	/**
	 * @param $file
	 * @param mixed ...$args
	 *
	 * @return false|string
	 */
	public static function file_get_contents( $file, ...$args ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return false;
		}

		return file_get_contents( $file, ...$args );
	}

	public static function get_builtin_wp_post_types(): array {
		$post_type_args = [
			'show_in_nav_menus' => true,
			'public'            => true
		];
		$_post_types    = get_post_types( $post_type_args, 'objects' );

		return array_merge( array_keys( $_post_types ), [ 'nav_menu_item', 'wp_navigation' ] );
	}

	public static function map_old_new_post_ids( array $imported_data ) {
		$result = [];

		$result += $imported_data['templates']['succeed'] ?? [];

		if ( isset( $imported_data['content'] ) ) {
			foreach ( $imported_data['content'] as $post_type ) {
				$result += $post_type['succeed'] ?? [];
			}
		}

		if ( isset( $imported_data['wp-content'] ) ) {
			foreach ( $imported_data['wp-content'] as $post_type ) {
				$result += $post_type['succeed'] ?? [];
			}
		}

		// add attachments data
		if ( !empty( $imported_data['attachments']['succeed'] ) ) {
			$result += $imported_data['attachments']['succeed'] ?? [];
		}


		return $result;
	}

	public static function map_old_new_term_ids( array $imported_data ) {
		$result = [];

		if ( isset( $imported_data['terms'] ) ) {
			foreach ( $imported_data['terms'] as $post_type ) {
				$result += $post_type['succeed'] ?? [];
			}
		}

		return $result;
	}

	public static function map_old_new_term_ids_el( array $imported_data ): array {
		$result = [];

		if ( ! isset( $imported_data['taxonomies'] ) ) {
			return $result;
		}

		foreach ( $imported_data['taxonomies'] as $post_type_taxonomies ) {
			foreach ( $post_type_taxonomies as $taxonomy ) {
				foreach ( $taxonomy as $term ) {
					$result[ $term['old_id'] ] = $term['new_id'];
				}
			}
		}

		return $result;
	}

	/**
	 * Resolve the platform-specific import helper.
	 *
	 * Elementor is the in-module default (ElementorHelper lives here). Any other
	 * platform is resolved through the `templately_fsi_json_helper` filter seam so
	 * FSI does not import platform modules directly — gutenberg-integration hooks
	 * this to supply its own GutenbergHelper. A filter that yields nothing for a
	 * non-elementor platform is logged (a silent-wrong fallback must be loud) and
	 * the ElementorHelper is used as a last resort.
	 *
	 * @param string $platform
	 *
	 * @return ImportHelper
	 */
	public static function get_json_helper( string $platform ) {
		if ( $platform === 'elementor' ) {
			return new ElementorHelper();
		}

		$helper = apply_filters( 'templately_fsi_json_helper', null, $platform );
		if ( $helper instanceof ImportHelper ) {
			return $helper;
		}

		// Routed through Logger (WP_DEBUG_LOG gated) rather than a bare error_log:
		// this fires on every call for an unrecognised platform, so ungated it wrote
		// to the production PHP error log on a hot path (PRD PHP-6).
		Logger::warning( sprintf(
			'No import json helper registered for platform "%s" (templately_fsi_json_helper filter yielded nothing); falling back to ElementorHelper.',
			$platform
		), 'fsi.get_json_helper' );

		return new ElementorHelper();
	}

	public static function get_backup_options() {
		global $wpdb;

		$prefix = '__templately_';
		$table_name = $wpdb->options; // Assuming default options table name

		$sql = "SELECT option_name, option_value FROM {$table_name} WHERE option_name LIKE %s";
		$prepared_sql = $wpdb->prepare($sql, array("$prefix%")); // Escape wildcard for security

		$results = $wpdb->get_results($prepared_sql);

		$templately_options = array();
		foreach ($results as $row) {
			$name = str_replace($prefix, '', $row->option_name);
			$templately_options[$name] = maybe_unserialize($row->option_value);
		}

		return $templately_options;
	}

	public static function backup_option_value($key, $autoload = 'no') {
		$old_value = get_option($key);
		if ($old_value) {
			update_option("__templately_$key", $old_value, $autoload);
		}
		else {
			add_option("__templately_$key", $old_value, '', $autoload);
		}
	}

	public static function update_option($key, $value, $autoload = 'no') {
		self::backup_option_value($key, $autoload);
		return update_option($key, $value, $autoload);
	}

	/**
	 * Create the WordPress page an archive-type template attaches to, and wire up
	 * the matching WP/WooCommerce/LearnDash setting.
	 *
	 * Shared by the FSI Templates runner and single-template Library imports so both
	 * produce the same companion page + settings (page_for_posts,
	 * woocommerce_shop_page_id, LearnDash courses slug).
	 *
	 * @param array  $template_settings Needs 'type'; optional 'title' and 'page_settings.archive_page_id'.
	 * @param string $platform          'elementor' | 'gutenberg'.
	 * @param array  $manifest          FSI manifest (optional). Only used to skip creation when the
	 *                                  archive page is already part of the imported content.
	 *
	 * @return false|int New page ID, or false on skip/failure.
	 */
	public static function create_archive_page( $template_settings, $platform, $manifest = [] ) {
		try {
			$archive_page_id = $template_settings['page_settings']['archive_page_id'] ?? null;
			if ( $archive_page_id && ! empty( $manifest['content']['page'][ $archive_page_id ] ) ) {
				return false;
			}

			$type = $template_settings['type'];

			$archive_page = wp_insert_post( [
				'post_title'    => $template_settings['title'] ?? ucfirst( $type ) . ' - (by Templately)',
				'post_status'   => 'publish',
				'post_type'     => 'page',
				'post_content'  => '',
				'page_template' => $platform === 'elementor' ? 'elementor_header_footer' : PageTemplates::TEMPLATE_HEADER_FOOTER,
			] );

			if ( is_wp_error( $archive_page ) ) {
				return false;
			}

			if ( $type === 'archive' ) {
				self::update_option( 'page_for_posts', $archive_page );
			}

			if ( $type === 'product_archive' ) {
				self::update_option( 'woocommerce_shop_page_id', $archive_page );
			}

			if ( $type === 'course_archive' ) {
				// get page slug from $archive_page id and update learndash_settings_permalinks option to courses.
				$post_name = get_post_field( 'post_name', $archive_page );

				if ( class_exists( '\LearnDash_Settings_Section' ) ) {
					$section = \LearnDash_Settings_Section::get_section_instance( 'LearnDash_Settings_Section_Permalinks' );
					if ( ! empty( $section ) ) {
						$section->set_setting( 'courses', $post_name );
						if ( function_exists( 'learndash_setup_rewrite_flush' ) ) {
							learndash_setup_rewrite_flush();
						}
					}
				}
			}

			return $archive_page;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Create a single-page Library template carrying a post-content widget/block,
	 * so a fluent_product_single import has a page template to render into.
	 *
	 * Shared by the FSI Templates runner and single-template Library imports.
	 *
	 * @param string $platform 'elementor' | 'gutenberg'.
	 *
	 * @return void
	 */
	public static function create_page_template( $platform ) {
		try {
			$meta = [];
			$data = [];

			$post_data = [
				'post_title'  => 'Single Page - (by Templately)',
				'post_status' => 'publish',
				'post_type'   => 'templately_library',
			];

			if ( $platform === 'elementor' ) {
				$meta['_wp_page_template'] = 'elementor_header_footer';
				$data                      = json_decode( '{"content":[{"id":"4a86515d","settings":[],"elements":[{"id":"30a46db1","settings":{"content_width":"full"},"elements":[],"isInner":false,"widgetType":"tl-post-content","elType":"widget"}],"isInner":false,"elType":"container"}],"settings":{"template":"elementor_header_footer"},"metadata":[]}', true );
			} elseif ( $platform === 'gutenberg' ) {
				$meta['_wp_page_template'] = PageTemplates::TEMPLATE_HEADER_FOOTER;
				$data                      = [ 'content' => '<!-- wp:post-content /-->' ];
			}

			$factory  = new TemplateFactory( $platform );
			$template = $factory->create( 'page_single', $post_data, $meta );
			$template->import( $data );
		} catch ( \Exception $e ) {
			return;
		}
	}

	/**
	 * Run the companion-content side effects for a freshly imported Library template.
	 *
	 * Dispatches by resolved Builder type:
	 *   - archive / product_archive / course_archive → attached WP page + settings
	 *   - fluent_product_single                      → single-page template
	 *
	 * Convenience wrapper for single-template imports, which have no FSI manifest.
	 *
	 * @param string $type     Resolved Builder type key.
	 * @param string $title    Template title (used for the created page).
	 * @param string $platform 'elementor' | 'gutenberg'.
	 *
	 * @return false|int|null Archive page ID for archive types, null otherwise.
	 */
	public static function create_companion_content( $type, $title, $platform ) {
		if ( in_array( $type, [ 'archive', 'product_archive', 'course_archive' ], true ) ) {
			return self::create_archive_page( [ 'title' => $title, 'type' => $type ], $platform );
		}

		if ( $type === 'fluent_product_single' ) {
			self::create_page_template( $platform );
		}

		return null;
	}

	public static function import_page_settings( $id, $settings ) {
		$extra_settings = [
			'page_on_front' => [
				'show_on_front' => 'page'
			]
		];
		if ( isset( $settings['page_for_posts'] ) && $settings['page_for_posts'] ) {
			self::update_option( 'page_for_posts', $id );
		}
		if ( isset( $settings['show_on_front'] ) && $settings['show_on_front'] ) {
			self::update_option( 'page_on_front', $id );
			self::update_option( 'show_on_front', 'page' );
		}
		if ( ! empty( $settings['page_settings'] ) ) {
			foreach ( $settings['page_settings'] as $option_name => $val ) {
				$__val = $id;
				if($option_name === 'fluent_cart_store_settings'){
					$__val = $val;
				}
				self::update_option( $option_name, $__val );
				if ( array_key_exists( $option_name, $extra_settings ) ) {
					foreach ( $extra_settings[ $option_name ] as $name => $value ) {
						self::update_option( $name, $value );
					}
				}
			}
		}
	}

	/**
	 * Get a remote logo URL from the supported import payload shapes.
	 *
	 * @param mixed $logo A URL string or an array containing a URL.
	 * @return string
	 */
	public static function get_logo_url( $logo ) {
		if ( is_string( $logo ) ) {
			return $logo;
		}

		if ( is_array( $logo ) && isset( $logo['url'] ) && is_string( $logo['url'] ) ) {
			return $logo['url'];
		}

		return '';
	}

	/**
	 * The attachment the imported site's logo should point at, or null to leave the
	 * site's current logo as it is.
	 *
	 * In order: the logo the user chose in the customizer (a media library id, a data
	 * URL or a URL); else the pack's own logo (its settings.json `logo`/`site_logo`),
	 * which the import has normally brought in already. The wizard sends the string
	 * "null" for a logo the user left alone (FormData), so that, an empty value and
	 * anything that is not a logo mean "not chosen". Owner, 2026-12-02: if the pack's
	 * logo cannot be found or downloaded, keep the user's existing site logo, so a
	 * placeholder is never returned.
	 *
	 * @param mixed  $requested  The customizer's `logo` value.
	 * @param mixed  $pack_logo  The pack's logo from settings.json ({ url, id|attachment_id } or a URL).
	 * @param string $session_id Import session.
	 * @return array|null [ 'id' => int, 'url' => string ]
	 */
	public static function resolve_import_logo( $requested, $pack_logo, $session_id ) {
		$requested_id = is_array( $requested ) ? absint( $requested['id'] ?? 0 ) : 0;
		if ( $requested_id && self::is_logo_attachment( $requested_id ) ) {
			return [ 'id' => $requested_id, 'url' => (string) wp_get_attachment_url( $requested_id ) ];
		}

		$requested_url = self::logo_url_or_empty( $requested );

		// A logo picked from this site's media library in the customizer arrives as its URL.
		// Use that attachment as it is: downloading the site's own file again makes a copy,
		// and on a local site the safe HTTP client refuses the loopback address, so the
		// chosen logo was dropped for the pack's (tester report on 3.9.3, 2026-12-06).
		if ( '' !== $requested_url && 0 !== strpos( $requested_url, 'data:' ) ) {
			$local_id = attachment_url_to_postid( $requested_url );
			if ( $local_id && self::is_logo_attachment( $local_id ) ) {
				return [ 'id' => $local_id, 'url' => (string) wp_get_attachment_url( $local_id ) ];
			}
		}

		if ( '' !== $requested_url ) {
			$logo = 0 === strpos( $requested_url, 'data:image/' )
				? self::upload_logo_base64( $requested_url, $session_id )
				: self::upload_logo( $requested_url, $session_id );
			if ( ! empty( $logo['id'] ) && self::is_logo_attachment( $logo['id'] ) ) {
				return $logo;
			}
		}

		$pack_url = self::logo_url_or_empty( $pack_logo );
		if ( '' !== $pack_url && 0 !== strpos( $pack_url, 'data:' ) ) {
			$logo = self::upload_logo( $pack_url, $session_id );
			if ( ! empty( $logo['id'] ) && self::is_logo_attachment( $logo['id'] ) ) {
				return $logo;
			}
		}

		return null;
	}

	/**
	 * A logo URL from a payload, or '' for one that names no logo ("null", "false",
	 * "undefined", empty).
	 *
	 * @param mixed $logo Logo payload.
	 * @return string
	 */
	private static function logo_url_or_empty( $logo ) {
		$url = trim( self::get_logo_url( $logo ) );
		if ( in_array( strtolower( $url ), [ '', 'null', 'false', 'undefined', '0' ], true ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Whether an attachment can be the site logo: a real image, and not the placeholder
	 * the import shows for an image it could not download.
	 *
	 * @param int $id Attachment id.
	 * @return bool
	 */
	private static function is_logo_attachment( $id ) {
		$id = (int) $id;

		return $id > 0
			&& 'attachment' === get_post_type( $id )
			&& wp_attachment_is_image( $id )
			&& (int) get_option( ImageFallback::PLACEHOLDER_OPTION, 0 ) !== $id;
	}

	/**
	 * This site's URL for a plugin file a pack names on its demo host, or '' when this
	 * site has no such file.
	 *
	 * Block markup can carry a plugin's own asset as a URL on the demo site (Essential
	 * Blocks' play icon in `data-playicon`: `https://<demo>/wp-content/plugins/
	 * essential-blocks/assets/images/adv-video-playicon.svg`). The plugin is on this site
	 * too, so its own copy is used, as the importer does for `wp-includes/images`.
	 *
	 * @param string $url Image URL from the content.
	 * @return string
	 */
	public static function local_plugin_asset_url( $url ) {
		if ( ! is_string( $url ) || ! preg_match( '#^https?://[^?\#]*?/wp-content/plugins/([A-Za-z0-9_.-]+)/([^?\#]+)(\?[^\#]*)?$#', $url, $m ) ) {
			return '';
		}

		$relative = $m[1] . '/' . $m[2];
		if ( in_array( '..', explode( '/', $relative ), true ) || '.' === $m[1] || '..' === $m[1] ) {
			return '';
		}

		$base = realpath( WP_PLUGIN_DIR );
		$file = realpath( WP_PLUGIN_DIR . '/' . $relative );
		if ( false === $base || false === $file || 0 !== strpos( $file, trailingslashit( $base ) ) || ! is_file( $file ) ) {
			return '';
		}

		return plugins_url( $relative ) . ( isset( $m[3] ) ? $m[3] : '' );
	}

	public static function upload_logo($url, $session_id) {
		if(empty($url)) {
			return ['error' => __('URL is empty', 'templately')];
		}

		// The import usually brought this image in already (a pack's logo is one of its
		// attachments): use that one, without a second download.
		$saved_id = ( new WPImport( null, [ 'fetch_attachments' => true, 'session_id' => $session_id ] ) )->saved_image_id( $url );
		if ( $saved_id ) {
			return [
				'id'  => $saved_id,
				'url' => esc_url_raw( wp_get_attachment_url( $saved_id ) ),
			];
		}

		// Validate URL and ensure scheme is present
		if ( ! wp_http_validate_url( $url ) || !parse_url( $url, PHP_URL_SCHEME ) ) {
			return ['error' => __('Invalid URL', 'templately')];
		}

		$post_data     = self::prepare_post_data($url);
		$wp_importer   = new WPImport( null, ['fetch_attachments' => true, 'session_id' => $session_id] );
		$attachment_id = $wp_importer->process_attachment($post_data, $url);

		if(is_wp_error($attachment_id)){
			return ['error' => $attachment_id->get_error_message()];
		}

		return [
			'id'  => (int) $attachment_id,
			'url' => esc_url_raw(wp_get_attachment_url($attachment_id)),
		];
	}

	/**
	 * Upload base64 encoded image to media library
	 *
	 * @param string $base64 Base64 encoded image data (with or without data URI scheme)
	 * @param string $session_id Session ID for tracking (reserved for future use)
	 * @return array Array with 'id' and 'url' on success, or ['error' => message] on failure
	 */
	public static function upload_logo_base64($base64, $session_id = null) {
		if(empty($base64)) {
			return ['error' => __('Base64 is empty', 'templately')];
		}

		// Upload the base64 image
		$attachment_id = self::upload_base64_image($base64);

		if(is_wp_error($attachment_id)){
			return ['error' => $attachment_id->get_error_message()];
		}

		return [
			'id'  => (int) $attachment_id,
			'url' => esc_url_raw(wp_get_attachment_url($attachment_id)),
		];
	}

	/**
	 * Upload base64 encoded image without dependency on prepare_post_data
	 * Handles MIME type detection and proper file extension assignment
	 *
	 * @param string $base64 Base64 encoded image data (with or without data URI scheme)
	 * @return int|\WP_Error Attachment ID on success, WP_Error on failure
	 */
	public static function upload_base64_image($base64) {
		// Strip data URL prefix if present (e.g., "data:image/png;base64,")
		if (strpos($base64, 'data:image/') === 0) {
			$base64_parts = explode(',', $base64, 2);
			if (isset($base64_parts[1])) {
				$base64 = $base64_parts[1];
			}
		}

		// Decode base64 string
		$decoded_image = base64_decode($base64, true);
		if ($decoded_image === false) {
			return new \WP_Error('invalid_base64', __('Invalid base64 data.', 'templately'));
		}

		// Detect MIME type from decoded image data
		$mime_type = self::detect_mime_type_from_data($decoded_image);
		if (empty($mime_type)) {
			return new \WP_Error('unknown_mime_type', __('Unable to determine image MIME type.', 'templately'));
		}

		// Get file extension from MIME type
		$extension = self::get_file_extension_by_mime_type($mime_type);
		if (empty($extension)) {
			return new \WP_Error('unsupported_mime_type', __('Unsupported image MIME type.', 'templately'));
		}

		// Generate unique filename
		$filename = 'templately-logo-' . \wp_generate_uuid4() . '.' . $extension;

		// Get upload directory
		$upload_dir = \wp_upload_dir();
		if (!$upload_dir['error']) {
			$upload_path = $upload_dir['path'] . '/' . $filename;
		} else {
			return new \WP_Error('upload_dir_error', __('Unable to access upload directory.', 'templately'));
		}

		// Write decoded image to file
		if (file_put_contents($upload_path, $decoded_image) === false) {
			return new \WP_Error('upload_error', __('Error uploading image.', 'templately'));
		}

		// Create attachment post
		$attachment_data = [
			'post_mime_type' => $mime_type,
			'post_title'     => \sanitize_file_name(pathinfo($filename, PATHINFO_FILENAME)),
			'post_content'   => '',
			'post_status'    => 'inherit',
		];

		$attachment_id = \wp_insert_attachment($attachment_data, $upload_path);
		if (is_wp_error($attachment_id)) {
			return $attachment_id;
		}

		// Ensure WordPress image functions are available
		// These functions are defined in wp-admin/includes/image.php which is not always loaded
		if (!function_exists('wp_generate_attachment_metadata')) {
			require_once(ABSPATH . 'wp-admin/includes/image.php');
		}

		// Generate and update attachment metadata
		$metadata = \wp_generate_attachment_metadata($attachment_id, $upload_path);
		\wp_update_attachment_metadata($attachment_id, $metadata);

		return $attachment_id;
	}

	/**
	 * Detect MIME type from image data
	 * Uses finfo_buffer if available, otherwise falls back to getimagesizefromstring
	 *
	 * @param string $image_data Raw image data
	 * @return string|null MIME type or null if unable to detect
	 */
	private static function detect_mime_type_from_data($image_data) {
		// Try using finfo_buffer first (most reliable)
		if (function_exists('finfo_buffer')) {
			$finfo = finfo_open(FILEINFO_MIME_TYPE);
			if ($finfo) {
				$mime_type = finfo_buffer($finfo, $image_data);
				finfo_close($finfo);
				if ($mime_type && strpos($mime_type, 'image/') === 0) {
					return $mime_type;
				}
			}
		}

		// Fallback: use getimagesizefromstring
		if (function_exists('getimagesizefromstring')) {
			$image_info = @getimagesizefromstring($image_data);
			if ($image_info && isset($image_info['mime'])) {
				return $image_info['mime'];
			}
		}

		return null;
	}

	/**
	 * Get file extension by MIME type
	 * Uses WordPress built-in functions for MIME type to extension conversion
	 *
	 * @since 3.4.5
	 * @param string $mime_type MIME type (e.g., 'image/png')
	 * @return string|null File extension without dot, or null if not found
	 */
	private static function get_file_extension_by_mime_type($mime_type) {
		// Use WordPress core function if available (WordPress 5.8.1+)
		// wp_get_default_extension_for_mime_type() returns the default file extension for a given MIME type
		if (function_exists('wp_get_default_extension_for_mime_type')) {
			return \wp_get_default_extension_for_mime_type($mime_type);
		}

		// Fallback for WordPress < 5.8.1
		// Use wp_get_mime_types() which returns array with extensions as keys and MIME types as values
		// Example: ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', ...]
		$wp_mime_types = \wp_get_mime_types();

		// Flip the array to get MIME type as key and extensions as value
		$mime_map = array_flip($wp_mime_types);

		if (isset($mime_map[$mime_type])) {
			$extensions = $mime_map[$mime_type];
			// Get first extension if multiple are available (e.g., 'jpg|jpeg|jpe' -> 'jpg')
			return strtok($extensions, '|');
		}

		return null;
	}

    /**
     * Inserts a template into the Gutenberg editor.
     *
     * @param mixed $data
     * @param int $postId
     * @return array
     */
    public static function import_and_replace_attachments($content, $postId = 0, $attachment_options = []) {
        // An image that cannot be downloaded becomes a placeholder (ImageFallback).
        ImageFallback::start();
        ImageFallback::learn( is_string( $content ) ? $content : '' );

        // Resolve the Gutenberg import helper via the platform filter seam.
        $helper = self::get_json_helper( 'gutenberg' );

		// get_json_helper() falls back to ElementorHelper when no gutenberg helper is
		// registered, and set_attachment_options() only exists on GutenbergHelper.
		if ( ! empty( $attachment_options ) && method_exists( $helper, 'set_attachment_options' ) ) {
			$helper->set_attachment_options( $attachment_options );
		}

		if ( ! empty( $attachment_options ) ) {
			$helper->set_attachment_options( $attachment_options );
		}

		$data = [
			'content' => $content,
		];

        // Organize URLs from the content
        $organizedUrls = $helper->parse_images($data['content']);
		if(empty($organizedUrls)){
			return $content;
		}

        // Define template settings
        $template_settings = [
            'post_id'       => $postId,
            '__attachments' => $organizedUrls,
        ];

        // Map post IDs and disable logging
        $helper->map_post_ids[$postId] = $postId;
        $helper->shouldLog = false;

        // Prepare the helper with the data and settings
        $helper->prepare($data, $template_settings);

        // Update the content in the data array
        $content = wp_unslash($helper->get_content());

        return $content;
    }

	public static function prepare_post_data($image_url, $post_parent = null, $logger = null) {
		$filetype = wp_check_filetype(basename($image_url));
		if (!$filetype['type']) {
			if(is_callable($logger)){
				// call the logger function
				call_user_func($logger, 'prepare', 'Error: Unable to determine the file type.', -1, 'eventLog');
			}
			return null;
		}

		$post_data = array(
			'post_title'     => basename($image_url),
			'post_content'   => '',
			'post_status'    => 'inherit',
			'post_mime_type' => $filetype['type'],
			'guid'           => $image_url,
		);

		if($post_parent){
			$post_data['post_parent'] = $post_parent; // Set the parent post
		}

		if (preg_match('%wp-content/uploads/([0-9]{4}/[0-9]{2})%', $image_url, $matches)) {
			$post_data['upload_date'] = $matches[1];
		}
		else{
			$post_data['upload_date'] = date('Y/m');
		}

		return $post_data;
	}

	/**
	 * Clean up directory using RecursiveIteratorIterator approach
	 * This method handles directory cleanup with proper validation
	 *
	 * @param string $dir_path The directory path to clean up
	 * @return bool True on success, false on failure
	 */
	public static function cleanup_directory($dir_path) {
		if (empty($dir_path) || !file_exists($dir_path) || !is_dir($dir_path)) {
			return false;
		}

		try {
			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir_path, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ($files as $fileinfo) {
				$todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
				$todo($fileinfo->getRealPath());
			}

			rmdir($dir_path);
			return true;
		} catch (Exception $e) {
			return false;
		}
	}

}
