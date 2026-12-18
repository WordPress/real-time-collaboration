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
	 * @param array  $extra   More fields of the edit, such as `creditTo`.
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

		$this->assertNull( WP_Intent_Log_Authorship::check( $state['record'], $state['doc'] ) );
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

		$this->assertNull( WP_Intent_Log_Authorship::check( $record, $doc ) );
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

	public function test_set_text_removes_the_old_text_and_adds_one_run() {
		$state = $this->saved_paragraph( 'Old text' );
		$this->edit(
			$state,
			self::BEN,
			'set_text',
			array(
				'syncId'      => 'b1',
				'field'       => 'content',
				'newText'     => 'New',
				'seenVersion' => 0,
			)
		);

		$this->assertSame(
			array(
				array(
					'len'  => 8,
					'by'   => self::ANA,
					'gone' => self::BEN,
				),
				array(
					'len' => 3,
					'by'  => self::BEN,
					'new' => true,
				),
			),
			self::runs( $state, 'b1' )
		);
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
					'id'         => 'b2',
					'by'         => self::CAT,
					'addedBy'    => self::BEN,
					'mergedInto' => 'b1',
				),
			),
			$state['record']['removedBlocks']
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
		$this->assertSame( array(), $state['record']['removedBlocks'] );

		$this->edit( $state, self::CAT, 'remove_block', array( 'syncId' => 'b1' ) );
		$this->assertSame( array(), $state['record']['blocks'] );
		$this->assertSame(
			array(
				array(
					'id'      => 'b1',
					'by'      => self::CAT,
					'addedBy' => self::ANA,
				),
			),
			$state['record']['removedBlocks']
		);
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
		$this->assertSame( self::BEN, $block['typeBy'] );
		$this->assertTrue( $block['typeNew'] );
		$this->assertSame( self::CAT, $block['movedBy'] );
		$this->assertTrue( $block['movedNew'] );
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

	public function test_an_accepted_review_item_is_credited_to_its_writer() {
		$state = $this->saved_paragraph( 'Hello' );
		$this->edit(
			$state,
			self::BEN,
			'edit_text',
			array(
				'syncId' => 'b1',
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 5 ), array( 'insert' => ' world' ) ),
			),
			array( 'creditTo' => self::CAT )
		);

		$this->assertSame(
			array(
				'len' => 6,
				'by'  => self::CAT,
				'via' => self::BEN,
				'new' => true,
			),
			self::runs( $state, 'b1' )[1]
		);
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
			array( 'creditTo' => self::CAT )
		);

		$this->assertSame( self::BEN, self::runs( $state, 'b1' )[0]['gone'] );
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

		$this->assertNull( WP_Intent_Log_Authorship::check( $clean, $state['doc'] ) );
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
		$this->assertSame( array(), $clean['removedBlocks'] );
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
					'block'   => 'b1',
					'field'   => 'content',
					'at'      => 16,
					'len'     => 4,
					'wroteBy' => self::ANA,
					'by'      => self::BEN,
				),
				array(
					'block'   => 'b9',
					'whole'   => true,
					'addedBy' => self::BEN,
					'by'      => self::CAT,
				),
			),
			$revision['removed']
		);

		// A room that starts from this revision begins at that save.
		$restarted = WP_Intent_Log_Authorship::from_revision_record( $revision );
		$this->assertNull( WP_Intent_Log_Authorship::check( $restarted, $state['doc'] ) );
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

		$result = WP_Intent_Log_Authorship::credit_difference( $state['record'], $state['doc'], $specs, self::CAT );

		$this->assertSame( 3, $result['changes'] );
		$this->assertNull( WP_Intent_Log_Authorship::check( $result['record'], $result['doc'] ) );
		$this->assertNull( WP_Intent_Log_Authorship::check_saved_blocks( $result['record'], $specs ) );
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

		$result = WP_Intent_Log_Authorship::credit_difference( $state['record'], $state['doc'], $specs, self::CAT );

		$this->assertSame( 0, $result['changes'] );
		$this->assertSame( $state['record'], $result['record'] );
	}

	public function test_the_length_check_reports_a_record_that_lost_track() {
		$state = $this->saved_paragraph( 'Hello' );

		$state['record']['blocks']['b1']['fields']['content'][0]['len'] = 4;
		$this->assertStringContainsString( 'add up to 4', (string) WP_Intent_Log_Authorship::check( $state['record'], $state['doc'] ) );

		unset( $state['record']['blocks']['b1'] );
		$this->assertStringContainsString( 'not in the record', (string) WP_Intent_Log_Authorship::check( $state['record'], $state['doc'] ) );
	}

	/**
	 * The simulator's first document (see makeGenesisDoc() in
	 * tests/js/engines/intent-log/simulator.js and the planner tests).
	 *
	 * @param int $post_id     Post ID.
	 * @param int $revision_id Revision ID.
	 * @return array Document.
	 */
	private static function make_genesis_doc( int $post_id, int $revision_id ): array {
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
			)
		);
	}

	public function test_the_length_check_holds_after_every_edit_of_every_frozen_transcript() {
		$vectors = json_decode( file_get_contents( __DIR__ . '/test-vectors/planner.json' ), true );
		$this->assertNotEmpty( $vectors['cases'] );

		$edits = 0;
		foreach ( $vectors['cases'] as $case ) {
			$doc    = self::make_genesis_doc( $case['genesis']['postId'], $case['genesis']['revisionId'] );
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

				$this->assertNull(
					WP_Intent_Log_Authorship::check( $record, $doc ),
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
