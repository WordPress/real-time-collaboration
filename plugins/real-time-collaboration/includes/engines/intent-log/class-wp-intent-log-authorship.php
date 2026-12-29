<?php
/**
 * WP_Intent_Log_Authorship class
 *
 * @package WPRealTimeCollaboration
 */

use Automattic\Delta\Delta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Authorship' ) ) {

	/**
	 * Who wrote what in a room's document: the rules.
	 *
	 * The record follows the document edit by edit. It only reads edits
	 * the engine applied, and it has no JavaScript twin, like
	 * WP_Intent_Log_Document_Diff. Every method is static and returns a
	 * new record. The format is described in `docs/attribution.md`.
	 * WP_Intent_Log_Room_Authorship keeps the record of a room.
	 *
	 * A run is a stretch of text by one person. Lengths count UTF-16
	 * units, the same as the engine.
	 *
	 *     // User 12 wrote the paragraph. Since the last save, user 7
	 *     // removed 4 units that user 12 had written and added 6 units.
	 *     array(
	 *         array( 'len' => 10, 'by' => 12 ),
	 *         array( 'len' => 4, 'by' => 12, 'gone' => 7 ),
	 *         array( 'len' => 6, 'by' => 7, 'new' => true ),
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
	 * A record read from storage is checked once (is_valid(), unpack()).
	 * The other methods trust the shape of the record they are given.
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
				'v'       => self::VERSION,
				'blocks'  => array(),
				'props'   => array(),
				'removed' => array(),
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
			$record  = self::create();
			$unknown = array( 'by' => 0 );
			self::add_blocks( $record, $doc['root'] ?? array(), $unknown, self::writer( $unknown ) );

			return $record;
		}

		/**
		 * Whether a value read from storage is a working record of this
		 * version with the shape the other methods rely on.
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $record A value read from storage.
		 * @return bool Whether it is a usable working record.
		 */
		public static function is_valid( $record ): bool {
			if ( ! is_array( $record ) || self::VERSION !== ( $record['v'] ?? null ) ) {
				return false;
			}
			foreach ( array( 'blocks', 'props', 'removed' ) as $key ) {
				if ( ! is_array( $record[ $key ] ?? null ) || array_filter( $record[ $key ], 'is_array' ) !== $record[ $key ] ) {
					return false;
				}
			}
			foreach ( $record['blocks'] as $block ) {
				if ( ! is_array( $block['fields'] ?? null ) || ! is_array( $block['attrs'] ?? array() ) ) {
					return false;
				}
				foreach ( $block['fields'] as $runs ) {
					if ( ! is_array( $runs ) ) {
						return false;
					}
					foreach ( $runs as $run ) {
						if ( ! is_array( $run ) || ! is_int( $run['len'] ?? null ) || ! is_int( $run['by'] ?? null ) ) {
							return false;
						}
					}
				}
			}

			return true;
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
		 * The sender is read from the edit's `authorTabId`. A removal is
		 * always the sender's. An edit that carries `credit` (an accepted
		 * review item, stamped by the server) gives part of what it adds
		 * to the writer of that item, with the sender as `via`:
		 *
		 *     // The words "red cat" inside this edit's text are user
		 *     // 12's. The rest is the sender's.
		 *     array( 'by' => 12, 'texts' => array( 'red cat' ) )
		 *
		 *     // The block this edit adds, or the setting it changes, is
		 *     // user 12's.
		 *     array( 'by' => 12, 'whole' => true )
		 *
		 * Each text of the credit is given once per edit, also when the
		 * edit has several parts (`payloadParts`).
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record before the edit.
		 * @param array $doc    The document before the edit.
		 * @param array $intent The edit, as stored.
		 * @return array The record after the edit.
		 */
		public static function apply_intent( array $record, array $doc, array $intent ): array {
			// The writer's texts that no part of the edit has been
			// given yet.
			$texts  = array();
			$credit = $intent['credit'] ?? null;
			if ( is_array( $credit ) && is_array( $credit['texts'] ?? null ) ) {
				$texts = $credit['texts'];
			}

			// One part at a time. Each part touches its own block.
			foreach ( WP_Intent_Log_Document::payload_part_intents( $intent ) as $part ) {
				$record = self::apply_part( $record, $doc, $part, $texts );
				if ( isset( $intent['payloadParts'] ) ) {
					$result = WP_Intent_Log_Document::apply_intent( $doc, $part );
					$doc    = $result['doc'];
				}
			}

			return $record;
		}

		/**
		 * The record after one part of an edit. An edit that was not
		 * divided has one part: itself.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $record The record before the part.
		 * @param array    $doc    The document before the part.
		 * @param array    $intent The edit, with the part as its payload.
		 * @param string[] $texts  The texts of the edit's `credit` that
		 *                         are not given yet (by reference).
		 * @return array The record after the part.
		 */
		private static function apply_part( array $record, array $doc, array $intent, array &$texts ): array {
			$user = self::user_of( $intent['authorTabId'] ?? null );
			// What the sender adds. `$whole` is the mark of the edit
			// itself (a block added, a setting changed) and `$write`
			// gives the runs of a text the edit inserts.
			$mark  = array(
				'by'  => $user,
				'new' => true,
			);
			$whole = $mark;
			$write = self::writer( $mark );

			$credit = $intent['credit'] ?? null;
			if ( is_array( $credit ) && is_int( $credit['by'] ?? null ) && $credit['by'] > 0 && $credit['by'] !== $user ) {
				$credited = array(
					'by'  => $credit['by'],
					'via' => $user,
					'new' => true,
				);
				if ( ! empty( $credit['whole'] ) ) {
					$whole = $credited;
				}
				$write = static function ( string $text ) use ( $mark, $credited, &$texts ): array {
					return self::credited_runs( $text, $mark, $credited, $texts );
				};
			}

			$payload = $intent['payload'];
			$type    = $intent['type'] ?? '';

			if ( 'set_property' === $type ) {
				$name  = (string) $payload['name'];
				$props = $doc['props'] ?? array();
				// Setting a field to the value it has changes nothing.
				if ( ! array_key_exists( $name, $props ) || $props[ $name ] !== $payload['value'] ) {
					$record['props'][ $name ] = $whole;
				}

				return $record;
			}

			if ( 'edit_text' === $type && WP_Intent_Log_Document::ENTITY_ID === ( $payload['syncId'] ?? null ) ) {
				/*
				 * A text field of the post: the title, the excerpt, a
				 * text meta key. The record keeps one mark for the whole
				 * field, as for any other post field: who changed its
				 * text last. A change of formats only is no change.
				 */
				$name = (string) $payload['field'];
				foreach ( WP_Intent_Log_Text_Ops::changes( $payload['ops'] ) as $change ) {
					$record['props'][ $name ] = $whole;

					// Words of an accepted review item are their writer's.
					foreach ( $write( $change['text'] ) as $run ) {
						if ( isset( $run['via'] ) ) {
							unset( $run['len'] );
							$record['props'][ $name ] = $run;
						}
					}
				}

				return $record;
			}

			if ( 'insert_block' === $type ) {
				self::add_blocks( $record, array( WP_Intent_Log_Document::make_block( $payload['block'] ) ), $whole, $write );

				return $record;
			}

			if ( 'merge_blocks' === $type ) {
				return self::merge_blocks( $record, (string) $payload['survivorId'], (string) $payload['absorbedId'], (string) $payload['field'], $user );
			}

			$id = (string) ( $payload['syncId'] ?? '' );
			if ( ! isset( $record['blocks'][ $id ] ) ) {
				// The record lost track of this block. problems() reports it.
				return $record;
			}
			$block = WP_Intent_Log_Document::get_block( $doc, $id );

			switch ( $type ) {
				case 'edit_text':
					$field = (string) $payload['field'];
					$runs  = $record['blocks'][ $id ]['fields'][ $field ] ?? array();

					$record['blocks'][ $id ]['fields'][ $field ] = self::edit_runs( $runs, $payload['ops'], $write, $user );
					break;

				case 'set_text':
					// Only the part of the text that differs changes hands.
					$field = (string) $payload['field'];
					$runs  = $record['blocks'][ $id ]['fields'][ $field ] ?? array();
					$ops   = self::rewrite_ops( (string) ( $block['fields'][ $field ]['text'] ?? '' ), (string) $payload['newText'] );

					$record['blocks'][ $id ]['fields'][ $field ] = self::edit_runs( $runs, $ops, $write, $user );
					break;

				case 'split_block':
					$record = self::split_block( $record, $payload, $mark );
					break;

				case 'remove_block':
					if ( null !== $block ) {
						self::remove_blocks( $record, array( $block ), $user );
					}
					break;

				case 'set_attr':
				case 'remove_attr':
					$key   = (string) $payload['key'];
					$attrs = $block['attrs'] ?? array();
					// A key that starts with "_" is the engine's own
					// bookkeeping, not a setting a person chose.
					if ( '' === $key || '_' === $key[0] ) {
						break;
					}
					// Setting a value the block has already changes nothing.
					if ( 'set_attr' === $type && array_key_exists( $key, $attrs ) && $attrs[ $key ] === $payload['value'] ) {
						break;
					}
					$attr_mark = $whole;
					if ( 'remove_attr' === $type ) {
						$attr_mark['removed'] = true;
					}
					$record['blocks'][ $id ]['attrs'][ $key ] = $attr_mark;
					break;

				case 'transform_block':
					$record['blocks'][ $id ]['type'] = $mark;
					break;

				case 'move_block':
					$record['blocks'][ $id ]['moved'] = $mark;
					break;
			}

			return $record;
		}

		/**
		 * The record at a saved position: removed text and removed blocks
		 * are forgotten, and nothing is marked as added any more. Cleaning
		 * a clean record changes nothing.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @return array The record after the clean-up.
		 */
		public static function clean( array $record ): array {
			$clean = self::create();

			foreach ( $record['blocks'] as $id => $block ) {
				unset( $block['new'], $block['from'], $block['type']['new'], $block['moved']['new'] );

				foreach ( $block['fields'] as $name => $runs ) {
					$kept = array();
					foreach ( $runs as $run ) {
						if ( isset( $run['gone'] ) ) {
							continue;
						}
						unset( $run['new'] );
						$kept[] = $run;
					}
					$block['fields'][ $name ] = self::normalize( $kept );
				}

				foreach ( $block['attrs'] ?? array() as $key => $mark ) {
					unset( $block['attrs'][ $key ]['new'] );
					if ( ! empty( $mark['removed'] ) ) {
						unset( $block['attrs'][ $key ] );
					}
				}
				if ( array() === ( $block['attrs'] ?? null ) ) {
					unset( $block['attrs'] );
				}

				$clean['blocks'][ $id ] = $block;
			}

			foreach ( $record['props'] as $name => $mark ) {
				unset( $mark['new'] );
				$clean['props'][ $name ] = $mark;
			}

			return $clean;
		}

		/**
		 * The check that keeps the record honest: every block of the
		 * document is in the record once, no other block is, and the runs
		 * of each field add up to the length of its text.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @param array $doc    The document the record should describe.
		 * @return array<string, string> What is wrong, by block id. Empty
		 *               when nothing is.
		 */
		public static function problems( array $record, array $doc ): array {
			$problems = array();
			$seen     = array();
			self::check_blocks( $record, $doc['root'] ?? array(), $seen, $problems );

			foreach ( array_keys( $record['blocks'] ) as $id ) {
				if ( ! isset( $seen[ $id ] ) ) {
					$problems[ $id ] = "block {$id} is in the record and not in the document";
				}
			}

			return $problems;
		}

		/**
		 * The record with the blocks that failed the check started over:
		 * a block the document holds counts as unknown from here on, with
		 * the position where track of it was lost (`lostAt`). The other
		 * blocks keep what is known about them.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record   The record.
		 * @param array $doc      The document the record should describe.
		 * @param array $problems What is wrong, from problems().
		 * @param int   $seq      The position of the document.
		 * @return array The record, which now passes the check.
		 */
		public static function repair( array $record, array $doc, array $problems, int $seq ): array {
			$lost = array(
				'by'     => 0,
				'lostAt' => $seq,
			);
			foreach ( array_keys( $problems ) as $id ) {
				unset( $record['blocks'][ $id ] );
				$block = WP_Intent_Log_Document::get_block( $doc, (string) $id );
				if ( null !== $block ) {
					$record['blocks'][ $id ] = self::block_entry( $block, $lost, self::writer( array( 'by' => 0 ) ) );
				}
			}

			return $record;
		}

		/**
		 * The record with the difference between the document and a saved
		 * post credited to one user. Blocks are matched by their id.
		 *
		 * Three kinds of difference are not credited, because saved block
		 * markup cannot tell them from no change at all: a setting the
		 * markup leaves out (it can be a default value), the engine's own
		 * bookkeeping settings, and a change of formats only.
		 *
		 * A fourth kind is WordPress's own doing, not the saver's: for a
		 * user without the `unfiltered_html` capability, the HTML filter
		 * writes some characters of a setting, the title and the excerpt
		 * as HTML entities (see is_filtered_form()).
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record that describes `$doc`.
		 * @param array $doc    Engine document.
		 * @param array $specs  The saved blocks, from
		 *                      WP_Intent_Log_Engine::blocks_to_specs().
		 * @param array $props  Saved post fields to compare with the
		 *                      document's: name => value.
		 * @param int   $user   The user who saved.
		 * @return array{record: array, doc: array, size: int, fields: int}
		 *               The record and the document after the difference,
		 *               how big the credited difference in the blocks is
		 *               (0 when the blocks are the same), and how many of
		 *               the post fields differ.
		 */
		public static function credit_difference( array $record, array $doc, array $specs, array $props, int $user ): array {
			$log  = array();
			$size = 0;
			foreach ( WP_Intent_Log_Document_Diff::to_intents( $doc, $specs ) as $intent ) {
				if ( 'remove_attr' === $intent['type'] ) {
					continue;
				}
				if ( 'set_attr' === $intent['type'] && '_' === substr( (string) $intent['payload']['key'], 0, 1 ) ) {
					continue;
				}
				if ( 'set_attr' === $intent['type'] ) {
					$block = WP_Intent_Log_Document::get_block( $doc, (string) $intent['payload']['syncId'] );
					$key   = (string) $intent['payload']['key'];
					if (
						null !== $block &&
						array_key_exists( $key, $block['attrs'] ) &&
						self::is_filtered_form( $block['attrs'][ $key ], $intent['payload']['value'], 'attr' )
					) {
						continue;
					}
				}
				if ( 'edit_text' === $intent['type'] && array() === WP_Intent_Log_Text_Ops::changes( $intent['payload']['ops'] ) ) {
					continue;
				}
				$intent['authorTabId'] = 'u' . $user . 'c0';
				$log[]                 = $intent;

				// One for the edit itself, plus the text it adds and removes.
				++$size;
				foreach ( self::inserted_texts( array( $intent ) ) as $text ) {
					$size += WP_Intent_Log_Text_Ops::text_length( $text );
				}
				if ( 'edit_text' === $intent['type'] ) {
					foreach ( WP_Intent_Log_Text_Ops::changes( $intent['payload']['ops'] ) as $change ) {
						$size += $change['end'] - $change['start'];
					}
				}
			}

			$result         = self::replay( $record, $doc, $log );
			$result['size'] = $size;

			// The post fields that differ are counted apart from `size`,
			// which is about the blocks alone.
			$result['fields'] = 0;

			$room_props = $doc['props'] ?? array();
			$room_texts = self::text_field_values( $doc );
			foreach ( $props as $name => $value ) {
				$differs = false;
				if ( array_key_exists( $name, $room_texts ) ) {
					// A text field of the post. The room and the saved
					// post can write the same letters in two ways.
					$differs = ! is_string( $value ) || self::as_typed( $room_texts[ $name ] ) !== self::as_typed( $value );
				} elseif ( array_key_exists( $name, $room_props ) ) {
					$differs = $room_props[ $name ] !== $value && ! self::is_filtered_form( $room_props[ $name ], $value, (string) $name );
				}

				if ( $differs ) {
					++$result['fields'];
					$result['record']['props'][ $name ] = array(
						'by'  => $user,
						'new' => true,
					);
				}
			}

			return $result;
		}

		/**
		 * The post's text fields as the values a save stores: the title,
		 * the excerpt and the text meta keys, which the document keeps
		 * outside `props`.
		 *
		 * For example:
		 *
		 *     array( 'title' => 'Q &amp; A', 'excerpt' => 'A summary' )
		 *
		 * @since n.e.x.t
		 *
		 * @param array $doc Engine document.
		 * @return array<string, string> Field name => value.
		 */
		private static function text_field_values( array $doc ): array {
			$values = array();
			foreach ( $doc['entity']['fields'] ?? array() as $name => $field ) {
				if ( WP_RTC_Post_Genesis_Props::TEXT_KIND_RICH === ( $doc['entity']['kinds'][ $name ] ?? null ) ) {
					$values[ $name ] = WP_Intent_Log_Rich_Text::field_to_html( $field );
				} else {
					$values[ $name ] = (string) ( $field['text'] ?? '' );
				}
			}

			return $values;
		}

		/**
		 * A text value in one spelling, so that two values with the same
		 * letters compare equal: a line break is one letter, and an HTML
		 * entity is the letter it stands for.
		 *
		 * For example:
		 *
		 *     self::as_typed( "Q &amp; A\r\n" ); // "Q & A\n"
		 *
		 * @since n.e.x.t
		 *
		 * @param string $value The value.
		 * @return string The value in one spelling.
		 */
		private static function as_typed( string $value ): string {
			return html_entity_decode( str_replace( "\r\n", "\n", $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		/**
		 * Whether a saved value is the room's value as WordPress's HTML
		 * filter writes it, and still reads the same.
		 *
		 * WordPress filters the content, the title and the excerpt that a
		 * user without the `unfiltered_html` capability saves. On a
		 * multisite that is every user but a super admin. The filter
		 * writes some characters in a block's settings, in the title and
		 * in the excerpt as HTML entities:
		 *
		 *     // In the room, and in the save request:
		 *     { "url": "https://example.com/?a=1&b=2" }
		 *     // In the saved post:
		 *     { "url": "https://example.com/?a=1&amp;b=2" }
		 *
		 * The saver did not change the setting. Without this check it
		 * would be credited to them in every revision they save, and no
		 * save of theirs would be `exact`. Text is not affected: it is
		 * compared after its HTML is read.
		 *
		 * A value the filter cuts something out of does not count. That
		 * save did change what the revision holds, so it is credited to
		 * the saver like any other change.
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed  $room_value  The value the room holds.
		 * @param mixed  $saved_value The value in the saved post.
		 * @param string $what        `attr` for a block setting, or the
		 *                            name of a post field.
		 * @return bool Whether the filter explains the difference.
		 */
		private static function is_filtered_form( $room_value, $saved_value, string $what ): bool {
			if ( ! function_exists( 'wp_kses' ) || ! function_exists( 'filter_block_kses_value' ) ) {
				return false;
			}
			if ( self::without_entities( $room_value ) !== self::without_entities( $saved_value ) ) {
				return false;
			}
			if ( 'attr' === $what ) {
				return filter_block_kses_value( $room_value, 'post', wp_allowed_protocols() ) === $saved_value;
			}
			if ( ! is_string( $room_value ) ) {
				return false;
			}

			// The title is filtered with the short list of tags, the
			// other fields with the list for post content.
			$allowed = 'post';
			if ( 'title' === $what ) {
				$allowed = 'title_save_pre';
			}

			return wp_kses( $room_value, $allowed ) === $saved_value;
		}

		/**
		 * A value with the HTML entities in its strings read back to
		 * characters: `a &amp; b` becomes `a & b`.
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $value A string, a list or a map of them, or
		 *                     anything else.
		 * @return mixed The same shape with every string decoded.
		 */
		private static function without_entities( $value ) {
			if ( is_string( $value ) ) {
				return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			if ( is_array( $value ) ) {
				return array_map( array( self::class, 'without_entities' ), $value );
			}

			return $value;
		}

		/**
		 * A record with only the main text of each block.
		 *
		 * Saved block markup gives a block one text, its main one. A text
		 * the record knows under another name (a caption, for example) is
		 * part of that main text in saved content, so its runs cannot be
		 * compared with it.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record.
		 * @return array The record, with one field per block.
		 */
		public static function main_only( array $record ): array {
			$main = WP_Intent_Log_Document::DEFAULT_FIELD;
			foreach ( $record['blocks'] as $id => $block ) {
				$record['blocks'][ $id ]['fields'] = array( $main => $block['fields'][ $main ] ?? array() );
			}

			return $record;
		}

		/**
		 * The record that is saved with a revision, made from a working
		 * record.
		 *
		 * The removed runs are taken out of the fields and listed under
		 * `removed`, each with its place in the revision's text. The
		 * removed text itself is not stored: it is in the revision before.
		 *
		 *     // User 7 removed 4 units that user 12 wrote. They sat at
		 *     // position 16 of the text as it is in this revision.
		 *     array( 'block' => 'b1', 'field' => 'content', 'at' => 16, 'len' => 4, 'wroteBy' => 12, 'removedBy' => 7 )
		 *
		 *     // User 7 removed a whole block that user 12 added.
		 *     array( 'block' => 'b9', 'whole' => true, 'addedBy' => 12, 'removedBy' => 7 )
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
			$removed  = array();

			foreach ( $record['blocks'] as $id => $block ) {
				unset( $block['from'] );
				foreach ( $block['fields'] as $name => $runs ) {
					$living = array();
					$at     = 0;
					foreach ( $runs as $run ) {
						if ( ! isset( $run['gone'] ) ) {
							$living[] = $run;
							$at      += $run['len'];
							continue;
						}
						$removed[] = array(
							'block'     => (string) $id,
							'field'     => (string) $name,
							'at'        => $at,
							'len'       => $run['len'],
							'wroteBy'   => $run['by'],
							'removedBy' => $run['gone'],
						);
					}
					$block['fields'][ $name ] = self::normalize( $living );
				}
				$record['blocks'][ $id ] = $block;
			}

			$revision['blocks']  = $record['blocks'];
			$revision['props']   = $record['props'];
			$revision['removed'] = array_merge( $removed, $record['removed'] );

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
			$record['blocks'] = $revision['blocks'];
			$record['props']  = $revision['props'];

			return self::clean( $record );
		}

		/**
		 * The working record for a room that starts from saved content,
		 * made from a revision record, or null when the record does not
		 * describe that content.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $revision A revision record.
		 * @param array $doc      The document the room starts with.
		 * @return array|null The working record, or null when the blocks
		 *                    or the lengths do not match.
		 */
		public static function for_new_room( array $revision, array $doc ): ?array {
			$record = self::main_only( self::from_revision_record( $revision ) );
			if ( array() !== self::problems( $record, $doc ) ) {
				return null;
			}

			return $record;
		}

		/**
		 * A revision record in the form it is stored in: each run is a
		 * short list, and the removed text is grouped by block and field.
		 * unpack() gives the record back.
		 *
		 *     // A run: length, writer, 1 when new, the reviewer. Zeros at
		 *     // the end are left out.
		 *     array( 6, 7, 1 )
		 *
		 *     // Removed text: place, length, writer, remover.
		 *     array( 'b1' => array( 'content' => array( array( 16, 4, 12, 7 ) ) ) )
		 *
		 * @since n.e.x.t
		 *
		 * @param array $revision A revision record.
		 * @return array The record, as stored.
		 */
		public static function pack( array $revision ): array {
			foreach ( $revision['blocks'] as $id => $block ) {
				foreach ( $block['fields'] as $name => $runs ) {
					$packed = array();
					foreach ( $runs as $run ) {
						$item = array( $run['len'], $run['by'] );
						$via  = $run['via'] ?? 0;
						if ( ! empty( $run['new'] ) || 0 !== $via ) {
							$item[] = (int) ! empty( $run['new'] );
						}
						if ( 0 !== $via ) {
							$item[] = $via;
						}
						$packed[] = $item;
					}
					$revision['blocks'][ $id ]['fields'][ $name ] = $packed;
				}
			}

			$text   = array();
			$blocks = array();
			foreach ( $revision['removed'] as $entry ) {
				if ( ! empty( $entry['whole'] ) ) {
					unset( $entry['whole'] );
					$blocks[] = $entry;
					continue;
				}
				$text[ $entry['block'] ][ $entry['field'] ][] = array( $entry['at'] ?? null, $entry['len'], $entry['wroteBy'], $entry['removedBy'] );
			}
			$revision['removed']       = $text;
			$revision['removedBlocks'] = $blocks;

			return $revision;
		}

		/**
		 * A revision record read from storage, in the form the rest of
		 * the code and the docs use, or null when the stored value is not
		 * a record of this version.
		 *
		 * @since n.e.x.t
		 *
		 * @param mixed $stored A decoded stored record, from pack().
		 * @return array|null The revision record.
		 */
		public static function unpack( $stored ): ?array {
			if (
				! is_array( $stored ) ||
				self::VERSION !== ( $stored['v'] ?? null ) ||
				! is_array( $stored['blocks'] ?? null ) ||
				! is_array( $stored['props'] ?? null )
			) {
				return null;
			}
			$revision = $stored;
			unset( $revision['removedBlocks'] );

			$revision['props'] = array_filter( $stored['props'], 'is_array' );
			foreach ( $stored['blocks'] as $id => $block ) {
				if ( ! is_array( $block ) || ! is_array( $block['fields'] ?? null ) ) {
					return null;
				}
				foreach ( $block['fields'] as $name => $runs ) {
					$unpacked = array();
					foreach ( is_array( $runs ) ? $runs : array() as $item ) {
						$run = array(
							'len' => (int) ( $item[0] ?? 0 ),
							'by'  => (int) ( $item[1] ?? 0 ),
						);
						if ( ! empty( $item[3] ) ) {
							$run['via'] = (int) $item[3];
						}
						if ( ! empty( $item[2] ) ) {
							$run['new'] = true;
						}
						$unpacked[] = $run;
					}
					$block['fields'][ $name ] = $unpacked;
				}
				$block['attrs'] = array_filter( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array(), 'is_array' );
				if ( array() === $block['attrs'] ) {
					unset( $block['attrs'] );
				}
				$revision['blocks'][ $id ] = $block;
			}

			$removed = array();
			foreach ( is_array( $stored['removed'] ?? null ) ? $stored['removed'] : array() as $id => $fields ) {
				foreach ( is_array( $fields ) ? $fields : array() as $name => $items ) {
					foreach ( is_array( $items ) ? $items : array() as $item ) {
						$entry = array(
							'block' => (string) $id,
							'field' => (string) $name,
						);
						if ( isset( $item[0] ) ) {
							$entry['at'] = (int) $item[0];
						}
						$entry['len']       = (int) ( $item[1] ?? 0 );
						$entry['wroteBy']   = (int) ( $item[2] ?? 0 );
						$entry['removedBy'] = (int) ( $item[3] ?? 0 );
						$removed[]          = $entry;
					}
				}
			}
			foreach ( is_array( $stored['removedBlocks'] ?? null ) ? $stored['removedBlocks'] : array() as $entry ) {
				if ( is_array( $entry ) ) {
					$removed[] = array_merge( array( 'block' => (string) ( $entry['block'] ?? '' ) ), array( 'whole' => true ), $entry );
				}
			}
			$revision['removed'] = $removed;

			return $revision;
		}

		/**
		 * The texts a list of edits inserts: the inserted strings of text
		 * edits, the new text of a rewrite, the texts of an inserted block
		 * and of the blocks inside it.
		 *
		 * Text edits of one field are joined first, each on top of the
		 * one before, so typing counts as what it adds up to:
		 *
		 *     // Three edits that type "c", "a" and "t" one after another.
		 *     // => array( 'cat' )
		 *
		 * @since n.e.x.t
		 *
		 * @param array[] $intents Edits, in the order they were made.
		 * @return string[] The texts that are not empty.
		 */
		public static function inserted_texts( array $intents ): array {
			return array_column( self::inserted_texts_by_source( $intents ), 'text' );
		}

		/**
		 * The texts a list of edits inserts (see inserted_texts()), each
		 * with the edits it comes from.
		 *
		 * The text edits of one field count together, because their
		 * typing is joined. Every edit of the field is a source of every
		 * text that was typed into it:
		 *
		 *     // Edits "a1", "b2" and "c3" type "c", "a" and "t" into one
		 *     // paragraph. Edit "d4" types "dog" into another.
		 *     array(
		 *         array( 'text' => 'cat', 'from' => array( 'a1', 'b2', 'c3' ) ),
		 *         array( 'text' => 'dog', 'from' => array( 'd4' ) ),
		 *     )
		 *
		 * @since n.e.x.t
		 *
		 * @param array[] $intents Edits, in the order they were made. The
		 *                         keys name them.
		 * @return array<int, array{text: string, from: array}> The texts
		 *               that are not empty, each with the keys of the
		 *               edits it comes from.
		 */
		public static function inserted_texts_by_source( array $intents ): array {
			$found   = array();
			$typing  = array();
			$typists = array();
			foreach ( $intents as $key => $intent ) {
				foreach ( WP_Intent_Log_Document::payload_part_intents( $intent ) as $part ) {
					$payload = $part['payload'] ?? array();
					$texts   = array();
					switch ( $part['type'] ?? '' ) {
						case 'edit_text':
							if ( ! is_array( $payload['ops'] ?? null ) ) {
								break;
							}
							$field = ( $payload['syncId'] ?? '' ) . "\n" . ( $payload['field'] ?? '' );
							$edit  = new Delta( array_values( $payload['ops'] ) );
							if ( isset( $typing[ $field ] ) ) {
								$edit = $typing[ $field ]->compose( $edit );
							}
							$typing[ $field ]          = $edit;
							$typists[ $field ][ $key ] = true;
							break;

						case 'set_text':
							$texts[] = $payload['newText'] ?? '';
							break;

						case 'insert_block':
							if ( is_array( $payload['block'] ?? null ) ) {
								self::block_texts( $texts, WP_Intent_Log_Document::make_block( $payload['block'] ) );
							}
							break;
					}

					foreach ( $texts as $text ) {
						$found[] = array(
							'text' => $text,
							'from' => array( $key ),
						);
					}
				}
			}
			foreach ( $typing as $field => $edit ) {
				$from = array_keys( $typists[ $field ] );
				$edit->forEach(
					static function ( $op ) use ( &$found, $from ): void {
						$found[] = array(
							'text' => $op->insert ?? '',
							'from' => $from,
						);
					}
				);
			}

			return array_values(
				array_filter(
					$found,
					static function ( $entry ): bool {
						return is_string( $entry['text'] ) && '' !== $entry['text'];
					}
				)
			);
		}

		/**
		 * Whether one edit makes the same block or the same setting as
		 * another: a block of the same type with the same texts, or the
		 * same key with the same value.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $intent An edit.
		 * @param array $other  Another edit.
		 * @return bool Whether they make the same thing.
		 */
		public static function makes_the_same( array $intent, array $other ): bool {
			$type = $intent['type'] ?? '';
			if ( ( $other['type'] ?? null ) !== $type || isset( $intent['payloadParts'] ) || isset( $other['payloadParts'] ) ) {
				return false;
			}
			$mine   = $intent['payload'] ?? array();
			$theirs = $other['payload'] ?? array();
			switch ( $type ) {
				case 'insert_block':
					return ( $mine['block']['blockType'] ?? null ) === ( $theirs['block']['blockType'] ?? '' ) &&
						self::inserted_texts( array( $intent ) ) === self::inserted_texts( array( $other ) );

				case 'set_attr':
					return ( $mine['syncId'] ?? null ) === ( $theirs['syncId'] ?? '' ) &&
						( $mine['key'] ?? null ) === ( $theirs['key'] ?? '' ) &&
						array_key_exists( 'value', $mine ) && array_key_exists( 'value', $theirs ) &&
						$mine['value'] === $theirs['value'];

				case 'set_property':
					return ( $mine['name'] ?? null ) === ( $theirs['name'] ?? '' ) &&
						array_key_exists( 'value', $mine ) && array_key_exists( 'value', $theirs ) &&
						$mine['value'] === $theirs['value'];
			}

			return false;
		}

		/**
		 * Where a text matches a text that someone else wrote, if it does.
		 *
		 * - The other text is inside this one: that part matches.
		 * - This text is inside the other one: all of it matches.
		 * - This text is the other one with its end moved to the front.
		 *   An insert can be written that way when the text around it
		 *   repeats: "red " into "the rat" is also "ed r" one place on.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $text  A text.
		 * @param string $other The text someone else wrote.
		 * @return array{0: int, 1: int}|null The byte position and byte
		 *               length of the part that matches, or null.
		 */
		public static function matching_part( string $text, string $other ): ?array {
			if ( '' === $text || '' === $other ) {
				return null;
			}
			$at = strpos( $text, $other );
			if ( false !== $at ) {
				return array( $at, strlen( $other ) );
			}
			if ( false !== strpos( $other, $text ) ) {
				return array( 0, strlen( $text ) );
			}
			if ( strlen( $text ) === strlen( $other ) && false !== strpos( $other . $other, $text ) ) {
				return array( 0, strlen( $text ) );
			}

			return null;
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
				if ( ! isset( $run['gone'] ) ) {
					$length += $run['len'];
				}
			}

			return $length;
		}

		/**
		 * A function that gives the runs of an inserted text: one run with
		 * the given mark.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $mark Who the text is by.
		 * @return callable fn( string $text ): array of runs.
		 */
		private static function writer( array $mark ): callable {
			return static function ( string $text ) use ( $mark ): array {
				$length = WP_Intent_Log_Text_Ops::text_length( $text );
				if ( 0 === $length ) {
					return array();
				}

				return array( array_merge( array( 'len' => $length ), $mark ) );
			};
		}

		/**
		 * The runs of a text inserted by an edit that accepts a review
		 * item. The words the item's writer wrote are the writer's. Every
		 * other part of the text is the sender's.
		 *
		 *     // The writer's set-aside edit inserted "red cat". The
		 *     // reviewer's edit inserts "quick red cat".
		 *     // => 6 units by the reviewer, 7 by the writer.
		 *
		 * Each of the writer's texts is credited once.
		 *
		 * @since n.e.x.t
		 *
		 * @param string   $text     The inserted text.
		 * @param array    $mark     The sender's mark.
		 * @param array    $credited The writer's mark.
		 * @param string[] $texts    The texts the writer inserted that are
		 *                           not credited yet (by reference).
		 * @return array The runs.
		 */
		private static function credited_runs( string $text, array $mark, array $credited, array &$texts ): array {
			$own = self::writer( $mark );
			if ( '' === $text ) {
				return array();
			}
			foreach ( $texts as $index => $held ) {
				if ( ! is_string( $held ) ) {
					continue;
				}
				$match = self::matching_part( $text, $held );
				if ( null === $match ) {
					continue;
				}
				unset( $texts[ $index ] );
				$write = self::writer( $credited );

				return self::join(
					array(
						self::credited_runs( substr( $text, 0, $match[0] ), $mark, $credited, $texts ),
						$write( substr( $text, $match[0], $match[1] ) ),
						self::credited_runs( substr( $text, $match[0] + $match[1] ), $mark, $credited, $texts ),
					)
				);
			}

			return $own( $text );
		}

		/**
		 * The entry of one block: its mark and one run list per text.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $block Engine block.
		 * @param array    $mark  Who the block is by.
		 * @param callable $write Gives the runs of a text.
		 * @return array The entry.
		 */
		private static function block_entry( array $block, array $mark, callable $write ): array {
			$entry           = $mark;
			$entry['fields'] = array();
			foreach ( $block['fields'] as $name => $field ) {
				$entry['fields'][ $name ] = $write( (string) ( $field['text'] ?? '' ) );
			}

			return $entry;
		}

		/**
		 * Adds blocks and the blocks inside them to a record.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $record The record (by reference).
		 * @param array    $blocks Engine blocks.
		 * @param array    $mark   Who the blocks are by.
		 * @param callable $write  Gives the runs of a text.
		 */
		private static function add_blocks( array &$record, array $blocks, array $mark, callable $write ): void {
			foreach ( $blocks as $block ) {
				$record['blocks'][ $block['syncId'] ] = self::block_entry( $block, $mark, $write );
				self::add_blocks( $record, $block['children'], $mark, $write );
			}
		}

		/**
		 * Lists the texts of a block and of the blocks inside it.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $texts The list, filled by reference.
		 * @param array $block Engine block.
		 */
		private static function block_texts( array &$texts, array $block ): void {
			foreach ( $block['fields'] as $field ) {
				$texts[] = $field['text'] ?? '';
			}
			foreach ( $block['children'] as $child ) {
				self::block_texts( $texts, $child );
			}
		}

		/**
		 * Takes blocks and the blocks inside them out of a record.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record The record (by reference).
		 * @param array $blocks Engine blocks, as they were in the document.
		 * @param int   $user   The user who removed them.
		 */
		private static function remove_blocks( array &$record, array $blocks, int $user ): void {
			foreach ( $blocks as $block ) {
				self::drop_block( $record, (string) $block['syncId'], $user );
				self::remove_blocks( $record, $block['children'], $user );
			}
		}

		/**
		 * Takes one block out of a record and remembers what the next
		 * revision must say about it.
		 *
		 * A block that was in the last save is remembered as removed. A
		 * block added since then leaves no trace, but text from before
		 * that save can sit in it: a split moved it there. That text is
		 * remembered as removed text. Its place is not known any more, so
		 * the entry names the block it was cut from and has no `at`.
		 *
		 * @since n.e.x.t
		 *
		 * @param array  $record The record (by reference).
		 * @param string $id     The block.
		 * @param int    $user   The user who removed it.
		 * @param array  $extra  More to say about a removed block.
		 */
		private static function drop_block( array &$record, string $id, int $user, array $extra = array() ): void {
			if ( ! isset( $record['blocks'][ $id ] ) ) {
				return;
			}
			$block = $record['blocks'][ $id ];
			unset( $record['blocks'][ $id ] );

			if ( empty( $block['new'] ) ) {
				$record['removed'][] = array_merge(
					array(
						'block'     => $id,
						'whole'     => true,
						'addedBy'   => (int) ( $block['by'] ?? 0 ),
						'removedBy' => $user,
					),
					$extra
				);
				return;
			}

			foreach ( $block['fields'] as $name => $runs ) {
				foreach ( $runs as $run ) {
					if ( ! empty( $run['new'] ) ) {
						continue;
					}
					$record['removed'][] = array(
						'block'     => (string) ( $block['from'] ?? $id ),
						'field'     => (string) $name,
						'len'       => $run['len'],
						'wroteBy'   => $run['by'],
						'removedBy' => $run['gone'] ?? $user,
					);
				}
			}
		}

		/**
		 * The record after a split: the runs after the cut move to the new
		 * block, which is by the sender. The new block starts with the
		 * settings of the block it was cut from, as it does in the
		 * document, and remembers that block (`from`) until the next save.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record  The record.
		 * @param array $payload The split's payload.
		 * @param array $mark    Who the new block is by.
		 * @return array The record after the split.
		 */
		private static function split_block( array $record, array $payload, array $mark ): array {
			$id     = (string) $payload['syncId'];
			$field  = (string) $payload['field'];
			$origin = $record['blocks'][ $id ];
			$parts  = self::cut_runs( $origin['fields'][ $field ] ?? array(), (int) $payload['offset'] );

			$record['blocks'][ $id ]['fields'][ $field ] = $parts[0];

			$entry           = $mark;
			$entry['from']   = $origin['from'] ?? $id;
			$entry['fields'] = array(
				$field                                => $parts[1],
				WP_Intent_Log_Document::DEFAULT_FIELD => array(),
			);
			// The split field can be the main one, set just above.
			$entry['fields'][ $field ] = $parts[1];
			if ( ! empty( $origin['attrs'] ) ) {
				$entry['attrs'] = $origin['attrs'];
			}
			$record['blocks'][ (string) $payload['newSyncId'] ] = $entry;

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

			$record['blocks'][ $survivor_id ]['fields'][ $field ] = self::join(
				array(
					$record['blocks'][ $survivor_id ]['fields'][ $field ] ?? array(),
					$record['blocks'][ $absorbed_id ]['fields'][ $field ] ?? array(),
				)
			);

			// The joined text lives on. The rest of the block goes.
			unset( $record['blocks'][ $absorbed_id ]['fields'][ $field ] );
			self::drop_block( $record, $absorbed_id, $user, array( 'mergedInto' => $survivor_id ) );

			return $record;
		}

		/**
		 * The runs of a field after a text edit.
		 *
		 * - An insert adds the runs `$write` gives for its text.
		 * - A delete drops text that was added since the last save, and
		 *   marks any other text as removed by the sender.
		 * - A keep changes nothing. A format change does not change who
		 *   wrote the text.
		 *
		 * The runs are read once, left to right. A stretch the edit does
		 * not touch is copied as a whole.
		 *
		 * @since n.e.x.t
		 *
		 * @param array    $runs  The runs before the edit.
		 * @param array    $ops   The edit's steps.
		 * @param callable $write Gives the runs of an inserted text.
		 * @param int      $user  The user who removes text.
		 * @return array The runs after the edit.
		 */
		private static function edit_runs( array $runs, array $ops, callable $write, int $user ): array {
			$runs  = array_values( $runs );
			$parts = array();
			$index = 0;
			$at    = 0;

			foreach ( WP_Intent_Log_Text_Ops::changes( $ops ) as $change ) {
				// A removed run that sits exactly where the change starts
				// stays behind what the change inserts.
				$parts[] = self::take( $runs, $index, $change['start'] - $at, true );

				$removed = array();
				foreach ( self::take( $runs, $index, $change['end'] - $change['start'], false ) as $run ) {
					if ( isset( $run['gone'] ) ) {
						$removed[] = $run;
					} elseif ( empty( $run['new'] ) ) {
						$run['gone'] = $user;
						$removed[]   = $run;
					}
				}
				// What a change inserts comes before what it removes.
				$parts[] = $write( $change['text'] );
				$parts[] = self::normalize( $removed );
				$at      = $change['end'];
			}
			$parts[] = array_slice( $runs, $index );

			return self::join( $parts );
		}

		/**
		 * The steps that turn one text into another: what they share at
		 * the start and at the end is kept, and the part between is
		 * replaced. No steps when the texts are equal.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $before The text before.
		 * @param string $after  The text after.
		 * @return array Steps for edit_runs().
		 */
		private static function rewrite_ops( string $before, string $after ): array {
			$before_length = strlen( $before );
			$after_length  = strlen( $after );

			// XOR gives a zero byte wherever two texts have the same
			// byte, so this counts the bytes they share at the start.
			$start = strspn( $before ^ $after, "\0" );
			while ( $start > 0 && ( self::is_inside_character( $before, $start ) || self::is_inside_character( $after, $start ) ) ) {
				--$start;
			}

			$most = min( $before_length, $after_length ) - $start;
			$end  = min( $most, strspn( strrev( $before ) ^ strrev( $after ), "\0" ) );
			while ( $end > 0 && self::is_inside_character( $before, $before_length - $end ) ) {
				--$end;
			}

			return WP_Intent_Log_Text_Ops::change_ops(
				WP_Intent_Log_Text_Ops::text_length( substr( $before, 0, $start ) ),
				WP_Intent_Log_Text_Ops::text_length( substr( $before, $start, $before_length - $start - $end ) ),
				substr( $after, $start, $after_length - $start - $end )
			);
		}

		/**
		 * Whether a byte position falls inside a UTF-8 character.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $text UTF-8 text.
		 * @param int    $at   A byte position.
		 * @return bool Whether the byte there continues a character.
		 */
		private static function is_inside_character( string $text, int $at ): bool {
			return isset( $text[ $at ] ) && 0x80 === ( ord( $text[ $at ] ) & 0xC0 );
		}

		/**
		 * Takes the runs that cover the next units of a run list, starting
		 * at `$index`, and moves `$index` behind them. A run that reaches
		 * past the last unit is cut: its first part is taken, and the rest
		 * stays in the list.
		 *
		 * A removed run has no width. One that sits exactly at the end of
		 * the taken stretch is taken too, unless `$stop_at_removed` says
		 * to leave it.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $runs            Runs (by reference).
		 * @param int   $index           The run to start at (by reference).
		 * @param int   $units           How many units to take, counted
		 *                               without removed runs.
		 * @param bool  $stop_at_removed Whether a removed run at the end
		 *                               stays in the list.
		 * @return array The taken runs.
		 */
		private static function take( array &$runs, int &$index, int $units, bool $stop_at_removed ): array {
			$start = $index;
			$count = count( $runs );
			while ( $index < $count ) {
				$run = $runs[ $index ];
				if ( isset( $run['gone'] ) ) {
					if ( 0 === $units && $stop_at_removed ) {
						break;
					}
				} elseif ( $run['len'] > $units ) {
					break;
				} else {
					$units -= $run['len'];
				}
				++$index;
			}

			$taken = array_slice( $runs, $start, $index - $start );
			if ( $units > 0 && $index < $count ) {
				$first                  = $runs[ $index ];
				$first['len']           = $units;
				$taken[]                = $first;
				$runs[ $index ]['len'] -= $units;
			}

			return $taken;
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
			$runs  = array_values( $runs );
			$index = 0;
			$head  = self::take( $runs, $index, $offset, false );

			return array( $head, array_slice( $runs, $index ) );
		}

		/**
		 * Joins run lists into one. Where two lists meet, runs with the
		 * same keys become one run. Each list must have no such pair
		 * inside it already.
		 *
		 * @since n.e.x.t
		 *
		 * @param array[] $parts Run lists, in order.
		 * @return array The runs.
		 */
		private static function join( array $parts ): array {
			$out  = array();
			$last = -1;
			foreach ( $parts as $part ) {
				foreach ( array_values( $part ) as $place => $run ) {
					if ( 0 === $place && $last >= 0 && self::is_same_mark( $out[ $last ], $run ) ) {
						$out[ $last ]['len'] += $run['len'];
						continue;
					}
					$out[] = $run;
					++$last;
				}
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
				if ( $run['len'] <= 0 ) {
					continue;
				}
				if ( $last >= 0 && self::is_same_mark( $out[ $last ], $run ) ) {
					$out[ $last ]['len'] += $run['len'];
					continue;
				}
				$out[] = $run;
				++$last;
			}

			return $out;
		}

		/**
		 * Whether two runs differ in their length only.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $a A run.
		 * @param array $b A run.
		 * @return bool Whether every other key is the same.
		 */
		private static function is_same_mark( array $a, array $b ): bool {
			unset( $a['len'], $b['len'] );

			// The same keys with the same values, in any order.
			return $a == $b; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares two arrays without their key order.
		}

		/**
		 * Checks a list of blocks, and the blocks inside them, against the
		 * record.
		 *
		 * @since n.e.x.t
		 *
		 * @param array $record   The record.
		 * @param array $blocks   Engine blocks.
		 * @param array $seen     The ids met so far (by reference).
		 * @param array $problems What is wrong, by block id (by reference).
		 */
		private static function check_blocks( array $record, array $blocks, array &$seen, array &$problems ): void {
			foreach ( $blocks as $block ) {
				$id      = $block['syncId'];
				$problem = self::block_problem( $record['blocks'][ $id ] ?? null, $block );
				if ( isset( $seen[ $id ] ) ) {
					$problem = "block {$id} is in the document twice";
				}
				if ( null !== $problem ) {
					$problems[ $id ] = $problem;
				}
				$seen[ $id ] = true;
				self::check_blocks( $record, $block['children'], $seen, $problems );
			}
		}

		/**
		 * What is wrong with the entry of one block, if anything.
		 *
		 * @since n.e.x.t
		 *
		 * @param array|null $entry The block's entry in the record.
		 * @param array      $block Engine block.
		 * @return string|null What is wrong, or null.
		 */
		private static function block_problem( ?array $entry, array $block ): ?string {
			$id = $block['syncId'];
			if ( null === $entry ) {
				return "block {$id} is in the document and not in the record";
			}
			foreach ( $block['fields'] as $name => $field ) {
				$runs   = self::living_length( $entry['fields'][ $name ] ?? array() );
				$length = WP_Intent_Log_Text_Ops::text_length( (string) ( $field['text'] ?? '' ) );
				if ( $runs !== $length ) {
					return "block {$id}, field {$name}: the runs add up to {$runs} and the text is {$length} long";
				}
			}
			foreach ( $entry['fields'] as $name => $runs ) {
				if ( ! isset( $block['fields'][ $name ] ) && self::living_length( $runs ) > 0 ) {
					return "block {$id}, field {$name}: the record has text and the document has no such field";
				}
			}

			return null;
		}
	}
}
