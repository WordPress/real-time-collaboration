<?php
/**
 * WP_Intent_Log_Engine class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Engine' ) ) {

	/**
	 * The intent-log sync engine: a server-sequenced log of typed intents
	 * with server-side rebase, per-intent verdicts, and an escalation
	 * lane — the server half of the engine whose client core lives in
	 * `src/engines/intent-log/` and is specified in
	 * `src/engines/intent-log/SPEC.md`.
	 *
	 * Wire protocol over the transport's typed updates:
	 *
	 * - `snapshot` (server → client): JSON `{ doc }` — the genesis document,
	 *   stored as the room's first row when the room initializes from post
	 *   content. Clients bootstrap from it and treat its position as seq 0.
	 * - `intent` (client → server → clients): JSON intent envelope. Clients
	 *   send authored intents; the server plans them (WP_Intent_Log_Planner),
	 *   stores ACCEPTED intents with their transformed payloads, and relays
	 *   those rows to every client (including the author, who needs the
	 *   authoritative transformed form). The engine log = intent rows in
	 *   storage order; an intent's `baseSeq` counts intent rows. Each
	 *   stored intent row carries `seq`, the room's position after it
	 *   (the first edit of a room has 1), stamped by the server. A tab
	 *   checks it and starts the room over when a number is missing.
	 *   A tab sends one group of edits and waits for the answer before
	 *   it sends the next. An edit sent too early is refused as
	 *   `stale-base` (see drop_repeats()). A tab may mark one of its own
	 *   edits with `heldByTab: { reason, clashSeq }`, when the edit clashes
	 *   with a row the tab already received. The server stores a marked
	 *   edit as a review item and does not combine it.
	 * - `held` (server → clients): JSON `{ intent, authorTabId, reason }` —
	 *   an held intent held for review (the proposal lane).
	 * - `discarded` (server → clients): JSON `{ intentId, reason }` — a discarded
	 *   verdict marker, persisted so redelivered intents settle
	 *   identically (exactly-once semantics over at-least-once transports).
	 *
	 * Ingest responds with a per-intent `verdicts` array through the
	 * transport (applied / held / discarded), which is the client's ack.
	 *
	 * Attribution: `authorTabId` is stamped server-side as
	 * `u{user_id}c{client_id}` — the user half is authenticated, the client
	 * half is bound by the transport's client-id ownership check, and the
	 * per-tab client id preserves the planner's one-session-per-actor
	 * authoring model. Client-sent authorTabId values are ignored.
	 *
	 * An edit that makes an accepted review item may carry `accepts`,
	 * the ids of the set-aside edits it makes again. The server checks
	 * them and stamps `creditTo`, the user who wrote those edits (see
	 * credits_for()). A tab can never send `creditTo` itself. The
	 * record of who wrote what (WP_Intent_Log_Authorship) reads it.
	 *
	 * Compaction: a checkpoint snapshot row is appended once
	 * `wp_rtc_intent_log_checkpoint_interval` intent rows (default 500)
	 * accumulate since the previous checkpoint; history below the previous
	 * checkpoint is then trimmed and recorded as the room floor. Clients
	 * whose cursor falls below the floor bootstrap again from the retained
	 * checkpoint snapshot, and unresolved proposals below the trim are
	 * re-appended so review work survives (see maybe_checkpoint()). The
	 * rows between the previous checkpoint and the newest one stay stored,
	 * and load_room() keeps them in the history, so an edit made just
	 * before a checkpoint is still combined after it.
	 *
	 * Genesis/materialization map a block's inner HTML onto the engine's
	 * `content` field plus the `_wrapper` internal attr (the Phase 2a
	 * model); since client-authored save markup landed, the client
	 * bridge keeps BOTH save-accurate (wrapper refresh + save-derived
	 * content for non-rich-text blocks), so sourced-attribute edits
	 * survive materialization.
	 *
	 * @since 7.2.0
	 * @access private
	 */
	class WP_Intent_Log_Engine implements WP_RTC_Engine {
		/**
		 * Engine slug.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const SLUG = 'intent-log';

		/**
		 * Engine protocol version. Version 4 replaced the three text edits
		 * (`insert_text`, `delete_text`, `replace_text`) with one,
		 * `edit_text`, whose payload is a list of Delta steps. Version 5
		 * renamed row types, fields and verdicts (`held`, `discarded`,
		 * `decided`, `authorTabId`, `seenVersion`, `set_text`), made a
		 * format change a step of `edit_text`, and removed `format_text`.
		 *
		 * A room remembers the number it was written with (see
		 * PROTOCOL_META_KEY). A room written with a lower number is started
		 * over from the saved post when it is loaded (see load_room()).
		 *
		 * @since 7.2.0
		 * @var int
		 */
		const PROTOCOL_VERSION = 5;

		/**
		 * Room-meta key that holds the protocol version a room was written
		 * with. It is stamped when the room's first document is stored,
		 * beside the engine lineage, and goes away with the room when the
		 * room is reset.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const PROTOCOL_META_KEY = 'intent_log_protocol';

		/**
		 * Room-meta key that holds the record of who wrote what, as it is
		 * at each stored snapshot of the room (see
		 * WP_Intent_Log_Authorship). At most two: one for the oldest
		 * stored snapshot and one for the newest.
		 *
		 * Each entry names the saved position its record was cleaned up
		 * at (`cleanAt`, see AUTHORSHIP_SAVED_META_KEY), or null.
		 *
		 *     array(
		 *         array( 'seq' => 500, 'cleanAt' => 480, 'record' => array( ... ) ),
		 *         array( 'seq' => 1000, 'cleanAt' => 480, 'record' => array( ... ) ),
		 *     )
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const AUTHORSHIP_META_KEY = 'intent_log_authorship';

		/**
		 * Room-meta key that holds the position of the newest save that
		 * made a revision. The record of who wrote what marks what was
		 * added and removed since that position.
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const AUTHORSHIP_SAVED_META_KEY = 'intent_log_saved_seq';

		/**
		 * The most review items one accepting edit may name (see
		 * is_usable_accepts()).
		 *
		 * @since n.e.x.t
		 * @var int
		 */
		const MAX_ACCEPTS = 64;

		/**
		 * The edit types of earlier protocols. No tab may send them, and a
		 * stored row of one of these types marks a room this version cannot
		 * read.
		 *
		 * @since 0.0.3
		 * @var string[]
		 */
		const REMOVED_EDIT_TYPES = array( 'insert_text', 'delete_text', 'replace_text', 'format_text' );

		/**
		 * The most parts one edit from a tab may have (see
		 * is_usable_payload_parts()). An edit gets one more part for each
		 * split of its text that it had not seen.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		const MAX_PAYLOAD_PARTS = 64;

		/**
		 * Update type: client-authored intent (stored transformed; when the
		 * transform moved it, `payloadAsSent` keeps the payload as sent).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_INTENT = 'intent';

		/**
		 * Update type: room genesis snapshot.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_SNAPSHOT = 'snapshot';

		/**
		 * Update type: an held intent held for review (the proposal lane).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_HELD = 'held';

		/**
		 * Update type: persisted discarded-verdict marker.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_DISCARDED = 'discarded';

		/**
		 * Update type: a proposal's terminal state (client-sendable).
		 * `{ heldEditId, decision: restored|dismissed }`, server-stamped
		 * with `decidedBy` and `time`. Idempotent by heldEditId.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_DECIDED = 'decided';

		/**
		 * Client-sent only, never stored: cancels intents that are still
		 * queued (the pre-settle undo lane). All-or-nothing per cancel
		 * row: if
		 * ANY target already settled, nothing cancels and the cancel acks
		 * `cancel-too-late` (the client resurrects the unit from the
		 * accepted rows). Confirmed cancellations settle each target as a
		 * `discarded`/`canceled` marker row, so redeliveries stay idempotent.
		 */
		const UPDATE_TYPE_CANCEL = 'cancel';

		/**
		 * Escalation reason for intents whose payload carries markup the
		 * authoring user may not publish (per `wp_kses_post`): the intent is
		 * held for review instead of applied, and only a user with
		 * `unfiltered_html` can meaningfully restore it (a restore re-authors
		 * the content as ordinary intents under the RESTORER's capability, so
		 * an unprivileged restore simply re-holds).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const HOLD_REQUIRES_APPROVAL = 'requires-approval';

		/**
		 * Storage backend.
		 *
		 * @since 7.2.0
		 * @var WP_RTC_Storage
		 */
		private WP_RTC_Storage $storage;

		/**
		 * Loaded room state, keyed by room. Each entry remembers the id of
		 * the room's newest stored row at the time it was loaded (its
		 * `cursor`), and load_room() uses the entry only while that row is
		 * still the newest. Row ids only grow and are never used twice, so
		 * a write or a reset by another process always shows.
		 *
		 * @since 7.2.0
		 * @var array<string, array>
		 */
		private array $room_state = array();

		/**
		 * Per-request debug info stash, keyed by room (ingest fills it,
		 * get_updates_since attaches it as the `_debug` envelope when the
		 * request opted in).
		 *
		 * @since 7.2.0
		 * @var array<string, array>
		 */
		private array $debug_stash = array();

		/**
		 * The newest position of a room after this request's commit, keyed
		 * by room. The read half of the same request sends it as `seq`.
		 *
		 * @since 0.0.3
		 * @var array<string, int>
		 */
		private array $head_seq_stash = array();

		/**
		 * Constructor.
		 *
		 * @since 7.2.0
		 *
		 * @param WP_RTC_Storage $storage Storage backend.
		 */
		public function __construct( WP_RTC_Storage $storage ) {
			$this->storage = $storage;
		}

		/**
		 * Returns the engine slug.
		 *
		 * @since 7.2.0
		 *
		 * @return string Engine slug.
		 */
		public function get_slug(): string {
			return self::SLUG;
		}

		/**
		 * Returns the engine protocol version.
		 *
		 * @since 7.2.0
		 *
		 * @return int Protocol version.
		 */
		public function get_protocol_version(): int {
			return self::PROTOCOL_VERSION;
		}

		/**
		 * Returns the update types this engine accepts on the route. Clients
		 * may only SEND `intent`; the rest are server-emitted (enforced in
		 * handle_updates).
		 *
		 * @since 7.2.0
		 *
		 * @return string[] Accepted update types.
		 */
		public function get_update_types(): array {
			return array(
				self::UPDATE_TYPE_INTENT,
				self::UPDATE_TYPE_SNAPSHOT,
				self::UPDATE_TYPE_HELD,
				self::UPDATE_TYPE_DISCARDED,
				self::UPDATE_TYPE_DECIDED,
				self::UPDATE_TYPE_CANCEL,
			);
		}

		/**
		 * The server-stamped actor id for a request.
		 *
		 * @since 7.2.0
		 *
		 * @param int $client_id Transport client id.
		 * @return string Actor id.
		 */
		public static function author_tab_id( int $client_id ): string {
			return 'u' . get_current_user_id() . 'c' . $client_id;
		}

		/**
		 * Tokens for locks this instance currently holds, by room.
		 *
		 * @since 0.5.0
		 *
		 * @var array<string, string>
		 */
		private $room_lock_tokens = array();

		/**
		 * Acquires the per-room ingest lock (Core-style options-row lock;
		 * see WP_RTC_Room_Lock for why not GET_LOCK).
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return true|WP_Error True when held, retryable error otherwise.
		 */
		private function acquire_room_lock( string $room ) {
			// 5s budget; a plan is milliseconds, so contention clears fast.
			$token = WP_RTC_Room_Lock::acquire( $this->room_lock_name( $room ), 5.0 );
			if ( is_wp_error( $token ) ) {
				// Budget exhausted: the client retries on its normal poll
				// cadence.
				return $token;
			}
			$this->room_lock_tokens[ $room ] = $token;

			return true;
		}

		/**
		 * Releases the per-room ingest lock.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 */
		private function release_room_lock( string $room ): void {
			WP_RTC_Room_Lock::release(
				$this->room_lock_name( $room ),
				(string) ( $this->room_lock_tokens[ $room ] ?? '' )
			);
			unset( $this->room_lock_tokens[ $room ] );
		}

		/**
		 * The lock option name for a room, table-prefixed for isolation and
		 * hashed to a bounded length.
		 *
		 * @since 7.2.0
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @param string $room Room identifier.
		 * @return string Lock name.
		 */
		private function room_lock_name( string $room ): string {
			return WP_RTC_Room_Lock::name_for_room( $room );
		}

		/**
		 * Ingests a batch of intent updates from one client.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param int    $cursor    Client transport cursor (unused; intents
		 *                          carry their own baseSeq).
		 * @param array  $updates   Typed updates.
		 * @param array  $context   Transport context.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 */
		public function handle_updates( string $room, int $client_id, int $cursor, array $updates, array $context ) {
			if ( array() === $updates ) {
				return array( 'verdicts' => null );
			}

			/*
			 * Serialize ingest per room: the whole design rests on a single
			 * server-assigned total order, and load→plan→commit is not
			 * atomic. Two concurrent pollers planning against the same log
			 * length would commit transformed payloads with conflicting
			 * bases and diverge every replica. The lock is per-room, so
			 * rooms never contend with each other.
			 */
			$lock_started = microtime( true );
			$lock         = $this->acquire_room_lock( $room );
			$lock_wait_ms = round( ( microtime( true ) - $lock_started ) * 1000, 1 );
			if ( is_wp_error( $lock ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: ingest lock timeout for {$room} after {$lock_wait_ms}ms" );
				return $lock;
			}
			try {
				return $this->handle_updates_in_one_batch( $room, $client_id, $updates, $context, $lock_wait_ms );
			} finally {
				$this->release_room_lock( $room );
			}
		}

		/**
		 * Runs the commit so that the rows of one request are stored
		 * together or not at all, where the storage can do that. A commit
		 * is many writes: one per edit, plus markers, review items and a
		 * snapshot. A failure in the middle must not leave half of them
		 * stored, because the sender tries the whole request again.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room         Room identifier.
		 * @param int    $client_id    Client identifier.
		 * @param array  $updates      Typed updates.
		 * @param array  $context      Transport context.
		 * @param float  $lock_wait_ms Time spent acquiring the ingest lock.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 * @throws Throwable Whatever the commit raises, after the batch
		 *                   was thrown away.
		 */
		private function handle_updates_in_one_batch( string $room, int $client_id, array $updates, array $context, float $lock_wait_ms ) {
			if ( ! $this->storage_has_batches( $room ) || ! $this->storage->begin_batch() ) {
				return $this->handle_updates_locked( $room, $client_id, $updates, $context, $lock_wait_ms );
			}

			try {
				$result = $this->handle_updates_locked( $room, $client_id, $updates, $context, $lock_wait_ms );
			} catch ( Throwable $error ) {
				$this->storage->rollback_batch();
				unset( $this->room_state[ $room ] );
				throw $error;
			}

			if ( is_wp_error( $result ) ) {
				$this->storage->rollback_batch();
				unset( $this->room_state[ $room ] );
				return $result;
			}
			if ( ! $this->storage->commit_batch() ) {
				unset( $this->room_state[ $room ] );
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store sync update.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			return $result;
		}

		/**
		 * Whether a commit to this room runs as one batch of writes.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room Room identifier.
		 * @return bool Whether the storage offers batches and they are on.
		 */
		private function storage_has_batches( string $room ): bool {
			if (
				! method_exists( $this->storage, 'begin_batch' ) ||
				! method_exists( $this->storage, 'commit_batch' ) ||
				! method_exists( $this->storage, 'rollback_batch' )
			) {
				return false;
			}

			/**
			 * Filters whether the rows of one request are stored in one
			 * database transaction. Return false where the connection
			 * already runs inside a transaction of its own, because
			 * starting one ends the other. The plugin's own PHPUnit
			 * suite does that: WordPress runs each test in a transaction.
			 *
			 * @since 0.0.3
			 *
			 * @param bool   $enabled Default true.
			 * @param string $room    Room identifier.
			 */
			return (bool) apply_filters( 'wp_rtc_commit_in_transaction', true, $room );
		}

		/**
		 * The body of handle_updates(), run under the per-room ingest lock.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room         Room identifier.
		 * @param int    $client_id    Client identifier.
		 * @param array  $updates      Typed updates.
		 * @param array  $context      Transport context (debug opt-in).
		 * @param float  $lock_wait_ms Time spent acquiring the ingest lock.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 */
		private function handle_updates_locked( string $room, int $client_id, array $updates, array $context = array(), float $lock_wait_ms = 0 ) {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) ) {
				return $state;
			}

			$author_tab_id = self::author_tab_id( $client_id );
			$base_seq      = (int) ( $state['base_seq'] ?? 0 );
			$head_seq      = $base_seq + count( $state['log'] );

			// 1. Read the rows. A bad row is refused here, by itself.
			$decoded = self::decode_updates( $updates, $author_tab_id, $head_seq );
			if ( $decoded['refused'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$decoded['refused']} malformed row(s) refused in {$room}" );
			}
			$stored = $this->store_refusals( $room, $client_id, $decoded['refusals'], $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 2. Cancellations of edits that have no verdict yet.
			$cancel_verdicts = $this->apply_cancels( $room, $client_id, $decoded['cancels'], $state );
			if ( is_wp_error( $cancel_verdicts ) ) {
				return $cancel_verdicts;
			}

			// 3. Drop repeats, edits based below the stored history, edits
			// sent before the answer to the sender's earlier ones, and edits
			// whose set-aside mark cannot be taken. A script save is not made
			// on top of the script's own earlier edits, so its edits are
			// combined with every row after their position, also rows by the
			// same actor.
			$stale         = array();
			$bad_marks     = array();
			$one_at_a_time = WP_Intent_Log_Base_Seq_Preflight::WRITER_CLIENT_ID !== $client_id;
			$units         = self::drop_repeats( $decoded['intents'], $state, $base_seq, $one_at_a_time, $stale, $bad_marks );
			$stored        = $this->store_refusals( $room, $client_id, $bad_marks, $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 4. Markup the author may not publish is held for approval.
			list( $units, $requires_approval ) = self::split_by_markup_policy( $units );
			$doc_at                            = self::document_reader( $state );
			$stored                            = $this->hold_for_approval( $room, $client_id, $requires_approval, $head_seq, $doc_at, $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 5. Combine the edits with every row stored after their
			// position. The server keeps no memory of an author's set-aside
			// edits between requests: a tab that types on top of one marks
			// those edits itself (`heldByTab`).
			$plan = WP_Intent_Log_Planner::plan_batch( $units, $state['log'], $doc_at, $base_seq );

			// 6. Store the result. An edit that makes an accepted review
			// item is stamped with the item's writer.
			$told_by_row       = array();
			$state['credits']  = self::credits_for( $units, $state );
			$state['accepted'] = array();
			$stored            = $this->store_plan( $room, $client_id, $plan, $head_seq, $doc_at, $state, $told_by_row );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 7. Growth bound: append a compaction checkpoint (and trim
			// behind the previous one) once the retained window is large
			// enough.
			$accepted_count = 0;
			foreach ( $plan['rows'] as $row ) {
				if ( null !== $row['accepted'] ) {
					++$accepted_count;
				}
			}
			$checkpointed = $this->maybe_checkpoint(
				$room,
				$client_id,
				$head_seq - $state['snapshot_seq'] + $accepted_count,
				$head_seq + $accepted_count,
				$plan['headDoc'],
				$state
			);
			$this->note_commit( $room, $context, $lock_wait_ms, $state, $plan, $stale, $requires_approval, $head_seq + $accepted_count, $checkpointed );
			$this->head_seq_stash[ $room ] = $head_seq + $accepted_count;

			// 8. Review decisions, after the edits.
			$refused_decisions = $this->apply_decisions( $room, $client_id, $author_tab_id, $decoded['decisions'], $state );
			if ( is_wp_error( $refused_decisions ) ) {
				return $refused_decisions;
			}

			unset( $this->room_state[ $room ] ); // Rows changed.

			// 9. One answer per row, in the order the rows were sent, and
			// the ones among them that the sender's tab must be sent.
			$verdicts = self::build_answers( $decoded['answers'], $state, $stale, $cancel_verdicts, $refused_decisions );

			return array(
				'verdicts'            => $verdicts,
				'verdicts_for_sender' => self::answers_for_sender( $decoded['answers'], $verdicts, $told_by_row ),
			);
		}

		/**
		 * Stores the refusals of malformed edits.
		 *
		 * The refusal of a malformed edit is stored like any other
		 * verdict, so the same row sent again gets the same answer.
		 * Without the marker the answer could change: an edit refused
		 * because its base was past the end of the history would be
		 * applied once the history had grown.
		 *
		 * An edit refused as `stale-base` (further down) needs no
		 * marker. The start of the stored history only moves forward,
		 * and a row by the same sender stays in the history after the
		 * edit's position, so a repeat is refused again. A marker would
		 * also reach the author's tab before the answer does, and settle
		 * the edit there before the tab has recovered its text.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param array  $refusals  Edit id => refusal, from decode_updates().
		 * @param array  $state     Room state. Its verdicts are updated.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function store_refusals( string $room, int $client_id, array $refusals, array &$state ) {
			foreach ( $refusals as $intent_id => $verdict ) {
				if ( isset( $state['settled'][ $intent_id ] ) ) {
					continue;
				}
				$stored = $this->add_row(
					$room,
					$client_id,
					self::UPDATE_TYPE_DISCARDED,
					array(
						'intentId' => $intent_id,
						'reason'   => $verdict['reason'],
					)
				);
				if ( ! $stored ) {
					return new WP_Error(
						'rest_sync_storage_error',
						__( 'Failed to store sync update.', 'real-time-collaboration' ),
						array( 'status' => 500 )
					);
				}
				$state['settled'][ $intent_id ] = $verdict;
			}

			return true;
		}

		/**
		 * Applies the cancellations of one request.
		 *
		 * Intent cancellations (the pre-settle undo lane).
		 * All-or-nothing per cancel row: if ANY target already settled
		 * (other than as canceled), nothing cancels and the cancel acks
		 * `cancel-too-late` — the client resurrects the unit from the
		 * accepted rows. Confirmed targets settle as discarded/`canceled`
		 * marker rows: idempotent against redelivery, dead against a
		 * late-arriving copy of the intent, and same-batch copies drop
		 * in the settled filter below.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param array  $cancels   Cancel rows, from decode_updates().
		 * @param array  $state     Room state. Its verdicts are updated.
		 * @return array|WP_Error Cancel id => answer, or a storage error.
		 */
		private function apply_cancels( string $room, int $client_id, array $cancels, array &$state ) {
			$cancel_verdicts = array();
			foreach ( $cancels as $cancel ) {
				$targets  = array_values( array_filter( $cancel['intentIds'], 'is_string' ) );
				$too_late = false;
				foreach ( $targets as $target_id ) {
					$prior = $state['settled'][ $target_id ] ?? null;
					if ( null !== $prior && 'canceled' !== ( $prior['reason'] ?? null ) ) {
						$too_late = true;
						break;
					}
				}
				if ( $too_late ) {
					$cancel_verdicts[ $cancel['cancelId'] ] = array(
						'status' => 'discarded',
						'reason' => 'cancel-too-late',
					);
					continue;
				}
				foreach ( $targets as $target_id ) {
					if ( isset( $state['settled'][ $target_id ] ) ) {
						continue; // Redelivered cancel: already confirmed.
					}
					$stored = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DISCARDED,
						array(
							'intentId' => $target_id,
							'reason'   => 'canceled',
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['settled'][ $target_id ] = array(
						'status' => 'discarded',
						'reason' => 'canceled',
					);
				}
				$cancel_verdicts[ $cancel['cancelId'] ] = array( 'status' => 'applied' );
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', 'wp-rtc: canceled ' . count( $targets ) . " queued intent(s) in {$room}" );
			}

			return $cancel_verdicts;
		}

		/**
		 * Groups the edits of one request into units and drops the ones
		 * that need no combining.
		 *
		 * Group first, then drop already-settled intents within units, so
		 * a redelivered prefix cannot fuse two distinct units (mirrors the
		 * JS engine's serverIngestBatch). The in-batch set extends the
		 * idempotency to duplicates WITHIN one request: the settled map
		 * is only populated after planning.
		 *
		 * Three kinds of fresh edit are refused here, without planning:
		 *
		 * - An edit made BELOW the start of the stored history (baseSeq <
		 *   base_seq). The rows it would be combined with were trimmed
		 *   away. It is refused as `stale-base`, and the tab works its
		 *   edit out again from what its editor shows.
		 * - An edit whose set-aside mark cannot be taken (see
		 *   WP_Intent_Log_Planner::is_valid_held_by_tab()). It is refused as
		 *   `invalid-payload`, and the refusal is stored.
		 * - An unmarked edit that names a position with a row of its own
		 *   sender after it. A tab sends one group, waits for the answer,
		 *   and only then sends the next, so this edit was sent too early
		 *   and its positions would count the sender's row twice. It is
		 *   refused as `stale-base`.
		 *
		 * @since 0.0.3
		 *
		 * @param array $intents       Usable edits, from decode_updates().
		 * @param array $state         Room state.
		 * @param int   $base_seq      Where the stored history starts.
		 * @param bool  $one_at_a_time Whether the sender is held to one
		 *                             group at a time. False for a script
		 *                             save.
		 * @param array $stale         Filled with edit id => `stale-base` refusal.
		 * @param array $bad_marks     Filled with edit id => `invalid-payload`
		 *                             refusal, for the commit to store.
		 * @return array[] The units left to combine.
		 */
		private static function drop_repeats( array $intents, array $state, int $base_seq, bool $one_at_a_time, array &$stale, array &$bad_marks ): array {
			$seen_in_batch = array();
			$units         = array();
			foreach ( WP_Intent_Log_Planner::group_units( $intents ) as $unit ) {
				$fresh = array();
				foreach ( $unit as $intent ) {
					$intent_id = $intent['intentId'];
					if ( isset( $state['settled'][ $intent_id ] ) || isset( $seen_in_batch[ $intent_id ] ) ) {
						continue;
					}
					$seen_in_batch[ $intent_id ] = true;
					if ( $intent['baseSeq'] < $base_seq ) {
						$stale[ $intent_id ] = array(
							'status' => 'discarded',
							'reason' => 'stale-base',
						);
						continue;
					}
					if ( isset( $intent['heldByTab'] ) ) {
						if ( ! WP_Intent_Log_Planner::is_valid_held_by_tab( $intent, $state['log'], $base_seq ) ) {
							$bad_marks[ $intent_id ] = array(
								'status' => 'discarded',
								'reason' => 'invalid-payload',
							);
							continue;
						}
					} elseif ( $one_at_a_time && WP_Intent_Log_Planner::follows_own_row( $intent, $state['log'], $base_seq ) ) {
						$stale[ $intent_id ] = array(
							'status' => 'discarded',
							'reason' => 'stale-base',
						);
						continue;
					}
					$fresh[] = $intent;
				}
				if ( count( $fresh ) > 0 ) {
					$units[] = $fresh;
				}
			}

			return $units;
		}

		/**
		 * Splits the units into those to combine and those to hold for
		 * approval.
		 *
		 * Capability enforcement (the kses lane): when the authoring user
		 * lacks `unfiltered_html`, an intent whose payload carries
		 * protected markup never reaches the planner — its WHOLE unit (a
		 * batch of edits made together) parks as a `requires-approval`
		 * proposal instead. This closes the laundering hole where a
		 * filtered user's markup would otherwise materialize into every
		 * collaborator's editor and then persist under a privileged
		 * saver's capability. Restoring the proposal re-authors the
		 * content as ordinary intents under the RESTORER's capability, so
		 * approval semantics need no separate machinery.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $units Units of edits.
		 * @return array{array[], array[]} Units to combine, units to hold.
		 */
		private static function split_by_markup_policy( array $units ): array {
			$requires_approval = array();
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				$kept = array();
				foreach ( $units as $unit ) {
					$protected = false;
					foreach ( $unit as $intent ) {
						if ( self::intent_requires_unfiltered_html( $intent ) ) {
							$protected = true;
							break;
						}
					}
					if ( $protected ) {
						$requires_approval[] = $unit;
					} else {
						$kept[] = $unit;
					}
				}
				$units = $kept;
			}

			return array( $units, $requires_approval );
		}

		/**
		 * A function that gives the document at a position of a loaded
		 * room, replayed from the nearest document it already has.
		 *
		 * @since 0.0.3
		 *
		 * @param array $state Room state.
		 * @return callable Position => document.
		 */
		private static function document_reader( array $state ): callable {
			$base_seq  = (int) $state['base_seq'];
			$log       = $state['log'];
			$doc_cache = array(
				$base_seq              => $state['genesis'],
				$state['snapshot_seq'] => $state['snapshot_doc'],
			);
			return static function ( int $seq ) use ( $log, $base_seq, &$doc_cache ): array {
				if ( isset( $doc_cache[ $seq ] ) ) {
					return $doc_cache[ $seq ];
				}
				$nearest = $base_seq;
				foreach ( array_keys( $doc_cache ) as $key ) {
					if ( $key <= $seq && $key > $nearest ) {
						$nearest = $key;
					}
				}
				$doc               = WP_Intent_Log_Document::replay(
					$doc_cache[ $nearest ],
					array_slice( $log, $nearest - $base_seq, $seq - $nearest )
				);
				$doc_cache[ $seq ] = $doc;
				return $doc;
			};
		}

		/**
		 * Stores the units held for approval as review items, in the same
		 * row shape as the planner's set-aside edits, so replay, retention
		 * and review decisions treat them alike.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room              Room identifier.
		 * @param int      $client_id         Client identifier.
		 * @param array[]  $requires_approval Units to hold.
		 * @param int      $head_seq          The newest position before this commit.
		 * @param callable $doc_at            Position => document.
		 * @param array    $state             Room state. Updated.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function hold_for_approval( string $room, int $client_id, array $requires_approval, int $head_seq, callable $doc_at, array &$state ) {
			foreach ( $requires_approval as $unit ) {
				foreach ( $unit as $intent ) {
					$intent_id = $intent['intentId'];
					$stored    = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_HELD,
						array(
							'intent'      => $intent,
							'authorTabId' => $intent['authorTabId'],
							'reason'      => self::HOLD_REQUIRES_APPROVAL,
							'heldAtSeq'   => $head_seq,
							'heldAtTime'  => time(),
							'context'     => array(
								'excerpt' => self::proposal_excerpt( $doc_at( $head_seq ), $intent ),
							),
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['proposals_open'][ $intent_id ] = array(
						'reason'      => self::HOLD_REQUIRES_APPROVAL,
						'authorTabId' => $intent['authorTabId'],
					);
					$state['settled'][ $intent_id ]        = array(
						'status' => 'held',
						'reason' => self::HOLD_REQUIRES_APPROVAL,
					);
				}
			}

			return true;
		}

		/**
		 * Stores what the planner decided: accepted edits, set-aside edits
		 * and markers for the ones thrown away.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room      Room identifier.
		 * @param int      $client_id Client identifier.
		 * @param array    $plan      The planner's result.
		 * @param int      $head_seq  The newest position before this commit.
		 * @param callable $doc_at    Position => document.
		 * @param array    $state       Room state. Updated.
		 * @param array    $told_by_row Edit id => true for each edit whose
		 *                              stored row tells its verdict in full.
		 *                              Filled in.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function store_plan( string $room, int $client_id, array $plan, int $head_seq, callable $doc_at, array &$state, array &$told_by_row ) {
			$seq = $head_seq;
			foreach ( $plan['rows'] as $row ) {
				$intent_id = $row['intent']['intentId'];
				if ( null !== $row['accepted'] ) {
					$accepted = $row['accepted'];

					// The room's position after this edit, stored with it.
					// Nobody has to count rows to know where an edit sits.
					$accepted['seq'] = ++$seq;

					/*
					 * The row stores the transformed form (its coordinates
					 * hold at its log position). When the transform moved
					 * it, the row also keeps the payload as the author sent
					 * it: a set-aside edit by the same author is expressed
					 * against the author's own view, which held this one at
					 * its authored place, and the review lane rebuilds that
					 * view from the log (see intent-log-conflicts.ts).
					 */
					if ( $accepted['payload'] !== $row['intent']['payload'] || isset( $accepted['payloadParts'] ) ) {
						$accepted['payloadAsSent'] = $row['intent']['payload'];
					}

					// The writer of the review item this edit makes again.
					// Only the server writes this field.
					if ( isset( $state['credits'][ $intent_id ] ) ) {
						$accepted['creditTo'] = $state['credits'][ $intent_id ];
					}
					$stored = $this->add_row( $room, $client_id, self::UPDATE_TYPE_INTENT, $accepted );

					// The rows of this commit, for the record of who wrote
					// what at the next checkpoint.
					$state['accepted'][] = $accepted;
				} elseif ( null !== $row['proposal'] ) {
					/*
					 * Review context, captured while the document is at hand:
					 * offsets go stale the moment the log moves on, so the
					 * row carries a content excerpt of the target field for
					 * content-centric rendering (see PROPOSAL-REVIEW.md).
					 */
					$proposal               = $row['proposal'];
					$proposal['heldAtSeq']  = $head_seq;
					$proposal['heldAtTime'] = time();
					$proposal['context']    = array(
						'excerpt' => self::proposal_excerpt( $doc_at( $head_seq ), $row['intent'] ),
					);
					$stored                 = $this->add_row( $room, $client_id, self::UPDATE_TYPE_HELD, $proposal );
					// Same-request decisions can target it.
					$state['proposals_open'][ $intent_id ] = array(
						'reason'      => $proposal['reason'],
						'authorTabId' => $proposal['authorTabId'],
					);
				} else {
					$stored = true;
				}
				// Apply-time discards live in the log AND get a marker; pure
				// rebase discards get only the marker.
				if ( 'discarded' === $row['verdict']['status'] ) {
					$stored = $stored && $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DISCARDED,
						array(
							'intentId' => $intent_id,
							'reason'   => $row['verdict']['reason'],
						)
					);
				}
				if ( ! $stored ) {
					return new WP_Error(
						'rest_sync_storage_error',
						__( 'Failed to store sync update.', 'real-time-collaboration' ),
						array( 'status' => 500 )
					);
				}
				$state['settled'][ $intent_id ] = $row['verdict'];

				// What a tab reads from the row alone: an edit row is an
				// applied edit, a `held` row one set aside, and a
				// `discarded` row with no edit row one thrown away. An edit
				// that was stored and thrown away at once has an edit
				// row and a `discarded` row, and its verdict is still sent.
				if ( null !== $row['accepted'] ) {
					$row_tells = 'applied';
				} elseif ( null !== $row['proposal'] ) {
					$row_tells = 'held';
				} else {
					$row_tells = 'discarded';
				}
				if ( $row_tells === $row['verdict']['status'] ) {
					$told_by_row[ $intent_id ] = true;
				}
			}

			return true;
		}

		/**
		 * Reports what a commit did to Query Monitor, and keeps the
		 * numbers for the debug section of the answer when the tab asked
		 * for it (the read half of the same request attaches them).
		 *
		 * @since 0.0.3
		 *
		 * @param string  $room              Room identifier.
		 * @param array   $context           Transport context (debug opt-in).
		 * @param float   $lock_wait_ms      Time spent acquiring the lock.
		 * @param array   $state             Room state.
		 * @param array   $plan              The planner's result.
		 * @param array   $stale             Edits refused as `stale-base`.
		 * @param array[] $requires_approval Units held for approval.
		 * @param int     $new_head_seq      The newest position after this commit.
		 * @param bool    $checkpointed      Whether a checkpoint was written.
		 */
		private function note_commit( string $room, array $context, float $lock_wait_ms, array $state, array $plan, array $stale, array $requires_approval, int $new_head_seq, bool $checkpointed ): void {
			$plan_counts = array(
				'applied'   => 0,
				'held'      => 0,
				'discarded' => 0,
			);
			foreach ( $plan['rows'] as $row ) {
				$status = $row['verdict']['status'];
				if ( isset( $plan_counts[ $status ] ) ) {
					++$plan_counts[ $status ];
				}
			}
			$plan_counts['stale']    = count( $stale );
			$plan_counts['approval'] = array_sum( array_map( 'count', $requires_approval ) );
			if ( $plan_counts['held'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['held']} intent(s) held for review in {$room}" );
			}
			if ( $plan_counts['approval'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['approval']} intent(s) held for approval in {$room} (author lacks unfiltered_html)" );
			}
			if ( $plan_counts['stale'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['stale']} stale-base intent(s) discarded in {$room} (client below retention horizon)" );
			}
			if ( ! empty( $context['debug'] ) ) {
				$this->debug_stash[ $room ] = array(
					'lock_wait_ms' => $lock_wait_ms,
					'window_rows'  => count( $state['log'] ),
					'head_seq'     => $new_head_seq,
					'plan'         => $plan_counts,
					'checkpoint'   => $checkpointed,
				);
			}
		}

		/**
		 * Applies the review decisions of one request.
		 *
		 * Decisions, after intents: close open proposals. Idempotent by
		 * heldEditId — a redelivered, concurrent, or trimmed-and-resolved
		 * (unknown) id acks as resolved without a new row; only a
		 * currently-open proposal appends one, and only when the sender
		 * may decide it (see may_decide()). A refused decision leaves
		 * the proposal open.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room        Room identifier.
		 * @param int    $client_id   Client identifier.
		 * @param string $author_tab_id    The sender.
		 * @param array  $decisions Decision rows, from decode_updates().
		 * @param array  $state       Room state. Updated.
		 * @return array|WP_Error The places (in `$decisions`) of the
		 *                        refused decisions as keys, or a storage error.
		 */
		private function apply_decisions( string $room, int $client_id, string $author_tab_id, array $decisions, array &$state ) {
			$refused_decisions = array();
			foreach ( $decisions as $index => $decision ) {
				$held_edit_id = $decision['heldEditId'];
				if ( isset( $state['proposals_open'][ $held_edit_id ] ) && ! isset( $state['decided'][ $held_edit_id ] ) ) {
					if ( ! self::may_decide( $state['proposals_open'][ $held_edit_id ], $decision['decision'] ) ) {
						$refused_decisions[ $index ] = true;
						// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
						do_action( 'qm/debug', "wp-rtc: refused a review decision in {$room} (the sender may not decide this item)" );
						continue;
					}
					$stored = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DECIDED,
						array(
							'heldEditId'    => $held_edit_id,
							'decision'      => $decision['decision'],
							'decidedBy'     => $author_tab_id,
							'decidedAtTime' => time(),
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['decided'][ $held_edit_id ] = true;
				}
			}

			return $refused_decisions;
		}

		/**
		 * Builds the answer: one verdict per row, in the order sent.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $answers             One entry per row, from decode_updates().
		 * @param array   $state               Room state after the commit.
		 * @param array   $stale               Edits refused as `stale-base`.
		 * @param array   $cancel_verdicts Cancel id => answer.
		 * @param array   $refused_decisions   Places of the refused decisions.
		 * @return array[] The verdicts.
		 */
		private static function build_answers( array $answers, array $state, array $stale, array $cancel_verdicts, array $refused_decisions ): array {
			$verdicts = array();
			foreach ( $answers as $answer ) {
				$id = $answer['id'];
				switch ( $answer['kind'] ) {
					case 'intent':
						$verdicts[] = array_merge(
							array( 'intentId' => $id ),
							$state['settled'][ $id ]
								?? $stale[ $id ]
								?? $answer['verdict']
								?? array( 'status' => 'unknown' )
						);
						break;
					case 'decision':
						if ( isset( $refused_decisions[ $answer['index'] ] ) ) {
							$verdicts[] = array(
								'intentId' => $id,
								'status'   => 'refused',
								'reason'   => 'not-allowed',
							);
							break;
						}
						$verdicts[] = array(
							'intentId' => $id,
							'status'   => 'decided',
						);
						break;
					case 'cancel':
						$verdicts[] = array_merge( array( 'intentId' => $id ), $cancel_verdicts[ $id ] );
						break;
					default:
						$verdicts[] = $answer['verdict'];
				}
			}

			return $verdicts;
		}

		/**
		 * The answers the sender's tab must be sent: every answer except
		 * the ones a row stored by this request tells in full.
		 *
		 * A tab receives the rows after its position with the answer, its
		 * own among them, and takes its own row as the verdict. Such a
		 * verdict is not sent a second time. An answer stays in the list
		 * when no row of this request carries it: an edit refused without
		 * a row (`stale-base`), an edit that was sent again and whose row
		 * was stored by an earlier request, a cancellation, a review
		 * decision, and an edit that was stored and thrown away at once.
		 *
		 * @since 0.2.0
		 *
		 * @param array[] $answers      One entry per row, from decode_updates().
		 * @param array[] $verdicts One verdict per row, from build_answers().
		 * @param array   $told_by_row  Edit id => true, from store_plan().
		 * @return array[] The verdicts to send.
		 */
		private static function answers_for_sender( array $answers, array $verdicts, array $told_by_row ): array {
			$verdicts_for_sender = array();
			foreach ( $answers as $index => $answer ) {
				if ( 'intent' === $answer['kind'] && isset( $told_by_row[ $answer['id'] ] ) ) {
					continue;
				}
				$verdicts_for_sender[] = $verdicts[ $index ];
			}

			return $verdicts_for_sender;
		}

		/**
		 * Reads the rows of one request and sorts them into edits, review
		 * decisions and cancellations.
		 *
		 * A row that cannot be used is refused by itself and never fails
		 * the request: one bad row (a client bug, or a hostile crafted
		 * row) must not keep the good edits beside it from being stored,
		 * which would leave their author sending them again forever.
		 *
		 * Every row gets one entry in `answers`, in the order sent, so
		 * the sender gets one answer per row. An entry is one of:
		 *
		 * - `intent`: an edit. Its verdict is known after the commit. A
		 *   malformed edit with a readable id carries its refusal as
		 *   `verdict`, used unless the id already has a stored verdict.
		 *   The first row with an id decides for that id: `refusals`
		 *   lists the ids whose first row was malformed, for the commit
		 *   to store, and a later good row with such an id is not used.
		 * - `decision` or `cancel`: a usable review decision or
		 *   cancellation, answered by the commit. A `decision` carries
		 *   its place in `decisions` as `index`.
		 * - `refused`: a complete refusal. A row with no readable id is
		 *   named by `row`, its place in the request counted from 0.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $updates  Typed updates as sent.
		 * @param string $author_tab_id The sender, stamped on every edit.
		 * @param int    $head_seq The newest position in the room.
		 * @return array{intents: array[], decisions: array[], cancels: array[], answers: array[], refusals: array<string, array>, refused: int}
		 */
		private static function decode_updates( array $updates, string $author_tab_id, int $head_seq ): array {
			$intents   = array();
			$decisions = array();
			$cancels   = array();
			$answers   = array();
			$refusals  = array();
			$seen      = array();
			$refused   = 0;
			// The position the last edit of this request was made at.
			$last_base_seq = null;

			$refuse = static function ( int $row, ?string $id, string $reason ) use ( &$answers, &$refused ): void {
				$verdict = array(
					'status' => 'discarded',
					'reason' => $reason,
				);
				if ( null === $id ) {
					$verdict = array_merge( array( 'row' => $row ), $verdict );
				} else {
					$verdict = array_merge( array( 'intentId' => $id ), $verdict );
				}
				$answers[] = array(
					'kind'    => 'refused',
					'id'      => $id,
					'verdict' => $verdict,
				);
				++$refused;
			};

			foreach ( array_values( $updates ) as $row => $update ) {
				$type    = is_array( $update ) ? ( $update['type'] ?? null ) : null;
				$data    = is_array( $update ) ? ( $update['data'] ?? null ) : null;
				$decoded = is_string( $data ) ? json_decode( $data, true ) : null;
				$decoded = is_array( $decoded ) ? $decoded : array();

				if ( self::UPDATE_TYPE_DECIDED === $type ) {
					$held_edit_id = self::readable_id( $decoded, 'heldEditId' );
					if ( null === $held_edit_id || ! in_array( $decoded['decision'] ?? null, array( 'accepted', 'dismissed' ), true ) ) {
						$refuse( $row, $held_edit_id, 'invalid-payload' );
						continue;
					}
					$decisions[] = $decoded;
					$answers[]   = array(
						'kind'  => 'decision',
						'id'    => $held_edit_id,
						'index' => count( $decisions ) - 1,
					);
					continue;
				}

				if ( self::UPDATE_TYPE_CANCEL === $type ) {
					$cancel_id = self::readable_id( $decoded, 'cancelId' );
					if ( null === $cancel_id || ! is_array( $decoded['intentIds'] ?? null ) || array() === $decoded['intentIds'] ) {
						$refuse( $row, $cancel_id, 'invalid-payload' );
						continue;
					}
					$cancels[] = $decoded;
					$answers[] = array(
						'kind' => 'cancel',
						'id'   => $cancel_id,
					);
					continue;
				}

				if ( self::UPDATE_TYPE_INTENT !== $type ) {
					// A tab may send edits, cancellations and review
					// decisions. The other row types are the server's.
					$refuse( $row, null, 'invalid-type' );
					continue;
				}

				$intent = $decoded;

				// A tab states the position an edit was made at once, on
				// the first edit of a request, and again only where it
				// changes. An edit without one has the one before it.
				if ( is_int( $intent['baseSeq'] ?? null ) ) {
					$last_base_seq = $intent['baseSeq'];
				} elseif ( ! array_key_exists( 'baseSeq', $intent ) && null !== $last_base_seq ) {
					$intent['baseSeq'] = $last_base_seq;
				}

				$intent_id = self::readable_id( $intent, 'intentId' );
				if ( null === $intent_id ) {
					$refuse( $row, null, 'invalid-payload' );
					continue;
				}

				// The fields the server writes itself are never taken from
				// a tab. A set-aside mark is, when it has the right shape.
				// Whether the row it names can be used is checked against
				// the history, in drop_repeats().
				$envelope_ok = ( ! array_key_exists( 'payloadParts', $intent ) || self::is_usable_payload_parts( $intent ) ) &&
					! array_key_exists( 'payloadAsSent', $intent ) &&
					! array_key_exists( 'absorbedLength', $intent ) &&
					! array_key_exists( 'creditTo', $intent ) &&
					( ! array_key_exists( 'accepts', $intent ) || self::is_usable_accepts( $intent['accepts'] ) ) &&
					( ! array_key_exists( 'heldByTab', $intent ) || WP_Intent_Log_Planner::is_held_by_tab_mark( $intent['heldByTab'] ) ) &&
					is_int( $intent['baseSeq'] ?? null ) && $intent['baseSeq'] >= 0 &&
					$intent['baseSeq'] <= $head_seq &&
					is_string( $intent['type'] ?? null ) &&
					is_array( $intent['payload'] ?? null ) &&
					( null === ( $intent['txnId'] ?? null ) || is_string( $intent['txnId'] ) );
				// Payloads reach typed planner/document code: validate the
				// full vocabulary schema up front so a malformed intent
				// discards cleanly instead of fataling mid-plan.
				$usable = $envelope_ok;
				// The planner checks the id and the type of an inserted
				// block and of each child. The rest of the body is checked
				// here, and first: the planner's check walks the children
				// and expects them to be a list.
				if ( $usable && 'insert_block' === $intent['type'] ) {
					$usable = self::is_usable_block_body( $intent['payload']['block'] ?? null );
				}
				$usable = $usable && WP_Intent_Log_Planner::is_valid_payload( $intent['type'], $intent['payload'] );
				if ( ! $usable ) {
					$verdict = array(
						'status' => 'discarded',
						'reason' => 'invalid-payload',
					);
					if ( ! isset( $seen[ $intent_id ] ) ) {
						$refusals[ $intent_id ] = $verdict;
					}
					$seen[ $intent_id ] = true;
					$answers[]          = array(
						'kind'    => 'intent',
						'id'      => $intent_id,
						'verdict' => $verdict,
					);
					++$refused;
					continue;
				}

				$seen[ $intent_id ] = true;
				$answers[]          = array(
					'kind'    => 'intent',
					'id'      => $intent_id,
					'verdict' => $refusals[ $intent_id ] ?? null,
				);
				if ( isset( $refusals[ $intent_id ] ) ) {
					// An earlier row of this request already refused the id.
					continue;
				}

				// Attribution is a server-side fact: stamp, never trust.
				// So is the position, which the commit stamps on storing.
				unset( $intent['seq'] );
				$intent['authorTabId'] = $author_tab_id;
				$intent['txnId']       = $intent['txnId'] ?? null;
				$intents[]             = $intent;
			}

			return array(
				'intents'   => $intents,
				'decisions' => $decisions,
				'cancels'   => $cancels,
				'answers'   => $answers,
				'refusals'  => $refusals,
				'refused'   => $refused,
			);
		}

		/**
		 * Whether the list of review items an edit says it makes again has
		 * a usable shape: one to MAX_ACCEPTS ids, each a text that is not
		 * empty. Whether the items are open is checked against the room,
		 * in credits_for().
		 *
		 *     // The edit makes the set-aside edit "a1b2" again, unchanged.
		 *     $intent['accepts'] = array( 'a1b2' );
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $accepts The `accepts` field of a decoded edit.
		 * @return bool Whether the list is usable.
		 */
		private static function is_usable_accepts( $accepts ): bool {
			if ( ! is_array( $accepts ) || array() === $accepts || count( $accepts ) > self::MAX_ACCEPTS ) {
				return false;
			}
			if ( array_keys( $accepts ) !== range( 0, count( $accepts ) - 1 ) ) {
				return false;
			}
			foreach ( $accepts as $id ) {
				if ( ! is_string( $id ) || '' === $id ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * The writer to credit for each edit that makes an accepted review
		 * item again.
		 *
		 * A reviewer who accepts a set-aside edit with no changes sends it
		 * again as edits of their own, and names the set-aside edits in
		 * `accepts`. The words are still the first writer's. An edit is
		 * credited only when every item it names is open in this room and
		 * all of them were written by one user. Anything else stays the
		 * sender's: crediting a writer with words they did not write is
		 * the worse mistake.
		 *
		 * @since n.e.x.t
		 *
		 * @param array[] $units Units of decoded edits.
		 * @param array   $state Room state, with its open review items.
		 * @return array<string, int> Edit id => the user to credit.
		 */
		private static function credits_for( array $units, array $state ): array {
			$credits = array();
			foreach ( $units as $unit ) {
				foreach ( $unit as $intent ) {
					if ( ! isset( $intent['accepts'] ) ) {
						continue;
					}
					$writer = null;
					foreach ( $intent['accepts'] as $held_edit_id ) {
						$open = $state['proposals_open'][ $held_edit_id ] ?? null;
						$user = 0;
						if ( null !== $open && ! isset( $state['decided'][ $held_edit_id ] ) ) {
							$user = WP_Intent_Log_Authorship::user_of( $open['authorTabId'] ?? null );
						}
						if ( $user <= 0 || ( null !== $writer && $writer !== $user ) ) {
							$writer = null;
							break;
						}
						$writer = $user;
					}
					if ( null !== $writer && WP_Intent_Log_Authorship::user_of( $intent['authorTabId'] ) !== $writer ) {
						$credits[ $intent['intentId'] ] = $writer;
					}
				}
			}

			return $credits;
		}

		/**
		 * Whether the parts a tab sent with an edit can be used.
		 *
		 * A tab adjusts the edits it has not sent around the rows it
		 * receives. When someone else splits the block, an edit of its
		 * text gets one part per block (`payloadParts`), and the tab sends
		 * it that way. Only a text edit can have parts. Each part must be
		 * a valid payload of a text edit.
		 *
		 * @since 0.0.3
		 *
		 * @param array $intent The decoded edit.
		 * @return bool Whether the parts are usable.
		 */
		private static function is_usable_payload_parts( array $intent ): bool {
			$type    = $intent['type'] ?? null;
			$parts   = $intent['payloadParts'];
			$payload = $intent['payload'] ?? null;
			if (
				'edit_text' !== $type ||
				! is_array( $payload ) ||
				! is_array( $parts ) ||
				array_values( $parts ) !== $parts ||
				count( $parts ) < 2 ||
				count( $parts ) > self::MAX_PAYLOAD_PARTS
			) {
				return false;
			}
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) || ! WP_Intent_Log_Planner::is_valid_payload( $type, $part ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Whether the current user may decide an open review item.
		 *
		 * An ordinary merge item is open to everyone who can edit the
		 * post, which the transport has already checked. An edit held
		 * because its author may not publish its markup is different:
		 * approving it publishes that markup, so only a user with
		 * `unfiltered_html` may approve it. Dismissing it throws the held
		 * edit away, which its author may also do.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $proposal   The open item: `reason` and `authorTabId`.
		 * @param string $decision `restored` (approve) or `dismissed`.
		 * @return bool Whether the decision is allowed.
		 */
		private static function may_decide( array $proposal, string $decision ): bool {
			if ( self::HOLD_REQUIRES_APPROVAL !== $proposal['reason'] ) {
				return true;
			}
			if ( current_user_can( 'unfiltered_html' ) ) {
				return true;
			}

			// The actor id is `u{user id}c{client id}`, stamped by the server.
			$is_author = 0 === strpos( (string) $proposal['authorTabId'], 'u' . get_current_user_id() . 'c' );

			return 'dismissed' === $decision && $is_author;
		}

		/**
		 * Whether the body of an inserted block has the types the document
		 * code expects: text that is a string, formats that are a list of
		 * ranges, attributes that are a map, and children built the same
		 * way. A body of another shape would be stored as sent and then
		 * raise a PHP error whenever the room is read.
		 *
		 * The planner checks the id and the block type, of the block and
		 * of each child (see `is_valid_payload()`). This check runs before
		 * it, so it makes no assumption about either.
		 *
		 * @since 0.0.3
		 *
		 * @param mixed $block The block as sent.
		 * @return bool Whether the body can be stored.
		 */
		private static function is_usable_block_body( $block ): bool {
			if ( ! is_array( $block ) ) {
				return false;
			}
			foreach ( array( 'attrs', 'attrVersions', 'fields', 'children' ) as $key ) {
				if ( array_key_exists( $key, $block ) && ! is_array( $block[ $key ] ) ) {
					return false;
				}
			}
			foreach ( $block['attrVersions'] ?? array() as $version ) {
				if ( ! is_int( $version ) || $version < 0 ) {
					return false;
				}
			}
			if ( null !== ( $block['syncParent'] ?? null ) && ! is_string( $block['syncParent'] ) ) {
				return false;
			}

			// Text and formats may sit on the block itself, as a short form
			// of the `content` field.
			if ( ! self::is_usable_field( $block ) ) {
				return false;
			}
			foreach ( $block['fields'] ?? array() as $name => $field ) {
				if ( ! is_string( $name ) || '' === $name || ! is_array( $field ) || ! self::is_usable_field( $field ) ) {
					return false;
				}
			}
			foreach ( $block['children'] ?? array() as $child ) {
				if ( ! self::is_usable_block_body( $child ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether `text` and `formats`, where present, are a string and a
		 * list of `{ start, end, format }` ranges.
		 *
		 * @since 0.0.3
		 *
		 * @param array $field A field of an inserted block, or the block
		 *                     itself for the short form.
		 * @return bool Whether both have the expected types.
		 */
		private static function is_usable_field( array $field ): bool {
			if ( array_key_exists( 'text', $field ) && ! is_string( $field['text'] ) ) {
				return false;
			}
			if ( ! array_key_exists( 'formats', $field ) ) {
				return true;
			}
			if ( ! is_array( $field['formats'] ) ) {
				return false;
			}
			foreach ( $field['formats'] as $range ) {
				if (
					! is_array( $range ) ||
					! is_int( $range['start'] ?? null ) || $range['start'] < 0 ||
					! is_int( $range['end'] ?? null ) || $range['end'] < $range['start'] ||
					! is_string( $range['format'] ?? null ) || '' === $range['format']
				) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether a list of stored rows holds an edit with no `seq`: the
		 * mark of a room written before edits carried their position. A
		 * text search, so a tab's first read of a long room stays cheap.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $rows Stored rows (`type`, `data`).
		 * @return bool Whether such an edit is among them.
		 */
		private static function has_unnumbered_edit( array $rows ): bool {
			foreach ( $rows as $row ) {
				if ( self::UPDATE_TYPE_INTENT === ( $row['type'] ?? null ) && false === strpos( (string) ( $row['data'] ?? '' ), '"seq":' ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a room that holds rows was written with a lower protocol
		 * version than this one, or with none on record.
		 *
		 * The number is kept in room meta (PROTOCOL_META_KEY), stamped when
		 * the room's first document is stored. A storage that keeps no room
		 * meta cannot tell, and its rooms are read as they are.
		 *
		 * @since 0.0.3
		 *
		 * @param string  $room Room identifier.
		 * @param array[] $rows The room's stored rows, or the first of them.
		 * @return bool Whether the room must start over.
		 */
		private function is_older_protocol_room( string $room, array $rows ): bool {
			if ( array() === $rows || ! method_exists( $this->storage, 'get_room_meta' ) ) {
				return false;
			}
			$written_with = $this->storage->get_room_meta( $room, self::PROTOCOL_META_KEY );

			return ! is_int( $written_with ) || $written_with < self::PROTOCOL_VERSION;
		}

		/**
		 * The id a row carries under a key, when it is a non-empty string.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $decoded The row's decoded data.
		 * @param string $key     The key that holds the id.
		 * @return string|null The id, or null when there is none to read.
		 */
		private static function readable_id( array $decoded, string $key ): ?string {
			$id = $decoded[ $key ] ?? null;

			return is_string( $id ) && '' !== $id ? $id : null;
		}

		/**
		 * Whether an HTML fragment carries markup the kses post filter would
		 * alter — content a user without `unfiltered_html` could not have
		 * authored through a normal filtered save.
		 *
		 * @since 7.2.0
		 *
		 * @param string $html Fragment.
		 * @return bool True when protected.
		 */
		private static function fragment_requires_unfiltered_html( string $html ): bool {
			return wp_kses_post( $html ) !== $html;
		}

		/**
		 * Whether a rich-text span format id would emit protected markup.
		 *
		 * Object formats (`obj|{"html":…}`) re-emit their HTML verbatim, so
		 * the embedded fragment is checked directly. Element formats are run
		 * through the codec's own serializer so the exact emitted bytes are
		 * what kses judges. Malformed ids are protected: never trust what
		 * cannot be fully understood.
		 *
		 * @since 7.2.0
		 *
		 * @param string $format Span format id.
		 * @return bool True when protected.
		 */
		private static function format_requires_unfiltered_html( string $format ): bool {
			$pipe = strpos( $format, '|' );
			$tag  = false === $pipe ? $format : substr( $format, 0, $pipe );
			if ( 'obj' === $tag ) {
				$args = json_decode( substr( $format, $pipe + 1 ), true );
				if ( ! is_array( $args ) || ! is_string( $args['html'] ?? null ) ) {
					return true;
				}
				return self::fragment_requires_unfiltered_html( $args['html'] );
			}
			$decoded = WP_Intent_Log_Rich_Text::decode_format( $format );
			if (
				null === $decoded ||
				! is_array( $decoded['attrs'] ) ||
				! preg_match( '/^[a-z][a-z0-9-]*$/', $decoded['tag'] )
			) {
				return true;
			}
			foreach ( $decoded['attrs'] as $name => $value ) {
				if ( ! is_string( $name ) || ! is_string( $value ) ) {
					return true;
				}
			}
			$html = WP_Intent_Log_Rich_Text::field_to_html(
				array(
					'text'    => 'x',
					'formats' => array(
						array(
							'start'  => 0,
							'end'    => 1,
							'format' => $format,
						),
					),
				)
			);
			return self::fragment_requires_unfiltered_html( $html );
		}

		/**
		 * Whether a `_wrapper` internal attr would emit protected markup.
		 * materialize() rebuilds the wrapper's open/close fragments VERBATIM
		 * around the field content, so they are judged as a fragment.
		 *
		 * @since 7.2.0
		 *
		 * @param mixed $wrapper The _wrapper attr value.
		 * @return bool True when protected.
		 */
		private static function wrapper_requires_unfiltered_html( $wrapper ): bool {
			if ( ! is_array( $wrapper ) ) {
				return true;
			}
			$open  = $wrapper['open'] ?? '';
			$close = $wrapper['close'] ?? '';
			if ( ! is_string( $open ) || ! is_string( $close ) ) {
				return true;
			}
			return self::fragment_requires_unfiltered_html( $open . 'x' . $close );
		}

		/**
		 * Whether an attribute value carries protected markup in any string
		 * leaf (recursively).
		 *
		 * Attribute strings are NOT merely comment-JSON: blocks whose save()
		 * emits an attribute as raw markup (core/html `content` being the
		 * canonical case — it has no html/rich-text source, so it rides the
		 * attr lane, not the codec field lane) round-trip attr strings
		 * straight into post_content on the next privileged save.
		 *
		 * @since 7.2.0
		 *
		 * @param mixed $value Attribute value.
		 * @return bool True when protected.
		 */
		private static function attr_value_requires_unfiltered_html( $value ): bool {
			if ( is_string( $value ) ) {
				return self::fragment_requires_unfiltered_html( $value );
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $item ) {
					if ( self::attr_value_requires_unfiltered_html( $item ) ) {
						return true;
					}
				}
			}
			// Numbers, booleans, and null carry no markup.
			return false;
		}

		/**
		 * Whether a block spec carries markup its author may not publish
		 * without `unfiltered_html`.
		 *
		 * Judges the `_wrapper` internal attr, every other attr's string
		 * leaves, the block-level and per-field format spans, and recurses
		 * into child block specs.
		 *
		 * @since 7.2.0
		 *
		 * @param array $block Block spec (make_block() shape).
		 * @return bool True when the spec requires `unfiltered_html`.
		 */
		private static function block_spec_requires_unfiltered_html( array $block ): bool {
			/*
			 * Attributes: the _wrapper internal attr re-emits as raw markup
			 * on materialize; every OTHER attr's string leaves are judged
			 * too, because blocks like core/html render an attr as raw
			 * markup client-side (see attr_value_requires_unfiltered_html).
			 */
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			foreach ( $attrs as $key => $value ) {
				$protected = '_wrapper' === $key
					? self::wrapper_requires_unfiltered_html( $value )
					: self::attr_value_requires_unfiltered_html( $value );
				if ( $protected ) {
					return true;
				}
			}
			// make_block() also accepts block-level text/formats shorthand
			// (they become the content field); judge both shapes.
			$span_lists = array( $block['formats'] ?? array() );
			foreach ( $block['fields'] ?? array() as $field ) {
				$span_lists[] = is_array( $field ) ? ( $field['formats'] ?? array() ) : array();
			}
			foreach ( $span_lists as $spans ) {
				foreach ( $spans as $span ) {
					$format = is_array( $span ) ? ( $span['format'] ?? null ) : null;
					if ( ! is_string( $format ) || self::format_requires_unfiltered_html( $format ) ) {
						return true;
					}
				}
			}
			foreach ( $block['children'] ?? array() as $child ) {
				if ( self::block_spec_requires_unfiltered_html( $child ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether applying this intent would introduce markup its author may
		 * not publish without `unfiltered_html`.
		 *
		 * Markup-bearing payload surfaces: edit_text (the format ids of its
		 * steps, see text_edit_requires_unfiltered_html()), insert_block
		 * (the block spec's field
		 * formats, plus every attr's string leaves), set_attr (string
		 * leaves; blocks like core/html render an attr as raw markup), and
		 * set_property (string values — title and excerpt are kses-filtered
		 * at save for authors without the capability, so markup kses would
		 * rewrite must not relay to peers unreviewed). Plain text payloads
		 * (field text) are entity-encoded by the serializer and are always
		 * safe.
		 *
		 * @since 7.2.0
		 *
		 * @param array $intent Validated intent envelope.
		 * @return bool True when the intent requires the capability.
		 */
		public static function intent_requires_unfiltered_html( array $intent ): bool {
			$payload = $intent['payload'];
			switch ( $intent['type'] ) {
				case 'edit_text':
					// An edit that a split divided is applied part by part.
					foreach ( WP_Intent_Log_Document::payload_part_intents( $intent ) as $part ) {
						if ( self::text_edit_requires_unfiltered_html( $part['payload']['ops'] ) ) {
							return true;
						}
					}
					return false;
				case 'insert_block':
					return self::block_spec_requires_unfiltered_html( $payload['block'] );
				case 'set_attr':
					// _wrapper re-emits as raw markup on materialize; other
					// attrs can be rendered raw by the block's own save()
					// (core/html) — judge their string leaves.
					return '_wrapper' === $payload['key']
						? self::wrapper_requires_unfiltered_html( $payload['value'] )
						: self::attr_value_requires_unfiltered_html( $payload['value'] );
				case 'set_property':
					// String values judged like attr string leaves; numbers,
					// booleans, and null carry no markup.
					return self::attr_value_requires_unfiltered_html( $payload['value'] );
				default:
					return false;
			}
		}

		/**
		 * Whether the steps of a text edit carry markup their author may
		 * not publish without `unfiltered_html`.
		 *
		 * A format on any step is judged, a keep and an insert alike, and
		 * in BOTH directions. Turning a protected format on is the obvious
		 * case. Turning one off is held too: an author's change to
		 * protected markup arrives as an off and an on (a custom HTML block
		 * edit, for example), and letting the off half apply would strip
		 * the approved markup out of the document while the on half waits.
		 * Holding both keeps the block at its approved content until
		 * review. Typing inside protected markup is therefore held too,
		 * because the typed text carries the protected format.
		 *
		 *     // Held when `$link` is a protected format.
		 *     array( array( 'retain' => 3 ), array( 'insert' => 'x', 'attributes' => array( $link => true ) ) )
		 *     array( array( 'retain' => 3, 'attributes' => array( $link => null ) ) )
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops The steps of the edit.
		 * @return bool True when the steps require the capability.
		 */
		private static function text_edit_requires_unfiltered_html( array $ops ): bool {
			foreach ( $ops as $op ) {
				if ( ! array_key_exists( 'attributes', $op ) || ! is_array( $op['attributes'] ) ) {
					continue;
				}
				// A value can be null (format off), so read the names.
				foreach ( array_keys( $op['attributes'] ) as $name ) {
					if ( self::format_requires_unfiltered_html( (string) $name ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * A short plain-text excerpt of an held intent's target field,
		 * for content-centric review rendering.
		 *
		 * @since 7.2.0
		 *
		 * @param array $doc    Document at settlement.
		 * @param array $intent The held intent (transformed form).
		 * @return string Excerpt (possibly empty).
		 */
		private static function proposal_excerpt( array $doc, array $intent ): string {
			$payload = $intent['payload'];
			$sync_id = $payload['syncId'] ?? $payload['survivorId'] ?? null;
			if ( ! is_string( $sync_id ) ) {
				return '';
			}
			$block = WP_Intent_Log_Document::get_block( $doc, $sync_id );
			if ( null === $block ) {
				return '';
			}
			$field = $payload['field'] ?? 'content';
			$text  = $block['fields'][ $field ]['text'] ?? '';
			return WP_Intent_Log_Document::text_slice( $text, 0, 80 );
		}

		/**
		 * Appends a compaction checkpoint and trims history behind the
		 * PREVIOUS checkpoint once the retained window reaches the interval.
		 *
		 * Retention invariant: rows from the previous checkpoint onward are
		 * always kept, so any client within one full checkpoint interval of
		 * the head resumes normally. Older clients hit the floor and receive
		 * the retained checkpoint as a reset snapshot. Held rows that
		 * would fall behind the floor are re-appended first — held work
		 * held for review must survive compaction.
		 *
		 * Requires the storage to expose per-room metadata (the post-meta
		 * storage does); silently skips checkpointing otherwise.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room               Room identifier.
		 * @param int    $client_id          Requesting client id (row attribution).
		 * @param int    $window_intent_rows Intent rows since the newest
		 *                                   stored snapshot, after this commit.
		 * @param int    $head_seq           Engine seq at the new head.
		 * @param array  $head_doc           Document at the new head.
		 * @param array  $state              Room state as it was loaded,
		 *                                   with the rows of this commit
		 *                                   under `accepted`.
		 * @return bool Whether a checkpoint was appended.
		 */
		private function maybe_checkpoint( string $room, int $client_id, int $window_intent_rows, int $head_seq, array $head_doc, array $state ): bool {
			if ( ! method_exists( $this->storage, 'get_room_meta' ) || ! method_exists( $this->storage, 'set_room_meta' ) ) {
				return false;
			}

			/**
			 * Filters the intent-log checkpoint interval: a compaction
			 * checkpoint is appended once this many intent rows accumulate
			 * since the previous one.
			 *
			 * The default is sized for LIVE authoring frames, not just
			 * storage: the one-sided transform needs the priors between a
			 * client's observed frame and the head, and the trim keeps only
			 * rows from the PREVIOUS checkpoint onward. Two collaborators
			 * typing concurrently burn ~2 rows per keystroke (per-keystroke
			 * transports deliver them as fast), and an observed frame only
			 * advances past a peer's rows when the editor renders a push —
			 * which waits out the typing burst. At 100, two typists crossed
			 * the floor after ~48 keystrokes each and the burst tails discarded
			 * as stale-base (found by the real-websocket e2e lane). Intent
			 * rows are small JSON, so a 500-row interval (≤1000 retained
			 * rows) stays a modest, bounded tail.
			 *
			 * @since 7.2.0
			 *
			 * @param int    $interval Interval in intent rows.
			 * @param string $room     Room identifier.
			 */
			$interval = (int) apply_filters( 'wp_rtc_intent_log_checkpoint_interval', 500, $room );
			if ( $interval < 1 || $window_intent_rows < $interval ) {
				return false;
			}

			$previous = $this->storage->get_room_meta( $room, 'intent_log_checkpoint' );

			// UNRESOLVED held work held below the future floor
			// survives by re-appending it above the new checkpoint's
			// predecessor; resolved pairs age out with the trim (the
			// retention rule — see PROPOSAL-REVIEW.md).
			if ( is_array( $previous ) && isset( $previous['cursor'] ) ) {
				$rows           = $this->storage->get_updates_after_cursor( $room, 0 );
				$below          = array();
				$resolved_ids   = array();
				$found_previous = false;
				foreach ( $rows as $row ) {
					$decoded = json_decode( $row['data'], true );
					if ( is_array( $decoded ) && self::UPDATE_TYPE_DECIDED === $row['type'] && isset( $decoded['heldEditId'] ) ) {
						$resolved_ids[ $decoded['heldEditId'] ] = true;
					}
				}
				foreach ( $rows as $row ) {
					$decoded = json_decode( $row['data'], true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					if (
						self::UPDATE_TYPE_SNAPSHOT === $row['type'] &&
						! empty( $decoded['checkpoint'] ) &&
						(int) ( $decoded['seq'] ?? -1 ) === (int) ( $previous['seq'] ?? -2 )
					) {
						$found_previous = true;
						break;
					}
					if (
						self::UPDATE_TYPE_HELD === $row['type'] &&
						! isset( $resolved_ids[ $decoded['intent']['intentId'] ?? '' ] )
					) {
						$below[] = $decoded;
					}
				}
				if ( $found_previous ) {
					foreach ( $below as $proposal ) {
						$this->add_row( $room, 0, self::UPDATE_TYPE_HELD, $proposal );
					}
				}
			}

			$stored = $this->add_row(
				$room,
				$client_id,
				self::UPDATE_TYPE_SNAPSHOT,
				array(
					'doc'        => $head_doc,
					'seq'        => $head_seq,
					'checkpoint' => true,
				)
			);
			if ( ! $stored ) {
				return false; // Non-fatal: the next commit retries.
			}
			// The checkpoint row's own transport cursor: the storage writes
			// postmeta directly, so the connection's last insert id IS the
			// row's meta_id (the storage's cached get_cursor() is stale
			// until the next read).
			global $wpdb;
			$cursor = (int) $wpdb->insert_id;
			if ( $cursor <= 0 ) {
				return true;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
			do_action( 'qm/debug', "wp-rtc: checkpoint at seq {$head_seq} for {$room}" );
			$this->storage->set_room_meta(
				$room,
				'intent_log_checkpoint',
				array(
					'seq'    => $head_seq,
					'cursor' => $cursor,
				)
			);

			// The record of who wrote what is stored with each checkpoint,
			// because the rows it is worked out from are about to go.
			$kept_seq = (int) $state['base_seq'];
			if ( is_array( $previous ) && isset( $previous['cursor'] ) ) {
				$kept_seq = (int) ( $previous['seq'] ?? $kept_seq );
			}
			$this->store_checkpoint_authorship( $room, $state, $head_seq, $kept_seq );

			if ( is_array( $previous ) && isset( $previous['cursor'] ) ) {
				// Trim everything BELOW the previous checkpoint row (it
				// stays: it is the reset bootstrap for stale cursors) and
				// record the floor for the read path.
				$this->storage->remove_updates_before_cursor( $room, (int) $previous['cursor'] );
				$this->storage->set_room_meta( $room, 'intent_log_floor', (int) $previous['cursor'] );
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: trimmed history below cursor {$previous['cursor']} for {$room}" );
			}
			return true;
		}

		/**
		 * Returns rows after the cursor for a catching-up client.
		 *
		 * Unlike the relay engine, a client's OWN rows are not filtered out:
		 * the author needs the authoritative transformed form of its accepted
		 * intents in its local log copy for prediction parity.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param int    $cursor    Return rows after this cursor.
		 * @param array  $context   Transport context.
		 * @return array Room response data.
		 */
		public function get_updates_since( string $room, int $client_id, int $cursor, array $context ): array {
			/*
			 * Compaction floor: a cursor below the trimmed history cannot be
			 * caught up row-by-row (its missing rows are gone). Serve from
			 * the retained checkpoint row instead — the client receives it
			 * as a reset snapshot and re-bootstraps.
			 */
			if ( $cursor > 0 && method_exists( $this->storage, 'get_room_meta' ) ) {
				$floor = $this->storage->get_room_meta( $room, 'intent_log_floor' );
				if ( is_numeric( $floor ) && $cursor < (int) $floor ) {
					$cursor = (int) $floor - 1;
				}
			}

			$rows = $this->storage->get_updates_after_cursor( $room, $cursor );

			/*
			 * A room that holds no row at all has no first document yet.
			 * Build it, so the first tab receives the snapshot. The check
			 * comes after the read on purpose: the storage only knows the
			 * room's newest row once it has read, and a long-lived process
			 * may hold a position from before another process reset the
			 * room. A room that holds rows needs nothing more than the
			 * rows, so an ordinary poll never rebuilds the room's state.
			 */
			if (
				0 === $this->storage->get_cursor( $room ) ||
				( 0 === $cursor && ( self::has_unnumbered_edit( $rows ) || $this->is_older_protocol_room( $room, $rows ) ) )
			) {
				// The second case is a room written by an older protocol
				// version: before edits carried their position, or before
				// the room remembered its version. Loading it resets it
				// (see load_room()), so a tab that opens the post never
				// receives rows it cannot read.
				$this->load_room( $room );
				$rows = $this->storage->get_updates_after_cursor( $room, $cursor );
			}

			$typed_updates = array();
			foreach ( $rows as $row ) {
				$typed_updates[] = array(
					'data' => $row['data'],
					'type' => $row['type'],
				);
			}

			$response = array(
				'lastRowId'      => $this->storage->get_cursor( $room ),
				'room'           => $room,
				'should_compact' => false,
				'total_updates'  => $this->storage->get_update_count( $room ),
				'updates'        => $typed_updates,
			);

			// The room's newest position, when this request committed. The
			// tab compares it with the rows it has, to notice a missing one.
			if ( isset( $this->head_seq_stash[ $room ] ) ) {
				$response['headSeq'] = $this->head_seq_stash[ $room ];
				unset( $this->head_seq_stash[ $room ] );
			}

			// The debug envelope: engine facts from this request's ingest
			// half (the stash) plus read-side counts. Attached only when
			// the request opted in AND the site allows it (transport gate).
			if ( ! empty( $context['debug'] ) ) {
				$response['_debug'] = array_merge(
					$this->debug_stash[ $room ] ?? array(),
					array(
						'rows_returned' => count( $typed_updates ),
						'total_rows'    => $response['total_updates'],
					)
				);
				unset( $this->debug_stash[ $room ] );
			}

			return $response;
		}

		/**
		 * The engine document at an absolute log seq — the machine-writer
		 * preflight's diff base.
		 *
		 * @since 0.5.0
		 *
		 * @param string $room Room identifier.
		 * @param int    $seq  Absolute log seq.
		 * @return array|null Engine document, or null when the room is
		 *                    uninitialized or the seq is outside the
		 *                    retained window (below the floor / past head).
		 */
		public function document_at( string $room, int $seq ) {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$base_seq = (int) ( $state['base_seq'] ?? 0 );
			$head_seq = $base_seq + count( $state['log'] );
			if ( $seq < $base_seq || $seq > $head_seq ) {
				return null;
			}

			return self::document_at_seq( $state, $seq );
		}

		/**
		 * The document at a position inside a loaded room's history,
		 * replayed from the nearest stored snapshot at or before it.
		 *
		 * @since 0.0.3
		 *
		 * @param array $state Room state from load_room().
		 * @param int   $seq   A position from `base_seq` to the head.
		 * @return array Engine document.
		 */
		private static function document_at_seq( array $state, int $seq ): array {
			$from_seq = (int) $state['base_seq'];
			$from_doc = $state['genesis'];
			if ( $seq >= $state['snapshot_seq'] ) {
				$from_seq = (int) $state['snapshot_seq'];
				$from_doc = $state['snapshot_doc'];
			}

			return WP_Intent_Log_Document::replay(
				$from_doc,
				array_slice( $state['log'], $from_seq - (int) $state['base_seq'], $seq - $from_seq )
			);
		}

		/**
		 * Whether the record of who wrote what is kept for a room.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return bool Whether the record is kept.
		 */
		private function records_authorship( string $room ): bool {
			if ( ! method_exists( $this->storage, 'get_room_meta' ) || ! method_exists( $this->storage, 'set_room_meta' ) ) {
				return false;
			}

			/**
			 * Filters whether the record of who wrote what is kept for a
			 * room and saved with each revision of its post. Return false
			 * to turn it off. A room that was not recorded for a while
			 * starts again from "unknown" for the text it holds then.
			 *
			 * @since n.e.x.t
			 *
			 * @param bool   $enabled Default true.
			 * @param string $room    Room identifier.
			 */
			return (bool) apply_filters( 'wp_rtc_record_authorship', true, $room );
		}

		/**
		 * The stored records of who wrote what, by position.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return array<int, array{cleanAt: int|null, record: array}> The
		 *               records. Empty when none is stored.
		 */
		private function stored_authorship( string $room ): array {
			$meta   = $this->storage->get_room_meta( $room, self::AUTHORSHIP_META_KEY );
			$stored = array();
			if ( ! is_array( $meta ) ) {
				return $stored;
			}
			foreach ( $meta as $entry ) {
				if (
					! is_array( $entry ) ||
					! is_int( $entry['seq'] ?? null ) ||
					! is_array( $entry['record'] ?? null ) ||
					WP_Intent_Log_Authorship::VERSION !== ( $entry['record']['v'] ?? null )
				) {
					continue;
				}
				$clean_at = null;
				if ( is_int( $entry['cleanAt'] ?? null ) ) {
					$clean_at = $entry['cleanAt'];
				}
				$stored[ $entry['seq'] ] = array(
					'cleanAt' => $clean_at,
					'record'  => $entry['record'],
				);
			}

			return $stored;
		}

		/**
		 * The position of the newest save that made a revision.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return int|null The position, or null when no save is recorded.
		 */
		private function saved_seq( string $room ): ?int {
			$saved = $this->storage->get_room_meta( $room, self::AUTHORSHIP_SAVED_META_KEY );
			if ( is_int( $saved ) && $saved >= 0 ) {
				return $saved;
			}

			return null;
		}

		/**
		 * A stored record, made fit for the saved position of today, or
		 * null when it cannot be used.
		 *
		 * A stored record was cleaned up at the saved position that was
		 * known when it was worked out. The saved position can move
		 * since: a save can name any position the room still keeps.
		 *
		 * - The saved position is after the record: the clean-up is
		 *   still ahead, and the replay does it.
		 * - It is the record's own position: the clean-up is done here.
		 * - It is before the record: the record is right only when it
		 *   was cleaned up at that same position.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $entry     A stored record with its `cleanAt`.
		 * @param int      $seq       The record's position.
		 * @param int|null $saved_seq The saved position, or null.
		 * @return array{cleanAt: int|null, record: array}|null The record.
		 */
		private static function usable_authorship( array $entry, int $seq, ?int $saved_seq ): ?array {
			if ( null === $saved_seq || $saved_seq > $seq || $entry['cleanAt'] === $saved_seq ) {
				return $entry;
			}
			if ( $saved_seq === $seq ) {
				return array(
					'cleanAt' => $saved_seq,
					'record'  => WP_Intent_Log_Authorship::clean( $entry['record'] ),
				);
			}

			return null;
		}

		/**
		 * The records of who wrote what at positions of a loaded room,
		 * each with the document it describes.
		 *
		 * A record is worked out from the nearest stored record at or
		 * before the first position, plus the rows after it. Nothing is
		 * written. A room with no usable stored record starts from "all
		 * unknown" at the start of its history.
		 *
		 * The replay treats the saved position as a clean-up point:
		 * removed text is forgotten there, and nothing before it counts
		 * as added.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $state     Room state from load_room().
		 * @param int[]    $targets   Positions inside the room's history.
		 * @param array    $stored    Stored records, from stored_authorship().
		 * @param int|null $saved_seq The saved position, or null.
		 * @return array<int, array{cleanAt: int|null, record: array, doc: array}>
		 *               One entry per position that is inside the history.
		 */
		private static function authorship_at_positions( array $state, array $targets, array $stored, ?int $saved_seq ): array {
			$base_seq = (int) $state['base_seq'];
			$log      = $state['log'];
			$head_seq = $base_seq + count( $log );
			$wanted   = array();
			foreach ( $targets as $target ) {
				if ( $target >= $base_seq && $target <= $head_seq ) {
					$wanted[ $target ] = true;
				}
			}
			if ( array() === $wanted ) {
				return array();
			}
			ksort( $wanted, SORT_NUMERIC );
			$first = (int) array_key_first( $wanted );
			$last  = (int) array_key_last( $wanted );

			// The documents the room has at hand. A stored record can only
			// be used at one of these positions.
			$docs = array(
				$base_seq                    => $state['genesis'],
				(int) $state['snapshot_seq'] => $state['snapshot_doc'],
			);

			$at     = null;
			$record = null;
			$clean  = null;
			foreach ( $stored as $seq => $entry ) {
				if ( ! isset( $docs[ $seq ] ) || $seq > $first || ( null !== $at && $seq < $at ) ) {
					continue;
				}
				$usable = self::usable_authorship( $entry, $seq, $saved_seq );
				if ( null === $usable || null !== WP_Intent_Log_Authorship::check( $usable['record'], $docs[ $seq ] ) ) {
					continue;
				}
				$at     = $seq;
				$record = $usable['record'];
				$clean  = $usable['cleanAt'];
			}
			if ( null === $at ) {
				$at     = $base_seq;
				$record = WP_Intent_Log_Authorship::from_document( $docs[ $base_seq ] );
				if ( null !== $saved_seq && $saved_seq <= $base_seq ) {
					$clean = $saved_seq;
				}
			}
			$doc = $docs[ $at ];

			$stops = $wanted;
			if ( null !== $saved_seq && $saved_seq > $at && $saved_seq <= $last ) {
				$stops[ $saved_seq ] = true;
				ksort( $stops, SORT_NUMERIC );
			}

			$found = array();
			foreach ( array_keys( $stops ) as $stop ) {
				if ( $stop > $at ) {
					$next   = WP_Intent_Log_Authorship::replay( $record, $doc, array_slice( $log, $at - $base_seq, $stop - $at ) );
					$record = $next['record'];
					$doc    = $next['doc'];
					$at     = $stop;
				}
				if ( $stop === $saved_seq && $clean !== $saved_seq ) {
					$record = WP_Intent_Log_Authorship::clean( $record );
					$clean  = $saved_seq;
				}
				if ( ! isset( $wanted[ $stop ] ) ) {
					continue;
				}

				// A record that lost track is worse than none: start over
				// from "unknown" for the text the document holds now.
				$problem = WP_Intent_Log_Authorship::check( $record, $doc );
				if ( null !== $problem ) {
					// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
					do_action( 'qm/debug', "wp-rtc: the authorship record lost track at seq {$stop} ({$problem}); it starts over as unknown" );
					$record = WP_Intent_Log_Authorship::from_document( $doc );
				}
				$found[ $stop ] = array(
					'cleanAt' => $clean,
					'record'  => $record,
					'doc'     => $doc,
				);
			}

			return $found;
		}

		/**
		 * The record of who wrote what at a position of a room: the
		 * working record, with the text removed since the last save still
		 * in it (see WP_Intent_Log_Authorship).
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @param int    $seq  A position inside the history the room keeps.
		 * @return array|null The record, or null when the room cannot be
		 *                    loaded, the position is outside its history,
		 *                    or recording is turned off.
		 */
		public function authorship_at( string $room, int $seq ) {
			if ( ! $this->records_authorship( $room ) ) {
				return null;
			}
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$found = self::authorship_at_positions( $state, array( $seq ), $this->stored_authorship( $room ), $this->saved_seq( $room ) );
			if ( ! isset( $found[ $seq ] ) ) {
				return null;
			}

			return $found[ $seq ]['record'];
		}

		/**
		 * Stores the record of who wrote what with a new checkpoint, and
		 * keeps the one of the snapshot the room's history will start at.
		 * Any older one is dropped: its rows are trimmed.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room     Room identifier.
		 * @param array  $state    Room state as it was loaded, with the
		 *                         rows of this commit under `accepted`.
		 * @param int    $head_seq The position of the new checkpoint.
		 * @param int    $kept_seq The position of the snapshot that stays
		 *                         as the start of the history.
		 */
		private function store_checkpoint_authorship( string $room, array $state, int $head_seq, int $kept_seq ): void {
			if ( ! $this->records_authorship( $room ) ) {
				return;
			}
			$state['log'] = array_merge( $state['log'], $state['accepted'] ?? array() );

			$targets = array( $head_seq );
			if ( (int) $state['base_seq'] === $kept_seq || (int) $state['snapshot_seq'] === $kept_seq ) {
				$targets[] = $kept_seq;
			}
			$found = self::authorship_at_positions( $state, $targets, $this->stored_authorship( $room ), $this->saved_seq( $room ) );

			$entries = array();
			foreach ( $found as $seq => $entry ) {
				$entries[] = array(
					'seq'     => $seq,
					'cleanAt' => $entry['cleanAt'],
					'record'  => $entry['record'],
				);
			}
			$this->storage->set_room_meta( $room, self::AUTHORSHIP_META_KEY, $entries );
		}

		/**
		 * Works out the record of who wrote what for a save that made a
		 * revision, hands it to the caller to write, and remembers the
		 * saved position. Runs under the room lock.
		 *
		 * The save is matched to a position of the room:
		 *
		 * - A tab names the position its editor shows (`$named_seq`). The
		 *   editor's content is the room at that position plus the
		 *   saver's own edits, so nobody else's text can be in the
		 *   difference. When the saver's own rows follow that position
		 *   and the content equals the room after them, that later
		 *   position is used: the content holds those edits already.
		 * - A save that names no position (Quick Edit, WP-CLI, another
		 *   plugin) is compared with the newest position, and then with
		 *   the last saved position. The first of the two that equals
		 *   the saved content is used. When neither does, the newest
		 *   position is used and the record says `exact: false`.
		 *
		 * The difference between the room at that position and the saved
		 * content is credited to the saver, in memory only. The room is
		 * not changed.
		 *
		 * A position older than the last save (a tab that was behind
		 * saved after a tab that was ahead) gives a record with
		 * `changes: false`: the runs are right, and what was added and
		 * removed is left out.
		 *
		 * @since n.e.x.t
		 *
		 * @param string   $room      Room identifier.
		 * @param int|null $named_seq The position the saver named, or null.
		 * @param array    $specs     The saved blocks, from blocks_to_specs().
		 * @param array    $props     Saved post fields to compare with the
		 *                            room's: name => value.
		 * @param int      $user_id   The user who saved.
		 * @param callable $store     Writes the revision record: fn( array
		 *                            $record ): bool.
		 * @return array|null|WP_Error The revision record that was written.
		 *                             Null when none was: recording is
		 *                             off, the room cannot be read, the
		 *                             length check failed, or the write
		 *                             failed. An error when the lock
		 *                             could not be taken.
		 */
		public function save_authorship( string $room, ?int $named_seq, array $specs, array $props, int $user_id, callable $store ) {
			if ( ! $this->records_authorship( $room ) ) {
				return null;
			}
			$lock = $this->acquire_room_lock( $room );
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
			try {
				return $this->save_authorship_locked( $room, $named_seq, $specs, $props, $user_id, $store );
			} finally {
				$this->release_room_lock( $room );
			}
		}

		/**
		 * The body of save_authorship(), run under the room lock.
		 *
		 * @since n.e.x.t
		 *
		 * @param string   $room      Room identifier.
		 * @param int|null $named_seq The position the saver named, or null.
		 * @param array    $specs     The saved blocks.
		 * @param array    $props     Saved post fields: name => value.
		 * @param int      $user_id   The user who saved.
		 * @param callable $store     Writes the revision record.
		 * @return array|null The revision record that was written, or null.
		 */
		private function save_authorship_locked( string $room, ?int $named_seq, array $specs, array $props, int $user_id, callable $store ) {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$base_seq  = (int) $state['base_seq'];
			$head_seq  = $base_seq + count( $state['log'] );
			$saved_seq = $this->saved_seq( $room );

			// The positions the saved content may match, best first. The
			// last one is used when none matches.
			$exact      = null !== $named_seq && $named_seq >= $base_seq && $named_seq <= $head_seq;
			$candidates = array();
			if ( $exact ) {
				$own_end = $named_seq;
				while (
					$own_end < $head_seq &&
					WP_Intent_Log_Authorship::user_of( $state['log'][ $own_end - $base_seq ]['authorTabId'] ?? null ) === $user_id
				) {
					++$own_end;
				}
				if ( $own_end > $named_seq ) {
					$candidates[] = $own_end;
				}
				$candidates[] = $named_seq;
			} else {
				$candidates[] = $head_seq;
				if ( null !== $saved_seq && $saved_seq >= $base_seq && $saved_seq < $head_seq ) {
					$candidates[] = $saved_seq;
				}
				// The newest position again, as the fallback.
				$candidates[] = $head_seq;
			}

			$found   = self::authorship_at_positions( $state, $candidates, $this->stored_authorship( $room ), $saved_seq );
			$results = array();
			$seq     = null;
			$result  = null;
			foreach ( $candidates as $candidate ) {
				if ( ! isset( $found[ $candidate ] ) ) {
					continue;
				}
				if ( ! isset( $results[ $candidate ] ) ) {
					$results[ $candidate ] = WP_Intent_Log_Authorship::credit_difference( $found[ $candidate ]['record'], $found[ $candidate ]['doc'], $specs, $user_id );
				}
				$seq    = $candidate;
				$result = $results[ $candidate ];
				if ( 0 === $result['changes'] ) {
					// The saved content is the room at this position.
					$exact = true;
					break;
				}
			}
			if ( null === $seq || null === $result ) {
				return null;
			}
			$record = $result['record'];

			// The title and the other compared fields, where the saved
			// post differs from the room.
			$room_props = array();
			if ( is_array( $found[ $seq ]['doc']['props'] ?? null ) ) {
				$room_props = $found[ $seq ]['doc']['props'];
			}
			foreach ( $props as $name => $value ) {
				if ( array_key_exists( $name, $room_props ) && $room_props[ $name ] !== $value ) {
					$record['props'][ $name ] = array(
						'by'  => $user_id,
						'new' => true,
					);
				}
			}

			$problem = WP_Intent_Log_Authorship::check_saved_blocks( $record, $specs );
			if ( null !== $problem ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: no authorship record written for a save of {$room} ({$problem})" );
				return null;
			}

			$head = array(
				'seq'   => $seq,
				'exact' => $exact,
			);
			if ( null !== $saved_seq && $seq < $saved_seq ) {
				// Behind the last save: what was added and removed since
				// that save cannot be told from this position.
				$record          = WP_Intent_Log_Authorship::clean( $record );
				$head['changes'] = false;
			}
			$revision = WP_Intent_Log_Authorship::to_revision_record( $record, $head );

			if ( ! $store( $revision ) ) {
				return null;
			}
			$this->storage->set_room_meta( $room, self::AUTHORSHIP_SAVED_META_KEY, $seq );

			return $revision;
		}

		/**
		 * The room's current head seq, or null pre-genesis.
		 *
		 * @since 0.5.0
		 *
		 * @param string $room Room identifier.
		 * @return int|null Head seq.
		 */
		public function head_seq( string $room ): ?int {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}

			return (int) ( $state['base_seq'] ?? 0 ) + count( $state['log'] );
		}

		/**
		 * Materializes the room's document as serialized post content by
		 * replaying the accepted log over the genesis snapshot.
		 *
		 * @param string $room Room identifier.
		 * @return string|null Serialized block content, or null when the
		 *                     room cannot be loaded.
		 */
		public function materialize( string $room ): ?string {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) ) {
				return null;
			}
			$doc = self::document_at_seq( $state, (int) $state['base_seq'] + count( $state['log'] ) );

			return self::serialize_document( $doc );
		}

		/**
		 * The room's newest document as post content, with the position it
		 * is at. Both come from one read of the room, so they belong
		 * together: a writer that changes this content and names this
		 * position as its base is compared with exactly what it read.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room Room identifier.
		 * @return array{seq: int, content: string}|null The position and the
		 *               content, or null when the room cannot be loaded.
		 */
		public function head_content( string $room ): ?array {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$seq = (int) $state['base_seq'] + count( $state['log'] );

			return array(
				'seq'     => $seq,
				'content' => self::serialize_document( self::document_at_seq( $state, $seq ) ),
			);
		}

		/**
		 * Writes an engine document as serialized block content.
		 *
		 * @since 0.0.3
		 *
		 * @param array $doc Engine document.
		 * @return string Serialized block content.
		 */
		private static function serialize_document( array $doc ): string {
			$serialized = array();
			foreach ( $doc['root'] as $block ) {
				$serialized[] = serialize_block( self::to_serializable_block( $block ) );
			}

			return implode( "\n\n", $serialized );
		}

		/**
		 * Loads (and lazily initializes) a room's engine state from storage.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return array|WP_Error array( 'genesis', 'log', 'settled' ).
		 */
		private function load_room( string $room ) {
			$kept = $this->room_state[ $room ] ?? null;
			if ( null !== $kept ) {
				/*
				 * Use the kept copy only while the row it was loaded at is
				 * still the room's newest. Another process may have written
				 * or reset the room since: a polling request beside the
				 * WebSocket daemon, a script save, or a tab that left.
				 */
				$newer = $this->storage->get_updates_after_cursor( $room, $kept['cursor'] );
				if ( array() === $newer && $this->storage->get_cursor( $room ) === $kept['cursor'] ) {
					return $kept;
				}
				unset( $this->room_state[ $room ] );
			}

			$rows           = $this->storage->get_updates_after_cursor( $room, 0 );
			$cursor         = $this->storage->get_cursor( $room );
			$genesis        = null;
			$log            = array();
			$settled        = array();
			$proposals_open = array();
			$resolved       = array();
			$base_seq       = 0;
			$snapshot_seq   = 0;
			$snapshot_doc   = null;
			$outdated       = false;

			foreach ( $rows as $row ) {
				$decoded = json_decode( $row['data'], true );
				if ( ! is_array( $decoded ) ) {
					continue;
				}
				switch ( $row['type'] ) {
					case self::UPDATE_TYPE_SNAPSHOT:
						$is_checkpoint = ! empty( $decoded['checkpoint'] );
						$seq           = $is_checkpoint ? (int) ( $decoded['seq'] ?? 0 ) : 0;
						if ( null === $genesis ) {
							/*
							 * The oldest stored snapshot is where the history
							 * starts: the room's first document, or the
							 * oldest checkpoint the trim kept. A second first
							 * document from a racing initializer is ignored,
							 * the same way on every server.
							 */
							$genesis      = $decoded['doc'];
							$base_seq     = $seq;
							$snapshot_seq = $seq;
							$snapshot_doc = $genesis;
						} elseif ( $is_checkpoint && $seq === $base_seq + count( $log ) ) {
							/*
							 * A later checkpoint. The edits before it stay in
							 * the history, with their verdicts, for as long
							 * as their rows are stored: an edit that was on
							 * its way when the checkpoint was written is
							 * still combined, and a repeat still gets its
							 * first verdict. The checkpoint only saves
							 * replaying those edits to reach the newest
							 * document.
							 */
							$snapshot_seq = $seq;
							$snapshot_doc = $decoded['doc'];
						} elseif ( $is_checkpoint ) {
							// The rows before it do not add up to its
							// position, so nothing before it can be used.
							$genesis      = $decoded['doc'];
							$base_seq     = $seq;
							$snapshot_seq = $seq;
							$snapshot_doc = $genesis;
							$log          = array();
							$settled      = array();
						}
						break;
					case self::UPDATE_TYPE_INTENT:
						// An edit with no position, or of a type this version
						// no longer has, was written by an older version.
						if ( ! is_int( $decoded['seq'] ?? null ) || in_array( $decoded['type'] ?? null, self::REMOVED_EDIT_TYPES, true ) ) {
							$outdated = true;
						}
						$log[]                           = $decoded;
						$settled[ $decoded['intentId'] ] = array( 'status' => 'applied' );
						break;
					case self::UPDATE_TYPE_HELD:
						$settled[ $decoded['intent']['intentId'] ]        = array(
							'status' => 'held',
							'reason' => $decoded['reason'],
						);
						$proposals_open[ $decoded['intent']['intentId'] ] = array(
							'reason'      => $decoded['reason'],
							'authorTabId' => $decoded['authorTabId'] ?? '',
						);
						break;
					case self::UPDATE_TYPE_DECIDED:
						unset( $proposals_open[ $decoded['heldEditId'] ] );
						$resolved[ $decoded['heldEditId'] ] = true;
						break;
					case self::UPDATE_TYPE_DISCARDED:
						// Overrides an intent row's 'applied': apply-time
						// discards are in the log but settled as discarded.
						$settled[ $decoded['intentId'] ] = array(
							'status' => 'discarded',
							'reason' => $decoded['reason'],
						);
						break;
				}
			}

			/*
			 * A room written by an older protocol version cannot be read by
			 * today's code, and there is no conversion. Replaying its rows
			 * would skip the edits this version does not know and build a
			 * wrong document without any error. Such a room holds an edit
			 * with no position, an edit of a removed type, or it carries a
			 * lower protocol number or none.
			 *
			 * The room is reset: emptied here, under the lock, and given a
			 * new first document from the saved post just below. Edits in
			 * it that were never saved are lost, and so are its open review
			 * items.
			 */
			if ( ! $outdated ) {
				$outdated = $this->is_older_protocol_room( $room, $rows );
			}
			if ( $outdated && method_exists( $this->storage, 'reset_room' ) ) {
				if ( isset( $this->room_lock_tokens[ $room ] ) ) {
					$this->storage->reset_room( $room );
					// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
					do_action( 'qm/debug', "wp-rtc: reset room {$room} (written by an older protocol version)" );
				}
				$genesis        = null;
				$log            = array();
				$settled        = array();
				$proposals_open = array();
				$resolved       = array();
				$base_seq       = 0;
				$snapshot_seq   = 0;
			}

			$created = false;
			if ( null === $genesis && ! isset( $this->room_lock_tokens[ $room ] ) ) {
				/*
				 * The room has no first document, and this is not a commit
				 * (a commit holds the lock already). A read is the usual
				 * first caller. Take the lock and look again: two readers
				 * that both find the room empty must not both store a
				 * first document, and a reset must not run in between.
				 */
				$lock = $this->acquire_room_lock( $room );
				if ( is_wp_error( $lock ) ) {
					return $lock;
				}
				try {
					return $this->load_room( $room );
				} finally {
					$this->release_room_lock( $room );
				}
			}
			if ( null === $genesis ) {
				$genesis = $this->initialize_room( $room );
				if ( is_wp_error( $genesis ) ) {
					return $genesis;
				}
				$snapshot_doc = $genesis;
				$created      = true;
			}

			$state = array(
				'genesis'        => $genesis,
				'log'            => $log,
				'settled'        => $settled,
				// Review lifecycle: open proposals (escalations minus
				// decisions), each with its reason and author, and
				// resolved ids, for decision validation.
				'proposals_open' => $proposals_open,
				'decided'        => $resolved,
				// Engine seq of the oldest stored snapshot (0, or that
				// checkpoint's seq): log[i] is engine seq base_seq + i.
				'base_seq'       => $base_seq,
				// The newest stored snapshot, a shortcut to recent
				// documents. Equal to the genesis when there is only one.
				'snapshot_seq'   => $snapshot_seq,
				'snapshot_doc'   => $snapshot_doc,
				// The id of the room's newest row when this was loaded.
				'cursor'         => $cursor,
			);

			// A first document that was only just stored is not kept: its
			// row id is not known here, so the next use loads the room.
			if ( ! $created ) {
				$this->room_state[ $room ] = $state;
			}

			return $state;
		}

		/**
		 * Entity property registers seeded into a post room's genesis.
		 *
		 * Delegates to the shared genesis-props helper so every engine
		 * seeds the identical REST-shaped property set (scalar whitelist
		 * gated on post-type supports, taxonomies by rest_base, registered
		 * post meta as `meta.<key>`).
		 *
		 * @since 7.2.0
		 *
		 * @param WP_Post $post The room's post.
		 * @return array Property name => raw scalar value.
		 */
		private static function genesis_props( WP_Post $post ): array {
			return WP_RTC_Post_Genesis_Props::for_post( $post );
		}

		/**
		 * Builds and stores the room's genesis snapshot.
		 *
		 * For a single post-type entity room, genesis derives from the post's
		 * current content: parsed blocks map onto the engine document, block
		 * identity comes from `metadata.syncId` when present and a
		 * deterministic genesis id otherwise. Other room kinds start empty.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return array|WP_Error Genesis document.
		 */
		private function initialize_room( string $room ) {
			$parsed  = WP_RTC_Config::parse_room( $room );
			$genesis = array( 'root' => array() );
			$post    = null;

			if ( null !== $parsed && 'postType' === $parsed['entity_kind'] && ! empty( $parsed['object_id'] ) ) {
				$post = get_post( (int) $parsed['object_id'] );
				if ( $post instanceof WP_Post ) {
					$specs = '' === $post->post_content
						? array()
						: self::blocks_to_specs(
							parse_blocks( $post->post_content ),
							(int) $post->ID,
							array()
						);
					// Entity properties are per-name registers on the
					// document; genesis seeds them from the post so a
					// joining client sees the current values.
					$genesis = WP_Intent_Log_Document::create_document(
						$specs,
						self::genesis_props( $post )
					);
				}
			}

			/*
			 * The room remembers the protocol version it is written with,
			 * so a later version can tell that it cannot read the rows (see
			 * load_room()). The number is stored before the first row: a
			 * room that holds rows always has its number.
			 */
			if (
				method_exists( $this->storage, 'set_room_meta' ) &&
				! $this->storage->set_room_meta( $room, self::PROTOCOL_META_KEY, self::PROTOCOL_VERSION )
			) {
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store the room genesis snapshot.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			/*
			 * The room starts from the saved post. When a revision of the
			 * post holds a record of who wrote that content, the room's
			 * record starts from it. This carries authorship across a
			 * reset of the room. Without one, the record starts as "all
			 * unknown" the first time it is worked out.
			 */
			if ( $post instanceof WP_Post && class_exists( 'WP_RTC_Revision_Authorship' ) && $this->records_authorship( $room ) ) {
				$record = WP_RTC_Revision_Authorship::record_for_new_room( $post, $genesis );
				if ( null !== $record ) {
					$this->storage->set_room_meta(
						$room,
						self::AUTHORSHIP_META_KEY,
						array(
							array(
								'seq'     => 0,
								'cleanAt' => 0,
								'record'  => $record,
							),
						)
					);
					$this->storage->set_room_meta( $room, self::AUTHORSHIP_SAVED_META_KEY, 0 );
				}
			}

			if ( ! $this->add_row( $room, 0, self::UPDATE_TYPE_SNAPSHOT, array( 'doc' => $genesis ) ) ) {
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store the room genesis snapshot.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			/*
			 * The genesis snapshot is the room's FIRST stored row, so it must
			 * stamp the engine lineage: the transport only stamps lineage on
			 * client-supplied updates, and a room whose first write is this
			 * server-initiated genesis would otherwise pass the lineage check
			 * (null) after a site-level engine flip — letting another engine
			 * append rows into a room already containing intent-log rows.
			 */
			$this->storage->set_room_engine( $room, $this->get_slug() );

			return $genesis;
		}

		/**
		 * Maps parsed blocks onto engine block specs.
		 *
		 * @since 7.2.0
		 *
		 * @param array $blocks  Output of parse_blocks().
		 * @param int   $post_id Post ID (genesis id input).
		 * @param array $path    Block path within the post.
		 * @return array Block specs for WP_Intent_Log_Document.
		 */
		public static function blocks_to_specs( array $blocks, int $post_id, array $path ): array {
			$specs = array();
			$index = 0;
			foreach ( $blocks as $block ) {
				if ( empty( $block['blockName'] ) ) {
					/*
					 * Null-name fragments: whitespace between blocks is
					 * noise, but a run with real content is CLASSIC
					 * content — the editor models it as core/freeform, and
					 * dropping it here would erase it from the shared
					 * document (and from every collaborator's editor).
					 * Freeform content is arbitrary multi-fragment HTML, so
					 * no wrapper stripping: the full run goes through the
					 * codec.
					 */
					$text = trim( $block['innerHTML'] );
					if ( '' === $text ) {
						continue;
					}
					$specs[] = array(
						'syncId'    => WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array_merge( $path, array( $index ) ) ),
						'blockType' => 'core/freeform',
						'attrs'     => array(),
						'fields'    => array(
							'content' => WP_Intent_Log_Rich_Text::html_to_field( $text ),
						),
						'children'  => array(),
					);
					++$index;
					continue;
				}
				$block_path = array_merge( $path, array( $index ) );
				$attrs      = is_array( $block['attrs'] ) ? $block['attrs'] : array();

				$sync_id = $attrs['metadata']['syncId'] ?? null;
				if ( ! is_string( $sync_id ) || '' === $sync_id ) {
					$sync_id = WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, $block_path );
				} else {
					unset( $attrs['metadata']['syncId'] );
					if ( array() === $attrs['metadata'] ) {
						unset( $attrs['metadata'] );
					}
				}

				/*
				 * The editor's `content` attribute is the INNER HTML of a
				 * block's single wrapper element ('<p>Hi</p>' → 'Hi'), and
				 * the client bridge captures in that form — then through the
				 * rich-text codec into plain text + format spans (THE text
				 * coordinate space). Genesis must store the same form or
				 * every text offset disagrees between client and server.
				 * The stripped wrapper is kept in an internal `_wrapper`
				 * attr (excluded from client capture) so materialize() can
				 * rebuild the full markup.
				 */
				$text    = trim( $block['innerHTML'] );
				$wrapper = null;
				if ( preg_match( '/^<([a-zA-Z][a-zA-Z0-9-]*)(\s[^>]*)?>(.*)<\/\1>$/s', $text, $matches ) ) {
					$wrapper = array(
						'open'  => '<' . $matches[1] . ( $matches[2] ?? '' ) . '>',
						'close' => '</' . $matches[1] . '>',
					);
					$text    = $matches[3];
				}
				if ( null !== $wrapper ) {
					$attrs['_wrapper'] = $wrapper;
				}

				$specs[] = array(
					'syncId'    => $sync_id,
					'blockType' => $block['blockName'],
					'attrs'     => $attrs,
					'fields'    => array(
						'content' => WP_Intent_Log_Rich_Text::html_to_field( $text ),
					),
					'children'  => self::blocks_to_specs( $block['innerBlocks'], $post_id, $block_path ),
				);
				++$index;
			}

			return $specs;
		}

		/**
		 * Maps an engine block back to a serialize_block()-compatible array.
		 *
		 * @since 7.2.0
		 *
		 * @param array $block Engine block.
		 * @return array WP_Block_Parser_Block-shaped array.
		 */
		private static function to_serializable_block( array $block ): array {
			// Classic content serializes BARE (null block name → no comment
			// delimiters, so no attrs and no persisted identity either —
			// freeform ids re-derive deterministically from genesis paths).
			if ( 'core/freeform' === $block['blockType'] ) {
				$text = WP_Intent_Log_Rich_Text::field_to_html(
					$block['fields']['content'] ?? array(
						'text'    => '',
						'formats' => array(),
					)
				);
				return array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $text,
					'innerContent' => '' === $text ? array() : array( $text ),
				);
			}
			$attrs   = $block['attrs'];
			$wrapper = $attrs['_wrapper'] ?? null;
			unset( $attrs['_wrapper'] );
			$attrs['metadata']           = is_array( $attrs['metadata'] ?? null ) ? $attrs['metadata'] : array();
			$attrs['metadata']['syncId'] = $block['syncId'];

			$inner_blocks = array_map( array( __CLASS__, 'to_serializable_block' ), $block['children'] );
			$text         = WP_Intent_Log_Rich_Text::field_to_html(
				$block['fields']['content'] ?? array(
					'text'    => '',
					'formats' => array(),
				)
			);

			/*
			 * innerContent is an ORDERED interleave of HTML fragments and one
			 * null per inner block AT ITS POSITION. A container's wrapper must
			 * therefore split into an OPEN fragment before the child slots and
			 * a CLOSE fragment after them — concatenating open+close into one
			 * fragment serialized every child OUTSIDE its wrapper element, and
			 * the block validator rejected the materialized markup on the next
			 * parse (invalid-content recovery blocks after reload; found by
			 * the fuzzer's nested-group + save + reload lane).
			 */
			$open_fragment  = $text;
			$close_fragment = '';
			if ( is_array( $wrapper ) ) {
				$open_fragment  = ( $wrapper['open'] ?? '' ) . $text;
				$close_fragment = (string) ( $wrapper['close'] ?? '' );
			}
			$inner_content = array();
			if ( count( $inner_blocks ) > 0 ) {
				if ( '' !== $open_fragment ) {
					$inner_content[] = $open_fragment;
				}
				foreach ( $inner_blocks as $unused ) {
					$inner_content[] = null;
				}
				if ( '' !== $close_fragment ) {
					$inner_content[] = $close_fragment;
				}
			} else {
				$whole = $open_fragment . $close_fragment;
				if ( '' !== $whole ) {
					$inner_content[] = $whole;
				}
			}

			return array(
				'blockName'    => $block['blockType'],
				'attrs'        => $attrs,
				'innerBlocks'  => $inner_blocks,
				'innerHTML'    => $open_fragment . $close_fragment,
				'innerContent' => $inner_content,
			);
		}

		/**
		 * Stores one typed row for a room.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Originating client id (0 = server).
		 * @param string $type      Row type.
		 * @param array  $payload   JSON-serializable payload.
		 * @return bool Whether the row was stored.
		 */
		private function add_row( string $room, int $client_id, string $type, array $payload ): bool {
			return $this->storage->add_update(
				$room,
				array(
					'client_id' => $client_id,
					'data'      => wp_json_encode( $payload ),
					'type'      => $type,
				)
			);
		}
	}
}
