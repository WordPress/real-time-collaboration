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
	 * 3. On `_wp_put_post_revision`, the engine works out the record,
	 *    credits any difference between the room and the saved content
	 *    to the saving user, checks that the record fits the saved text,
	 *    and this class writes it.
	 *
	 * An autosave gets no record: it is one user's draft copy and is
	 * overwritten. A post with no room gets none either: a save never
	 * creates a room.
	 *
	 * The records are meant for audits, so each one can be checked:
	 *
	 * - `contentHash` is the SHA-256 of the revision's content. A record
	 *   whose hash does not fit its revision was not written for that
	 *   content.
	 * - `prev` names the record before it, by revision and by the SHA-256
	 *   of that record as stored. A record that was changed or deleted
	 *   later breaks the chain. verify() checks both.
	 *
	 * The records live in post meta, which an administrator or another
	 * plugin can rewrite, chain and all. A site that needs more than that
	 * copies each record to a place WordPress cannot write to, on the
	 * `wp_rtc_authorship_recorded` action.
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
				static function ( array $record ) use ( $revision ): ?array {
					return self::write( $revision, $record );
				}
			);
			if ( is_wp_error( $result ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: no authorship record written for revision {$revision_id} (" . $result->get_error_message() . ')' );
			}
		}

		/**
		 * Gives a restored revision the runs of the revision it was
		 * restored from, plus who restored it. A failure here never fails
		 * the restore.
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
			try {
				self::restore( (int) $post_id, (int) $revision_id );
			} catch ( Throwable $error ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', 'wp-rtc: no authorship record written for the restore of revision ' . (int) $revision_id . ' (' . $error->getMessage() . ')' );
			}
		}

		/**
		 * The body of record_restore().
		 *
		 * @since n.e.x.t
		 *
		 * @param int $post_id     The post.
		 * @param int $revision_id The revision that was restored.
		 * @return void
		 */
		private static function restore( int $post_id, int $revision_id ): void {
			$new_id = self::$made[ $post_id ] ?? 0;
			unset( self::$made[ $post_id ] );

			$old = self::get( $revision_id );
			if ( $new_id <= $revision_id || null === $old ) {
				return;
			}

			// The new revision must be the copy of the restored one, and
			// the old record must be the one written for that content. A
			// restore of content the post has already makes no revision.
			$restored = get_post( $revision_id );
			$made     = get_post( $new_id );
			if (
				! $restored instanceof WP_Post ||
				! $made instanceof WP_Post ||
				$restored->post_content !== $made->post_content ||
				self::content_hash( $restored->post_content ) !== ( $old['contentHash'] ?? null )
			) {
				return;
			}

			// The save itself wrote no record: recording is off, or the
			// post has no room. A restore then writes none either.
			$own = self::get( $new_id );
			if ( null === $own ) {
				return;
			}

			// The position and exactness of the save itself, when it was
			// matched to the room.
			$head = array( 'exact' => false );
			if ( isset( $own['seq'] ) ) {
				$head = array(
					'seq'   => (int) $own['seq'],
					'head'  => (int) ( $own['head'] ?? $own['seq'] ),
					'exact' => ! empty( $own['exact'] ),
				);
			}
			$head['changes']      = false;
			$head['restoredFrom'] = $revision_id;
			$head['restoredBy']   = get_current_user_id();

			self::write(
				$made,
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
			$raw = self::stored( $revision_id );
			if ( null === $raw ) {
				return null;
			}

			return WP_Intent_Log_Authorship::unpack( json_decode( $raw, true ) );
		}

		/**
		 * The working record a new room starts with: the record of one of
		 * the post's newest revisions, when it was written for the
		 * content the room starts from (`contentHash`) and names the same
		 * blocks with the same lengths.
		 *
		 * This is what carries authorship across a reset of the room. A
		 * few revisions are looked at, not only the newest: a revision
		 * can have no record and the same content.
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
			$content_hash = self::content_hash( $post->post_content );
			foreach ( $revision_ids as $revision_id ) {
				$revision = self::get( (int) $revision_id );
				if ( null === $revision || ( $revision['contentHash'] ?? null ) !== $content_hash ) {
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
		 * Checks the records of a post's revisions, oldest first: whether
		 * each was written for the content its revision holds, and
		 * whether it names the record before it as that record is stored
		 * today.
		 *
		 * For example:
		 *
		 *     array(
		 *         array( 'revision' => 41, 'record' => 'yes', 'content' => 'ok', 'chain' => 'start' ),
		 *         array( 'revision' => 44, 'record' => 'no', 'content' => '', 'chain' => '' ),
		 *         array( 'revision' => 47, 'record' => 'yes', 'content' => 'ok', 'chain' => 'ok' ),
		 *     )
		 *
		 * `content` is `ok` or `changed`. `chain` is one of:
		 *
		 * - `start`: the first record of the post.
		 * - `ok`: it names the record before it, unchanged.
		 * - `gone`: the record it names is not there. WordPress deletes
		 *   the oldest revisions of a post when a limit is set, so this is
		 *   expected for the oldest record that is left, and for no other.
		 * - `broken`: the record before it was changed, or it names
		 *   another one.
		 *
		 * @since n.e.x.t
		 *
		 * @param int $post_id A post.
		 * @return array[] One row per revision that is not an autosave.
		 */
		public static function verify( int $post_id ): array {
			$revisions = wp_get_post_revisions(
				$post_id,
				array(
					'order'         => 'ASC',
					'check_enabled' => false,
				)
			);
			$rows      = array();
			$before    = null;
			foreach ( $revisions as $revision ) {
				if ( wp_is_post_autosave( $revision ) ) {
					continue;
				}
				$row    = array(
					'revision' => (int) $revision->ID,
					'record'   => 'no',
					'content'  => '',
					'chain'    => '',
				);
				$raw    = self::stored( (int) $revision->ID );
				$record = self::get( (int) $revision->ID );
				if ( null === $raw || null === $record ) {
					$rows[] = $row;
					continue;
				}

				$row['record']  = 'yes';
				$row['content'] = 'changed';
				if ( self::content_hash( $revision->post_content ) === ( $record['contentHash'] ?? null ) ) {
					$row['content'] = 'ok';
				}

				$prev         = $record['prev'] ?? null;
				$row['chain'] = 'broken';
				if ( null === $prev && null === $before ) {
					$row['chain'] = 'start';
				} elseif ( is_array( $prev ) && null === $before && null === self::stored( (int) ( $prev['revision'] ?? 0 ) ) ) {
					$row['chain'] = 'gone';
				} elseif ( is_array( $prev ) && null !== $before && ( $prev['revision'] ?? null ) === $before['revision'] && ( $prev['hash'] ?? null ) === $before['hash'] ) {
					$row['chain'] = 'ok';
				}

				$before = array(
					'revision' => (int) $revision->ID,
					'hash'     => hash( 'sha256', $raw ),
				);
				$rows[] = $row;
			}

			return $rows;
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

			foreach ( $record['blocks'] as $block ) {
				if ( ! empty( $block['new'] ) ) {
					$count( (int) ( $block['by'] ?? 0 ), 'blocks_added', 1 );
				}
				foreach ( $block['fields'] as $runs ) {
					foreach ( $runs as $run ) {
						$count( $run['by'], 'wrote', $run['len'] );
						if ( ! empty( $run['new'] ) ) {
							$count( $run['by'], 'added', $run['len'] );
						}
					}
				}
				foreach ( $block['attrs'] ?? array() as $mark ) {
					if ( ! empty( $mark['new'] ) ) {
						$count( (int) ( $mark['by'] ?? 0 ), 'attributes_changed', 1 );
					}
				}
			}

			foreach ( $record['removed'] as $entry ) {
				if ( isset( $entry['len'] ) ) {
					$count( (int) $entry['removedBy'], 'removed', (int) $entry['len'] );
				}
			}

			ksort( $users, SORT_NUMERIC );

			return $users;
		}

		/**
		 * A record as JSON.
		 *
		 * The blocks, the texts of a block, its settings and the post's
		 * fields are maps by name. PHP writes an empty map as a JSON
		 * list, so each is written as an object here.
		 *
		 *     { "blocks": {}, "props": {}, "removed": {}, "removedBlocks": [] }
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record    A revision record.
		 * @param int   $flags     Flags for wp_json_encode().
		 * @param bool  $as_stored Whether to write the short form that is
		 *                         stored (WP_Intent_Log_Authorship::pack()).
		 *                         False writes the record as get() gives it.
		 * @return string|null The JSON, or null when it cannot be written.
		 */
		public static function encode( array $record, int $flags = 0, bool $as_stored = true ): ?string {
			if ( $as_stored ) {
				$record = WP_Intent_Log_Authorship::pack( $record );
				foreach ( $record['removed'] as $id => $fields ) {
					$record['removed'][ $id ] = (object) $fields;
				}
				$record['removed'] = (object) $record['removed'];
			}

			foreach ( $record['blocks'] as $id => $block ) {
				$block['fields'] = (object) $block['fields'];
				if ( isset( $block['attrs'] ) ) {
					$block['attrs'] = (object) $block['attrs'];
				}
				$record['blocks'][ $id ] = $block;
			}
			$record['blocks'] = (object) $record['blocks'];
			$record['props']  = (object) $record['props'];

			$json = wp_json_encode( $record, $flags );
			if ( ! is_string( $json ) ) {
				return null;
			}

			return $json;
		}

		/**
		 * Deletes every record of the current site. Runs when the plugin
		 * is deleted. The rows go in batches, so a site with many
		 * revisions does not run one very large query.
		 *
		 * @since n.e.x.t
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @return void
		 */
		public static function delete_all(): void {
			global $wpdb;

			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A bulk delete at uninstall.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1000", self::META_KEY ) );
			} while ( is_int( $deleted ) && $deleted > 0 );

			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( 'post_meta' );
			}
		}

		/**
		 * The SHA-256 of a revision's content, as the records hold it.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $content Post content.
		 * @return string The hash, in hex.
		 */
		public static function content_hash( string $content ): string {
			return hash( 'sha256', $content );
		}

		/**
		 * The record of a revision as it is stored: a JSON text.
		 *
		 * @since n.e.x.t
		 *
		 * @param int $revision_id A revision.
		 * @return string|null The stored text, or null when there is none.
		 */
		private static function stored( int $revision_id ): ?string {
			if ( $revision_id <= 0 ) {
				return null;
			}
			$raw = get_metadata( 'post', $revision_id, self::META_KEY, true );
			if ( ! is_string( $raw ) || '' === $raw ) {
				return null;
			}

			return $raw;
		}

		/**
		 * The newest revision of a post before a given one that has a
		 * record, with the SHA-256 of that record as stored.
		 *
		 * @since n.e.x.t
		 *
		 * @param WP_Post $revision A revision.
		 * @return array{revision: int, hash: string}|null The record
		 *               before, or null when this is the post's first.
		 */
		private static function record_before( WP_Post $revision ): ?array {
			$revision_ids = get_posts(
				array(
					'post_parent'    => (int) $revision->post_parent,
					'post_type'      => 'revision',
					'post_status'    => 'inherit',
					'posts_per_page' => 2,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'meta_key'       => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One post's revisions.
				)
			);
			foreach ( $revision_ids as $revision_id ) {
				$raw = self::stored( (int) $revision_id );
				if ( (int) $revision_id < (int) $revision->ID && null !== $raw ) {
					return array(
						'revision' => (int) $revision_id,
						'hash'     => hash( 'sha256', $raw ),
					);
				}
			}

			return null;
		}

		/**
		 * Writes a record on a revision, with what makes it checkable
		 * later: the hash of the revision's content and the record before
		 * it (see verify()).
		 *
		 * `update_post_meta()` on a revision ID writes to the parent post,
		 * so the meta is written with `update_metadata()`.
		 *
		 * @since n.e.x.t
		 *
		 * @param WP_Post $revision The revision.
		 * @param array   $record   The revision record.
		 * @return array|null The record as it is stored, or null when it
		 *                    could not be written.
		 */
		private static function write( WP_Post $revision, array $record ): ?array {
			$revision_id = (int) $revision->ID;
			$own         = self::get( $revision_id );

			$record['contentHash'] = self::content_hash( $revision->post_content );
			unset( $record['prev'] );
			// A record that is written again (a restore) keeps its place.
			$prev = $own['prev'] ?? self::record_before( $revision );
			if ( null !== $prev ) {
				$record['prev'] = $prev;
			}

			$json = self::encode( $record );
			if ( null === $json ) {
				return null;
			}
			if ( self::stored( $revision_id ) !== $json && false === update_metadata( 'post', $revision_id, self::META_KEY, wp_slash( $json ) ) ) {
				return null;
			}

			/**
			 * Fires when the record of who wrote what is written on a
			 * revision. A site that keeps its audit records outside
			 * WordPress copies them from here.
			 *
			 * It fires twice for a restored revision. WordPress restores
			 * by saving the post, so the record of that save is written
			 * first, and the record with the restored revision's writers
			 * then takes its place. The second time `$replaces` is true:
			 * keep that record for the revision and drop the first.
			 *
			 * @since n.e.x.t
			 *
			 * @param int    $revision_id The revision.
			 * @param array  $record      The record, as
			 *                            wp_rtc_get_revision_authorship() gives it.
			 * @param string $json        The record as it is stored.
			 * @param int    $post_id     The post.
			 * @param bool   $replaces    Whether the record takes the place
			 *                            of one that was written for this
			 *                            revision before.
			 */
			do_action( 'wp_rtc_authorship_recorded', $revision_id, $record, $json, (int) $revision->post_parent, null !== $own );

			return $record;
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
