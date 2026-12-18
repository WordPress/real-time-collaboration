<?php
/**
 * WP_Intent_Log_Authorship class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Authorship' ) ) {

	/**
	 * Who wrote what in a room's document.
	 *
	 * The record follows the document edit by edit. It only reads edits
	 * the engine applied, and it has no JavaScript twin, like
	 * WP_Intent_Log_Document_Diff. Every method is static and returns a
	 * new record. The format is described in `docs/attribution.md`.
	 *
	 * A run is a stretch of text by one person. Lengths count UTF-16
	 * units, the same as the engine.
	 *
	 *     // User 12 wrote the paragraph. Since the last save, user 7
	 *     // added 6 units and removed 4 units that user 12 had written.
	 *     array(
	 *         array( 'len' => 10, 'by' => 12 ),
	 *         array( 'len' => 6, 'by' => 7, 'new' => true ),
	 *         array( 'len' => 4, 'by' => 12, 'gone' => 7 ),
	 *         array( 'len' => 3, 'by' => 12 ),
	 *     )
	 *
	 * The keys of a run:
	 *
	 * - `len`: how many units.
	 * - `by`: the user who wrote it. 0 means unknown.
	 * - `via`: the user who accepted it in review. Only on accepted text.
	 * - `new`: it was added since the last saved revision.
	 * - `gone`: the user who removed it since the last saved revision.
	 *   The text is no longer in the document, so a `gone` run has no
	 *   width: positions count the other runs only.
	 *
	 * A removed run stays until the next save, so that the next revision
	 * can say who removed what. Text that is added and removed between two
	 * saves leaves no trace.
	 *
	 * @since n.e.x.t
	 * @access private
	 */
	class WP_Intent_Log_Authorship {
		/**
		 * The version of the record format.
		 *
		 * @since n.e.x.t
		 * @var int
		 */
		const VERSION = 1;

		/**
		 * An empty working record.
		 *
		 * @since n.e.x.t
		 *
		 * @return array The record.
		 */
		public static function create(): array {
			return array(
				'v'             => self::VERSION,
				'blocks'        => array(),
				'props'         => array(),
				'removedBlocks' => array(),
			);
		}

		/**
		 * The record of a document nobody is known to have written: every
		 * block and every text is by user 0.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $doc Engine document.
		 * @return array The record.
		 */
		public static function from_document( array $doc ): array {
			$record = self::create();
			$blocks = array();
			if ( is_array( $doc['root'] ?? null ) ) {
				$blocks = $doc['root'];
			}
			self::add_blocks( $record, $blocks, array( 'by' => 0 ) );

			return $record;
		}

		/**
		 * The user inside the id the server stamps on an edit.
		 *
		 *     WP_Intent_Log_Authorship::user_of( 'u7c1234' ); // 7
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $author_tab_id An edit's `authorTabId`.
		 * @return int The user id, or 0 when the id cannot be read.
		 */
		public static function user_of( $author_tab_id ): int {
			if ( is_string( $author_tab_id ) && 1 === preg_match( '/^u(\d+)c\d+$/', $author_tab_id, $matches ) ) {
				return (int) $matches[1];
			}

			return 0;
		}

		/**
		 * The record after a list of stored edits, and the document after
		 * them. An edit the log holds but the engine threw away is skipped.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record before the edits.
		 * @param array $doc    The document before the edits.
		 * @param array $log    The edits, in stored order.
		 * @return array{record: array, doc: array} The record and the
		 *               document after the edits.
		 */
		public static function replay( array $record, array $doc, array $log ): array {
			foreach ( $log as $intent ) {
				$result = WP_Intent_Log_Document::apply_intent( $doc, $intent );
				if ( 'applied' === $result['verdict']['status'] ) {
					$record = self::apply_intent( $record, $doc, $intent );
				}
				$doc = $result['doc'];
			}

			return array(
				'record' => $record,
				'doc'    => $doc,
			);
		}

		/**
		 * The record after one edit that the engine applied.
		 *
		 * The sender is read from the edit's `authorTabId`. An edit that
		 * carries `creditTo` (an accepted review item, stamped by the
		 * server) is credited to that user, with the sender as `via`.
		 * A removal is always the sender's.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record before the edit.
		 * @param array $doc    The document before the edit.
		 * @param array $intent The edit, as stored.
		 * @return array The record after the edit.
		 */
		public static function apply_intent( array $record, array $doc, array $intent ): array {
			if ( isset( $intent['payloadParts'] ) ) {
				// One part at a time. Each part touches its own block.
				foreach ( WP_Intent_Log_Document::payload_part_intents( $intent ) as $part ) {
					$record = self::apply_intent( $record, $doc, $part );
					$result = WP_Intent_Log_Document::apply_intent( $doc, $part );
					$doc    = $result['doc'];
				}

				return $record;
			}

			$user   = self::user_of( $intent['authorTabId'] ?? null );
			$credit = $intent['creditTo'] ?? null;
			$mark   = array( 'by' => $user );
			if ( is_int( $credit ) && $credit > 0 && $credit !== $user ) {
				$mark = array(
					'by'  => $credit,
					'via' => $user,
				);
			}
			$mark['new'] = true;

			$payload = $intent['payload'];
			$type    = $intent['type'] ?? '';

			if ( 'set_property' === $type ) {
				$record['props'][ (string) $payload['name'] ] = $mark;

				return $record;
			}

			if ( 'insert_block' === $type ) {
				self::add_blocks( $record, array( WP_Intent_Log_Document::make_block( $payload['block'] ) ), $mark );

				return $record;
			}

			if ( 'merge_blocks' === $type ) {
				return self::merge_blocks( $record, (string) $payload['survivorId'], (string) $payload['absorbedId'], (string) $payload['field'], $user );
			}

			$id = (string) ( $payload['syncId'] ?? '' );
			if ( ! isset( $record['blocks'][ $id ] ) ) {
				// The record lost track of this block. check() reports it.
				return $record;
			}

			switch ( $type ) {
				case 'edit_text':
					$field = (string) $payload['field'];
					$runs  = $record['blocks'][ $id ]['fields'][ $field ] ?? array();

					$record['blocks'][ $id ]['fields'][ $field ] = self::edit_runs( $runs, $payload['ops'], $mark, $user );
					break;

				case 'set_text':
					$field  = (string) $payload['field'];
					$runs   = self::remove_all( $record['blocks'][ $id ]['fields'][ $field ] ?? array(), $user );
					$length = WP_Intent_Log_Text_Ops::text_length( (string) $payload['newText'] );
					if ( $length > 0 ) {
						$runs[] = array_merge( array( 'len' => $length ), $mark );
					}

					$record['blocks'][ $id ]['fields'][ $field ] = self::normalize( $runs );
					break;

				case 'split_block':
					$record = self::split_block( $record, $doc, $payload, $mark );
					break;

				case 'remove_block':
					$block = WP_Intent_Log_Document::get_block( $doc, $id );
					if ( null !== $block ) {
						self::remove_blocks( $record, array( $block ), $user );
					}
					break;

				case 'set_attr':
				case 'remove_attr':
					$key = (string) $payload['key'];
					// A key that starts with "_" is the engine's own
					// bookkeeping, not a setting a person chose.
					if ( '' === $key || '_' === $key[0] ) {
						break;
					}
					$attr_mark = $mark;
					if ( 'remove_attr' === $type ) {
						$attr_mark['removed'] = true;
					}
					$record['blocks'][ $id ]['attrs'][ $key ] = $attr_mark;
					break;

				case 'transform_block':
					$record['blocks'][ $id ]['typeBy']  = $mark['by'];
					$record['blocks'][ $id ]['typeNew'] = true;
					break;

				case 'move_block':
					$record['blocks'][ $id ]['movedBy']  = $mark['by'];
					$record['blocks'][ $id ]['movedNew'] = true;
					break;
			}

			return $record;
		}

		/**
		 * The record at a saved position: removed text and removed blocks
		 * are forgotten, and nothing is marked as added any more.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @return array The record after the clean-up.
		 */
		public static function clean( array $record ): array {
			$clean = self::create();

			foreach ( self::map_of( $record['blocks'] ?? null ) as $id => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				unset( $block['new'], $block['typeNew'], $block['movedNew'] );

				$fields = array();
				foreach ( self::map_of( $block['fields'] ?? null ) as $name => $runs ) {
					$kept = array();
					foreach ( self::map_of( $runs ) as $run ) {
						if ( ! is_array( $run ) || isset( $run['gone'] ) ) {
							continue;
						}
						unset( $run['new'] );
						$kept[] = $run;
					}
					$fields[ $name ] = self::normalize( $kept );
				}
				$block['fields'] = $fields;

				$attrs = array();
				foreach ( self::map_of( $block['attrs'] ?? null ) as $key => $mark ) {
					if ( ! is_array( $mark ) || ! empty( $mark['removed'] ) ) {
						continue;
					}
					unset( $mark['new'] );
					$attrs[ $key ] = $mark;
				}
				unset( $block['attrs'] );
				if ( array() !== $attrs ) {
					$block['attrs'] = $attrs;
				}

				$clean['blocks'][ $id ] = $block;
			}

			foreach ( self::map_of( $record['props'] ?? null ) as $name => $mark ) {
				if ( ! is_array( $mark ) ) {
					continue;
				}
				unset( $mark['new'] );
				$clean['props'][ $name ] = $mark;
			}

			return $clean;
		}

		/**
		 * The check that keeps the record honest: every block of the
		 * document is in the record, no other block is, and the runs of
		 * each field add up to the length of its text.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @param array $doc    The document the record should describe.
		 * @return string|null What is wrong, or null when nothing is.
		 */
		public static function check( array $record, array $doc ): ?string {
			$seen    = array();
			$blocks  = is_array( $doc['root'] ?? null ) ? $doc['root'] : array();
			$problem = self::check_blocks( $record, $blocks, $seen );
			if ( null !== $problem ) {
				return $problem;
			}

			foreach ( array_keys( self::map_of( $record['blocks'] ?? null ) ) as $id ) {
				if ( ! isset( $seen[ (string) $id ] ) ) {
					return "block {$id} is in the record and not in the document";
				}
			}

			return null;
		}

		/**
		 * The record with the difference between the document and a saved
		 * block list credited to one user. Blocks are matched by their id.
		 *
		 * Three kinds of difference are not credited, because saved block
		 * markup cannot tell them from no change at all: a setting the
		 * markup leaves out (it can be a default value), the engine's own
		 * bookkeeping settings, and a change of formats only.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record that describes `$doc`.
		 * @param array $doc    Engine document.
		 * @param array $specs  The saved blocks, from
		 *                      WP_Intent_Log_Engine::blocks_to_specs().
		 * @param int   $user   The user who saved.
		 * @return array{record: array, doc: array, changes: int} The record
		 *               and the document after the difference, and how
		 *               many differences were credited.
		 */
		public static function credit_difference( array $record, array $doc, array $specs, int $user ): array {
			$log = array();
			foreach ( WP_Intent_Log_Document_Diff::to_intents( $doc, $specs ) as $intent ) {
				if ( 'remove_attr' === $intent['type'] ) {
					continue;
				}
				if ( 'set_attr' === $intent['type'] && '_' === substr( (string) $intent['payload']['key'], 0, 1 ) ) {
					continue;
				}
				if ( 'edit_text' === $intent['type'] && ! self::changes_text( $intent['payload']['ops'] ) ) {
					continue;
				}
				$intent['authorTabId'] = 'u' . $user . 'c0';
				$log[]                 = $intent;
			}

			$result            = self::replay( $record, $doc, $log );
			$result['changes'] = count( $log );

			return $result;
		}

		/**
		 * Whether a record describes a saved block list: the same blocks,
		 * and for each one runs that add up to the length of its text.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @param array $specs  The saved blocks, from
		 *                      WP_Intent_Log_Engine::blocks_to_specs().
		 * @return string|null What is wrong, or null when the record fits.
		 */
		public static function check_saved_blocks( array $record, array $specs ): ?string {
			$lengths = array();
			self::saved_lengths( $lengths, $specs );

			$blocks = self::map_of( $record['blocks'] ?? null );
			foreach ( $lengths as $id => $length ) {
				if ( ! isset( $blocks[ $id ] ) ) {
					return "block {$id} is in the saved content and not in the record";
				}
				$runs = self::living_length( self::map_of( $blocks[ $id ]['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ] ?? null ) );
				if ( $runs !== $length ) {
					return "block {$id}: the runs add up to {$runs} and the saved text is {$length} long";
				}
			}
			foreach ( array_keys( $blocks ) as $id ) {
				if ( ! isset( $lengths[ (string) $id ] ) ) {
					return "block {$id} is in the record and not in the saved content";
				}
			}

			return null;
		}

		/**
		 * The record that is saved with a revision, made from a working
		 * record.
		 *
		 * The removed runs are taken out of the fields and listed under
		 * `removed`, each with its place in the revision's text. The
		 * removed text itself is not stored: it is in the revision before,
		 * in the block with the same id.
		 *
		 *     // User 7 removed 4 units that user 12 wrote. They sat at
		 *     // position 16 of the text as it is in this revision.
		 *     array( 'block' => 'b1', 'field' => 'content', 'at' => 16, 'len' => 4, 'wroteBy' => 12, 'by' => 7 )
		 *
		 *     // User 7 removed a whole block that user 12 added.
		 *     array( 'block' => 'b9', 'whole' => true, 'addedBy' => 12, 'by' => 7 )
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The working record.
		 * @param array $head   What to say about the save: `seq`, `exact`,
		 *                      and any other key the caller adds.
		 * @return array The revision record.
		 */
		public static function to_revision_record( array $record, array $head ): array {
			$revision = array_merge( array( 'v' => self::VERSION ), $head );
			$blocks   = array();
			$removed  = array();

			foreach ( self::map_of( $record['blocks'] ?? null ) as $id => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$fields = array();
				foreach ( self::map_of( $block['fields'] ?? null ) as $name => $runs ) {
					$living = array();
					$at     = 0;
					foreach ( self::map_of( $runs ) as $run ) {
						if ( ! isset( $run['gone'] ) ) {
							$living[] = $run;
							$at      += (int) $run['len'];
							continue;
						}
						$removed[] = array(
							'block'   => (string) $id,
							'field'   => (string) $name,
							'at'      => $at,
							'len'     => (int) $run['len'],
							'wroteBy' => (int) $run['by'],
							'by'      => (int) $run['gone'],
						);
					}
					$fields[ $name ] = self::normalize( $living );
				}
				$block['fields'] = $fields;
				$blocks[ $id ]   = $block;
			}

			foreach ( self::map_of( $record['removedBlocks'] ?? null ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$item = array(
					'block'   => (string) ( $entry['id'] ?? '' ),
					'whole'   => true,
					'addedBy' => (int) ( $entry['addedBy'] ?? 0 ),
					'by'      => (int) ( $entry['by'] ?? 0 ),
				);
				if ( isset( $entry['mergedInto'] ) ) {
					$item['mergedInto'] = (string) $entry['mergedInto'];
				}
				$removed[] = $item;
			}

			$revision['blocks']  = $blocks;
			$revision['props']   = self::map_of( $record['props'] ?? null );
			$revision['removed'] = $removed;

			return $revision;
		}

		/**
		 * The working record a room starts with, made from the record of
		 * the revision the room starts from. Nothing in it is marked as
		 * added or removed: the room begins at that save.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $revision A revision record.
		 * @return array The working record.
		 */
		public static function from_revision_record( array $revision ): array {
			$record           = self::create();
			$record['blocks'] = self::map_of( $revision['blocks'] ?? null );
			$record['props']  = self::map_of( $revision['props'] ?? null );

			return self::clean( $record );
		}

		/**
		 * The working record for a room that starts from saved content,
		 * made from a revision record, or null when the record does not
		 * describe that content.
		 *
		 * Saved block markup gives a block one text, its main one. A text
		 * the record knows under another name (a caption typed in an
		 * earlier session, for example) is part of that main text in a
		 * new room, so its runs are left out.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $revision A revision record.
		 * @param array $doc      The document the room starts with.
		 * @return array|null The working record, or null when the blocks
		 *                    or the lengths do not match.
		 */
		public static function for_new_room( array $revision, array $doc ): ?array {
			$record = self::from_revision_record( $revision );
			foreach ( $record['blocks'] as $id => $block ) {
				$main = array();
				if ( is_array( $block['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ] ?? null ) ) {
					$main = $block['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ];
				}
				$record['blocks'][ $id ]['fields'] = array( WP_Intent_Log_Document::DEFAULT_FIELD => $main );
			}
			if ( null !== self::check( $record, $doc ) ) {
				return null;
			}

			return $record;
		}

		/**
		 * How many units of a run list are in the document.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs Runs.
		 * @return int The length without the removed runs.
		 */
		public static function living_length( array $runs ): int {
			$length = 0;
			foreach ( $runs as $run ) {
				if ( is_array( $run ) && ! isset( $run['gone'] ) ) {
					$length += (int) ( $run['len'] ?? 0 );
				}
			}

			return $length;
		}

		/**
		 * A value as an array, or an empty array when it is not one.
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $value A value read from a stored record.
		 * @return array The array.
		 */
		private static function map_of( $value ): array {
			if ( is_array( $value ) ) {
				return $value;
			}

			return array();
		}

		/**
		 * Adds blocks and the blocks inside them to a record. Each text
		 * field becomes one run.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record (by reference).
		 * @param array $blocks Engine blocks.
		 * @param array $mark   Who the blocks are by: `by`, and where they
		 *                      apply `via` and `new`.
		 */
		private static function add_blocks( array &$record, array $blocks, array $mark ): void {
			foreach ( $blocks as $block ) {
				$entry           = $mark;
				$entry['fields'] = array();
				foreach ( $block['fields'] as $name => $field ) {
					$length = WP_Intent_Log_Text_Ops::text_length( (string) ( $field['text'] ?? '' ) );
					$runs   = array();
					if ( $length > 0 ) {
						$runs[] = array_merge( array( 'len' => $length ), $mark );
					}
					$entry['fields'][ $name ] = $runs;
				}
				$record['blocks'][ $block['syncId'] ] = $entry;
				self::add_blocks( $record, $block['children'], $mark );
			}
		}

		/**
		 * Takes blocks and the blocks inside them out of a record. A block
		 * added since the last save leaves no trace. Any other block is
		 * remembered as removed until the next save.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record (by reference).
		 * @param array $blocks Engine blocks, as they were in the document.
		 * @param int   $user   The user who removed them.
		 */
		private static function remove_blocks( array &$record, array $blocks, int $user ): void {
			foreach ( $blocks as $block ) {
				$id = $block['syncId'];
				if ( isset( $record['blocks'][ $id ] ) ) {
					if ( empty( $record['blocks'][ $id ]['new'] ) ) {
						$record['removedBlocks'][] = array(
							'id'      => (string) $id,
							'by'      => $user,
							'addedBy' => (int) ( $record['blocks'][ $id ]['by'] ?? 0 ),
						);
					}
					unset( $record['blocks'][ $id ] );
				}
				self::remove_blocks( $record, $block['children'], $user );
			}
		}

		/**
		 * The record after a split: the runs after the cut move to the new
		 * block, which is by the sender. The new block starts with the
		 * settings of the block it was cut from, as it does in the
		 * document.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record  The record.
		 * @param array $doc     The document before the split.
		 * @param array $payload The split's payload.
		 * @param array $mark    Who the new block is by.
		 * @return array The record after the split.
		 */
		private static function split_block( array $record, array $doc, array $payload, array $mark ): array {
			$id     = (string) $payload['syncId'];
			$new_id = (string) $payload['newSyncId'];
			$field  = (string) $payload['field'];
			$block  = WP_Intent_Log_Document::get_block( $doc, $id );
			$text   = '';
			if ( null !== $block ) {
				$text = (string) ( $block['fields'][ $field ]['text'] ?? '' );
			}
			$offset = min( (int) $payload['offset'], WP_Intent_Log_Text_Ops::text_length( $text ) );

			$parts = self::cut_runs( $record['blocks'][ $id ]['fields'][ $field ] ?? array(), $offset );

			$record['blocks'][ $id ]['fields'][ $field ] = $parts[0];

			$entry           = $mark;
			$entry['fields'] = array( $field => $parts[1] );
			if ( ! isset( $entry['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ] ) ) {
				$entry['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ] = array();
			}
			if ( ! empty( $record['blocks'][ $id ]['attrs'] ) ) {
				$entry['attrs'] = $record['blocks'][ $id ]['attrs'];
			}
			$record['blocks'][ $new_id ] = $entry;

			return $record;
		}

		/**
		 * The record after a merge: the absorbed block's runs are added to
		 * the end of the survivor's. The absorbed block itself is gone.
		 * Unless it was added since the last save, it is remembered as
		 * removed, with the block its text went to (`mergedInto`).
		 *
		 * @since n.e.x.t
		 *
		 * @param array  $record      The record.
		 * @param string $survivor_id The block that stays.
		 * @param string $absorbed_id The block that is joined onto it.
		 * @param string $field       The field that is joined.
		 * @param int    $user        The user who merged.
		 * @return array The record after the merge.
		 */
		private static function merge_blocks( array $record, string $survivor_id, string $absorbed_id, string $field, int $user ): array {
			if ( ! isset( $record['blocks'][ $survivor_id ], $record['blocks'][ $absorbed_id ] ) ) {
				return $record;
			}
			$absorbed = $record['blocks'][ $absorbed_id ];

			$record['blocks'][ $survivor_id ]['fields'][ $field ] = self::normalize(
				array_merge(
					$record['blocks'][ $survivor_id ]['fields'][ $field ] ?? array(),
					$absorbed['fields'][ $field ] ?? array()
				)
			);

			if ( empty( $absorbed['new'] ) ) {
				$record['removedBlocks'][] = array(
					'id'         => $absorbed_id,
					'by'         => $user,
					'addedBy'    => (int) ( $absorbed['by'] ?? 0 ),
					'mergedInto' => $survivor_id,
				);
			}
			unset( $record['blocks'][ $absorbed_id ] );

			return $record;
		}

		/**
		 * The runs of a field after a text edit.
		 *
		 * - An insert is a new run by the sender.
		 * - A delete drops text that was added since the last save, and
		 *   marks any other text as removed by the sender.
		 * - A keep changes nothing. A format change does not change who
		 *   wrote the text.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs The runs before the edit.
		 * @param array $ops  The edit's steps.
		 * @param array $mark Who inserted text is by.
		 * @param int   $user The user who removes text.
		 * @return array The runs after the edit.
		 */
		private static function edit_runs( array $runs, array $ops, array $mark, int $user ): array {
			$runs   = array_values( $runs );
			$count  = count( $runs );
			$out    = array();
			$index  = 0;
			$offset = 0;

			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					$length = WP_Intent_Log_Text_Ops::text_length( (string) $op['insert'] );
					if ( $length > 0 ) {
						$out[] = array_merge( array( 'len' => $length ), $mark );
					}
					continue;
				}

				$is_delete = array_key_exists( 'delete', $op );
				$left      = 0;
				if ( $is_delete ) {
					$left = (int) $op['delete'];
				} elseif ( array_key_exists( 'retain', $op ) ) {
					$left = (int) $op['retain'];
				}

				while ( $left > 0 && $index < $count ) {
					$run = $runs[ $index ];
					if ( isset( $run['gone'] ) ) {
						$out[] = $run;
						++$index;
						continue;
					}
					$use          = min( (int) $run['len'] - $offset, $left );
					$piece        = $run;
					$piece['len'] = $use;
					if ( ! $is_delete ) {
						$out[] = $piece;
					} elseif ( empty( $piece['new'] ) ) {
						$piece['gone'] = $user;
						$out[]         = $piece;
					}
					$left   -= $use;
					$offset += $use;
					if ( $offset >= (int) $run['len'] ) {
						++$index;
						$offset = 0;
					}
				}
			}

			// What the steps did not reach stays as it is.
			if ( $index < $count && $offset > 0 ) {
				$rest        = $runs[ $index ];
				$rest['len'] = (int) $rest['len'] - $offset;
				$out[]       = $rest;
				++$index;
			}
			for ( ; $index < $count; $index++ ) {
				$out[] = $runs[ $index ];
			}

			return self::normalize( $out );
		}

		/**
		 * Cuts a run list in two at a position. A removed run that sits
		 * exactly at the cut stays in the first part.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs   Runs.
		 * @param int   $offset The position, counted without removed runs.
		 * @return array{0: array, 1: array} The runs before the cut and
		 *               the runs after it.
		 */
		private static function cut_runs( array $runs, int $offset ): array {
			$head = array();
			$tail = array();
			$left = $offset;

			foreach ( array_values( $runs ) as $run ) {
				if ( array() !== $tail ) {
					$tail[] = $run;
					continue;
				}
				if ( isset( $run['gone'] ) ) {
					$head[] = $run;
					continue;
				}
				$length = (int) $run['len'];
				if ( $length <= $left ) {
					$head[] = $run;
					$left  -= $length;
					continue;
				}
				if ( $left > 0 ) {
					$first        = $run;
					$first['len'] = $left;
					$head[]       = $first;
					$run['len']   = $length - $left;
					$left         = 0;
				}
				$tail[] = $run;
			}

			return array( self::normalize( $head ), self::normalize( $tail ) );
		}

		/**
		 * The runs of a field after all of its text was removed.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs Runs.
		 * @param int   $user The user who removed the text.
		 * @return array The runs.
		 */
		private static function remove_all( array $runs, int $user ): array {
			$out = array();
			foreach ( $runs as $run ) {
				if ( isset( $run['gone'] ) ) {
					$out[] = $run;
					continue;
				}
				if ( ! empty( $run['new'] ) ) {
					continue;
				}
				$run['gone'] = $user;
				$out[]       = $run;
			}

			return $out;
		}

		/**
		 * A run list with no empty run, and with two runs next to each
		 * other that have the same keys joined into one.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs Runs.
		 * @return array The runs.
		 */
		private static function normalize( array $runs ): array {
			$out  = array();
			$last = -1;
			foreach ( $runs as $run ) {
				if ( ! is_array( $run ) || (int) ( $run['len'] ?? 0 ) <= 0 ) {
					continue;
				}
				if ( $last >= 0 ) {
					$a = $out[ $last ];
					$b = $run;
					unset( $a['len'], $b['len'] );
					// The same keys with the same values, in any order.
					if ( $a == $b ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares two arrays without their key order.
						$out[ $last ]['len'] += (int) $run['len'];
						continue;
					}
				}
				$out[] = $run;
				++$last;
			}

			return $out;
		}

		/**
		 * Whether the steps of a text edit add or remove text. Steps that
		 * only keep text change its formats and nothing else.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $ops Steps.
		 * @return bool Whether the text changes.
		 */
		private static function changes_text( array $ops ): bool {
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) || array_key_exists( 'delete', $op ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Checks a list of blocks, and the blocks inside them, against the
		 * record.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @param array $blocks Engine blocks.
		 * @param array $seen   The ids met so far (by reference).
		 * @return string|null What is wrong, or null.
		 */
		private static function check_blocks( array $record, array $blocks, array &$seen ): ?string {
			foreach ( $blocks as $block ) {
				$id          = (string) $block['syncId'];
				$seen[ $id ] = true;
				if ( ! is_array( $record['blocks'][ $id ] ?? null ) ) {
					return "block {$id} is in the document and not in the record";
				}
				$fields = self::map_of( $record['blocks'][ $id ]['fields'] ?? null );
				foreach ( $block['fields'] as $name => $field ) {
					$runs   = self::living_length( self::map_of( $fields[ $name ] ?? null ) );
					$length = WP_Intent_Log_Text_Ops::text_length( (string) ( $field['text'] ?? '' ) );
					if ( $runs !== $length ) {
						return "block {$id}, field {$name}: the runs add up to {$runs} and the text is {$length} long";
					}
				}
				foreach ( $fields as $name => $runs ) {
					if ( ! isset( $block['fields'][ $name ] ) && self::living_length( self::map_of( $runs ) ) > 0 ) {
						return "block {$id}, field {$name}: the record has text and the document has no such field";
					}
				}
				$problem = self::check_blocks( $record, $block['children'], $seen );
				if ( null !== $problem ) {
					return $problem;
				}
			}

			return null;
		}

		/**
		 * Lists the length of the main text of every saved block, by id.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $lengths The list, filled by reference.
		 * @param array $specs   Saved blocks.
		 */
		private static function saved_lengths( array &$lengths, array $specs ): void {
			foreach ( $specs as $spec ) {
				if ( ! is_array( $spec ) || ! is_string( $spec['syncId'] ?? null ) ) {
					continue;
				}
				$text = (string) ( $spec['fields'][ WP_Intent_Log_Document::DEFAULT_FIELD ]['text'] ?? '' );

				$lengths[ $spec['syncId'] ] = WP_Intent_Log_Text_Ops::text_length( $text );
				if ( is_array( $spec['children'] ?? null ) ) {
					self::saved_lengths( $lengths, $spec['children'] );
				}
			}
		}
	}
}
