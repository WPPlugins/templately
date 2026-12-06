<?php

namespace Templately\Modules\FullSiteImport\Runners;

use Elementor\Plugin;
use Elementor\TemplateLibrary\Source_Local;
use Exception;
use Templately\Modules\FullSiteImport\Utils\Utils;
use Templately\Utils\Helper;

class ElementorContent extends BaseRunner {
	/**
	 * Set by import_post_type_content() when the just-imported page carried
	 * source-site links, so the calling loop can flag it for the Finalizer.
	 *
	 * @var bool
	 */
	private $pending_link_rewrite = false;

	public function get_name(): string {
		return 'content';
	}

	public function get_label(): string {
		return __( 'Elementor', 'templately' );
	}

	public function should_run( $data, $imported_data = [] ): bool {
		return $this->manifest['platform'] === 'elementor' && ! empty( $this->manifest['content'] );
	}

	public function should_log(): bool {
		return true;
	}

	public function get_action(): string {
		return 'updateLog';
	}

	public function log_message(): string {
		return __( 'Importing Elementor Page and Post Templates', 'templately' );
	}

	/**
	 * Get kit by ID with backward compatibility.
	 *
	 * The get_kit() method was introduced in Elementor 3.13.0.
	 * For older versions, we fall back to using documents->get() directly.
	 *
	 * @param \Elementor\Core\Kits\Manager $kits_manager The kits manager instance.
	 * @param int $kit_id The kit ID to retrieve.
	 * @return \Elementor\Core\Kits\Documents\Kit|null The kit document or null.
	 */
	private function get_kit_with_fallback( $kits_manager, $kit_id ) {
		// Check if the get_kit method exists (Elementor 3.13.0+)
		if ( method_exists( $kits_manager, 'get_kit' ) ) {
			return $kits_manager->get_kit( $kit_id );
		}

		// Fallback for older Elementor versions (< 3.13.0)
		// This replicates the old get_active_kit() behavior
		return Plugin::$instance->documents->get( $kit_id );
	}

	/**
	 * Create a new kit with backward compatibility.
	 *
	 * The create_new_kit() method was introduced in Elementor 3.13.0.
	 * For older versions, we fall back to using documents->create() directly.
	 *
	 * @param \Elementor\Core\Kits\Manager $kits_manager The kits manager instance.
	 * @param string $kit_name The name for the new kit.
	 * @param array $settings The kit settings.
	 * @param bool $active Whether to set this kit as active.
	 * @return int The created kit ID.
	 */
	private function create_new_kit_with_fallback( $kits_manager, $kit_name = '', $settings = [], $active = true ) {
		// Check if the create_new_kit method exists (Elementor 3.13.0+)
		if ( method_exists( $kits_manager, 'create_new_kit' ) ) {
			return $kits_manager->create_new_kit( $kit_name, $settings, $active );
		}

		// Fallback for older Elementor versions (< 3.13.0)
		$kit_name = $kit_name ? $kit_name : esc_html__( 'Custom', 'templately' );

		$kit = Plugin::$instance->documents->create( 'kit', [
			'post_type' => Source_Local::CPT,
			'post_title' => $kit_name,
			'post_status' => 'publish',
		] );

		$kit_id = $kit->get_id();

		// Apply settings if provided
		if ( ! empty( $settings ) ) {
			$kit->save( [ 'settings' => $settings ] );
		}

		// Set as active if requested
		if ( $active ) {
			update_option( $kits_manager::OPTION_ACTIVE, $kit_id );
		}

		return $kit_id;
	}

	/**
	 * Create a default kit with backward compatibility.
	 *
	 * The create_default() method was made public in Elementor 3.12.0.
	 * For older versions, we fall back to using documents->create() directly.
	 *
	 * @param \Elementor\Core\Kits\Manager $kits_manager The kits manager instance.
	 * @return int The created kit ID.
	 */
	private function create_default_kit_with_fallback( $kits_manager ) {
		// Check if create_default is publicly accessible (Elementor 3.12.0+)
		if ( method_exists( $kits_manager, 'create_default' ) && is_callable( [ $kits_manager, 'create_default' ] ) ) {
			return $kits_manager->create_default();
		}

		// Fallback for older Elementor versions (< 3.12.0)
		$kit = Plugin::$instance->documents->create( 'kit', [
			'post_type' => Source_Local::CPT,
			'post_title' => esc_html__( 'Default Kit', 'templately' ),
			'post_status' => 'publish',
		] );

		return $kit->get_id();
	}

	/**
	 * @throws Exception
	 */
	public function import( $data, $imported_data ): array {
		$results  = $data["imported_data"]["content"] ?? [];
		$contents = $this->manifest['content'];
		$path     = $this->dir_path . 'content' . DIRECTORY_SEPARATOR;

		$this->json->set_source_url( $this->manifest['site'] ?? '' );


		// $total     = array_reduce( $contents, function ( $carry, $item ) {
		// 	return $carry + count( $item );
		// }, 0 );
		// $processed = 0;

		/**
		 * Check if there is any active kit?
		 * If not, create one.
		 */

		$kits_manager = Plugin::$instance->kits_manager;

		$active_kit = $kits_manager->get_active_id();
		$kit        = $this->get_kit_with_fallback( $kits_manager, $active_kit );
		$old_logo   = $kit->get_settings('site_logo');

		if(isset($this->manifest['has_settings']) && $this->manifest['has_settings'] && !$this->is_key_processed('global_colors', 'settings')){
			// backing up the active kit id before updating the new one
			if(!get_option("__templately_" . $kits_manager::OPTION_ACTIVE)){
				add_option("__templately_" . $kits_manager::OPTION_ACTIVE, $active_kit, '', 'no');
			}
			else{
				update_option("__templately_" . $kits_manager::OPTION_ACTIVE, $active_kit, 'no');
			}

			$file     = $this->dir_path . "settings.json";
			$settings = Utils::read_json_file( $file );

			if(isset($settings['site_name'])){
				unset($settings['site_name']);
			}
			if(isset($settings['site_description'])){
				unset($settings['site_description']);
			}
			if(!empty($data['color'])){
				if (!empty($settings['system_colors'])) {
					foreach ($settings['system_colors'] as $key => $color) {
						$settings['system_colors'][$key]['color'] = $data['color'][$color['_id']] ?? $color['color'];
					}
				}
				if (!empty($settings['custom_colors'])) {
					foreach ($settings['custom_colors'] as $key => $color) {
						$settings['custom_colors'][$key]['color'] = $data['color'][$color['_id']] ?? $color['color'];
					}
				}
			}

			if(!empty($data['typography'])){
				if (!empty($settings['system_typography'])) {
					foreach ($settings['system_typography'] as $key => &$typography) {
						if(!empty($data['typography'][$typography['_id']])){
							$typography = array_merge($typography, $data['typography'][$typography['_id']]);
						}
					}
				}
				if (!empty($settings['custom_typography'])) {
					foreach ($settings['custom_typography'] as $key => &$typography) {
						if(!empty($data['typography'][$typography['_id']])){
							$typography = array_merge($typography, $data['typography'][$typography['_id']]);
						}
					}
				}
			}

			$settings = $this->apply_site_logo( $settings, $data['logo'] ?? null, $old_logo );

			$kit_id = $this->create_new_kit_with_fallback( $kits_manager, $this->manifest['name'], $settings, true );

			$kit    = $this->get_kit_with_fallback( $kits_manager, $kit_id );

			// $kit->update_settings( ['site_logo' => $settings['site_logo']] );

			// Create an array with the post ID and the new title
			$post_data = array(
				'ID'         => $kit_id,
				'post_title' => $this->manifest['name'] . " Kit",
			);
			// Update the post
			wp_update_post( $post_data );

			$this->mark_key_processed('global_colors', 'settings');
		}

		$active_kit = $kits_manager->get_active_id();
		$kit        = $this->get_kit_with_fallback( $kits_manager, $active_kit );

		if ( ! $kit->get_id() ) {
			$kit_id = $this->create_default_kit_with_fallback( $kits_manager );
			update_option( $kits_manager::OPTION_ACTIVE, $kit_id );
			$kit = $this->get_kit_with_fallback( $kits_manager, $kit_id );
		}

		// $processed = 0;
		$total     = array_reduce($contents, function($carry, $item) {
			return $carry + count($item);
		}, 0);

		$results = $this->loop( $contents, function($post_type, $post, $results ) use($path, $imported_data, $total) {
			// Inner loop accumulates results for this post_type
			$inner_result = $this->loop( $post, function($id, $content_settings, $result ) use ($post_type, $results, $path, $imported_data, $total) {
				if ( post_type_exists( $post_type ) ) {

					$import = $this->import_post_type_content( $id, $post_type, $path, $imported_data, $content_settings );

					if ( ! $import ) {
						$result[ $post_type ]['failed'][ $id ] = $import;
					} else {
						Utils::import_page_settings( $import, $content_settings );
						$result[ $post_type ]['succeed'][ $id ] = $import;

						// Flag pages carrying source-site links so the Finalizer rewrites
						// them to the real imported permalinks (see Finalizer::prepare).
						if ( $this->pending_link_rewrite ) {
							$result[ $post_type ]['__link_rewrites'][ $id ] = true;
						}
					}

					// Broadcast Log - merge with outer results for accurate counting
					$merged = array_merge($results, $result);
					$processed = 0;
					foreach ($merged as $type => $data) {
						if (is_array($data)) {
							$processed += count($data['succeed'] ?? []) + count($data['failed'] ?? []);
						}
					}
					$progress = $total > 0 ? floor( ( 100 * $processed ) / $total ) : 100;
					$this->log( $progress );
				}

				return $result;
			}, $post_type);

			// Non-recursive merge of inner result with outer results
			$results = array_merge($results, $inner_result);
			return $results;
		});

		return [ 'content' => $results ];
	}

	/**
	 * The kit settings with `site_logo` set for the import (spec 025 FR-052).
	 *
	 * @param array $settings  Kit settings from the pack's settings.json.
	 * @param mixed $requested The customizer's `logo` value.
	 * @param mixed $old_logo  The active kit's `site_logo` before the import.
	 * @return array
	 */
	private function apply_site_logo( array $settings, $requested, $old_logo ) {
		// The logo the user chose, else the pack's own logo (settings.json `site_logo`,
		// which names the SOURCE site's attachment id, so only its URL is used), found
		// among the images the import brought in. The wizard sends the string "null" for
		// a logo left alone. Neither resolvable: the user's current logo stays
		// (owner, 2026-12-02), and the source site's id is never kept.
		$site_logo = Utils::resolve_import_logo( $requested, $settings['site_logo'] ?? null, $this->session_id );

		if ( ! empty( $site_logo['id'] ) ) {
			$settings['site_logo'] = [
				'id'  => (int) $site_logo['id'],
				'url' => (string) $site_logo['url'],
			];
			Utils::backup_option_value( 'site_logo' );
			$this->origin->update_imported_list( 'attachment', $site_logo['id'] );
		} elseif ( is_array( $old_logo ) && ! empty( $old_logo['id'] ) ) {
			$settings['site_logo'] = $old_logo;
		} else {
			unset( $settings['site_logo'] );
		}

		return $settings;
	}

	/**
	 * @throws Exception
	 */
	private function import_post_type_content( $id, $post_type, $path, $imported_data, $content_settings ) {
		$this->pending_link_rewrite = false;
		try {
			$template = $this->factory->create( $content_settings['doc_type'], [
				'post_title'  => $content_settings['title'],
				'post_status' => 'publish',
				'post_type'   => $post_type,
			] );

			$file      = $path . $post_type . DIRECTORY_SEPARATOR . "{$id}.json";
			$post_data = Utils::read_json_file( $file );

			if ( ! empty( $content_settings['data'] ) || $this->is_ai_content($id) ) {
				/**
				 * TODO:
				 *
				 * We can check if there is any data for settings.
				 * if yes: ignore content from insert.
				 *
				 * Process the content while finalizing.
				 */
				// $this->json->prepare( $post_data['content'], $id, $content_settings['data'], $imported_data );

				$post_data['content'] = [];
			}

			unset($content_settings['conditions']);
			$post_data['import_settings'] = $content_settings;

			// Detect source-site links. When present, flag the page so the Finalizer
			// rewrites them to the real imported permalinks once every page exists.
			// (Pages with `data` are deferred — content is [] here — and are finalized
			// anyway, so their links get resolved in Finalizer::prepare regardless.)
			if ( ! empty( $post_data['content'] ) && $this->json->replace_source_urls( $post_data['content'] ) > 0 ) {
				$this->pending_link_rewrite = true;
			}

			// Images that live only inside HTML/text settings (EA Advanced Tabs and
			// Advanced Accordion content, text-editor): Elementor's on_import downloads
			// media controls only, so without this they stay hot-linked to the
			// Templately CDN (ClickUp 86eyg7gr8). Pages finalized later get the same
			// pass in ElementorHelper::prepare(); a repeat finds the image by hash.
			if ( ! empty( $post_data['content'] ) && is_array( $post_data['content'] ) ) {
				$this->json->import_content_images( $post_data['content'], $template->get_main_id() );
			}

			$template->import( $post_data );

			return $template->get_main_id();
		} catch ( Exception $e ) {
			return false;
		}
	}
}