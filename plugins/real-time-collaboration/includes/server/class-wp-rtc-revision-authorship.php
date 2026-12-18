<?php
/**
 * WP_RTC_Revision_Authorship class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Revision_Authorship' ) ) {

	/**
	 * Saves who wrote what with each revision of a post.
	 *
	 * WordPress revisions are the long-term record. A post's room (its
	 * shared editing session) only keeps a working record between saves.
	 * When a save makes a revision, this class asks the intent-log engine
	 * for the record at the position the save matches, and writes it as
	 * meta on the revision. The format is described in
	 * `docs/attribution.md`.
	 *
	 * How a save works:
	 *
	 * 1. The editor tab sends its waiting edits and adds the position its
	 *    editor shows to the save request (`collaboration_seq`).
	 * 2. WordPress saves the post and makes the revision.
	 * 3. On `_wp_put_post_revision`, the engine works out the record under
	 *    the room lock, credits any difference between the room and the
	 *    saved content to the saving user, checks that the record fits
	 *    the saved text, and this class writes it.
	 *
	 * An autosave gets no record: it is one user's draft copy and is
	 * overwritten. A post with no room gets none either: a save never
	 * creates a room.
	 *
	 * @since n.e.x.t
	 */
	class WP_RTC_Revision_Authorship {
		/**
		 * The meta key of the record on a revision.
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const META_KEY = '_wp_rtc_authorship';

		/**
		 * The field of a save request that names the position the saving
		 * editor shows.
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const REQUEST_FIELD = 'collaboration_seq';

		/**
		 * How many of a post's newest revisions are looked at for a
		 * record a new room can start from.
		 *
		 * @since n.e.x.t
		 * @var int
		 */
		const REVISIONS_TO_CHECK = 5;

		/**
		 * The position named by the current save request, by post ID.
		 *
		 * @since n.e.x.t
		 * @var array<int, int>
		 */
		private static $named = array();

		/**
		 * The newest revision this request made, by post ID.
		 *
		 * @since n.e.x.t
		 * @var array<int, int>
		 */
		private static $made = array();

		/**
		 * Hooks the save.
		 *
		 * @since n.e.x.t
		 *
		 * @return void
		 */
		public static function register(): void {
			add_action( 'registered_post_type', array( __CLASS__, 'watch_post_type' ) );
			foreach ( get_post_types() as $post_type ) {
				self::watch_post_type( $post_type );
			}
			add_action( '_wp_put_post_revision', array( __CLASS__, 'record_revision' ) );
			add_action( 'wp_restore_post_revision', array( __CLASS__, 'record_restore' ), 10, 2 );
		}

		/**
		 * Reads the named position from the REST saves of one post type.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $post_type A post type.
		 * @return void
		 */
		public static function watch_post_type( $post_type ): void {
			add_filter( "rest_pre_insert_{$post_type}", array( __CLASS__, 'note_named_position' ), 10, 2 );
		}

		/**
		 * Remembers the position a REST save names, for the revision the
		 * save is about to make.
		 *
		 * @since n.e.x.t
		 *
		 * @param stdClass|WP_Error $prepared The prepared post.
		 * @param WP_REST_Request   $request  The request.
		 * @return stdClass|WP_Error The prepared post, unchanged.
		 */
		public static function note_named_position( $prepared, $request ) {
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			$post_id = (int) ( $prepared->ID ?? 0 );
			if ( $post_id <= 0 ) {
				return $prepared;
			}

			unset( self::$named[ $post_id ] );
			$seq = $request[ self::REQUEST_FIELD ] ?? null;
			if ( is_numeric( $seq ) && (int) $seq >= 0 ) {
				self::$named[ $post_id ] = (int) $seq;
			}

			return $prepared;
		}

		/**
		 * Writes the record of who wrote what on a new revision. A
		 * failure here never fails the save.
		 *
		 * @since n.e.x.t
		 *
		 * @param int $revision_id The new revision.
		 * @return void
		 */
		public static function record_revision( $revision_id ): void {
			try {
				self::record( (int) $revision_id );
			} catch ( Throwable $error ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', 'wp-rtc: no authorship record written for revision ' . (int) $revision_id . ' (' . $error->getMessage() . ')' );
			}
		}

		/**
		 * The body of record_revision().
		 *
		 * @since n.e.x.t
		 *
		 * @param int $revision_id The new revision.
		 * @return void
		 */
		private static function record( int $revision_id ): void {
			$revision = get_post( $revision_id );
			if ( ! $revision instanceof WP_Post || 'revision' !== $revision->post_type ) {
				return;
			}
			$post_id = (int) $revision->post_parent;
			$named   = self::$named[ $post_id ] ?? null;
			unset( self::$named[ $post_id ] );

			// An autosave is one user's draft copy and is overwritten.
			if ( wp_is_post_autosave( $revision ) ) {
				return;
			}
			self::$made[ $post_id ] = $revision_id;

			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || ! wp_rtc_is_collaboration_enabled() ) {
				return;
			}
			$room   = 'postType/' . $post->post_type . ':' . $post->ID;
			$engine = self::engine_for( $room );
			if ( null === $engine ) {
				return;
			}

			$specs = array();
			if ( '' !== $revision->post_content ) {
				$specs = WP_Intent_Log_Engine::blocks_to_specs( parse_blocks( $revision->post_content ), $post_id, array() );
			}

			// The revision's author is the user who saved.
			$user_id = (int) $revision->post_author;
			if ( $user_id <= 0 ) {
				$user_id = get_current_user_id();
			}

			$result = $engine->save_authorship(
				$room,
				$named,
				$specs,
				array(
					'title'   => $revision->post_title,
					'excerpt' => $revision->post_excerpt,
				),
				$user_id,
				static function ( array $record ) use ( $revision_id ): bool {
					return self::write( $revision_id, $record );
				}
			);
			if ( is_wp_error( $result ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: no authorship record written for revision {$revision_id} (" . $result->get_error_message() . ')' );
			}
		}

		/**
		 * Gives a restored revision the runs of the revision it was
		 * restored from, plus who restored it.
		 *
		 * WordPress restores a revision by saving the post with the old
		 * content, which makes a new revision. That save names no
		 * position, so its record credits the whole difference to the
		 * user who restored. The old revision knows better who wrote the
		 * content.
		 *
		 * @since n.e.x.t
		 *
		 * @param int $post_id     The post.
		 * @param int $revision_id The revision that was restored.
		 * @return void
		 */
		public static function record_restore( $post_id, $revision_id ): void {
			$post_id = (int) $post_id;
			$new_id  = self::$made[ $post_id ] ?? 0;
			unset( self::$made[ $post_id ] );

			$old = self::get( (int) $revision_id );
			if ( $new_id <= (int) $revision_id || null === $old ) {
				return;
			}

			// The new revision must be the copy of the restored one. A
			// restore of content the post has already makes no revision.
			$restored = get_post( (int) $revision_id );
			$made     = get_post( $new_id );
			if ( ! $restored instanceof WP_Post || ! $made instanceof WP_Post || $restored->post_content !== $made->post_content ) {
				return;
			}

			// The position and exactness of the save itself, when it was
			// matched to the room.
			$head = array( 'exact' => false );
			$own  = self::get( $new_id );
			if ( null !== $own && isset( $own['seq'] ) ) {
				$head = array(
					'seq'   => (int) $own['seq'],
					'exact' => ! empty( $own['exact'] ),
				);
			}
			$head['changes']      = false;
			$head['restoredFrom'] = (int) $revision_id;
			$head['restoredBy']   = get_current_user_id();

			self::write(
				$new_id,
				WP_Intent_Log_Authorship::to_revision_record( WP_Intent_Log_Authorship::from_revision_record( $old ), $head )
			);
		}

		/**
		 * The record of who wrote what that is saved with a revision.
		 *
		 * @since n.e.x.t
		 *
		 * @param int $revision_id A revision.
		 * @return array|null The record, or null when the revision has
		 *                    none this version can read.
		 */
		public static function get( int $revision_id ): ?array {
			$raw = get_metadata( 'post', $revision_id, self::META_KEY, true );
			if ( ! is_string( $raw ) || '' === $raw ) {
				return null;
			}
			$record = json_decode( $raw, true );
			if ( ! is_array( $record ) || WP_Intent_Log_Authorship::VERSION !== ( $record['v'] ?? null ) ) {
				return null;
			}

			return $record;
		}

		/**
		 * The working record a new room starts with: the record of one of
		 * the post's newest revisions, when it describes the content the
		 * room starts from (the same blocks and the same lengths).
		 *
		 * This is what carries authorship across a reset of the room. A
		 * few revisions are looked at, not only the newest: a save that
		 * changed only the title makes a revision with no record and the
		 * same content.
		 *
		 * @since n.e.x.t
		 *
		 * @param WP_Post $post    The room's post.
		 * @param array   $genesis The document the room starts with.
		 * @return array|null The working record, or null when no revision
		 *                    has a record that fits.
		 */
		public static function record_for_new_room( WP_Post $post, array $genesis ): ?array {
			$revision_ids = wp_get_post_revisions(
				$post->ID,
				array(
					'posts_per_page' => self::REVISIONS_TO_CHECK,
					'fields'         => 'ids',
					'check_enabled'  => false,
				)
			);
			foreach ( $revision_ids as $revision_id ) {
				$revision = self::get( (int) $revision_id );
				if ( null === $revision ) {
					continue;
				}
				$record = WP_Intent_Log_Authorship::for_new_room( $revision, $genesis );
				if ( null !== $record ) {
					return $record;
				}
			}

			return null;
		}

		/**
		 * What each user did in one revision record, in numbers.
		 *
		 *     // User 12 wrote 62 of the 100 units the revision holds, and
		 *     // added 20 of them in this revision.
		 *     array( 12 => array( 'wrote' => 62, 'added' => 20, 'removed' => 0, 'blocks_added' => 1, 'attributes_changed' => 0 ) )
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record A revision record.
		 * @return array<int, array{wrote: int, added: int, removed: int, blocks_added: int, attributes_changed: int}>
		 *               The numbers by user ID. User 0 is "unknown".
		 */
		public static function summarize( array $record ): array {
			$users = array();
			$count = static function ( int $user, string $what, int $amount ) use ( &$users ): void {
				if ( ! isset( $users[ $user ] ) ) {
					$users[ $user ] = array(
						'wrote'              => 0,
						'added'              => 0,
						'removed'            => 0,
						'blocks_added'       => 0,
						'attributes_changed' => 0,
					);
				}
				$users[ $user ][ $what ] += $amount;
			};

			$blocks = is_array( $record['blocks'] ?? null ) ? $record['blocks'] : array();
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				if ( ! empty( $block['new'] ) ) {
					$count( (int) ( $block['by'] ?? 0 ), 'blocks_added', 1 );
				}
				foreach ( is_array( $block['fields'] ?? null ) ? $block['fields'] : array() as $runs ) {
					foreach ( is_array( $runs ) ? $runs : array() as $run ) {
						$user = (int) ( $run['by'] ?? 0 );
						$count( $user, 'wrote', (int) ( $run['len'] ?? 0 ) );
						if ( ! empty( $run['new'] ) ) {
							$count( $user, 'added', (int) ( $run['len'] ?? 0 ) );
						}
					}
				}
				foreach ( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() as $mark ) {
					if ( is_array( $mark ) && ! empty( $mark['new'] ) ) {
						$count( (int) ( $mark['by'] ?? 0 ), 'attributes_changed', 1 );
					}
				}
			}

			foreach ( is_array( $record['removed'] ?? null ) ? $record['removed'] : array() as $entry ) {
				if ( is_array( $entry ) && isset( $entry['len'] ) ) {
					$count( (int) ( $entry['by'] ?? 0 ), 'removed', (int) $entry['len'] );
				}
			}

			ksort( $users, SORT_NUMERIC );

			return $users;
		}

		/**
		 * A record as JSON, the way it is stored.
		 *
		 * The blocks, the texts of a block, its settings and the post's
		 * fields are maps by name. PHP writes an empty map as a JSON
		 * list, so each is written as an object here.
		 *
		 *     { "blocks": {}, "props": {}, "removed": [] }
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record A revision record.
		 * @param int   $flags  Flags for wp_json_encode().
		 * @return string|null The JSON, or null when it cannot be written.
		 */
		public static function encode( array $record, int $flags = 0 ): ?string {
			$blocks = array();
			if ( is_array( $record['blocks'] ?? null ) ) {
				$blocks = $record['blocks'];
			}
			foreach ( $blocks as $id => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				foreach ( array( 'fields', 'attrs' ) as $map ) {
					if ( is_array( $block[ $map ] ?? null ) ) {
						$block[ $map ] = (object) $block[ $map ];
					}
				}
				$blocks[ $id ] = $block;
			}
			$record['blocks'] = (object) $blocks;

			$props = array();
			if ( is_array( $record['props'] ?? null ) ) {
				$props = $record['props'];
			}
			$record['props'] = (object) $props;

			$json = wp_json_encode( $record, $flags );
			if ( ! is_string( $json ) ) {
				return null;
			}

			return $json;
		}

		/**
		 * Deletes every record of the current site. Runs when the plugin
		 * is deleted.
		 *
		 * @since n.e.x.t
		 *
		 * @return void
		 */
		public static function delete_all(): void {
			delete_metadata( 'post', 0, self::META_KEY, '', true );
		}

		/**
		 * Writes a record on a revision.
		 *
		 * `update_post_meta()` on a revision ID writes to the parent post,
		 * so the meta is written with `update_metadata()`.
		 *
		 * @since n.e.x.t
		 *
		 * @param int   $revision_id The revision.
		 * @param array $record      The revision record.
		 * @return bool Whether the record is stored.
		 */
		private static function write( int $revision_id, array $record ): bool {
			$json = self::encode( $record );
			if ( null === $json ) {
				return false;
			}
			if ( get_metadata( 'post', $revision_id, self::META_KEY, true ) === $json ) {
				return true;
			}

			return false !== update_metadata( 'post', $revision_id, self::META_KEY, wp_slash( $json ) );
		}

		/**
		 * The intent-log engine for a post's room, when the room exists
		 * and is intent-log's. Looking never creates a room.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return WP_Intent_Log_Engine|null The engine, or null.
		 */
		private static function engine_for( string $room ): ?WP_Intent_Log_Engine {
			$storage = wp_rtc_get_storage();
			$engine  = ( new WP_RTC_Engine_Registry( $storage ) )->get_engine_for_room( $room );
			if ( ! $engine instanceof WP_Intent_Log_Engine ) {
				return null;
			}
			if ( method_exists( $storage, 'peek_room_engine' ) ) {
				$lineage = $storage->peek_room_engine( $room );
			} else {
				$lineage = $storage->get_room_engine( $room );
			}
			if ( $lineage !== $engine->get_slug() ) {
				return null;
			}

			return $engine;
		}
	}
}
