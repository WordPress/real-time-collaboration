<?php
/**
 * Tests for the record of who wrote what: one test per edit type, the
 * clean-up at a saved position, the record that goes with a revision,
 * and the length check over every frozen planner transcript.
 *
 * @package WPRealTimeCollaboration
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpIntentLogAuthorship extends WP_UnitTestCase {
	const ANA = 12;
	const BEN = 7;
	const CAT = 3;

	/**
	 * A document with one paragraph (`b1`) that Ana wrote and saved, and
	 * its record.
	 *
	 * @param string $text The paragraph's text.
	 * @return array{record: array, doc: array} The state.
	 */
	private function saved_paragraph( string $text ): array {
		$state = array(
			'record' => WP_Intent_Log_Authorship::create(),
			'doc'    => WP_Intent_Log_Document::create_document(),
		);
		$this->edit(
			$state,
			self::ANA,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b1',
					'blockType' => 'core/paragraph',
					'text'      => $text,
				),
				'parentId'       => null,
				'afterSiblingId' => null,
			)
		);
		$state['record'] = WP_Intent_Log_Authorship::clean( $state['record'] );

		return $state;
	}

	/**
	 * Applies one edit to the document and the record, and runs the
	 * length check.
	 *
	 * @param array  $state   The document and the record (by reference).
	 * @param int    $user    The user who makes the edit.
	 * @param string $type    The edit's type.
	 * @param array  $payload The edit's payload.
	 * @param array  $extra   More fields of the edit, such as `credit`.
	 */
	private function edit( array &$state, int $user, string $type, array $payload, array $extra = array() ): void {
		$intent = array_merge(
			array(
				'intentId'    => wp_generate_uuid4(),
				'authorTabId' => 'u' . $user . 'c1',
				'baseSeq'     => 0,
				'txnId'       => null,
				'type'        => $type,
				'payload'     => $payload,
			),
			$extra
		);
		$state  = WP_Intent_Log_Authorship::replay( $state['record'], $state['doc'], array( $intent ) );

		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $state['record'], $state['doc'] ) );
	}

	/**
	 * The runs of a block's main text.
	 *
	 * @param array  $state The state.
	 * @param string $id    The block.
	 * @param string $field The field.
	 * @return array The runs.
	 */
	private static function runs( array $state, string $id, string $field = 'content' ): array {
		return $state['record']['blocks'][ $id ]['fields'][ $field ];
	}

	public function test_user_is_read_from_the_stamped_author_id() {
		$this->assertSame( 7, WP_Intent_Log_Authorship::user_of( 'u7c1234' ) );
		$this->assertSame( 0, WP_Intent_Log_Authorship::user_of( 'actor-2' ) );
		$this->assertSame( 0, WP_Intent_Log_Authorship::user_of( null ) );
	}

	public function test_a_document_nobody_is_known_to_have_written_is_all_unknown() {
		$doc = WP_Intent_Log_Document::create_document(
			array(
				array(
					'syncId'    => 'g',
					'blockType' => 'core/group',
					'children'  => array(
						array(
							'syncId'    => 'p',
							'blockType' => 'core/paragraph',
							'text'      => 'Hello',
						),
					),
				),
			)
		);

		$record = WP_Intent_Log_Authorship::from_document( $doc );

		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $record, $doc ) );
		$this->assertSame( 0, $record['blocks']['g']['by'] );
		$this->assertSame( array(), $record['blocks']['g']['fields']['content'] );
		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => 0,
				),
			),
			$record['blocks']['p']['fields']['content']
		);
	}

	public function test_edit_text_records_who_added_and_who_removed() {
		// 17 units by Ana. Ben adds 6 units at 10 and removes the 4 after.
		$state = $this->saved_paragraph( '0123456789ABCDxyz' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array(
					array( 'retain' => 10 ),
					array( 'insert' => 'SEVEN!' ),
					array( 'delete' => 4 ),
				),
			)
		);

		$this->assertSame( '0123456789SEVEN!xyz', $state['doc']['root'][0]['fields']['content']['text'] );
		$this->assertSame(
			array(
				array(
					'len' => 10,
					'by'  => self::ANA,
				),
				array(
					'len' => 6,
					'by'  => self::BEN,
					'new' => true,
				),
				array(
					'len'  => 4,
					'by'   => self::ANA,
					'gone' => self::BEN,
				),
				array(
					'len' => 3,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_text_added_and_removed_between_two_saves_leaves_no_trace() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => ' there' ) ),
			)
		);
		$this->edit(
			$state,
			self::CAT,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'delete' => 6 ) ),
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_positions_do_not_count_removed_text() {
		$state = $this->saved_paragraph( 'abcdef' );
		// Ben removes "cd". Cat then types at position 3, after "abe".
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 2 ), array( 'delete' => 2 ) ),
			)
		);
		$this->edit(
			$state,
			self::CAT,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 3 ), array( 'insert' => 'X' ) ),
			)
		);

		$this->assertSame( 'abeXf', $state['doc']['root'][0]['fields']['content']['text'] );
		$this->assertSame(
			array(
				array(
					'len' => 2,
					'by'  => self::ANA,
				),
				array(
					'len'  => 2,
					'by'   => self::ANA,
					'gone' => self::BEN,
				),
				array(
					'len' => 1,
					'by'  => self::ANA,
				),
				array(
					'len' => 1,
					'by'  => self::CAT,
					'new' => true,
				),
				array(
					'len' => 1,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_a_format_change_does_not_change_who_wrote_the_text() {
		$state  = $this->saved_paragraph( 'The quick fox' );
		$before = self::runs( $state, 'b1' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array(
					array( 'retain' => 4 ),
					array(
						'retain'     => 5,
						'attributes' => array( 'strong' => true ),
					),
				),
			)
		);

		$this->assertSame( $before, self::runs( $state, 'b1' ) );
	}

	public function test_lengths_count_utf16_units() {
		$state = $this->saved_paragraph( 'Hi' );
		// An emoji is two units long.
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 2 ), array( 'insert' => "\u{1F600}" ) ),
			)
		);

		$this->assertSame( 2, self::runs( $state, 'b1' )[1]['len'] );
	}

	public function test_set_text_changes_hands_only_where_the_text_differs() {
		$state = $this->saved_paragraph( 'The quick fox' );
		$this->edit(
			$state,
			self::BEN,
			'set_text',
			array(
				'syncId'      => 'b1',
				'field'       => 'content',
				'newText'     => 'The slow fox',
				'seenVersion' => 0,
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 4,
					'by'  => self::ANA,
				),
				array(
					'len' => 4,
					'by'  => self::BEN,
					'new' => true,
				),
				array(
					'len'  => 5,
					'by'   => self::ANA,
					'gone' => self::BEN,
				),
				array(
					'len' => 4,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_set_text_with_the_same_text_changes_nothing() {
		$state  = $this->saved_paragraph( 'Héllo 😀 world' );
		$before = $state['record'];
		$this->edit(
			$state,
			self::BEN,
			'set_text',
			array(
				'syncId'      => 'b1',
				'field'       => 'content',
				'newText'     => 'Héllo 😀 world',
				'seenVersion' => 0,
			)
		);

		$this->assertSame( $before, $state['record'] );
	}

	public function test_split_block_moves_the_runs_after_the_cut() {
		$state = $this->saved_paragraph( 'One. Two.' );
		$this->edit(
			$state,
			self::BEN,
			'split_block',
			array(
				'syncId'    => 'b1',
				'field'     => 'content',
				'offset'    => 5,
				'newSyncId' => 'b2',
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
		$this->assertSame(
			array(
				array(
					'len' => 4,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b2' )
		);
		$this->assertSame( self::BEN, $state['record']['blocks']['b2']['by'] );
		$this->assertTrue( $state['record']['blocks']['b2']['new'] );
	}

	public function test_merge_blocks_joins_the_runs_and_remembers_the_absorbed_block() {
		$state = $this->saved_paragraph( 'One. ' );
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b2',
					'blockType' => 'core/paragraph',
					'text'      => 'Two.',
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			)
		);
		$state['record'] = WP_Intent_Log_Authorship::clean( $state['record'] );

		$this->edit(
			$state,
			self::CAT,
			'merge_blocks',
			array(
				'survivorId' => 'b1',
				'absorbedId' => 'b2',
				'field'      => 'content',
				'joinOffset' => 5,
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
				array(
					'len' => 4,
					'by'  => self::BEN,
				),
			),
			self::runs( $state, 'b1' )
		);
		$this->assertArrayNotHasKey( 'b2', $state['record']['blocks'] );
		$this->assertSame(
			array(
				array(
					'block'      => 'b2',
					'whole'      => true,
					'addedBy'    => self::BEN,
					'removedBy'  => self::CAT,
					'mergedInto' => 'b1',
				),
			),
			$state['record']['removed']
		);
	}

	public function test_insert_block_credits_the_block_and_its_inner_blocks() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'g',
					'blockType' => 'core/group',
					'children'  => array(
						array(
							'syncId'    => 'p',
							'blockType' => 'core/paragraph',
							'text'      => 'Inside',
						),
					),
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			)
		);

		$this->assertSame( self::BEN, $state['record']['blocks']['g']['by'] );
		$this->assertTrue( $state['record']['blocks']['g']['new'] );
		$this->assertSame(
			array(
				array(
					'len' => 6,
					'by'  => self::BEN,
					'new' => true,
				),
			),
			self::runs( $state, 'p' )
		);
	}

	public function test_remove_block_drops_a_new_block_and_remembers_any_other() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b2',
					'blockType' => 'core/paragraph',
					'text'      => 'New',
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			)
		);
		$this->edit( $state, self::CAT, 'remove_block', array( 'syncId' => 'b2' ) );
		$this->assertSame( array(), $state['record']['removed'] );

		$this->edit( $state, self::CAT, 'remove_block', array( 'syncId' => 'b1' ) );
		$this->assertSame( array(), $state['record']['blocks'] );
		$this->assertSame(
			array(
				array(
					'block'     => 'b1',
					'whole'     => true,
					'addedBy'   => self::ANA,
					'removedBy' => self::CAT,
				),
			),
			$state['record']['removed']
		);
	}

	public function test_text_from_before_the_save_is_not_lost_when_its_new_block_is_removed() {
		// Enter in the middle of a saved paragraph, then delete the new
		// paragraph: the second half is gone, and the record must say so.
		$state = $this->saved_paragraph( 'One two' );
		$this->edit(
			$state,
			self::BEN,
			'split_block',
			array(
				'syncId'    => 'b1',
				'field'     => 'content',
				'offset'    => 3,
				'newSyncId' => 'b2',
			)
		);
		$this->edit( $state, self::BEN, 'remove_block', array( 'syncId' => 'b2' ) );

		$this->assertSame(
			array(
				array(
					'block'     => 'b1',
					'field'     => 'content',
					'len'       => 4,
					'wroteBy'   => self::ANA,
					'removedBy' => self::BEN,
				),
			),
			$state['record']['removed']
		);
	}

	public function test_a_split_that_is_merged_back_leaves_no_trace() {
		$state  = $this->saved_paragraph( 'One two' );
		$before = $state['record'];
		$this->edit(
			$state,
			self::BEN,
			'split_block',
			array(
				'syncId'    => 'b1',
				'field'     => 'content',
				'offset'    => 3,
				'newSyncId' => 'b2',
			)
		);
		$this->edit(
			$state,
			self::BEN,
			'merge_blocks',
			array(
				'survivorId' => 'b1',
				'absorbedId' => 'b2',
				'field'      => 'content',
			)
		);

		$this->assertSame( $before, $state['record'] );
	}

	public function test_attribute_edits_record_the_sender() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'set_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'level',
				'value'       => 3,
				'seenVersion' => 0,
			)
		);
		$this->edit(
			$state,
			self::CAT,
			'remove_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'align',
				'seenVersion' => 0,
			)
		);
		// The engine's own bookkeeping is not a setting a person chose.
		$this->edit(
			$state,
			self::CAT,
			'set_attr',
			array(
				'syncId'      => 'b1',
				'key'         => '_wrapper',
				'value'       => array(
					'open'  => '<p>',
					'close' => '</p>',
				),
				'seenVersion' => 0,
			)
		);

		$this->assertSame(
			array(
				'level' => array(
					'by'  => self::BEN,
					'new' => true,
				),
				'align' => array(
					'by'      => self::CAT,
					'new'     => true,
					'removed' => true,
				),
			),
			$state['record']['blocks']['b1']['attrs']
		);
	}

	public function test_set_property_records_the_sender() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'set_property',
			array(
				'name'        => 'title',
				'value'       => 'A title',
				'seenVersion' => 0,
			)
		);

		$this->assertSame(
			array(
				'title' => array(
					'by'  => self::BEN,
					'new' => true,
				),
			),
			$state['record']['props']
		);
	}

	public function test_an_edit_of_a_post_text_field_records_the_sender() {
		$state = array(
			'record' => WP_Intent_Log_Authorship::create(),
			'doc'    => WP_Intent_Log_Document::create_document(
				array(),
				array(),
				array(
					'fields' => array( 'title' => array( 'text' => 'Hello' ) ),
					'kinds'  => array( 'title' => 'rich' ),
				)
			),
		);

		// A change of formats only is no change of the title.
		$this->edit(
			$state,
			self::ANA,
			'edit_text',
			array(
				'syncId' => WP_Intent_Log_Document::ENTITY_ID,
				'field'  => 'title',
				'ops'    => array(
					array(
						'retain'     => 5,
						'attributes' => array( 'em' => true ),
					),
				),
			)
		);
		$this->assertSame( array(), $state['record']['props'] );

		// Ben types into the title.
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => WP_Intent_Log_Document::ENTITY_ID,
				'field'  => 'title',
				'ops'    => WP_Intent_Log_Text_Ops::change_ops( 5, 0, ' world' ),
			)
		);

		$this->assertSame( 'Hello world', $state['doc']['entity']['fields']['title']['text'] );
		$this->assertSame(
			array(
				'title' => array(
					'by'  => self::BEN,
					'new' => true,
				),
			),
			$state['record']['props']
		);
		// The title is no block of the record.
		$this->assertSame( array(), $state['record']['blocks'] );
	}

	public function test_transform_and_move_record_the_sender() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'transform_block',
			array(
				'syncId'       => 'b1',
				'newBlockType' => 'core/heading',
			)
		);
		$this->edit(
			$state,
			self::CAT,
			'move_block',
			array(
				'syncId'         => 'b1',
				'newParentId'    => null,
				'afterSiblingId' => null,
			)
		);

		$block = $state['record']['blocks']['b1'];
		$this->assertSame(
			array(
				'by'  => self::BEN,
				'new' => true,
			),
			$block['type']
		);
		$this->assertSame(
			array(
				'by'  => self::CAT,
				'new' => true,
			),
			$block['moved']
		);
		// The text is still Ana's.
		$this->assertSame( self::ANA, $block['fields']['content'][0]['by'] );
	}

	public function test_an_edit_with_several_parts_is_handled_one_part_at_a_time() {
		$state = $this->saved_paragraph( 'One. Two.' );
		$this->edit(
			$state,
			self::BEN,
			'split_block',
			array(
				'syncId'    => 'b1',
				'field'     => 'content',
				'offset'    => 5,
				'newSyncId' => 'b2',
			)
		);
		$this->edit(
			$state,
			self::CAT,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => 'A' ) ),
			),
			array(
				'payloadParts' => array(
					array(
						'syncId' => 'b1',
						'field'  => 'content',
						'ops'    => array( array( 'retain' => 5 ), array( 'insert' => 'A' ) ),
					),
					array(
						'syncId' => 'b2',
						'field'  => 'content',
						'ops'    => array( array( 'insert' => 'B' ) ),
					),
				),
			)
		);

		$this->assertSame( self::CAT, self::runs( $state, 'b1' )[1]['by'] );
		$this->assertSame( self::CAT, self::runs( $state, 'b2' )[0]['by'] );
	}

	public function test_an_edit_the_engine_threw_away_is_skipped() {
		$state  = $this->saved_paragraph( 'Hello' );
		$before = $state['record'];
		// The steps reach past the end of the text.
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 50 ), array( 'insert' => 'X' ) ),
			)
		);

		$this->assertSame( $before, $state['record'] );
	}

	public function test_an_accepted_review_item_credits_only_the_words_its_writer_wrote() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => ', big world' ) ),
			),
			array(
				'credit' => array(
					'by'    => self::CAT,
					'texts' => array( ' world' ),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
				array(
					'len' => 5,
					'by'  => self::BEN,
					'new' => true,
				),
				array(
					'len' => 6,
					'by'  => self::CAT,
					'via' => self::BEN,
					'new' => true,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_text_the_writer_did_not_write_stays_the_senders() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => ' something else' ) ),
			),
			array(
				'credit' => array(
					'by'    => self::CAT,
					'texts' => array( ' world' ),
				),
			)
		);

		$this->assertSame(
			array(
				'len' => 15,
				'by'  => self::BEN,
				'new' => true,
			),
			self::runs( $state, 'b1' )[1]
		);
	}

	public function test_each_of_the_writers_texts_is_credited_once() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'yes yes ' ) ),
			),
			array(
				'credit' => array(
					'by'    => self::CAT,
					'texts' => array( 'yes ' ),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'len' => 4,
					'by'  => self::CAT,
					'via' => self::BEN,
					'new' => true,
				),
				array(
					'len' => 4,
					'by'  => self::BEN,
					'new' => true,
				),
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
			),
			self::runs( $state, 'b1' )
		);
	}

	public function test_an_insert_written_one_place_on_is_still_the_writers() {
		// "red " into "the rat" at 4 is the same change as "ed r" at 5.
		$state = $this->saved_paragraph( 'the rat' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => 'ed r' ) ),
			),
			array(
				'credit' => array(
					'by'    => self::CAT,
					'texts' => array( 'red ' ),
				),
			)
		);

		$this->assertSame(
			array(
				'len' => 4,
				'by'  => self::CAT,
				'via' => self::BEN,
				'new' => true,
			),
			self::runs( $state, 'b1' )[1]
		);
	}

	public function test_a_whole_credit_gives_the_block_or_the_setting_to_the_writer() {
		$state  = $this->saved_paragraph( 'Hello' );
		$credit = array(
			'credit' => array(
				'by'    => self::CAT,
				'whole' => true,
				'texts' => array( 'New' ),
			),
		);
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b2',
					'blockType' => 'core/paragraph',
					'text'      => 'New',
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			),
			$credit
		);
		$this->edit(
			$state,
			self::BEN,
			'set_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'align',
				'value'       => 'center',
				'seenVersion' => 0,
			),
			$credit
		);

		$mark = array(
			'by'  => self::CAT,
			'via' => self::BEN,
			'new' => true,
		);
		$this->assertSame( self::CAT, $state['record']['blocks']['b2']['by'] );
		$this->assertSame( self::BEN, $state['record']['blocks']['b2']['via'] );
		$this->assertSame( array( array_merge( array( 'len' => 3 ), $mark ) ), self::runs( $state, 'b2' ) );
		$this->assertSame( $mark, $state['record']['blocks']['b1']['attrs']['align'] );
	}

	public function test_a_removal_by_an_accepted_review_item_is_the_reviewers() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'delete' => 2 ) ),
			),
			array(
				'credit' => array(
					'by'    => self::CAT,
					'texts' => array( 'He' ),
				),
			)
		);

		$this->assertSame( self::BEN, self::runs( $state, 'b1' )[0]['gone'] );
	}

	public function test_typing_is_joined_before_it_is_compared() {
		$typed = array();
		foreach ( array( 'c', 'a', 't' ) as $index => $letter ) {
			$typed[] = array(
				'type'    => 'edit_text',
				'payload' => array(
					'syncId' => 'b1',
					'field'  => 'content',
					'ops'    => array( array( 'retain' => 4 + $index ), array( 'insert' => $letter ) ),
				),
			);
		}
		$this->assertSame( array( 'cat' ), WP_Intent_Log_Authorship::inserted_texts( $typed ) );

		// A typed letter that was removed again was not written.
		$typed[] = array(
			'type'    => 'edit_text',
			'payload' => array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 6 ), array( 'delete' => 1 ) ),
			),
		);
		$this->assertSame( array( 'ca' ), WP_Intent_Log_Authorship::inserted_texts( $typed ) );
	}

	public function test_clean_forgets_removed_text_and_clears_the_new_marks() {
		$state = $this->saved_paragraph( '0123456789ABCDxyz' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 10 ), array( 'insert' => 'SEVEN!' ), array( 'delete' => 4 ) ),
			)
		);
		$this->edit(
			$state,
			self::BEN,
			'set_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'level',
				'value'       => 2,
				'seenVersion' => 0,
			)
		);
		$this->edit(
			$state,
			self::BEN,
			'remove_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'align',
				'seenVersion' => 0,
			)
		);

		$clean = WP_Intent_Log_Authorship::clean( $state['record'] );

		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $clean, $state['doc'] ) );
		$this->assertSame(
			array(
				array(
					'len' => 10,
					'by'  => self::ANA,
				),
				array(
					'len' => 6,
					'by'  => self::BEN,
				),
				array(
					'len' => 3,
					'by'  => self::ANA,
				),
			),
			$clean['blocks']['b1']['fields']['content']
		);
		$this->assertSame( array( 'level' => array( 'by' => self::BEN ) ), $clean['blocks']['b1']['attrs'] );
		$this->assertSame( array(), $clean['removed'] );
	}

	public function test_the_revision_record_lists_what_was_removed_and_where() {
		$state = $this->saved_paragraph( '0123456789ABCDxyz' );
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b9',
					'blockType' => 'core/paragraph',
					'text'      => 'Goes away',
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			)
		);
		$state['record'] = WP_Intent_Log_Authorship::clean( $state['record'] );

		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 10 ), array( 'insert' => 'SEVEN!' ), array( 'delete' => 4 ) ),
			)
		);
		$this->edit( $state, self::CAT, 'remove_block', array( 'syncId' => 'b9' ) );

		$revision = WP_Intent_Log_Authorship::to_revision_record(
			$state['record'],
			array(
				'seq'   => 1500,
				'exact' => true,
			)
		);

		$this->assertSame( 1, $revision['v'] );
		$this->assertSame( 1500, $revision['seq'] );
		$this->assertTrue( $revision['exact'] );
		$this->assertSame(
			array(
				array(
					'len' => 10,
					'by'  => self::ANA,
				),
				array(
					'len' => 6,
					'by'  => self::BEN,
					'new' => true,
				),
				array(
					'len' => 3,
					'by'  => self::ANA,
				),
			),
			$revision['blocks']['b1']['fields']['content']
		);
		$this->assertSame(
			array(
				array(
					'block'     => 'b1',
					'field'     => 'content',
					'at'        => 16,
					'len'       => 4,
					'wroteBy'   => self::ANA,
					'removedBy' => self::BEN,
				),
				array(
					'block'     => 'b9',
					'whole'     => true,
					'addedBy'   => self::BEN,
					'removedBy' => self::CAT,
				),
			),
			$revision['removed']
		);

		// The stored form is shorter, and reads back as the same record.
		$stored = WP_Intent_Log_Authorship::pack( $revision );
		$this->assertSame( array( array( 10, self::ANA ), array( 6, self::BEN, 1 ), array( 3, self::ANA ) ), $stored['blocks']['b1']['fields']['content'] );
		$this->assertSame( array( 'b1' => array( 'content' => array( array( 16, 4, self::ANA, self::BEN ) ) ) ), $stored['removed'] );
		$this->assertSame( $revision, WP_Intent_Log_Authorship::unpack( json_decode( (string) wp_json_encode( $stored ), true ) ) );

		// A room that starts from this revision begins at that save.
		$restarted = WP_Intent_Log_Authorship::from_revision_record( $revision );
		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $restarted, $state['doc'] ) );
		$this->assertSame(
			array(
				array(
					'len' => 10,
					'by'  => self::ANA,
				),
				array(
					'len' => 6,
					'by'  => self::BEN,
				),
				array(
					'len' => 3,
					'by'  => self::ANA,
				),
			),
			$restarted['blocks']['b1']['fields']['content']
		);
	}

	public function test_the_difference_to_saved_blocks_is_credited_to_the_saver() {
		$state = $this->saved_paragraph( 'Hello world' );
		$specs = array(
			array(
				'syncId'    => 'b1',
				'blockType' => 'core/paragraph',
				'attrs'     => array( 'align' => 'center' ),
				'fields'    => array(
					'content' => array(
						'text'    => 'Hello big world',
						'formats' => array(),
					),
				),
				'children'  => array(),
			),
			array(
				'syncId'    => 'b2',
				'blockType' => 'core/paragraph',
				'attrs'     => array(),
				'fields'    => array(
					'content' => array(
						'text'    => 'Added',
						'formats' => array(),
					),
				),
				'children'  => array(),
			),
		);

		$result = WP_Intent_Log_Authorship::credit_difference( $state['record'], $state['doc'], $specs, array(), self::CAT );

		// Three edits, 4 units added to the text and a block of 5 units.
		$this->assertSame( 12, $result['size'] );
		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $result['record'], $result['doc'] ) );
		$this->assertSame(
			array(),
			WP_Intent_Log_Authorship::problems(
				WP_Intent_Log_Authorship::main_only( $result['record'] ),
				WP_Intent_Log_Document::create_document( $specs )
			)
		);
		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => self::ANA,
				),
				array(
					'len' => 4,
					'by'  => self::CAT,
					'new' => true,
				),
				array(
					'len' => 6,
					'by'  => self::ANA,
				),
			),
			$result['record']['blocks']['b1']['fields']['content']
		);
		$this->assertSame( self::CAT, $result['record']['blocks']['b1']['attrs']['align']['by'] );
		$this->assertSame( self::CAT, $result['record']['blocks']['b2']['by'] );
	}

	public function test_saved_blocks_that_equal_the_document_credit_nothing() {
		$state = $this->saved_paragraph( 'Hello world' );
		// Saved markup leaves a default value out, so a setting the
		// document has and the markup lacks is not a change.
		$this->edit(
			$state,
			self::BEN,
			'set_attr',
			array(
				'syncId'      => 'b1',
				'key'         => 'dropCap',
				'value'       => false,
				'seenVersion' => 0,
			)
		);
		$specs = array(
			array(
				'syncId'    => 'b1',
				'blockType' => 'core/paragraph',
				'attrs'     => array(),
				'fields'    => array(
					'content' => array(
						'text'    => 'Hello world',
						'formats' => array(),
					),
				),
				'children'  => array(),
			),
		);

		$result = WP_Intent_Log_Authorship::credit_difference( $state['record'], $state['doc'], $specs, array(), self::CAT );

		$this->assertSame( 0, $result['size'] );
		$this->assertSame( $state['record'], $result['record'] );
	}

	public function test_the_length_check_reports_a_record_that_lost_track() {
		$state = $this->saved_paragraph( 'Hello' );

		$state['record']['blocks']['b1']['fields']['content'][0]['len'] = 4;
		$problems = WP_Intent_Log_Authorship::problems( $state['record'], $state['doc'] );
		$this->assertSame( array( 'b1' ), array_keys( $problems ) );
		$this->assertStringContainsString( 'add up to 4', $problems['b1'] );

		unset( $state['record']['blocks']['b1'] );
		$this->assertStringContainsString( 'not in the record', WP_Intent_Log_Authorship::problems( $state['record'], $state['doc'] )['b1'] );
	}

	public function test_a_repair_starts_over_only_the_blocks_that_do_not_fit() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'insert_block',
			array(
				'block'          => array(
					'syncId'    => 'b2',
					'blockType' => 'core/paragraph',
					'text'      => 'World',
				),
				'parentId'       => null,
				'afterSiblingId' => 'b1',
			)
		);
		$record = $state['record'];
		$record['blocks']['b2']['fields']['content'][0]['len'] = 9;

		$problems = WP_Intent_Log_Authorship::problems( $record, $state['doc'] );
		$repaired = WP_Intent_Log_Authorship::repair( $record, $state['doc'], $problems, 42 );

		$this->assertSame( array(), WP_Intent_Log_Authorship::problems( $repaired, $state['doc'] ) );
		// Ana's paragraph keeps its writer.
		$this->assertSame( $record['blocks']['b1'], $repaired['blocks']['b1'] );
		// The other one is unknown from here on, and says since when.
		$this->assertSame( 0, $repaired['blocks']['b2']['by'] );
		$this->assertSame( 42, $repaired['blocks']['b2']['lostAt'] );
		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => 0,
				),
			),
			$repaired['blocks']['b2']['fields']['content']
		);
	}

	public function test_a_stored_record_of_another_shape_is_not_valid() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->assertTrue( WP_Intent_Log_Authorship::is_valid( $state['record'] ) );

		$this->assertFalse( WP_Intent_Log_Authorship::is_valid( null ) );
		$this->assertFalse( WP_Intent_Log_Authorship::is_valid( array_merge( $state['record'], array( 'v' => 99 ) ) ) );
		$state['record']['blocks']['b1']['fields']['content'][0]['len'] = 'five';
		$this->assertFalse( WP_Intent_Log_Authorship::is_valid( $state['record'] ) );
	}

	/**
	 * The simulator's first document (see makeGenesisDoc() in
	 * tests/js/engines/intent-log/simulator.js and the planner tests).
	 *
	 * @param int   $post_id     Post ID.
	 * @param int   $revision_id Revision ID.
	 * @param array $entity      The post's own text fields, as
	 *                           create_document() takes them.
	 * @return array Document.
	 */
	private static function make_genesis_doc( int $post_id, int $revision_id, array $entity = array() ): array {
		$id = static function ( array $path ) use ( $post_id, $revision_id ): string {
			return WP_Intent_Log_Planner::genesis_sync_id( $post_id, $revision_id, $path );
		};

		return WP_Intent_Log_Document::create_document(
			array(
				array(
					'syncId'    => $id( array( 0 ) ),
					'blockType' => 'core/paragraph',
					'text'      => 'It was a dark and stormy night.',
				),
				array(
					'syncId'    => $id( array( 1 ) ),
					'blockType' => 'core/quote',
					'fields'    => array(
						'content'  => array( 'text' => 'The rain fell in torrents.' ),
						'citation' => array( 'text' => 'Bulwer-Lytton' ),
					),
				),
				array(
					'syncId'    => $id( array( 2 ) ),
					'blockType' => 'core/group',
					'children'  => array(
						array(
							'syncId'    => $id( array( 2, 0 ) ),
							'blockType' => 'core/paragraph',
							'text'      => 'Except at occasional intervals.',
						),
						array(
							'syncId'    => $id( array( 2, 1 ) ),
							'blockType' => 'core/paragraph',
							'text'      => 'When it was checked by a violent gust.',
						),
					),
				),
				array(
					'syncId'    => $id( array( 3 ) ),
					'blockType' => 'core/paragraph',
					'text'      => 'Which swept up the streets.',
				),
			),
			array(),
			$entity
		);
	}

	public function test_the_length_check_holds_after_every_edit_of_every_frozen_transcript() {
		$vectors = json_decode( file_get_contents( __DIR__ . '/test-vectors/planner.json' ), true );
		$this->assertNotEmpty( $vectors['cases'] );

		$edits = 0;
		foreach ( $vectors['cases'] as $case ) {
			$doc    = self::make_genesis_doc( $case['genesis']['postId'], $case['genesis']['revisionId'], $case['genesis']['entity'] ?? array() );
			$record = WP_Intent_Log_Authorship::from_document( $doc );
			$users  = array();

			foreach ( $case['expected']['log'] as $index => $intent ) {
				// The transcripts name their authors. Give each a user id.
				$name = $intent['authorTabId'];
				if ( ! isset( $users[ $name ] ) ) {
					$users[ $name ] = count( $users ) + 1;
				}
				$intent['authorTabId'] = 'u' . $users[ $name ] . 'c1';

				// Clean up now and then, as a save would.
				if ( 0 === $index % 17 ) {
					$record = WP_Intent_Log_Authorship::clean( $record );
				}

				$state  = WP_Intent_Log_Authorship::replay( $record, $doc, array( $intent ) );
				$record = $state['record'];
				$doc    = $state['doc'];
				++$edits;

				$this->assertSame(
					array(),
					WP_Intent_Log_Authorship::problems( $record, $doc ),
					"{$case['name']}: the record lost track at edit {$index} ({$intent['type']})"
				);
			}

			$this->assertEquals(
				$case['expected']['finalDoc'],
				WP_Intent_Log_Document::canonicalize( $doc ),
				"{$case['name']}: the replay did not reach the frozen final document"
			);
		}

		$this->assertGreaterThan( 500, $edits );
	}
}
