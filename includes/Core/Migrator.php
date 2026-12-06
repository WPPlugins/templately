<?php

namespace Templately\Core;

use Templately\Modules\Auth\REST\Profile;
use Templately\Utils\Base;
use Templately\Utils\Helper;
use Templately\Utils\Log\LogFile;
use Templately\Utils\Options;

class Migrator extends Base {
	/**
	 * Options Database
	 *
	 * @var Options|null
	 */
	private $options = null;

	public function __construct(){
		$this->options = Options::get_instance();
		add_action('admin_init', [ $this, 'init' ]);
	}

	public function init(){
		$_old_version = $this->options->get_option( '_templately_migrate' );

		/**
		 * Migration for v1.3.6 to v2.0.1
		 */
		if( \version_compare(TEMPLATELY_VERSION, '2.0.1', '=') && \version_compare($_old_version, '1.3.6', '=') ) {
			$user_choice = $this->options->get_option('_templately_user_login_choice');
			$user_id = false;
			if( ! empty( $user_choice ) && isset($user_choice['choice']) ) {
				$user_id = intval($user_choice['id']);
			}

			$cloud_activity = $this->options->get_option('_templately_cloud_last_activity');
			$user_profile   = $this->options->get_option('_templately_connect_data');
			$_api_key       = $this->options->get_option('_templately_api_key');

			if ( $user_id === false ) {
				$user_id = get_current_user_id();

				$_api_key       = $this->options->get('api_key', false, $user_id );
				$user_profile   = $this->options->get('connect_data', false, $user_id );
				$cloud_activity = $this->options->get('cloud_last_activity', false, $user_id );
			}


			if( ! empty( $_api_key ) ) {
				// SET API
				$this->options->set('api_key', $_api_key, $user_id );
				$this->options->set('cloud_activity', $cloud_activity, $user_id );

				$_favourites = [];
				if( isset( $user_profile['favourites'] ) ) {
					$_favourites = $user_profile['favourites'];
					unset($user_profile['favourites']);
				}

				$this->options->set('user', $user_profile, $user_id );
				$this->options->set('favourites', $_favourites, $user_id );
			}
		}

		/**
		 * Migration for v2.2.10 to v2.2.11
		 */
		if( TEMPLATELY_VERSION !== $_old_version && \version_compare($_old_version, '2.2.10', '<=') ) {
			Profile::get_instance()->sync();
		}

		$this->cleanup_gutenberg_elementor_meta();
		$this->cleanup_wpnotice_cooldown();
		$this->cleanup_ai_editor_chat_log();

		$this->options->update_option( '_templately_migrate', TEMPLATELY_VERSION );
	}

	/**
	 * One-time cleanup: a bug mapped EVERY `templately_library` template to an Elementor
	 * document type regardless of platform (the mapping gated on the CPT, not the
	 * template's platform). Elementor therefore adopted GUTENBERG templates as Elementor
	 * documents and persisted Elementor meta onto them (`_elementor_edit_mode=builder`,
	 * `_elementor_template_type`, ...), so they reported `is_built_with_elementor() === true`
	 * and surfaced Elementor's "Edit with Elementor" UI for a Gutenberg post. The mapping is
	 * now platform-gated (ThemeBuilder::modify_template_type); strip the already-persisted
	 * Elementor meta from Gutenberg-platform templates so they are no longer treated as
	 * Elementor documents. Runs once (own flag), independent of the version gates above.
	 */
	private function cleanup_gutenberg_elementor_meta(){
		$flag = '_templately_cleaned_gutenberg_elementor_meta';

		if ( $this->options->get_option( $flag ) ) {
			return;
		}

		global $wpdb;

		$post_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE p.post_type = %s AND pm.meta_key = %s AND pm.meta_value = %s",
			'templately_library',
			'_templately_template_platform',
			'gutenberg'
		) );

		// Pure-Elementor document meta that must not live on a Gutenberg template.
		$meta_keys = [
			'_elementor_edit_mode',
			'_elementor_template_type',
			'_elementor_data',
			'_elementor_version',
			'_elementor_page_settings',
			'_elementor_css',
		];

		foreach ( (array) $post_ids as $post_id ) {
			foreach ( $meta_keys as $meta_key ) {
				delete_post_meta( (int) $post_id, $meta_key );
			}
		}

		$this->options->update_option( $flag, time() );
	}

	/**
	 * One-time cleanup: the bundled wp-notice library stored its site-wide cooldown
	 * (the `wpnotice_priority_time_expired` transient, set when any notice is
	 * dismissed) with a timestamp as the duration, so it expired about 56 years
	 * later and no notice showed again for any user. The library now passes
	 * WPNOTICE_EXPIRED_TIME as the duration; delete a cooldown that runs longer
	 * than that. With an external object cache the timeout cannot be read, so the
	 * cooldown is deleted once. Runs once (own flag), independent of the version gates.
	 *
	 * @return void
	 */
	private function cleanup_wpnotice_cooldown() {
		$flag = '_templately_cleaned_wpnotice_cooldown';

		if ( $this->options->get_option( $flag ) ) {
			return;
		}

		$transient = 'wpnotice_priority_time_expired';
		$limit     = defined( 'WPNOTICE_EXPIRED_TIME' ) ? intval( WPNOTICE_EXPIRED_TIME ) : 10 * HOUR_IN_SECONDS;

		if ( wp_using_ext_object_cache() ) {
			delete_transient( $transient );
		} else {
			$timeout = intval( get_option( '_transient_timeout_' . $transient ) );

			if ( $timeout > time() + $limit ) {
				delete_transient( $transient );
			}
		}

		$this->options->update_option( $flag, time() );
	}

	/**
	 * One-time cleanup: releases 3.8.0 to 3.9.2 wrote the AI editor chat (the
	 * request payload, the upstream response and the apply report) to the site
	 * log when WP_DEBUG_LOG was on. The plugin no longer writes it (spec 041
	 * FR-045); remove the lines already on disk from this site's log and its
	 * rotated `-old.log`. Every other line is kept byte for byte, in order.
	 *
	 * The flag is set before the files are read, so a failure (unwritable dir,
	 * a request cut short) costs one attempt per site, not a read of up to 10 MB
	 * on every admin page. Nothing read from the files is logged. Runs once (own
	 * flag), independent of the version gates.
	 *
	 * @return void
	 */
	private function cleanup_ai_editor_chat_log() {
		$flag = '_templately_cleaned_ai_editor_chat_log';

		if ( $this->options->get_option( $flag ) ) {
			return;
		}

		$this->options->update_option( $flag, time() );

		// Same dir as LogFile::path(), resolved without creating it.
		$upload_dir = wp_upload_dir( null, false );

		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			return;
		}

		$dir = $upload_dir['basedir'] . '/templately/log';

		if ( ! is_dir( $dir ) ) {
			return;
		}

		$live = LogFile::filename();
		$old  = substr( $live, 0, -4 ) . '-old.log';

		foreach ( [ $live, $old ] as $name ) {
			$path = $dir . '/' . $name;

			if ( is_file( $path ) && ! self::strip_chat_lines( $path ) ) {
				// The file name only: nothing read from the file is logged.
				Helper::log( 'Could not remove old AI editor chat lines from ' . $name, 'migrator', 'error' );
			}
		}
	}

	/**
	 * Remove the old AI editor chat lines from one log file.
	 *
	 * A chat line is a log header (`[Y-m-d H:i:s] [LEVEL] `) followed by the
	 * context `[ai-editor-request]`, `[ai-editor-response]` or
	 * `[ai-editor-apply-report]`. The lines after it up to the next log header
	 * are the rest of a multi-line body and go with it. The file is streamed into
	 * a temp file in the same dir and renamed over the original; a file with no
	 * chat line is not rewritten, and a file left empty is deleted. On any
	 * failure the original is left as it was and the temp file is removed.
	 * A line another request appends while the file is being read can be lost
	 * with the rename; accepted for this one rewrite per site of a debug log
	 * (review R1, 2026-12-01).
	 *
	 * @param string $path Absolute path of the log file.
	 * @return bool True when the file holds no chat line afterwards.
	 */
	private static function strip_chat_lines( $path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed line rewrite with a lock; WP_Filesystem has neither.
		$in = @fopen( $path, 'rb' );

		if ( ! $in ) {
			return false;
		}

		// LogFile::write() appends with LOCK_EX: hold it off while reading.
		@flock( $in, LOCK_EX );

		$out      = null;
		$tmp      = '';
		$ok       = true;
		$found    = false;
		$skipping = false;
		$kept     = 0;

		while ( true ) {
			$offset = ftell( $in );
			$line   = fgets( $in );

			if ( false === $line ) {
				break;
			}

			if ( self::is_log_header( $line ) ) {
				$skipping = self::is_chat_line( $line );
			}

			if ( $skipping ) {
				if ( ! $found ) {
					$found = true;
					$tmp   = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
					$out   = @fopen( $tmp, 'xb' );

					// Copy everything before the first chat line as it is.
					if ( ! $out || ! self::copy_head( $in, $out, $offset ) ) {
						$ok = false;
						break;
					}

					$kept = $offset;
				}
				continue;
			}

			if ( $found ) {
				if ( @fwrite( $out, $line ) !== strlen( $line ) ) {
					$ok = false;
					break;
				}
				$kept += strlen( $line );
			}
		}

		if ( $out ) {
			$ok = ( @fclose( $out ) && $ok );
		}

		@flock( $in, LOCK_UN );
		@fclose( $in );

		if ( ! $found ) {
			return true;
		}

		if ( $ok && 0 === $kept ) {
			@unlink( $tmp );
			return @unlink( $path );
		}

		if ( ! $ok || ! @rename( $tmp, $path ) ) {
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				@unlink( $tmp );
			}
			return false;
		}

		return true;
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Copy the first `$length` bytes of `$in` to `$out`, then return `$in` to
	 * where it was.
	 *
	 * @param resource $in     Source handle.
	 * @param resource $out    Target handle.
	 * @param int      $length Bytes to copy.
	 * @return bool
	 */
	private static function copy_head( $in, $out, $length ) {
		if ( $length <= 0 ) {
			return true;
		}

		$resume = ftell( $in );

		if ( 0 !== fseek( $in, 0 ) ) {
			return false;
		}

		$copied = stream_copy_to_stream( $in, $out, $length );

		return $copied === $length && 0 === fseek( $in, $resume );
	}

	/**
	 * Whether a line starts with a Templately log header: `[Y-m-d H:i:s] [`.
	 *
	 * @param string $line One physical line.
	 * @return bool
	 */
	private static function is_log_header( $line ) {
		return 1 === preg_match( '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] \[/', $line );
	}

	/**
	 * Whether a line is an AI editor chat line written by 3.8.0 to 3.9.2:
	 * `[Y-m-d H:i:s] [LEVEL] [ai-editor-request|ai-editor-response|ai-editor-apply-report] ...`.
	 *
	 * @param string $line One physical line.
	 * @return bool
	 */
	private static function is_chat_line( $line ) {
		return 1 === preg_match(
			'/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] \[[^\]\r\n]*\] \[ai-editor-(?:request|response|apply-report)\]/',
			$line
		);
	}
}
