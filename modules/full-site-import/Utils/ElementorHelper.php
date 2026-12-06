<?php

namespace Templately\Modules\FullSiteImport\Utils;

use Templately\Modules\FullSiteImport\WPImport;
use Templately\Modules\ThemeBuilder\Types\BaseTemplate;
use Templately\Utils\Helper;

class ElementorHelper extends ImportHelper {
	/**
	 * An image URL inside markup or CSS. Based on GutenbergHelper::IMAGE_URL_PATTERN, but
	 * a URL also ends at `(` and `)` (and its path at `;`), so minified CSS or an inline
	 * style with several `url(...)` yields one URL each instead of one span from the first
	 * to the last. A query may still hold `;` (`&amp;`) but ends at an HTML-entity
	 * quote (`&quot;`, `&#039;`, `&#39;`, `&#34;`), which closes a quoted value.
	 */
	const IMAGE_URL_PATTERN = '/(https?:\/\/[^\s<>"\'();]+\.(jpg|jpeg|gif|png|svg|webp|ico|tiff|tif)(?:\?(?:(?!&quot;|&#0?39;|&#34;)[^\s<>"\'()])*)?)/i';

	protected $content;

	/**
	 * Request limits for one content image pass, unless set_attachment_options() overrides
	 * them: the values Gutenberg::insert() uses for a template insert (8 s per request, no
	 * retry, 20 s for the pass). WPImport's own defaults (300 s, 3 attempts) would let one
	 * slow host hold an import step for 15 minutes.
	 */
	const CONTENT_IMAGE_TIMEOUT    = 8;
	const CONTENT_IMAGE_RETRIES    = 0;
	const CONTENT_IMAGE_TIME_LIMIT = 20;

	/**
	 * WPImport limits for content image downloads that override the defaults above
	 * (see set_attachment_options()).
	 *
	 * @var array
	 */
	private $attachment_options = [];

	/**
	 * Folder of the extracted pack, read for the asset host bases it names.
	 *
	 * @var string
	 */
	private $pack_dir = '';

	/**
	 * Asset host bases found in a pack, per pack folder: [ dir => [ site number => base ] ].
	 *
	 * @var array
	 */
	private static $asset_bases = [];

	protected $post_id;

	private $nav_menus = [];

	private $ea_post_widgets = [
		"eael-post-grid",
		"eael-post-list",
		"eael-post-timeline",
		"eael-content-timeline",
		"eael-dynamic-filterable-gallery",
		"eael-post-carousel",
		"eael-post-block",
		"eael-woo-product-carousel",
		"eael-woo-product-slider"
	];

	private $el_post_widgets = [
		'posts',
		'portfolio',
		'archive-posts',
		'woocommerce-products'
	];

	/**
	 * Source site URL of the pack being imported (from manifest `site`). Absolute
	 * links in Elementor data that point here are rewritten to this site on import.
	 *
	 * @var string
	 */
	private $source_url = '';

	/**
	 * Path component of the source site URL, un-trailing-slashed — i.e. the
	 * subdirectory/subsite prefix of a multisite demo (e.g. `/readspire`). Empty
	 * when the source site lives at the domain root. Used to strip the demo
	 * subdirectory off relative links before resolving their slug.
	 *
	 * @var string
	 */
	private $source_path = '';

	/**
	 * Map of the pack's ORIGINAL page slug => the imported page's permalink on THIS
	 * site, e.g. `[ 'about-us' => 'https://mysite.test/about-us-2/' ]`. Built by the
	 * Finalizer (where map_post_ids + permalinks are final) and pushed in via
	 * set_source_pages(). Keyed by the demo slug because that is what stored links
	 * still carry; the value reflects the imported slug even when WordPress changed
	 * it on conflict — which is the whole point of resolving by slug.
	 *
	 * @var array
	 */
	private $source_pages = [];

	/**
	 * Number of link URLs rewritten by the most recent replace_source_urls() call.
	 *
	 * @var int
	 */
	private $url_rewrite_count = 0;

	/**
	 * @param $template_json
	 * @param $template_settings
	 * @param $extra_content
	 *
	 * @return ElementorHelper
	 */
	public function prepare( $template_json, $template_settings, $extra_content = [], $request_params = []) {

		$extraContent = $extra_content;
		$_data        = [];
		$template_settings['data'] = $template_settings['data'] ?? [];
		foreach ( $template_settings['data'] as $type => $type_data ) {
			if ( empty( $type_data ) ) {
				continue;
			}

			if ( $type == 'nav_menus' ) {
				$this->nav_menus = $type_data;
			}

			if ( $type == 'form' || $type == 'post_type' ) {
				foreach ( $type_data as $plugin => $plugin_data ) {
					if ( $type == 'post_type' ) {
						$_data[ $plugin_data['id'] ] = [
							'type'  => $type,
							'query' => $plugin_data['query']
						];
					} else {
						foreach ( $plugin_data as $value ) {
							if ( empty( $value['settings'] ) ) {
								continue;
							}

							foreach ( $value['settings'] as $key => $v ) {
								// A form that did not import has no new id: the widget keeps its own
								// setting rather than having it overwritten with null.
								if ( ! isset( $extraContent[ $plugin ][ $value['id'] ] ) ) {
									continue;
								}
								$_data[ $value['id'] ][ $key ] = $extraContent[ $plugin ][ $value['id'] ];
							}
						}
					}
					// $this->sse_log('prepare', 'Preparing output for finalize, just a moment...' . $plugin, 1, 'eventLog');
				}
			}
			// $this->sse_log('prepare', 'Preparing output for finalize, just a moment...' . $type, 1, 'eventLog');
		}

		// $content = $template_json;
		$this->json_prepare( $template_json['content'], $_data, $request_params );
		$this->replace_source_urls( $template_json['content'] );
		$this->post_id                    = $this->map_post_ids[ $template_settings['post_id'] ];
		// Images that live only inside HTML/text settings (EA tab and accordion content,
		// text-editor). Elementor's on_import never sees them (ClickUp 86eyg7gr8).
		if ( is_array( $template_json['content'] ) ) {
			$this->import_content_images( $template_json['content'], $this->post_id );
		}
		$this->content                    = $template_json;
		unset($template_settings['conditions']);
		$this->content['import_settings'] = $template_settings;

		return $this;
	}

	public function update() {
		/**
		 * @var BaseTemplate $template
		 */
		if(!empty($this->post_id)){
			$template = templately()->theme_builder::$templates_manager->get( $this->post_id );
			// $this->sse_log('update', 'Updating prepared data, just a moment...', 1, 'eventLog');
			$template->import( $this->content );
		}
		else{
			Helper::log(__("Templately Error code: T001", "templately"));
		}

		$this->nav_menus = [];
		$this->content   = [];
	}

	private function json_prepare( &$elements, $data, $request_params = []) {
		foreach ( $elements as &$element ) {
			if ( ! empty( $data ) ) {
				foreach ( $data as $id => $settings ) {
					if ( $element['id'] == $id ) {
						if ( isset( $settings['type'] ) && $settings['type'] == 'post_type' ) {
							$this->replace_query_data( $element, $settings['query'] );
						} else {
							foreach ( $settings as $key => $value ) {
								$element['settings'][ $key ] = $value;
							}
						}
						unset( $data[ $id ] );
					}
				}
			}

			/**
			 * Menu Update if needed.
			 */
			if ( ! empty( $this->nav_menus ) ) {
				$this->nav_menu_update( $element );
			}

			if ( ! empty( $element['elements'] ) ) {
				$this->json_prepare( $element['elements'], $data, $request_params );
			}
			else if(!empty($request_params['logo']) && isset($request_params['logo_size']) && $request_params['logo_size'] && $element['elType'] === "widget" && $element['widgetType'] === "tl-site-logo"){
				$element['settings']['width'] = [
					'size' => $request_params['logo_size'],
					'unit' => 'px'
				];
				$element['settings']['max-width'] = [
					'size' => '100',
					'unit' => '%'
				];
				$this->sse_log('prepare', 'Site Logo', 1, 'eventLog');
			}

			// $this->sse_log('prepare', 'Preparing output for finalize, just a moment..Preparing output for finalize.', 1, 'eventLog');
		}
	}

	private function nav_menu_update( &$element ) {
		// $this->sse_log('nav-menu', 'Updating nav menus, just a moment...', 1, 'eventLog');
		if ( ! isset( $element['widgetType'] ) ) {
			return;
		}

		switch ( $element['widgetType'] ) {
			case 'eael-simple-menu':
				if(!empty($element['settings']['eael_simple_menu_menu']) && isset($this->map_term_ids[ $element['settings']['eael_simple_menu_menu'] ])){
					$element['settings']['eael_simple_menu_menu'] = $this->map_term_ids[ $element['settings']['eael_simple_menu_menu'] ];
				}
				break;
			case 'eael-advanced-menu':
				if(!empty($element['settings']['eael_advanced_menu_menu']) && isset($this->map_term_ids[ $element['settings']['eael_advanced_menu_menu'] ])){
					$element['settings']['eael_advanced_menu_menu'] = $this->map_term_ids[ $element['settings']['eael_advanced_menu_menu'] ];
				}
				break;
		}
	}

	/**
	 * Set the source site URL (pack origin) used by replace_source_urls().
	 *
	 * @param string $url Usually the manifest `site` value.
	 *
	 * @return self
	 */
	public function set_source_url( $url ) {
		$this->source_url = is_string( $url ) ? $url : '';

		// Demo subdirectory/subsite prefix (e.g. "/readspire" for a subdirectory
		// multisite demo). Stripped off relative links before slug resolution.
		$path              = '' !== $this->source_url ? (string) wp_parse_url( $this->source_url, PHP_URL_PATH ) : '';
		$this->source_path = untrailingslashit( $path );

		return $this;
	}

	/**
	 * Provide the ORIGINAL-slug => imported-permalink map used to resolve links to
	 * the actual imported page (see $source_pages). Without it, replace_source_urls()
	 * still works — it just falls back to the plain home_url() domain swap.
	 *
	 * @param array $map original page slug (lowercase) => permalink on this site.
	 *
	 * @return self
	 */
	public function set_source_pages( $map ) {
		$this->source_pages = is_array( $map ) ? $map : [];

		return $this;
	}

	/**
	 * Number of link URLs the last replace_source_urls() call rewrote.
	 *
	 * @return int
	 */
	public function get_url_rewrite_count() {
		return $this->url_rewrite_count;
	}

	/**
	 * Rewrite links that point at the imported pack's source site so they point at
	 * the matching imported page on THIS site instead.
	 *
	 * Walks the Elementor element tree — child `elements` AND each element's
	 * `settings` recursively, so repeater rows like a Mega Menu's `menu_items[*]`
	 * (and EA Info Box / Button link controls) are all covered — and rewrites every
	 * link-control `url` that originates from the source site.
	 *
	 * For each such link the URL is first reduced to a path relative to the source
	 * site, covering all three forms a demo produces:
	 *  - absolute / protocol-relative pointing at the source host
	 *    (`https://demo.site/readspire/about-us`);
	 *  - root-relative carrying the demo's subdirectory/subsite prefix
	 *    (`/readspire/about-us` — common on subdirectory-multisite demos);
	 *  - already-local (a prior pass turned it into `home_url()/about-us`).
	 * Its last path segment is taken as the page slug, then:
	 *  1. if that slug is in the source_pages map → the link becomes the imported
	 *     page's real permalink (slug-change-proof: get_permalink() reflects the
	 *     post_name WordPress actually assigned, even after a conflict rename);
	 *  2. otherwise it falls back to the plain home_url() domain swap.
	 *
	 * Matching is:
	 *  - scheme-insensitive — http/https (or protocol-relative) drift still matches;
	 *  - boundary-safe — the source host/subdirectory must end at a `/`, `?`, `#` or
	 *    end-of-string, so `example.com` never matches `example.com.evil.com` and the
	 *    `/readspire` prefix never eats `/readspire-blog`;
	 *  - foreign-link-safe — absolute URLs on other domains are left alone, even if
	 *    their last segment happens to collide with an imported slug;
	 *  - idempotent — a link already resolved to a local permalink is left untouched
	 *    on a second pass.
	 *
	 * @param array       $elements   Elementor `content` array (by reference, mutated in place).
	 * @param string|null $source_url Override source URL; defaults to set_source_url().
	 *
	 * @return int Number of URLs rewritten.
	 */
	public function replace_source_urls( &$elements, $source_url = null ) {
		$this->url_rewrite_count = 0;

		$source_url = null !== $source_url ? $source_url : $this->source_url;

		if ( empty( $source_url ) || ! is_array( $elements ) ) {
			return 0;
		}

		// Scheme-relative forms ("//host/path") so http/https drift still matches.
		$source_sr   = $this->scheme_relative( $source_url );
		$target_base = untrailingslashit( home_url() );

		if ( '' === $source_sr || '//' === $source_sr ) {
			return 0;
		}

		// Demo subdirectory prefix (e.g. "/readspire"); honoured even when the source
		// URL is passed in here rather than via set_source_url().
		$source_path = null !== $source_url
			? untrailingslashit( (string) wp_parse_url( $source_url, PHP_URL_PATH ) )
			: $this->source_path;

		$this->rewrite_elements_urls( $elements, $source_sr, $target_base, $source_path );

		return $this->url_rewrite_count;
	}

	/**
	 * Strip the http(s) scheme from a URL, returning its scheme-relative form
	 * ("//host/path") with any trailing slash removed.
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	private function scheme_relative( $url ) {
		$url = untrailingslashit( (string) $url );
		$url = preg_replace( '#^https?:#i', '', $url );

		if ( '' === $url ) {
			return '';
		}

		// Normalise a bare "host/path" (no scheme at all) to "//host/path".
		return strpos( $url, '//' ) === 0 ? $url : '//' . ltrim( $url, '/' );
	}

	private function rewrite_elements_urls( &$elements, $source_sr, $target_base, $source_path ) {
		foreach ( $elements as &$element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( ! empty( $element['settings'] ) && is_array( $element['settings'] ) ) {
				$this->rewrite_settings_urls( $element['settings'], $source_sr, $target_base, $source_path );
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$this->rewrite_elements_urls( $element['elements'], $source_sr, $target_base, $source_path );
			}
		}
		unset( $element );
	}

	private function rewrite_settings_urls( &$node, $source_sr, $target_base, $source_path ) {
		// Elementor link controls carry a `url` string ({ url, is_external, nofollow,
		// custom_attributes } — or, for some controls, just { url }). Media/attachment
		// controls also carry a `url`, but always alongside an `id`/`source`; excluding
		// those leaves images untouched while still covering link controls that omit
		// `is_external`.
		if ( isset( $node['url'] ) && is_string( $node['url'] )
			&& ! isset( $node['id'] ) && ! isset( $node['source'] ) ) {
			$node['url'] = $this->swap_source_url( $node['url'], $source_sr, $target_base, $source_path );
		}

		foreach ( $node as &$value ) {
			if ( is_array( $value ) ) {
				$this->rewrite_settings_urls( $value, $source_sr, $target_base, $source_path );
			}
		}
		unset( $value );
	}

	/**
	 * Rewrite a single link URL from the source site to the matching imported page
	 * on this site. Returns the URL unchanged when it does not originate from the
	 * source site, so foreign links, mailto:/tel:/#fragment links and already-local
	 * links are safe.
	 *
	 * @param string $url         The control URL to (maybe) rewrite.
	 * @param string $source_sr   Scheme-relative source base ("//host/subdir").
	 * @param string $target_base This site's base (home_url(), with scheme, no trailing slash).
	 * @param string $source_path Demo subdirectory prefix ("/readspire") or '' at root.
	 *
	 * @return string
	 */
	private function swap_source_url( $url, $source_sr, $target_base, $source_path ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$stripped  = preg_replace( '#^https?:#i', '', $url );
		$target_sr = $this->scheme_relative( $target_base );

		// (1) Absolute / protocol-relative URL pointing at the SOURCE host (+subdir).
		if ( strpos( $stripped, $source_sr ) === 0 ) {
			$rest = substr( $stripped, strlen( $source_sr ) );

			// Boundary so "//example.com" never matches "//example.com.evil.com".
			if ( ! $this->is_url_boundary( $rest ) ) {
				return $url;
			}

			return $this->resolve_rest( $rest, $target_base, true, $url );
		}

		// (2) Absolute URL already on THIS site (e.g. a prior pass rewrote it) —
		// only slug-resolve (to fix a changed slug); never blind-swap it again.
		if ( strpos( $stripped, $target_sr ) === 0 ) {
			$rest = substr( $stripped, strlen( $target_sr ) );

			if ( ! $this->is_url_boundary( $rest ) ) {
				return $url;
			}

			return $this->resolve_rest( $rest, $target_base, false, $url );
		}

		// (3) Root-relative path ("/...", not protocol-relative "//...").
		if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			// Carries the demo subdirectory prefix → strip it (boundary-safe) and
			// treat as a source link so an unmatched slug still loses the prefix.
			if ( '' !== $source_path && strpos( $url, $source_path ) === 0
				&& $this->is_url_boundary( substr( $url, strlen( $source_path ) ) ) ) {
				return $this->resolve_rest( substr( $url, strlen( $source_path ) ), $target_base, true, $url );
			}

			// Plain site-relative path (no demo prefix) — already resolves to this
			// host, so only slug-resolve; leave it untouched if there is no match.
			return $this->resolve_rest( $url, $target_base, false, $url );
		}

		// Foreign absolute URL, mailto:/tel:/#fragment, etc. — leave untouched.
		return $url;
	}

	/**
	 * Resolve a source-relative path ("/about-us", "/about-us?x=1#y") to a final URL.
	 * Looks up the path's last segment in the source_pages slug map first; on a miss
	 * either domain-swaps to home_url() ($blind_fallback) or returns the URL as-is.
	 *
	 * @param string $rest           Path relative to the source/target origin (leading "/").
	 * @param string $target_base     This site's base (home_url(), no trailing slash).
	 * @param bool   $blind_fallback  When no slug matches, swap to $target_base . $rest.
	 * @param string $original_url    The URL to return when nothing applies.
	 *
	 * @return string
	 */
	private function resolve_rest( $rest, $target_base, $blind_fallback, $original_url ) {
		// Split off ?query / #fragment so they can be carried onto the permalink.
		$cut    = strcspn( $rest, '?#' );
		$path   = substr( $rest, 0, $cut );
		$suffix = substr( $rest, $cut );

		// Last non-empty path segment = the page slug (post_name).
		$segments = array_filter( explode( '/', $path ), 'strlen' );
		$slug     = empty( $segments ) ? '' : strtolower( (string) end( $segments ) );

		if ( '' !== $slug && isset( $this->source_pages[ $slug ] ) ) {
			$this->url_rewrite_count++;

			// Permalink keeps its own trailing slash; ?query/#fragment (if any) ride along.
			return '' === $suffix
				? $this->source_pages[ $slug ]
				: untrailingslashit( $this->source_pages[ $slug ] ) . $suffix;
		}

		if ( $blind_fallback ) {
			$this->url_rewrite_count++;

			return $target_base . $rest;
		}

		return $original_url;
	}

	/**
	 * True when $rest is empty or starts at a URL path/query/fragment boundary.
	 *
	 * @param string $rest
	 *
	 * @return bool
	 */
	private function is_url_boundary( $rest ) {
		return '' === $rest || strpos( '/?#', $rest[0] ) !== false;
	}

	private function replace_query_data( &$element, $data ) {
		// $this->sse_log('query', 'Finalizing query data, just a moment...', 1, 'eventLog');
		if ( ! empty( $element['widgetType'] ) ) {
			if ( in_array( $element['widgetType'], $this->ea_post_widgets ) ) {
				if ( ! empty( $data['tax_query'] ) ) {
					foreach ( $data['tax_query'] as $key => $tax_query ) {
						if ( $key === 'relation' ) {
							continue;
						}
						if ( isset( $element['settings'][ $tax_query['taxonomy'] . '_ids' ] ) ) {
							$new_ids = [];
							foreach ( $element['settings'][ $tax_query['taxonomy'] . '_ids' ] as $id ) {
								if ( isset( $this->map_term_ids[ $id ] ) ) {
									$new_ids[] = $this->map_term_ids[ $id ];
								}
							}
							$element['settings'][ $tax_query['taxonomy'] . '_ids' ] = $new_ids;
						}
					}
				}
				if ( ! empty( $element['settings']['authors'] ) ) {
					$element['settings']['authors'] = [ get_current_user_id() ];
				}
			}
			if ( in_array( $element['widgetType'], $this->el_post_widgets ) ) {
				if ( ! empty( $data['tax_query'] ) ) {
					$this->replace_term_ids( $element, [
						'posts_include_term_ids',
						'posts_exclude_term_ids',
						'query_include_term_ids',
						'query_exclude_term_ids',
					] );

				}
				if ( ! empty( $data['author__in'] ) ) {
					$keys = [ 'posts_include_authors', 'query_include_authors' ];
					foreach ( $keys as $key ) {
						if ( isset( $element['settings'][ $key ] ) ) {
							$element['settings'][ $key ] = [ get_current_user_id() ];
						}
					}
				}
			}
			if ( $element['widgetType'] == 'eael-woo-product-gallery' ) {
				$this->replace_term_ids( $element, [ 'eael_product_gallery_categories', 'eael_product_gallery_tags' ] );

			}
			if ( $element['widgetType'] == 'eicon-woocommerce' ) {
				$this->replace_term_ids( $element, [ 'eael_product_grid_categories' ] );
			}
		}
	}

	private function replace_term_ids( &$element, $keys ) {
		foreach ( $keys as $key ) {
			// $this->sse_log('terms', 'Finalizing term ids, just a moment...', 1, 'eventLog');
			if ( ! empty( $element['settings'][ $key ] ) ) {
				$new_ids = [];
				foreach ( $element['settings'][ $key ] as $id ) {
					if ( isset( $this->map_term_ids[ $id ] ) ) {
						$new_ids[] = $this->map_term_ids[ $id ];
					}
				}
				if(!empty($new_ids)){
					$element['settings'][ $key ] = $new_ids;
				}
			}

		}
	}

	/**
	 * Find the Templately-hosted image URLs inside an Elementor tree's string settings.
	 *
	 * Media controls (`{ url, id }`, `{ url, source }`, `{ url }`) are skipped: Elementor's own
	 * `on_import` downloads those, and touching them here would download twice.
	 * What is left is every other string (WYSIWYG and HTML settings such as EA Advanced
	 * Tabs / Advanced Accordion tab content, text, custom CSS), where an image is only
	 * reachable as a URL in the markup (ClickUp 86eyg7gr8).
	 *
	 * Same shape as GutenbergHelper::parse_images(): base URL => the URLs seen for it,
	 * a `-WxH` size variant grouped under its base.
	 *
	 * @param array|mixed $elements Elementor `content` array. Anything else yields [].
	 *
	 * @return array<string, string[]>
	 */
	public function parse_images( $elements ) {
		if ( ! is_array( $elements ) ) {
			return [];
		}

		$organized = [];
		$logger    = [ $this, 'sse_log' ];
		$this->walk_string_settings( $elements, function ( $value ) use ( &$organized, $logger ) {
			foreach ( self::find_image_urls( $value, $logger ) as $url ) {
				$base = self::strip_size_suffix( $url );
				if ( ! isset( $organized[ $base ] ) || ! in_array( $url, $organized[ $base ], true ) ) {
					$organized[ $base ][] = $url;
				}
			}

			return $value;
		} );

		return $organized;
	}

	/**
	 * Download the Templately-hosted images found in string settings and point the
	 * markup at the local copies.
	 *
	 * Downloads go through WPImport::process_attachment() (wp_safe_remote_get, the
	 * attachment prefetcher, size and type checks). An image already on the site is
	 * matched by its `_elementor_source_image_hash` and not downloaded again, so a URL
	 * shared by several settings, pages or a media control is fetched once. A `-WxH`
	 * variant maps to the matching size of the same attachment (generated if missing,
	 * as the Gutenberg path does), or to its full file. In an `<img>` tag that now
	 * points at attachment N, a `wp-image-<old id>` class becomes `wp-image-N`.
	 *
	 * @param array      $elements  Elementor `content` array, rewritten in place.
	 * @param int|string $parent_id Post the new attachments belong to.
	 *
	 * @return int Number of images now served from the media library.
	 */
	public function import_content_images( &$elements, $parent_id = 0 ) {
		$this->relocate_moved_uploads( $elements );

		$organized = $this->parse_images( $elements );
		if ( empty( $organized ) ) {
			return 0;
		}

		// The deadline is per pass (per page or template), so it is computed here rather
		// than once per runner, where it would expire for every page after the first.
		$options = array_merge( [
			'attachment_timeout'  => self::CONTENT_IMAGE_TIMEOUT,
			'attachment_retries'  => self::CONTENT_IMAGE_RETRIES,
			'attachment_deadline' => microtime( true ) + self::CONTENT_IMAGE_TIME_LIMIT,
		], $this->attachment_options );

		$importer = new WPImport( null, array_merge( [
			'session_id'        => $this->session_id,
			'fetch_attachments' => true,
		], $options ) );
		$importer->prefetch_attachments( array_keys( $organized ) );

		$deadline = ! empty( $options['attachment_deadline'] )
			? (float) $options['attachment_deadline']
			: null;

		$url_map = [];
		$id_map  = [];

		foreach ( $organized as $base => $urls ) {
			if ( $deadline && microtime( true ) >= $deadline ) {
				// Say how many and which images stay hot-linked: a template the Finalizer
				// does not revisit keeps them remote while the import reports success.
				$remaining = array_keys( array_slice( $organized, array_search( $base, array_keys( $organized ), true ), null, true ) );
				$this->sse_log(
					'warning',
					sprintf(
						/* translators: 1: number of images, 2: comma-separated image URLs. */
						_n(
							'Import time limit reached: %1$d image keeps its remote URL: %2$s',
							'Import time limit reached: %1$d images keep their remote URL: %2$s',
							count( $remaining ),
							'templately'
						),
						count( $remaining ),
						implode( ', ', array_map( 'esc_url_raw', $remaining ) )
					),
					-1,
					'eventLog'
				);
				break;
			}

			// A plugin's own file this site has: use this site's copy, never a download.
			$local_asset = Utils::local_plugin_asset_url( $base );
			if ( '' !== $local_asset ) {
				foreach ( $urls as $url ) {
					$url_map[ $url ] = $local_asset;
				}
				$url_map[ $base ] = $local_asset;
				continue;
			}

			// The file type comes from the path: a query string (`a.png?v=2`) would hide it.
			$path_only = explode( '?', $base, 2 );
			$post_data = Utils::prepare_post_data( $path_only[0], $parent_id ? $parent_id : null, [ $this, 'sse_log' ] );
			if ( null === $post_data ) {
				continue;
			}

			$sizes = [];
			foreach ( $urls as $url ) {
				$dimensions = self::size_suffix( $url );
				if ( $url !== $base && $dimensions ) {
					$sizes[] = [
						'file'   => basename( $url ),
						'width'  => $dimensions[0],
						'height' => $dimensions[1],
					];
				}
			}

			$attachment_id = $importer->process_attachment( $post_data, $base, $sizes );
			if ( is_wp_error( $attachment_id ) ) {
				// Never leave the image pointing at a host that did not give it: show
				// Elementor's own placeholder, as Elementor does for a media control.
				$this->sse_log( 'error', $attachment_id->get_error_message(), -1, 'eventLog' );
				$placeholder = ImageFallback::placeholder_url( 'elementor' );
				if ( '' !== $placeholder ) {
					foreach ( $urls as $url ) {
						$url_map[ $url ] = $placeholder;
					}
					$url_map[ $base ] = $placeholder;
					ImageFallback::record_replaced( $base );
				}
				continue;
			}
			if ( ! is_numeric( $attachment_id ) || (int) $attachment_id <= 0 ) {
				continue;
			}
			$attachment_id = (int) $attachment_id;

			$local_url = wp_get_attachment_url( $attachment_id );
			if ( ! $local_url ) {
				$this->sse_log(
					'warning',
					/* translators: 1: attachment ID, 2: image URL. */
					sprintf( __( 'Attachment %1$d has no URL; %2$s was left as it is.', 'templately' ), $attachment_id, $base ),
					-1,
					'eventLog'
				);
				continue;
			}

			$metadata = wp_get_attachment_metadata( $attachment_id );
			foreach ( $urls as $url ) {
				$url_map[ $url ] = $url === $base ? $local_url : self::local_size_url( $local_url, $metadata, $url );
				$id_map[ $url ]  = $attachment_id;
			}
			$url_map[ $base ] = $local_url;
			$id_map[ $base ]  = $attachment_id;
		}

		if ( empty( $url_map ) ) {
			return 0;
		}

		$this->walk_string_settings( $elements, function ( $value ) use ( $url_map, $id_map ) {
			return self::rewrite_image_urls( $value, $url_map, $id_map );
		} );

		return count( array_unique( $id_map ) );
	}

	/**
	 * Override the limits for the content image downloads (same keys as GutenbergHelper:
	 * attachment_timeout, attachment_retries, attachment_deadline). Without a call, each
	 * pass uses the CONTENT_IMAGE_* defaults.
	 *
	 * @param array $options Attachment request options passed to WPImport.
	 *
	 * @return self
	 */
	public function set_attachment_options( array $options ) {
		$this->attachment_options = $options;

		return $this;
	}

	/**
	 * The extracted pack folder, whose files name the asset host bases (see
	 * relocate_moved_uploads()).
	 *
	 * @param string $dir Pack folder.
	 *
	 * @return self
	 */
	public function set_pack_dir( $dir ) {
		$this->pack_dir = is_string( $dir ) ? trailingslashit( $dir ) : '';

		return $this;
	}

	/**
	 * Point images whose demo-site upload URL no longer serves the file at the asset
	 * host copy the pack itself names.
	 *
	 * Older packs carry `https?://<demo>.templately.com/<site>/wp-content/uploads/sites/<N>/<Y>/<M>/<file>`
	 * (media controls, logo and background images included). Those demo uploads were moved
	 * to the asset host, and the old URL answers 404, so Elementor's own import put its
	 * placeholder in (import health I2, I5: Woodie's header logo and heroes). The asset
	 * host keeps the uploads under `<host>/<group>/<builder>/<N>/<Y>/<M>/<file>`; the group
	 * cannot be told from the demo host name (TrustAid: nonprofit host, lms group), so it is
	 * taken only from URLs of that form inside the same pack, for the same site number <N>.
	 * A site with no such base in the pack, or with two different ones, is left as it is.
	 *
	 * @param array $elements Elementor `content` array, changed in place.
	 *
	 * @return int Number of URLs changed.
	 */
	public function relocate_moved_uploads( array &$elements ) {
		$bases = $this->pack_asset_bases();
		if ( empty( $bases ) ) {
			return 0;
		}

		$count = 0;
		self::walk_all_strings( $elements, function ( $value ) use ( $bases, &$count ) {
			if ( false === stripos( $value, '/wp-content/uploads/' ) ) {
				return $value;
			}

			return preg_replace_callback( self::IMAGE_URL_PATTERN, function ( $m ) use ( $bases, &$count ) {
				$moved = self::moved_upload_url( $m[0], $bases );
				if ( null === $moved ) {
					return $m[0];
				}
				$count++;

				return $moved;
			}, $value );
		} );

		if ( $count > 0 ) {
			$this->sse_log(
				'attachments',
				/* translators: %d: number of image URLs. */
				sprintf( _n( '%d image is fetched from the Templately asset host.', '%d images are fetched from the Templately asset host.', $count, 'templately' ), $count ),
				1,
				'eventLog'
			);
		}

		return $count;
	}

	/**
	 * The asset host URL for a moved demo upload, or null.
	 *
	 * @param string $url   Image URL.
	 * @param array  $bases Site number => asset host base (with trailing slash).
	 *
	 * @return string|null
	 */
	public static function moved_upload_url( $url, array $bases ) {
		if ( ! self::is_templately_asset_url( $url )
			|| ! preg_match( '#^https?://[^/]+(?:/[^?\#]*?)?/wp-content/uploads/(?:sites/(\d+)/)?(\d{4}/\d{2}/[^?\#]+)$#i', $url, $m ) ) {
			return null;
		}

		$site = '' !== $m[1] ? (int) $m[1] : 1;
		if ( empty( $bases[ $site ] ) ) {
			return null;
		}

		$moved = $bases[ $site ] . $m[2];

		return strtolower( (string) wp_parse_url( $moved, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ? null : $moved;
	}

	/**
	 * Asset host bases named in a text: site number => `https://<host>/<group>/<builder>/<N>/`.
	 * A site number with two different bases is dropped.
	 *
	 * @param string $text Pack file contents.
	 *
	 * @return array
	 */
	public static function asset_bases_in( $text ) {
		$bases = [];
		if ( ! is_string( $text ) || ! preg_match_all( '#https?:(?:\\\\?/){2}([a-z0-9.-]+)(?:\\\\?/)([a-z0-9_-]+)(?:\\\\?/)([a-z0-9_-]+)(?:\\\\?/)(\d+)(?:\\\\?/)\d{4}(?:\\\\?/)\d{2}(?:\\\\?/)#i', $text, $matches, PREG_SET_ORDER ) ) {
			return $bases;
		}

		$conflicts = [];
		foreach ( $matches as $m ) {
			$base = 'https://' . strtolower( $m[1] ) . '/' . $m[2] . '/' . $m[3] . '/' . $m[4] . '/';
			if ( ! self::is_templately_asset_url( $base ) || 'wp-content' === strtolower( $m[2] ) ) {
				continue;
			}
			$site = (int) $m[4];
			if ( isset( $bases[ $site ] ) && $bases[ $site ] !== $base ) {
				$conflicts[ $site ] = true;
			}
			$bases[ $site ] = $base;
		}

		return array_diff_key( $bases, $conflicts );
	}

	/**
	 * Asset host bases named anywhere in the pack's JSON and XML files, read once per
	 * request.
	 *
	 * @return array
	 */
	private function pack_asset_bases() {
		if ( '' === $this->pack_dir || ! is_dir( $this->pack_dir ) ) {
			return [];
		}
		if ( isset( self::$asset_bases[ $this->pack_dir ] ) ) {
			return self::$asset_bases[ $this->pack_dir ];
		}

		$bases     = [];
		$conflicts = [];
		$files     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->pack_dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), [ 'json', 'xml' ], true ) ) {
				continue;
			}
			foreach ( self::asset_bases_in( (string) file_get_contents( $file->getPathname() ) ) as $site => $base ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( isset( $bases[ $site ] ) && $bases[ $site ] !== $base ) {
					$conflicts[ $site ] = true;
				}
				$bases[ $site ] = $base;
			}
		}

		self::$asset_bases[ $this->pack_dir ] = array_diff_key( $bases, $conflicts );

		return self::$asset_bases[ $this->pack_dir ];
	}

	/**
	 * Apply $callback to every string in an Elementor tree's settings, media controls
	 * included.
	 *
	 * @param array    $elements Elementor `content` array, changed in place.
	 * @param callable $callback Receives a string, returns its new value.
	 *
	 * @return void
	 */
	private static function walk_all_strings( array &$elements, callable $callback ) {
		foreach ( $elements as &$value ) {
			if ( is_array( $value ) ) {
				self::walk_all_strings( $value, $callback );
			} elseif ( is_string( $value ) ) {
				$value = call_user_func( $callback, $value );
			}
		}
		unset( $value );
	}

	/**
	 * The document data prepare() built, as update() will import it.
	 *
	 * @return array
	 */
	public function get_content() {
		return $this->content;
	}

	/**
	 * Host suffixes whose images an Elementor import may download from string settings.
	 *
	 * The same rule as the block-patterns MediaLocalizer: a suffix match on the
	 * Templately domains, so whichever asset subdomain a pack uses
	 * (static.live.templately.com, demo.assets.templately.com, ...) is covered without
	 * a list of guessed hostnames. An empty list turns the step off.
	 *
	 * @return string[]
	 */
	public static function content_image_hosts() {
		$hosts = apply_filters( 'templately_fsi_content_image_hosts', [
			'templately.com',
			'templately.dev',
		] );

		return array_values( array_filter( array_map( 'strtolower', array_filter( (array) $hosts, 'is_string' ) ) ) );
	}

	/**
	 * Whether a URL is an http(s) URL on a Templately asset host: the host equals a
	 * listed domain or is a subdomain of it, anchored on the dot so
	 * `nottemplately.com` and `templately.com.evil.example` do not match.
	 *
	 * @param string $url URL to check.
	 *
	 * @return bool
	 */
	public static function is_templately_asset_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ( 'https' !== $scheme && 'http' !== $scheme ) || '' === $host ) {
			return false;
		}

		foreach ( self::content_image_hosts() as $allowed ) {
			if ( $host === $allowed || substr( $host, -strlen( '.' . $allowed ) ) === '.' . $allowed ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Templately-hosted image URLs in a string, in order, without duplicates.
	 *
	 * @param string        $value  Setting value.
	 * @param callable|null $logger Called as sse_log( type, message, progress, action ) when
	 *                              the setting cannot be searched (PCRE limit).
	 *
	 * @return string[]
	 */
	public static function find_image_urls( $value, $logger = null ) {
		if ( ! is_string( $value ) || false === stripos( $value, 'templately.' ) ) {
			return [];
		}

		if ( false === preg_match_all( self::IMAGE_URL_PATTERN, $value, $matches ) ) {
			if ( is_callable( $logger ) ) {
				call_user_func(
					$logger,
					'warning',
					/* translators: 1: PCRE error code, 2: setting length in bytes. */
					sprintf( __( 'Skipped the images in one setting: the image search failed (PCRE error %1$d, %2$d bytes).', 'templately' ), preg_last_error(), strlen( $value ) ),
					-1,
					'eventLog'
				);
			}

			return [];
		}

		$urls = [];
		foreach ( $matches[0] as $url ) {
			if ( self::is_templately_asset_url( $url ) && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * A URL without its `-WxH` size suffix (`a-300x190.png` => `a.png`).
	 *
	 * @param string $url Image URL.
	 *
	 * @return string
	 */
	public static function strip_size_suffix( $url ) {
		return preg_replace( '/-\d+x\d+(?=\.[a-zA-Z]+$)/', '', $url );
	}

	/**
	 * The [ width, height ] of a `-WxH` size suffix, or null.
	 *
	 * @param string $url Image URL.
	 *
	 * @return int[]|null
	 */
	private static function size_suffix( $url ) {
		if ( preg_match( '/-(\d+)x(\d+)\.[a-zA-Z]+$/', $url, $m ) ) {
			return [ (int) $m[1], (int) $m[2] ];
		}

		return null;
	}

	/**
	 * Local URL for a size variant: the attachment's size file with the same
	 * dimensions, else the full file. Either way, the same attachment.
	 *
	 * @param string      $local_url Full-size attachment URL.
	 * @param array|false $metadata  Attachment metadata.
	 * @param string      $remote    Remote variant URL.
	 *
	 * @return string
	 */
	private static function local_size_url( $local_url, $metadata, $remote ) {
		$dimensions = self::size_suffix( $remote );
		if ( $dimensions && is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( isset( $size['file'], $size['width'], $size['height'] )
					&& (int) $size['width'] === $dimensions[0] && (int) $size['height'] === $dimensions[1] ) {
					return trailingslashit( dirname( $local_url ) ) . $size['file'];
				}
			}
		}

		return $local_url;
	}

	/**
	 * Point a string's remote image URLs at their local copies, and fix the
	 * `wp-image-<id>` class of each `<img>` tag that now shows a local attachment.
	 *
	 * @param string $value   Setting value.
	 * @param array  $url_map Remote URL => local URL.
	 * @param array  $id_map  Remote URL => attachment id.
	 *
	 * @return string
	 */
	private static function rewrite_image_urls( $value, array $url_map, array $id_map ) {
		if ( ! is_string( $value ) || false === stripos( $value, 'templately.' ) ) {
			return $value;
		}

		if ( false !== stripos( $value, '<img' ) ) {
			$value = preg_replace_callback( '/<img\b[^>]*>/i', function ( $tag ) use ( $id_map ) {
				foreach ( $id_map as $remote => $attachment_id ) {
					if ( preg_match( '/(["\'\s])' . preg_quote( $remote, '/' ) . '(["\'\s?])/', $tag[0] ) ) {
						return preg_replace( '/\bwp-image-\d+\b/', 'wp-image-' . (int) $attachment_id, $tag[0] );
					}
				}

				return $tag[0];
			}, $value );
		}

		// strtr() tries the longest key first, so a URL that is a prefix of another
		// cannot clip it.
		return strtr( $value, $url_map );
	}

	/**
	 * Apply $callback to every string setting of an Elementor tree, skipping media
	 * controls (see is_media_control()).
	 *
	 * @param array    $elements Elementor `content` array, changed in place.
	 * @param callable $callback Receives a string, returns its new value.
	 *
	 * @return void
	 */
	private function walk_string_settings( array &$elements, callable $callback ) {
		foreach ( $elements as &$element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( ! empty( $element['settings'] ) && is_array( $element['settings'] ) ) {
				self::walk_setting_values( $element['settings'], $callback );
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$this->walk_string_settings( $element['elements'], $callback );
			}
		}
		unset( $element );
	}

	/**
	 * @param array    $node     A settings array or part of one, changed in place.
	 * @param callable $callback Receives a string, returns its new value.
	 *
	 * @return void
	 */
	private static function walk_setting_values( array &$node, callable $callback ) {
		if ( self::is_media_control( $node ) ) {
			return; // Elementor's on_import owns it.
		}

		foreach ( $node as &$value ) {
			if ( is_array( $value ) ) {
				self::walk_setting_values( $value, $callback );
			} elseif ( is_string( $value ) ) {
				$value = call_user_func( $callback, $value );
			}
		}
		unset( $value );
	}

	/**
	 * Whether a settings value is a media control's value, which Elementor's on_import
	 * downloads itself: an array with a string `url`. It may carry an `id`, a `source`,
	 * or nothing else at all (EA's accordion media type is saved as `{ url }` only), so
	 * the shape is told apart by what it is not: a link control (`is_external`,
	 * `nofollow`) or a repeater item (`_id`) whose own setting happens to be named `url`.
	 *
	 * @param array $node A settings array or part of one.
	 *
	 * @return bool
	 */
	private static function is_media_control( array $node ) {
		return isset( $node['url'] ) && is_string( $node['url'] )
			&& ! array_key_exists( 'is_external', $node )
			&& ! array_key_exists( 'nofollow', $node )
			&& ! array_key_exists( '_id', $node );
	}
}
