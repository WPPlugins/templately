<?php

namespace Templately\Modules\FullSiteImport\Runners;

use Templately\Modules\FullSiteImport\Utils\FluentImport;
use Templately\Modules\FullSiteImport\Utils\Utils;
use Templately\Modules\FullSiteImport\WPImport;
use Templately\Utils\Helper;

class WPContent extends BaseRunner {
	protected $selected_types = [];

	/**
	 * @var int
	 */
	protected $total = 1;

	protected $processed = [];

	public function get_name(): string {
		return 'wp-content';
	}

	public function get_label(): string {
		return __( 'WordPress Contents', 'templately' );
	}

	public function log_message(): string {
		return __( 'Importing Content (Pages, Posts, Products, Navigation)', 'templately' );
	}

	public function should_run( $data, $imported_data = [] ): bool {
		return ! empty( $this->manifest['wp-content'] );
		// return isset( $data[ 'wp-content' ] );
	}

	public function import( $data, $imported_data ): array {
		$path       = $this->dir_path . 'wp-content' . DIRECTORY_SEPARATOR;
		$post_types = $this->filter_post_types( $data['selected_post_types'] ?? [] );

		$this->import_actions();

		$contents        = $this->get_loop_result($this->manifest['wp-content'], 'wp-content_manifest_content', false);
		$this->processed = $this->get_loop_result([], 'wp-content_processed', false);
		$this->total     = array_reduce( $contents, function ( $carry, $item ) {
			return $carry + count( $item );
		}, 0 );


		$results = $this->loop( $post_types, function($key, $type, $results ) use($path, $imported_data, $data) {
			if(empty($data['import_demo_content']) && !in_array($type, ['wp_navigation', 'nav_menu_item'])) {
				return $results;
			}
			// Items of a later type (menu items, navigation) can link items an earlier
			// type of this same step created, so their new ids join the known ones.
			$import = $this->import_type_data( $type, $path, self::with_step_results( $imported_data, $results ) );

			if ( empty( $import['posts'] ) ) {
				return $results;
			}
			if(isset($import['posts']['__attachments'])){
				$results['wp-content']['__attachments'][ $type ] = $import['posts']['__attachments'];
				unset($import['posts']['__attachments']);
			}
			$results['wp-content'][ $type ] = $import['posts'];
			$results['terms'][ $type ]      = $import['terms'];

			return $results;
		});

		$this->import_actions( true );

		return $results;
	}

	/**
	 * The data the id maps are built from: earlier runners' results plus the posts
	 * and terms this step has already imported.
	 *
	 * @param array $imported_data Results of the earlier runners.
	 * @param array $results       Results of this step so far.
	 *
	 * @return array
	 */
	private static function with_step_results( $imported_data, $results ) {
		foreach ( [ 'wp-content', 'terms' ] as $key ) {
			if ( empty( $results[ $key ] ) || ! is_array( $results[ $key ] ) ) {
				continue;
			}
			$earlier                = isset( $imported_data[ $key ] ) && is_array( $imported_data[ $key ] ) ? $imported_data[ $key ] : [];
			$imported_data[ $key ] = $earlier + $results[ $key ];
		}

		return $imported_data;
	}

	protected function filter_post_types( $selected_custom_post_types = [] ) {
		$wp_builtin_post_types = Utils::get_builtin_wp_post_types();

		foreach ( $selected_custom_post_types as $custom_post_type ) {
			if ( post_type_exists( $custom_post_type ) ) {
				$this->selected_types[] = $custom_post_type;
			}
		}

		$post_types      = array_merge( $wp_builtin_post_types, $this->selected_types );
		$index           = array_search( 'nav_menu_item', $post_types, true );
		$gutenberg_index = array_search( 'wp_navigation', $post_types, true );

		if ( false !== $index ) {
			unset( $post_types[ $index ] );
			$post_types[] = 'nav_menu_item';
		}

		if ( false !== $gutenberg_index ) {
			unset( $post_types[ $gutenberg_index ] );
			$post_types[] = 'wp_navigation';
		}

		return $post_types;
	}

	/**
	 * The meta every item this run creates is stamped with.
	 *
	 * The session key is ours and is not negotiable — revert and orphan
	 * reclamation both find imported content through it, so a contributor that
	 * dropped or rewrote it would strand content this import created. It is
	 * therefore re-applied AFTER the filter rather than merged before it.
	 *
	 * Everything else is open. Modules that want to record something about
	 * imported content attach here instead of hooking `wp_insert_post` and
	 * guessing which inserts were ours; the importer already applies this bag
	 * to every post and term it creates, so a contributor reaches all of them
	 * without knowing which runner produced what. The dependency points the
	 * right way — this runner names no module (Constitution VIII).
	 *
	 * @since 3.8.0
	 *
	 * @param string $entity 'post' or 'term'.
	 * @return array<string, mixed> Meta keys mapped to values.
	 */
	protected function item_meta( $entity ) {
		$meta = apply_filters(
			'templately_fsi_item_meta',
			[ self::META_SESSION_KEY => $this->session_id ],
			$entity,
			$this->session_id
		);

		if ( ! is_array( $meta ) ) {
			$meta = [];
		}

		$meta[ self::META_SESSION_KEY ] = $this->session_id;

		return $meta;
	}

	protected function _import_type_data( $type, $path, $imported_data ): array {
		$args = [
			'fetch_attachments' => true,
			'origin'            => $this->origin,
			'session_id'        => $this->session_id,
			'json'              => $this->json,
			'posts'             => Utils::map_old_new_post_ids( $imported_data ),
			'terms'             => Utils::map_old_new_term_ids( $imported_data ),
			'taxonomies'        => [],
			'posts_meta'        => $this->item_meta( 'post' ),
			'terms_meta'        => $this->item_meta( 'term' ),
		];

		if ( isset( $imported_data['archive_settings'] ) ) {
			foreach ($imported_data['archive_settings'] as $key => $archive_settings) {
				$args['posts'][ $archive_settings['old_id'] ] = $archive_settings['page_id'];
				$args['posts'][ $archive_settings['archive_id'] ] = $archive_settings['page_id'];
			}
		}

		if($type == 'fluent-products'){
			$file = $path . $type . '/' . 'products.json';
			$fluent_import = new FluentImport( $file );
			$result = $fluent_import->import();
			return $result;
		}

		$file = $path . $type . '/' . $type . '.xml';

		if ( ! file_exists( $file ) ) {
			return [];
		}

		$wp_importer = new WPImport( $file, $args );
		$result      = $wp_importer->run();

		return $result;
	}

	protected function import_type_data( $type, $path, $imported_data ): array {
		$result = $this->_import_type_data( $type, $path, $imported_data );
		if(isset($result['summary'])){
			return $result['summary'];
		}
		return [];
	}

	protected function import_actions( $remove = false ) {
		if ( ! $remove ) {
			add_action( 'templately_import.process_post', [ $this, 'post_log' ], 10, 2 );
			add_action( 'templately_import.process_term', [ $this, 'post_log' ], 10, 2 );
			add_action( 'templately_import_start', [ $this, 'update_total' ], 10 );

			return;
		}

		remove_action( 'templately_import.process_post', [ $this, 'post_log' ] );
		remove_action( 'templately_import.process_term', [ $this, 'post_log' ] );
		remove_action( 'templately_import_start', [ $this, 'update_total' ] );
	}

	public function post_log( $post, $result ) {
		if ( isset( $post['post_type'] ) ) {
			if ( ! isset( $this->manifest['wp-content'][ $post['post_type'] ] ) ) {
				return;
			}

			$commonItems = array_intersect(array_keys($result['succeed']), $this->manifest['wp-content'][ $post['post_type'] ]);
			$this->processed[ $post['post_type'] ] = count($commonItems);

			$type  = $post['post_type'];
			$title = $post['post_title'];

			$this->set_loop_result( $this->processed, 'wp-content_processed');
		} elseif ( isset( $post['term_id'] ) ) {
			/**
			 * FIXME: We should fix it later, with a proper count of terms and make a total with post itself.
			 */
			return;
		}

		if ( empty( $type ) || empty( $title ) ) {
			return;
		}

		$failed = 0;
		if ( ! empty( $result['failed'] ) ) {
			$failed = count( $result['failed'] );
		}

		$processed = array_reduce( $this->processed, function ( $carry, $item ) {
			return $carry + $item;
		}, 0 );

		$progress = $this->total > 0 ? floor( ( 100 * ( $processed + $failed ) ) / $this->total ) : 100;

		$this->log( $progress);
	}

	public function update_total( $WPImport ) {
		$contents     = $this->get_loop_result([], 'wp-content_manifest_content', false);

		foreach ($WPImport->posts as $key => $post) {
			$postType = $post['post_type'];
			$postId = $post['post_id'];

			if (!isset($contents[$postType]) || !in_array($postId, $contents[$postType])) {
				$contents[$postType][] = $postId;
			}
		}

		$this->total = array_reduce( $contents, function ( $carry, $item ) {
			return $carry + count( $item );
		}, 0 );

		$this->set_loop_result( $contents, 'wp-content_manifest_content');
	}
}