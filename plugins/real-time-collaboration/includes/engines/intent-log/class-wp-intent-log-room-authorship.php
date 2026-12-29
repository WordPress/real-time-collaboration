<?php
/**
 * WP_Intent_Log_Room_Authorship class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Room_Authorship' ) ) {

	/**
	 * The record of who wrote what, for one room of the intent-log
	 * engine: where it is stored and how it is worked out for a position.
	 * The rules of the record itself are in WP_Intent_Log_Authorship.
	 *
	 * One record is stored per room, for the position where the room's
	 * history starts. The record at any later position is that record
	 * plus the stored edits up to the position. The rows before the start
	 * are trimmed, which is why the record must be stored there.
	 *
	 * The room also remembers the position of the newest save that made a
	 * revision. The record is cleaned up at that position: removed text
	 * is forgotten there, and nothing before it counts as added.
	 *
	 * @since n.e.x.t
	 * @access private
	 */
	class WP_Intent_Log_Room_Authorship {
		/**
		 * Room-meta key that holds the record at the position where the
		 * room's history starts.
		 *
		 * For example:
		 *
		 *     array( 'seq' => 500, 'record' => array( ... ) )
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const META_KEY = 'intent_log_authorship';

		/**
		 * Room-meta key that holds the position of the newest save that
		 * made a revision.
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const SAVED_META_KEY = 'intent_log_saved_seq';

		/**
		 * Room-meta key that holds the position of the newest edit that
		 * was stored while the record was turned off (see is_recorded()).
		 * Everything the room held at that position is by "unknown".
		 *
		 * @since n.e.x.t
		 * @var string
		 */
		const UNRECORDED_META_KEY = 'intent_log_unrecorded_seq';

		/**
		 * The room storage.
		 *
		 * @since n.e.x.t
		 * @var WP_RTC_Storage
		 */
		private $storage;

		/**
		 * Constructor.
		 *
		 * @since n.e.x.t
		 *
		 * @param WP_RTC_Storage $storage The room storage.
		 */
		public function __construct( WP_RTC_Storage $storage ) {
			$this->storage = $storage;
		}

		/**
		 * Whether the record of who wrote what is kept for a room.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return bool Whether the record is kept.
		 */
		public function is_recorded( string $room ): bool {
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
		 * The position of the newest save that made a revision.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return int|null The position, or null when none is recorded.
		 */
		public function saved_seq( string $room ): ?int {
			$saved = $this->storage->get_room_meta( $room, self::SAVED_META_KEY );
			if ( is_int( $saved ) && $saved >= 0 ) {
				return $saved;
			}

			return null;
		}

		/**
		 * Remembers the position of an edit that was stored while the
		 * record was turned off. The caller holds the room lock.
		 *
		 * The stored edits still name their senders. Without this mark, a
		 * room whose record is turned on again would credit them.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @param int    $seq  The room's position after the edit.
		 * @return void
		 */
		public function mark_unrecorded( string $room, int $seq ): void {
			if ( method_exists( $this->storage, 'set_room_meta' ) ) {
				$this->storage->set_room_meta( $room, self::UNRECORDED_META_KEY, $seq );
			}
		}

		/**
		 * The position of the newest edit that was stored while the
		 * record was turned off.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @return int|null The position, or null when the record was
		 *                  never turned off for this room.
		 */
		private function unrecorded_seq( string $room ): ?int {
			$seq = $this->storage->get_room_meta( $room, self::UNRECORDED_META_KEY );
			if ( is_int( $seq ) && $seq >= 0 ) {
				return $seq;
			}

			return null;
		}

		/**
		 * Stores the record a new room starts with. The room starts from
		 * the saved post, so its start is a saved position.
		 *
		 * @since n.e.x.t
		 *
		 * @param string     $room    Room identifier.
		 * @param array      $genesis The document the room starts with.
		 * @param array|null $record  The record of the revision the room
		 *                            starts from, as a working record, or
		 *                            null when there is none: every text
		 *                            is then by "unknown".
		 */
		public function start( string $room, array $genesis, ?array $record ): void {
			if ( null === $record ) {
				$record = WP_Intent_Log_Authorship::from_document( $genesis );
			}
			$this->store( $room, 0, $record );
			$this->storage->set_room_meta( $room, self::SAVED_META_KEY, 0 );
		}

		/**
		 * The records at positions of a loaded room, each with the
		 * document it describes. Nothing is written.
		 *
		 * A record that does not fit its document is repaired: the blocks
		 * that do not fit start over as unknown, with a mark, and the
		 * `wp_rtc_authorship_lost` action says so.
		 *
		 * When the record was turned off for a while, nothing is known up
		 * to the newest edit of that time: the record at such a position
		 * is "all unknown", and what is known starts again after it.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room    Room identifier.
		 * @param array  $state   Room state, from the engine's load_room().
		 * @param int[]  $targets Positions.
		 * @return array<int, array{record: array, doc: array}> One entry
		 *               per position that is inside the room's history.
		 */
		public function at( string $room, array $state, array $targets ): array {
			$base_seq = (int) $state['base_seq'];
			$log      = $state['log'];
			$head_seq = $base_seq + count( $log );
			$stops    = array();
			foreach ( $targets as $target ) {
				if ( $target >= $base_seq && $target <= $head_seq ) {
					$stops[ $target ] = true;
				}
			}
			if ( array() === $stops ) {
				return array();
			}

			// The clean-up point is a stop of its own.
			$saved_seq = $this->saved_seq( $room );
			$wanted    = $stops;
			if ( null !== $saved_seq && $saved_seq >= $base_seq && $saved_seq <= max( array_keys( $stops ) ) ) {
				$stops[ $saved_seq ] = true;
			}
			// So is the newest edit that was stored with the record off.
			$unrecorded_seq = $this->unrecorded_seq( $room );
			if ( null !== $unrecorded_seq && $unrecorded_seq >= $base_seq && $unrecorded_seq <= max( array_keys( $stops ) ) ) {
				$stops[ $unrecorded_seq ] = true;
			}
			ksort( $stops, SORT_NUMERIC );

			$at     = $base_seq;
			$doc    = $state['genesis'];
			$record = $this->start_record( $room, $doc, $base_seq );

			$found = array();
			foreach ( array_keys( $stops ) as $stop ) {
				$next   = WP_Intent_Log_Authorship::replay( $record, $doc, array_slice( $log, $at - $base_seq, $stop - $at ) );
				$record = $next['record'];
				$doc    = $next['doc'];
				$at     = $stop;

				if ( null !== $unrecorded_seq && $stop <= $unrecorded_seq ) {
					$record = WP_Intent_Log_Authorship::from_document( $doc );
				}
				if ( $stop === $saved_seq ) {
					$record = WP_Intent_Log_Authorship::clean( $record );
				}
				if ( isset( $wanted[ $stop ] ) ) {
					$record         = $this->repaired( $room, $record, $doc, $stop );
					$found[ $stop ] = array(
						'record' => $record,
						'doc'    => $doc,
					);
				}
			}

			return $found;
		}

		/**
		 * Stores the record for the position where the room's history
		 * will start after a checkpoint. Call it before the rows below
		 * that position are trimmed.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room     Room identifier.
		 * @param array  $state    Room state, as it was loaded.
		 * @param int    $kept_seq The position the history will start at.
		 * @return bool Whether the record is stored.
		 */
		public function checkpoint( string $room, array $state, int $kept_seq ): bool {
			$found = $this->at( $room, $state, array( $kept_seq ) );
			if ( ! isset( $found[ $kept_seq ] ) ) {
				return false;
			}

			return $this->store( $room, $kept_seq, $found[ $kept_seq ]['record'] );
		}

		/**
		 * Works out the revision record for a save. Nothing is written.
		 *
		 * The saved content is compared with the room at a few positions:
		 *
		 * 1. The position the saver's tab named, plus the saver's own rows
		 *    that follow it.
		 * 2. The position the tab named.
		 * 3. The position of the save before.
		 * 4. The newest position.
		 *
		 * The first position where the room equals the saved content is
		 * used. When none does, the position with the smallest difference
		 * is used, and the difference is credited to the saver. So a
		 * named position is a hint and no more: naming an old position
		 * cannot turn other people's text into the saver's.
		 *
		 * The blocks are compared first. Between positions whose blocks
		 * differ from the saved content by the same amount, the one with
		 * fewer differing post fields (the title, the excerpt) is used. A
		 * title that someone changed in the room is then not credited to
		 * a saver who only saved it. `exact` is about the blocks alone.
		 *
		 * @since n.e.x.t
		 *
		 * @param string   $room      Room identifier.
		 * @param array    $state     Room state, from load_room().
		 * @param int|null $named_seq The position the saver named, or null.
		 * @param array    $specs     The saved blocks.
		 * @param array    $props     Saved post fields: name => value.
		 * @param int      $user_id   The user who saved.
		 * @return array{seq: int, record: array}|null The position that
		 *               was used and the revision record, or null when the
		 *               room has no history to compare with.
		 */
		public function for_save( string $room, array $state, ?int $named_seq, array $specs, array $props, int $user_id ): ?array {
			$base_seq  = (int) $state['base_seq'];
			$head_seq  = $base_seq + count( $state['log'] );
			$saved_seq = $this->saved_seq( $room );

			$candidates = array();
			if ( null !== $named_seq && $named_seq >= $base_seq && $named_seq <= $head_seq ) {
				$own_end = $named_seq;
				while (
					$own_end < $head_seq &&
					WP_Intent_Log_Authorship::user_of( $state['log'][ $own_end - $base_seq ]['authorTabId'] ?? null ) === $user_id
				) {
					++$own_end;
				}
				$candidates[] = $own_end;
				$candidates[] = $named_seq;
			}
			if ( null !== $saved_seq ) {
				$candidates[] = $saved_seq;
			}
			$candidates[] = $head_seq;

			$found = $this->at( $room, $state, $candidates );
			$seq   = null;
			$best  = null;
			foreach ( array_unique( $candidates ) as $candidate ) {
				if ( ! isset( $found[ $candidate ] ) ) {
					continue;
				}
				$result = WP_Intent_Log_Authorship::credit_difference( $found[ $candidate ]['record'], $found[ $candidate ]['doc'], $specs, $props, $user_id );
				if (
					null === $best ||
					$result['size'] < $best['size'] ||
					( $result['size'] === $best['size'] && $result['fields'] < $best['fields'] )
				) {
					$seq  = $candidate;
					$best = $result;
				}
				if ( 0 === $best['size'] && 0 === $best['fields'] ) {
					break;
				}
			}
			if ( null === $seq || null === $best ) {
				return null;
			}
			$record = $best['record'];

			// The record must describe the saved content. A block where
			// it does not starts over as unknown.
			$saved_doc = WP_Intent_Log_Document::create_document( $specs );
			$problems  = WP_Intent_Log_Authorship::problems( WP_Intent_Log_Authorship::main_only( $record ), $saved_doc );
			if ( array() !== $problems ) {
				$record = WP_Intent_Log_Authorship::repair( $record, $saved_doc, $problems, $seq );
				self::report_lost( $room, $problems, $seq );
			}

			$head = array(
				'seq'   => $seq,
				// The newest position of the room at the save. A `seq`
				// far behind it means the saved content was old.
				'head'  => $head_seq,
				'exact' => 0 === $best['size'],
			);
			if ( null !== $saved_seq && $seq < $saved_seq ) {
				// Behind the save before: what was added and removed
				// since that save cannot be told from this position.
				$record          = WP_Intent_Log_Authorship::clean( $record );
				$head['changes'] = false;
			}

			return array(
				'seq'    => $seq,
				'record' => WP_Intent_Log_Authorship::to_revision_record( $record, $head ),
			);
		}

		/**
		 * Remembers the position of a save that made a revision. The
		 * caller holds the room lock.
		 *
		 * The position is not stored when the room's history has moved on
		 * past it in the meantime: the stored record was then cleaned up
		 * at the save before, and the two must stay in step.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @param int    $seq  The position of the save.
		 * @return bool Whether the position is stored.
		 */
		public function mark_saved( string $room, int $seq ): bool {
			$meta = $this->storage->get_room_meta( $room, self::META_KEY );
			if ( is_array( $meta ) && is_int( $meta['seq'] ?? null ) && $meta['seq'] > $seq ) {
				return false;
			}

			return (bool) $this->storage->set_room_meta( $room, self::SAVED_META_KEY, $seq );
		}

		/**
		 * The record at the position where the room's history starts.
		 *
		 * - The stored record, when it is the one for that position.
		 * - "All unknown" when the room has no stored record at all: it
		 *   is older than the feature, or it was never recorded.
		 * - "All unknown" with a mark on every block (`lostAt`) when a
		 *   record is stored but cannot be used: it is for another
		 *   position, or it cannot be read. Something was known and is
		 *   lost.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room Room identifier.
		 * @param array  $doc  The document at that position.
		 * @param int    $seq  The position where the history starts.
		 * @return array The working record.
		 */
		private function start_record( string $room, array $doc, int $seq ): array {
			$meta = $this->storage->get_room_meta( $room, self::META_KEY );
			if ( null === $meta ) {
				return WP_Intent_Log_Authorship::from_document( $doc );
			}
			if ( is_array( $meta ) && ( $meta['seq'] ?? null ) === $seq && WP_Intent_Log_Authorship::is_valid( $meta['record'] ?? null ) ) {
				return $meta['record'];
			}

			return $this->repaired( $room, WP_Intent_Log_Authorship::create(), $doc, $seq );
		}

		/**
		 * Stores the record for the position where the history starts.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room   Room identifier.
		 * @param int    $seq    The position.
		 * @param array  $record The working record.
		 * @return bool Whether the record is stored.
		 */
		private function store( string $room, int $seq, array $record ): bool {
			$stored = (bool) $this->storage->set_room_meta(
				$room,
				self::META_KEY,
				array(
					'seq'    => $seq,
					'record' => $record,
				)
			);
			if ( ! $stored ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: the authorship record of {$room} at seq {$seq} could not be stored" );
			}

			return $stored;
		}

		/**
		 * A record that fits its document: the record as it is, or with
		 * the blocks that do not fit started over as unknown.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $room   Room identifier.
		 * @param array  $record The record.
		 * @param array  $doc    The document it should describe.
		 * @param int    $seq    The position of the document.
		 * @return array The record.
		 */
		private function repaired( string $room, array $record, array $doc, int $seq ): array {
			$problems = WP_Intent_Log_Authorship::problems( $record, $doc );
			if ( array() === $problems ) {
				return $record;
			}
			self::report_lost( $room, $problems, $seq );

			return WP_Intent_Log_Authorship::repair( $record, $doc, $problems, $seq );
		}

		/**
		 * Says that the record lost track of some blocks.
		 *
		 * @since n.e.x.t
		 *
		 * @param string                $room     Room identifier.
		 * @param array<string, string> $problems What is wrong, by block id.
		 * @param int                   $seq      The position.
		 */
		private static function report_lost( string $room, array $problems, int $seq ): void {
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
			do_action( 'qm/debug', "wp-rtc: the authorship record of {$room} lost track of " . count( $problems ) . " block(s) at seq {$seq}; they start over as unknown (" . reset( $problems ) . ')' );

			/**
			 * Fires when the record of who wrote what did not fit the
			 * document, and the blocks it did not fit were started over
			 * as "unknown". Those blocks carry `lostAt` in the record.
			 *
			 * The record is worked out again each time it is read, so
			 * this can fire more than once for one loss, until the next
			 * checkpoint stores the repaired record.
			 *
			 * @since n.e.x.t
			 *
			 * @param string                $room     Room identifier.
			 * @param array<string, string> $problems What was wrong, by block id.
			 * @param int                   $seq      The room position.
			 */
			do_action( 'wp_rtc_authorship_lost', $room, $problems, $seq );
		}
	}
}
